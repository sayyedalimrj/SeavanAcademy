<?php
// Seavan Academy theme, GPL v3 or later.
defined('MOODLE_INTERNAL') || die();

$primary = new \core\navigation\output\primary($PAGE);
$menu = $primary->export_for_template($OUTPUT);
echo $OUTPUT->render_from_template('theme_seavan/workspace', [
    'output' => $OUTPUT,
    'bodyattributes' => $OUTPUT->body_attributes(['sa-workspace']),
    'shell' => $OUTPUT->seavan_shell(),
    'usermenu' => $menu['user'],
]);
