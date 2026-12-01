const fs = require('fs');
const config = require('./config');
const fixtureAdmin = require('./fixture_admin');
const otpReader = require('./otp_reader');

let uniqueCounter = 0;

function uniqueName(prefix = 'e2e') {
  uniqueCounter += 1;
  return `${prefix}_${config.RUN_ID}_${Date.now()}_${uniqueCounter}`;
}

function getSharedUsers(stateFile = config.STATE_FILE) {
  if (!fs.existsSync(stateFile)) {
    throw new Error(`Shared E2E state file not found: ${stateFile}`);
  }
  return JSON.parse(fs.readFileSync(stateFile, 'utf8'));
}

function parseRetryAfterMs(headers) {
  const raw = headers.get('retry-after');
  if (!raw) return 12000;
  const seconds = Number(raw);
  if (!Number.isNaN(seconds) && seconds > 0) {
    return Math.min(seconds * 1000 + 250, 65000);
  }
  const targetDate = Date.parse(raw);
  if (!Number.isNaN(targetDate)) {
    return Math.min(Math.max(targetDate - Date.now() + 250, 1000), 65000);
  }
  return 12000;
}

function createApiClient(token = null, clientOptions = {}) {
  const baseUrl = (clientOptions.baseUrl || config.API_URL).replace(/\/+$/, '');
  const defaultTimeoutMs = clientOptions.timeoutMs || config.TIMEOUTS.api;

  async function request(method, endpoint, options = {}) {
    const isAbsolute = /^https?:\/\//i.test(endpoint);
    const url = isAbsolute
      ? endpoint
      : `${baseUrl}${endpoint.startsWith('/') ? '' : '/'}${endpoint}`;

    const retryOn429 = options.retryOn429 !== false;
    const maxRetries429 = options.maxRetries429 ?? 2;
    const timeoutMs = options.timeoutMs || defaultTimeoutMs;
    const redirect = options.redirect || 'follow';

    let attempt = 0;
    while (true) {
      const headers = {
        Accept: 'application/json',
        ...(options.headers || {}),
      };
      if (token && !headers.Authorization && !headers.authorization) {
        headers.Authorization = `Bearer ${token}`;
      }

      let body = options.body;
      if (body !== undefined && body !== null && !(body instanceof FormData) && typeof body !== 'string' && !Buffer.isBuffer(body)) {
        if (!headers['Content-Type'] && !headers['content-type']) {
          headers['Content-Type'] = 'application/json';
        }
        body = JSON.stringify(body);
      }

      const controller = new AbortController();
      const timer = setTimeout(() => controller.abort(), timeoutMs);

      let res;
      try {
        res = await fetch(url, {
          method,
          headers,
          body: method === 'GET' || method === 'HEAD' ? undefined : body,
          redirect,
          signal: controller.signal,
        });
      } finally {
        clearTimeout(timer);
      }

      if (res.status === 429 && retryOn429 && attempt < maxRetries429) {
        attempt += 1;
        const waitMs = parseRetryAfterMs(res.headers);
        await new Promise((r) => setTimeout(r, waitMs));
        continue;
      }

      const text = await res.text();
      let data = null;
      const contentType = res.headers.get('content-type') || '';
      if (text && (contentType.includes('application/json') || text.trim().startsWith('{') || text.trim().startsWith('['))) {
        try {
          data = JSON.parse(text);
        } catch (_) {
          data = null;
        }
      }

      return {
        status: res.status,
        ok: res.ok,
        headers: res.headers,
        data,
        text,
        url: res.url,
      };
    }
  }

  return {
    baseUrl,
    token,
    request,
    get: (endpoint, opts) => request('GET', endpoint, opts),
    post: (endpoint, body, opts = {}) => request('POST', endpoint, { ...opts, body }),
    put: (endpoint, body, opts = {}) => request('PUT', endpoint, { ...opts, body }),
    patch: (endpoint, body, opts = {}) => request('PATCH', endpoint, { ...opts, body }),
    delete: (endpoint, opts) => request('DELETE', endpoint, opts),
    options: (endpoint, opts) => request('OPTIONS', endpoint, opts),
  };
}

/**
 * Creates an isolated e2e.*@edulink.test user.
 * By default uses fixture_admin (SQLite + Sanctum/login) to avoid exhausting throttle:6,1.
 * Pass { viaApi: true } to execute full POST /auth/register + OTP log verification flow.
 */
async function createTestUser(role = 'student', options = {}) {
  const tag = uniqueName(role);
  const email = options.email || `e2e.${tag}@edulink.test`;
  const password = options.password || 'Password123!';
  const firstName = options.firstName || 'E2E';
  const lastName = options.lastName || role.charAt(0).toUpperCase() + role.slice(1);
  const apiUrl = options.apiUrl || config.API_URL;
  const anon = createApiClient(null, { baseUrl: apiUrl });

  if (options.viaApi) {
    const offset = otpReader.getLogByteOffset(options.logPath);
    const regRes = await anon.post('/auth/register', {
      first_name: firstName,
      last_name: lastName,
      email,
      password,
      password_confirmation: password,
    });
    if (regRes.status !== 201) {
      throw new Error(`createTestUser viaApi register failed (${regRes.status}): ${regRes.text}`);
    }
    const otp = await otpReader.extractOtpForEmail(email, offset, options.otpTimeoutMs, options.logPath, options.envPath);
    const verRes = await anon.post('/auth/verify-email', { email, otp });
    if (verRes.status !== 200 || !verRes.data?.data?.token) {
      throw new Error(`createTestUser viaApi verify-email failed (${verRes.status}): ${verRes.text}`);
    }
    let user = verRes.data.data.user;
    const token = verRes.data.data.token;
    if (role === 'teacher') {
      const authClient = createApiClient(token, { baseUrl: apiUrl });
      const roleRes = await authClient.post('/auth/update-role', { role: 'teacher' });
      if (roleRes.status !== 200) {
        throw new Error(`createTestUser update-role failed (${roleRes.status}): ${roleRes.text}`);
      }
      user = roleRes.data.data.user;
    }
    return { id: user.id, email, password, role, token, user };
  }

  const seeded = fixtureAdmin.seedE2EUser({
    firstName,
    lastName,
    email,
    password,
    roleName: role,
    verified: options.verified !== false,
    isActive: options.isActive !== false,
    issueToken: Boolean(options.issueDbToken),
    dbPath: options.dbPath || config.SQLITE_PATH,
  });

  if (seeded.token) {
    return {
      id: seeded.id,
      email,
      password,
      role,
      token: seeded.token,
      user: seeded,
    };
  }

  const loginRes = await anon.post('/auth/login', { email, password });
  if (loginRes.status !== 200 || !loginRes.data?.data?.token) {
    // Fallback to DB token if API login is offline or restricted
    const withToken = fixtureAdmin.seedE2EUser({
      firstName,
      lastName,
      email,
      password,
      roleName: role,
      verified: options.verified !== false,
      isActive: options.isActive !== false,
      issueToken: true,
      dbPath: options.dbPath || config.SQLITE_PATH,
    });
    return {
      id: withToken.id,
      email,
      password,
      role,
      token: withToken.token,
      user: withToken,
      loginStatus: loginRes.status,
    };
  }

  return {
    id: loginRes.data.data.user.id,
    email,
    password,
    role,
    token: loginRes.data.data.token,
    user: loginRes.data.data.user,
  };
}

module.exports = {
  createApiClient,
  getSharedUsers,
  createTestUser,
  uniqueName,
};
