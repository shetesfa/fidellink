const { execFileSync } = require('child_process');
const config = require('./config');

const E2E_EMAIL_REGEX = /^e2e\..+@edulink\.test$/i;

function assertSafeE2EEmail(email) {
  if (!email || !E2E_EMAIL_REGEX.test(email)) {
    throw new Error(`Refusing DB fixture mutation for non-E2E email: "${email}"`);
  }
}

function runPhpSqlite(phpBody, payload) {
  const stdout = execFileSync('php', ['-r', phpBody], {
    env: {
      ...process.env,
      E2E_FIXTURE_PAYLOAD: JSON.stringify(payload),
    },
    encoding: 'utf8',
    stdio: ['ignore', 'pipe', 'pipe'],
  });
  return JSON.parse(stdout.trim());
}

/**
 * Seeds or updates an isolated e2e.*@edulink.test user in SQLite using PHP PDO + PASSWORD_BCRYPT.
 * Optionally issues a valid Sanctum personal_access_tokens entry.
 */
function seedE2EUser({
  firstName = 'E2E',
  lastName = 'User',
  email,
  password = 'Password123!',
  roleName = 'student',
  verified = true,
  isActive = true,
  issueToken = false,
  dbPath = config.SQLITE_PATH,
}) {
  assertSafeE2EEmail(email);

  const php = `
    $p = json_decode(getenv('E2E_FIXTURE_PAYLOAD'), true);
    $pdo = new PDO('sqlite:' . $p['dbPath']);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA foreign_keys = ON;');
    $pdo->exec('PRAGMA busy_timeout = 5000;');

    $roleStmt = $pdo->prepare('SELECT id, name FROM roles WHERE name = :name LIMIT 1');
    $roleStmt->execute([':name' => $p['roleName']]);
    $role = $roleStmt->fetch(PDO::FETCH_ASSOC);
    if (!$role) {
      throw new RuntimeException('Role not found: ' . $p['roleName']);
    }

    $now = gmdate('Y-m-d H:i:s');
    $hash = password_hash($p['password'], PASSWORD_BCRYPT);
    $verifiedAt = $p['verified'] ? $now : null;
    $activeInt = $p['isActive'] ? 1 : 0;

    $checkStmt = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
    $checkStmt->execute([':email' => $p['email']]);
    $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
      $userId = (int)$existing['id'];
      $upd = $pdo->prepare('UPDATE users SET role_id = :role_id, first_name = :first_name, last_name = :last_name, password = :password, email_verified_at = :verified_at, is_active = :is_active, updated_at = :updated_at WHERE id = :id');
      $upd->execute([
        ':role_id' => $role['id'],
        ':first_name' => $p['firstName'],
        ':last_name' => $p['lastName'],
        ':password' => $hash,
        ':verified_at' => $verifiedAt,
        ':is_active' => $activeInt,
        ':updated_at' => $now,
        ':id' => $userId,
      ]);
    } else {
      $ins = $pdo->prepare('INSERT INTO users (role_id, first_name, last_name, email, password, email_verified_at, is_active, created_at, updated_at) VALUES (:role_id, :first_name, :last_name, :email, :password, :verified_at, :is_active, :created_at, :updated_at)');
      $ins->execute([
        ':role_id' => $role['id'],
        ':first_name' => $p['firstName'],
        ':last_name' => $p['lastName'],
        ':email' => $p['email'],
        ':password' => $hash,
        ':verified_at' => $verifiedAt,
        ':is_active' => $activeInt,
        ':created_at' => $now,
        ':updated_at' => $now,
      ]);
      $userId = (int)$pdo->lastInsertId();
    }

    $setStmt = $pdo->prepare('INSERT OR IGNORE INTO user_settings (user_id, created_at, updated_at) VALUES (:uid, :ca, :ua)');
    $setStmt->execute([':uid' => $userId, ':ca' => $now, ':ua' => $now]);

    $plainToken = null;
    if (!empty($p['issueToken'])) {
      $secret = bin2hex(random_bytes(20));
      $tokenHash = hash('sha256', $secret);
      $tokStmt = $pdo->prepare('INSERT INTO personal_access_tokens (tokenable_type, tokenable_id, name, token, abilities, created_at, updated_at) VALUES (:type, :tid, :name, :token, :abilities, :ca, :ua)');
      $tokStmt->execute([
        ':type' => 'App\\\\Models\\\\User',
        ':tid' => $userId,
        ':name' => 'e2e_token',
        ':token' => $tokenHash,
        ':abilities' => '["*"]',
        ':ca' => $now,
        ':ua' => $now,
      ]);
      $tokenId = $pdo->lastInsertId();
      $plainToken = $tokenId . '|' . $secret;
    }

    echo json_encode([
      'id' => $userId,
      'email' => $p['email'],
      'first_name' => $p['firstName'],
      'last_name' => $p['lastName'],
      'role_id' => (int)$role['id'],
      'role_name' => $role['name'],
      'verified' => (bool)$p['verified'],
      'is_active' => (bool)$p['isActive'],
      'token' => $plainToken,
    ]);
  `;

  return runPhpSqlite(php, {
    dbPath,
    firstName,
    lastName,
    email,
    password,
    roleName,
    verified,
    isActive,
    issueToken,
  });
}

