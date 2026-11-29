<?php
require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_once(__DIR__ . '/integration.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/mod/choice/lib.php');

$id = required_param('id', PARAM_INT);
$course = local_seavanmedia_require_course($id);
$context = context_course::instance($id);
require_capability('moodle/course:manageactivities', $context);
$url = new moodle_url('/local/seavanmedia/checkpoints.php', ['id' => $id]);
$setting = 'checkpoints_' . $id;
$selected = optional_param('session', '', PARAM_ALPHANUM);
$canpoll = has_capability('mod/choice:addinstance', $context) && course_allowed_module($course, 'choice');
$files = [];
foreach (local_seavanmedia_course_files($course) as $file) {
    if (in_array($file['kind'], ['video', 'audio'], true)) {
        $files[sam_session_id($file)] = $file;
    }
}
$activities = array_filter(get_fast_modinfo($course)->get_cms(), static fn($cm) =>
    in_array($cm->modname, ['quiz', 'feedback', 'choice'], true) && !$cm->deletioninprogress && $cm->url);
$rows = json_decode(get_config('local_seavanmedia', $setting) ?: '{}', true) ?: [];
if (data_submitted()) {
    require_sesskey();
    $lock = \core\lock\lock_config::get_lock_factory('local_seavanmedia')->get_lock($setting, 5);
    if (!$lock) {
        throw new moodle_exception('invalidrequest');
    }
    try {
        $rows = json_decode(get_config('local_seavanmedia', $setting) ?: '{}', true) ?: [];
        $action = required_param('action', PARAM_ALPHA);
        if ($action === 'delete') {
            unset($rows[required_param('entry', PARAM_ALPHANUMEXT)]);
        } else if (in_array($action, ['add', 'createpoll'], true)) {
            $session = required_param('session', PARAM_ALPHANUM);
            $timing = required_param('timing', PARAM_ALPHA);
            $seconds = $timing === 'during' ? required_param('seconds', PARAM_INT) : 0;
            if (!isset($files[$session]) || !in_array($timing, ['during', 'after'], true) ||
                    ($timing === 'during' && ($seconds < 1 || $seconds > 864000)) || count($rows) >= 1000) {
                throw new moodle_exception('invalidrequest');
            }
            if ($action === 'createpoll') {
                require_capability('mod/choice:addinstance', $context);
                $section = 0;
                foreach (get_fast_modinfo($course)->get_instances_of('url') as $cm) {
                    if ($cm->idnumber === 'seavan-session-' . $session && !$cm->deletioninprogress) {
                        $section = $cm->sectionnum;
                        break;
                    }
                }
                [$module] = can_add_moduleinfo($course, 'choice', $section);
                $question = trim(required_param('question', PARAM_TEXT));
                $lines = preg_split('/\R/u', required_param('options', PARAM_RAW));
                $options = array_values(array_unique(array_filter(array_map(
                    static fn($line) => trim(clean_param($line, PARAM_TEXT)), $lines ?: []), 'strlen')));
                if ($question === '' || core_text::strlen($question) > 255 || count($options) < 2 || count($options) > 8 ||
                        array_filter($options, static fn($option) => core_text::strlen($option) > 160)) {
                    redirect(new moodle_url($url, ['session' => $session]),
                        'یک پرسش و ۲ تا ۸ گزینهٔ متفاوت بنویسید. هر گزینه در یک خط و حداکثر ۱۶۰ نویسه باشد.',
                        null, \core\output\notification::NOTIFY_ERROR);
                }
                $pollkey = 'seavan-poll-' . hash('sha256', json_encode([$session, $question, $options], JSON_THROW_ON_ERROR));
                $existing = $DB->get_field('course_modules', 'id', ['course' => $id, 'module' => $module->id,
                    'idnumber' => $pollkey, 'deletioninprogress' => 0]);
                if (!$existing) {
                    $transaction = $DB->start_delegated_transaction();
                    $poll = add_moduleinfo((object)[
                        'modulename' => 'choice', 'module' => $module->id, 'section' => $section, 'visible' => 1,
                        'name' => $question, 'intro' => '', 'introformat' => FORMAT_HTML, 'cmidnumber' => $pollkey,
                        'option' => $options, 'display' => CHOICE_DISPLAY_VERTICAL, 'publish' => CHOICE_PUBLISH_ANONYMOUS,
                        'showresults' => CHOICE_SHOWRESULTS_NOT, 'allowupdate' => 0, 'allowmultiple' => 0,
                        'limitanswers' => 0, 'timeopen' => 0, 'timeclose' => 0, 'completion' => 0,
                    ], $course);
                    $existing = $poll->coursemodule;
                }
                $activity = (int)$existing;
            } else {
                $activity = required_param('activity', PARAM_INT);
                if (!isset($activities[$activity])) {
                    throw new moodle_exception('invalidrequest');
                }
            }
            $entry = hash('sha256', "$session:$activity:$timing:$seconds");
            $rows[$entry] = compact('session', 'activity', 'timing', 'seconds');
        } else {
            throw new moodle_exception('invalidrequest');
        }
        set_config($setting, json_encode($rows, JSON_THROW_ON_ERROR), 'local_seavanmedia');
        if (isset($transaction)) {
            $transaction->allow_commit();
        }
    } catch (Throwable $error) {
        if (isset($transaction)) {
            $transaction->rollback($error);
        }
        throw $error;
    } finally {
        $lock->release();
    }
    if ($action === 'createpoll') {
        redirect(new moodle_url($url, ['session' => $session]), 'نظرسنجی برای جلسه ثبت شد.');
    }
    redirect($url);
}

