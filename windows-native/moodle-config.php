<?php
// This file lives outside the served Moodle directory.
$statepath = getenv('SEAVAN_NATIVE_STATE');
if (!$statepath || !is_readable($statepath . '/settings.json')) {
    http_response_code(503);
    exit('Start Seavan Academy from START.cmd.');
}
$settings = json_decode(file_get_contents($statepath . '/settings.json'), true, 16, JSON_THROW_ON_ERROR);
unset($CFG);
global $CFG;
$CFG = new stdClass();
$CFG->dbtype = 'mariadb';
$CFG->dblibrary = 'native';
$CFG->dbhost = '127.0.0.1';
$CFG->dbname = 'moodle';
$CFG->dbuser = 'moodle';
$CFG->dbpass = $settings['databasePassword'];
$CFG->prefix = 'mdl_';
$CFG->dboptions = ['dbpersist' => 0, 'dbport' => (int)($settings['databasePort'] ?? 9336), 'dbsocket' => '', 'dbcollation' => 'utf8mb4_unicode_ci'];
$webport = (int)($settings['webPort'] ?? 8080);
$originip = '127.0.0.1';
if (PHP_SAPI !== 'cli') {
    // Caddy supplies the accepted socket's address via FastCGI, never via a request header.
    $originip = $_SERVER['SEAVAN_WEB_LOCAL_IP'] ?? '';
    if (!filter_var($originip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ||
            ($_SERVER['HTTP_HOST'] ?? '') !== "$originip:$webport") {
        http_response_code(421);
        exit('Open Seavan Academy using the IPv4 address and port shown by START.cmd.');
    }
}
$CFG->wwwroot = "http://$originip:$webport";
$CFG->seavannative = true;
$CFG->seavanlanhttp = !str_starts_with($originip, '127.');
$CFG->dataroot = str_replace(chr(92), '/', $statepath) . '/data';
$coursefolder = $settings['courseFolder'] === 'courses' ? dirname(__DIR__) . '/courses' : $settings['courseFolder'];
$CFG->seavanmediaroots = ['main' => str_replace(chr(92), '/', $coursefolder)];
$CFG->seavanlightmedia = true;
$CFG->admin = 'admin';
$CFG->directorypermissions = 02770;
$CFG->lang = 'fa';
$CFG->langmenu = 0;
$CFG->langlist = 'fa';
$CFG->autolang = 0;
$CFG->registerauth = '';
$CFG->cookiehttponly = true;
$CFG->passwordpolicy = 1;
$CFG->minpasswordlength = 8;
$CFG->minpassworddigits = 0;
$CFG->minpasswordlower = 0;
$CFG->minpasswordupper = 0;
$CFG->minpasswordnonalphanum = 0;
$CFG->maxconsecutiveidentchars = 0;
$CFG->lockoutthreshold = 10;
$CFG->passwordchangelogout = 1;
$CFG->seavanprotectedmedia = true;
$CFG->forcelogin = 1;
$CFG->timezone = 'Asia/Tehran';
$CFG->task_scheduled_concurrency_limit = 1;
$CFG->task_adhoc_concurrency_limit = 1;
$CFG->scheduled_tasks = [
    '\\local_seavanmedia\\task\\discover' => ['schedule' => '*/15 * * * *', 'disabled' => 0],
    '\\local_seavanmedia\\task\\prepare' => ['disabled' => 1],
];
unset($settings, $statepath, $coursefolder);
require_once(__DIR__ . '/../moodle/lib/setup.php');

// Moodle's early asset entry points use a partial setup without a database or login.
$partialsetup = defined('ABORT_AFTER_CONFIG') && !defined('ABORT_AFTER_CONFIG_CANCEL');
// Never serve the known first-login password from a LAN address.
if (!$partialsetup && $originip !== '127.0.0.1' && !get_config('local_seavan', 'native_lan_ready')) {
    $administrator = get_admin();
    if (!$administrator || get_user_preferences('auth_forcepasswordchange', 0, $administrator) ||
            validate_internal_user_password($administrator, 'admin')) {
        http_response_code(403);
        exit('Finish the first administrator sign-in on the laptop using START.cmd, then open the LAN address again.');
    }
    set_config('native_lan_ready', 1, 'local_seavan');
    unset($administrator);
}
unset($originip, $webport, $partialsetup);
