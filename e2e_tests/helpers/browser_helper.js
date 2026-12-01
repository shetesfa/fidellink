const config = require('./config');

async function openFlutterApp(page, options = {}) {
  const {
    token = null,
    user = null,
    apiBaseUrlOverride = null,
    reverbHostOverride = null,
    reverbPortOverride = null,
    webUrl = config.WEB_URL,
    waitUntil = 'domcontentloaded',
    useQueryToken = false,
  } = options;

  const errors = [];
  const networkFailures = [];

  page.on('pageerror', (err) => {
    errors.push({ type: 'pageerror', message: err.message || String(err) });
  });

  page.on('console', (msg) => {
    if (msg.type() === 'error') {
      errors.push({ type: 'console.error', message: msg.text() });
    }
  });

  page.on('requestfailed', (req) => {
    networkFailures.push({
      type: 'requestfailed',
      url: req.url(),
      method: req.method(),
      failure: req.failure()?.errorText || 'unknown',
    });
  });

  page.on('response', (res) => {
    if (res.status() >= 500) {
      networkFailures.push({
        type: 'http_5xx',
        url: res.url(),
        status: res.status(),
      });
    }
  });

  if (apiBaseUrlOverride) {
    const parsedApi = new URL(apiBaseUrlOverride);
    const reverbHost = reverbHostOverride || parsedApi.hostname;
    const reverbPort = reverbPortOverride || config.REVERB_PORT;
    const envContent = [
      `API_BASE_URL=${apiBaseUrlOverride.replace(/\/+$/, '')}`,
      `REVERB_HOST=${reverbHost}`,
      `REVERB_PORT=${reverbPort}`,
      `REVERB_APP_KEY=${config.REVERB_APP_KEY}`,
      `REVERB_USE_TLS=false`,
    ].join('\n');

    await page.route('**/assets/.env', async (route) => {
      await route.fulfill({
        status: 200,
        contentType: 'text/plain; charset=utf-8',
        body: envContent,
      });
    });
  }

  if (token || apiBaseUrlOverride) {
    await page.addInitScript(
      ({ authToken, authUser, customApi }) => {
        if (authToken) {
          window.localStorage.setItem('flutter.edulink_auth_token', JSON.stringify(authToken));
        }
        if (authUser) {
          window.localStorage.setItem('flutter.edulink_user', JSON.stringify(authUser));
        }
        if (customApi) {
          window.localStorage.setItem('flutter.custom_api_url', JSON.stringify(customApi));
        }
      },
      { authToken: token, authUser: user, customApi: apiBaseUrlOverride }
    );
  }

  let targetUrl = webUrl;
  if (useQueryToken && token) {
    const urlObj = new URL(webUrl);
    urlObj.searchParams.set('token', token);
    if (user) {
      urlObj.searchParams.set('user', typeof user === 'string' ? user : JSON.stringify(user));
    }
    targetUrl = urlObj.toString();
  }

  await page.goto(targetUrl, { waitUntil, timeout: config.TIMEOUTS.browser });

  async function activateSemantics(timeoutMs = 25000) {
    const placeholder = page.locator('flt-semantics-placeholder').first();
    await placeholder.waitFor({ state: 'attached', timeout: timeoutMs });
    try {
      await placeholder.click({ force: true, timeout: 5000 });
    } catch (_) {
      await page.evaluate(() => {
        const el = document.querySelector('flt-semantics-placeholder');
        if (el) el.click();
      });
    }
    await page.waitForTimeout(500);
  }

  return {
    errors,
    networkFailures,
    activateSemantics,
  };
}

module.exports = {
  openFlutterApp,
};