function setUserActive(email, isActive, dbPath = config.SQLITE_PATH) {
  assertSafeE2EEmail(email);
  const php = `
    $p = json_decode(getenv('E2E_FIXTURE_PAYLOAD'), true);
    $pdo = new PDO('sqlite:' . $p['dbPath']);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA foreign_keys = ON;');
    $pdo->exec('PRAGMA busy_timeout = 5000;');
    $stmt = $pdo->prepare("UPDATE users SET is_active = :active, updated_at = :ua WHERE email = :email AND email LIKE 'e2e.%@edulink.test'");
    $stmt->execute([':active' => $p['isActive'] ? 1 : 0, ':ua' => gmdate('Y-m-d H:i:s'), ':email' => $p['email']]);
    echo json_encode(['updated' => $stmt->rowCount()]);
  `;
  return runPhpSqlite(php, { dbPath, email, isActive });
}

function deleteE2EUsersByEmails(emails, dbPath = config.SQLITE_PATH) {
  if (!Array.isArray(emails) || emails.length === 0) {
    return { deleted_tokens: 0, deleted_users: 0 };
  }
  for (const email of emails) {
    assertSafeE2EEmail(email);
  }
  const php = `
    $p = json_decode(getenv('E2E_FIXTURE_PAYLOAD'), true);
    if (!file_exists($p['dbPath']) || empty($p['emails'])) {
      echo json_encode(['deleted_tokens' => 0, 'deleted_users' => 0]);
      exit(0);
    }
    $pdo = new PDO('sqlite:' . $p['dbPath']);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA foreign_keys = ON;');
    $pdo->exec('PRAGMA busy_timeout = 5000;');

    $placeholders = implode(',', array_fill(0, count($p['emails']), '?'));
    $pdo->beginTransaction();
    $tokStmt = $pdo->prepare("DELETE FROM personal_access_tokens WHERE tokenable_type = 'App\\\\Models\\\\User' AND tokenable_id IN (SELECT id FROM users WHERE email IN ($placeholders) AND email LIKE 'e2e.%@edulink.test')");
    $tokStmt->execute($p['emails']);
    $deletedTokens = $tokStmt->rowCount();

    $userStmt = $pdo->prepare("DELETE FROM users WHERE email IN ($placeholders) AND email LIKE 'e2e.%@edulink.test'");
    $userStmt->execute($p['emails']);
    $deletedUsers = $userStmt->rowCount();
    $pdo->commit();

    echo json_encode(['deleted_tokens' => $deletedTokens, 'deleted_users' => $deletedUsers]);
  `;
  return runPhpSqlite(php, { dbPath, emails });
}

function purgeE2EUsers(dbPath = config.SQLITE_PATH) {
  const php = `
    $p = json_decode(getenv('E2E_FIXTURE_PAYLOAD'), true);
    if (!file_exists($p['dbPath'])) {
      echo json_encode(['deleted_tokens' => 0, 'deleted_users' => 0, 'skipped' => true]);
      exit(0);
    }
    $pdo = new PDO('sqlite:' . $p['dbPath']);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA foreign_keys = ON;');
    $pdo->exec('PRAGMA busy_timeout = 5000;');

    $pdo->beginTransaction();
    $tokStmt = $pdo->prepare("DELETE FROM personal_access_tokens WHERE tokenable_type = 'App\\\\Models\\\\User' AND tokenable_id IN (SELECT id FROM users WHERE email LIKE 'e2e.%@edulink.test')");
    $tokStmt->execute();
    $deletedTokens = $tokStmt->rowCount();

    $userStmt = $pdo->prepare("DELETE FROM users WHERE email LIKE 'e2e.%@edulink.test'");
    $userStmt->execute();
    $deletedUsers = $userStmt->rowCount();
    $pdo->commit();

    echo json_encode(['deleted_tokens' => $deletedTokens, 'deleted_users' => $deletedUsers]);
  `;
  return runPhpSqlite(php, { dbPath });
}

function getUsersSnapshot(dbPath = config.SQLITE_PATH) {
  const php = `
    $p = json_decode(getenv('E2E_FIXTURE_PAYLOAD'), true);
    $pdo = new PDO('sqlite:' . $p['dbPath']);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA busy_timeout = 5000;');
    $rows = $pdo->query('SELECT id, email, role_id, is_active FROM users ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode($rows);
  `;
  return runPhpSqlite(php, { dbPath });
}

module.exports = {
  seedE2EUser,
  setUserActive,
  deleteE2EUsersByEmails,
  purgeE2EUsers,
  getUsersSnapshot,
};
