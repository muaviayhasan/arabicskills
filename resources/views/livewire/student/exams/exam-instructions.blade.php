<div>
    <x-std-header :title="'Exam Instructions <span>تعليمات الاختبار</span>'" />
    <section class="student-info mt-5">
        <div class="container">
            <div class="row">
                <div class="wrapper instruction p-3 p-lg-5">
                    {!! $instructions !!}
                </div>

                {{-- Written here rather than left to each school's instructions:
                     students who left a paper expected the clock to wait. --}}
                <div class="exam-clock-note" role="note">
                    <i class="fa-solid fa-clock" aria-hidden="true"></i>
                    <div>
                        <p lang="ar" dir="rtl">يبدأ الوقت عند دخولك الاختبار، ويستمر حتى لو غادرت الصفحة.</p>
                        <p>
                            The timer starts when you open this part and keeps running even if you leave the page
                            or close the browser.
                            @if ($type === 'speaking')
                                Recordings are only saved when you press Submit, so finish this part in one sitting.
                            @elseif ($type === 'writing')
                                Typed answers are saved as you go, but photos of handwritten pages are only saved when
                                you press Submit. If the time runs out while you are away, what was saved is handed in.
                            @else
                                Your answers are saved as you go, so you can come back and carry on while time
                                remains. If the time runs out while you are away, your saved answers are handed in.
                            @endif
                        </p>
                    </div>
                </div>
            </div>
            <div class="row">
                @php
                    $tp = str_replace("_","-",$type)
                @endphp
                <div class="buttons d-inline-flex justify-content-between align-items-center my-4">
                    <a href="{{ route('student.exams') }}" class="pre-btn py-2 px-3">Previous</a>
                    <a href="{{ route("student.{$tp}-exam") }}" class="btn-cls py-2 px-3"> Next</a>
                </div>
            </div>
        </div>
    </section>
</div>
