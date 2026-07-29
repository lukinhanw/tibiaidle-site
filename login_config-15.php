<?php
/**
 * Config do login.php (client 15.25) — deve bater com config.lua do Crystal Server.
 */

// O mundo devolvido ao cliente depende de por onde ele chegou: quem abre pelo
// localhost continua jogando direto (sem sair da maquina), quem chega pelo
// dominio publico e mandado para o tunel na VPS.
//   - desktop: TCP em <ip>:<gamePort>
//   - web:     WebSocket em <ip>:<gamePortWeb> (wss quando a pagina e https)
$requestHost = (string) ($_SERVER['HTTP_HOST'] ?? '');
$isLocalRequest = preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/i', $requestHost) === 1;

$publicHost = 'play.zenot.com.br';

return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'user' => 'root',
        'pass' => 'usbw',
        'name' => 'crystal',
    ],
    'server' => [
        'ip' => $isLocalRequest ? '127.0.0.1' : $publicHost,
        'name' => 'Crystal',
        'gamePort' => 7172,
        // Local: ws-tcp-bridge.js direto na 7872. Publico: nginx na VPS termina o
        // TLS na 7443 e repassa pelo tunel ate a 7872 aqui.
        'gamePortWeb' => $isLocalRequest ? 7872 : 7443,
        'location' => 'BRA',
        'worldType' => 'pvp', // pvp | no-pvp | pvp-enforced
    ],
];
