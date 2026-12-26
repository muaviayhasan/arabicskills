<?php

namespace App\Support;

use BaconQrCode\Encoder\ByteMatrix;

/**
 * Students' answer sheets for a written paper, one A4 page each, as one PDF to print.
 *
 * Across the top of each page, as on the school's own paper: the paper's title over its instructions on the left,
 * the AST logo in the middle, and on the right the student's QR login code with their name, username, password,
 * class and school under it, so the sheet both says whose it is and lets the student open the questions. Ruled lines
 * fill the rest of the page for the answer.
 *
 * The lines are as close together as on the school's paper (5.5mm) and drawn in a mid grey with short gaps, so they
 * guide the writing without competing with it and still show when the sheet is photocopied. Everything sits at least
 * 9mm in from the edge, where any printer can reach.
 *
 * The code is about 28mm across, its squares half a millimetre, which a phone held over the desk scans. The text
 * under it is the same as on the QR cards. A long name wraps onto a second or third line rather than being cut off.
 */
class QrAnswerSheet
{
    private const MARGIN_SIDE = 12;

    private const MARGIN_TOP = 9;

    private const MARGIN_BOTTOM = 10;

    /** The title and instructions, from the left margin to here, in millimetres. */
    private const TEXT_RIGHT = 118;

    private const TITLE_SIZE = 17;

    private const TITLE_BASELINE = 15;

    /** Where each bullet's dot is centred across, its radius, and how far above the line it sits, in millimetres. */
    private const BULLET_X = 13.8;

    private const BULLET_RADIUS = 0.62;

    private const BULLET_RISE = 0.9;

    private const INSTRUCTION_X = 17.5;

    private const INSTRUCTION_SIZE = 8;

    private const INSTRUCTION_FIRST_BASELINE = 22;

    private const INSTRUCTION_SPACING = 5.6;

    /**
     * The logo's box, in millimetres: between the instructions and the code, from the top of the code down to about
     * the end of the text under it, as on the school's sample sheet. The logo is fitted inside, kept in shape and
     * centred, so the tall AST logo with the children under it is 36mm wide and about 42mm high, 3mm clear of the
     * instructions on its left and of the code on its right.
     */
    private const LOGO_LEFT = 121;

    private const LOGO_WIDTH = 36;

    private const LOGO_HEIGHT = 46;

    /** The column the code and its text are centred in, in millimetres. */
    private const QR_COLUMN_LEFT = 150;

    private const QR_COLUMN_RIGHT = 198;

    /** The code with its blank margin, in millimetres. */
    private const QR_SIDE = 28;

    /** Name sizes to try, largest first, each with how many lines it may take. */
    private const NAME_FITS = [[8, 1], [8, 2], [7.5, 2], [7, 3]];

    private const DETAIL_SIZE = 6.5;

    /**
     * Leading for the text under the code, as a multiple of its size. The name has more, as an Arabic name's letters
     * reach further above and below the line than Latin ones.
     */
    private const NAME_LEADING = 1.55;

    private const DETAIL_LEADING = 1.3;

    /** How far an Arabic name's letters reach below the line, as a multiple of its size, which the next line clears. */
    private const NAME_DESCENT = 0.55;

    /** Ruling, in millimetres: the first line at least this far down, and the room between lines. */
    private const RULE_TOP = 58;

    private const RULE_GAP_BELOW_LABEL = 5;

    private const RULE_SPACING = 5.5;

    private A4Pdf $pdf;

    private int $sheets = 0;

    /** The title and instructions, drawn once and put on every page. */
    private string $heading;

    /**
     * @param  string  $logo  the logo's file path; a PNG keeps its transparent parts
     * @param  list<string>  $instructions  one bullet each, under the title
     */
    public function __construct(
        private string $logo,
        string $title,
        array $instructions,
        string $documentTitle = 'Answer sheets',
    ) {
        $this->pdf = new A4Pdf($documentTitle);
        $this->heading = $this->heading($title, $instructions);
    }

    public function count(): int
    {
        return $this->sheets;
    }

