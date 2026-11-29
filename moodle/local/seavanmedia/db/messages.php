<?php
defined('MOODLE_INTERNAL') || die();
$messageproviders=[
    'courserequest'=>['defaults'=>['popup'=>MESSAGE_PERMITTED|MESSAGE_DEFAULT_ENABLED]],
    'courseassigned'=>['defaults'=>['popup'=>MESSAGE_PERMITTED|MESSAGE_DEFAULT_ENABLED]],
    'downloadrequest' => [
        'capability' => 'moodle/site:config',
        'defaults' => [
            'popup' => MESSAGE_PERMITTED | MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED,
        ],
    ],
    'accessdecision' => [
        'defaults' => [
            'popup' => MESSAGE_PERMITTED | MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED,
        ],
    ],
];
