<?php

namespace Tests\Feature;

use App\Livewire\Student\Exams\SkillExams;
use App\Models\Activity;
use App\Models\Exam;
use App\Models\Question;
use App\Models\Student;
use App\Models\StudentExam;
use App\Models\TakeExam;
use App\Support\ExamSkillStatus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The clock on a skill pauses while the student is away, and their work is
 * kept.
 *
 * A student opened Reading, left, and came back to find the clock had kept
 * counting, then to "Expired" with nothing recorded. The schools asked for the
 * clock to wait: a student who leaves at 38:00 and comes back ten minutes
 * later should find 38:00. The open page reports to the server, which charges
 * only the time between reports, and answers are saved as the student goes.
 */
class SkillClockTest extends TestCase
{
    use DatabaseTransactions;

    private Student $student;

    private StudentExam $attempt;

    /** @var list<Question> */
    private array $questions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $student = Student::query()
            ->whereNotNull('level_id')->whereNotNull('grade_id')->whereNotNull('school_id')
            ->first();

        if ($student === null) {
            $this->markTestSkipped('Need a placed student.');
        }

        $this->student = $student;

        $activity = Activity::create([
            'level_id' => $student->level_id,
            'grade_id' => $student->grade_id,
            'term' => 'Clock Round',
            'title' => 'Clock activity',
            'activity' => 'Body',
            'type' => 'reading',
        ]);

        foreach (range(1, 3) as $i) {
            $this->questions[] = Question::create([
                'activity_id' => $activity->id,
                'question' => "Question {$i}",
                'type' => 'true-false',
            ]);
        }

        $exam = Exam::create([
            'school_id' => $student->school_id,
            'grade_id' => $student->grade_id,
            'level_ids' => [$student->level_id],
            'term' => 'Clock Round',
            'status' => 'active',
            'reading_activities' => [$activity->id],
            'reading_time' => '00:40',
        ]);

        $this->attempt = StudentExam::create([
            'student_id' => $student->id,
            'exam_id' => $exam->id,
            'checked' => false,
        ]);