$PAGE->set_context($context);
$PAGE->set_url($url);
$PAGE->set_pagelayout('seavanworkspace');
$PAGE->add_body_class('seavan-workspace');
$PAGE->set_title('آزمون و نظرسنجی کنار ویدیو');
$PAGE->set_heading(format_string($course->fullname));
echo $OUTPUT->header();
echo html_writer::start_div('seavan-shell');
echo html_writer::tag('h1', 'آزمون و نظرسنجی کنار ویدیو', ['class' => 'sa-page-title']);
echo html_writer::link(new moodle_url('/course/view.php', ['id' => $id]), 'ویرایش فعالیت‌ها در مودل', ['class' => 'btn btn-outline-primary mb-3']);
echo html_writer::tag('p', 'فعالیت موجود را به ویدیو وصل کنید یا برای همین جلسه یک نظرسنجی تازه بسازید.');
$fileoptions = array_map(static fn($file) => s($file['rel']), $files);
$initial = isset($files[$selected]) ? $selected : array_key_first($fileoptions);
if ($fileoptions && $canpoll) {
    echo html_writer::start_tag('section', ['class' => 'sa-poll-panel mb-4', 'id' => 'session-poll']);
    echo html_writer::tag('h2', 'ساخت نظرسنجی جلسه');
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false)]);
    foreach (['sesskey' => sesskey(), 'action' => 'createpoll'] as $key => $value) {
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $key, 'value' => $value]);
    }
    echo html_writer::start_div('sa-poll-fields');
    echo html_writer::tag('label', 'جلسه', ['for' => 'sa-poll-session']);
    echo html_writer::select($fileoptions, 'session', $initial, false, ['id' => 'sa-poll-session', 'class' => 'form-control']);
    echo html_writer::tag('label', 'پرسش نظرسنجی', ['for' => 'sa-poll-question']);
    echo html_writer::empty_tag('input', ['name' => 'question', 'id' => 'sa-poll-question', 'class' => 'form-control',
        'maxlength' => 255, 'required' => 'required']);
    echo html_writer::tag('label', 'گزینه‌ها، هر گزینه در یک خط', ['for' => 'sa-poll-options']);
    echo html_writer::tag('textarea', '', ['name' => 'options', 'id' => 'sa-poll-options', 'class' => 'form-control',
        'rows' => 4, 'maxlength' => 1500, 'required' => 'required', 'placeholder' => "روشن و کاربردی بود\nبه توضیح بیشتری نیاز دارم"]);
    echo html_writer::tag('label', 'زمان نمایش', ['for' => 'sa-poll-timing']);
    echo html_writer::select(['after' => 'بعد از ویدیو', 'during' => 'حین ویدیو'], 'timing', 'after', false,
        ['id' => 'sa-poll-timing', 'class' => 'form-control']);
    echo html_writer::tag('label', 'ثانیهٔ نمایش در حالت حین ویدیو', ['for' => 'sa-poll-seconds']);
    echo html_writer::empty_tag('input', ['name' => 'seconds', 'id' => 'sa-poll-seconds', 'type' => 'number',
        'class' => 'form-control', 'min' => 0, 'max' => 864000, 'value' => 0]);
    echo html_writer::end_div();
    echo html_writer::tag('button', 'ساخت و اتصال نظرسنجی', ['type' => 'submit', 'class' => 'btn btn-primary mt-3']);
    echo html_writer::end_tag('form');
    echo html_writer::end_tag('section');
}
if ($files && $activities) {
    $options = array_map(static fn($cm) => s($cm->name), $activities);
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false), 'class' => 'card p-3 mb-3']);
    foreach (['sesskey' => sesskey(), 'action' => 'add'] as $key => $value) {
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $key, 'value' => $value]);
    }
    foreach (['session' => ['جلسه', $fileoptions], 'activity' => ['فعالیت', $options],
            'timing' => ['زمان نمایش', ['after' => 'بعد از ویدیو', 'during' => 'حین ویدیو']]] as $key => [$label, $values]) {
        echo html_writer::tag('label', $label, ['for' => 'sa-cp-' . $key]);
        echo html_writer::select($values, $key, $key === 'session' ? $initial : array_key_first($values), false,
            ['id' => 'sa-cp-' . $key, 'class' => 'form-control mb-2']);
    }
    echo html_writer::tag('label', 'ثانیهٔ نمایش در حالت «حین ویدیو»', ['for' => 'sa-cp-seconds']);
    echo html_writer::empty_tag('input', ['type' => 'number', 'name' => 'seconds', 'id' => 'sa-cp-seconds',
        'min' => 0, 'value' => 0, 'class' => 'form-control mb-2']);
    echo html_writer::tag('button', 'ثبت زمان نمایش', ['type' => 'submit', 'class' => 'btn btn-primary']);
    echo html_writer::end_tag('form');
}
$table = new html_table();
$table->head = ['جلسه', 'فعالیت', 'زمان نمایش', 'عملیات'];
foreach ($rows as $key => $row) {
    $file = $files[$row['session']] ?? null;
    $activity = $activities[$row['activity']] ?? null;
    $table->data[] = [
        s($file['rel'] ?? 'جلسه در دسترس نیست'),
        $activity ? html_writer::link($activity->url, s($activity->name)) : 'فعالیت در دسترس نیست',
        $row['timing'] === 'during' ? (int)$row['seconds'] . ' ثانیه' : 'پس از پایان',
        $OUTPUT->single_button(new moodle_url($url, ['action' => 'delete', 'entry' => $key]), 'برداشتن زمان نمایش', 'post'),
    ];
}
if ($table->data) {
    echo html_writer::div(html_writer::table($table), 'table-responsive');
}
echo html_writer::end_div();
echo $OUTPUT->footer();
