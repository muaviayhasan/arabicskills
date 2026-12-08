<?php

namespace App\Support;

use App\Models\StudentExam;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ExamSkillStatus
{
    /**
     * The status column of each skill, and what to call it on screen.
     */
    public const SKILL_LABELS = [
        'reading_status' => 'Reading',
        'listening_status' => 'Listening',
        'writing_status' => 'Writing',
        'speaking_status' => 'Speaking',
        'sentences_structures_status' => 'Sentence structures',
    ];

    /**
     * The skills whose answers are saved while the student works, keyed by the
     * slug in the save address. Speaking is not here: a recording is too large
     * to send every time it changes, so it still goes with the submit.
     */
    public const AUTOSAVED_SKILLS = [
        'reading' => 'reading_status',
        'listening' => 'listening_status',
        'writing' => 'writing_status',
        'sentences-structures' => 'sentences_structures_status',
    ];

    /**
     * How long after a skill's clock stops a save still counts. The last save
     * a page sends as the student leaves can land a moment after the deadline,
     * and the work in it was done in time.
     */
    public const LATE_SAVE_GRACE_SECONDS = 30;

    /**
     * When the skill's clock runs out, or null if the student has not opened
     * it since it was last assigned.
     *
     * Usually a string, but papers that timed out on the page before this was
     * written stored Carbon objects, so both are read.
     */
    public static function deadline(array $status): ?Carbon
    {
        $end = $status['end_time'] ?? null;

        if ($end instanceof \DateTimeInterface) {
            return Carbon::instance($end);
        }

        if (! is_string($end) || $end === '') {
            return self::pausedClockDeadline($status);
        }

        try {
            return Carbon::parse($end);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * For a paper opened while the clock paused (8 December 2026), which kept
     * the time left rather than an end time: the clock runs on from the last
     * time its page reported, with the time it had then.
     */
    private static function pausedClockDeadline(array $status): ?Carbon
    {
        $seen = $status['last_seen_at'] ?? null;

        if (! isset($status['remaining_seconds']) || ! is_string($seen) || $seen === '') {
            return null;
        }

        try {
            return Carbon::parse($seen)->addSeconds(max((int) $status['remaining_seconds'], 0));
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Whether the student has opened this skill and its clock is still running.
     *
     * Such a skill is still recorded as unattempted, so on its own the status
     * cannot tell it from one that has never been opened.
     */
    public static function isInProgress(array $status): bool
    {
        if (($status['status'] ?? 'unattempted') !== 'unattempted') {
            return false;
        }

        $deadline = self::deadline($status);

        return $deadline !== null && $deadline->isFuture();
    }

    /**
     * Seconds left on the skill's clock, never negative.
     */
    public static function secondsLeft(array $status): int
    {
        $deadline = self::deadline($status);

        return $deadline === null ? 0 : max((int) now()->diffInSeconds($deadline, false), 0);
    }

    /**
     * Whether a save of work in progress may still be written to this skill.
     *
     * While the clock runs, yes. After that only within the grace period, and
     * only if the paper is still open or was closed by the clock. A paper the
     * student handed in themselves is never written to again.
     */
    public static function acceptsSaves(array $status): bool
    {
        $deadline = self::deadline($status);

        if ($deadline === null || now()->greaterThan($deadline->copy()->addSeconds(self::LATE_SAVE_GRACE_SECONDS))) {
            return false;
        }

        $state = $status['status'] ?? 'unattempted';

        return $state === 'unattempted' || ! empty($status['timed_out']);
    }

    /**
     * Close a skill whose clock ran out while the student was away.
     *
     * The clock does not stop when the student leaves, and the skill used to
     * stay "unattempted" until they came back, when it was marked expired with
     * nothing recorded. Their answers are saved as they work now, so whatever
     * was saved is handed in, as if they had been on the page when the time
     * ran out. Only a skill with nothing saved is marked expired, which an
     * admin can reopen.
     *
     * @return string|null the status the skill was closed with, or null if it
     *                     was not open, or its clock is still running
     */
    public static function closeLapsed(StudentExam $exam, string $column): ?string
    {
        // Checked on the copy in hand first, so a page with nothing to close
        // costs no query.
        if (! self::hasLapsed($exam->{$column} ?? [])) {
            return null;
        }

        return DB::transaction(function () use ($exam, $column): ?string {
            // Locked and read again, so a submit or a save arriving at the
            // same moment either lands first and is seen here, or waits.
            $fresh = StudentExam::query()->whereKey($exam->getKey())->lockForUpdate()->first();
            $status = $fresh?->{$column};

            if (! is_array($status) || ! self::hasLapsed($status)) {
                return null;
            }

            $answered = isset(self::answeredSkillsFor([$fresh->id])[$fresh->id][$column]);
            $status = self::closedByClock($status, $answered);

            $fresh->{$column} = $status;
            $fresh->save();

            // Keep the caller's copy in step, so the page shows what happened.
            $exam->{$column} = $status;
            $exam->syncOriginalAttribute($column);

            return $status['status'];
        });
    }

    /**
     * The status of a skill whose clock has run out: handed in if anything
     * was saved, expired if not.
     */
    public static function closedByClock(array $status, bool $answered): array
    {
        $status['timed_out'] = true;

        if ($answered) {
            $status['status'] = 'attempted';
            // When it was due, not when somebody next opened a page.
            $status['attempted_at'] = self::deadline($status)?->format('Y-m-d H:i:s')
                ?? now()->format('Y-m-d H:i:s');
        } else {
            $status['status'] = 'expired';
        }

        return $status;
    }

    private static function hasLapsed(array $status): bool
    {
        if (($status['status'] ?? 'unattempted') !== 'unattempted') {
            return false;
        }

        $deadline = self::deadline($status);

        return $deadline !== null && ! $deadline->isFuture();
    }

    public static function withDeviceIp(array $status): array
    {
        if (! empty($status['device_ip'])) {
            return $status;
        }

        try {
            $ip = request()->ip();
            if (is_string($ip) && $ip !== '') {
                $status['device_ip'] = $ip;
            }
        } catch (\Throwable) {
            // Never block exam flow
        }

        return $status;
    }

    /**
     * Whether an admin reopening this skill would give the student a way back
     * in without costing them anything.
     *
     * A skill is theirs to sit while its status is unattempted and its window
     * is still open, so one that is merely in progress is left alone: a
     * student who crashed out can walk straight back into it.
     *
     * @param  bool  $hasAnswers  whether this skill holds recorded work. Per
     *                            skill, not per exam: a student who answered
     *                            reading and then had listening auto-submit
     *                            blank needs listening back, and an exam-wide
     *                            flag refused it because reading was answered.
     */
    public static function isReopenable(array $status, bool $hasAnswers): bool
    {
        $state = $status['status'] ?? 'unattempted';

        // Finished work is only reopened from the exam's own page, one skill
        // at a time, so a mis-click here can never overwrite it. Nothing was
        // recorded against an exam with no answers, so there is nothing to
        // protect: that is the paper that auto-submitted blank.
        if ($state === 'attempted') {
            return ! $hasAnswers;
        }

        if ($state === 'expired') {
            return true;
        }

        // A window that ran out while the student was away is still recorded
        // as unattempted: the status is only rewritten the next time someone
        // opens the exam.
        $deadline = self::deadline($status);

        return $deadline !== null && $deadline->isPast();
    }

    /**
     * The skills of one exam that an admin can reopen, keyed by status column.
     *
     * @param  array<string, true>  $answeredSkills  status columns that hold
     *                                               recorded work, as
     *                                               answeredSkillsFor returns
     * @return array<string, string>
     */
    public static function reopenableSkills(StudentExam $exam, array $answeredSkills): array
    {
        $skills = [];

        foreach (self::SKILL_LABELS as $column => $label) {
            $status = $exam->{$column};

            if (is_array($status) && self::isReopenable($status, isset($answeredSkills[$column]))) {
                $skills[$column] = $label;
            }
        }

        return $skills;
    }

    /**
     * Which skills of these attempts hold recorded work, keyed by attempt id
     * and then by status column.
     *
     * An answer belongs to a question, a question to an activity, and the
     * activity carries the skill, so this join is the only way to tell reading
     * work from listening work. Counting rows on the exam instead treated any
     * answer anywhere as an answer everywhere.
     *
     * An empty answer is not work worth protecting: a paper that auto-submits
     * writes a blank row for every textarea on it, which is precisely the
     * paper an admin is trying to hand back.
     *
     * @param  list<int>  $studentExamIds
     * @return array<int, array<string, true>>
     */
    public static function answeredSkillsFor(array $studentExamIds): array
    {
        if ($studentExamIds === []) {
            return [];
        }

        $rows = DB::table('take_exams')
            ->join('questions', 'questions.id', '=', 'take_exams.question_id')
            ->join('activities', 'activities.id', '=', 'questions.activity_id')
            ->whereIn('take_exams.student_exam_id', $studentExamIds)
            ->whereNotNull('take_exams.answer')
            ->whereNotIn('take_exams.answer', ['', '{}'])
            ->groupBy('take_exams.student_exam_id', 'activities.type')
            ->select('take_exams.student_exam_id as attempt_id', 'activities.type as skill')
            ->get();

        $answered = [];

        foreach ($rows as $row) {
            $answered[(int) $row->attempt_id][$row->skill.'_status'] = true;
        }

        return $answered;
    }
}
