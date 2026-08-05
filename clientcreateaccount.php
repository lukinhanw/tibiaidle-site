<?php
declare(strict_types=1);

// Endpoint de criacao de conta usado pelo botao "Create New Account" do OTClient
// (modules/client_entergame/createAccount.lua). Todas as respostas sao JSON puro:
// o cliente extrai o JSON com message:match("{.*}"), entao nada pode ser impresso
// alem do json_encode (por isso display_errors off).
ini_set('display_errors', '0');

header('Content-Type: application/json; charset=utf-8');

// Voca\xC3\xA7\xC3\xB5es que o jogador pode escolher ao criar um personagem.
// Cada uma aponta para o "Sample" (seed do schema.sql) de onde copiamos os
// atributos de um char n\xC3\xADvel 8 (vida, mana, cap, skills, town, etc.).
// Deve bater com CREATE_VOCATIONS em createAccount.lua / createcharacter.lua.
const CREATE_VOCATIONS = [
  1 => 'Sorcerer Sample',
  2 => 'Druid Sample',
  3 => 'Paladin Sample',
  4 => 'Knight Sample',
  9 => 'Monk Sample',
];

$config = require __DIR__ . '/login_config-15.php';

$mysqli = new mysqli(
  $config['db']['host'],
  $config['db']['user'],
  $config['db']['pass'],
  $config['db']['name'],
  $config['db']['port']
);

if ($mysqli->connect_errno) {
  sendJson(['errorCode' => 3, 'errorMessage' => 'Database connection failed.']);
}

$mysqli->set_charset('utf8');

$raw = file_get_contents('php://input') ?: '';
$request = json_decode($raw);
$action = is_object($request) && isset($request->type) ? (string) $request->type : '';

switch ($action) {
  case 'getaccountcreationstatus':
    handleAccountCreationStatus($mysqli, $config);
    break;

  case 'checkemail':
    handleCheckEmail($mysqli, $request);
    break;

  case 'checkpassword':
    handleCheckPassword($request);
    break;

  case 'checkcharactername':
    handleCheckCharacterName($mysqli, $request);
    break;

  case 'generatecharactername':
    handleGenerateCharacterName($mysqli);
    break;

  case 'createaccount':
    handleCreateAccount($mysqli, $request);
    break;

  case 'createaccountandcharacter':
    handleCreateAccountAndCharacter($mysqli, $request);
    break;

  case 'createcharacter':
    handleCreateCharacter($mysqli, $request);
    break;

  default:
    sendJson(['errorCode' => 3, 'errorMessage' => "Unrecognized event {$action}."]);
}

// /*=============================================
// =      getaccountcreationstatus     =
// =============================================*/
function handleAccountCreationStatus(mysqli $db, array $config): void
{
  $playersOnline = 0;
  $result = $db->query('SELECT COUNT(*) AS total FROM players_online');
  if ($result && ($row = $result->fetch_assoc())) {
    $playersOnline = (int) ($row['total'] ?? 0);
  }

  $pvpTypes = [
    'pvp' => 'Open PvP',
    'no-pvp' => 'Optional PvP',
    'pvp-enforced' => 'Hardcore PvP',
  ];

  $server = $config['server'];
  $worldName = (string) $server['name'];

  sendJson([
    'RecommendedWorld' => $worldName,
    'IsCaptchaDeactivated' => true,
    'Worlds' => [[
      'Name' => $worldName,
      'Region' => 'South America',
      'PvPType' => $pvpTypes[(string) $server['worldType']] ?? 'Open PvP',
      'PlayersOnline' => $playersOnline,
      'PremiumOnly' => 0,
      'TransferType' => 'Blocked',
      'BattlEyeActivationTimestamp' => time(),
      'BattlEyeInitiallyActive' => 0,
      'CreationDate' => time(),
    ]],
  ]);
}

// /*=============================================
// =         checkemail         =
// =============================================*/
function handleCheckEmail(mysqli $db, object $request): void
{
  $email = isset($request->Email) ? trim((string) $request->Email) : '';
  validateEmail($db, $email, function (int $errorCode, string $errorMessage) use ($email) {
    sendJson([
      'EMail' => $email,
      'IsValid' => false,
      'errorCode' => $errorCode,
      'errorMessage' => $errorMessage,
    ]);
  });

  sendJson(['EMail' => $email, 'IsValid' => true]);
}

function validateEmail(mysqli $db, string $email, callable $fail): void
{
  if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    $fail(59, 'This email address has an invalid format. Please enter a correct email address!');
  }

  $stmt = $db->prepare('SELECT id FROM accounts WHERE email = ? LIMIT 1');
  $stmt->bind_param('s', $email);
  $stmt->execute();
  $exists = $stmt->get_result()->fetch_assoc() !== null;
  $stmt->close();

  if ($exists) {
    $fail(60, 'This email address is already used. Please enter another email address!');
  }
}