        // On a whole second: the stored times carry no fraction, so a frozen
        // fraction would take a second off every remaining-time figure.
        $this->freezeSecond();
    }

    /**
     * A skill the student opened and left: $secondsLeft on the clock as of
     * the page's last report, $seenAgo seconds ago. $away says whether the
     * page reported that it was being left.
     */
    private function leftWith(int $secondsLeft, bool $away = true, int $seenAgo = 600, string $column = 'reading_status'): void
    {
        $this->attempt->{$column} = [
            'status' => 'unattempted',
            'start_time' => now()->subHour()->format('Y-m-d H:i:s'),
            'remaining_seconds' => $secondsLeft,
            'last_seen_at' => now()->subSeconds($seenAgo)->format('Y-m-d H:i:s'),
            'away' => $away,
        ];
        $this->attempt->save();
    }

    /**
     * Reading as a paper opened before the clock could pause left it: a fixed
     * 40 minute window from $openedAt.
     */
    private function openedBeforeThePauseAt(Carbon $openedAt): void
    {
        $this->attempt->reading_status = [
            'status' => 'unattempted',
            'start_time' => $openedAt->format('Y-m-d H:i:s'),
            'end_time' => $openedAt->copy()->addMinutes(40)->format('Y-m-d H:i:s'),
        ];
        $this->attempt->save();
    }

    private function recordAnswer(Question $question, string $answer): void
    {
        TakeExam::create([
            'student_exam_id' => $this->attempt->id,
            'student_id' => $this->student->id,
            'question_id' => $question->id,
            'answer' => $answer,
            'type' => 'true-false',
        ]);
    }

    /** @param  array<int, string>  $answers  keyed by question id */
    private function autosave(array $answers, string $skill = 'reading', ?int $attemptId = null): TestResponse
    {
        $payload = ['exam_id' => $attemptId ?? $this->attempt->id, 'answer' => []];

        foreach ($answers as $questionId => $answer) {
            $payload['answer'][$questionId] = ['answer' => $answer, 'type' => 'true-false'];
        }

        return $this->actingAs($this->student, 'web')
            ->postJson("/student/exams/{$skill}/autosave", $payload);
    }

    private function report(bool $leaving = false, string $skill = 'reading', ?int $attemptId = null): TestResponse
    {
        return $this->actingAs($this->student, 'web')
            ->postJson("/student/exams/{$skill}/clock", [
                'exam_id' => $attemptId ?? $this->attempt->id,
                'leaving' => $leaving ? 1 : 0,
            ]);
    }

    private function readingStatus(): array
    {
        return $this->attempt->fresh()->reading_status;
    }

    private function openPaper(): TestResponse
    {
        return $this->actingAs($this->student, 'web')->get('/student/exams/reading-exam');
    }

    // ---- the clock ----------------------------------------------------------

    public function test_opening_a_skill_starts_its_clock_with_the_full_time(): void
    {
        $html = $this->openPaper()->assertOk()->getContent();

        $this->assertStringContainsString('data-remaining="2400"', $html);

        $status = $this->readingStatus();
        $this->assertSame(2400, $status['remaining_seconds']);
        $this->assertFalse($status['away']);

        // The page knows where to report and where to save.
        $this->assertStringContainsString('data-clock-url="'.route('student.exam-clock', 'reading').'"', $html);
        $this->assertStringContainsString('data-autosave-url="'.route('student.exam-autosave', 'reading').'"', $html);
    }

    /**
     * The schools' own example: leave at 38:00, come back ten minutes later,
     * and 38:00 is still on the clock.
     */
    public function test_time_away_is_not_charged(): void
    {
        $this->leftWith(38 * 60, away: true, seenAgo: 600);

        $this->openPaper()->assertOk()->assertSee('data-remaining="2280"', false);

        $status = $this->readingStatus();
        $this->assertSame(2280, $status['remaining_seconds']);
        $this->assertFalse($status['away'], 'back on the paper, so the clock runs again');
    }

    public function test_the_open_page_is_charged_the_time_between_its_reports(): void
    {
        $this->leftWith(38 * 60, away: false, seenAgo: 15);

        $this->report()->assertOk()->assertJson(['remaining' => 38 * 60 - 15]);

        $status = $this->readingStatus();
        $this->assertSame(38 * 60 - 15, $status['remaining_seconds']);
        $this->assertSame(now()->format('Y-m-d H:i:s'), $status['last_seen_at']);
    }

    public function test_leaving_stops_the_clock_until_the_student_comes_back(): void
    {
        $this->leftWith(38 * 60, away: false, seenAgo: 15);

        $this->report(leaving: true)->assertOk();
        $this->assertTrue($this->readingStatus()['away']);

        $this->travel(10)->minutes();

        $this->actingAs($this->student, 'web')
            ->get(route('student.exams'))
            ->assertOk()
            ->assertSee('Time left: 37:45');

        $this->openPaper()->assertOk()->assertSee('data-remaining="2265"', false);
    }

    /**
     * A page that goes without saying so, from a flat battery or a crash, is
     * charged no more than a page in a background tab could have been open
     * between reports.
     */
    public function test_a_page_that_vanished_without_reporting_is_charged_at_most_ninety_seconds(): void
    {
        $this->leftWith(38 * 60, away: false, seenAgo: 600);

        $this->openPaper()->assertOk()->assertSee('data-remaining="'.(38 * 60 - 90).'"', false);
    }

    public function test_a_paused_paper_keeps_its_time_however_long_the_student_is_away(): void
    {
        $this->leftWith(600, away: true, seenAgo: 3 * 3600);

        $this->actingAs($this->student, 'web')
            ->get(route('student.exams'))
            ->assertOk()
            ->assertSee('Waiting for you to submit')
            ->assertSee('Time left: 10:00');

        $this->assertSame('unattempted', $this->readingStatus()['status']);
    }

    public function test_every_skill_can_report_its_clock_speaking_included(): void
    {
        $this->leftWith(600, away: false, seenAgo: 10, column: 'speaking_status');

        $this->report(skill: 'speaking')->assertOk()->assertJson(['remaining' => 590]);
    }

    public function test_a_report_for_a_skill_not_yet_opened_is_refused(): void
    {
        $this->report()->assertStatus(409);

        $this->assertEmpty($this->attempt->fresh()->reading_status);
    }

    public function test_a_report_for_a_paper_already_handed_in_is_refused(): void
    {
        $this->leftWith(600);
        $this->attempt->reading_status = array_merge($this->readingStatus(), ['status' => 'attempted']);
        $this->attempt->save();

        $this->report()->assertStatus(409);

        $this->assertSame(600, $this->readingStatus()['remaining_seconds']);
    }

    public function test_a_report_for_another_students_attempt_is_refused(): void
    {
        $other = Student::query()->where('id', '!=', $this->student->id)->first();

        if ($other === null) {
            $this->markTestSkipped('Need a second student.');
        }

        $theirs = StudentExam::create(['student_id' => $other->id, 'exam_id' => $this->attempt->exam_id, 'checked' => false]);
        $theirs->reading_status = ['status' => 'unattempted', 'remaining_seconds' => 600, 'last_seen_at' => now()->format('Y-m-d H:i:s'), 'away' => true, 'start_time' => now()->format('Y-m-d H:i:s')];
        $theirs->save();

        $this->report(attemptId: $theirs->id)->assertNotFound();
    }

    // ---- when the time runs out ---------------------------------------------

    public function test_a_paper_whose_time_ran_out_hands_in_what_was_saved(): void
    {
        // 20 seconds left when the page last reported, five minutes ago, and
        // it never said it was leaving.
        $this->leftWith(20, away: false, seenAgo: 300);
        $this->recordAnswer($this->questions[0], 'T');

        $this->openPaper()
            ->assertRedirect(route('student.exams'))
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'have been handed in'));

        $status = $this->readingStatus();

        $this->assertSame('attempted', $status['status']);
        $this->assertTrue($status['timed_out']);
        $this->assertSame(
            now()->subSeconds(280)->format('Y-m-d H:i:s'),
            $status['attempted_at'],
            'handed in when the time ran out, not when the paper was next opened'
        );
    }

    public function test_a_paper_whose_time_ran_out_with_nothing_saved_expires(): void
    {
        $this->leftWith(20, away: false, seenAgo: 300);

        $this->openPaper()
            ->assertRedirect(route('student.exams'))
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'reopen'));

        $status = $this->readingStatus();

        $this->assertSame('expired', $status['status']);
        $this->assertTrue($status['timed_out']);
    }

    /**
     * A blank answer row is what a paper that auto-submits leaves behind. It
     * is not work, so it must not turn an empty paper into a handed-in one.
     */
    public function test_blank_saves_do_not_count_as_work_when_the_time_runs_out(): void
    {
        $this->leftWith(20, away: false, seenAgo: 300);
        $this->recordAnswer($this->questions[0], '');

        $this->openPaper();

        $this->assertSame('expired', $this->readingStatus()['status']);
    }

    public function test_the_list_closes_a_paper_whose_time_ran_out(): void
    {
        $this->leftWith(20, away: false, seenAgo: 300);
        $this->recordAnswer($this->questions[0], 'F');

        $this->actingAs($this->student, 'web')
            ->get(route('student.exams'))
            ->assertOk()
            ->assertSee('your saved answers were handed in')
            ->assertDontSee('Start Exam');

        $this->assertSame('attempted', $this->readingStatus()['status']);
    }

    // ---- papers opened before the clock could pause ---------------------------

    public function test_a_paper_opened_before_the_pause_carries_on_with_the_time_it_had(): void
    {
        $this->openedBeforeThePauseAt(now()->subMinutes(10));

        $this->openPaper()->assertOk()->assertSee('data-remaining="1800"', false);

        $status = $this->readingStatus();
        $this->assertSame(1800, $status['remaining_seconds']);
        $this->assertFalse($status['away']);
    }

    public function test_a_paper_opened_before_the_pause_whose_window_closed_hands_in_what_was_saved(): void
    {
        $this->openedBeforeThePauseAt(now()->subMinutes(50));
        $this->recordAnswer($this->questions[0], 'T');
        $due = $this->readingStatus()['end_time'];

        $this->openPaper()->assertRedirect(route('student.exams'));

        $status = $this->readingStatus();
        $this->assertSame('attempted', $status['status']);
        $this->assertSame($due, $status['attempted_at']);
    }

    // ---- saving answers -------------------------------------------------------

    public function test_an_answer_is_saved_without_handing_the_paper_in(): void
    {
        $this->leftWith(1800, away: false, seenAgo: 5);

        $this->autosave([$this->questions[0]->id => 'T'])
            ->assertOk()
            ->assertJson(['saved' => 1]);

        $this->assertSame(
            'T',
            TakeExam::where('student_exam_id', $this->attempt->id)
                ->where('question_id', $this->questions[0]->id)
                ->value('answer')
        );
        $this->assertSame('unattempted', $this->readingStatus()['status']);
    }

    public function test_a_later_save_changes_the_answer_rather_than_adding_one(): void
    {
        $this->leftWith(1800, away: false, seenAgo: 5);

        $this->autosave([$this->questions[0]->id => 'T'])->assertOk();
        $this->autosave([$this->questions[0]->id => 'F'])->assertOk();

        $rows = TakeExam::where('student_exam_id', $this->attempt->id)->get();

        $this->assertCount(1, $rows);
        $this->assertSame('F', $rows->first()->answer);
    }

    public function test_coming_back_opens_the_paper_as_it_was_left(): void
    {
        $this->leftWith(1800, away: false, seenAgo: 5);
        $this->autosave([$this->questions[1]->id => 'T'])->assertOk();

        $html = $this->openPaper()->assertOk()->getContent();

        $id = $this->questions[1]->id;
        $this->assertMatchesRegularExpression('/name="answer\['.$id.'\]\[answer\]" value="T"\s*checked/', $html);
    }

    public function test_a_save_is_refused_before_the_paper_is_opened(): void
    {
        $this->autosave([$this->questions[0]->id => 'T'])->assertStatus(409);

        $this->assertSame(0, TakeExam::where('student_exam_id', $this->attempt->id)->count());
    }

    public function test_a_save_is_refused_once_the_time_is_up(): void
    {
        // Ran out 110 seconds ago: 10 seconds left at a report two minutes ago.
        $this->leftWith(10, away: false, seenAgo: 120);

        $this->autosave([$this->questions[0]->id => 'T'])->assertStatus(409);

        $this->assertSame(0, TakeExam::where('student_exam_id', $this->attempt->id)->count());
    }

    /**
     * The last save a page sends as the student leaves can land a moment after
     * the time ran out. The work in it was done in time.
     */
    public function test_a_save_sent_as_the_time_ran_out_still_counts(): void
    {
        // Ran out 20 seconds ago.
        $this->leftWith(10, away: false, seenAgo: 30);

        $this->autosave([$this->questions[0]->id => 'T'])->assertOk();

        $this->assertSame(1, TakeExam::where('student_exam_id', $this->attempt->id)->count());
    }

    public function test_a_last_save_landing_after_the_clock_closed_an_empty_paper_hands_it_in(): void
    {
        $this->leftWith(10, away: false, seenAgo: 30);
        ExamSkillStatus::closeLapsed($this->attempt, 'reading_status');
        $this->assertSame('expired', $this->readingStatus()['status']);

        $this->autosave([$this->questions[0]->id => 'T'])->assertOk();

        $this->assertSame('attempted', $this->readingStatus()['status']);
    }

    public function test_a_paper_the_student_handed_in_is_never_written_to_again(): void
    {
        $this->leftWith(1800);
        $this->attempt->reading_status = array_merge($this->readingStatus(), ['status' => 'attempted']);
        $this->attempt->save();

        $this->autosave([$this->questions[0]->id => 'T'])->assertStatus(409);

        $this->assertSame(0, TakeExam::where('student_exam_id', $this->attempt->id)->count());
    }

    public function test_a_save_against_another_students_attempt_is_refused(): void
    {
        $other = Student::query()->where('id', '!=', $this->student->id)->first();

        if ($other === null) {
            $this->markTestSkipped('Need a second student.');
        }

        $theirs = StudentExam::create(['student_id' => $other->id, 'exam_id' => $this->attempt->exam_id, 'checked' => false]);
        $theirs->reading_status = ['status' => 'unattempted', 'remaining_seconds' => 600, 'last_seen_at' => now()->format('Y-m-d H:i:s'), 'away' => true, 'start_time' => now()->format('Y-m-d H:i:s')];
        $theirs->save();

        $this->autosave([$this->questions[0]->id => 'T'], 'reading', $theirs->id)->assertNotFound();

        $this->assertSame(0, TakeExam::where('student_exam_id', $theirs->id)->count());
    }

    /**
     * Photos are checked by the submit. A save that carried one would skip
     * that check, so it is refused outright.
     */
    public function test_a_save_carrying_a_file_is_refused(): void
    {
        $this->leftWith(1800, column: 'writing_status');

        $this->actingAs($this->student, 'web')
            ->post('/student/exams/writing/autosave', [
                'exam_id' => $this->attempt->id,
                'answer' => [$this->questions[0]->id => ['answer' => [UploadedFile::fake()->image('page.jpg')]]],
            ], ['Accept' => 'application/json'])
            ->assertStatus(422);

        $this->assertSame(0, TakeExam::where('student_exam_id', $this->attempt->id)->count());
    }

    public function test_typed_writing_is_saved_and_an_empty_box_keeps_pages_handed_in_before(): void
    {
        $this->leftWith(1800, column: 'writing_status');
        [$typed, $photographed] = $this->questions;

        TakeExam::create([
            'student_exam_id' => $this->attempt->id,
            'student_id' => $this->student->id,
            'question_id' => $photographed->id,
            'answer' => serialize(['page-one.jpg']),
            'type' => 'writing',
        ]);

        $this->actingAs($this->student, 'web')
            ->postJson('/student/exams/writing/autosave', [
                'exam_id' => $this->attempt->id,
                'answer' => [
                    $typed->id => ['answer' => 'My essay', 'type' => 'typing'],
                    $photographed->id => ['answer' => '', 'type' => 'typing'],
                ],
            ])
            ->assertOk();

        $answers = TakeExam::where('student_exam_id', $this->attempt->id)->pluck('answer', 'question_id');

        $this->assertSame('My essay', $answers[$typed->id]);
        $this->assertSame(serialize(['page-one.jpg']), $answers[$photographed->id]);
        $this->assertSame('unattempted', $this->attempt->fresh()->writing_status['status']);
    }

    public function test_recordings_are_not_saved_this_way(): void
    {
        $this->actingAs($this->student, 'web')
            ->postJson('/student/exams/speaking/autosave', ['exam_id' => $this->attempt->id])
            ->assertNotFound();
    }

    // ---- the exam list ----------------------------------------------------------

    public function test_the_list_says_a_skill_is_waiting_for_the_student_and_how_long_is_left(): void
    {
        $this->leftWith(30 * 60);

        $this->actingAs($this->student, 'web')
            ->get(route('student.exams'))
            ->assertOk()
            ->assertSee('Waiting for you to submit')
            ->assertSee('Time left: 30:00')
            ->assertSee('Continue')
            ->assertDontSee('In progress');
    }

    public function test_continue_goes_straight_back_to_the_paper(): void
    {
        $this->leftWith(30 * 60);

        Livewire::actingAs($this->student, 'web')
            ->test(SkillExams::class)
            ->call('attempt', 'reading', 'unattempted')
            ->assertRedirect(route('student.reading-exam'));
    }

    public function test_a_skill_not_yet_started_still_shows_its_instructions_first(): void
    {
        Livewire::actingAs($this->student, 'web')
            ->test(SkillExams::class)
            ->call('attempt', 'reading', 'unattempted')
            ->assertRedirect(route('student.exams-instructions', ['type' => 'reading']));
    }

    public function test_the_instructions_page_carries_no_timer_note(): void
    {
        // The school found the note confusing and asked for it to go.
        $this->actingAs($this->student, 'web')
            ->get(route('student.exams-instructions', ['type' => 'reading']))
            ->assertOk()
            ->assertDontSee('keeps running even if you leave the page');
    }
}
