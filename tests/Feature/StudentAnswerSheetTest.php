<?php

namespace Tests\Feature;

use App\Livewire\Admin\Students\AllStudents;
use App\Models\Admin;
use App\Models\Grade;
use App\Models\Level;
use App\Models\School;
use App\Models\Section;
use App\Models\Student;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Download Answer Sheets gives one PDF with an A4 answer sheet for each student in the list, in name order: the
 * paper's title and instructions, the logo, and the student's own QR login code and details at the top, ruled lines
 * for the answer below.
 */
class StudentAnswerSheetTest extends TestCase
{
    use DatabaseTransactions;

    private School $school;

    private Grade $grade;

    private Section $section;

    /** @var array<string, Student> by user name */
    private array $students = [];

    /** @var list<string> */
    private array $names = ['Zara Khan', 'Ahmad Shahram', 'Omar', 'Rashid Ahmad Yasir Ibrahim Abdullah Al Mansoori Bin Khalifa'];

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
        $this->section = Section::create(['grade_id' => $grade->id, 'school_id' => $school->id, 'name' => 'Answer Sheet Qz']);

        foreach ($this->names as $i => $name) {
            $this->addStudent($name, $i);
        }

        $admin->school_id = null;
        $this->actingAs($admin, 'admin');

        // The login links carry their expiry time, so the codes are only the same if the clock stands still.
        $this->freezeTime();
    }

    private function addStudent(string $name, int $i): Student
    {
        $student = Student::create([
            'name' => $name,
            'school_id' => $this->school->id,
            'grade_id' => $this->grade->id,
            'level_id' => Level::query()->orderBy('number')->value('id'),
            'section_id' => $this->section->id,
            'registration' => 'QZA'.(500 + $i),
            'user_name' => 'AST881'.(500 + $i),
            'password' => 'pw'.(500 + $i),
            'year' => date('Y'),
        ]);

        return $this->students[$student->user_name] = $student;
    }

    /**
     * The download as the admin gets it, filtered to the test class.
     *
     * @return array{name: string, pdf: string}
     */
    private function download(): array
    {
        $component = Livewire::test(AllStudents::class)
            ->set('school_id', $this->school->id)
            ->set('grade_id', $this->grade->id)
            ->set('section', $this->section->name)
            ->call('downloadAnswerSheets');

        return [
            'name' => (string) data_get($component->effects, 'download.name'),
            'pdf' => base64_decode((string) data_get($component->effects, 'download.content')),
        ];
    }

    /**
     * Each page's drawing, uncompressed, in the order the page tree lists the pages.
     *
     * @return list<string>
     */
    private function pages(string $pdf): array
    {
        $this->assertSame(1, preg_match('/\/Kids \[([^\]]*)\]/', $pdf, $kids));
        preg_match_all('/(\d+) 0 R/', $kids[1], $pageNumbers);

        return array_map(function (string $page) use ($pdf) {
            $this->assertSame(1, preg_match('/\n'.$page.' 0 obj\n<<[^\n]* \/Contents (\d+) 0 R >>/', $pdf, $contents));
            $this->assertSame(1, preg_match('/\n'.$contents[1].' 0 obj\n<< \/Length (\d+) \/Filter \/FlateDecode >>\nstream\n/', $pdf, $stream, PREG_OFFSET_CAPTURE));

            return gzuncompress(substr($pdf, $stream[0][1] + strlen($stream[0][0]), (int) $stream[1][0]));
        }, $pageNumbers[1]);
    }

    /**
     * The QR code drawn on a page, read back from its squares: the dark squares' positions, row then column.
     *
     * @return list<string>
     */
    private function codeOn(string $page): array
    {
        preg_match_all('/^([\d.]+) ([\d.]+) ([\d.]+) ([\d.]+) re$/m', $page, $rects, PREG_SET_ORDER);
        $this->assertNotEmpty($rects, 'the page has a code');

        // The square size from the code's whole width, as each position is rounded to a hundredth of a point.
        $left = min(array_map(fn ($rect) => (float) $rect[1], $rects));
        $span = max(array_map(fn ($rect) => (float) $rect[1] + (float) $rect[3], $rects)) - $left;
        $module = $span / round($span / (float) $rects[0][4]);
        $top = max(array_map(fn ($rect) => (float) $rect[2] + (float) $rect[4], $rects));

        $squares = [];
        foreach ($rects as [, $x, $y, $width]) {
            $row = (int) round(($top - (float) $y - $module) / $module);
            $column = (int) round(((float) $x - $left) / $module);

            for ($i = 0; $i < (int) round((float) $width / $module); $i++) {
                $squares[] = $row.','.($column + $i);
            }
        }

        sort($squares);

        return $squares;
    }

    /**
     * The dark squares of the code for a student's login link, as codeOn() gives them.
     *
     * @return list<string>
     */
    private function codeFor(Student $student): array
    {
        $url = URL::temporarySignedRoute('student.qr-login', now()->addDays(30), ['student' => $student->id]);
        $matrix = Encoder::encode($url, ErrorCorrectionLevel::M(), Encoder::DEFAULT_BYTE_MODE_ECODING)->getMatrix();

        $squares = [];
        for ($y = 0; $y < $matrix->getHeight(); $y++) {
            for ($x = 0; $x < $matrix->getWidth(); $x++) {
                if ($matrix->get($x, $y) === 1) {
                    $squares[] = $y.','.$x;
                }
            }
        }

        sort($squares);

        return $squares;
    }

    private function userNameOn(string $page): string
    {
        $this->assertSame(1, preg_match('/\(Username: (AST\d+)\) Tj/', $page, $match));

        return $match[1];
    }

    public function test_the_button_sits_right_after_download_qrs(): void
    {
        Livewire::test(AllStudents::class)
            ->assertSeeHtmlInOrder(['wire:click="downloadQrsZip"', 'wire:click="downloadAnswerSheets"'])
            ->assertSeeInOrder(['Download QRs', 'Download Answer Sheets']);
    }

    public function test_each_student_in_the_list_gets_one_a4_sheet_in_name_order(): void
    {
        ['name' => $name, 'pdf' => $pdf] = $this->download();

        $this->assertStringStartsWith('answer_sheets_', $name);
        $this->assertStringEndsWith('.pdf', $name);
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);

        $pages = $this->pages($pdf);
        $this->assertCount(count($this->names), $pages);
        $this->assertStringContainsString('/Count '.count($this->names), $pdf);
        $this->assertSame(count($this->names), substr_count($pdf, '/MediaBox [0 0 595.28 841.89]'), 'every page is A4');

        $sorted = $this->names;
        natcasesort($sorted);

        $this->assertSame(
            array_values($sorted),
            array_map(fn (string $page) => $this->students[$this->userNameOn($page)]->name, $pages),
        );
    }

    public function test_each_sheet_has_the_students_own_login_code_and_details(): void
    {
        foreach ($this->pages($this->download()['pdf']) as $page) {
            $student = $this->students[$this->userNameOn($page)];

            $this->assertSame($this->codeFor($student), $this->codeOn($page), 'the code opens '.$student->name.'\'s login link');
            $this->assertStringContainsString('(Password: '.$student->password.') Tj', $page);

            if (preg_match('/^[\x20-\x7E]+$/', $this->school->name)) {
                $school = strtr(trim($this->school->name), ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
                $this->assertStringContainsString('('.$school.') Tj', $page);
            }
        }
    }

    public function test_each_sheet_has_the_title_instructions_logo_and_ruled_lines(): void
    {
        $pdf = $this->download()['pdf'];

        foreach ($this->pages($pdf) as $page) {
            foreach ([
                'AST Assessment Benchmark', 'Writing Expression', '40 Minutes',
                'Scan the QR code provided to access the questions.',
                'Any additional sheets must be stapled or attached to the main sheet.',
            ] as $text) {
                $this->assertStringContainsString('('.$text.') Tj', $page);
            }

            $this->assertStringContainsString(' cm /Im1 Do Q', $page, 'the logo is drawn');
            $this->assertGreaterThanOrEqual(35, preg_match_all('/^[\d.]+ [\d.]+ m [\d.]+ [\d.]+ l S$/m', $page), 'the page is ruled');
        }

        // The logo goes in once, however many sheets show it.
        $this->assertSame(1, preg_match_all('/\/Subtype \/Image \/Width \d+ \/Height \d+ \/ColorSpace \/DeviceRGB/', $pdf));
    }

    public function test_a_long_name_wraps_and_pushes_the_lines_down_instead_of_running_into_them(): void
    {
        $pages = $this->pages($this->download()['pdf']);

        // How high the label's lowest line sits: the label is the text right of the logo, over 400pt across.
        $labelBottom = fn (string $page) => min(array_map(
            fn (array $td) => (float) $td[2],
            array_filter(
                preg_match_all('/ Tz ([\d.]+) ([\d.]+) Td /', $page, $m, PREG_SET_ORDER) ? $m : [],
                fn (array $td) => (float) $td[1] > 400,
            ),
        ));
        $firstRule = fn (string $page) => preg_match('/^[\d.]+ ([\d.]+) m [\d.]+ [\d.]+ l S$/m', $page, $m) ? (float) $m[1] : 0.0;

        $long = collect($pages)->first(fn ($page) => str_contains($page, '(Rashid '));
        $short = collect($pages)->first(fn ($page) => str_contains($page, '(Omar) Tj'));

        // Every word of the name is there, over more than one line.
        $nameRows = preg_match_all('/\/F2 [\d.]+ Tf [\d.]+ Tz [\d.]+ [\d.]+ Td \(([^)]*)\) Tj/', $long, $rows) ? $rows[1] : [];
        $this->assertStringContainsString('Rashid Ahmad Yasir Ibrahim Abdullah Al Mansoori Bin Khalifa', implode(' ', $nameRows));

        $this->assertLessThan($firstRule($short), $firstRule($long), 'the ruling starts lower under a longer label');
        $this->assertGreaterThan($firstRule($long), $labelBottom($long), 'no label line is under the first ruled line');
    }

    public function test_an_arabic_name_prints_in_arabic_clear_of_the_line_under_it(): void
    {
        $student = $this->addStudent("\u{0645}\u{062D}\u{0645}\u{062F} \u{0639}\u{0644}\u{064A}", 9); // Muhammad Ali.

        $pdf = $this->download()['pdf'];
        $this->assertWellFormed($pdf);
        $this->assertStringContainsString('/BaseFont /QRCRDB+NotoSansArabic-Bold', $pdf);

        $page = collect($this->pages($pdf))->first(fn ($page) => $this->userNameOn($page) === $student->user_name);
        $this->assertStringNotContainsString('?', $page);

        // The name's baseline, then the Username line's: far enough apart for the Arabic letters' tails.
        $this->assertSame(1, preg_match('/BT \/F4 ([\d.]+) Tf [\d.]+ Tz [\d.]+ ([\d.]+) Td <[0-9A-F]+> Tj ET\n/', $page, $name));
        $this->assertSame(1, preg_match('/BT \/F1 ([\d.]+) Tf [\d.]+ Tz [\d.]+ ([\d.]+) Td \(Username: /', $page, $under));
        $this->assertGreaterThanOrEqual(
            (float) $name[1] * 0.55 + (float) $under[1] - 0.02,
            (float) $name[2] - (float) $under[2],
        );
    }

    public function test_the_file_is_a_well_formed_pdf(): void
    {
        $this->assertWellFormed($this->download()['pdf']);
    }

    public function test_an_empty_list_says_so_instead_of_downloading_an_empty_file(): void
    {
        $component = Livewire::test(AllStudents::class)
            ->set('school_id', $this->school->id)
            ->set('searchWord', 'no student is called this zq')
            ->call('downloadAnswerSheets')
            ->assertDispatched('swal:toast', title: 'No students match the current filters.', icon: 'warning');

        $this->assertNull(data_get($component->effects, 'download'));
    }

    private function assertWellFormed(string $pdf): void
    {
        // Every object sits where the cross-reference table says, so readers open it without repairing it.
        $this->assertSame(1, preg_match('/startxref\n(\d+)\n%%EOF\n$/', $pdf, $start));
        $xref = (int) $start[1];
        $this->assertSame('xref', substr($pdf, $xref, 4));

        $this->assertSame(1, preg_match('/^xref\n0 (\d+)\n/', substr($pdf, $xref), $header));
        $rows = str_split(substr($pdf, $xref + strlen($header[0]), (int) $header[1] * 20), 20);

        $this->assertSame('0000000000 65535 f ', rtrim($rows[0], "\n"));

        foreach (array_slice($rows, 1) as $number => $row) {
            $this->assertStringStartsWith(($number + 1).' 0 obj', substr($pdf, (int) substr($row, 0, 10), 20));
        }

        // Every stream, the logo's included, is exactly as long as it says.
        $this->assertGreaterThan(0, preg_match_all('/\/Length (\d+)(?: \/Length1 \d+)?(?: \/Filter \/FlateDecode)? >>\nstream\n/', $pdf, $lengths, PREG_OFFSET_CAPTURE));
        foreach ($lengths[1] as $i => [$length]) {
            $start = $lengths[0][$i][1] + strlen($lengths[0][$i][0]);
            $this->assertSame("\nendstream", substr($pdf, $start + (int) $length, 10));
        }
    }
}
