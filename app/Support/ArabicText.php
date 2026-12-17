<?php

namespace App\Support;

/**
 * A line of text with Arabic in it, put in the order a PDF draws it: one glyph after another from left to right.
 *
 * Arabic letters join their neighbours, and each takes the shape it has where it stands: alone, at the start of a
 * join, in the middle or at the end. Lam followed by alef becomes the one lam-alef letter. Each shape is given as its
 * Unicode presentation form, which fonts with Arabic map to the right glyph. Vowel marks are left out: they need
 * placing over each letter, which this does not do, and names read without them.
 *
 * The line is then reordered by the Unicode bidirectional algorithm (UAX #9) for a single line with no explicit
 * embeddings: Arabic runs right to left, numbers and Latin words inside it left to right, and the line's direction
 * comes from its first letter. Brackets in right-to-left runs are mirrored.
 */
final class ArabicText
{
    /** Tatweel, which joins on both sides. */
    private const TATWEEL = 0x0640;

    private const LAM = 0x0644;

    /** Each joining letter's presentation forms: isolated, final, initial, medial. Null where it has none. */
    private const FORMS = [
        0x0621 => [0xFE80, null, null, null],
        0x0622 => [0xFE81, 0xFE82, null, null],
        0x0623 => [0xFE83, 0xFE84, null, null],
        0x0624 => [0xFE85, 0xFE86, null, null],
        0x0625 => [0xFE87, 0xFE88, null, null],
        0x0626 => [0xFE89, 0xFE8A, 0xFE8B, 0xFE8C],
        0x0627 => [0xFE8D, 0xFE8E, null, null],
        0x0628 => [0xFE8F, 0xFE90, 0xFE91, 0xFE92],
        0x0629 => [0xFE93, 0xFE94, null, null],
        0x062A => [0xFE95, 0xFE96, 0xFE97, 0xFE98],
        0x062B => [0xFE99, 0xFE9A, 0xFE9B, 0xFE9C],
        0x062C => [0xFE9D, 0xFE9E, 0xFE9F, 0xFEA0],
        0x062D => [0xFEA1, 0xFEA2, 0xFEA3, 0xFEA4],
        0x062E => [0xFEA5, 0xFEA6, 0xFEA7, 0xFEA8],
        0x062F => [0xFEA9, 0xFEAA, null, null],
        0x0630 => [0xFEAB, 0xFEAC, null, null],
        0x0631 => [0xFEAD, 0xFEAE, null, null],
        0x0632 => [0xFEAF, 0xFEB0, null, null],
        0x0633 => [0xFEB1, 0xFEB2, 0xFEB3, 0xFEB4],
        0x0634 => [0xFEB5, 0xFEB6, 0xFEB7, 0xFEB8],
        0x0635 => [0xFEB9, 0xFEBA, 0xFEBB, 0xFEBC],
        0x0636 => [0xFEBD, 0xFEBE, 0xFEBF, 0xFEC0],
        0x0637 => [0xFEC1, 0xFEC2, 0xFEC3, 0xFEC4],
        0x0638 => [0xFEC5, 0xFEC6, 0xFEC7, 0xFEC8],
        0x0639 => [0xFEC9, 0xFECA, 0xFECB, 0xFECC],
        0x063A => [0xFECD, 0xFECE, 0xFECF, 0xFED0],
        0x0641 => [0xFED1, 0xFED2, 0xFED3, 0xFED4],
        0x0642 => [0xFED5, 0xFED6, 0xFED7, 0xFED8],
        0x0643 => [0xFED9, 0xFEDA, 0xFEDB, 0xFEDC],
        0x0644 => [0xFEDD, 0xFEDE, 0xFEDF, 0xFEE0],
        0x0645 => [0xFEE1, 0xFEE2, 0xFEE3, 0xFEE4],
        0x0646 => [0xFEE5, 0xFEE6, 0xFEE7, 0xFEE8],
        0x0647 => [0xFEE9, 0xFEEA, 0xFEEB, 0xFEEC],
        0x0648 => [0xFEED, 0xFEEE, null, null],
        0x0649 => [0xFEEF, 0xFEF0, 0xFBE8, 0xFBE9],
        0x064A => [0xFEF1, 0xFEF2, 0xFEF3, 0xFEF4],
        0x0671 => [0xFB50, 0xFB51, null, null],
        0x0677 => [0xFBDD, null, null, null],
        0x0679 => [0xFB66, 0xFB67, 0xFB68, 0xFB69],
        0x067A => [0xFB5E, 0xFB5F, 0xFB60, 0xFB61],
        0x067B => [0xFB52, 0xFB53, 0xFB54, 0xFB55],
        0x067E => [0xFB56, 0xFB57, 0xFB58, 0xFB59],
        0x067F => [0xFB62, 0xFB63, 0xFB64, 0xFB65],
        0x0680 => [0xFB5A, 0xFB5B, 0xFB5C, 0xFB5D],
        0x0683 => [0xFB76, 0xFB77, 0xFB78, 0xFB79],
        0x0684 => [0xFB72, 0xFB73, 0xFB74, 0xFB75],
        0x0686 => [0xFB7A, 0xFB7B, 0xFB7C, 0xFB7D],
        0x0687 => [0xFB7E, 0xFB7F, 0xFB80, 0xFB81],
        0x0688 => [0xFB88, 0xFB89, null, null],
        0x068C => [0xFB84, 0xFB85, null, null],
        0x068D => [0xFB82, 0xFB83, null, null],
        0x068E => [0xFB86, 0xFB87, null, null],
        0x0691 => [0xFB8C, 0xFB8D, null, null],
        0x0698 => [0xFB8A, 0xFB8B, null, null],
        0x06A4 => [0xFB6A, 0xFB6B, 0xFB6C, 0xFB6D],
        0x06A6 => [0xFB6E, 0xFB6F, 0xFB70, 0xFB71],
        0x06A9 => [0xFB8E, 0xFB8F, 0xFB90, 0xFB91],
        0x06AD => [0xFBD3, 0xFBD4, 0xFBD5, 0xFBD6],
        0x06AF => [0xFB92, 0xFB93, 0xFB94, 0xFB95],
        0x06B1 => [0xFB9A, 0xFB9B, 0xFB9C, 0xFB9D],
        0x06B3 => [0xFB96, 0xFB97, 0xFB98, 0xFB99],
        0x06BA => [0xFB9E, 0xFB9F, null, null],
        0x06BB => [0xFBA0, 0xFBA1, 0xFBA2, 0xFBA3],
        0x06BE => [0xFBAA, 0xFBAB, 0xFBAC, 0xFBAD],
        0x06C0 => [0xFBA4, 0xFBA5, null, null],
        0x06C1 => [0xFBA6, 0xFBA7, 0xFBA8, 0xFBA9],
        0x06C5 => [0xFBE0, 0xFBE1, null, null],
        0x06C6 => [0xFBD9, 0xFBDA, null, null],
        0x06C7 => [0xFBD7, 0xFBD8, null, null],
        0x06C8 => [0xFBDB, 0xFBDC, null, null],
        0x06C9 => [0xFBE2, 0xFBE3, null, null],
        0x06CB => [0xFBDE, 0xFBDF, null, null],
        0x06CC => [0xFBFC, 0xFBFD, 0xFBFE, 0xFBFF],
        0x06D0 => [0xFBE4, 0xFBE5, 0xFBE6, 0xFBE7],
        0x06D2 => [0xFBAE, 0xFBAF, null, null],
        0x06D3 => [0xFBB0, 0xFBB1, null, null],
    ];

