<?php
/**
 * Config do login.php (client 15.25) — deve bater com config.lua do Crystal Server.
 */
return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'user' => 'tibia',
        'pass' => 'tibia123',
        'name' => 'crystalserver',
    ],
    'server' => [
        'ip' => '190.102.40.190',
        'name' => 'TibiaIdle',
        'gamePort' => 7172,
        'location' => 'BRA',
        'worldType' => 'pvp', // pvp | no-pvp | pvp-enforced
    ],
];
