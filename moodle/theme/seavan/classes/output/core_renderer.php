<?php
// Seavan Academy theme, GPL v3 or later.

namespace theme_seavan\output;

use context_system;
use moodle_url;

defined('MOODLE_INTERNAL') || die();

/** Shared Academy navigation for its workspaces and the native Moodle pages. */
class core_renderer extends \theme_boost\output\core_renderer {
    /** Keep the native login input stable, including when the password is autofilled. */
    public function render_login(\core_auth\output\login $form) {
        $form = clone $form;
        $form->togglepassword = false;
        return parent::render_login($form);
    }

    /** Decorate Boost drawer layouts without changing page state after output starts. */
    public function body_attributes($additionalclasses = []) {
        if (is_array($additionalclasses) && in_array('uses-drawers', $additionalclasses, true)) {
            $additionalclasses[] = 'sa-native';
        }
        return parent::body_attributes($additionalclasses);
    }

    /** Export the links visible to the current user. The endpoints enforce their own capabilities. */
    public function seavan_shell(): array {
        global $CFG, $USER;
        $system = context_system::instance();
        $path = $this->seavan_path();
        $params = $this->page->url->params();
        $signedin = isloggedin() && !isguestuser();
        $canmanage = $signedin && has_any_capability([
            'moodle/site:config', 'moodle/site:uploadusers', 'moodle/user:create', 'moodle/user:update',
            'moodle/category:manage', 'moodle/cohort:manage', 'moodle/course:manageactivities', 'report/log:view',
        ], $system);

        $canreview = $canmanage && has_capability('moodle/site:config', $system);
        $canreadrequests = $canreview && (int)(get_admin()->id ?? 0) === (int)$USER->id;
        $canmessage = $signedin && !empty($CFG->messaging) && has_capability('moodle/site:sendmessage', $system);

        $active = match (true) {
            $path === '/local/seavanmedia/quizzes.php' => !empty($params['manage']) ? 'manage' :
                (!empty($params['evaluation']) ? 'evaluation' : 'quiz'),
            str_starts_with($path, '/mod/quiz/') => 'quiz',
            str_starts_with($path, '/mod/feedback/') => 'evaluation',
            $path === '/local/seavanmedia/enrolrequests.php' => !empty($params['manage']) ? 'enrolrequests' : 'mine',
            $path === '/local/seavanmedia/downloadrequests.php' => 'downloadrequests',
            $path === '/local/seavanmedia/requests.php' => 'requests',
            $path === '/local/seavanmedia/coursehub.php' || $path === '/course/management.php' => 'courses',
            $path === '/local/seavanmedia/report.php' => 'watchreport',
            $path === '/message/output/popup/notifications.php' => 'notifications',
            $path === '/local/seavanmedia/request.php' && empty($params['contact']) => 'library',
            $path === '/local/seavanmedia/request.php' && !empty($params['contact']) => 'messages',
            $path === '/local/seavanmedia/view.php' || $path === '/local/seavanmedia/downloads.php' ||
                $path === '/local/seavanmedia/communication.php' => 'library',
            str_starts_with($path, '/local/seavanmedia/') || $path === '/local/seavan/index.php' => 'manage',
            $path === '/admin/user.php' || ($path === '/user/editadvanced.php' && (int)($params['id'] ?? $USER->id) !== (int)$USER->id)
                => 'users',
            str_starts_with($path, '/admin/') || str_starts_with($path, '/report/') ||
                str_starts_with($path, '/cohort/') || $path === '/course/management.php' => 'manage',
            $path === '/my/courses.php' => 'mine',
            str_starts_with($path, '/message/') => 'messages',
            str_starts_with($path, '/calendar/') => 'calendar',
            str_starts_with($path, '/grade/') => 'grades',
            str_starts_with($path, '/user/') => 'account',
            default => 'library',
        };

        $groups = [];
        $links = [];
        $append = function(string $key, string $text, string $icon, string $route, array $args = []) use (&$links, $active) {
            $links[] = $this->seavan_link($text, $icon, $route, $args) + ['active' => $key === $active];
        };
        if ($canmanage) {
            $append('manage', 'مرکز مدیریت', 'i/settings', '/local/seavan/index.php', ['view' => 'manage']);
            if (has_capability('moodle/user:update', $system)) {
                $append('users', 'مدیریت کاربران', 'i/users', '/admin/user.php');
            }
            if (has_capability('moodle/course:manageactivities', $system)) {
                $append('courses', 'مدیریت دوره‌ها', 'i/course', '/local/seavanmedia/coursehub.php');
            } else if (has_capability('moodle/category:manage', $system)) {
                $append('courses', 'مدیریت دوره‌ها', 'i/course', '/course/management.php');
            }
            if (has_capability('report/log:view', $system)) {
                $append('watchreport', 'گزارش تماشا', 'i/report', '/local/seavanmedia/report.php');
            }
            $groups[] = ['label' => 'مدیریت آکادمی', 'links' => $links];
            if ($canreview) {
                $links = [];
                $append('enrolrequests', 'درخواست‌های عضویت', 'i/checkedcircle', '/local/seavanmedia/enrolrequests.php', ['manage' => 1]);
                $append('downloadrequests', 'درخواست‌های دانلود', 't/download', '/local/seavanmedia/downloadrequests.php');
                if ($canreadrequests) {
                    $append('requests', 'درخواست‌های آموزش و پیام‌ها', 'i/email', '/local/seavanmedia/requests.php');
                }
                $groups[] = ['label' => 'درخواست‌ها', 'links' => $links];
            }
            $links = [];
            $append('library', 'مشاهدهٔ کتابخانه', 'i/folder', '/course/index.php');
        } else {
            $append('library', 'آموزش‌ها', 'i/course', '/course/index.php');
            if ($signedin) {
                $append('mine', 'یادگیری من', 'i/folder', '/my/courses.php');
                $append('quiz', 'آزمون‌ها', 'i/grades', '/local/seavanmedia/quizzes.php');
                $append('evaluation', 'ارزیابی استاد', 'i/checkedcircle', '/local/seavanmedia/quizzes.php', ['evaluation' => 1]);
            }
            $groups[] = ['label' => 'یادگیری', 'links' => $links];
            $links = [];
            if ($signedin) {
                $append('grades', 'کارنامهٔ من', 'i/report', '/grade/report/overview/index.php');
                $append('calendar', 'تقویم', 'i/calendar', '/calendar/view.php');
            }
        }
        if ($signedin) {
            $append('notifications', 'اعلان‌ها', 'i/notifications', '/message/output/popup/notifications.php');
            if ($canmessage) {
                $append('messages', 'پیام‌رسان', 'i/sendmessage', '/message/index.php');
            }
            $append('account', 'پروفایل من', 'i/user', '/user/profile.php');
            $groups[] = ['label' => $canmanage ? 'دسترسی‌های سریع' : 'فضای شخصی', 'links' => $links];
        }
        $home = $canmanage ? new moodle_url('/local/seavan/index.php', ['view' => 'manage']) : new moodle_url('/course/index.php');
        return [
            'home' => $home->out(false),
            'navlabel' => $canmanage ? 'منوی مدیریت آکادمی' : 'منوی فراگیر',
            'canmanage' => $canmanage,
            'mark' => (new moodle_url('/theme/seavan/pix/company-mark.svg'))->out(false),
            'groups' => $groups,
            'signedin' => $signedin,
        ];
    }

