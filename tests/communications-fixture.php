<?php
// Seed real Moodle objects and verify notification delivery after the browser checks.
define('CLI_SCRIPT', true);
require(__DIR__ . '/../moodle/config.php');
require_once($CFG->dirroot . '/group/lib.php');
require_once($CFG->libdir . '/testing/generator/lib.php');
require_once($CFG->libdir . '/enrollib.php');
require_once($CFG->dirroot . '/user/lib.php');
if ($CFG->wwwroot !== 'http://127.0.0.1:8080') {
    throw new RuntimeException('CI only');
}
$admin = get_admin();
\core\session\manager::set_user($admin);
$learner = $DB->get_record('user', ['username' => 'ci-learner'], '*', MUST_EXIST);

if (in_array('--verify', $argv, true)) {
    $subject = $DB->sql_like('n.subject', ':subject');
    foreach ([
        [$admin->id, 'downloadrequest', 'درخواست دانلود دورهٔ CI Media Course'],
        [$learner->id, 'accessdecision', 'درخواست دانلود CI Media Course · تأیید شده'],
        [$learner->id, 'accessdecision', 'درخواست دانلود CI Media Course · لغو شده'],
        [$learner->id, 'accessdecision', 'درخواست عضویت در Other Course · تأیید شد'],
    ] as [$recipient, $event, $label]) {
        $exists = $DB->record_exists_sql("SELECT n.id
              FROM {notifications} n
              JOIN {message_popup_notifications} p ON p.notificationid = n.id
             WHERE n.useridto = :recipient AND n.component = :component AND n.eventtype = :event AND $subject",
            ['recipient' => $recipient, 'component' => 'local_seavanmedia', 'event' => $event,
                'subject' => $DB->sql_like_escape($label)]);
        if (!$exists) {
            throw new RuntimeException('Expected a Moodle popup for ' . $label);
        }
    }
    echo "PASS: Moodle popup notifications delivered to the actual reviewer or learner after each access decision.\n";
    exit;
}

$course = $DB->get_record('course', ['fullname' => 'CI Media Course'], '*', MUST_EXIST);
$context = context_course::instance($course->id);
$group = $DB->get_record('groups', ['courseid' => $course->id, 'name' => 'CI Training Group']);
$groupid = $group ? $group->id : groups_create_group((object)[
    'courseid' => $course->id,
    'name' => 'CI Training Group',
    'enablemessaging' => 1,
]);
$instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
$role = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
enrol_get_plugin('manual')->enrol_user($instance, $admin->id, $role);
$empty = $DB->get_field('user', 'id', ['username' => 'ci-report-empty']);
if (!$empty) {
    $empty = user_create_user((object)[
        'username' => 'ci-report-empty', 'firstname' => 'CI', 'lastname' => 'Report Empty',
        'email' => 'ci-report-empty@example.invalid', 'auth' => 'manual', 'confirmed' => 1,
        'mnethostid' => $CFG->mnet_localhost_id, 'password' => 'Ci-Unused-Only!2026',
    ], true, false);
}
$studentrole = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
enrol_get_plugin('manual')->enrol_user($instance, $empty, $studentrole);
if (!groups_add_member($groupid, $admin->id) || !groups_add_member($groupid, $learner->id)) {
    throw new RuntimeException('Unable to add the enrolled test users to their group');
}
$convo = \core_message\api::get_conversation_by_area('core_group', 'groups', $groupid, $context->id);
if (!$convo || !$convo->enabled) {
    throw new RuntimeException('Unable to seed an enabled group conversation');
}
if (!$DB->record_exists('forum', ['course' => $course->id, 'type' => 'news'])) {
    $generator = new testing_data_generator();
    $generator->create_module('forum', ['course' => $course->id, 'name' => 'CI Course Announcements', 'type' => 'news']);
}
echo json_encode(['group' => $convo->id, 'admin' => $admin->id, 'learner' => $learner->id], JSON_THROW_ON_ERROR);
