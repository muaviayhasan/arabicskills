<?php

namespace App\Http\Controllers;

use App\Models\Question;
use App\Models\StudentExam;
use App\Models\TakeExam;
use App\Support\ExamSkillStatus;
use App\Support\UploadRules;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class TakeExamController extends Controller
{
    /**
     * take_exams.type is a MySQL enum and the session runs in strict mode, so
     * a value outside this list does not coerce, it errors, and the rollback
     * takes the whole paper with it. The old per-skill defaults ('reading',
     * 'listening', 'sentences_structures') are not enum members, so an answer
     * arriving without a type would have failed the submit; nothing in
     * take_exams carries those values, so no client has ever done it.
     */
    private const ANSWER_TYPES = [
        'MCQs', 'true-false', 'blanks', 'typing',
        'rearrange', 'match', 'match_words', 'writing', 'speaking',
    ];

    public function saveReadExam(Request $request): JsonResponse
    {
        return $this->save($request, 'reading_status');
    }

    public function saveListenExam(Request $request): JsonResponse
    {
        return $this->save($request, 'listening_status');
    }

    public function saveSentencesStructuresExam(Request $request): JsonResponse
    {
        return $this->save($request, 'sentences_structures_status');
    }

    public function saveWritingExam(Request $request): JsonResponse
    {
        // Handed-in pages are the one upload a student can make, and they
        // went to disk unchecked: store() keeps the file's own extension and
        // the directory is served over http, so a .php uploaded here would
        // have been a web shell anyone with a student login could plant.
        //
        // The wildcard expands to nothing when the answer is typed text
        // rather than a list of files, so a keyboard answer is unaffected.
        $check = Validator::make($request->all(), [
            'answer.*.answer.*' => UploadRules::image(),
        ]);

        if ($check->fails()) {
            return response()->json([
                'message' => 'Those files could not be accepted. Please upload photographs of your work.',
                'errors' => $check->errors(),
            ], 422);
        }

        return $this->save($request, 'writing_status', $this->writingAnswer());
    }

    public function saveSpeakingExam(Request $request): JsonResponse
    {
        // A recording that will not decode used to throw inside the
        // transaction, which rolled back the whole paper and answered the
        // student with a 500: one unreadable clip cost them every other
        // question too. Checked up front instead, so the rest of the paper is
        // never at risk and the student is told which part to record again.
        foreach ($request->input('answer') ?? [] as $questionId => $answer) {
            if (! is_array($answer) || ($answer['type'] ?? null) !== 'speaking') {
                continue;
            }

            $audio = $answer['answer'] ?? '';

            if ($audio === '' || $audio === null) {
                continue;
            }

            if (! is_string($audio) || base64_decode($audio, true) === false) {
                return response()->json([
                    'message' => 'One of your recordings could not be read. Please record that question again, then submit.',
                    'errors' => [
                        "answer.{$questionId}.answer" => ['This recording could not be read. Please record it again.'],
                    ],
                ], 422);
            }
        }

        return $this->save($request, 'speaking_status', $this->speakingAnswer());
    }

    /**
     * The attempt this submission is for.
     *
     * exam_id arrives as a hidden field, so it is whatever the browser sends.
     * Reading it straight into find() meant a student could post answers
     * against somebody else's attempt and mark their paper submitted, and a
     * stale or missing id returned null, whereupon reading a status off it
     * raised an Error rather than an Exception: not caught, no rollback, a 500
     * instead of json, and the paper lost behind "an unexpected error".
     */
    private function resolveAttempt(Request $request): ?StudentExam
    {
        $id = $request->input('exam_id');

        if (! is_numeric($id)) {
            return null;
        }

        return StudentExam::query()
            ->whereKey((int) $id)
            ->where('student_id', auth()->guard('web')->id())
            ->where('checked', false)
            ->first();
    }

    /**
     * Shared submit flow: resolve the attempt, write the answers, mark the
     * skill attempted.
     *
     * @param  (callable(Request, int|string, array<string, mixed>, list<string>, ?string): array{answer: mixed, type: string|null})|null  $prepare
     */
    private function save(Request $request, string $statusColumn, ?callable $prepare = null): JsonResponse
    {
        // Outside the try: a 404 raised inside it would be caught as an
        // Exception and returned as a 500.
        $attempt = $this->resolveAttempt($request);

        if ($attempt === null) {
            return response()->json([
                'message' => 'This exam is no longer open for submission. Please reload the page.',
            ], 404);
        }

        $storedPaths = [];

        try {
            DB::beginTransaction();

            // Read once: used both to decide insert against update and to let
            // a skill that cannot show the student their previous submission
            // keep it rather than overwrite it with nothing.
            $existing = $this->existingAnswers($attempt);
            $prepared = $this->prepareAnswers($request, $existing, $prepare, $storedPaths);

            $this->recordAnswers($attempt, $prepared, $existing);

            $status = $attempt->{$statusColumn} ?? [];
            $status['status'] = 'attempted';
            $status['attempted_at'] = now()->format('Y-m-d H:i:s');

            $attempt->{$statusColumn} = ExamSkillStatus::withDeviceIp($status);
            $attempt->save();
            $attempt->refresh();

            if (($attempt->{$statusColumn}['status'] ?? null) !== 'attempted') {
                throw new Exception('Failed to update exam status in database.');
            }

            DB::commit();

            return response()->json(['message' => 'Exam Submitted Successfully'], 200);
        } catch (\Throwable $e) {
            DB::rollback();

            // The files were written outside the transaction, so they survive
            // the rollback unless they are removed here. The old code built
            // this list but never added to it, so nothing was ever cleaned up.
            foreach ($storedPaths as $path) {
                Storage::delete($path);
            }

            Log::error('Exam submission failed', [
                'student_exam_id' => $attempt->id,
                'skill' => $statusColumn,
                'exception' => $e,
            ]);

            // Not $e->getMessage(): that handed the browser raw SQL and file
            // paths on any failure.
            return response()->json([
                'message' => 'Your answers could not be saved. Please try again.',
            ], 500);
        }
    }

    /**
     * Keep a skill's clock up to date while its paper is open.
     *
     * The clock only counts the time the paper is open. The page reports here
     * every few seconds, and once more as it is left, so the time a student
     * spends away is never charged. Answers with the time left, so the page's
     * own countdown stays in step with the server's.
     */
    public function clock(Request $request, string $skill): JsonResponse
    {
        $column = ExamSkillStatus::CLOCKED_SKILLS[$skill] ?? null;

        if ($column === null) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $attempt = $this->resolveAttempt($request);

        if ($attempt === null) {
            return response()->json(['message' => 'This exam is no longer open.'], 404);
        }

        try {
            $left = DB::transaction(function () use ($request, $attempt, $column): ?int {
                $locked = StudentExam::query()->whereKey($attempt->id)->lockForUpdate()->first();
                $status = $locked->{$column} ?? [];

                if (($status['status'] ?? 'unattempted') !== 'unattempted' || ! ExamSkillStatus::isOpened($status)) {
                    return null;
                }

                $status = ExamSkillStatus::tick($status, $request->boolean('leaving'));

                $locked->{$column} = $status;
                $locked->save();

                return $status['remaining_seconds'];
            });
        } catch (\Throwable $e) {
            Log::warning('Exam clock update failed', [
                'student_exam_id' => $attempt->id,
                'skill' => $column,
                'exception' => $e,
            ]);

            return response()->json(['message' => 'The clock could not be updated just now.'], 500);
        }

        if ($left === null) {
            return response()->json(['message' => 'This part is not open.'], 409);
        }

        return response()->json(['remaining' => $left]);
    }

    /**
     * Save the answers a student has given so far, without handing the paper in.
     *
     * Nothing used to be written until the student pressed Submit, so a
     * student who stepped away came back to a blank paper. The page now sends
     * each answer shortly after it changes, so coming back opens the paper as
     * it was left, and a paper whose time runs out hands in what was saved.
     *
     * Photos of handwritten pages and spoken recordings are not saved here:
     * they are too large to send on every change, and still go with the submit.
     */
    public function autosave(Request $request, string $skill): JsonResponse
    {
        $column = ExamSkillStatus::AUTOSAVED_SKILLS[$skill] ?? null;

        if ($column === null) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        if ($request->allFiles() !== []) {
            return response()->json(['message' => 'Photos are saved when you submit.'], 422);
        }

        $attempt = $this->resolveAttempt($request);

        if ($attempt === null) {
            return response()->json([
                'message' => 'This exam is no longer open for submission. Please reload the page.',
            ], 404);
        }

        try {
            $saved = DB::transaction(function () use ($request, $attempt, $column): ?int {
                // Locked and read again, so this cannot land between the clock
                // closing the paper and the check below.
                $locked = StudentExam::query()->whereKey($attempt->id)->lockForUpdate()->first();
                $status = $locked->{$column} ?? [];

                if (! ExamSkillStatus::acceptsSaves($status)) {
                    return null;
                }

                // Typed text only, so writing goes through its own rules: an
                // empty box keeps pages handed in before.
                $prepare = $column === 'writing_status' ? $this->writingAnswer() : null;
                $storedPaths = [];

                $existing = $this->existingAnswers($locked);
                $prepared = $this->prepareAnswers($request, $existing, $prepare, $storedPaths);

                $this->recordAnswers($locked, $prepared, $existing);

                // The clock closed this paper a moment ago with nothing saved,
                // and this is the last save the page sent as it was left.
                if (($status['status'] ?? null) === 'expired'
                    && isset(ExamSkillStatus::answeredSkillsFor([$locked->id])[$locked->id][$column])) {
                    $locked->{$column} = ExamSkillStatus::closedByClock($status, true);
                    $locked->save();
                }

                return count($prepared);
            });
        } catch (\Throwable $e) {
            Log::warning('Exam autosave failed', [
                'student_exam_id' => $attempt->id,
                'skill' => $column,
                'exception' => $e,
            ]);

            return response()->json(['message' => 'Your answers could not be saved just now.'], 500);
        }

        if ($saved === null) {
            return response()->json(['message' => 'The time for this part is over.'], 409);
        }

        return response()->json(['saved' => $saved]);
    }

    /**
     * The answers already on an attempt, keyed by question.
     *
     * @return Collection<int, TakeExam>
     */
    private function existingAnswers(StudentExam $attempt): Collection
    {
        return TakeExam::query()
            ->where('student_exam_id', $attempt->id)
            ->get(['id', 'question_id', 'answer'])
            ->keyBy('question_id');
    }

    /**
     * The answers in a request, ready to record.
     *
     * @param  Collection<int, TakeExam>  $existing
     * @param  (callable(Request, int|string, array<string, mixed>, list<string>, ?string): array{answer: mixed, type: string|null})|null  $prepare
     * @param  list<string>  $storedPaths  files written along the way, for cleanup on failure
     * @return array<int|string, array{answer: mixed, type: string|null}>
     */
    private function prepareAnswers(Request $request, Collection $existing, ?callable $prepare, array &$storedPaths): array
    {
        $prepared = [];

        foreach ($request->input('answer') ?? [] as $questionId => $answer) {
            $answer = is_array($answer) ? $answer : ['answer' => $answer];
            $previous = $existing[$questionId]->answer ?? null;

            $prepared[$questionId] = $prepare === null
                ? ['answer' => $answer['answer'] ?? '', 'type' => $answer['type'] ?? null]
                : $prepare($request, $questionId, $answer, $storedPaths, $previous);
        }

        return $prepared;
    }

    /**
     * Write the answers for one paper.
     *
     * This was an updateOrCreate per answer, so a 32 question paper cost 67
     * queries and about 350ms, all of it landing at the moment a room full of
     * students runs out of time at once. A first submit is two queries now.
     *
     * @param  array<int|string, array{answer: mixed, type: string|null}>  $answers
     * @param  Collection<int, TakeExam>  $existing  rows already on this attempt, keyed by question
     */
    private function recordAnswers(StudentExam $attempt, array $answers, $existing): void
    {
        if ($answers === []) {
            return;
        }

        $questionIds = array_keys($answers);

        $fallbackTypes = Question::query()
            ->whereIn('id', $questionIds)
            ->pluck('type', 'id');

        $now = now();
        $insert = [];

        foreach ($answers as $questionId => $answer) {
            $row = [
                'answer' => $answer['answer'] ?? '',
                'type' => $this->answerType($answer['type'] ?? null, $fallbackTypes[$questionId] ?? null),
                'updated_at' => $now,
            ];

            if (isset($existing[$questionId])) {
                TakeExam::query()->whereKey($existing[$questionId]->id)->update($row);

                continue;
            }

            $insert[] = $row + [
                'student_exam_id' => $attempt->id,
                'question_id' => $questionId,
                'student_id' => $attempt->student_id,
                'created_at' => $now,
            ];
        }

        if ($insert !== []) {
            TakeExam::query()->insert($insert);
        }
    }

    /**
     * A type the enum will accept: what the browser sent if it is a member,
     * otherwise the type the question itself carries.
     */
    private function answerType(?string $sent, ?string $questionType): string
    {
        foreach ([$sent, $questionType] as $candidate) {
            if ($candidate !== null && in_array($candidate, self::ANSWER_TYPES, true)) {
                return $candidate;
            }
        }

        return 'MCQs';
    }

    /**
     * Writing answers are either uploaded images or typed text.
     */
    private function writingAnswer(): callable
    {
        return function (Request $request, $questionId, array $answer, array &$storedPaths, ?string $previous = null): array {
            if ($request->hasFile("answer.{$questionId}.answer.*")) {
                $images = collect($request->file("answer.{$questionId}.answer"))
                    ->map(function ($image) use (&$storedPaths) {
                        $path = $image->store('public/images');
                        $storedPaths[] = $path;

                        return create_image(basename($path));
                    });

                return ['answer' => serialize($images->toArray()), 'type' => 'writing'];
            }

            $typed = $request->input("answer.{$questionId}.answer", '');

            // Uploaded pages cannot be put back into a file input, so on a
            // reopened paper an empty submission here means "I did not upload
            // again", not "throw away what I handed in". Typed answers are
            // pre-filled in the form, so an empty one is a real deletion.
            if (($typed === null || $typed === '') && is_string($previous) && $previous !== '') {
                return ['answer' => $previous, 'type' => 'writing'];
            }

            return ['answer' => $typed, 'type' => 'writing'];
        };
    }

    /**
     * Speaking answers arrive as base64 audio and are stored as a file.
     */
    private function speakingAnswer(): callable
    {
        return function (Request $request, $questionId, array $answer, array &$storedPaths, ?string $previous = null): array {
            if (($answer['type'] ?? null) !== 'speaking' || empty($answer['answer'])) {
                // A recorder cannot be loaded with the old audio, so silence
                // on a reopened paper means "not re-recorded", not "discard".
                return ['answer' => $previous ?? '', 'type' => 'speaking'];
            }

            $audio = base64_decode((string) $answer['answer'], true);

            if ($audio === false) {
                throw new Exception('Invalid audio data received.');
            }

            $filename = 'recorded_audio_'.$questionId.'_'.time().'.'.$this->audioExtension($answer, $audio);
            $path = 'images/'.$filename;

            if (! Storage::disk('public')->put($path, $audio)) {
                throw new Exception('Failed to save audio file.');
            }

            $storedPaths[] = 'public/'.$path;

            return ['answer' => create_image($filename), 'type' => 'speaking'];
        };
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    private function audioExtension(array $answer, string $audio): string
    {
        $mime = $answer['mime'] ?? null;

        if (empty($mime) && class_exists('finfo')) {
            try {
                $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($audio);
            } catch (\Throwable) {
                // fall through to the default
            }
        }

        $mime = strtolower((string) $mime);

        return match (true) {
            str_contains($mime, 'mp4') => 'm4a',
            str_contains($mime, 'webm') => 'webm',
            str_contains($mime, 'ogg'), str_contains($mime, 'opus') => 'ogg',
            str_contains($mime, 'mpeg'), str_contains($mime, 'mp3') => 'mp3',
            str_contains($mime, 'wav') => 'wav',
            default => 'bin',
        };
    }
}
