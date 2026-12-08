<?php

namespace App\Livewire\Student\Concerns;

use App\Models\Exam;
use App\Support\ExamSkillStatus;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Redirector;

/**
 * The clock every skill paper runs on.
 *
 * It starts the first time the student opens the skill and does not stop:
 * leaving the page, closing the browser or losing the connection all leave it
 * running. A clock that paused would let a student step away, look the
 * answers up and come back to the time they left, and the server cannot tell
 * a flat battery from a deliberate exit.
 *
 * What the student keeps is their work. Answers are saved as they go, so
 * coming back while time remains opens the paper as they left it, and a clock
 * that runs out while they are away hands in what was saved.
 *
 * Expects the component to have $student_exam, $time and $remainingSeconds.
 */
trait RunsSkillClock
{
    /**
     * Start the skill's clock on the first visit, or pick it up where it is.
     *
     * @return Redirector|RedirectResponse|null a redirect when the student
     *                                          cannot sit the skill, null when
     *                                          the paper should open
     */
    protected function startSkillClock(Exam $exam, string $skill): Redirector|RedirectResponse|null
    {
        $column = $skill.'_status';
        $time = $this->student_exam->{$column} ?? [];

        if (($time['status'] ?? 'unattempted') !== 'unattempted') {
            return redirect()->route('student.exams')->with(['error' => 'You have attempted this exam before']);
        }

        $closedAs = ExamSkillStatus::closeLapsed($this->student_exam, $column);

        if ($closedAs === 'attempted') {
            return redirect()->route('student.exams')->with([
                'error' => 'Your time for this part ran out while you were away. The answers you had saved have been handed in.',
            ]);
        }

        if ($closedAs !== null) {
            return redirect()->route('student.exams')->with([
                'error' => 'Your time for this part ran out before any answers were saved. Please ask your teacher to reopen it.',
            ]);
        }

        $deadline = ExamSkillStatus::deadline($time);

        if ($deadline === null) {
            $parts = explode(':', (string) $exam->{$skill.'_time'});
            $now = Carbon::now();

            $time['start_time'] = $now->format('Y-m-d H:i:s');
            $time['end_time'] = $now->copy()
                ->addHours((int) ($parts[0] ?? 0))
                ->addMinutes((int) ($parts[1] ?? 0))
                ->format('Y-m-d H:i:s');
        } else {
            // Written out for papers opened while the clock paused, which kept
            // the time left instead, so they carry on rather than start again.
            $time['end_time'] = $deadline->format('Y-m-d H:i:s');
        }

        $time['status'] = 'unattempted';
        $time = ExamSkillStatus::withDeviceIp($time);

        $this->student_exam->{$column} = $time;
        $this->student_exam->save();

        // Kept as strings. These used to be turned into Carbon objects here,
        // and a paper that timed out on the page stored them that way.
        $this->time = $time;
        $this->remainingSeconds = ExamSkillStatus::secondsLeft($time);

        return null;
    }
}