    /** Lam followed by each alef: the lam-alef letter, isolated and final. */
    private const LAM_ALEF = [
        0x0622 => [0xFEF5, 0xFEF6],
        0x0623 => [0xFEF7, 0xFEF8],
        0x0625 => [0xFEF9, 0xFEFA],
        0x0627 => [0xFEFB, 0xFEFC],
    ];

    private const MIRRORED = [
        0x28 => 0x29, 0x29 => 0x28, 0x3C => 0x3E, 0x3E => 0x3C, 0x5B => 0x5D, 0x5D => 0x5B,
        0x7B => 0x7D, 0x7D => 0x7B, 0xAB => 0xBB, 0xBB => 0xAB,
    ];

    /**
     * The characters to draw, from left to right: Arabic letters as the presentation forms of their shapes.
     *
     * @return list<int>
     */
    public static function visualOrder(string $text): array
    {
        $codes = [];

        foreach (mb_str_split($text) as $char) {
            $code = mb_ord($char);

            if (! self::isMark($code)) {
                $codes[] = $code;
            }
        }

        $levels = self::levels($codes);
        $glyphs = self::shape($codes);

        // Reverse every run at each level, from the highest down to the lowest odd one (UAX #9 rule L2).
        $order = array_keys($codes);
        $highest = $levels === [] ? 0 : max($levels);
        $odd = array_filter($levels, fn (int $level) => $level % 2 === 1);
        $lowestOdd = $odd === [] ? $highest + 1 : min($odd);

        for ($level = $highest; $level >= $lowestOdd; $level--) {
            $i = 0;
            $count = count($order);

            while ($i < $count) {
                if ($levels[$order[$i]] < $level) {
                    $i++;

                    continue;
                }

                $end = $i;

                while ($end < $count && $levels[$order[$end]] >= $level) {
                    $end++;
                }

                array_splice($order, $i, $end - $i, array_reverse(array_slice($order, $i, $end - $i)));
                $i = $end;
            }
        }

        $visual = [];

        foreach ($order as $index) {
            $glyph = $glyphs[$index];

            if ($glyph === null) {
                continue;
            }

            // A bracket in a right-to-left run faces the other way (rule L4).
            $visual[] = $levels[$index] % 2 === 1 ? (self::MIRRORED[$glyph] ?? $glyph) : $glyph;
        }

        return $visual;
    }

