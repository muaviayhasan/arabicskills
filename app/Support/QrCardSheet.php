<?php

namespace App\Support;

use BaconQrCode\Encoder\ByteMatrix;

/**
 * Students' QR login cards laid out on A4 pages, as one PDF to print and cut out.
 *
 * Nine cards to a page, three across and three down. That is the most that
 * fit while the card text stays about 8pt, which a student can still read
 * when the code will not scan and they type their username and password in,
 * and the code stays about 54mm across, which phones scan easily. Each card
 * sits in a cell marked out by light dashed cut lines, set back from them so
 * that the scissors never come near the code.
 *
 * The PDF is written here rather than with a library: it is only squares and
 * lines of text. The squares are drawn as vectors, so the code prints sharp
 * at any size, and the text uses Helvetica, one of the fonts every PDF reader
 * has built in, so nothing is embedded. Helvetica covers English and Western
 * European letters, which is all the names on the cards use; anything else
 * prints as a question mark, and the SVG cards still show it.
 *
 * A card comes in the units the SVG cards are drawn in, with the code as a
 * square across the top and the label rows under it.
 */
class QrCardSheet
{
    private const PAGE_WIDTH = 210;

    private const PAGE_HEIGHT = 297;

    private const COLUMNS = 3;

    private const ROWS = 3;

    /** Space around the grid, in millimetres. The bottom holds the page footer. */
    private const MARGIN_TOP = 8;

    private const MARGIN_SIDE = 8;

    private const MARGIN_BOTTOM = 12;

    /** Room between a cut line and the card inside it, in millimetres. */
    private const CUT_INSET = 2;

    private const POINTS_PER_MM = 72 / 25.4;

    /** Points per card unit for a card of the standard size. */
    private float $scale;

    /** A cell's size in points: the card plus the room around it. */
    private float $cellWidth;

    private float $cellHeight;

    private float $gridLeft;

    /** Each page's drawing so far, uncompressed. */
    private array $pages = [];

    private int $onPage = 0;

    private int $cards = 0;

    /**
     * @param  float  $cardWidth  the width of a card, in card units
     * @param  float  $cardHeight  the height every card is laid out at; a taller card is shrunk to fit
     * @param  float  $labelPadding  the room either side of the label text, in card units
     * @param  string  $footer  printed at the foot of every page, before its page number
     */
    public function __construct(
        private float $cardWidth,
        private float $cardHeight,
        private float $labelPadding,
        private string $footer,
        private string $title = 'QR cards',
    ) {
        $areaWidth = self::PAGE_WIDTH - (2 * self::MARGIN_SIDE);
        $areaHeight = self::PAGE_HEIGHT - self::MARGIN_TOP - self::MARGIN_BOTTOM;

        $mmPerUnit = min(
            ($areaWidth / self::COLUMNS - 2 * self::CUT_INSET) / $cardWidth,
            ($areaHeight / self::ROWS - 2 * self::CUT_INSET) / $cardHeight,
        );

        $this->scale = $mmPerUnit * self::POINTS_PER_MM;
        $this->cellWidth = ($cardWidth * $mmPerUnit + 2 * self::CUT_INSET) * self::POINTS_PER_MM;
        $this->cellHeight = ($cardHeight * $mmPerUnit + 2 * self::CUT_INSET) * self::POINTS_PER_MM;
        $this->gridLeft = (self::PAGE_WIDTH * self::POINTS_PER_MM - self::COLUMNS * $this->cellWidth) / 2;
    }

    public static function perPage(): int
    {
        return self::COLUMNS * self::ROWS;
    }

    public function count(): int
    {
        return $this->cards;
    }

