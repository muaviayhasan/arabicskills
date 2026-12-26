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
 * The squares are drawn as vectors, so the code prints sharp at any size.
 * The text, Arabic included, and the file itself come from A4Pdf. A
 * character neither of its fonts has prints as a question mark, and the SVG
 * cards still show it.
 *
 * A card comes in the units the SVG cards are drawn in, with the code as a
 * square across the top and the label rows under it.
 */
class QrCardSheet
{
    private const PAGE_WIDTH = A4Pdf::WIDTH_MM;

    private const PAGE_HEIGHT = A4Pdf::HEIGHT_MM;

    private const COLUMNS = 3;

    private const ROWS = 3;

    /** Space around the grid, in millimetres. The bottom holds the page footer. */
    private const MARGIN_TOP = 8;

    private const MARGIN_SIDE = 8;

    private const MARGIN_BOTTOM = 12;

    /** Room between a cut line and the card inside it, in millimetres. */
    private const CUT_INSET = 2;

    private const POINTS_PER_MM = A4Pdf::POINTS_PER_MM;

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

    /** Draws the text and writes the file; see A4Pdf. */
    private A4Pdf $pdf;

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
        string $title = 'QR cards',
    ) {
        $this->pdf = new A4Pdf($title);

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
        // A copy, as the footers and pages are added to it: the sheet itself stays as it is, to be written again.
        $pdf = clone $this->pdf;
        $pages = $this->pages ?: [''];

        foreach ($pages as $i => $drawing) {
            $pdf->addPage($drawing.$this->pageFooter($pdf, $i + 1, count($pages)));
        }

        return $pdf->toPdf();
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
            $ops .= A4Pdf::number($x1).' '.A4Pdf::number($y1).' m '.A4Pdf::number($x2).' '.A4Pdf::number($y2)." l S\n";
        }

        return $ops."Q\n";
    }

    /**
     * The code laid out as the SVG lays it out: the square across the top of the card, divided into the code and
     * its blank margin.
     */
    private function code(ByteMatrix $matrix, int $quietModules, float $left, float $top, float $scale): string
    {
        return A4Pdf::qrCode($matrix, $quietModules, $left, $top, $this->cardWidth * $scale);
    }

    /**
     * The label rows, centred under the code. A row too wide for the card is squeezed to fit, as the SVG does.
     */
    private function label(array $rows, float $left, float $top, float $scale): string
    {
        $maxWidth = $this->cardWidth - 2 * $this->labelPadding;
        $ops = "0 g\n";

        foreach ($rows as $row) {
            $runs = $this->pdf->runs((string) $row['text'], (bool) $row['bold']);
            $width = A4Pdf::width($runs, $row['size']);
            $squeeze = $width > $maxWidth ? $maxWidth / $width : 1;
            $x = $left + ($this->cardWidth - $width * $squeeze) / 2 * $scale;

            $ops .= $this->pdf->show($runs, $row['size'] * $scale, $squeeze, $x, $top - $row['baseline'] * $scale);
        }

        return $ops;
    }

    private function pageFooter(A4Pdf $pdf, int $page, int $pages): string
    {
        $runs = $pdf->runs(trim($this->footer.'  -  Page '.$page.' of '.$pages, ' -'), false);
        $size = 7;
        $width = A4Pdf::width($runs, $size);
        $maxWidth = (self::PAGE_WIDTH - 2 * self::MARGIN_SIDE) * self::POINTS_PER_MM;
        $squeeze = $width > $maxWidth ? $maxWidth / $width : 1;
        $x = (self::PAGE_WIDTH * self::POINTS_PER_MM - $width * $squeeze) / 2;
        $y = 5 * self::POINTS_PER_MM;

        return '0.4 g '.$pdf->show($runs, $size, $squeeze, $x, $y);
    }
}
