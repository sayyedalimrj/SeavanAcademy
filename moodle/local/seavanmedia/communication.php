<?php
// Course communication shortcuts for the native Moodle forums and conversations.
require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/enrollib.php');
require_once($CFG->libdir . '/grouplib.php');

$id = required_param('id', PARAM_INT);
$course = get_course($id);
require_login($course, false);
if (isguestuser() || $course->id == SITEID) {
    throw new moodle_exception('invalidrequest');
}
$context = context_course::instance($id);
$url = new moodle_url('/local/seavanmedia/communication.php', ['id' => $id]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout(($CFG->theme ?? '') === 'seavan' ? 'seavanworkspace' : 'standard');
$PAGE->add_body_class('seavan-workspace');
$PAGE->requires->css('/local/seavanmedia/hub.css');
$PAGE->set_title('ارتباطات دوره');
$PAGE->set_heading('ارتباطات دوره');

$messaging = !empty($CFG->messaging);
$groups = [];
$staff = [];
if ($messaging) {
    foreach (groups_get_all_groups($id, $USER->id) as $group) {
        $conversation = \core_message\api::get_conversation_by_area('core_group', 'groups', $group->id, $context->id);
        if ($conversation && $conversation->enabled && \core_message\api::is_user_in_conversation($USER->id, $conversation->id)) {
            $groups[] = [$group, new moodle_url('/message/index.php', ['convid' => $conversation->id])];
        }
    }
    if (has_capability('moodle/site:sendmessage', context_system::instance())) {
        $namefields = \core_user\fields::for_name()->get_required_fields();
        $fields = 'u.id,u.deleted,u.suspended,' . implode(',', array_map(static fn($field) => "u.$field", $namefields));
        foreach (get_enrolled_users($context, 'moodle/course:update', 0, $fields, 'u.lastname, u.firstname, u.id', 0, 20, true) as $teacher) {
            if ($teacher->id != $USER->id && !$teacher->deleted && !$teacher->suspended &&
                    \core_message\api::can_send_message($teacher->id, $USER->id)) {
                $staff[] = [$teacher, new moodle_url('/message/index.php', ['id' => $teacher->id])];
            }
        }
    }
}

$announcements = [];
$forums = get_fast_modinfo($course)->get_instances_of('forum');
foreach ($DB->get_records('forum', ['course' => $id, 'type' => 'news'], 'id', 'id,name') as $forum) {
    $module = $forums[$forum->id] ?? null;
    if ($module && $module->uservisible && has_capability('mod/forum:viewdiscussion', $module->context)) {
        $announcements[] = [$module, format_string($forum->name, true, ['context' => $module->context])];
    }
}

$card = static function(moodle_url $to, string $title, string $detail, string $icon, string $kind) use ($OUTPUT): string {
    $symbol = html_writer::span($OUTPUT->pix_icon($icon, ''), 'sa-hub-icon', ['aria-hidden' => 'true']);
    $content = $symbol . html_writer::tag('strong', $title) . html_writer::tag('small', $detail);
    return html_writer::link($to, $content, ['class' => 'sa-hub-card sa-hub-card--compact', 'data-communication' => $kind]);
};
$section = static function(string $title, string $color, string $cards, string $empty = ''): string {
    return html_writer::tag('section', html_writer::tag('h2', $title, ['class' => 'sa-hub-title']) .
        ($cards ? html_writer::div($cards, 'sa-hub-grid') : html_writer::div($empty, 'seavan-empty')),
        ['class' => 'sa-hub-section sa-hub-' . $color]);
};

echo $OUTPUT->header();
echo html_writer::start_div('seavan-shell');
echo html_writer::div(html_writer::link(new moodle_url('/course/view.php', ['id' => $id]), 'بازگشت به دوره'), 'sa-admin-back');
echo html_writer::div(html_writer::div(html_writer::tag('h1', 'ارتباطات دوره') .
    html_writer::tag('p', format_string($course->fullname, true, ['context' => $context]))), 'sa-dashboard-lead');

$cards = '';
foreach ($announcements as [$module, $name]) {
    $cards .= $card($module->url, $name, 'خبرها و اطلاعیه‌های مدرس', 'i/notifications', 'announcements');
}
echo $section('اطلاعیه‌ها', 'amber', $cards, 'تابلوی اطلاعیه‌ای برای این دوره در دسترس نیست.');

if ($messaging) {
    $cards = '';
    foreach ($groups as [$group, $link]) {
        $cards .= $card($link, format_string($group->name, true, ['context' => $context]), 'باز کردن گفت‌وگوی گروه', 'i/users', 'group');
    }
    echo $section('گفت‌وگوهای گروهی', 'green', $cards, 'برای گروه‌های شما گفت‌وگویی فعال نیست.');

    $cards = '';
    foreach ($staff as [$teacher, $link]) {
        $cards .= $card($link, s(fullname($teacher)), 'شروع گفت‌وگوی خصوصی', 'i/sendmessage', 'teacher');
    }
    echo $section('ارتباط با مدرس', 'violet', $cards, 'در حال حاضر مدرسی برای پیام مستقیم در دسترس نیست.');
}

$cards = '';
if (has_capability('moodle/course:managegroups', $context)) {
    $cards .= $card(new moodle_url('/group/index.php', ['id' => $id]), 'گروه‌ها و گفت‌وگو', 'اعضا و فعال‌سازی گفت‌وگوی گروه‌ها', 'i/users', 'manage-groups');
}
if ($messaging && has_all_capabilities([
        'moodle/course:viewparticipants', 'moodle/course:bulkmessaging', 'moodle/site:sendmessage',
    ], $context)) {
    $cards .= $card(new moodle_url('/user/index.php', ['id' => $id]), 'پیام به فراگیران منتخب', 'انتخاب فراگیران از فهرست شرکت‌کنندگان', 'i/sendmessage', 'bulk');
}
if ($cards) {
    echo $section('ابزارهای مدرس و مدیر', 'blue', $cards);
}

echo html_writer::end_div();
echo $OUTPUT->footer();
