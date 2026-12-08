<?php

namespace App\Livewire\Student\Exams;

use App\Livewire\Student\Concerns\LoadsStudentRelations;
use App\Livewire\Student\Concerns\RunsSkillClock;
use App\Models\Activity;
use App\Models\Exam;
use App\Models\StudentExam;
use App\Support\ExamActivityQuery;
use Livewire\Attributes\On;
use Livewire\Component;

class SentencesStructuresExam extends Component
{
    use LoadsStudentRelations;
    use RunsSkillClock;

    public $student_exam;

    public $time;

    public $timer = true;

    public $activities = [];

    public $remainingSeconds;

    /** @var array<int, string> answers already recorded, keyed by question id */
    public array $savedAnswers = [];

    public function mount()
    {
        if ($redirect = $this->redirectIfPlacementIncomplete()) {
            return $redirect;
        }

        $std = $this->authenticatedStudent();
        Exam::reconcileStudentExams($std);
        $exam = Exam::resolveLatestForStudent($std, ['active']);

        if (! $exam) {
            return redirect()->route('student.exams')->with(['error' => 'Student Exam Not Exist']);
        }

        $this->student_exam = StudentExam::where('student_id', $std->id)
            ->where('exam_id', $exam->id)
            ->where('checked', false)
            ->orderBy('created_at', 'desc')
            ->first();

        if (! $this->student_exam) {
            return redirect()->route('student.exams')->with(['error' => 'Student Exam Not Exist']);
        }

        $exam = Exam::find($this->student_exam->exam_id);

        // Only this student's level, never the whole multi-level paper.
        $acties = ExamActivityQuery::activityIdsForStudent($exam, $std, 'sentences_structures');

        if ($acties == [] || $exam->status != 'active') {
            return redirect()->route('student.exams')->with(['error' => 'Exam has no questions']);
        }

        // The clock keeps running when the student leaves; see RunsSkillClock.
        if ($redirect = $this->startSkillClock($exam, 'sentences_structures')) {
            return $redirect;
        }

        if (is_array($acties)) {
            $this->activities = Activity::with('Question')->findMany($acties)
                ->sortBy(fn ($activity) => array_search($activity->id, $acties));
        }

        $this->activities = collect($this->activities);

        // A reopened paper opens with whatever the student had already done.
        $this->savedAnswers = $this->recordedAnswers($this->student_exam);
    }

    #[On('expireExam')]
    public function expireExam()
    {
        $this->timer = false;
        $this->time['status'] = 'attempted';

        $this->student_exam->update([
            'sentences_structures_status' => array_merge($this->student_exam->sentences_structures_status, $this->time),
        ]);

        $this->dispatch(
            'form_save',
            title: 'Time is Up',
            formId: '#sentences_structures_exam',
        );
    }

    public function render()
    {
        return view('livewire.student.exams.sentences-structures-exam')->layout('layouts.app')->layoutData([
            'title' => 'Sentences Structures Exam',
        ]);
    }
}
