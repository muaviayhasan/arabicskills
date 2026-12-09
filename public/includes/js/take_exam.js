document.addEventListener('DOMContentLoaded', function () {
    const timer = document.getElementById('timer');
    const placeholder = document.getElementById('timer-placeholder');
    if (!timer || !placeholder) return;

    // How much time the server granted when this page was built.
    const granted = parseInt(timer.dataset.remaining, 10);
    const openedAt = Date.now();
    const originalParent = timer.parentNode;
    const originalNext = timer.nextSibling;
    const triggerOffset = timer.getBoundingClientRect().top + window.scrollY;

    function format(seconds) {
        const h = String(Math.floor(seconds / 3600)).padStart(2, '0');
        const m = String(Math.floor((seconds % 3600) / 60)).padStart(2, '0');
        const s = String(seconds % 60).padStart(2, '0');
        return `${h}:${m}:${s}`;
    }

    // The clock is read from how much time has actually passed, rather than by
    // taking one off a counter each tick. Browsers throttle setInterval in a
    // background tab to roughly once a minute, so a counting-down variable
    // stops while the exam does not: a student who switched tabs came back to a
    // clock showing minutes they no longer had, and the auto-submit fired late.
    //
    // Elapsed time is used instead of an absolute end timestamp so that a
    // device whose clock is wrong cannot lengthen or shorten the exam.
    function remainingSeconds() {
        return Math.max(0, granted - Math.round((Date.now() - openedAt) / 1000));
    }

    let interval = null;
    let expired = false;

    function paint() {
        const left = remainingSeconds();
        timer.textContent = format(left);

        if (left > 0 || expired) return;

        expired = true;
        if (interval) clearInterval(interval);
        if (!isSubmitting) Livewire.dispatch('expireExam');
    }

    // Render only, no expiry check: at DOMContentLoaded Livewire may not be
    // listening yet, and the server has already turned away an exam whose
    // window has closed.
    timer.textContent = format(remainingSeconds());
    interval = setInterval(paint, 1000);

    // A throttled tab can be many ticks behind, so repaint the moment it is
    // looked at again instead of letting the stale figure stand for a second.
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) paint();
    });

    function pinToBody() {
        if (!timer.classList.contains('fixed')) {
            placeholder.style.height = timer.offsetHeight + 'px';
            document.body.appendChild(timer);
            timer.classList.add('fixed');
        }
    }

    function restorePosition() {
        if (timer.classList.contains('fixed')) {
            timer.classList.remove('fixed');
            placeholder.style.height = '0px';

            if (originalNext) {
                originalParent.insertBefore(timer, originalNext);
            } else {
                originalParent.appendChild(timer);
            }
        }
    }

    window.addEventListener('scroll', () => {
        if (window.scrollY > triggerOffset) {
            pinToBody();
        } else {
            restorePosition();
        }
    });
});

/*
 * Answers are saved as the student works, not only when they press Submit.
 *
 * The clock on a paper keeps running when the student leaves it, and nothing
 * used to be written until Submit, so a student who stepped away came back to
 * a blank paper, or to an expired one with nothing recorded. Each change is
 * now sent shortly after it is made, and whatever is left goes as the page is
 * hidden or closed. Coming back opens the paper as it was left, and a clock
 * that runs out while the student is away hands in what was saved.
 *
 * Only questions that changed since the last confirmed save are sent. Photos
 * of handwritten pages and spoken recordings are too large to send on every
 * change, so they still go with the submit.
 */
