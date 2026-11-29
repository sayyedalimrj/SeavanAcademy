<?php
require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_once(__DIR__ . '/bundlelib.php');

$id = required_param('id', PARAM_INT);
$course = local_seavanmedia_require_course($id);
$PAGE->set_course($course);
$url = new moodle_url('/local/seavanmedia/downloads.php', ['id' => $id]);
$bundleurl = new moodle_url('/local/seavanmedia/bundle.php', ['id' => $id, 'sesskey' => sesskey()]);
$bundle = static fn(array $parameters) => new moodle_url($bundleurl, $parameters);
$approved = sam_download_allowed($id);
$canrequest = !empty($CFG->seavanprotectedmedia) && sam_download_enrolled($id, (int)$USER->id);
$state = $canrequest ? (sam_download_request($id, (int)$USER->id)['status'] ?? '') : '';
$folder = optional_param('folder', '', PARAM_RAW);
$planmode = optional_param('plan', false, PARAM_BOOL);
$selection = false;
$files = $approved ? sam_download_inventory($course) : [];

if (data_submitted()) {
    require_sesskey();
    $action = required_param('action', PARAM_ALPHA);
    if ($action === 'request' && $canrequest && !$approved) {
        sam_set_download_request($course, (int)$USER->id, 'request', optional_param('note', '', PARAM_TEXT));
        redirect($url, 'درخواست دانلود ثبت شد.');
    } else if ($action === 'plan' && $approved) {
        $planmode = true;
        $selection = true;
        $files = sam_bundle_selection($files, optional_param_array('files', [], PARAM_ALPHANUM), $url);
    } else {
        throw new moodle_exception('invalidrequest');
    }
}
if ($approved && $planmode && !$selection && $folder !== '') {
    $files = sam_bundle_folder($files, $folder);
}

$PAGE->set_url($url);
$PAGE->set_context(context_course::instance($id));
$PAGE->set_pagelayout(($CFG->theme ?? '') === 'seavan' ? 'seavanworkspace' : 'standard');
$PAGE->requires->css('/local/seavanmedia/download-center.css');
$PAGE->requires->js(new moodle_url('/local/seavanmedia/download-center.js'));
$PAGE->add_body_class('seavan-workspace');
$PAGE->set_title('دانلود دوره');
$PAGE->set_heading('دانلود دوره');

echo $OUTPUT->header();
echo html_writer::start_div('seavan-shell sa-dl');
echo html_writer::div(html_writer::link(new moodle_url('/local/seavanmedia/view.php', ['id' => $id]), 'بازگشت به دوره'), 'sa-admin-back');
echo html_writer::tag('h1', 'دانلود دوره', ['class' => 'sa-page-title']);
$title = format_string($course->fullname);
$hidden = static fn(string $name, $value) => html_writer::empty_tag('input', [
    'type' => 'hidden', 'name' => $name, 'value' => $value,
]);

