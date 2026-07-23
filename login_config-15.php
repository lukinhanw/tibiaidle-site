<?php
/**
 * Config do login.php (client 15.25) — deve bater com config.lua do Crystal Server.
 */
return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'user' => 'root',
        'pass' => 'usbw',
        'name' => 'crystal',
    ],
    'server' => [
        'ip' => '127.0.0.1',
        'name' => 'Crystal',
        'gamePort' => 7172,
        'gamePortWeb' => 7872, // ws-tcp-bridge.js: forwards to real gameProtocolPort 7172 for the WASM/browser client
        'location' => 'BRA',
        'worldType' => 'pvp', // pvp | no-pvp | pvp-enforced
    ],
];
