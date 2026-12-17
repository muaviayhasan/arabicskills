<?php

namespace Tests\Unit;

use App\Support\ArabicText;
use PHPUnit\Framework\TestCase;

/**
 * Arabic on the A4 QR card sheets: each letter takes its joined shape, and the line is put in the order it is drawn,
 * left to right. The expected shapes are the Unicode presentation forms; HarfBuzz gives the same shapes for these
 * words. Arabic is written here as code points, so it reads the same in any editor.
 */
class ArabicTextTest extends TestCase
{
    /** Muhammad: meem, hah, meem, dal. */
    private const MUHAMMAD = "\u{0645}\u{062D}\u{0645}\u{062F}";

    /** Muhammad drawn: dal final, meem medial, hah medial, meem initial. */
    private const MUHAMMAD_DRAWN = [0xFEAA, 0xFEE4, 0xFEA4, 0xFEE3];

    /** Ali: ain, lam, yeh. */
    private const ALI = "\u{0639}\u{0644}\u{064A}";

    /** Ali drawn: yeh final, lam medial, ain initial. */
    private const ALI_DRAWN = [0xFEF2, 0xFEE0, 0xFECB];

    public function test_letters_take_the_shape_of_where_they_stand_and_run_right_to_left(): void
    {
        $this->assertSame(self::MUHAMMAD_DRAWN, ArabicText::visualOrder(self::MUHAMMAD));
    }

    public function test_a_letter_that_does_not_join_the_next_one_starts_a_new_join(): void
    {
        // Aisha: ain, alef, yeh with hamza, sheen, teh marbuta. Alef never joins the letter after it.
        $this->assertSame(
            [0xFE94, 0xFEB8, 0xFE8B, 0xFE8E, 0xFECB],
            ArabicText::visualOrder("\u{0639}\u{0627}\u{0626}\u{0634}\u{0629}"),
        );
    }

    public function test_lam_and_alef_become_one_letter(): void
    {
        // Salam: seen, lam, alef, meem. The lam is joined to the seen, so the lam-alef is the final one.
        $this->assertSame([0xFEE1, 0xFEFC, 0xFEB3], ArabicText::visualOrder("\u{0633}\u{0644}\u{0627}\u{0645}"));

        // La on its own.
        $this->assertSame([0xFEFB], ArabicText::visualOrder("\u{0644}\u{0627}"));
    }

    public function test_urdu_and_persian_letters_join_too(): void
    {
        // Yasmin with Farsi yeh: yeh, alef, seen, meem, yeh, noon.
        $this->assertSame(
            [0xFEE6, 0xFBFF, 0xFEE4, 0xFEB3, 0xFE8E, 0xFBFE],
            ArabicText::visualOrder("\u{06CC}\u{0627}\u{0633}\u{0645}\u{06CC}\u{0646}"),
        );
    }

    public function test_vowel_marks_are_left_out(): void
    {
        // Muhammad with damma, fatha, fatha and shadda.
        $this->assertSame(self::MUHAMMAD_DRAWN, ArabicText::visualOrder("\u{0645}\u{064F}\u{062D}\u{064E}\u{0645}\u{064E}\u{0651}\u{062F}"));
    }

    public function test_arabic_words_in_an_english_line_run_right_to_left_in_their_place(): void
    {
        $this->assertSame(
            [...$this->codes('Ahmad '), ...self::MUHAMMAD_DRAWN, ...$this->codes(' Ali')],
            ArabicText::visualOrder('Ahmad '.self::MUHAMMAD.' Ali'),
        );

        $this->assertSame(
            [...$this->codes('Year 1 | '), ...self::ALI_DRAWN],
            ArabicText::visualOrder('Year 1 | '.self::ALI),
        );
    }

    public function test_an_arabic_line_runs_right_to_left_and_its_numbers_left_to_right(): void
    {
        $this->assertSame(
            [...self::ALI_DRAWN, ...$this->codes(' 12 '), ...self::MUHAMMAD_DRAWN],
            ArabicText::visualOrder(self::MUHAMMAD.' 12 '.self::ALI),
        );
    }

    public function test_brackets_in_arabic_face_the_other_way(): void
    {
        // Ali (A), with alef with hamza: the brackets are drawn as ( alef ) on the left of the line.
        $this->assertSame(
            [...$this->codes('('), 0xFE83, ...$this->codes(') '), ...self::ALI_DRAWN],
            ArabicText::visualOrder(self::ALI." (\u{0623})"),
        );
    }

    public function test_a_line_without_arabic_is_left_as_it_is(): void
    {
        $this->assertSame($this->codes('Username: AST123 (B)'), ArabicText::visualOrder('Username: AST123 (B)'));
    }

    public function test_a_shape_can_be_turned_back_into_the_letters_it_stands_for(): void
    {
        $this->assertSame([0x0644, 0x0627], ArabicText::logical(0xFEFC));
        $this->assertSame([0x0645], ArabicText::logical(0xFEE3));
        $this->assertSame([0x41], ArabicText::logical(0x41));
    }

    /** @return list<int> */
    private function codes(string $text): array
    {
        return array_map('mb_ord', mb_str_split($text));
    }
}
