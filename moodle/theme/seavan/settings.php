<?php
defined('MOODLE_INTERNAL') || die();
if ($ADMIN->fulltree) {
    $settings = new admin_settingpage('themesettingseavan', get_string('pluginname','theme_seavan'));
    $palette = new admin_setting_configselect('theme_seavan/palette', get_string('palette', 'theme_seavan'),
        get_string('palettedesc', 'theme_seavan'), 'seavan', [
            'seavan' => get_string('paletteseavan', 'theme_seavan'),
            'forest' => get_string('paletteforest', 'theme_seavan'),
            'violet' => get_string('paletteviolet', 'theme_seavan'),
            'custom' => get_string('palettecustom', 'theme_seavan'),
        ]);
    $palette->set_updatedcallback('theme_reset_all_caches');
    $settings->add($palette);
    foreach (['brandprimary' => '#173559', 'brandaccent' => '#fcaf17'] as $key => $default) {
        $setting = new admin_setting_configcolourpicker('theme_seavan/' . $key, get_string($key, 'theme_seavan'),
            get_string('customcolordesc', 'theme_seavan'), $default);
        $setting->set_updatedcallback('theme_reset_all_caches');
        $settings->add($setting);
    }
    foreach (['fontregular','fontbold'] as $area) {
        $setting = new admin_setting_configstoredfile('theme_seavan/' . $area,
            get_string($area,'theme_seavan'), get_string('fontdesc','theme_seavan'),
            $area, 0, ['maxfiles'=>1, 'accepted_types'=>['.woff2','.woff']]);
        $setting->set_updatedcallback('theme_reset_all_caches');
        $settings->add($setting);
    }
}