if (!$approved) {
    $labels = sam_download_status_labels();
    echo html_writer::start_div('sa-dl-card sa-dl-request');
    echo html_writer::tag('h2', $title);
    if (isset($labels[$state])) {
        echo html_writer::span($labels[$state], 'sa-dl-badge', ['data-status' => $state]);
    }
    if (!$canrequest) {
        echo html_writer::tag('p', 'فراگیران دارای ثبت‌نام فعال می‌توانند درخواست دانلود دوره را ثبت کنند.');
    } else if ($state === 'pending') {
        echo html_writer::tag('p', 'پس از تأیید مدیر، فایل‌ها و بسته‌های دوره در همین صفحه قابل دریافت هستند.');
    } else {
        echo html_writer::tag('p', 'برای دریافت فیلم‌ها و فایل‌های این دوره، درخواست دسترسی را برای مدیر ثبت کنید.');
        echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out_omit_querystring()]);
        echo $hidden('id', $id) . $hidden('sesskey', sesskey()) . $hidden('action', 'request');
        echo html_writer::tag('label', 'توضیح برای مدیر (اختیاری)', ['for' => 'sa-download-note']);
        echo html_writer::tag('textarea', '', [
            'id' => 'sa-download-note', 'name' => 'note', 'rows' => 3, 'maxlength' => 300, 'class' => 'form-control mb-3',
        ]);
        echo html_writer::tag('button', 'ارسال درخواست دانلود', ['type' => 'submit', 'class' => 'btn btn-primary']);
        echo html_writer::end_tag('form');
    }
    echo html_writer::end_div();
} else if (!$files) {
    echo html_writer::div('فایل قابل دریافت در این فهرست وجود ندارد.', 'seavan-empty');
} else if ($planmode) {
    $parts = sam_bundle_parts($files);
    $scope = $selection ? 'فایل‌های منتخب' : ($folder === '' ? 'دوره کامل' : ($folder === '.' ? 'فایل‌های اصلی دوره' : s($folder)));
    echo html_writer::tag('h2', $scope, ['class' => 'seavan-section']);
    echo html_writer::tag('p', 'بسته‌ها مستقل‌اند. هر بخش را جداگانه دریافت و باز کنید.', ['class' => 'seavan-note']);
    echo html_writer::link($url, 'بازگشت به انتخاب فایل‌ها', ['class' => 'btn btn-outline-primary mb-3']);
    echo html_writer::start_div('sa-dl-review');
    $revision = sam_bundle_revision($files);
    foreach ($parts as $index => $part) {
        $caption = 'دریافت بخش ' . ($index + 1);
        echo html_writer::start_tag('article', ['class' => 'sa-dl-card']);
        echo html_writer::tag('h2', 'بخش ' . ($index + 1) . ' از ' . count($parts));
        echo html_writer::tag('p', count($part['files']) . ' فایل · ' . display_size($part['size']), ['class' => 'seavan-note']);
        if ($part['direct']) {
            echo html_writer::link(local_seavanmedia_url($id, array_key_first($part['files']), true),
                $caption . ' (فایل اصلی)', ['class' => 'btn btn-primary']);
        } else if ($selection) {
            echo html_writer::start_tag('form', ['method' => 'post', 'action' => $bundleurl->out_omit_querystring()]);
            echo $hidden('mode', 'selected') . $hidden('id', $id) . $hidden('sesskey', sesskey());
            foreach (array_keys($part['files']) as $key) {
                echo $hidden('files[]', $key);
            }
            echo html_writer::tag('button', $caption, ['type' => 'submit', 'class' => 'btn btn-primary']);
            echo html_writer::end_tag('form');
        } else {
            echo html_writer::link($bundle(['mode' => 'part', 'part' => $index + 1, 'revision' => $revision, 'folder' => $folder]),
                $caption, ['class' => 'btn btn-primary']);
        }
        echo html_writer::end_tag('article');
    }
    echo html_writer::end_div();
} else {
    $groups = [];
    $foldersizes = [];
    foreach ($files as $file) {
        $path = dirname($file['rel']);
        $groups[$path][] = $file;
        $foldersizes[$path] = ($foldersizes[$path] ?? 0) + $file['size'];
        if ($path !== '.') {
            for ($parent = dirname($path); $parent !== '.'; $parent = dirname($parent)) {
                $foldersizes[$parent] = ($foldersizes[$parent] ?? 0) + $file['size'];
                $groups[$parent] ??= [];
            }
        }
    }
    $total = array_sum(array_column($files, 'size'));
    echo html_writer::start_div('sa-dl-hero');
    echo html_writer::div(html_writer::tag('h2', $title) .
        html_writer::tag('p', count($files) . ' فایل · ' . display_size($total)));
    echo html_writer::start_div('sa-dl-actions');
    if ($total <= SEAVAN_BUNDLE_MAX_BYTES) {
        echo html_writer::link($bundle(['mode' => 'course']), 'دانلود کل دوره (ZIP)', ['class' => 'btn btn-primary']);
    }
    echo html_writer::link(new moodle_url($url, ['plan' => 1]), 'دانلود چندبخشی',
        ['class' => 'btn btn-outline-primary']);
    echo html_writer::end_div();
    echo html_writer::end_div();

    echo html_writer::tag('h2', 'پوشه‌ها و فایل‌ها', ['class' => 'seavan-section']);
    echo html_writer::start_tag('form', [
        'method' => 'post', 'action' => $url->out_omit_querystring(), 'class' => 'sa-dl-selection',
        'data-max-bytes' => SEAVAN_BUNDLE_MAX_BYTES, 'data-max-files' => SEAVAN_BUNDLE_SELECTION_MAX,
    ]);
    echo $hidden('id', $id) . $hidden('sesskey', sesskey()) . $hidden('mode', 'selected') . $hidden('action', 'plan');
    echo html_writer::start_div('sa-dl-toolbar');
    echo html_writer::tag('span', 'فایل‌های دلخواه را انتخاب کنید.', ['role' => 'status', 'data-selection-status' => '1']);
    echo html_writer::start_div('sa-dl-actions');
    echo html_writer::tag('button', 'پاک‌کردن انتخاب', ['type' => 'button', 'class' => 'btn btn-link',
        'data-clear-selection' => '1', 'hidden' => 'hidden']);
    echo html_writer::tag('button', 'ZIP فایل‌های منتخب', [
        'type' => 'submit', 'class' => 'btn btn-primary', 'formaction' => $bundleurl->out_omit_querystring(),
        'data-selected-zip' => '1',
    ]);
    echo html_writer::tag('button', 'تقسیم فایل‌های منتخب', [
        'type' => 'submit', 'class' => 'btn btn-outline-primary', 'data-selected-parts' => '1',
    ]);
    echo html_writer::end_div();
    echo html_writer::end_div();

    uksort($groups, static fn($a, $b) => strnatcasecmp($a, $b));
    foreach ($groups as $path => $entries) {
        $heading = $path === '.' ? 'فایل‌های اصلی دوره' : s($path);
        $size = $foldersizes[$path];
        echo html_writer::start_tag('details', ['class' => 'sa-dl-folder'] + (count($groups) <= 2 ? ['open' => 'open'] : []));
        echo html_writer::tag('summary', $OUTPUT->pix_icon('i/folder', '') .
            html_writer::tag('strong', $heading, ['dir' => 'auto']) . html_writer::tag('small', display_size($size)));
        echo html_writer::start_div('sa-dl-folder-actions sa-dl-actions');
        if ($size <= SEAVAN_BUNDLE_MAX_BYTES) {
            echo html_writer::link($bundle(['mode' => 'folder', 'folder' => $path]), 'دانلود پوشه (ZIP)',
                ['class' => 'btn btn-outline-primary']);
        }
        echo html_writer::link(new moodle_url($url, ['plan' => 1, 'folder' => $path]), 'تقسیم پوشه',
            ['class' => 'btn btn-outline-primary']);
        if ($entries) {
            echo html_writer::tag('button', 'انتخاب فایل‌های این بخش', [
                'type' => 'button', 'class' => 'btn btn-link', 'data-select-folder' => '1',
                'aria-pressed' => 'false', 'hidden' => 'hidden',
            ]);
        }
        echo html_writer::end_div();

        foreach ($entries as $file) {
            $checkbox = html_writer::empty_tag('input', [
                'name' => 'files[]', 'type' => 'checkbox', 'value' => $file['key'], 'data-size' => $file['size'],
            ]);
            $label = $checkbox . html_writer::tag('span', s($file['name']), ['dir' => 'auto']);
            $link = html_writer::link(local_seavanmedia_url($id, $file['key'], true), 'دانلود فایل',
                ['class' => 'btn btn-outline-primary', 'aria-label' => 'دانلود ' . $file['name']]);
            echo html_writer::div(html_writer::tag('label', $label) . html_writer::tag('small', display_size($file['size'])) .
                $link, 'sa-dl-row');
        }
        echo html_writer::end_tag('details');
    }
    echo html_writer::end_tag('form');
}

echo html_writer::end_div();
echo $OUTPUT->footer();