    /** Give native account screens a task title while retaining Moodle's profile header. */
    public function context_header($headerinfo = null, $headinglevel = 1): string {
        if ($headerinfo === null) {
            $path = $this->seavan_path();
            if ($path === '/message/index.php') {
                return \html_writer::div(\html_writer::tag('h1', 'پیام‌رسان'), 'page-context-header');
            }
            $heading = match ($path) {
                '/admin/user.php' => 'مدیریت کاربران',
                '/user/editadvanced.php' => (int)$this->page->url->get_param('id') === -1 ? 'ساخت حساب همکار' : 'ویرایش حساب کاربری',
                '/user/edit.php' => 'ویرایش پروفایل',
                '/user/preferences.php' => 'تنظیمات حساب',
                default => null,
            };
            if ($heading !== null) {
                $headerinfo = ['heading' => $heading];
            }
        }
        return parent::context_header($headerinfo, $headinglevel);
    }

    /** Keep the native header and insert relevant profile and account shortcuts before the form or table. */
    public function full_header() {
        $header = parent::full_header();
        $path = $this->seavan_path();
        $links = [];
        $system = context_system::instance();
        if ($path === '/message/index.php') {
            global $USER;
            $links[] = $this->seavan_link('همهٔ گفت‌وگوها', 'i/sendmessage', '/message/index.php');
            $links[] = $this->seavan_link('درخواست‌های مخاطب', 'i/users', '/message/index.php', ['view' => 'contactrequests']);
            $links[] = $this->seavan_link('تنظیم اعلان‌ها', 'i/notifications', '/message/notificationpreferences.php');
            $administrator = get_admin();
            if ($administrator && $administrator->id != $USER->id) {
                $cancontact = !$administrator->suspended && \core_message\api::can_send_message($administrator->id, $USER->id);
                $links[] = $cancontact
                    ? $this->seavan_link('گفت‌وگو با مدیر', 'i/sendmessage', '/message/index.php', ['id' => $administrator->id])
                    : $this->seavan_link('ارسال درخواست به مدیر', 'i/email', '/local/seavanmedia/request.php', ['contact' => 1]);
            }
        } else if ($path === '/course/view.php' && isloggedin() && !isguestuser() && ($courseid = (int)$this->page->course->id) > SITEID) {
            $links[] = $this->seavan_link('ارتباطات دوره', 'i/sendmessage', '/local/seavanmedia/communication.php', ['id' => $courseid]);
        } else if ($path === '/admin/user.php') {
            global $DB;
            if (has_capability('moodle/user:update', $system)) {
                $guest = guest_user();
                $active = $DB->count_records_select('user', 'deleted = 0 AND suspended = 0 AND confirmed = 1 AND id <> ?',
                    [$guest->id]);
                $suspended = $DB->count_records_select('user', 'deleted = 0 AND suspended = 1 AND id <> ?', [$guest->id]);
                $header .= $this->render_from_template('theme_seavan/user_overview', [
                    'active' => $active, 'suspended' => $suspended,
                ]);
            }
            if (has_capability('moodle/site:uploadusers', $system)) {
                $links[] = $this->seavan_link('ورود گروهی کاربران', 'i/enrolusers', '/local/seavanmedia/employees.php');
            }
            if (has_capability('moodle/cohort:manage', $system)) {
                $links[] = $this->seavan_link('گروه‌های آموزشی', 'i/users', '/cohort/index.php');
            }
        } else if (in_array($path, ['/user/editadvanced.php', '/user/edit.php'], true)) {
            $toolbarlink = has_capability('moodle/user:update', $system) && $path === '/user/editadvanced.php'
                ? $this->seavan_link('فهرست کاربران', 'i/users', '/admin/user.php')
                : $this->seavan_link('پروفایل من', 'i/user', '/user/profile.php');
            $links[] = $toolbarlink;
        } else if (in_array($path, ['/user/profile.php', '/user/preferences.php'], true) && isloggedin() && !isguestuser()) {
            global $USER;
            $id = (int)($this->page->url->get_param('id') ?? $USER->id);
            if (!$id || $id === (int)$USER->id) {
                if (has_capability('moodle/user:editownprofile', $system) && $path !== '/user/preferences.php') {
                    $links[] = $this->seavan_link('ویرایش اطلاعات', 'i/edit', '/user/edit.php');
                }
                if ($path !== '/user/preferences.php') {
                    $links[] = $this->seavan_link('تنظیمات حساب', 'i/settings', '/user/preferences.php');
                    $links[] = $this->seavan_link('دوره‌های من', 'i/course', '/my/courses.php');
                    $links[] = $this->seavan_link('کارنامهٔ من', 'i/report', '/grade/report/overview/index.php');
                } else {
                    $links[] = $this->seavan_link('پروفایل من', 'i/user', '/user/profile.php');
                }
            }
        }
        if ($links) {
            $label = match ($path) {
                '/message/index.php' => 'گزینه‌های پیام‌رسان',
                '/course/view.php' => 'ابزارهای دوره',
                default => 'عملیات حساب کاربری',
            };
            $header .= $this->render_from_template('theme_seavan/account_actions', ['label' => $label, 'links' => $links]);
        }
        return $header;
    }

    /** Resolve the route relative to Moodle's installation directory. */
    private function seavan_path(): string {
        global $CFG;
        $root = rtrim((string)parse_url($CFG->wwwroot, PHP_URL_PATH), '/');
        $path = $this->page->url->get_path();
        return ($root && str_starts_with($path, $root . '/')) ? substr($path, strlen($root)) : $path;
    }

    /** Use core Moodle icons and URL generation for shell links. */
    private function seavan_link(string $text, string $icon, string $path, array $params = []): array {
        return ['text' => $text, 'icon' => $this->pix_icon($icon, ''), 'url' => (new moodle_url($path, $params))->out(false)];
    }
}
