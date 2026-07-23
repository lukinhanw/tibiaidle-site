<?php
declare(strict_types=1);

// CORS: a página do client é servida por http://localhost mas pode postar o login
// para http://127.0.0.1 (ou vice-versa) — origens distintas. Sem cookies, '*' é seguro.
// Ecoa a origem exata (em vez de '*') e permite credenciais: o servidor devolve
// 200 mas o navegador recusa entregar a resposta cross-origin à página quando o
// ACAO é '*' e o fetch está em modo credenciado -> httpStatus=-1 no client.
$origin = $_SERVER['HTTP_ORIGIN'] ?? '*';
header('Access-Control-Allow-Origin: ' . $origin);
header('Access-Control-Allow-Credentials: true');
header('Vary: Origin');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Max-Age: 5');
// A página do client roda cross-origin-isolated (COEP: require-corp). Sem este
// header o navegador bloqueia respostas cross-origin (localhost -> 127.0.0.1)
// mesmo com CORS OK.
header('Cross-Origin-Resource-Policy: cross-origin');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

$config = require __DIR__ . '/login_config-15.php';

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
    $creatureRaceId = 0;
    $bossRaceId = 0;

    $creatureResult = $db->query('SELECT raceid FROM boosted_creature ORDER BY date DESC LIMIT 1');
    if ($creatureResult && ($row = $creatureResult->fetch_assoc())) {
        $creatureRaceId = (int) $row['raceid'];
    }

    $bossResult = $db->query('SELECT raceid FROM boosted_boss ORDER BY date DESC LIMIT 1');
    if ($bossResult && ($row = $bossResult->fetch_assoc())) {
        $bossRaceId = (int) $row['raceid'];
    }

    die(json_encode([
        'bossraceid' => $bossRaceId,
        'creatureraceid' => $creatureRaceId,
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
        $stmt = $db->prepare('SELECT id, name, email, password, premdays, lastday FROM accounts WHERE email = ? LIMIT 1');
        $stmt->bind_param('s', $email);
        $loginLabel = 'Email';
        $sessionIdentity = $email;
    } elseif ($accountName !== '') {
        $stmt = $db->prepare('SELECT id, name, email, password, premdays, lastday FROM accounts WHERE name = ? LIMIT 1');
        $stmt->bind_param('s', $accountName);
        $loginLabel = 'Account name';
        $sessionIdentity = $accountName;
    } else {
        sendError('Email or password is not correct.');
    }

    $stmt->execute();
    $account = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$account || !hash_equals((string) $account['password'], sha1($password))) {
        sendError("{$loginLabel} or password is not correct.");
    }

    $characters = [];
    $accountId = (int) $account['id'];

    $playerStmt = $db->prepare(
        'SELECT id, name, level, sex, vocation, looktype, lookhead, lookbody, looklegs, lookfeet, lookaddons, deletion, isreward, istutorial, experience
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
        $characters[] = createCharacter($player, $highestLevelId);
    }

    $server = $config['server'];
    $isWebClient = isset($request->platform) && $request->platform === 'web';
    $port = (int) ($isWebClient && isset($server['gamePortWeb']) ? $server['gamePortWeb'] : $server['gamePort']);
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
        'pvptype' => (string) $server['worldType'],
        'istournamentworld' => false,
        'restrictedstore' => false,
        'currenttournamentphase' => 2,
    ]];

    $isPremium = isAccountPremium($account);

    $session = [
        'sessionkey' => $sessionIdentity . "\n" . $password,
        'lastlogintime' => 0,
        'ispremium' => $isPremium,
        'premiumuntil' => $isPremium ? (time() + ((int) $account['premdays'] * 86400)) : 0,
        'status' => 'active',
        'returnernotification' => false,
        'showrewardnews' => true,
        'isreturner' => true,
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
        'tutorial' => (int) ($player['istutorial'] ?? 0) === 1,
        'level' => (int) $player['level'],
        'vocation' => $vocations[$vocationId] ?? 'None',
        'outfitid' => (int) $player['looktype'],
        'headcolor' => (int) $player['lookhead'],
        'torsocolor' => (int) $player['lookbody'],
        'legscolor' => (int) $player['looklegs'],
        'detailcolor' => (int) $player['lookfeet'],
        'addonsflags' => (int) $player['lookaddons'],
        'ishidden' => (int) ($player['deletion'] ?? 0) !== 0,
        'istournamentparticipant' => false,
        'ismaincharacter' => (int) $player['id'] === $highestLevelId,
        'dailyrewardstate' => (int) ($player['isreward'] ?? 0),
        'remainingdailytournamentplaytime' => 0,
    ];
}

function isAccountPremium(array $account): bool
{
    return (int) ($account['premdays'] ?? 0) > 0;
}

function sendError(string $message, int $code = 3): void
{
    die(json_encode([
        'errorCode' => $code,
        'errorMessage' => $message,
    ]));
}