    /**
     * Add the next student's sheet. $matrix is their code's squares, 1 for dark, with $quietModules blank squares
     * round it. $lines is the text under the code, the student's name first, then one line each for the rest.
     *
     * @param  list<string>  $lines
     */
    public function add(ByteMatrix $matrix, int $quietModules, array $lines): void
    {
        $mm = A4Pdf::POINTS_PER_MM;
        $pageTop = A4Pdf::HEIGHT_MM * $mm;

        $ops = $this->heading;
        $ops .= $this->pdf->image(
            $this->logo,
            self::LOGO_LEFT * $mm,
            $pageTop - (self::MARGIN_TOP + self::LOGO_HEIGHT) * $mm,
            self::LOGO_WIDTH * $mm,
            self::LOGO_HEIGHT * $mm,
        );

        $columnCentre = (self::QR_COLUMN_LEFT + self::QR_COLUMN_RIGHT) / 2;
        $ops .= A4Pdf::qrCode(
            $matrix,
            $quietModules,
            ($columnCentre - self::QR_SIDE / 2) * $mm,
            $pageTop - self::MARGIN_TOP * $mm,
            self::QR_SIDE * $mm,
        );

        [$label, $labelBottom] = $this->label($lines, self::MARGIN_TOP + self::QR_SIDE);
        $ops .= $label;
        $ops .= $this->rules(max(self::RULE_TOP, $labelBottom + self::RULE_GAP_BELOW_LABEL));

        $this->pdf->addPage($ops);
        $this->sheets++;
    }

    public function toPdf(): string
    {
        return $this->pdf->toPdf();
    }

    /**
     * The title, centred over the instructions, and the instructions, one bulleted line each. A line too long for
     * the room beside the logo is squeezed to fit rather than run into it.
     *
     * @param  list<string>  $instructions
     */
    private function heading(string $title, array $instructions): string
    {
        $mm = A4Pdf::POINTS_PER_MM;
        $pageTop = A4Pdf::HEIGHT_MM * $mm;

        $runs = $this->pdf->runs($title, true);
        $width = A4Pdf::width($runs, self::TITLE_SIZE);
        $room = (self::TEXT_RIGHT - self::BULLET_X) * $mm;
        $squeeze = min(1, $room / $width);
        $x = self::BULLET_X * $mm + ($room - $width * $squeeze) / 2;

        $ops = "0 g\n".$this->pdf->show($runs, self::TITLE_SIZE, $squeeze, $x, $pageTop - self::TITLE_BASELINE * $mm);

        $room = (self::TEXT_RIGHT - self::INSTRUCTION_X) * $mm;

        foreach (array_values($instructions) as $i => $instruction) {
            $y = $pageTop - (self::INSTRUCTION_FIRST_BASELINE + $i * self::INSTRUCTION_SPACING) * $mm;
            $runs = $this->pdf->runs($instruction, true);
            $squeeze = min(1, $room / max(A4Pdf::width($runs, self::INSTRUCTION_SIZE), 0.01));

            $ops .= $this->dot(self::BULLET_X * $mm, $y + self::BULLET_RISE * $mm, self::BULLET_RADIUS * $mm);
            $ops .= $this->pdf->show($runs, self::INSTRUCTION_SIZE, $squeeze, self::INSTRUCTION_X * $mm, $y);
        }

        return $ops;
    }

    /**
     * A filled round dot for a bullet, drawn rather than typed, as Helvetica's bullet is too small beside bold text
     * at this size. Four curves make the circle.
     */
    private function dot(float $x, float $y, float $radius): string
    {
        $k = $radius * 0.5523;
        $n = fn (float $value) => A4Pdf::number($value);

        return $n($x + $radius).' '.$n($y).' m '
            .$n($x + $radius).' '.$n($y + $k).' '.$n($x + $k).' '.$n($y + $radius).' '.$n($x).' '.$n($y + $radius).' c '
            .$n($x - $k).' '.$n($y + $radius).' '.$n($x - $radius).' '.$n($y + $k).' '.$n($x - $radius).' '.$n($y).' c '
            .$n($x - $radius).' '.$n($y - $k).' '.$n($x - $k).' '.$n($y - $radius).' '.$n($x).' '.$n($y - $radius).' c '
            .$n($x + $k).' '.$n($y - $radius).' '.$n($x + $radius).' '.$n($y - $k).' '.$n($x + $radius).' '.$n($y)." c f\n";
    }

