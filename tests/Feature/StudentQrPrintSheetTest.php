<?php

namespace Tests\Feature;

use App\Livewire\Admin\Students\AllStudents;
use App\Models\Admin;
use App\Models\Grade;
use App\Models\Level;
use App\Models\School;
use App\Models\Section;
use App\Models\Student;
use App\Support\TrueTypeFont;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;
use ZipArchive;

/**
 * Download QRs puts one PDF in each class folder with all of the class's cards on A4 pages, nine to a page in name
 * order, so a school can print the class in one go and cut the cards out, instead of printing each SVG on its own.
 */
class StudentQrPrintSheetTest extends TestCase
{
    use DatabaseTransactions;

    private School $school;

    private Grade $grade;

    private Section $section;

    /** @var list<string> */
    private array $names = [
        'Zara Khan', 'Ahmad Shahram', 'Omar', 'Li Wei', 'Fatima Al Zahra Hussain', 'Noor Ul Ain Siddiqui',
        'Rashid Ahmad Yasir Ibrahim Abdullah Al Mansoori', 'Agnivesh Niranjan', 'Aisha Mohammed Ali',
        "Sean O'Brien-Smith", 'Bilal Hassan',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $school = School::query()->orderBy('id')->first();
        $grade = Grade::query()->whereNotNull('number')->orderBy('number')->first();
        $level = Level::query()->orderBy('number')->first();
        $admin = Admin::query()->first();

        if ($school === null || $grade === null || $level === null || $admin === null) {
            $this->markTestSkipped('Need a school, a numbered grade, a level and an admin.');
        }

        $this->school = $school;
        $this->grade = $grade;
        $this->section = Section::create(['grade_id' => $grade->id, 'school_id' => $school->id, 'name' => 'Print Sheet Qz']);

        foreach ($this->names as $i => $name) {
            Student::create([
                'name' => $name,
                'school_id' => $school->id,
                'grade_id' => $grade->id,
                'level_id' => $level->id,
                'section_id' => $this->section->id,
                'registration' => 'QZ'.(700 + $i),
                'user_name' => 'AST'.(880700 + $i),
                'password' => 'pw'.(100 + $i),
                'year' => date('Y'),
            ]);
        }

        $admin->school_id = null;
        $this->actingAs($admin, 'admin');
    }