    /**
     * The characters a presentation form stands for, for copying text out of the PDF. Any other character stands
     * for itself.
     *
     * @return list<int>
     */
    public static function logical(int $code): array
    {
        foreach (self::LAM_ALEF as $alef => $forms) {
            if (in_array($code, $forms, true)) {
                return [self::LAM, $alef];
            }
        }

        foreach (self::FORMS as $letter => $forms) {
            if (in_array($code, $forms, true)) {
                return [$letter];
            }
        }

        return [$code];
    }

    /**
     * Each character's shape, in logical order: the presentation form to draw, or null where nothing is drawn (the
     * alef that went into a lam-alef, and the invisible joining and direction marks).
     *
     * @param  list<int>  $codes
     * @return list<int|null>
     */
    private static function shape(array $codes): array
    {
        $count = count($codes);
        $glyphs = [];

        for ($i = 0; $i < $count; $i++) {
            $code = $codes[$i];
            $joinsBefore = $i > 0 && self::joinsForward($codes[$i - 1]) && self::joinsBack($code);
            $joinsAfter = $i + 1 < $count && self::joinsForward($code) && self::joinsBack($codes[$i + 1]);

            if ($code === self::LAM && $i + 1 < $count && isset(self::LAM_ALEF[$codes[$i + 1]])) {
                $glyphs[] = self::LAM_ALEF[$codes[$i + 1]][$joinsBefore ? 1 : 0];
                $glyphs[] = null;
                $i++;

                continue;
            }

            if (in_array($code, [0x200C, 0x200D, 0x200E, 0x200F], true)) {
                $glyphs[] = null;

                continue;
            }

            $forms = self::FORMS[$code] ?? null;

            if ($forms === null) {
                $glyphs[] = $code;

                continue;
            }

            $form = match (true) {
                $joinsBefore && $joinsAfter => $forms[3],
                $joinsBefore => $forms[1],
                $joinsAfter => $forms[2],
                default => $forms[0],
            };

            $glyphs[] = $form ?? $forms[0] ?? $code;
        }

        return $glyphs;
    }

    /**
     * Whether the character joins the letter after it: letters with an initial form, tatweel and the zero width
     * joiner.
     */
    private static function joinsForward(int $code): bool
    {
        return $code === self::TATWEEL || $code === 0x200D || isset(self::FORMS[$code][2]);
    }

    /**
     * Whether the character joins the letter before it: letters with a final form, tatweel and the zero width joiner.
     */
    private static function joinsBack(int $code): bool
    {
        return $code === self::TATWEEL || $code === 0x200D || isset(self::FORMS[$code][1]);
    }

    /**
     * Arabic vowel and other marks, which are left out.
     */
    private static function isMark(int $code): bool
    {
        return ($code >= 0x0610 && $code <= 0x061A)
            || ($code >= 0x064B && $code <= 0x065F)
            || $code === 0x0670
            || ($code >= 0x06D6 && $code <= 0x06DC)
            || ($code >= 0x06DF && $code <= 0x06E4)
            || $code === 0x06E7 || $code === 0x06E8
            || ($code >= 0x06EA && $code <= 0x06ED);
    }