    /**
     * Put the next card on the sheet, in the next free cell. $matrix is the code's squares, 1 for dark, with
     * $quietModules blank squares round it. $rows is the label, each row's baseline measured from the card's top.
     *
     * @param  array<int, array{text: string, size: int|float, bold: bool, baseline: float}>  $rows
     */
    public function add(ByteMatrix $matrix, int $quietModules, array $rows, float $height): void
    {
        if ($this->pages === [] || $this->onPage === self::perPage()) {
            $this->pages[] = '';
            $this->onPage = 0;
        }

        $column = $this->onPage % self::COLUMNS;
        $row = intdiv($this->onPage, self::COLUMNS);

        $cellLeft = $this->gridLeft + $column * $this->cellWidth;
        $cellTop = self::PAGE_HEIGHT * self::POINTS_PER_MM - self::MARGIN_TOP * self::POINTS_PER_MM - $row * $this->cellHeight;

        // A card whose label ran longer than the room every card keeps is shrunk to the cell, not let out of it.
        $scale = $this->scale * min(1, $this->cardHeight / $height);
        $inset = self::CUT_INSET * self::POINTS_PER_MM;
        $left = $cellLeft + ($this->cellWidth - $this->cardWidth * $scale) / 2;
        $top = $cellTop - $inset;

        $ops = $this->cutLines($cellLeft, $cellTop, $column === 0, $row === 0);
        $ops .= $this->code($matrix, $quietModules, $left, $top, $scale);
        $ops .= $this->label($rows, $left, $top, $scale);

        $this->pages[array_key_last($this->pages)] .= $ops;
        $this->onPage++;
        $this->cards++;
    }

    /**
     * The sheet as a PDF file.
     */
    public function toPdf(): string
    {
        $pageCount = max(count($this->pages), 1);
        $pages = $this->pages ?: [''];

        // 1 catalogue, 2 page tree, 3 and 4 the fonts, 5 document info, then a page and its drawing for each page.
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids ['.implode(' ', array_map(fn ($i) => (6 + 2 * $i).' 0 R', array_keys($pages))).'] /Count '.$pageCount.' >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
            5 => '<< /Title '.$this->string($this->title).' /Producer (Arabic Skill Test) /CreationDate (D:'.gmdate('YmdHis').'Z) >>',
        ];

        $width = $this->number(self::PAGE_WIDTH * self::POINTS_PER_MM);
        $height = $this->number(self::PAGE_HEIGHT * self::POINTS_PER_MM);

