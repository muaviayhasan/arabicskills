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
     * The skills whose page keeps the clock up to date, keyed by the slug in
     * the address it reports to. Every skill, speaking included.
     */
    public const CLOCKED_SKILLS = self::AUTOSAVED_SKILLS + [
        'speaking' => 'speaking_status',
    ];

    /**
     * How long after a skill's clock stops a save still counts. The last save
     * a page sends as the student leaves can land a moment after the time ran
     * out, and the work in it was done in time.
     */
    public const LATE_SAVE_GRACE_SECONDS = 30;

    /**
     * The most a gap between two reports from an open paper is charged.
     *
     * The clock pauses while the student is away from the paper, so it only
     * counts time between reports from the page. A page reports every 15
     * seconds, but a browser lets a page in a background tab run only about
     * once a minute, so a minute and a half still counts as being on the page.
     * A longer silence means the page went without saying so, from a flat
     * battery or a crash, and only this much of it is charged.
     */
    public const MAX_UNSEEN_SECONDS = 90;

    /**
     * When the skill's clock was due to run out on papers opened before it
     * could pause, or null.
     *
     * Usually a string, but papers that timed out on the page before then
     * stored Carbon objects, so both are read.
     */
    public static function deadline(array $status): ?Carbon
    {
        return self::parseTime($status['end_time'] ?? null);
    }

    /**
     * Whether the student has opened this skill since it was last assigned.
     */
    public static function isOpened(array $status): bool
    {
        return isset($status['remaining_seconds']) || self::deadline($status) !== null;
    }

    /**
     * Whether the student has opened this skill, left it without submitting,
     * and still has time on it.
     *
     * Such a skill is still recorded as unattempted, so on its own the status
     * cannot tell it from one that has never been opened.
     */
    public static function isInProgress(array $status): bool
    {
        return ($status['status'] ?? 'unattempted') === 'unattempted'
            && self::isOpened($status)
            && self::rawSecondsLeft($status) > 0;
    }

    /**
     * Seconds left on the skill's clock, never negative.
     */
    public static function secondsLeft(array $status): int
    {
        return max(self::rawSecondsLeft($status), 0);
    }

    /**
     * Bring the skill's clock up to now.
     *
     * The time the page has been open since it last reported is charged, but
     * time away from the paper is not: a page that is being left says so, and
     * the clock then waits until the paper is opened again.
     *
     * @param  bool  $leaving  whether the page is being closed or left
     */
    public static function tick(array $status, bool $leaving): array
    {
        $now = now();

        $status['remaining_seconds'] = self::secondsLeft($status);
        $status['last_seen_at'] = $now->format('Y-m-d H:i:s');
        $status['away'] = $leaving;

        return $status;
    }

    /**
     * Whether a save of work in progress may still be written to this skill.
     *
     * While the clock has time on it, yes. After that only within the grace
     * period, and only if the paper is still open or was closed by the clock.
     * A paper the student handed in themselves is never written to again.
     */
    public static function acceptsSaves(array $status): bool
    {
        if (! empty($status['timed_out'])) {
            // Papers closed before the clock could pause have no closed_at.
            $closedAt = self::parseTime($status['closed_at'] ?? null) ?? self::deadline($status);

            return $closedAt !== null
                && now()->lessThanOrEqualTo($closedAt->copy()->addSeconds(self::LATE_SAVE_GRACE_SECONDS));
        }

        if (($status['status'] ?? 'unattempted') !== 'unattempted' || ! self::isOpened($status)) {
            return false;
        }

        if (self::rawSecondsLeft($status) > 0) {
            return true;
        }

        $ranOutAt = self::ranOutAt($status);

        return $ranOutAt !== null
            && now()->lessThanOrEqualTo($ranOutAt->copy()->addSeconds(self::LATE_SAVE_GRACE_SECONDS));
    }

    /**
     * Close a skill whose clock has run out but was not handed in.
     *
     * The page hands a paper in when its clock reaches zero, but a page that
     * was closed at that moment cannot, and the skill would stay "unattempted"
     * with no time on it. Whatever was saved is handed in, as if the page had
     * done it. Only a skill with nothing saved is marked expired, which an
     * admin can reopen.
     *
     * @return string|null the status the skill was closed with, or null if it
     *                     was not open, or still has time on it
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
        $status['closed_at'] = now()->format('Y-m-d H:i:s');

        if ($answered) {
            $status['status'] = 'attempted';
            // When the time ran out, not when somebody next opened a page.
            $status['attempted_at'] = (self::ranOutAt($status) ?? now())->format('Y-m-d H:i:s');
        } else {
            $status['status'] = 'expired';
        }

        return $status;
    }

    /**
     * Seconds left on the clock as of now, negative once it has run out.
     *
     * Papers opened before the clock could pause ran to a fixed deadline, and
     * are counted against it until they next report.
     */
    private static function rawSecondsLeft(array $status): int
    {
        if (! isset($status['remaining_seconds'])) {
            $deadline = self::deadline($status);

            return $deadline === null ? 0 : (int) now()->diffInSeconds($deadline, false);
        }

        $left = (int) $status['remaining_seconds'];

        if (! empty($status['away'])) {
            return $left;
        }

        $seen = self::parseTime($status['last_seen_at'] ?? null);

        if ($seen === null) {
            return $left;
        }

        $unseen = max((int) $seen->diffInSeconds(now(), false), 0);

        return $left - min($unseen, self::MAX_UNSEEN_SECONDS);
    }

    /**
     * When the clock reached zero, for a paper whose clock has run out.
     */
    private static function ranOutAt(array $status): ?Carbon
    {
        if (! isset($status['remaining_seconds'])) {
            return self::deadline($status);
        }

        $seen = self::parseTime($status['last_seen_at'] ?? null);

        if ($seen === null) {
            return null;
        }

        return empty($status['away'])
            ? $seen->copy()->addSeconds(max((int) $status['remaining_seconds'], 0))
            : $seen;
    }

    private static function hasLapsed(array $status): bool
    {
        return ($status['status'] ?? 'unattempted') === 'unattempted'
            && self::isOpened($status)
            && self::rawSecondsLeft($status) <= 0;
    }

    private static function parseTime(mixed $value): ?Carbon
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }

        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Exception) {
            return null;
        }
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
     * A skill is theirs to sit while its status is unattempted and it has time
     * on it, so one that is merely in progress is left alone: a student who
     * crashed out can walk straight back into it.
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

        // A clock that ran out with the page closed is still recorded as
        // unattempted: the status is only rewritten the next time someone
        // opens the exam.
        return self::isOpened($status) && self::rawSecondsLeft($status) <= 0;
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