    /**
     * Each character's embedding level, by the UAX #9 rules for one paragraph with no explicit embeddings: even
     * levels run left to right and odd ones right to left.
     *
     * @param  list<int>  $codes
     * @return list<int>
     */
    private static function levels(array $codes): array
    {
        $types = array_map(fn (int $code) => self::bidiClass($code), $codes);
        $count = count($types);

        // The paragraph runs the way its first strong character does (P2, P3).
        $paragraph = 0;

        foreach ($types as $type) {
            if ($type === 'L' || $type === 'R' || $type === 'AL') {
                $paragraph = $type === 'L' ? 0 : 1;

                break;
            }
        }

        $edge = $paragraph === 1 ? 'R' : 'L';

        // W2: European digits after Arabic letters are Arabic numbers. W3: Arabic letters are right to left.
        $strong = $edge;

        foreach ($types as $i => $type) {
            if ($type === 'L' || $type === 'R' || $type === 'AL') {
                $strong = $type;
            } elseif ($type === 'EN' && $strong === 'AL') {
                $types[$i] = 'AN';
            }
        }

        $types = array_map(fn (string $type) => $type === 'AL' ? 'R' : $type, $types);

        // W4: one separator between two numbers of the same kind joins them.
        for ($i = 1; $i < $count - 1; $i++) {
            $before = $types[$i - 1];
            $after = $types[$i + 1];

            if ($types[$i] === 'ES' && $before === 'EN' && $after === 'EN') {
                $types[$i] = 'EN';
            } elseif ($types[$i] === 'CS' && $before === $after && ($before === 'EN' || $before === 'AN')) {
                $types[$i] = $before;
            }
        }

        // W5: currency and percent signs next to European digits go with them.
        for ($i = 0; $i < $count; $i++) {
            if ($types[$i] !== 'ET') {
                continue;
            }

            $end = $i;

            while ($end < $count && $types[$end] === 'ET') {
                $end++;
            }

            if (($i > 0 && $types[$i - 1] === 'EN') || ($end < $count && $types[$end] === 'EN')) {
                array_splice($types, $i, $end - $i, array_fill(0, $end - $i, 'EN'));
            }

            $i = $end;
        }

        // W6: other separators are neutral. W7: European digits in left-to-right text are left to right.
        $strong = $edge;

        foreach ($types as $i => $type) {
            if ($type === 'ES' || $type === 'ET' || $type === 'CS') {
                $types[$i] = 'ON';
            } elseif ($type === 'L' || $type === 'R') {
                $strong = $type;
            } elseif ($type === 'EN' && $strong === 'L') {
                $types[$i] = 'L';
            }
        }

        // N1, N2: neutrals take the direction of the text either side when both sides agree, and the paragraph's
        // when they do not. Numbers count as right to left here.
        for ($i = 0; $i < $count; $i++) {
            if ($types[$i] !== 'ON') {
                continue;
            }

            $end = $i;

            while ($end < $count && $types[$end] === 'ON') {
                $end++;
            }

            $before = $i > 0 ? self::strongForNeutrals($types[$i - 1]) : $edge;
            $after = $end < $count ? self::strongForNeutrals($types[$end]) : $edge;
            $resolved = $before === $after ? $before : $edge;

            array_splice($types, $i, $end - $i, array_fill(0, $end - $i, $resolved));
            $i = $end;
        }

        // I1, I2: the levels.
        return array_map(fn (string $type) => match (true) {
            $paragraph === 0 && $type === 'L' => 0,
            $paragraph === 0 && $type === 'R' => 1,
            $paragraph === 0 => 2,
            $type === 'R' => 1,
            default => 2,
        }, $types);
    }

    private static function strongForNeutrals(string $type): string
    {
        return $type === 'L' ? 'L' : 'R';
    }

    /**
     * The character's bidirectional class, for the characters names and class labels use. Everything not listed is
     * a left-to-right letter, apart from punctuation and symbols, which are neutral.
     */
    private static function bidiClass(int $code): string
    {
        return match (true) {
            ($code >= 0x30 && $code <= 0x39) || ($code >= 0x06F0 && $code <= 0x06F9) => 'EN',
            ($code >= 0x0660 && $code <= 0x0669) || $code === 0x066B || $code === 0x066C => 'AN',
            $code === 0x2B || $code === 0x2D => 'ES',
            in_array($code, [0x2C, 0x2E, 0x2F, 0x3A, 0xA0, 0x060C], true) => 'CS',
            in_array($code, [0x23, 0x24, 0x25, 0xA2, 0xA3, 0xA4, 0xA5, 0xB0, 0xB1, 0x066A], true) => 'ET',
            $code === 0x200E => 'L',
            $code === 0x200F || ($code >= 0x0590 && $code <= 0x05FF) => 'R',
            ($code >= 0x0600 && $code <= 0x07BF) || ($code >= 0xFB50 && $code <= 0xFDFF) || ($code >= 0xFE70 && $code <= 0xFEFE) => 'AL',
            ($code >= 0x41 && $code <= 0x5A) || ($code >= 0x61 && $code <= 0x7A) => 'L',
            in_array($code, [0xAA, 0xB5, 0xBA], true) => 'L',
            ($code >= 0xC0 && $code < 0x2000 && $code !== 0xD7 && $code !== 0xF7) || $code >= 0x2E80 => 'L',
            default => 'ON',
        };
    }
}
