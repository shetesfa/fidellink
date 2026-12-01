const { describe, it, before, after } = require('node:test');
const assert = require('node:assert/strict');
const http = require('node:http');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { WebSocketServer } = require('ws');
const { chromium } = require('playwright');

const { createApiClient } = require('../helpers/api_client');
const otpReader = require('../helpers/otp_reader');
const { connectReverb } = require('../helpers/ws_client');
const fixtureAdmin = require('../helpers/fixture_admin');
const cleanup = require('../helpers/cleanup');
const { openFlutterApp } = require('../helpers/browser_helper');

const TEMP_DIR = path.join(__dirname, '..', `.tmp_harness_${process.pid}`);

describe('E2E Harness Self-Verification Suite', () => {
  before(() => {
    fs.mkdirSync(TEMP_DIR, { recursive: true });
  });

  after(() => {
    fs.rmSync(TEMP_DIR, { recursive: true, force: true });
  });

  it('api_client handles 200 JSON, automatic 429 Retry-After retry, and retryOn429: false', async () => {
    let hitCount = 0;
    const server = http.createServer((req, res) => {
      if (req.url === '/api/ping') {
        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ ok: true }));
        return;
      }
      if (req.url === '/api/rate-limited') {
        hitCount += 1;
        if (hitCount === 1) {
          res.writeHead(429, {
            'Content-Type': 'application/json',
            'Retry-After': '1',
          });
          res.end(JSON.stringify({ message: 'Too Many Requests' }));
          return;
        }
        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ retried: true, hitCount }));
        return;
      }
      res.writeHead(404);
      res.end();
    });

    await new Promise((r) => server.listen(0, '127.0.0.1', r));
    try {
      const { port } = server.address();
      const client = createApiClient('tok-abc', { baseUrl: `http://127.0.0.1:${port}/api` });

      const ping = await client.get('/ping');
      assert.equal(ping.status, 200);
      assert.deepEqual(ping.data, { ok: true });

      const retried = await client.post('/rate-limited', { a: 1 });
      assert.equal(retried.status, 200);
      assert.equal(retried.data.retried, true);
      assert.equal(hitCount, 2);

      hitCount = 0;
      const noRetry = await client.post('/rate-limited', { a: 1 }, { retryOn429: false });
      assert.equal(noRetry.status, 429);
      assert.equal(hitCount, 1);
    } finally {
      await new Promise((r) => server.close(r));
    }
  });

  it('otp_reader extracts OTP using byte offsets and diagnoses LOG_LEVEL=error on timeout', async () => {
    const logPath = path.join(TEMP_DIR, 'laravel.log');
    const envPath = path.join(TEMP_DIR, '.env');
    fs.writeFileSync(logPath, '[2026-11-30 00:00:00] local.INFO: OTP generated for e2e.a@edulink.test: 111111\n');
    fs.writeFileSync(envPath, 'APP_ENV=local\nLOG_LEVEL=error\n');

    const offset1 = otpReader.getLogByteOffset(logPath);
    setTimeout(() => {
      fs.appendFileSync(logPath, '[2026-11-30 00:00:01] local.INFO: OTP generated for e2e.a@edulink.test: 654321\n');
    }, 100);

    const otp1 = await otpReader.extractOtpForEmail('e2e.a@edulink.test', offset1, 3000, logPath, envPath);
    assert.equal(otp1, '654321');

    const offset2 = otpReader.getLogByteOffset(logPath);
    fs.appendFileSync(logPath, '[2026-11-30 00:00:02] local.INFO: Resent OTP for e2e.a@edulink.test: 987654\n');
    const otp2 = await otpReader.extractOtpForEmail('e2e.a@edulink.test', offset2, 2000, logPath, envPath);
    assert.equal(otp2, '987654');

    const offset3 = otpReader.getLogByteOffset(logPath);
    await assert.rejects(
      () => otpReader.extractOtpForEmail('e2e.missing@edulink.test', offset3, 300, logPath, envPath),
      /LOG_LEVEL=error/
    );
  });

  it('ws_client completes Pusher v7 handshake, /broadcasting/auth, subscribe, and event receipt', async () => {
    const httpServer = http.createServer((req, res) => {
      if (req.method === 'POST' && req.url === '/api/broadcasting/auth') {
        let body = '';
        req.on('data', (c) => (body += c));
        req.on('end', () => {
          const parsed = JSON.parse(body);
          assert.equal(req.headers.authorization, 'Bearer tok-ws-1');
          assert.equal(parsed.channel_name, 'private-chat.99');
          assert.equal(parsed.socket_id, '123.456');
          res.writeHead(200, { 'Content-Type': 'application/json' });
          res.end(JSON.stringify({ auth: 'edulink-local:mockhmac' }));
        });
        return;
      }
      res.writeHead(404);
      res.end();
    });

    const wss = new WebSocketServer({ noServer: true });
    httpServer.on('upgrade', (req, socket, head) => {
      wss.handleUpgrade(req, socket, head, (ws) => {
        wss.emit('connection', ws, req);
      });
    });

    wss.on('connection', (ws) => {
      ws.send(
        JSON.stringify({
          event: 'pusher:connection_established',
          data: JSON.stringify({ socket_id: '123.456', activity_timeout: 30 }),
        })
      );

      ws.on('message', (raw) => {
        const msg = JSON.parse(raw.toString());
        if (msg.event === 'pusher:subscribe') {
          assert.equal(msg.data.channel, 'private-chat.99');
          assert.equal(msg.data.auth, 'edulink-local:mockhmac');
          ws.send(
            JSON.stringify({
              event: 'pusher_internal:subscription_succeeded',
              channel: 'private-chat.99',
              data: '{}',
            })
          );
          setTimeout(() => {
            ws.send(
              JSON.stringify({
                event: 'message.sent',
                channel: 'private-chat.99',
                data: JSON.stringify({ id: 1, content: 'hello-reverb' }),
              })
            );
          }, 50);
        }
      });
    });

    await new Promise((r) => httpServer.listen(0, '127.0.0.1', r));
    try {
      const { port } = httpServer.address();
      const conn = await connectReverb('tok-ws-1', 'private-chat.99', {
        wsUrl: `ws://127.0.0.1:${port}/app/edulink-local?protocol=7`,
        apiUrl: `http://127.0.0.1:${port}/api`,
        timeoutMs: 3000,
      });
      assert.equal(conn.socketId, '123.456');
      const evt = await conn.waitForEvent('message.sent', 3000);
      assert.equal(evt.parsedData.content, 'hello-reverb');
      await conn.close();
    } finally {
      wss.close();
      await new Promise((r) => httpServer.close(r));
    }
  });

  it('fixture_admin & cleanup seed e2e user with BCRYPT/Sanctum token and cascade-delete without touching users 1-3', () => {
    const dbPath = path.join(TEMP_DIR, 'mock.sqlite');
    const initPhp = `
      $pdo = new PDO('sqlite:' . getenv('DB_PATH'));
      $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
      $pdo->exec('PRAGMA foreign_keys = ON;');
      $pdo->exec('CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT UNIQUE);');
      $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, role_id INTEGER, first_name TEXT, last_name TEXT, email TEXT UNIQUE, password TEXT, email_verified_at TEXT, is_active INTEGER DEFAULT 1, created_at TEXT, updated_at TEXT);');
      $pdo->exec('CREATE TABLE user_settings (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER UNIQUE, created_at TEXT, updated_at TEXT, FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE);');
      $pdo->exec('CREATE TABLE personal_access_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, tokenable_type TEXT, tokenable_id INTEGER, name TEXT, token TEXT, abilities TEXT, created_at TEXT, updated_at TEXT);');
      $pdo->exec('CREATE TABLE classes (id INTEGER PRIMARY KEY AUTOINCREMENT, teacher_id INTEGER, title TEXT, FOREIGN KEY(teacher_id) REFERENCES users(id) ON DELETE CASCADE);');
      $pdo->exec("INSERT INTO roles (id, name) VALUES (2, 'student'), (3, 'teacher'), (5, 'super_admin');");
      $pdo->exec("INSERT INTO users (id, role_id, first_name, last_name, email, password) VALUES (1, 3, 'U1', 'T', 'u1@real.test', 'x'), (2, 2, 'U2', 'S', 'u2@real.test', 'x'), (3, 2, 'U3', 'S', 'u3@real.test', 'x');");
    `;
    execFileSync('php', ['-r', initPhp], { env: { ...process.env, DB_PATH: dbPath } });

    assert.throws(
      () => fixtureAdmin.seedE2EUser({ email: 'real.user@gmail.com', dbPath }),
      /Refusing DB fixture mutation/
    );

    const seeded = fixtureAdmin.seedE2EUser({
      email: 'e2e.mock.1@edulink.test',
      password: 'Password123!',
      roleName: 'teacher',
      issueToken: true,
      dbPath,
    });
    assert.ok(seeded.id > 3);
    assert.match(seeded.token, /^\d+\|[0-9a-f]{40}$/);

    const addChildPhp = `
      $pdo = new PDO('sqlite:' . getenv('DB_PATH'));
      $pdo->exec("INSERT INTO classes (teacher_id, title) VALUES (" . intval(getenv('UID')) . ", 'Mock Class');");
    `;
    execFileSync('php', ['-r', addChildPhp], {
      env: { ...process.env, DB_PATH: dbPath, UID: String(seeded.id) },
    });

    const purged = cleanup.purgeE2EUsersFromDb(dbPath);
    assert.equal(purged.deleted_users, 1);
    assert.equal(purged.deleted_tokens, 1);

    const verifyPhp = `
      $pdo = new PDO('sqlite:' . getenv('DB_PATH'));
      $users = $pdo->query('SELECT id FROM users ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
      $classes = $pdo->query('SELECT COUNT(*) FROM classes')->fetchColumn();
      echo json_encode(['users' => $users, 'classes' => (int)$classes]);
    `;
    const check = JSON.parse(
      execFileSync('php', ['-r', verifyPhp], {
        env: { ...process.env, DB_PATH: dbPath },
        encoding: 'utf8',
      })
    );
    assert.deepEqual(check.users.map(Number), [1, 2, 3]);
    assert.equal(check.classes, 0);
  });

  it('browser_helper activates flt-semantics-placeholder, intercepts assets/.env, injects token, and captures errors', async () => {
    const server = http.createServer((req, res) => {
      if (req.url === '/' || req.url.startsWith('/?')) {
        res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
        res.end(`<!DOCTYPE html>
<html><body>
  <flt-semantics-placeholder aria-label="Enable accessibility" style="display:block;width:20px;height:20px;"></flt-semantics-placeholder>
  <div id="mount"></div>
  <script>
    document.querySelector('flt-semantics-placeholder').addEventListener('click', async () => {
      const btn = document.createElement('button');
      btn.setAttribute('role', 'button');
      btn.textContent = 'Log in';
      document.getElementById('mount').appendChild(btn);
      const envRes = await fetch('/assets/.env');
      window.__envText = await envRes.text();
    });
    window.__triggerErr = () => {
      console.error('E2E synthetic console error');
      fetch('/boom');
    };
  </script>
</body></html>`);
        return;
      }
      if (req.url === '/boom') {
        res.writeHead(500);
        res.end('fail');
        return;
      }
      res.writeHead(404);
      res.end();
    });

    await new Promise((r) => server.listen(0, '127.0.0.1', r));
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    try {
      const { port } = server.address();
      const context = await browser.newContext({ serviceWorkers: 'block' });
      const page = await context.newPage();

      const app = await openFlutterApp(page, {
        webUrl: `http://127.0.0.1:${port}/`,
        token: 'mock-sanctum-token',
        apiBaseUrlOverride: `http://127.0.0.1:${port}/api`,
      });

      await app.activateSemantics(5000);
      await page.getByRole('button', { name: 'Log in' }).waitFor({ state: 'visible', timeout: 5000 });

      const envText = await page.evaluate(() => window.__envText);
      assert.match(envText, new RegExp(`API_BASE_URL=http://127\\.0\\.0\\.1:${port}/api`));

      const storedToken = await page.evaluate(() => window.localStorage.getItem('flutter.edulink_auth_token'));
      assert.equal(JSON.parse(storedToken), 'mock-sanctum-token');

      await page.evaluate(() => window.__triggerErr());
      await page.waitForTimeout(200);

      assert.ok(app.errors.some((e) => e.message.includes('E2E synthetic console error')));
      assert.ok(app.networkFailures.some((f) => f.status === 500 && f.url.endsWith('/boom')));
    } finally {
      await browser.close();
      await new Promise((r) => server.close(r));
    }
  });
});