document.addEventListener('DOMContentLoaded', function () {
    const form = document.querySelector('form[data-autosave-url]');
    if (!form) return;

    const url = form.dataset.autosaveUrl;
    const token = form.querySelector('[name="_token"]');
    const examId = form.querySelector('[name="exam_id"]');
    if (!url || !token || !examId) return;

    // Each question's fields, as a string to compare, keyed by question id.
    function currentAnswers() {
        const groups = {};

        for (const [name, value] of new FormData(form).entries()) {
            const match = name.match(/^answer\[(\d+)\]/);
            // A File is a photo of a handwritten page: it goes with the submit.
            if (!match || typeof value !== 'string') continue;
            (groups[match[1]] = groups[match[1]] || []).push([name, value]);
        }

        const answers = {};
        Object.keys(groups).forEach(function (id) {
            const isRecording = groups[id].some(([name, value]) => name.endsWith('[type]') && value === 'speaking');
            if (!isRecording) answers[id] = JSON.stringify(groups[id]);
        });

        return answers;
    }

    // What the server last confirmed. The page opens with what was saved, so
    // nothing is sent until the student changes something.
    const confirmed = currentAnswers();
    let closed = false;
    let inFlight = false;
    let saveAgain = false;
    let pending = null;

    function save(leaving) {
        if (pending) clearTimeout(pending);
        pending = null;

        // Once the paper is being handed in, the submit carries everything.
        if (closed || isSubmitting || isExpiring) return;

        // One save at a time while the student works. A page being left
        // cannot wait, so that one goes regardless.
        if (inFlight && leaving !== true) {
            saveAgain = true;
            return;
        }

        const now = currentAnswers();
        const changed = Object.keys(now).filter(id => now[id] !== confirmed[id]);
        if (changed.length === 0) return;

        const body = new FormData();
        body.append('_token', token.value);
        body.append('exam_id', examId.value);
        changed.forEach(function (id) {
            JSON.parse(now[id]).forEach(([name, value]) => body.append(name, value));
        });

        inFlight = true;

        fetch(url, {
            method: 'POST',
            body: body,
            credentials: 'same-origin',
            // Lets the last save finish after the page has gone.
            keepalive: leaving === true,
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        })
            .then(function (response) {
                if (response.ok) {
                    changed.forEach(id => { confirmed[id] = now[id]; });
                } else if (response.status === 404 || response.status === 409) {
                    // Handed in, or the time is up: nothing more will be taken.
                    closed = true;
                }
            })
            .catch(function () {
                // Offline for a moment. The next save sends it again.
            })
            .finally(function () {
                inFlight = false;
                if (saveAgain) {
                    saveAgain = false;
                    save(false);
                }
            });
    }

    function saveSoon(delay) {
        if (pending) clearTimeout(pending);
        pending = setTimeout(save, delay);
    }

    form.addEventListener('change', () => saveSoon(500));
    form.addEventListener('input', () => saveSoon(1500));
    // Matching and word order are built by clicks that fill a hidden field
    // from script, which fires no change event.
    form.addEventListener('click', () => saveSoon(1000));
    // And the on-screen keyboard types without one, so look now and then too.
    setInterval(() => save(false), 15000);

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) save(true);
    });
    window.addEventListener('pagehide', () => save(true));
});


window.addEventListener('form_save', function (e) {
    Swal.fire({
        html: `<div class="spinner-border text-primary" role="status" style="width: 4rem; height: 4rem;">
                    </div>
                    <p class="mt-2">${e.detail.title}</p>`,
        allowOutsideClick: false,
        allowEscapeKey: false,
        allowEnterKey: false,
        showConfirmButton: false,

    });
    isExpiring = true;
    $(e.detail.formId).submit();
});

var isSubmitting = false;
var isExpiring = false;


