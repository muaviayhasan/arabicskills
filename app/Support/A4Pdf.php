<?php

namespace App\Support;

use BaconQrCode\Encoder\ByteMatrix;
use RuntimeException;

/**
 * A4 pages drawn by hand and written out as one PDF: what the QR print sheet and the answer sheets share.
 *
 * The PDF is written here rather than with a library: the pages are only squares, lines, text and a picture or two.
 * Text uses Helvetica, one of the fonts every PDF reader has built in, so nothing is embedded for English and Western
 * European letters. A line with Arabic in it is put in the order it is read, Arabic right to left with its letters
 * joined (see ArabicText), and its Arabic is drawn in Noto Sans Arabic, which is then embedded in the PDF. A character
 * neither font has prints as a question mark. A picture is embedded once, however many pages show it.
 *
 * Positions are in points from the bottom left corner of the page, as PDF has them.
 */
class A4Pdf
{
    public const WIDTH_MM = 210;

    public const HEIGHT_MM = 297;

    public const POINTS_PER_MM = 72 / 25.4;

    /** The embedded Arabic fonts, by the name the pages use for them, regular then bold. */
    private const ARABIC_FONTS = [
        'F3' => 'NotoSansArabic-Regular',
        'F4' => 'NotoSansArabic-Bold',
    ];

    /** A picture's longest side, in pixels, once embedded: over 600 dpi at the sizes these pages print pictures. */
    private const IMAGE_MAX_PIXELS = 1200;

    /** Each page's drawing, compressed. */
    private array $pages = [];

    /** @var array<string, array<int, int>> the glyphs drawn from each Arabic font, each with the character it draws */
    private array $arabicGlyphs = [];

    /** @var array<string, array{name: string, width: int, height: int, dict: string, data: string, mask: ?string}> by file path */
    private array $images = [];

    public function __construct(private string $title) {}

    /**
     * Add a page with this drawing on it, after the pages already added.
     */
    public function addPage(string $drawing): void
    {
        $this->pages[] = gzcompress($drawing, 6);
    }

    public function pageCount(): int
    {
        return count($this->pages);
    }

    /**
     * A line of text as the pieces to draw, from left to right, each in one font: its name on the page, the
     * characters in that font's encoding, and its width in thousandths of the font size. A line Helvetica can draw
     * is one piece. Any other line is first put in the order it is read (see ArabicText), and what Helvetica lacks
     * is drawn from the Arabic font, by glyph number, two bytes a glyph.
     *
     * @return list<array{font: string, codes: string, width: float}>
     */
    public function runs(string $text, bool $bold): array
    {
        $latin = $bold ? 'F2' : 'F1';
        $codes = array_map(fn (string $char) => $this->winAnsiCode($char), mb_str_split($text));

        if (! in_array(null, $codes, true)) {
            $bytes = implode('', $codes);

            return [['font' => $latin, 'codes' => $bytes, 'width' => $this->textWidth($bytes, $bold)]];
        }

        $arabic = $bold ? 'F4' : 'F3';
        $runs = [];

        foreach (ArabicText::visualOrder($text) as $character) {
            $code = $this->winAnsiCode(mb_chr($character, 'UTF-8'));
            $glyph = $code === null ? $this->arabicFont($arabic)->glyph($character) : null;

            if ($glyph !== null) {
                $font = $arabic;
                $code = pack('n', $glyph);
                $width = $this->arabicFont($arabic)->width($glyph);
                $this->arabicGlyphs[$arabic][$glyph] = $character;
            } else {
                $font = $latin;
                $code ??= '?';
                $width = $this->textWidth($code, $bold);
            }

            $last = array_key_last($runs);

            if ($last !== null && $runs[$last]['font'] === $font) {
                $runs[$last]['codes'] .= $code;
                $runs[$last]['width'] += $width;
            } else {
                $runs[] = ['font' => $font, 'codes' => $code, 'width' => $width];
            }
        }

        return $runs;
    }

    /**
     * How wide the pieces of a line are at this font size, in points.
     *
     * @param  list<array{font: string, codes: string, width: float}>  $runs
     */
    public static function width(array $runs, float $size): float
    {
        return array_sum(array_column($runs, 'width')) * $size / 1000;
    }

