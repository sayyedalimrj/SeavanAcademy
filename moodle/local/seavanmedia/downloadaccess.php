<?php
// Seavan Academy, GPL v3 or later.
defined('MOODLE_INTERNAL') || die();

/** The Moodle preference stores one approval record per learner and course. */
function sam_download_preference(int $courseid): string {
    return 'seavan_download_' . $courseid;
}

function sam_download_request(int $courseid, int $userid): array {
    global $DB;

    $json = $DB->get_field('user_preferences', 'value', [
        'userid' => $userid, 'name' => sam_download_preference($courseid),
    ]);
    return $json ? (json_decode($json, true) ?: []) : [];
}

/** Use Moodle's active enrolment API without using the current session's enrolment cache. */
function sam_download_enrolled(int $courseid, int $userid): bool {
    global $CFG, $DB;
    require_once($CFG->libdir . '/enrollib.php');

    return $userid > 0 && $courseid !== SITEID && !isguestuser($userid) &&
        $DB->record_exists('user', ['id' => $userid, 'deleted' => 0, 'suspended' => 0]) &&
        enrol_get_enrolment_end($courseid, $userid) !== false;
}

/** Change the request under a lock so two managers cannot race a decision. */
function sam_set_download_request(stdClass $course, int $userid, string $action, string $note = ''): void {
    global $USER;

    $manager = $action !== 'request';
    if ($manager) {
        require_capability('moodle/site:config', context_system::instance());
    } else if ($USER->id != $userid || !sam_download_enrolled($course->id, $userid)) {
        throw new moodle_exception('invalidrequest');
    }
    if (!local_seavanmedia_is_course($course)) {
        throw new moodle_exception('invalidrequest');
    }
    $preference = sam_download_preference($course->id);
    $lock = \core\lock\lock_config::get_lock_factory('local_seavanmedia')->get_lock($preference . ':' . $userid, 5);
    if (!$lock) {
        throw new moodle_exception('invalidrequest');
    }
    try {
        $current = sam_download_request($course->id, $userid);
        $status = $current['status'] ?? '';
        if ($action === 'request' && !in_array($status, ['pending', 'approved'], true)) {
            $current = [
                'status' => 'pending', 'note' => core_text::substr(trim($note), 0, 300), 'requested' => time(),
            ];
        } else if ($action === 'approve' && $status === 'pending' && sam_download_enrolled($course->id, $userid)) {
            $current['status'] = 'approved';
        } else if ($action === 'decline' && $status === 'pending') {
            $current['status'] = 'declined';
        } else if ($action === 'revoke' && $status === 'approved') {
            $current['status'] = 'revoked';
        } else {
            return;
        }
        if ($manager) {
            $current['reviewer'] = (int)$USER->id;
            $current['reviewed'] = time();
        }
        set_user_preference($preference, json_encode($current, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $userid);
    } finally {
        $lock->release();
    }
}

/** Only include files the learner can see under Moodle's activity restrictions. */
function sam_download_inventory(stdClass $course, ?array $files = null): array {
    $files ??= local_seavanmedia_course_files($course);
    $visibility = sam_session_visibility($course);
    return array_filter($files, static fn($file) => $visibility[sam_session_id($file)] ?? true);
}

function sam_download_status_labels(): array {
    return [
        'pending' => 'در انتظار بررسی',
        'approved' => 'تأیید شده',
        'declined' => 'رد شده',
        'revoked' => 'لغو شده',
    ];
}