        foreach ($pages as $i => $drawing) {
            $drawing .= $this->pageFooter($i + 1, $pageCount);
            $stream = gzcompress($drawing, 6);

            $objects[6 + 2 * $i] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.$width.' '.$height.']'
                .' /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents '.(7 + 2 * $i).' 0 R >>';
            $objects[7 + 2 * $i] = '<< /Length '.strlen($stream).' /Filter /FlateDecode >>'."\nstream\n".$stream."\nendstream";
        }

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];

        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number." 0 obj\n".$body."\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer'."\n".'<< /Size '.(count($objects) + 1).' /Root 1 0 R /Info 5 0 R >>'
            ."\nstartxref\n".$xref."\n%%EOF\n";
    }

    /**
     * Dashed lines round a cell. Neighbouring cells share a line, so each draws only its right and bottom edges,
     * and the top and left ones when nothing is drawn above or before it.
     */
    private function cutLines(float $left, float $top, bool $firstColumn, bool $firstRow): string
    {
        $right = $left + $this->cellWidth;
        $bottom = $top - $this->cellHeight;

        $lines = [
            [$right, $top, $right, $bottom],
            [$left, $bottom, $right, $bottom],
        ];

        if ($firstColumn) {
            $lines[] = [$left, $top, $left, $bottom];
        }

        if ($firstRow) {
            $lines[] = [$left, $top, $right, $top];
        }

        $ops = "q 0.72 G 0.5 w [3 2] 0 d\n";

        foreach ($lines as [$x1, $y1, $x2, $y2]) {
            $ops .= $this->number($x1).' '.$this->number($y1).' m '.$this->number($x2).' '.$this->number($y2)." l S\n";
        }

        return $ops."Q\n";
    }

    /**
     * The code's dark squares, a run of them along a row at a time, filled as one shape so no hairline shows
     * between neighbouring squares. Laid out as the SVG lays them out: the square across the top of the card,
     * divided into the code and its blank margin.
     */
    private function code(ByteMatrix $matrix, int $quietModules, float $left, float $top, float $scale): string
    {
        $size = $matrix->getWidth();
        $module = $this->cardWidth / ($size + 2 * $quietModules) * $scale;
        $ops = '';

        for ($y = 0; $y < $size; $y++) {
            $x = 0;

            while ($x < $size) {
                if (! $this->isDark($matrix, $x, $y)) {
                    $x++;

                    continue;
                }

                $start = $x;

                while ($x < $size && $this->isDark($matrix, $x, $y)) {
                    $x++;
                }

                $ops .= $this->number($left + ($quietModules + $start) * $module).' '
                    .$this->number($top - ($quietModules + $y + 1) * $module).' '
                    .$this->number(($x - $start) * $module).' '
                    .$this->number($module)." re\n";
            }
        }

        return $ops === '' ? '' : "0 g\n".$ops."f\n";
    }

    private function isDark(ByteMatrix $matrix, int $x, int $y): bool
    {
        return $matrix->get($x, $y) === 1;
    }

    /**
     * The label rows, centred under the code. A row too wide for the card is squeezed to fit, as the SVG does.
     */
    private function label(array $rows, float $left, float $top, float $scale): string
    {
        $maxWidth = $this->cardWidth - 2 * $this->labelPadding;
        $ops = "0 g\n";

        foreach ($rows as $row) {
            $text = $this->winAnsi((string) $row['text']);
            $width = $this->textWidth($text, (bool) $row['bold']) * $row['size'] / 1000;
            $squeeze = $width > $maxWidth ? $maxWidth / $width : 1;
            $x = $left + ($this->cardWidth - $width * $squeeze) / 2 * $scale;

            $ops .= 'BT /'.($row['bold'] ? 'F2' : 'F1').' '.$this->number($row['size'] * $scale).' Tf '
                .$this->number($squeeze * 100).' Tz '
                .$this->number($x).' '.$this->number($top - $row['baseline'] * $scale).' Td '
                .$this->literal($text)." Tj ET\n";
        }

        return $ops;
    }

    private function pageFooter(int $page, int $pages): string
    {
        $text = $this->winAnsi(trim($this->footer.'  -  Page '.$page.' of '.$pages, ' -'));
        $size = 7;
        $width = $this->textWidth($text, false) * $size / 1000;
        $x = (self::PAGE_WIDTH * self::POINTS_PER_MM - $width) / 2;
        $y = 5 * self::POINTS_PER_MM;

        return '0.4 g BT /F1 '.$size.' Tf 100 Tz '.$this->number($x).' '.$this->number($y).' Td '
            .$this->literal($text)." Tj ET\n";
    }

    /**
     * Text in the fonts' own encoding, one byte a letter. A letter the fonts do not have becomes a question mark.
     */
    private function winAnsi(string $text): string
    {
        $out = '';

        foreach (mb_str_split($text) as $char) {
            $code = mb_ord($char);

            if ($code >= 32 && $code <= 126) {
                $out .= $char;

                continue;
            }

            $converted = $code >= 32 ? @iconv('UTF-8', 'Windows-1252', $char) : false;
            $out .= ($converted === false || $converted === '') ? '?' : $converted;
        }

        return $out;
    }

    /**
     * Width in thousandths of the font size, from Helvetica's published letter widths.
     */
    private function textWidth(string $text, bool $bold): float
    {
        $widths = $bold ? self::HELVETICA_BOLD : self::HELVETICA;
        $total = 0;

        foreach (str_split($text) as $byte) {
            $code = ord($byte);
            $total += ($code >= 32 && $code <= 126) ? $widths[$code - 32] : ($bold ? 611 : 556);
        }

        return $total;
    }

    private function literal(string $text): string
    {
        return '('.strtr($text, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']).')';
    }

    private function string(string $text): string
    {
        return $this->literal($this->winAnsi($text));
    }

    private function number(float $value): string
    {
        $formatted = rtrim(rtrim(sprintf('%.2F', $value), '0'), '.');

        return $formatted === '-0' ? '0' : $formatted;
    }

    /** Helvetica's widths for the characters from space (32) to tilde (126), in thousandths of the font size. */
    private const HELVETICA = [
        278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
        556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584,
    ];

    /** Helvetica Bold's widths, as above. */
    private const HELVETICA_BOLD = [
        278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611,
        975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556,
        333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611,
        611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584,
    ];
}
