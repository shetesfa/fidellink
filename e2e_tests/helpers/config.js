const path = require('path');
const fs = require('fs');

const STATE_FILE = process.env.E2E_STATE_FILE
  ? path.resolve(process.env.E2E_STATE_FILE)
  : path.resolve(__dirname, '..', '.e2e_state.json');

function resolveRunId() {
  if (process.env.E2E_RUN_ID) {
    return process.env.E2E_RUN_ID;
  }
  try {
    if (fs.existsSync(STATE_FILE)) {
      const state = JSON.parse(fs.readFileSync(STATE_FILE, 'utf8'));
      if (state && state.runId) {
        return state.runId;
      }
    }
  } catch (_) {
    // Ignore malformed state file during initial startup
  }
  const generated = `r${Date.now().toString(36)}`;
  process.env.E2E_RUN_ID = generated;
  return generated;
}

const WEB_URL = (process.env.E2E_WEB_URL || 'http://10.38.234.116:3000').replace(/\/+$/, '');
const API_URL = (process.env.E2E_API_URL || 'http://10.38.234.116:8000/api').replace(/\/+$/, '');
const BASE_URL = API_URL.replace(/\/api\/?$/, '');
const REVERB_APP_KEY = process.env.E2E_REVERB_APP_KEY || 'edulink-local-2026-4cd7a08f';
const REVERB_HOST = process.env.E2E_REVERB_HOST || '10.38.234.116';
const REVERB_PORT = Number(process.env.E2E_REVERB_PORT || 8080);
const WS_URL =
  process.env.E2E_WS_URL ||
  `ws://${REVERB_HOST}:${REVERB_PORT}/app/${REVERB_APP_KEY}?protocol=7&client=edulink_e2e&version=1.0&flash=false`;

const LARAVEL_LOG_PATH =
  process.env.E2E_LARAVEL_LOG_PATH ||
  path.resolve(__dirname, '..', '..', 'backend', 'storage', 'logs', 'laravel.log');

const SQLITE_PATH =
  process.env.E2E_SQLITE_PATH ||
  path.resolve(__dirname, '..', '..', 'backend', 'database', 'database.sqlite');

const BACKEND_ENV_PATH =
  process.env.E2E_BACKEND_ENV_PATH ||
  path.resolve(__dirname, '..', '..', 'backend', '.env');

const TIMEOUTS = {
  api: 20000,
  ws: 10000,
  otp: 10000,
  browser: 30000,
};

module.exports = {
  WEB_URL,
  API_URL,
  BASE_URL,
  WS_URL,
  REVERB_APP_KEY,
  REVERB_HOST,
  REVERB_PORT,
  get RUN_ID() {
    return resolveRunId();
  },
  STATE_FILE,
  LARAVEL_LOG_PATH,
  SQLITE_PATH,
  BACKEND_ENV_PATH,
  TIMEOUTS,
};
