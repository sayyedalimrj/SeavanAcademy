<?php
// Seavan Academy, GPL v3 or later.
defined('MOODLE_INTERNAL') || die();

/** Deliver an access-workflow update through Moodle's normal notification preferences. */
function sam_access_notification(string $type, stdClass $recipient, string $subject, moodle_url $target, string $label): void {
    global $DB;

    if (!\core_user::is_real_user($recipient->id, true) || !empty($recipient->suspended) ||
            !$DB->record_exists('message_providers', ['component' => 'local_seavanmedia', 'name' => $type])) {
        return;
    }
    $message = new \core\message\message();
    $message->component = 'local_seavanmedia';
    $message->name = $type;
    $message->userfrom = \core_user::get_noreply_user();
    $message->userto = $recipient;
    $message->subject = $subject;
    $message->fullmessage = $subject;
    $message->fullmessageformat = FORMAT_PLAIN;
    $message->smallmessage = $subject;
    $message->notification = 1;
    $message->contexturl = $target->out(false);
    $message->contexturlname = $label;
    try {
        message_send($message);
    } catch (\moodle_exception $exception) {
        // A processor error must not undo the recorded enrolment or approval.
        error_log('Seavan Academy could not send an access notification (' . get_class($exception) . ').');
    }
}
