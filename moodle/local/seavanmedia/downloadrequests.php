<?php
require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

require_login();
$context = context_system::instance();
require_capability('moodle/site:config', $context);
$url = new moodle_url('/local/seavanmedia/downloadrequests.php');
$coursefilter = max(0, optional_param('course', 0, PARAM_INT));
$filter = optional_param('filter', 'pending', PARAM_ALPHA);
$labels = sam_download_status_labels();
if ($filter !== 'all' && !isset($labels[$filter])) {
    $filter = 'pending';
}
$url->params(['course' => $coursefilter, 'filter' => $filter]);

if (data_submitted()) {
    require_sesskey();
    $course = get_course(required_param('id', PARAM_INT));
    $userid = required_param('user', PARAM_INT);
    $action = required_param('action', PARAM_ALPHA);
    if (!in_array($action, ['approve', 'decline', 'revoke'], true)) {
        throw new moodle_exception('invalidrequest');
    }
    if ($action === 'approve' && !sam_download_enrolled($course->id, $userid)) {
        redirect($url, 'فراگیر در حال حاضر ثبت‌نام فعال ندارد.', null, \core\output\notification::NOTIFY_WARNING);
    }
    sam_set_download_request($course, $userid, $action);
    redirect($url);
}

$PAGE->set_context($context);
$PAGE->set_url($url);
$PAGE->set_pagelayout(($CFG->theme ?? '') === 'seavan' ? 'seavanworkspace' : 'standard');
$PAGE->requires->css('/local/seavanmedia/download-center.css');
$PAGE->add_body_class('seavan-workspace');
$PAGE->set_title('درخواست‌های دانلود');
$PAGE->set_heading('درخواست‌های دانلود');

echo $OUTPUT->header();
echo html_writer::start_div('seavan-shell sa-dl');
echo html_writer::tag('h1', 'درخواست‌های دانلود', ['class' => 'sa-page-title']);
echo html_writer::tag('p', 'مجوز دانلود برای هر فراگیر و هر دوره جداگانه صادر می‌شود.', ['class' => 'seavan-note']);
echo html_writer::start_tag('nav', ['class' => 'sa-dl-tabs', 'aria-label' => 'وضعیت درخواست دانلود']);
foreach (['pending' => 'در انتظار', 'approved' => 'تأییدشده', 'all' => 'همه درخواست‌ها'] as $key => $label) {
    echo html_writer::link(new moodle_url($url, ['filter' => $key]), $label,
        $key === $filter ? ['aria-current' => 'page'] : []);
}
echo html_writer::end_tag('nav');

$params = ['prefix' => $DB->sql_like_escape('seavan_download_') . '%'];
$where = $DB->sql_like('up.name', ':prefix') . ' AND u.deleted = 0';
if ($filter !== 'all') {
    $where .= ' AND ' . $DB->sql_like('up.value', ':status');
    $params['status'] = $DB->sql_like_escape('{"status":"' . $filter . '"') . '%';
}
if ($coursefilter) {
    $where .= ' AND up.name = :coursepref';
    $params['coursepref'] = sam_download_preference($coursefilter);
}
$fields = \core_user\fields::for_name()->get_required_fields();
$namecolumns = implode(',', array_map(static fn($field) => "u.$field", $fields));
$from = "{user_preferences} up JOIN {user} u ON u.id = up.userid WHERE $where";
$page = max(0, optional_param('page', 0, PARAM_INT));
$total = $DB->count_records_sql("SELECT COUNT(1) FROM $from", $params);
$requests = $DB->get_records_sql(
    "SELECT up.id, up.userid, up.name, up.value, $namecolumns FROM $from ORDER BY up.id DESC",
    $params, $page * 30, 30);
$courses = [];
foreach ($requests as $request) {
    $courseid = (int)substr($request->name, strlen('seavan_download_'));
    $courses[$courseid] = $courseid;
}
$courses = $courses ? $DB->get_records_list('course', 'id', array_values($courses), '', 'id,fullname,idnumber') : [];
echo html_writer::start_div('sa-dl-review');
foreach ($requests as $request) {
    $course = $courses[(int)substr($request->name, strlen('seavan_download_'))] ?? null;
    $details = json_decode($request->value, true) ?: [];
    $status = $details['status'] ?? '';
    if (!$course || !local_seavanmedia_is_course($course) || !isset($labels[$status])) {
        continue;
    }
    $request->id = $request->userid;
    echo html_writer::start_tag('article', ['class' => 'sa-dl-card', 'data-download-request' => $status]);
    echo html_writer::span($labels[$status], 'sa-dl-badge', ['data-status' => $status]);
    echo html_writer::tag('h2', format_string($course->fullname));
    echo html_writer::tag('p', s(fullname($request)) . ' · ' . userdate($details['requested'] ?? 0), ['class' => 'seavan-note']);
    if (!empty($details['note'])) {
        echo html_writer::tag('p', s($details['note']));
    }
    echo html_writer::start_div('sa-dl-actions');
    $actions = match ($status) {
        'pending' => ['approve' => 'تأیید دانلود', 'decline' => 'رد درخواست'],
        'approved' => ['revoke' => 'لغو دسترسی'],
        default => [],
    };
    foreach ($actions as $action => $caption) {
        $actionurl = new moodle_url($url, ['action' => $action, 'id' => $course->id, 'user' => $request->userid]);
        echo $OUTPUT->single_button($actionurl, $caption, 'post', ['type' => $action === 'approve' ? 'primary' : 'secondary']);
    }
    echo html_writer::end_div();
    echo html_writer::end_tag('article');
}
if (!$requests) {
    echo html_writer::div('درخواستی در این فهرست نیست.', 'seavan-empty');
}
echo html_writer::end_div();
echo $OUTPUT->paging_bar($total, $page, 30, $url);
echo html_writer::end_div();
echo $OUTPUT->footer();