function confirmAndSubmit({ formId, url, onSuccess }) {

    if (isSubmitting) return;

    const doSubmit = () => {
        if (isSubmitting) return;

        isSubmitting = true;

        const form = document.getElementById(formId);
        const formData = new FormData(form);

        $(".text-error").html('');

        Swal.fire({
            html: `<div class="spinner-border text-primary" role="status" style="width: 4rem; height: 4rem;"></div>
                   <p class="mt-2">Submitting exam...</p>`,
            allowOutsideClick: false,
            allowEscapeKey: false,
            allowEnterKey: false,
            showConfirmButton: false,
        });

        fetch(url, {
            method: "POST",
            body: formData
        })
            .then(response => {
                if (!response.ok) {
                    Swal.close();
                    if (response.headers.get('content-type')?.includes('application/json')) {
                        return response.json().then(err => Promise.reject(err));
                    }
                    return response.text().then(msg =>
                        Promise.reject(new Error(msg))
                    );
                }
                return response.json();
            })
            .then(data => {
                Swal.close();
                onSuccess(data);
            })
            .catch(error => {
                Swal.close();
                isSubmitting = false;

                console.error("Submission Error:", error);

                if (error.errors) {
                    Object.keys(error.errors).forEach(key => {
                        $("#" + key.replace(/\./g, "\\."))
                            .html(error.errors[key][0]);
                    });
                    Swal.fire('Validation Error', 'Please check your answers.', 'error');
                } else {
                    Swal.fire('Error', error.message || 'An unexpected error occurred during submission.', 'error');
                }
            });
    };

    // ✅ Expiry → auto submit (NO confirmation)
    if (isExpiring) {
        doSubmit();
        return;
    }

    // A student hands in an exam paper only once every question is answered,
    // as on AIBT; the schools asked for the same rule here. Only a clock that
    // has run out hands in an unfinished paper, and that path returned above.
    //
    // Writing, Speaking and Listening are exceptions: a student may have
    // nothing to write for a question, a microphone that fails, or audio they
    // could not follow, and hands the paper in with those left blank. Blocked,
    // students left Speaking instead, and a recording is only saved on Submit,
    // so the paper ran out with nothing. These, and the device test, which is
    // not an exam, keep the warning instead, which lets them submit.
    const counts = countUnattemptedQuestions(formId);
    const mustAnswerAll = !['writing_exam', 'speaking_exam', 'listening_exam', 'device_test_form'].includes(formId);

    if (mustAnswerAll && counts.unattempted > 0) {
        const word = counts.unattempted === 1 ? 'question is' : 'questions are';

        Swal.fire({
            title: 'Please answer all questions',
            html:
                `<p class="mb-0"><strong>${counts.unattempted}</strong> of <strong>${counts.total}</strong> ${word} ` +
                `not answered yet. You can submit once every question is answered.</p>`,
            icon: 'warning',
            confirmButtonText: 'Go to the question',
            allowOutsideClick: false,
            // Left on, the dialog hands focus back to the Submit button as it
            // closes, and the page jumps back down to it.
            returnFocus: false,
        }).then(() => {
            const box = counts.firstUnanswered;
            if (!box) return;

            box.scrollIntoView({ behavior: 'smooth', block: 'center' });
            box.classList.add('needs-answer');
            setTimeout(() => box.classList.remove('needs-answer'), 4000);
        });
        return;
    }

    let title = 'Proceed to submit?';
    let html  = 'Once you submit, you will not be able to return.';
    let icon  = 'question';

    if (counts.total > 0 && counts.unattempted > 0) {
        title = 'You have unattempted questions';
        const word = counts.unattempted === 1 ? 'question' : 'questions';
        html =
            `<p class="mb-2"><strong>${counts.unattempted}</strong> out of <strong>${counts.total}</strong> ${word} ` +
            `${counts.unattempted === 1 ? 'is' : 'are'} still unattempted.</p>` +
            `<p class="mb-0">If you still want to submit, click <strong>Yes, submit</strong>. ` +
            `Otherwise click <strong>No, attempt them</strong> and finish the remaining ${word}.</p>`;
        icon = 'warning';
    }

    Swal.fire({
        title: title,
        html: html,
        icon: icon,
        showCancelButton: true,
        confirmButtonText: 'Yes, submit',
        cancelButtonText: counts.unattempted > 0 ? 'No, attempt them' : 'No, stay here',
        allowOutsideClick: false,
        allowEscapeKey: true,
    }).then(result => {
        if (result.isConfirmed) doSubmit();
    });
}

/**
 * Count unattempted vs total questions in an exam form.
 * A question is identified by `name="answer[<id>][answer]"` (one or more inputs).
 * Returns { total, attempted, unattempted, firstUnanswered }, where
 * firstUnanswered is the box of the first unanswered question on the page.
 */
function countUnattemptedQuestions(formId) {
    const form = document.getElementById(formId);
    if (!form) return { total: 0, attempted: 0, unattempted: 0, firstUnanswered: null };

    const inputs = form.querySelectorAll('[name^="answer["][name*="][answer]"]');
    const groups = {};
    // Object keys that look like numbers come back sorted, not in page order.
    const order = [];

    inputs.forEach(el => {
        const m = el.name.match(/^answer\[(\d+)\]\[answer\]/);
        if (!m) return;
        const qid = m[1];
        if (!groups[qid]) {
            groups[qid] = [];
            order.push(qid);
        }
        groups[qid].push(el);
    });

    let total = 0;
    let attempted = 0;
    let firstUnanswered = null;

    order.forEach(qid => {
        total++;
        const els = groups[qid];
        const box = els[0].closest('.quiz-box');
        // A reopened paper shows the recording or photos handed in before.
        // They are kept unless replaced, so the question is answered.
        let hasAnswer = !!(box && box.querySelector('[data-saved-answer]'));

        for (const el of els) {
            const tag  = el.tagName.toLowerCase();
            const type = (el.type || '').toLowerCase();

            if (tag === 'input' && (type === 'radio' || type === 'checkbox')) {
                if (el.checked) { hasAnswer = true; break; }
                continue;
            }

            if (tag === 'input' && type === 'file') {
                if (el.files && el.files.length > 0) { hasAnswer = true; break; }
                continue;
            }

            // textarea, text, hidden, etc.
            const v = (el.value || '').trim();
            if (v && v !== '{}' && v !== '[]') { hasAnswer = true; break; }
        }

        if (hasAnswer) {
            attempted++;
        } else if (!firstUnanswered) {
            firstUnanswered = box || els[0];
        }
    });

    return { total: total, attempted: attempted, unattempted: total - attempted, firstUnanswered: firstUnanswered };
}