    /**
     * The class's ZIP, as the admin downloads it: each entry's content by its path.
     *
     * @return array<string, string>
     */
    private function download(): array
    {
        $component = Livewire::test(AllStudents::class)
            ->set('school_id', $this->school->id)
            ->set('grade_id', $this->grade->id)
            ->set('section', $this->section->name)
            ->call('downloadQrsZip');

        $path = tempnam(sys_get_temp_dir(), 'qrzip');
        file_put_contents($path, base64_decode(data_get($component->effects, 'download.content')));

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true, 'the download is a ZIP');

        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }

        $zip->close();
        unlink($path);

        return $entries;
    }

    private function folder(): string
    {
        return $this->grade->name.'/'.$this->section->name;
    }

    /**
     * Each page's drawing, uncompressed, in page order.
     *
     * @return list<string>
     */
    private function pages(string $pdf): array
    {
        preg_match_all('/stream\n(.*?)\nendstream/s', $pdf, $streams);

        return array_map(fn (string $stream) => gzuncompress($stream), $streams[1]);
    }

    public function test_each_class_folder_gets_one_a4_print_file_beside_the_cards(): void
    {
        $entries = $this->download();
        $folder = $this->folder();

        $pdfs = array_values(array_filter(array_keys($entries), fn ($name) => str_ends_with($name, '.pdf')));
        $svgs = array_filter(array_keys($entries), fn ($name) => str_starts_with($name, $folder.'/') && str_ends_with($name, '.svg'));

        $this->assertSame([$folder.'/A4 print - '.str_replace('/', ' ', $folder).'.pdf'], $pdfs);
        $this->assertCount(count($this->names), $svgs, 'the cards are still there one by one');
        $this->assertStringStartsWith('%PDF-1.4', $entries[$pdfs[0]]);
        $this->assertStringEndsWith("%%EOF\n", $entries[$pdfs[0]]);
        $this->assertStringNotContainsString('/FontFile2', $entries[$pdfs[0]], 'no font is embedded for English names');
    }

    public function test_arabic_names_print_in_arabic_with_their_letters_joined(): void
    {
        $this->section = Section::create(['grade_id' => $this->grade->id, 'school_id' => $this->school->id, 'name' => 'Print Sheet Ar']);

        Student::create([
            // Muhammad Ali.
            'name' => "\u{0645}\u{062D}\u{0645}\u{062F} \u{0639}\u{0644}\u{064A}",
            'school_id' => $this->school->id,
            'grade_id' => $this->grade->id,
            'level_id' => Level::query()->orderBy('number')->value('id'),
            'section_id' => $this->section->id,
            'registration' => 'QZ799',
            'user_name' => 'AST880799',
            'password' => 'pw199',
            'year' => date('Y'),
        ]);

        $pdf = $this->printFile();
        $this->assertWellFormed($pdf);
        $this->assertStringContainsString('/BaseFont /QRCRDB+NotoSansArabic-Bold', $pdf);
        $this->assertStringContainsString('/FontFile2', $pdf);

        $page = $this->pages($pdf)[0];
        $font = TrueTypeFont::load(resource_path('fonts/NotoSansArabic-Bold.ttf'));
        $glyphs = fn (array $codes) => preg_quote('<'.implode('', array_map(fn (int $code) => sprintf('%04X', $font->glyph($code)), $codes)).'> Tj', '/');
        $at = '[\d.]+ Tf [\d.]+ Tz [\d.]+ [\d.]+ Td ';

        // Drawn left to right: Ali, a space, then Muhammad, each letter in its joined shape.
        $this->assertMatchesRegularExpression(
            '/BT \/F4 '.$at.$glyphs([0xFEF2, 0xFEE0, 0xFECB]).' ET\nBT \/F2 '.$at.'\( \) Tj ET\nBT \/F4 '.$at.$glyphs([0xFEAA, 0xFEE4, 0xFEA4, 0xFEE3]).' ET\n/',
            $page,
        );
        $this->assertStringNotContainsString('?', $page);
    }

    public function test_the_print_file_has_nine_cards_to_an_a4_page_in_name_order(): void
    {
        $pdf = $this->download()[$this->folder().'/A4 print - '.str_replace('/', ' ', $this->folder()).'.pdf'];

        $this->assertStringContainsString('/Count 2', $pdf);
        $this->assertSame(2, substr_count($pdf, '/MediaBox [0 0 595.28 841.89]'), 'both pages are A4');

        $pages = $this->pages($pdf);
        $this->assertSame([9, 2], array_map(fn ($page) => substr_count($page, '(Username: '), $pages));
        $this->assertStringContainsString('Page 1 of 2', $pages[0]);
        $this->assertStringContainsString('Page 2 of 2', $pages[1]);

        // The bold rows are the names. A long name is wrapped over two rows, so the first row of each card is
        // taken: it is the one right after the previous card's cut lines.
        $firstRows = [];
        foreach ($pages as $page) {
            foreach (explode("Q\n", $page) as $card) {
                if (preg_match('/\/F2 [\d.]+ Tf [\d.]+ Tz [\d.]+ [\d.]+ Td \((.*?)\) Tj/', $card, $m)) {
                    $firstRows[] = stripslashes($m[1]);
                }
            }
        }

        $sorted = $this->names;
        natcasesort($sorted);

        $this->assertSame(
            array_map(fn ($name) => strtok($name, ' '), array_values($sorted)),
            array_map(fn ($row) => strtok($row, ' '), $firstRows),
        );
    }

    public function test_the_print_file_is_a_well_formed_pdf(): void
    {
        $this->assertWellFormed($this->printFile());
    }

    private function printFile(): string
    {
        return $this->download()[$this->folder().'/A4 print - '.str_replace('/', ' ', $this->folder()).'.pdf'];
    }

    private function assertWellFormed(string $pdf): void
    {
        // Every object sits where the cross-reference table says, so readers open it without repairing it.
        $this->assertSame(1, preg_match('/startxref\n(\d+)\n%%EOF\n$/', $pdf, $start));
        $xref = (int) $start[1];
        $this->assertSame('xref', substr($pdf, $xref, 4));

        $this->assertSame(1, preg_match('/^xref\n0 (\d+)\n/', substr($pdf, $xref), $header));
        $table = substr($pdf, $xref + strlen($header[0]), (int) $header[1] * 20);
        $rows = str_split($table, 20);

        $this->assertSame('0000000000 65535 f ', rtrim($rows[0], "\n"));

        foreach (array_slice($rows, 1) as $number => $row) {
            $offset = (int) substr($row, 0, 10);
            $this->assertStringStartsWith(($number + 1).' 0 obj', substr($pdf, $offset, 20));
        }

        // Each page's drawing, and each embedded font, is exactly as long as it says.
        preg_match_all('/<< \/Length (\d+)(?: \/Length1 \d+)? \/Filter \/FlateDecode >>\nstream\n/', $pdf, $lengths, PREG_OFFSET_CAPTURE);
        foreach ($lengths[1] as $i => [$length]) {
            $start = $lengths[0][$i][1] + strlen($lengths[0][$i][0]);
            $this->assertSame("\nendstream", substr($pdf, $start + (int) $length, 10));
        }
    }
}
