<?php
defined('MOODLE_INTERNAL') || die();
require_once(__DIR__ . '/integration.php');
require_once(__DIR__ . '/downloadaccess.php');

function local_seavanmedia_root(): string {
    return '/srv/seavan-courses';
}
function sam_roots(): array {
    global $CFG;
    $roots=$CFG->seavanmediaroots ?? ['main'=>local_seavanmedia_root(),'disk2'=>'/srv/seavan-courses2','disk3'=>'/srv/seavan-courses3'];
    return $roots + ['uploads' => $CFG->dataroot . '/seavan-uploads'];
}
function sam_realpath(string $path): string|false {
    $resolved = realpath($path);
    if ($resolved !== false && DIRECTORY_SEPARATOR === chr(92)) {
        return str_replace(chr(92), '/', $resolved);
    }
    return $resolved;
}

function sam_path_prefix(string $path): string {
    return rtrim($path, '/') . '/';
}

function sam_root_for(string $folder): ?string {
    foreach(sam_roots() as $root){
        $real=sam_realpath($root);
        if($real&&str_starts_with($folder,sam_path_prefix($real))){return $real;}
    }
    return null;
}
function sam_download_allowed(int $id): bool {
    global $CFG, $USER;
    if (!empty($CFG->seavanprotectedmedia)) {
        return ($USER->id ?? 0) &&
            (sam_download_request($id, (int)$USER->id)['status'] ?? '') === 'approved' &&
            sam_download_enrolled($id, (int)$USER->id);
    }
    return get_config('local_seavanmedia','nodownload_'.$id)!=='1' ||
        has_capability('moodle/course:update',context_course::instance($id));
}
function local_seavanmedia_idnumber(string $name): string {
    return 'seavanmedia:' . hash('sha256',$name);
}
function local_seavanmedia_is_course($course): bool {
    return str_starts_with((string)$course->idnumber,'seavanmedia:');
}
// Only an explicit marker makes a folder a collection instead of a course.
function local_seavanmedia_folders(): array {
    $out=[];$conflicts=[];
    foreach(sam_roots() as $label=>$rootpath){
        $root=sam_realpath($rootpath);
        if(!$root||!is_dir($root)||!is_readable($root)){continue;}
        $walk=function(string $dir,string $prefix='',int $depth=0)use(&$walk,&$out,&$conflicts,$root,$label){
            if($depth>12){return;}
            foreach(new DirectoryIterator($dir) as $entry){
                if($entry->isDot()||$entry->isLink()||!$entry->isDir()||str_starts_with($entry->getFilename(),'.')){continue;}
                $path=sam_realpath($entry->getPathname());
                if(!$path||!str_starts_with($path,sam_path_prefix($root))||!is_readable($path)||is_file($path.'/.seavan-ignore')){continue;}
                $rel=$prefix.$entry->getFilename();
                if(is_file($path.'/.seavan-category')&&!is_link($path.'/.seavan-category')){$walk($path,$rel.'/', $depth+1);continue;}
                $identity=local_seavanmedia_idnumber(($label==='main'?'':$label.'/').$rel);
                $marker=$path.'/.seavan-id';
                if(is_file($marker)&&!is_link($marker)&&filesize($marker)<200){
                    $value=trim(file_get_contents($marker));
                    if(preg_match('/^seavanmedia:[a-f0-9]{64}$/D',$value)){$identity=$value;}
                }
                if(isset($out[$identity])||isset($conflicts[$identity])){unset($out[$identity]);$conflicts[$identity]=true;continue;}
                $out[$identity]=$path;
            }
        };
        $walk($root);
    }
    return $out;
}
function local_seavanmedia_normalize(string $name): string {
    return strtr($name,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
        '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9','ي'=>'ی','ك'=>'ک','‌'=>' ']);
}
function local_seavanmedia_scan(string $folder): array {
    $out = [];
    $base = sam_realpath($folder);
    if (!$base || !is_dir($base)) { return []; }
    $aliases=[];$manifest=$base.'/.seavan-aliases.json';
    if(is_file($manifest)&&!is_link($manifest)&&filesize($manifest)<1048576){$aliases=json_decode(file_get_contents($manifest),true)?:[];}
    $conflicts=[];
    $exts = ['mp4'=>'video/mp4','webm'=>'video/webm','m4v'=>'video/mp4','ogv'=>'video/ogg','mov'=>'video/quicktime',
        'mkv'=>'video/x-matroska','pdf'=>'application/pdf','mp3'=>'audio/mpeg','m4a'=>'audio/mp4',
        'zip'=>'application/zip','7z'=>'application/octet-stream','rar'=>'application/octet-stream','xlsx'=>'application/octet-stream','xls'=>'application/octet-stream','docx'=>'application/octet-stream','doc'=>'application/octet-stream','pptx'=>'application/octet-stream','ppt'=>'application/octet-stream','txt'=>'text/plain','csv'=>'text/csv','dwg'=>'application/octet-stream','dxf'=>'application/octet-stream','rvt'=>'application/octet-stream','ifc'=>'application/octet-stream','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif','wav'=>'audio/wav','ogg'=>'audio/ogg','flac'=>'audio/flac','avi'=>'application/octet-stream','wmv'=>'application/octet-stream','srt'=>'text/plain','vtt'=>'text/vtt'];
    $iter = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($base,FilesystemIterator::SKIP_DOTS),
        fn($f)=>!$f->isLink() && !str_starts_with($f->getFilename(),'.')
    ),RecursiveIteratorIterator::LEAVES_ONLY,RecursiveIteratorIterator::CATCH_GET_CHILD);
    foreach ($iter as $file) {
        if (!$file->isFile() || !$file->isReadable() || $file->isLink() || $file->getSize() <= 0 || $file->getMTime() > time()-120) { continue; }
        $ext = strtolower($file->getExtension());
        if (!isset($exts[$ext])) { continue; }
        $path = sam_realpath($file->getPathname());
        if (!$path || !str_starts_with($path,sam_path_prefix($base))) { continue; }
        $rel = substr($path,strlen(sam_path_prefix($base)));
        $fingerprint = hash('sha256',$rel."\0".$file->getSize()."\0".$file->getMTime());
        $alias=$aliases[$rel]??'';
        $key=is_string($alias)&&preg_match('/^[a-f0-9]{64}$/D',$alias)?$alias:$fingerprint;
        if(isset($out[$key])||isset($conflicts[$key])){unset($out[$key]);$conflicts[$key]=true;continue;}
        $group = dirname($rel) === '.' ? 'جلسات دوره' : dirname($rel);
        $title = pathinfo($file->getFilename(),PATHINFO_FILENAME);
        $kind = in_array($ext,['mp4','webm','m4v','ogv','mov','mkv','avi','wmv'],true) ? 'video' : ($ext === 'pdf' ? 'pdf' : (in_array($ext,['mp3','m4a','wav','ogg','flac'],true) ? 'audio' : 'download'));
        $out[$key] = ['key'=>$key,'fingerprint'=>$fingerprint,'path'=>$path,'name'=>$file->getFilename(),'group'=>$group,'title'=>$title,
            'mime'=>$exts[$ext],'kind'=>$kind,'size'=>$file->getSize(),'rel'=>$rel];
    }
    // Numeric prefixes define the chapter order; PDF-only groups follow video groups.
    $rank = [];
    foreach ($out as $f) {
        $n = preg_match('/^\s*(\d+)(?:\D|$)/u',local_seavanmedia_normalize($f['title']),$m) && $f['kind']==='video' ? (int)$m[1] : PHP_INT_MAX;
        $rank[$f['group']] = min($rank[$f['group']] ?? PHP_INT_MAX,$n);
    }
    uasort($out,fn($a,$b)=>($rank[$a['group']] <=> $rank[$b['group']]) ?: strnatcasecmp(local_seavanmedia_normalize($a['group']),local_seavanmedia_normalize($b['group'])) ?: strnatcasecmp(local_seavanmedia_normalize($a['title']),local_seavanmedia_normalize($b['title'])) ?: strcmp($a['rel'],$b['rel']));
    return $out;
}
function local_seavanmedia_files(string $folder, bool $refresh=false): array {
    $cache = cache::make('local_seavanmedia','inventory');
    $key = hash('sha256',$folder);
    $data = $refresh ? false : $cache->get($key);
    if ($data !== false && is_array($data)) { return $data; }
    $data = local_seavanmedia_scan($folder);
    $cache->set($key,$data);
    return $data;
}
function local_seavanmedia_course_files($course): array {
    if (!local_seavanmedia_is_course($course)) { return []; }
    $folder = local_seavanmedia_folders()[$course->idnumber] ?? null;
    return $folder ? local_seavanmedia_files($folder) : [];
}
function local_seavanmedia_require_course(int $id) {
    $course = get_course($id);
    require_login($course,false);
    $ctx = context_course::instance($id);
    if (isguestuser() || !local_seavanmedia_is_course($course) ||
        (!is_enrolled($ctx,null,'',true) && !has_capability('moodle/course:update',$ctx))) {
        throw new moodle_exception('mediaunavailable','local_seavanmedia');
    }
    return $course;
}
function local_seavanmedia_get_file($course,string $key): array {
    $files = local_seavanmedia_course_files($course);
    if (!isset($files[$key])) { throw new moodle_exception('mediaunavailable','local_seavanmedia'); }
    $access = sam_session_visibility($course);
    if (!($access[sam_session_id($files[$key])] ?? true)) {
        throw new moodle_exception('mediaunavailable', 'local_seavanmedia');
    }
    $folder = local_seavanmedia_folders()[$course->idnumber] ?? '';
    return sam_validate_media_file($files[$key], $folder, $key);
}