    /**
     * Draws the pieces of a line one after another, starting at x, each squeezed to $squeeze of its width.
     *
     * @param  list<array{font: string, codes: string, width: float}>  $runs
     */
    public function show(array $runs, float $size, float $squeeze, float $x, float $y): string
    {
        $ops = '';

        foreach ($runs as $run) {
            $text = isset(self::ARABIC_FONTS[$run['font']])
                ? '<'.strtoupper(bin2hex($run['codes'])).'>'
                : $this->literal($run['codes']);

            $ops .= 'BT /'.$run['font'].' '.self::number($size).' Tf '.self::number($squeeze * 100).' Tz '
                .self::number($x).' '.self::number($y).' Td '.$text." Tj ET\n";

            $x += $run['width'] * $size / 1000 * $squeeze;
        }

        return $ops;
    }

    /**
     * A QR code's dark squares, a run of them along a row at a time, filled as one shape so no hairline shows
     * between neighbouring squares. $matrix is the code's squares, 1 for dark; $side is the width of the whole code
     * with its $quietModules blank squares round it, and $left, $top its top left corner.
     */
    public static function qrCode(ByteMatrix $matrix, int $quietModules, float $left, float $top, float $side): string
    {
        $size = $matrix->getWidth();
        $module = $side / ($size + 2 * $quietModules);
        $ops = '';

        for ($y = 0; $y < $size; $y++) {
            $x = 0;

            while ($x < $size) {
                if ($matrix->get($x, $y) !== 1) {
                    $x++;

                    continue;
                }

                $start = $x;

                while ($x < $size && $matrix->get($x, $y) === 1) {
                    $x++;
                }

                $ops .= self::number($left + ($quietModules + $start) * $module).' '
                    .self::number($top - ($quietModules + $y + 1) * $module).' '
                    .self::number(($x - $start) * $module).' '
                    .self::number($module)." re\n";
            }
        }

        return $ops === '' ? '' : "0 g\n".$ops."f\n";
    }

    /**
     * The picture in the file at $path, fitted into the box with its bottom left corner at x, y, kept in shape and
     * centred in it. The file is read and embedded the first time; later pages draw the same copy. A PNG keeps its
     * transparent parts.
     */
    public function image(string $path, float $x, float $y, float $boxWidth, float $boxHeight): string
    {
        $image = $this->images[$path] ??= $this->embedImage($path, 'Im'.(count($this->images) + 1));

        $scale = min($boxWidth / $image['width'], $boxHeight / $image['height']);
        $width = $image['width'] * $scale;
        $height = $image['height'] * $scale;

        return 'q '.self::number($width).' 0 0 '.self::number($height).' '
            .self::number($x + ($boxWidth - $width) / 2).' '.self::number($y + ($boxHeight - $height) / 2)
            .' cm /'.$image['name']." Do Q\n";
    }

    /**
     * The pages as a PDF file. With no page added it has one blank page.
     */
    public function toPdf(): string
    {
        $pages = $this->pages ?: [gzcompress('', 6)];
        $pageCount = count($pages);

        // 1 catalogue, 2 page tree, 3 and 4 the fonts, 5 document info, then a page and its drawing for each page,
        // then the Arabic fonts used, then the pictures.
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids ['.implode(' ', array_map(fn ($i) => (6 + 2 * $i).' 0 R', array_keys($pages))).'] /Count '.$pageCount.' >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
            5 => '<< /Title '.$this->string($this->title).' /Producer (Arabic Skill Test) /CreationDate (D:'.gmdate('YmdHis').'Z) >>',
        ];

        $width = self::number(self::WIDTH_MM * self::POINTS_PER_MM);
        $height = self::number(self::HEIGHT_MM * self::POINTS_PER_MM);

        $fonts = $this->arabicFontObjects(6 + 2 * $pageCount);
        $fontNames = '/F1 3 0 R /F2 4 0 R';

        foreach ($fonts as $key => $fontObjects) {
            $fontNames .= ' /'.$key.' '.array_key_first($fontObjects).' 0 R';
        }

        $images = $this->imageObjects(6 + 2 * $pageCount + 5 * count($fonts));
        $resources = '/Font << '.$fontNames.' >>';

        if ($images['names'] !== '') {
            $resources .= ' /XObject << '.$images['names'].' >>';
        }

        foreach ($pages as $i => $stream) {
            $objects[6 + 2 * $i] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.$width.' '.$height.']'
                .' /Resources << '.$resources.' >> /Contents '.(7 + 2 * $i).' 0 R >>';
            $objects[7 + 2 * $i] = '<< /Length '.strlen($stream).' /Filter /FlateDecode >>'."\nstream\n".$stream."\nendstream";
        }

        foreach ($fonts as $fontObjects) {
            $objects += $fontObjects;
        }

        $objects += $images['objects'];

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

    public static function number(float $value): string
    {
        $formatted = rtrim(rtrim(sprintf('%.2F', $value), '0'), '.');

        return $formatted === '-0' ? '0' : $formatted;
    }

