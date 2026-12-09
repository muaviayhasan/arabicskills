<?php

namespace Tests\Feature;

use App\Livewire\Admin\ExamCheck\StudentExamDetails;
use App\Livewire\Student\Exams\SkillExams;
use App\Models\Activity;
use App\Models\Admin;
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
 * The clock on a skill keeps running when the student leaves, and their work
 * is kept.
 *
 * A student opened Reading, left, and came back to find the clock had kept
 * counting, then to "Expired" with nothing recorded: answers were only
 * written on Submit, and the list still offered "Start Exam" for a skill
 * whose clock was running. The clock still does not pause, since a paused
 * clock lets a student step away and look the answers up, but the answers
 * are saved as they go, the list says a skill is in progress, and a clock
 * that runs out while the student is away hands in what was saved.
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
     * The state Reading is in once the student has opened it at $openedAt and
     * left: still unattempted, with its 40 minute clock running.
     */
    private function openedReadingAt(Carbon $openedAt, string $column = 'reading_status'): void
    {
        $this->attempt->{$column} = [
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

    private function readingStatus(): array
    {
        return $this->attempt->fresh()->reading_status;
    }

    public function test_an_answer_is_saved_without_handing_the_paper_in(): void
    {
        $this->openedReadingAt(now()->subMinutes(5));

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
        $this->openedReadingAt(now()->subMinutes(5));

        $this->autosave([$this->questions[0]->id => 'T'])->assertOk();
        $this->autosave([$this->questions[0]->id => 'F'])->assertOk();

        $rows = TakeExam::where('student_exam_id', $this->attempt->id)->get();

        $this->assertCount(1, $rows);
        $this->assertSame('F', $rows->first()->answer);
    }

    public function test_coming_back_with_time_left_opens_the_paper_as_it_was_left(): void
    {
        $this->openedReadingAt(now()->subMinutes(10));
        $before = $this->readingStatus();

        $this->autosave([$this->questions[1]->id => 'T'])->assertOk();

        $html = $this->actingAs($this->student, 'web')
            ->get('/student/exams/reading-exam')
            ->assertOk()
            ->getContent();

        // The clock carries on from where it was, not from the top.
        $this->assertStringContainsString('data-remaining="1800"', $html);
        $this->assertSame($before['end_time'], $this->readingStatus()['end_time']);

        // And what they had answered is still answered.
        $id = $this->questions[1]->id;
        $this->assertMatchesRegularExpression('/name="answer\['.$id.'\]\[answer\]" value="T"\s*checked/', $html);

        // The page knows where to send the next save.
        $this->assertStringContainsString(
            'data-autosave-url="'.route('student.exam-autosave', 'reading').'"',
            $html
        );
    }

    public function test_coming_back_after_the_time_ran_out_hands_in_what_was_saved(): void
    {
        $this->openedReadingAt(now()->subMinutes(50));
        $this->recordAnswer($this->questions[0], 'T');
        $due = $this->readingStatus()['end_time'];

        $this->actingAs($this->student, 'web')
            ->get('/student/exams/reading-exam')
            ->assertRedirect(route('student.exams'))
            ->assertSessionHas('error', 'The time for this part has ended, and it has been handed in.');

        $status = $this->readingStatus();

        $this->assertSame('attempted', $status['status']);
        $this->assertTrue($status['timed_out']);
        $this->assertSame($due, $status['attempted_at'], 'handed in when it was due, not when it was next opened');
        $this->assertSame('T', TakeExam::where('student_exam_id', $this->attempt->id)->value('answer'));
    }

    public function test_coming_back_after_the_time_ran_out_with_nothing_saved_expires_it(): void
    {
        $this->openedReadingAt(now()->subMinutes(50));

        // The student is told what a student with saved answers is told:
        // only the admin pages say the paper ran out empty.
        $this->actingAs($this->student, 'web')
            ->get('/student/exams/reading-exam')
            ->assertRedirect(route('student.exams'))
            ->assertSessionHas('error', 'The time for this part has ended, and it has been handed in.');

        $status = $this->readingStatus();

        $this->assertSame('expired', $status['status']);
        $this->assertTrue($status['timed_out']);
    }

    /**
     * Schools that saw "Expired" on a card complained, though the paper ran
     * out because the student left it. The student list shows a paper the
     * clock closed empty as finished, and only the admin pages say it
     * expired, which is where it can be reopened.
     */
    public function test_students_never_see_that_a_skill_expired(): void
    {
        $this->openedReadingAt(now()->subMinutes(50));

        $this->actingAs($this->student, 'web')
            ->get(route('student.exams'))
            ->assertOk()
            ->assertSee('Completed')
            ->assertSee('All skills completed!')
            ->assertDontSee('Start Exam')
            ->assertDontSee('Expired')
            ->assertDontSee('Time ran out')
            ->assertDontSee('reopen');

        $this->assertSame('expired', $this->readingStatus()['status']);
    }

    public function test_the_admin_page_still_says_the_skill_expired(): void
    {
        $this->openedReadingAt(now()->subMinutes(50));
        ExamSkillStatus::closeLapsed($this->attempt, 'reading_status');

        $admin = Admin::query()->first();

        if ($admin === null) {
            $this->markTestSkipped('Need an admin.');
        }

        $admin->school_id = null;
        config(['admin_permissions' => ['results' => ['view' => 1, 'add' => 1, 'edit' => 1, 'delete' => 1]]]);
        $this->actingAs($admin, 'admin');

        Livewire::test(StudentExamDetails::class, ['exam_id' => $this->attempt->id])
            ->assertOk()
            ->assertSeeHtml('<span class="badge bg-danger">Expired</span>');
    }

    public function test_students_are_told_an_exam_has_closed_rather_than_expired(): void
    {
        $this->attempt->Exam->update(['status' => 'expired']);

        $component = Livewire::actingAs($this->student, 'web')->test(SkillExams::class);

        if ($component->get('latestExam') !== null) {
            $this->markTestSkipped('The student has another exam open in this database.');
        }

        $component->assertSee('Exam finished')
            ->assertSee('Closed')
            ->assertDontSee('Expired');
    }

    /**
     * A blank answer row is what a paper that auto-submits leaves behind. It
     * is not work, so it must not turn an empty paper into a handed-in one.
     */
    public function test_blank_saves_do_not_count_as_work_when_the_time_runs_out(): void
    {
        $this->openedReadingAt(now()->subMinutes(50));
        $this->recordAnswer($this->questions[0], '');

        $this->actingAs($this->student, 'web')->get('/student/exams/reading-exam');

        $this->assertSame('expired', $this->readingStatus()['status']);
    }

    public function test_a_save_is_refused_before_the_paper_is_opened(): void
    {
        $this->autosave([$this->questions[0]->id => 'T'])->assertStatus(409);

        $this->assertSame(0, TakeExam::where('student_exam_id', $this->attempt->id)->count());
    }

    public function test_a_save_is_refused_once_the_time_is_up(): void
    {
        $this->openedReadingAt(now()->subMinutes(41));

        $this->autosave([$this->questions[0]->id => 'T'])->assertStatus(409);

        $this->assertSame(0, TakeExam::where('student_exam_id', $this->attempt->id)->count());
    }

    /**
     * The last save a page sends as the student leaves can land a moment after
     * the deadline. The work in it was done in time.
     */
    public function test_a_save_sent_at_the_deadline_still_counts(): void
    {
        $this->openedReadingAt(now()->subMinutes(40)->subSeconds(10));

        $this->autosave([$this->questions[0]->id => 'T'])->assertOk();

        $this->assertSame(1, TakeExam::where('student_exam_id', $this->attempt->id)->count());
    }

    public function test_a_last_save_landing_after_the_clock_closed_an_empty_paper_hands_it_in(): void
    {
        $this->openedReadingAt(now()->subMinutes(40)->subSeconds(10));
        ExamSkillStatus::closeLapsed($this->attempt, 'reading_status');
        $this->assertSame('expired', $this->readingStatus()['status']);

        $this->autosave([$this->questions[0]->id => 'T'])->assertOk();

        $this->assertSame('attempted', $this->readingStatus()['status']);
    }

    public function test_a_paper_the_student_handed_in_is_never_written_to_again(): void
    {
        $this->openedReadingAt(now()->subMinutes(5));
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

        $theirs = StudentExam::create([
            'student_id' => $other->id,
            'exam_id' => $this->attempt->exam_id,
            'checked' => false,
        ]);
        $theirs->reading_status = [
            'status' => 'unattempted',
            'start_time' => now()->subMinutes(5)->format('Y-m-d H:i:s'),
            'end_time' => now()->addMinutes(35)->format('Y-m-d H:i:s'),
        ];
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
        $this->openedReadingAt(now()->subMinutes(5), 'writing_status');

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
        $this->openedReadingAt(now()->subMinutes(5), 'writing_status');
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

    public function test_the_list_says_a_skill_is_waiting_for_the_student_and_how_long_is_left(): void
    {
        $this->openedReadingAt(now()->subMinutes(10));

        $this->actingAs($this->student, 'web')
            ->get(route('student.exams'))
            ->assertOk()
            ->assertSee('Waiting for you to submit')
            ->assertSee('30 minutes left')
            ->assertSee('Continue');
    }

    /**
     * For a few hours on 8 December the clock paused while the student was
     * away, and kept the time left instead of an end time. Those papers carry
     * on from the time they had at the page's last report, rather than start
     * again with the full time.
     */
    private function openedWhileTheClockPaused(int $secondsLeft, int $seenAgo): void
    {
        $this->attempt->reading_status = [
            'status' => 'unattempted',
            'start_time' => now()->subHour()->format('Y-m-d H:i:s'),
            'remaining_seconds' => $secondsLeft,
            'last_seen_at' => now()->subSeconds($seenAgo)->format('Y-m-d H:i:s'),
            'away' => true,
        ];
        $this->attempt->save();
    }

    public function test_a_paper_opened_while_the_clock_paused_carries_on_from_its_time_left(): void
    {
        $this->openedWhileTheClockPaused(1200, seenAgo: 300);

        $this->actingAs($this->student, 'web')
            ->get('/student/exams/reading-exam')
            ->assertOk()
            ->assertSee('data-remaining="900"', false);

        $this->assertSame(now()->addSeconds(900)->format('Y-m-d H:i:s'), $this->readingStatus()['end_time']);
    }

    public function test_a_paper_opened_while_the_clock_paused_whose_time_has_gone_hands_in_what_was_saved(): void
    {
        $this->openedWhileTheClockPaused(60, seenAgo: 600);
        $this->recordAnswer($this->questions[0], 'T');

        $this->actingAs($this->student, 'web')
            ->get('/student/exams/reading-exam')
            ->assertRedirect(route('student.exams'));

        $status = $this->readingStatus();
        $this->assertSame('attempted', $status['status']);
        $this->assertSame(now()->subSeconds(540)->format('Y-m-d H:i:s'), $status['attempted_at']);
    }

    public function test_the_list_closes_a_skill_whose_time_ran_out_while_the_student_was_away(): void
    {
        $this->openedReadingAt(now()->subMinutes(50));
        $this->recordAnswer($this->questions[0], 'F');

        $this->actingAs($this->student, 'web')
            ->get(route('student.exams'))
            ->assertOk()
            ->assertSee('Completed')
            ->assertDontSee('Start Exam')
            // A completed skill carries no notes: the schools found them confusing.
            ->assertDontSee('your saved answers were handed in')
            ->assertDontSee('Some questions were left unanswered');

        $this->assertSame('attempted', $this->readingStatus()['status']);
    }

    public function test_continue_goes_straight_back_to_the_paper(): void
    {
        $this->openedReadingAt(now()->subMinutes(10));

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
