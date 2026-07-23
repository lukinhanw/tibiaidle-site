<?php
/**
 * Config do login.php — deve bater com config.lua do TFS 1.6.
 */
return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'user' => 'root',
        'pass' => 'usbw',
        'name' => 'tfs',
    ],
    'server' => [
        'ip' => '127.0.0.1',
        'name' => 'Forgotten',
        'gamePort' => 7172,
        'location' => 'BRA',
        'worldType' => 'pvp', // pvp | no-pvp | pvp-enforced
    ],
];