// /*=============================================
// =         checkpassword        =
// =============================================*/
function passwordRequirements(string $password): array
{
  $length = strlen($password);

  return [
    'PasswordLength' => $length >= 10 && $length <= 29,
    'InvalidCharacters' => $length > 0 && preg_match('/^[\x21-\x7E]+$/', $password) === 1,
    'HasLowerCase' => preg_match('/[a-z]/', $password) === 1,
    'HasUpperCase' => preg_match('/[A-Z]/', $password) === 1,
    'HasNumber' => preg_match('/[0-9]/', $password) === 1,
  ];
}

function handleCheckPassword(object $request): void
{
  $password = isset($request->Password1) ? (string) $request->Password1 : '';
  $requirements = passwordRequirements($password);
  $passed = count(array_filter($requirements));
  $valid = $passed === count($requirements);

  if ($valid) {
    $strength = 2;
    $color = '#76EE00';
  } elseif ($passed >= 3) {
    $strength = 1;
    $color = '#F7CA18';
  } else {
    $strength = 0;
    $color = '#EC644B';
  }

  sendJson([
    'Password1' => $password,
    'PasswordValid' => $valid,
    'PasswordStrength' => $strength,
    'PasswordStrengthColor' => $color,
    'PasswordRequirements' => $requirements,
  ]);
}

// /*=============================================
// =       checkcharactername       =
// =============================================*/
function validateCharacterName(mysqli $db, string $name, callable $fail): void
{
  $length = strlen($name);

  if ($length < 3 || $length > 29) {
    $fail(98, 'A name has to have a length of 3 up to 29 characters.');
  }

  if (preg_match('/^[a-zA-Z]+( [a-zA-Z]+)*$/', $name) !== 1) {
    $fail(97, 'A name may only contain letters and single spaces.');
  }

  if (preg_match('/^[A-Z]/', $name) !== 1) {
    $fail(99, 'The first letter of a name has to be a capital letter.');
  }

  $blocked = ['god', 'gm', 'cm', 'admin', 'administrator', 'tutor', 'gamemaster', 'sample', 'owner', 'server', 'crystal'];
  foreach (preg_split('/\s+/', strtolower($name)) as $word) {
    if (in_array($word, $blocked, true)) {
      $fail(96, 'This name contains a word that may not be used. Please choose another name!');
    }
  }

  $stmt = $db->prepare('SELECT id FROM players WHERE name = ? LIMIT 1');
  $stmt->bind_param('s', $name);
  $stmt->execute();
  $exists = $stmt->get_result()->fetch_assoc() !== null;
  $stmt->close();

  if ($exists) {
    $fail(95, 'This name is already used. Please choose another name!');
  }
}

function handleCheckCharacterName(mysqli $db, object $request): void
{
  $name = isset($request->CharacterName) ? trim((string) $request->CharacterName) : '';
  validateCharacterName($db, $name, function (int $errorCode, string $errorMessage) use ($name) {
    sendJson([
      'CharacterName' => $name,
      'IsAvailable' => false,
      'errorCode' => $errorCode,
      'errorMessage' => $errorMessage,
    ]);
  });

  sendJson(['CharacterName' => $name, 'IsAvailable' => true]);
}

// /*=============================================
// =       generatecharactername      =
// =============================================*/
function handleGenerateCharacterName(mysqli $db): void
{
  $prefixes = ['Ael', 'Bran', 'Cor', 'Dra', 'Eld', 'Fen', 'Gar', 'Hal', 'Kel', 'Lor', 'Mor', 'Nal', 'Ral', 'Ser', 'Tha', 'Val', 'Wyn', 'Zan'];
  $middles = ['a', 'e', 'i', 'o', 'u', 'ar', 'en', 'ir', 'or', 'un'];
  $suffixes = ['dor', 'gan', 'lin', 'mar', 'nis', 'rak', 'ric', 'ron', 'thas', 'wick', 'zor'];

  for ($attempt = 0; $attempt < 30; $attempt++) {
    $name = $prefixes[array_rand($prefixes)] . $middles[array_rand($middles)] . $suffixes[array_rand($suffixes)];

    $stmt = $db->prepare('SELECT id FROM players WHERE name = ? LIMIT 1');
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $exists = $stmt->get_result()->fetch_assoc() !== null;
    $stmt->close();

    if (!$exists) {
      sendJson(['GeneratedName' => $name]);
    }
  }

  sendJson(['errorCode' => 3, 'errorMessage' => 'Could not generate a character name. Please type one manually.']);
}

