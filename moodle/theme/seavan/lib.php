<?php
defined('MOODLE_INTERNAL') || die();
/** Resolve the approved palette and accept only plain hexadecimal colours. */
function theme_seavan_palette($theme): array {
    $palettes = [
        'seavan' => ['#173559', '#fcaf17'],
        'forest' => ['#155448', '#65dba7'],
        'violet' => ['#52397c', '#e5b7f0'],
    ];
    $choice = $theme->settings->palette ?? 'seavan';
    if ($choice === 'custom') {
        $colors = [$theme->settings->brandprimary ?? '', $theme->settings->brandaccent ?? ''];
        foreach ($colors as &$color) {
            if (!preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/iD', $color, $match)) {
                return $palettes['seavan'];
            }
            $hex = $match[1];
            $color = '#' . (strlen($hex) === 3 ? $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2] : $hex);
        }
        return $colors;
    }
    return $palettes[$choice] ?? $palettes['seavan'];
}

function theme_seavan_pre_scss($theme) {
    [$primary] = theme_seavan_palette($theme);
    return '$primary: ' . $primary . ';' . "\n" . '$body-bg: #f2f5fa;' . "\n" .
        '$body-color: #1a2a44;' . "\n" . '$border-radius: .75rem;' . "\n" .
        '$font-family-sans-serif: SeavanIRANSans, IRANSansWeb, IRANSans, SeavanVazirmatn, Tahoma, Arial, sans-serif;' . "\n";
}
function theme_seavan_extra_scss($theme) {
    global $CFG;
    [$primary, $accent] = theme_seavan_palette($theme);
    $linear = static function(string $channel): float {
        $value = hexdec($channel) / 255;
        return $value <= .04045 ? $value / 12.92 : (($value + .055) / 1.055) ** 2.4;
    };
    [$red, $green, $blue] = array_map($linear, str_split(substr($accent, 1), 2));
    $accentink = (.2126 * $red + .7152 * $green + .0722 * $blue) > .179 ? '#000' : '#fff';
    $css = ":root { --sa-brand: $primary; --sa-accent: $accent; --sa-on-accent: $accentink; }\n";
    foreach (['fontregular'=>[400,'IRANSansWeb'], 'fontbold'=>[700,'IRANSansWeb_Bold']] as $area=>[$weight,$filename]) {
        $url = $theme->setting_file_url($area, $area);
        if (!$url) {
            foreach (['woff2','woff'] as $ext) {
                if (is_readable(__DIR__ . '/fonts/' . $filename . '.' . $ext)) {
                    $url = $CFG->wwwroot . '/theme/seavan/fonts/' . $filename . '.' . $ext;
                    break;
                }
            }
        }
        if ($url) {
            $url = str_replace(["'", "\n", "\r", "\\"], ['%27','','','%5C'], $url);
            $css .= "@font-face {font-family: SeavanIRANSans; src: url('$url'); font-weight:$weight; font-display:swap;}\n";
        }
    }
    // A single licensed regular face should also cover bold text via browser synthesis.
    if (strpos($css, 'font-weight:400') !== false && strpos($css, 'font-weight:700') === false) {
        $css .= "body { font-synthesis: weight; }\n";
    }
    foreach (['Vazirmatn-Regular.woff2'=>400,'Vazirmatn-Bold.woff2'=>700] as $file=>$weight) {
        if (is_readable(__DIR__ . '/fonts/' . $file)) {
            $url = $CFG->wwwroot . '/theme/seavan/fonts/' . $file;
            $css .= "@font-face {font-family: SeavanVazirmatn; src: url('$url') format('woff2'); font-weight:$weight; font-display:swap;}\n";
        }
    }
    return $css . file_get_contents(__DIR__ . '/style/seavan.css') . file_get_contents(__DIR__ . '/style/academy.css')
        . file_get_contents(__DIR__ . '/style/refinements.css');
}
/** Keep cached stylesheet assets usable from each LAN address. */
function theme_seavan_css_postprocess(string $css): string {
    global $CFG;
    return empty($CFG->seavannative) ? $css : str_replace($CFG->wwwroot . '/', '/', $css);
}

function theme_seavan_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    if ($context->contextlevel !== CONTEXT_SYSTEM || !in_array($filearea, ['fontregular','fontbold'], true)) {
        send_file_not_found();
    }
    $theme = theme_config::load('seavan');
    return $theme->setting_file_serve($filearea, $args, false, $options);
}