/** Revalidate a known inventory entry immediately before serving its contents. */
function sam_validate_media_file(array $file, string $folder, string $key): array {
    // Cached inventory is not authorization. Recheck the actual path and fingerprint.
    clearstatcache(true, $file['path']);
    $root = sam_root_for($folder);
    $path = sam_realpath($file['path']);
    if (!$root || !$folder || !$path || !str_starts_with($folder,sam_path_prefix($root)) ||
        !str_starts_with($path,sam_path_prefix($folder)) || $path !== $file['path'] ||
        !is_file($path) || !is_readable($path) || is_link($file['path']) ||
        hash('sha256',$file['rel']."\0".filesize($path)."\0".filemtime($path)) !== ($file['fingerprint']??$key)) {
        throw new moodle_exception('mediaunavailable','local_seavanmedia');
    }
    return $file;
}
function local_seavanmedia_category_for_folder($basecat, string $folder) {
    global $DB;
    $root = sam_root_for($folder);
    if(!$root){return $basecat;}
    $rel = substr($folder,strlen(sam_path_prefix($root)));
    $parts = explode('/',$rel);
    array_pop($parts);
    $parent = $basecat;
    $prefix = '';
    foreach ($parts as $name) {
        $prefix .= '/'.$name;
        $idnumber = 'seavanmedia-cat:'.hash('sha256',$prefix);
        $cat = $DB->get_record('course_categories',['idnumber'=>$idnumber]);
        if (!$cat) {
            $cat = core_course_category::create((object)['name'=>core_text::substr($name,0,254),'idnumber'=>$idnumber,'parent'=>$parent->id]);
        }
        $parent = $cat;
    }
    return $parent;
}
function sam_record_revision(int $id,array $files): void {
    global $CFG;
    require_once(__DIR__.'/assets.php');
    $dir=$CFG->dataroot.'/seavan-revisions/'.$id;
    if(!is_dir($dir)&&!mkdir($dir,0770,true)&&!is_dir($dir)){return;}
    $manifest=[];
    foreach($files as $f){$manifest[$f['key']]=['path'=>$f['rel'],'size'=>$f['size'],'fingerprint'=>$f['fingerprint']??$f['key']];}
    ksort($manifest);
    $hash=hash('sha256',json_encode($manifest,JSON_INVALID_UTF8_SUBSTITUTE));
    $last=is_readable($dir.'/latest.json')?json_decode(file_get_contents($dir.'/latest.json'),true):[];
    if(($last['hash']??'')===$hash){return;}
    $record=['time'=>time(),'hash'=>$hash,'files'=>$manifest];
    sam_write_json($dir.'/'.time().'-'.substr($hash,0,12).'.json',$record);
    sam_write_json($dir.'/latest.json',$record);
}
function local_seavanmedia_sync(?string $onlyid = null): array {
    global $CFG,$DB;
    require_once($CFG->dirroot.'/course/lib.php');
    require_once($CFG->dirroot.'/course/modlib.php');
    require_once($CFG->libdir.'/resourcelib.php');
    require_once($CFG->libdir.'/enrollib.php');
    $lock = \core\lock\lock_config::get_lock_factory('local_seavanmedia')->get_lock('folder-sync',2);
    if (!$lock) { return ['همگام‌سازی دیگری در حال اجراست.']; }
    try {
        $folders = local_seavanmedia_folders();
        if ($onlyid !== null) {
            $folders = array_intersect_key($folders, [$onlyid => true]);
        }
        if (!$folders) { return ['پوشه‌ای در مسیر کتابخانه موجود نیست؛ هیچ دوره‌ای حذف نشد.']; }
        $cat = $DB->get_record('course_categories',['idnumber'=>'seavan-media-library']);
        if (!$cat) { $cat = core_course_category::create((object)['name'=>'کتابخانه ویدئویی شرکت','idnumber'=>'seavan-media-library']); }
        $result = [];
        foreach ($folders as $idnumber=>$folder) {
            try {
                $files = local_seavanmedia_files($folder,true);
                $course = $DB->get_record('course',['idnumber'=>$idnumber]);
                $created = !$course;
                if (!$course) {
                    $targetcat = local_seavanmedia_category_for_folder($cat,$folder);
                    $course = create_course((object)['category'=>$targetcat->id,'fullname'=>core_text::substr(basename($folder),0,254),
                        'shortname'=>'SA-'.substr(hash('sha256',$idnumber),0,24),'idnumber'=>$idnumber,
                        'format'=>'topics','summary'=>'','summaryformat'=>FORMAT_HTML,'visible'=>1,'startdate'=>time(),
                        'enddate'=>0,'numsections'=>0,'enablecompletion'=>1]);
                }
                sam_manual_enrolment($course, true);
                // The policy is applied only at creation. Existing enrolment settings are never overwritten.
                if ($created) {
                    require_once($CFG->libdir.'/enrollib.php');
                    $open = get_config('local_seavanmedia','newcourseaccess') === 'self';
                    $self = enrol_get_plugin('self');
                    if ($open && enrol_is_enabled('self') && $self) {
                        $role = $DB->get_record('role',['shortname'=>'student']);
                        if ($role) {
                            $fields = ['status'=>ENROL_INSTANCE_ENABLED,'roleid'=>$role->id,'password'=>'',
                                'customint1'=>0,'customint2'=>0,'customint3'=>0,'customint4'=>0,'customint5'=>0,'customint6'=>1,'enrolperiod'=>0];
                            $instances = $DB->get_records('enrol',['courseid'=>$course->id,'enrol'=>'self']);
                            if ($instances) { $self->update_instance(reset($instances),(object)($fields+['expirynotify'=>0])); }
                            else { $self->add_instance($course,$fields); }
                        }
                    } else if (!$open && $self) {
                        foreach ($DB->get_records('enrol',['courseid'=>$course->id,'enrol'=>'self']) as $instance) {
                            $self->update_status($instance,ENROL_INSTANCE_DISABLED);
                        }
                    }
                }
                $module = $DB->get_record('modules',['name'=>'url'],'*',MUST_EXIST);
                if (!$DB->record_exists('course_modules',['course'=>$course->id,'idnumber'=>'seavanmedia-player'])) {
                    add_moduleinfo((object)['modulename'=>'url','module'=>$module->id,'section'=>0,'visible'=>1,
                        'name'=>'مشاهده جلسات','cmidnumber'=>'seavanmedia-player','intro'=>'','introformat'=>FORMAT_HTML,
                        'externalurl'=>sam_activity_target(new moodle_url('/local/seavanmedia/view.php',['id'=>$course->id])),
                        'display'=>RESOURCELIB_DISPLAY_OPEN,'groupmode'=>0,'completion'=>0],$course);
                }
                sam_sync_sections($course, $files, (int)$module->id);
                sam_record_revision($course->id,$files);
                if($created){set_config('lastnewcourse',time(),'local_seavanmedia');}
                $result[] = ($created?'ایجاد: ':'به‌روز: ').$course->fullname.' — '.count($files).' فایل';
            } catch (\Throwable $e) {
                $result[] = 'خطا در '.basename($folder).': '.$e->getMessage();
            }
        }
        return $result;
    } finally { $lock->release(); }
}
function local_seavanmedia_url(int $courseid,string $file='',bool $download=false): moodle_url {
    $params=['id'=>$courseid,'file'=>$file];
    if ($download) {
        $params['download'] = 1;
        $params['sesskey'] = sesskey();
    }
    return new moodle_url('/local/seavanmedia/file.php',$params);
}
/** Issue a short-lived media ticket bound to the current Moodle login, file and playback mode. */
function sam_playback_url(moodle_url $url, int $courseid, string $file, string $variant, bool $android = false): moodle_url {
    global $CFG, $SESSION, $USER;
    if (empty($CFG->seavanprotectedmedia)) {
        return $url;
    }
    $SESSION->seavanplaybacksecret ??= bin2hex(random_bytes(32));
    $expires = time() + 8 * HOURSECS;
    $scope = "$USER->id:$courseid:$file:$variant:$expires" . ($android ? ':android' : '');
    $ticket = hash_hmac('sha256', $scope, $SESSION->seavanplaybacksecret);
    $params = ['until' => $expires, 'ticket' => $ticket];
    if ($android) {
        $params['android'] = 1;
    }
    return new moodle_url($url, $params);
}