// /*=============================================
// =      createaccountandcharacter     =
// =============================================*/
function generateAccountName(mysqli $db, string $email): string
{
  $base = strtolower((string) strstr($email, '@', true));
  $base = preg_replace('/[^a-z0-9]/', '', $base) ?: 'player';
  $base = substr($base, 0, 26);

  $candidate = $base;
  for ($suffix = 1; $suffix < 10000; $suffix++) {
    $stmt = $db->prepare('SELECT id FROM accounts WHERE name = ? LIMIT 1');
    $stmt->bind_param('s', $candidate);
    $stmt->execute();
    $exists = $stmt->get_result()->fetch_assoc() !== null;
    $stmt->close();

    if (!$exists) {
      return $candidate;
    }
    $candidate = $base . $suffix;
  }

  return $base . time();
}

function resolveVocation(object $request): int
{
  $vocation = isset($request->CharacterVocation) ? (int) $request->CharacterVocation : 0;
  return isset(CREATE_VOCATIONS[$vocation]) ? $vocation : 4; // padr\xC3\xA3o: Knight
}

// Cria um personagem n\xC3\xADvel 8 da voca\xC3\xA7\xC3\xA3o escolhida copiando o "Sample"
// correspondente (mesmas colunas do seed em schema.sql), trocando nome, conta,
// voca\xC3\xA7\xC3\xA3o, sexo e outfit. Deve rodar dentro de uma transa\xC3\xA7\xC3\xA3o.
function createCharacterForAccount(mysqli $db, int $accountId, string $characterName, int $sexId, int $vocationId): void
{
  $looktype = $sexId === 1 ? 128 : 136; // citizen outfit (macho/f\xC3\xAamea)
  $sampleName = CREATE_VOCATIONS[$vocationId];

  $stmt = $db->prepare(
    'INSERT INTO players
      (name, group_id, account_id, level, vocation, health, healthmax, experience,
       lookbody, lookfeet, lookhead, looklegs, looktype, maglevel, mana, manamax, manaspent,
       town_id, conditions, cap, sex,
       skill_club, skill_club_tries, skill_sword, skill_sword_tries,
       skill_axe, skill_axe_tries, skill_dist, skill_dist_tries)
     SELECT ?, 1, ?, level, ?, health, healthmax, experience,
        lookbody, lookfeet, lookhead, looklegs, ?, maglevel, mana, manamax, manaspent,
        town_id, conditions, cap, ?,
        skill_club, skill_club_tries, skill_sword, skill_sword_tries,
        skill_axe, skill_axe_tries, skill_dist, skill_dist_tries
     FROM players WHERE name = ? LIMIT 1'
  );
  $stmt->bind_param('siiiis', $characterName, $accountId, $vocationId, $looktype, $sexId, $sampleName);
  if (!$stmt->execute()) {
    throw new RuntimeException('Failed to create the character.');
  }
  $created = $stmt->affected_rows > 0;
  $stmt->close();

  if ($created) {
    return;
  }

  // Sem o Sample no banco: cria um char n\xC3\xADvel 8 com valores equivalentes ao seed.
  $conditions = '';
  $stmt = $db->prepare(
    'INSERT INTO players
      (name, group_id, account_id, level, vocation, health, healthmax, experience,
       lookbody, lookfeet, lookhead, looklegs, looktype, maglevel, mana, manamax, manaspent,
       town_id, conditions, cap, sex,
       skill_club, skill_club_tries, skill_sword, skill_sword_tries,
       skill_axe, skill_axe_tries, skill_dist, skill_dist_tries)
     VALUES (?, 1, ?, 8, ?, 185, 185, 4200, 113, 115, 95, 39, ?, 0, 90, 90, 0, 8, ?, 470, ?, 10, 0, 10, 0, 10, 0, 10, 0)'
  );
  $stmt->bind_param('siiisi', $characterName, $accountId, $vocationId, $looktype, $conditions, $sexId);
  if (!$stmt->execute()) {
    throw new RuntimeException('Failed to create the character.');
  }
  $stmt->close();
}

// Cria SOMENTE a conta. O cliente tem uma tela de "criar conta" que nao pede
// personagem nenhum: quem acabou de se registrar cai na lista de personagens e
// cria o primeiro de la, pelo 'createcharacter'. Mesmas validacoes de email e
// senha do fluxo completo - a diferenca e nao chamar createCharacterForAccount.
function handleCreateAccount(mysqli $db, object $request): void
{
  $email = isset($request->EMail) ? trim((string) $request->EMail) : '';
  $password = isset($request->Password) ? (string) $request->Password : '';

  $fail = function (int $errorCode, string $errorMessage) {
    sendJson(['Success' => false, 'errorCode' => $errorCode, 'errorMessage' => $errorMessage]);
  };

  validateEmail($db, $email, $fail);

  $requirements = passwordRequirements($password);
  if (count(array_filter($requirements)) !== count($requirements)) {
    $fail(94, 'The password does not meet the requirements.');
  }

  $accountName = generateAccountName($db, $email);
  $passwordHash = sha1($password); // config.lua: passwordType = "sha1"
  $now = time();

  $stmt = $db->prepare('INSERT INTO accounts (name, email, password, creation) VALUES (?, ?, ?, ?)');
  $stmt->bind_param('sssi', $accountName, $email, $passwordHash, $now);
  if (!$stmt->execute()) {
    $stmt->close();
    $fail(3, 'Failed to create the account.');
  }
  $stmt->close();

  sendJson(['Success' => true, 'AccountName' => $accountName]);
}

