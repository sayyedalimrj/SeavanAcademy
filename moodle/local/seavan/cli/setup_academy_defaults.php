<?php
// Seavan Academy, GPL v3 or later.
define('CLI_SCRIPT', true);
require(__DIR__ . '/../../../config.php');

if (!class_exists(\calendartype_jalali\structure::class)) {
    throw new coding_exception('The Persian calendar is missing from the Academy installation.');
}

$previous = $CFG->calendartype ?? 'gregorian';
if ($previous === 'gregorian') {
    $transaction = $DB->start_delegated_transaction();
    // Older accounts stored the site default instead of inheriting it from the site.
    $DB->set_field('user', 'calendartype', '', ['calendartype' => 'gregorian', 'deleted' => 0]);
    set_config('calendar_startwday', 6);
    set_config('calendartype', 'jalali');
    $transaction->allow_commit();
}

// Restore personal events that inherited the hidden category selector in the calendar form.
$DB->set_field_select('event', 'categoryid', 0,
    'eventtype = ? AND categoryid <> 0 AND courseid = 0 AND groupid = 0 AND userid > 0', ['user']);

// Make staff discoverable outside a shared course while preserving explicitly configured policy.
if (!empty($CFG->messaging) && !$DB->record_exists_select('config_log', 'name = ? AND userid > 0', ['messagingallusers'])) {
    set_config('messagingallusers', 1);
}