/** Resolve a single HTTP range, optionally bounding clients that support sequential smaller requests. */
function sam_protected_byte_range(string $header, int $size, ?int $limit = 8 * 1024 * 1024): ?array {
    if ($size < 1 || !preg_match('/\Abytes=([0-9]{0,19})-([0-9]{0,19})\z/', $header, $parts) ||
            ($parts[1] === '' && $parts[2] === '')) {
        return null;
    }
    if ($parts[1] === '') {
        $start = max(0, $size - (int)$parts[2]);
        $end = $size - 1;
    } else {
        $start = (int)$parts[1];
        $end = $parts[2] === '' ? $size - 1 : min($size - 1, (int)$parts[2]);
    }
    if ($start > $end) {
        return null;
    }
    return [$header, $start, $limit === null ? $end : min($end, $start + $limit - 1)];
}

/** Reject an unsolicited media request without rendering a Moodle page into the stream. */
function sam_reject_protected_media(): never {
    \core\session\manager::write_close();
    http_response_code(404);
    header('Cache-Control: private, no-store');
    header('Content-Length: 0');
    exit;
}

/** Serve protected bytes only as a media subresource of the Academy player. */
function sam_send_protected_media(int $courseid, string $file, string $variant, string $path, string $mime): void {
    global $CFG, $SESSION, $USER;
    $expires = optional_param('until', 0, PARAM_INT);
    $ticket = optional_param('ticket', '', PARAM_ALPHANUM);
    $android = optional_param('android', false, PARAM_BOOL);
    $scope = "$USER->id:$courseid:$file:$variant:$expires" . ($android ? ':android' : '');
    if (empty($SESSION->seavanplaybacksecret) || $expires <= time() ||
            !hash_equals(hash_hmac('sha256', $scope, $SESSION->seavanplaybacksecret), $ticket)) {
        sam_reject_protected_media();
    }
    $destination = str_starts_with($mime, 'audio/') ? 'audio' : 'video';
    $player = (new moodle_url('/local/seavanmedia/view.php'))->out(false);
    $referrer = explode('?', $_SERVER['HTTP_REFERER'] ?? '', 2)[0];
    $fetchdestination = $_SERVER['HTTP_SEC_FETCH_DEST'] ?? '';
    $fetchsite = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
    $fetchmode = $_SERVER['HTTP_SEC_FETCH_MODE'] ?? '';
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    $rangeheader = trim($_SERVER['HTTP_RANGE'] ?? '');
    $sameplayer = $referrer === $player;
    $playerrequest = $sameplayer && $fetchdestination === $destination && $fetchsite === 'same-origin';
    if ($android) {
        // Android may delegate playback to a native HTTP client, including metadata probes and open-ended ranges.
        $agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $accept = strtolower($_SERVER['HTTP_ACCEPT'] ?? '');
        $delegated = preg_match('~^stagefright|^Dalvik/~i', $agent);
        $nativeclient = preg_match('~Android|stagefright|Dalvik~i', $agent) && $referrer === '' && $rangeheader !== '';
        $diagnostic = $method === 'HEAD' && $sameplayer && $fetchdestination === 'empty';
        $initialmedia = $fetchdestination === $destination || str_starts_with($accept, "$destination/") || $delegated;
        $playerrequest = ($sameplayer || $nativeclient || ($delegated && $referrer === '')) &&
            ($diagnostic || in_array($fetchdestination, ['', $destination], true)) &&
            ($method === 'HEAD' || $rangeheader !== '' || $initialmedia) &&
            in_array($fetchsite, ['', 'same-origin'], true) &&
            in_array($fetchmode, ['', 'no-cors', 'cors', 'same-origin'], true) &&
            !str_contains($accept, 'text/html');
    }
    if (!$android && !$playerrequest && !empty($CFG->seavanlanhttp) && in_array($fetchdestination, ['', $destination], true) &&
            in_array($fetchsite, ['', 'same-origin'], true) &&
            in_array($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '', ['', 'no-cors', 'cors'], true) && !empty($_SERVER['HTTP_RANGE'])) {
        // Plain LAN HTTP often has no Fetch Metadata. WebKit can also delegate playback to a native process.
        $encoding = preg_replace('/\s+/', '', strtolower($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''));
        $accept = strtolower($_SERVER['HTTP_ACCEPT'] ?? '');
        $agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $applemedia = str_starts_with($agent, 'AppleCoreMedia/');
        $webkit = str_contains($agent, 'AppleWebKit/') &&
            (preg_match('~\b(?:iPhone|iPad|iPod)\b~i', $agent) ||
                (str_contains($agent, 'Version/') && str_contains($agent, 'Safari/')));
        $uncompressed = $encoding === '' || $encoding === 'identity' || $encoding === 'identity;q=1,*;q=0';
        $mediaaccept = $accept === '' || $accept === '*/*' || str_starts_with($accept, "$destination/");
        $playerrequest = ($sameplayer && ($encoding === 'identity;q=1,*;q=0' || str_starts_with($accept, "$destination/") ||
                ($webkit && $uncompressed && $mediaaccept))) ||
            ($applemedia && $uncompressed && $mediaaccept && ($sameplayer || $referrer === ''));
    }
    if (!$playerrequest || ($method !== 'GET' && !($android && $method === 'HEAD'))) {
        sam_reject_protected_media();
    }

    $handle = @fopen($path, 'rb');
    if (!$handle) {
        sam_reject_protected_media();
    }
    $stat = fstat($handle);
    if (!$stat) {
        fclose($handle);
        sam_reject_protected_media();
    }
    $size = $stat['size'];
    $range = sam_protected_byte_range($rangeheader, $size, $android ? null : 8 * 1024 * 1024);
    \core\session\manager::write_close();
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    header('Cross-Origin-Resource-Policy: same-origin');
    header('X-Content-Type-Options: nosniff');
    header('Accept-Ranges: bytes');
    if ($android && $rangeheader === '') {
        // A metadata-only HEAD or an ordinary media GET may precede the native client's first range.
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . $size);
        header('Content-Disposition: inline');
        if ($method === 'GET') {
            ini_set('zlib.output_compression', 'Off');
            while (ob_get_level() && @ob_end_flush()) {
                // Release PHP output buffers before streaming file bytes.
            }
            fpassthru($handle);
        }
        fclose($handle);
        exit;
    }
    if (!$range) {
        fclose($handle);
        http_response_code(416);
        header('Content-Range: bytes */' . $size);
        header('Content-Length: 0');
        exit;
    }
    header('Content-Disposition: inline');
    if ($method === 'HEAD') {
        http_response_code(206);
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . ($range[2] - $range[1] + 1));
        header('Content-Range: bytes ' . $range[1] . '-' . $range[2] . '/' . $size);
        fclose($handle);
        exit;
    }
    byteserving_send_file($handle, $mime, [$range], $size);
    exit;
}

function local_seavanmedia_progress(int $courseid): array {
    global $DB,$USER;
    $rows=$DB->get_records('local_seavanmedia_progress',['courseid'=>$courseid,'userid'=>$USER->id],'timemodified DESC');
    $out=[];
    foreach($rows as $r){$out[$r->filekey]=$r;}
    return $out;
}
function local_seavanmedia_merge(array $old,array $new,float $duration): array {
    $all=[];
    foreach(array_merge($old,$new) as $r){
        if(!is_array($r)||count($r)!==2||!is_numeric($r[0])||!is_numeric($r[1])){continue;}
        $a=max(0,min($duration,(float)$r[0]));$b=max(0,min($duration,(float)$r[1]));
        if(is_finite($a)&&is_finite($b)&&$b>$a){$all[]=[$a,$b];}
    }
    usort($all,fn($a,$b)=>$a[0]<=>$b[0]);$merged=[];
    foreach($all as $r){
        $i=count($merged)-1;
        if($i>=0&&$r[0]<=$merged[$i][1]+0.05){$merged[$i][1]=max($merged[$i][1],$r[1]);}
        else{$merged[]=$r;}
    }
    return array_slice($merged,0,2000);
}