function handleCreateAccountAndCharacter(mysqli $db, object $request): void
{
  $email = isset($request->EMail) ? trim((string) $request->EMail) : '';
  $password = isset($request->Password) ? (string) $request->Password : '';
  $characterName = isset($request->CharacterName) ? trim((string) $request->CharacterName) : '';
  $sex = isset($request->CharacterSex) ? strtolower(trim((string) $request->CharacterSex)) : '';
  $vocationId = resolveVocation($request);

  $fail = function (int $errorCode, string $errorMessage) {
    sendJson(['Success' => false, 'errorCode' => $errorCode, 'errorMessage' => $errorMessage]);
  };

  validateEmail($db, $email, $fail);

  $requirements = passwordRequirements($password);
  if (count(array_filter($requirements)) !== count($requirements)) {
    $fail(94, 'The password does not meet the requirements.');
  }

  validateCharacterName($db, $characterName, $fail);

  if ($sex !== 'male' && $sex !== 'female') {
    $fail(93, 'Invalid character sex.');
  }

  $sexId = $sex === 'male' ? 1 : 0;
  $accountName = generateAccountName($db, $email);
  $passwordHash = sha1($password); // config.lua: passwordType = "sha1"
  $now = time();

  $db->begin_transaction();

  try {
    $stmt = $db->prepare('INSERT INTO accounts (name, email, password, creation) VALUES (?, ?, ?, ?)');
    $stmt->bind_param('sssi', $accountName, $email, $passwordHash, $now);
    if (!$stmt->execute()) {
      throw new RuntimeException('Failed to create the account.');
    }
    $accountId = (int) $db->insert_id;
    $stmt->close();

    createCharacterForAccount($db, $accountId, $characterName, $sexId, $vocationId);

    $db->commit();
  } catch (Throwable $e) {
    $db->rollback();
    $fail(3, $e->getMessage());
  }

  sendJson(['Success' => true, 'AccountName' => $accountName, 'CharacterName' => $characterName]);
}

// Cria um novo personagem numa conta j\xC3\xA1 existente. Autentica com as mesmas
// credenciais do login (email/nome da conta + senha SHA1) antes de inserir.
function handleCreateCharacter(mysqli $db, object $request): void
{
  $identity = '';
  if (isset($request->Email) && trim((string) $request->Email) !== '') {
    $identity = trim((string) $request->Email);
  } elseif (isset($request->AccountName) && trim((string) $request->AccountName) !== '') {
    $identity = trim((string) $request->AccountName);
  }
  $password = isset($request->Password) ? (string) $request->Password : '';
  $characterName = isset($request->CharacterName) ? trim((string) $request->CharacterName) : '';
  $sex = isset($request->CharacterSex) ? strtolower(trim((string) $request->CharacterSex)) : '';
  $vocationId = resolveVocation($request);

  $fail = function (int $errorCode, string $errorMessage) {
    sendJson(['Success' => false, 'errorCode' => $errorCode, 'errorMessage' => $errorMessage]);
  };

  if ($identity === '' || $password === '') {
    $fail(3, 'You must be logged in to create a character.');
  }

  $stmt = $db->prepare('SELECT id, password FROM accounts WHERE email = ? OR name = ? LIMIT 1');
  $stmt->bind_param('ss', $identity, $identity);
  $stmt->execute();
  $account = $stmt->get_result()->fetch_assoc();
  $stmt->close();

  if (!$account || !hash_equals((string) $account['password'], sha1($password))) {
    $fail(3, 'Account or password is not correct.');
  }

  validateCharacterName($db, $characterName, $fail);

  if ($sex !== 'male' && $sex !== 'female') {
    $fail(93, 'Invalid character sex.');
  }

  $sexId = $sex === 'male' ? 1 : 0;
  $accountId = (int) $account['id'];

  $db->begin_transaction();

  try {
    createCharacterForAccount($db, $accountId, $characterName, $sexId, $vocationId);
    $db->commit();
  } catch (Throwable $e) {
    $db->rollback();
    $fail(3, $e->getMessage());
  }

  sendJson(['Success' => true, 'CharacterName' => $characterName]);
}

function sendJson(array $payload): void
{
  die(json_encode($payload));
}