$(document).ready(function () {


    // mange sentences_structures and listening exam 

    $("#sentences_structures_exam").submit(function (e) {
        e.preventDefault();

        confirmAndSubmit({
            formId: "sentences_structures_exam",
            url: "/student/exams/sentences-structures-exam",
            onSuccess: (data) => {
                fetchSuccess({
                    title: data.message,
                    url: "/student/exams"
                });
            }
        });
    });
    $("#reading_exam").submit(function (e) {
        e.preventDefault();

        confirmAndSubmit({
            formId: "reading_exam",
            url: "/student/exams/reading-exam",
            onSuccess: (data) => {
                fetchSuccess({
                    title: data.message,
                    url: "/student/exams"
                });
            }
        });
    });
    $("#listening_exam").submit(function (e) {
        e.preventDefault();

        confirmAndSubmit({
            formId: "listening_exam",
            url: "/student/exams/listening-exam",
            onSuccess: (data) => {
                fetchSuccess({
                    title: data.message,
                    url: "/student/exams"
                });
            }
        });
    });
    $("#writing_exam").submit(function (e) {
        e.preventDefault();

        confirmAndSubmit({
            formId: "writing_exam",
            url: "/student/exams/writing-exam",
            onSuccess: (data) => {
                fetchSuccess({
                    title: data.message,
                    url: "/student/exams"
                });
            }
        });
    });
    $("#speaking_exam").submit(function (e) {
        e.preventDefault();

        confirmAndSubmit({
            formId: "speaking_exam",
            url: "/student/exams/speaking-exam",
            onSuccess: (data) => {
                fetchSuccess({
                    title: data.message,
                    url: "/student/exams"
                });
            }
        });
    });

    $("#device_test_form").submit(function (e) {
        e.preventDefault();

        // Update device info right before submit
        const deviceInfo = {
            browser: navigator.userAgent,
            os: navigator.platform,
            screen_resolution: `${screen.width}x${screen.height}`,
            viewport_size: `${window.innerWidth}x${window.innerHeight}`,
            device_type: /Mobi|Android/i.test(navigator.userAgent) ? 'Mobile' : 'Desktop',
            touch_support: 'ontouchstart' in window || navigator.maxTouchPoints > 0,
            cookies_enabled: navigator.cookieEnabled,
            microphone_available: false, // Default to false
        };
        
        // Try to check microphone status quickly if possible, otherwise use default
        if (navigator.mediaDevices && navigator.mediaDevices.getUserMedia) {
            navigator.mediaDevices.getUserMedia({ audio: true })
                .then((stream) => {
                    deviceInfo.microphone_available = true;
                    stream.getTracks().forEach(track => track.stop());
                    $("#device_info_input").val(JSON.stringify(deviceInfo));
                    submitDeviceTest();
                })
                .catch(() => {
                    deviceInfo.microphone_available = false;
                    $("#device_info_input").val(JSON.stringify(deviceInfo));
                    submitDeviceTest();
                });
        } else {
            $("#device_info_input").val(JSON.stringify(deviceInfo));
            submitDeviceTest();
        }

        function submitDeviceTest() {
            confirmAndSubmit({
                formId: "device_test_form",
                url: "/student/device-test/submit",
                onSuccess: (data) => {
                    fetchSuccess({
                        title: data.message,
                        url: data.redirect
                    });
                }
            });
        }
    });

});

function fetchSuccess(data) {
    Swal.close();
    swal.fire({
        'icon': 'success',
        'title': data.title
    }).then(() => {
        window.location.href = data.url;
    });
}