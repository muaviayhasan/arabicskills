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
 * It counts only the time the paper is open. A student who leaves at 38:00
 * and comes back ten minutes later finds 38:00 still on the clock, as the
 * schools asked: the page reports to the server while it is open and once
 * more as it is left, and the time in between is not charged. A page that
 * goes without saying so, from a flat battery or a crash, is charged at most
 * ExamSkillStatus::MAX_UNSEEN_SECONDS.
 *
 * Answers are saved as the student goes, so coming back opens the paper as
 * they left it.
 *
 * Expects the component to have $student_exam, $time and $remainingSeconds.
 */
trait RunsSkillClock
{
    /**
     * Start the skill's clock on the first visit, or pick it up where it was.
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

        // A paper whose time was used up, but whose page was closed before it
        // could hand it in.
        $closedAs = ExamSkillStatus::closeLapsed($this->student_exam, $column);

        if ($closedAs === 'attempted') {
            return redirect()->route('student.exams')->with([
                'error' => 'Your time for this part has run out. The answers you had saved have been handed in.',
            ]);
        }

        if ($closedAs !== null) {
            return redirect()->route('student.exams')->with([
                'error' => 'Your time for this part ran out before any answers were saved. Please ask your teacher to reopen it.',
            ]);
        }

        if (ExamSkillStatus::isOpened($time)) {
            // Coming back: the time away is not charged.
            $time = ExamSkillStatus::tick($time, false);
        } else {
            $parts = explode(':', (string) $exam->{$skill.'_time'});
            $now = Carbon::now();

            $time['start_time'] = $now->format('Y-m-d H:i:s');
            $time['remaining_seconds'] = (int) ($parts[0] ?? 0) * 3600 + (int) ($parts[1] ?? 0) * 60;
            $time['last_seen_at'] = $now->format('Y-m-d H:i:s');
            $time['away'] = false;
        }

        $time['status'] = 'unattempted';
        $time = ExamSkillStatus::withDeviceIp($time);

        $this->student_exam->{$column} = $time;
        $this->student_exam->save();

        $this->time = $time;
        $this->remainingSeconds = $time['remaining_seconds'];

        return null;
    }
}
