const fs = require('fs');
const config = require('./config');

function escapeRegExp(str) {
  return str.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

function getLogByteOffset(logPath = config.LARAVEL_LOG_PATH) {
  if (!fs.existsSync(logPath)) {
    return 0;
  }
  return fs.statSync(logPath).size;
}

function readBackendEnv(envPath = config.BACKEND_ENV_PATH) {
  const result = {};
  if (!fs.existsSync(envPath)) {
    return result;
  }
  const lines = fs.readFileSync(envPath, 'utf8').split(/\r?\n/);
  for (const line of lines) {
    const trimmed = line.trim();
    if (!trimmed || trimmed.startsWith('#')) continue;
    const eqIdx = trimmed.indexOf('=');
    if (eqIdx > 0) {
      const key = trimmed.slice(0, eqIdx).trim();
      const val = trimmed.slice(eqIdx + 1).trim().replace(/^['"]|['"]$/g, '');
      result[key] = val;
    }
  }
  return result;
}

function parseOtpFromSlice(text, email) {
  const escaped = escapeRegExp(email);
  const directRegex = new RegExp(
    `(?:OTP generated for|Resent OTP for|Email send failed for)\\s+${escaped}(?:,\\s+OTP is)?:\\s+(\\d{6})`,
    'gi'
  );
  const mailLogRegex = new RegExp(
    `To:\\s*<?${escaped}>?[\\s\\S]{0,1200}?Your code:\\s*(\\d{6})`,
    'gi'
  );

  let latest = null;
  let match;
  while ((match = directRegex.exec(text)) !== null) {
    latest = match[1];
  }
  if (latest) return latest;

  while ((match = mailLogRegex.exec(text)) !== null) {
    latest = match[1];
  }
  return latest;
}

async function extractOtpForEmail(
  email,
  fromOffset = 0,
  timeoutMs = config.TIMEOUTS.otp,
  logPath = config.LARAVEL_LOG_PATH,
  envPath = config.BACKEND_ENV_PATH
) {
  const deadline = Date.now() + timeoutMs;

  while (Date.now() <= deadline) {
    if (fs.existsSync(logPath)) {
      const stat = fs.statSync(logPath);
      const start = stat.size < fromOffset ? 0 : fromOffset;
      if (stat.size > start) {
        const len = stat.size - start;
        const fd = fs.openSync(logPath, 'r');
        try {
          const buf = Buffer.alloc(len);
          fs.readSync(fd, buf, 0, len, start);
          const slice = buf.toString('utf8');
          const otp = parseOtpFromSlice(slice, email);
          if (otp) {
            return otp;
          }
        } finally {
          fs.closeSync(fd);
        }
      }
    }
    await new Promise((r) => setTimeout(r, 150));
  }

  const envVars = readBackendEnv(envPath);
  const logLevel = (envVars.LOG_LEVEL || '').toLowerCase();
  if (['error', 'critical', 'alert', 'emergency'].includes(logLevel)) {
    throw new Error(
      `Timed out after ${timeoutMs}ms waiting for OTP in ${logPath} for ${email}. ` +
        `Diagnostic: ${envPath} has LOG_LEVEL=${logLevel}, which suppresses \\Log::info()/warning() OTP entries.`
    );
  }

  throw new Error(
    `Timed out after ${timeoutMs}ms waiting for OTP in ${logPath} for ${email} (offset=${fromOffset}).`
  );
}

module.exports = {
  getLogByteOffset,
  extractOtpForEmail,
  parseOtpFromSlice,
  readBackendEnv,
};
