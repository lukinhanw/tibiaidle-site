<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$config = require __DIR__ . '/login_config-13.10.php';

$mysqli = new mysqli(
    $config['db']['host'],
    $config['db']['user'],
    $config['db']['pass'],
    $config['db']['name'],
    $config['db']['port']
);

if ($mysqli->connect_errno) {
    sendError('Database connection failed.');
}

$mysqli->set_charset('utf8');

$raw = file_get_contents('php://input') ?: '';
$request = json_decode($raw);
$action = is_object($request) && isset($request->type) ? (string) $request->type : '';

switch ($action) {
    case 'cacheinfo':
        handleCacheInfo($mysqli);
        break;

    case 'eventschedule':
        die(json_encode([
            'eventlist' => [],
            'lastupdatetimestamp' => time(),
        ]));

    case 'boostedcreature':
        handleBoostedCreature($mysqli);
        break;

    case 'login':
        handleLogin($mysqli, $config, $request);
        break;

    default:
        sendError("Unrecognized event {$action}.");
}

function handleCacheInfo(mysqli $db): void
{
    $count = 0;
    $result = $db->query('SELECT COUNT(*) AS total FROM players_online');

    if ($result) {
        $row = $result->fetch_assoc();
        $count = (int) ($row['total'] ?? 0);
    }

    die(json_encode([
        'playersonline' => $count,
        'twitchstreams' => 0,
        'twitchviewer' => 0,
        'gamingyoutubestreams' => 0,
        'gamingyoutubeviewer' => 0,
    ]));
}

function handleBoostedCreature(mysqli $db): void
{
    // TFS 1.6 não possui tabelas boosted_creature / boosted_boss.
    die(json_encode([
        'bossraceid' => 0,
        'creatureraceid' => 0,
    ]));
}

function handleLogin(mysqli $db, array $config, object $request): void
{
    $email = isset($request->email) ? trim((string) $request->email) : '';
    $accountName = isset($request->accountname) ? trim((string) $request->accountname) : '';
    $password = isset($request->password) ? (string) $request->password : '';

    if ($password === '') {
        sendError('Email or password is not correct.');
    }

    if ($email !== '') {
        $stmt = $db->prepare('SELECT id, name, email, password, secret, premium_ends_at FROM accounts WHERE email = ? LIMIT 1');
        $stmt->bind_param('s', $email);
        $loginLabel = 'Email';
    } elseif ($accountName !== '') {
        $stmt = $db->prepare('SELECT id, name, email, password, secret, premium_ends_at FROM accounts WHERE name = ? LIMIT 1');
        $stmt->bind_param('s', $accountName);
        $loginLabel = 'Account name';
    } else {
        sendError('Email or password is not correct.');
    }

    $stmt->execute();
    $account = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$account || !hash_equals((string) $account['password'], sha1($password))) {
        sendError("{$loginLabel} or password is not correct.");
    }

    if (!empty($account['secret'])) {
        sendError('Two-factor token required for authentication.', 6);
    }

    $characters = [];
    $accountId = (int) $account['id'];
    $lastLoginTime = 0;

    $playerStmt = $db->prepare(
        'SELECT id, name, level, sex, vocation, looktype, lookhead, lookbody, looklegs, lookfeet, lookaddons, deletion, lastlogin, experience
         FROM players
         WHERE account_id = ? AND deletion = 0
         ORDER BY experience DESC'
    );
    $playerStmt->bind_param('i', $accountId);
    $playerStmt->execute();
    $players = $playerStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $playerStmt->close();

    $highestLevelId = 0;
    if (!empty($players)) {
        $highestLevelId = (int) $players[0]['id'];
    }

    foreach ($players as $player) {
        $lastLoginTime = max($lastLoginTime, (int) ($player['lastlogin'] ?? 0));
        $characters[] = createCharacter($player, $highestLevelId);
    }

    $sessionToken = random_bytes(16);
    $clientIp = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

    $sessionStmt = $db->prepare('INSERT INTO sessions (token, account_id, ip) VALUES (?, ?, INET6_ATON(?))');
    $sessionStmt->bind_param('sis', $sessionToken, $accountId, $clientIp);
    if (!$sessionStmt->execute()) {
        sendError('Failed to create login session.');
    }
    $sessionStmt->close();

    $server = $config['server'];
    $port = (int) $server['gamePort'];
    $ip = (string) $server['ip'];

    $worlds = [[
        'id' => 0,
        'name' => (string) $server['name'],
        'externaladdress' => $ip,
        'externalport' => $port,
        'externaladdressprotected' => $ip,
        'externalportprotected' => $port,
        'externaladdressunprotected' => $ip,
        'externalportunprotected' => $port,
        'previewstate' => 0,
        'location' => (string) $server['location'],
        'anticheatprotection' => false,
        'pvptype' => mapWorldType((string) $server['worldType']),
        'istournamentworld' => false,
        'restrictedstore' => false,
        'currenttournamentphase' => 2,
    ]];

    $premiumUntil = (int) ($account['premium_ends_at'] ?? 0);
    $isPremium = $premiumUntil >= time();

    $session = [
        'sessionkey' => base64_encode($sessionToken),
        'lastlogintime' => $lastLoginTime,
        'ispremium' => $isPremium,
        'premiumuntil' => $premiumUntil,
        'status' => 'active',
        'returnernotification' => false,
        'showrewardnews' => true,
        'isreturner' => true,
        'recoverysetupcomplete' => true,
        'fpstracking' => false,
        'optiontracking' => false,
        'tournamentticketpurchasestate' => 0,
        'emailcoderequest' => false,
    ];

    die(json_encode([
        'session' => $session,
        'playdata' => [
            'worlds' => $worlds,
            'characters' => $characters,
        ],
    ]));
}

function createCharacter(array $player, int $highestLevelId): array
{
    $vocations = [
        0 => 'None',
        1 => 'Sorcerer',
        2 => 'Druid',
        3 => 'Paladin',
        4 => 'Knight',
        5 => 'Master Sorcerer',
        6 => 'Elder Druid',
        7 => 'Royal Paladin',
        8 => 'Elite Knight',
        9 => 'Monk',
        10 => 'Exalted Monk',
    ];

    $vocationId = (int) $player['vocation'];

    return [
        'worldid' => 0,
        'name' => (string) $player['name'],
        'ismale' => (int) $player['sex'] === 1,
        'tutorial' => false,
        'level' => (int) $player['level'],
        'vocation' => $vocations[$vocationId] ?? 'None',
        'lastlogin' => (int) ($player['lastlogin'] ?? 0),
        'outfitid' => (int) $player['looktype'],
        'headcolor' => (int) $player['lookhead'],
        'torsocolor' => (int) $player['lookbody'],
        'legscolor' => (int) $player['looklegs'],
        'detailcolor' => (int) $player['lookfeet'],
        'addonsflags' => (int) $player['lookaddons'],
        'ishidden' => false,
        'istournamentparticipant' => false,
        'ismaincharacter' => (int) $player['id'] === $highestLevelId,
        'dailyrewardstate' => 0,
        'remainingdailytournamentplaytime' => 0,
    ];
}

function mapWorldType(string $worldType): int
{
    return match ($worldType) {
        'no-pvp' => 1,
        'pvp-enforced' => 2,
        default => 0,
    };
}

function sendError(string $message, int $code = 3): void
{
    die(json_encode([
        'errorCode' => $code,
        'errorMessage' => $message,
    ]));
}