    /**
     * The text under the code, each line centred in the code's column: the name in bold, at the largest size that
     * fits it on as few lines as NAME_FITS allows, then the other lines, each squeezed if still too wide. Returns the
     * drawing and how far down the page the last line ends, in millimetres.
     *
     * @param  list<string>  $lines
     * @return array{0: string, 1: float}
     */
    private function label(array $lines, float $top): array
    {
        $mm = A4Pdf::POINTS_PER_MM;
        $pageTop = A4Pdf::HEIGHT_MM * $mm;
        $columnWidth = (self::QR_COLUMN_RIGHT - self::QR_COLUMN_LEFT) * $mm;
        $lines = array_values(array_filter(array_map(fn ($line) => trim((string) $line), $lines), fn ($line) => $line !== ''));

        $rows = [];

        if ($lines !== []) {
            [$size, $wrapped] = $this->fitName(array_shift($lines), $columnWidth);

            foreach ($wrapped as $text) {
                $rows[] = [$text, $size, true];
            }
        }

        foreach ($lines as $line) {
            $rows[] = [$line, self::DETAIL_SIZE, false];
        }

        $ops = "0 g\n";
        $y = $top + 1;

        foreach ($rows as $i => [$text, $size, $bold]) {
            $advance = $size * ($bold ? self::NAME_LEADING : self::DETAIL_LEADING);

            // The first line under the name starts below the name's lowest letters, not just a line down.
            if (! $bold && $i > 0 && $rows[$i - 1][2]) {
                $advance = max($advance, $rows[$i - 1][1] * self::NAME_DESCENT + $size);
            }

            $y += $advance / $mm;

            $runs = $this->pdf->runs($text, $bold);
            $width = A4Pdf::width($runs, $size);
            $squeeze = $width > $columnWidth ? $columnWidth / $width : 1;
            $x = self::QR_COLUMN_LEFT * $mm + ($columnWidth - $width * $squeeze) / 2;

            $ops .= $this->pdf->show($runs, $size, $squeeze, $x, $pageTop - $y * $mm);
        }

        return [$ops, $y];
    }

    /**
     * The name at the first size in NAME_FITS whose words wrap onto no more lines than it allows. If none does, the
     * last size is kept and the rest of the name goes on its last line, which is then squeezed.
     *
     * @return array{0: float, 1: list<string>}
     */
    private function fitName(string $name, float $width): array
    {
        $wrapped = [];

        foreach (self::NAME_FITS as [$size, $maxLines]) {
            $wrapped = $this->wrap($name, $size, $width);

            if (count($wrapped) <= $maxLines) {
                return [$size, $wrapped];
            }
        }

        [$size, $maxLines] = self::NAME_FITS[array_key_last(self::NAME_FITS)];
        $kept = array_slice($wrapped, 0, $maxLines - 1);
        $kept[] = implode(' ', array_slice($wrapped, $maxLines - 1));

        return [$size, $kept];
    }

    /**
     * Break the text between words so each line fits the width, in bold.
     *
     * @return list<string>
     */
    private function wrap(string $text, float $size, float $width): array
    {
        $lines = [];
        $current = '';

        foreach (preg_split('/\s+/u', trim($text)) ?: [] as $word) {
            $candidate = $current === '' ? $word : $current.' '.$word;

            if ($current !== '' && A4Pdf::width($this->pdf->runs($candidate, true), $size) > $width) {
                $lines[] = $current;
                $current = $word;
            } else {
                $current = $candidate;
            }
        }

        if ($current !== '') {
            $lines[] = $current;
        }

        return $lines;
    }

    /**
     * Ruled lines across the page from $top, in millimetres from the top of the page, to the bottom margin.
     */
    private function rules(float $top): string
    {
        $mm = A4Pdf::POINTS_PER_MM;
        $pageTop = A4Pdf::HEIGHT_MM * $mm;
        $left = A4Pdf::number(self::MARGIN_SIDE * $mm);
        $right = A4Pdf::number((A4Pdf::WIDTH_MM - self::MARGIN_SIDE) * $mm);

        // Dashes of 3mm with gaps of 0.4mm, as on the school's paper.
        $ops = "q 0.45 G 0.6 w [8.5 1.1] 0 d\n";

        for ($y = $top; $y <= A4Pdf::HEIGHT_MM - self::MARGIN_BOTTOM; $y += self::RULE_SPACING) {
            $at = A4Pdf::number($pageTop - $y * $mm);
            $ops .= $left.' '.$at.' m '.$right.' '.$at." l S\n";
        }

        return $ops."Q\n";
    }
}