    /**
     * Reads a picture for embedding. A JPEG goes in as it is, which PDF readers decode themselves. Anything else GD
     * can read, such as a PNG, is turned into its colours and, where it has see-through parts, a mask of how see-through
     * each pixel is. A picture larger than the pages need is scaled down first.
     *
     * @return array{name: string, width: int, height: int, dict: string, data: string, mask: ?string}
     */
    private function embedImage(string $path, string $name): array
    {
        $info = @getimagesize($path);
        $bytes = @file_get_contents($path);

        if ($info === false || $bytes === false) {
            throw new RuntimeException('The picture '.$path.' cannot be read.');
        }

        [$width, $height] = $info;

        if ($info[2] === IMAGETYPE_JPEG && max($width, $height) <= self::IMAGE_MAX_PIXELS && ($info['channels'] ?? 3) !== 4) {
            $space = ($info['channels'] ?? 3) === 1 ? '/DeviceGray' : '/DeviceRGB';

            return [
                'name' => $name, 'width' => $width, 'height' => $height,
                'dict' => '/Width '.$width.' /Height '.$height.' /ColorSpace '.$space.' /BitsPerComponent 8 /Filter /DCTDecode',
                'data' => $bytes, 'mask' => null,
            ];
        }

        $picture = @imagecreatefromstring($bytes);

        if ($picture === false) {
            throw new RuntimeException('The picture '.$path.' is not one GD can read.');
        }

        if (max($width, $height) > self::IMAGE_MAX_PIXELS) {
            $scale = self::IMAGE_MAX_PIXELS / max($width, $height);
            $picture = imagescale($picture, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)), IMG_BICUBIC);
            [$width, $height] = [imagesx($picture), imagesy($picture)];
        }

        imagepalettetotruecolor($picture);

        $colours = '';
        $alpha = '';
        $seeThrough = false;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $pixel = imagecolorat($picture, $x, $y);
                $opacity = 255 - (int) round((($pixel >> 24) & 0x7F) * 255 / 127);
                $colours .= chr(($pixel >> 16) & 0xFF).chr(($pixel >> 8) & 0xFF).chr($pixel & 0xFF);
                $alpha .= chr($opacity);
                $seeThrough = $seeThrough || $opacity < 255;
            }
        }

        return [
            'name' => $name, 'width' => $width, 'height' => $height,
            'dict' => '/Width '.$width.' /Height '.$height.' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /FlateDecode',
            'data' => gzcompress($colours, 6),
            'mask' => $seeThrough ? gzcompress($alpha, 6) : null,
        ];
    }

    /**
     * The objects for the pictures, numbered from $first, and the names the pages draw them by.
     *
     * @return array{names: string, objects: array<int, string>}
     */
    private function imageObjects(int $first): array
    {
        $names = [];
        $objects = [];
        $number = $first;

        foreach ($this->images as $image) {
            $mask = '';

            if ($image['mask'] !== null) {
                $objects[$number + 1] = '<< /Type /XObject /Subtype /Image /Width '.$image['width'].' /Height '.$image['height']
                    .' /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /Length '.strlen($image['mask']).' >>'
                    ."\nstream\n".$image['mask']."\nendstream";
                $mask = ' /SMask '.($number + 1).' 0 R';
            }

            $objects[$number] = '<< /Type /XObject /Subtype /Image '.$image['dict'].$mask.' /Length '.strlen($image['data']).' >>'
                ."\nstream\n".$image['data']."\nendstream";
            $names[] = '/'.$image['name'].' '.$number.' 0 R';
            $number += $image['mask'] !== null ? 2 : 1;
        }

        ksort($objects);

        return ['names' => implode(' ', $names), 'objects' => $objects];
    }

    private function arabicFont(string $key): TrueTypeFont
    {
        return TrueTypeFont::load(resource_path('fonts/'.self::ARABIC_FONTS[$key].'.ttf'));
    }

    /**
     * The objects for each Arabic font the pages used, numbered from $first: the font as the pages use it, the font
     * itself, its description, the font file and the map from its glyphs back to text, so the text can be copied
     * out. Only the widths of the glyphs used are given; the font file goes in whole, as it is already cut down.
     *
     * @return array<string, array<int, string>>
     */
    private function arabicFontObjects(int $first): array
    {
        $fonts = [];
        $number = $first;

        foreach (self::ARABIC_FONTS as $key => $name) {
            $glyphs = $this->arabicGlyphs[$key] ?? [];

            if ($glyphs === []) {
                continue;
            }

            ksort($glyphs);
            $font = $this->arabicFont($key);
            $baseFont = '/QRCRD'.($key === 'F3' ? 'A' : 'B').'+'.$name;
            $widths = '';

            foreach ($glyphs as $glyph => $character) {
                $widths .= $glyph.' ['.$font->width($glyph).'] ';
            }

            $file = gzcompress($font->data(), 6);
            $toUnicode = gzcompress($this->toUnicode($glyphs), 6);
            [$x0, $y0, $x1, $y1] = $font->box();

            $fonts[$key] = [
                $number => '<< /Type /Font /Subtype /Type0 /BaseFont '.$baseFont.' /Encoding /Identity-H'
                    .' /DescendantFonts ['.($number + 1).' 0 R] /ToUnicode '.($number + 4).' 0 R >>',
                $number + 1 => '<< /Type /Font /Subtype /CIDFontType2 /BaseFont '.$baseFont
                    .' /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >>'
                    .' /FontDescriptor '.($number + 2).' 0 R /DW 1000 /W ['.trim($widths).'] /CIDToGIDMap /Identity >>',
                $number + 2 => '<< /Type /FontDescriptor /FontName '.$baseFont.' /Flags 4'
                    .' /FontBBox ['.$x0.' '.$y0.' '.$x1.' '.$y1.'] /ItalicAngle 0 /Ascent '.$font->ascent()
                    .' /Descent '.$font->descent().' /CapHeight '.$font->capHeight().' /StemV '.$font->stemWidth()
                    .' /FontFile2 '.($number + 3).' 0 R >>',
                $number + 3 => '<< /Length '.strlen($file).' /Length1 '.strlen($font->data()).' /Filter /FlateDecode >>'
                    ."\nstream\n".$file."\nendstream",
                $number + 4 => '<< /Length '.strlen($toUnicode).' /Filter /FlateDecode >>'."\nstream\n".$toUnicode."\nendstream",
            ];

            $number += 5;
        }

        return $fonts;
    }

    /**
     * The map from each glyph used back to the characters it stands for.
     *
     * @param  array<int, int>  $glyphs  the character each glyph draws, by glyph number
     */
    private function toUnicode(array $glyphs): string
    {
        $entries = [];

        foreach ($glyphs as $glyph => $character) {
            $text = implode('', array_map(fn (int $code) => mb_chr($code, 'UTF-8'), ArabicText::logical($character)));
            $entries[] = sprintf('<%04X> <%s>', $glyph, strtoupper(bin2hex(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8'))));
        }

        $map = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
            ."/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
            ."/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n"
            ."1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";

        foreach (array_chunk($entries, 100) as $chunk) {
            $map .= count($chunk)." beginbfchar\n".implode("\n", $chunk)."\nendbfchar\n";
        }

        return $map."endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend\n";
    }

    /**
     * The character in the fonts' own encoding, one byte, or null if Helvetica does not have it.
     */
    private function winAnsiCode(string $char): ?string
    {
        $code = mb_ord($char);

        if ($code >= 32 && $code <= 126) {
            return $char;
        }

        $converted = $code >= 32 ? @iconv('UTF-8', 'Windows-1252', $char) : false;

        return ($converted === false || $converted === '') ? null : $converted;
    }

    /**
     * Width in thousandths of the font size, from Helvetica's published letter widths. A character outside plain
     * ASCII, such as the bullet, is taken at its own width where the table below has it.
     */
    private function textWidth(string $text, bool $bold): float
    {
        $widths = $bold ? self::HELVETICA_BOLD : self::HELVETICA;
        $total = 0;

        foreach (str_split($text) as $byte) {
            $code = ord($byte);
            $total += ($code >= 32 && $code <= 126) ? $widths[$code - 32] : (self::HELVETICA_EXTRA[$code] ?? ($bold ? 611 : 556));
        }

        return $total;
    }

    private function literal(string $text): string
    {
        return '('.strtr($text, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']).')';
    }

    /**
     * Text for the document's details, such as its title: in the fonts' encoding where it can be, and otherwise as
     * UTF-16, which PDF readers also take there.
     */
    private function string(string $text): string
    {
        $codes = array_map(fn (string $char) => $this->winAnsiCode($char), mb_str_split($text));

        if (! in_array(null, $codes, true)) {
            return $this->literal(implode('', $codes));
        }

        return '<FEFF'.strtoupper(bin2hex(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8'))).'>';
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

    /** Widths of the few characters past ASCII these pages draw, the same in both weights: the bullet. */
    private const HELVETICA_EXTRA = [
        0x95 => 350,
    ];
}
