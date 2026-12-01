const { test, expect } = require('@playwright/test');
const config = require('../../helpers/config');
const { createApiClient, getSharedUsers } = require('../../helpers/api_client');
const { connectRawWs, connectReverb } = require('../../helpers/ws_client');

test.describe('F01 Tier 1 — Live Ports & Services (3000, 8000, 8080)', () => {
  test('T1-F01-01: Port 3000 Flutter Web HTML loads', async () => {
    const client = createApiClient(null, { baseUrl: config.WEB_URL });
    const res = await client.get('/');
    expect(res.status).toBe(200);
    expect(res.headers.get('content-type') || '').toContain('text/html');
    expect(res.text).toContain('edulink_app');
    expect(res.text).toContain('flutter_bootstrap.js');
  });

  test('T1-F01-02: Flutter Web core JS and PWA assets are served', async () => {
    const client = createApiClient(null, { baseUrl: config.WEB_URL });

    const bootstrap = await client.get('/flutter_bootstrap.js');
    expect(bootstrap.status).toBe(200);
    expect(bootstrap.text).toContain('canvaskit');
    expect(bootstrap.text).toContain('main.dart.js');

    const manifest = await client.get('/manifest.json');
    expect(manifest.status).toBe(200);
    expect(manifest.data).toBeTruthy();
    expect(manifest.data.name).toBe('edulink_app');

    const mainJsRes = await fetch(`${config.WEB_URL}/main.dart.js`, { method: 'HEAD' });
    expect(mainJsRes.status).toBe(200);
  });

  test('T1-F01-03: Port 8000 Laravel API root responds with JSON health', async () => {
    const client = createApiClient(null, { baseUrl: config.API_URL });
    const res = await client.get('');
    expect(res.status).toBe(200);
    expect(res.headers.get('content-type') || '').toContain('application/json');
    expect(res.data).toMatchObject({
      status: 'ok',
      version: '1.0.0',
    });
  });

  test('T1-F01-04: Port 8080 Reverb WS completes Pusher v7 handshake', async () => {
    const conn = await connectRawWs(config.WS_URL, config.TIMEOUTS.ws);
    try {
      const established = await conn.waitForMessage(
        (m) => m.event === 'pusher:connection_established',
        config.TIMEOUTS.ws
      );
      const payload = established.parsedData || JSON.parse(established.data);
      expect(typeof payload.socket_id).toBe('string');
      expect(payload.socket_id.length).toBeGreaterThan(0);
      expect(payload.activity_timeout).toBe(30);
    } finally {
      await conn.close();
    }
  });

  test('T1-F01-05: CORS headers are present on /api/* for Web origin', async () => {
    const state = getSharedUsers();
    const anon = createApiClient();
    const preflight = await anon.options('/auth/login', {
      headers: {
        Origin: config.WEB_URL,
        'Access-Control-Request-Method': 'POST',
        'Access-Control-Request-Headers': 'Content-Type,Authorization',
      },
    });
    expect(preflight.status).toBe(204);
    expect(preflight.headers.get('access-control-allow-origin')).toBe('*');
    expect((preflight.headers.get('access-control-allow-methods') || '').toUpperCase()).toContain('POST');

    const studentApi = createApiClient(state.student.token);
    const meRes = await studentApi.get('/auth/me', {
      headers: { Origin: config.WEB_URL },
    });
    expect(meRes.status).toBe(200);
    expect(meRes.headers.get('access-control-allow-origin')).toBe('*');
  });

  test('T1-F01-06: WS_URL app key matches REVERB_APP_KEY and /api/broadcasting/auth authorizes shared student', async () => {
    const state = getSharedUsers();
    expect(config.WS_URL).toContain(`/app/${config.REVERB_APP_KEY}`);

    const channel = `private-chat.${state.student.id}`;
    const conn = await connectReverb(state.student.token, channel, {
      wsUrl: config.WS_URL,
      apiUrl: config.API_URL,
    });
    try {
      expect(conn.socketId).toBeTruthy();

      const studentApi = createApiClient(state.student.token);
      const authRes = await studentApi.post('/broadcasting/auth', {
        channel_name: channel,
        socket_id: conn.socketId,
      });
      expect(authRes.status).toBe(200);
      expect(authRes.data.auth).toMatch(new RegExp(`^${config.REVERB_APP_KEY}:[0-9a-f]+$`));
    } finally {
      await conn.close();
    }
  });
});
