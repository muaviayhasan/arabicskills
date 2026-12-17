<?php

namespace App\Support;

use RuntimeException;

/**
 * A TrueType font file, read for what a PDF needs to draw text in it: the glyph that draws each character, how wide
 * each glyph is, and the font's overall measurements. The file goes into the PDF as it is, so it should already be
 * cut down to the characters it is used for.
 */
class TrueTypeFont
{
    /** @var array<string, self> */
    private static array $loaded = [];

    /** @var array<int, int> glyph number by character code */
    private array $glyphs = [];

    /** @var list<int> each glyph's advance width, in thousandths of the font size */
    private array $widths = [];

    private int $unitsPerEm;

    /** @var array{0: int, 1: int, 2: int, 3: int} */
    private array $box;

    private int $ascent;

    private int $descent;

    private int $capHeight;

    private int $weight;

    public function __construct(private string $data)
    {
        $tables = $this->tables();

        foreach (['head', 'hhea', 'hmtx', 'maxp', 'cmap'] as $required) {
            if (! isset($tables[$required])) {
                throw new RuntimeException("The font has no {$required} table.");
            }
        }

        $head = $tables['head'];
        $this->unitsPerEm = $this->uint16($head + 18);
        $this->box = [
            $this->scaled($this->int16($head + 36)),
            $this->scaled($this->int16($head + 38)),
            $this->scaled($this->int16($head + 40)),
            $this->scaled($this->int16($head + 42)),
        ];

        $hhea = $tables['hhea'];
        $this->ascent = $this->scaled($this->int16($hhea + 4));
        $this->descent = $this->scaled($this->int16($hhea + 6));
        $this->capHeight = $this->ascent;
        $this->weight = 400;

        if (isset($tables['OS/2'])) {
            $os2 = $tables['OS/2'];
            $this->weight = $this->uint16($os2 + 4);

            if ($this->uint16($os2) >= 2) {
                $this->capHeight = $this->scaled($this->int16($os2 + 88));
            }
        }

        $this->readWidths($tables['hmtx'], $this->uint16($hhea + 34), $this->uint16($tables['maxp'] + 4));
        $this->readCharacters($tables['cmap']);
    }

    /**
     * The font in a file, read once however many times it is asked for.
     */
    public static function load(string $path): self
    {
        if (! isset(self::$loaded[$path])) {
            $data = @file_get_contents($path);

            if ($data === false) {
                throw new RuntimeException("Cannot read the font {$path}.");
            }

            self::$loaded[$path] = new self($data);
        }

        return self::$loaded[$path];
    }

    /**
     * The glyph that draws the character, or null if the font has none for it.
     */
    public function glyph(int $code): ?int
    {
        return $this->glyphs[$code] ?? null;
    }

    /**
     * The glyph's advance width, in thousandths of the font size.
     */
    public function width(int $glyph): int
    {
        return $this->widths[$glyph] ?? 0;
    }

    /** @return array{0: int, 1: int, 2: int, 3: int} the box round every glyph, in thousandths of the font size */
    public function box(): array
    {
        return $this->box;
    }

    public function ascent(): int
    {
        return $this->ascent;
    }

    public function descent(): int
    {
        return $this->descent;
    }

    public function capHeight(): int
    {
        return $this->capHeight;
    }

    /**
     * Roughly how thick the font's upright strokes are, which PDF readers ask for; worked out from its weight.
     */
    public function stemWidth(): int
    {
        return (int) round(50 + ($this->weight / 65) ** 2);
    }

    public function data(): string
    {
        return $this->data;
    }

    /**
     * Where each table starts in the file, by its name.
     *
     * @return array<string, int>
     */
    private function tables(): array
    {
        $count = $this->uint16(4);
        $tables = [];

        for ($i = 0; $i < $count; $i++) {
            $record = 12 + 16 * $i;
            $tables[substr($this->data, $record, 4)] = $this->uint32($record + 8);
        }

        return $tables;
    }

    private function readWidths(int $hmtx, int $metrics, int $glyphCount): void
    {
        $advance = 0;

        for ($glyph = 0; $glyph < $glyphCount; $glyph++) {
            // Glyphs past the last full metric all have its advance.
            if ($glyph < $metrics) {
                $advance = $this->uint16($hmtx + 4 * $glyph);
            }

            $this->widths[] = $this->scaled($advance);
        }
    }

    /**
     * The Unicode character map: the Windows (3, 1) or Unicode (0, 3) one, in format 4, which covers every
     * character a cut-down font like this one has.
     */
    private function readCharacters(int $cmap): void
    {
        $count = $this->uint16($cmap + 2);
        $subtable = null;

        for ($i = 0; $i < $count; $i++) {
            $record = $cmap + 4 + 8 * $i;
            $platform = $this->uint16($record);
            $encoding = $this->uint16($record + 2);
            $offset = $cmap + $this->uint32($record + 4);

            if ((($platform === 3 && $encoding === 1) || $platform === 0) && $this->uint16($offset) === 4) {
                $subtable = $offset;

                if ($platform === 3) {
                    break;
                }
            }
        }

        if ($subtable === null) {
            throw new RuntimeException('The font has no Unicode character map in format 4.');
        }

        $segments = intdiv($this->uint16($subtable + 6), 2);
        $ends = $subtable + 14;
        $starts = $ends + 2 * $segments + 2;
        $deltas = $starts + 2 * $segments;
        $rangeOffsets = $deltas + 2 * $segments;

        for ($s = 0; $s < $segments; $s++) {
            $start = $this->uint16($starts + 2 * $s);
            $end = $this->uint16($ends + 2 * $s);
            $delta = $this->uint16($deltas + 2 * $s);
            $rangeOffset = $this->uint16($rangeOffsets + 2 * $s);

            for ($code = $start; $code <= $end && $code !== 0xFFFF; $code++) {
                if ($rangeOffset === 0) {
                    $glyph = ($code + $delta) & 0xFFFF;
                } else {
                    $glyph = $this->uint16($rangeOffsets + 2 * $s + $rangeOffset + 2 * ($code - $start));
                    $glyph = $glyph === 0 ? 0 : ($glyph + $delta) & 0xFFFF;
                }

                if ($glyph !== 0) {
                    $this->glyphs[$code] = $glyph;
                }
            }
        }
    }

    private function scaled(int $units): int
    {
        return (int) round($units * 1000 / $this->unitsPerEm);
    }

    private function uint16(int $offset): int
    {
        return unpack('n', $this->data, $offset)[1];
    }

    private function int16(int $offset): int
    {
        $value = $this->uint16($offset);

        return $value >= 0x8000 ? $value - 0x10000 : $value;
    }

    private function uint32(int $offset): int
    {
        return unpack('N', $this->data, $offset)[1];
    }
}
