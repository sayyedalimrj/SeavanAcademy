<?php
// Keep imported Moodle media activities usable if the local web port changes.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
define('CLI_SCRIPT', true);
require(__DIR__ . '/../moodle/config.php');

if (get_config('local_seavanmedia', 'native_media_origin') === $CFG->wwwroot) {
    exit;
}
$sql = "SELECT u.id, u.externalurl, cm.course
          FROM {url} u
          JOIN {course_modules} cm ON cm.instance = u.id
          JOIN {modules} m ON m.id = cm.module
         WHERE m.name = :module AND (cm.idnumber = :player OR " . $DB->sql_like('cm.idnumber', ':session') . ')';
$changed = [];
foreach ($DB->get_records_sql($sql, ['module' => 'url', 'player' => 'seavanmedia-player', 'session' => 'seavan-session-%']) as $activity) {
    if (!preg_match('~^http://127[.]0[.]0[.]1:[0-9]+(/local/seavanmedia/view[.]php\\?[^#]+)$~D', $activity->externalurl, $parts)) {
        continue;
    }
    $updated = $CFG->wwwroot . $parts[1];
    if ($updated !== $activity->externalurl) {
        $DB->set_field('url', 'externalurl', $updated, ['id' => $activity->id]);
        $changed[$activity->course] = true;
    }
}
foreach (array_keys($changed) as $courseid) {
    rebuild_course_cache($courseid, true);
}
set_config('native_media_origin', $CFG->wwwroot, 'local_seavanmedia');
