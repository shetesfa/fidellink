const { test, expect } = require('@playwright/test');
const config = require('../../helpers/config');
const { createApiClient, getSharedUsers } = require('../../helpers/api_client');
const { connectRawWs } = require('../../helpers/ws_client');

test.describe('F01 Tier 2 — Ports & Services Boundary / Negative Cases', () => {
  test('T2-F01-01: Reverb WS rejects invalid app key with pusher:error 4001', async () => {
    const badWsUrl = `ws://${config.REVERB_HOST}:${config.REVERB_PORT}/app/invalid-app-key-000?protocol=7&client=edulink_e2e&version=1.0&flash=false`;
    const conn = await connectRawWs(badWsUrl, config.TIMEOUTS.ws);
    try {
      const errMsg = await conn.waitForMessage(
        (m) => m.event === 'pusher:error',
        config.TIMEOUTS.ws
      );
      const data = errMsg.parsedData || JSON.parse(errMsg.data);
      expect(data.code).toBe(4001);
      expect(String(data.message || '')).toContain('Application does not exist');
    } finally {
      await conn.close();
    }
  });

  test('T2-F01-02: Non-WS plain HTTP GET on Reverb port 8080 fails cleanly without crashing Reverb', async () => {
    const httpReverbUrl = `http://${config.REVERB_HOST}:${config.REVERB_PORT}/app/${config.REVERB_APP_KEY}`;
    const res = await fetch(httpReverbUrl, { signal: AbortSignal.timeout(config.TIMEOUTS.api) });
    expect([400, 426, 500]).toContain(res.status);

    // Confirm Reverb still accepts valid WS connections afterward
    const conn = await connectRawWs(config.WS_URL, config.TIMEOUTS.ws);
    try {
      const established = await conn.waitForMessage((m) => m.event === 'pusher:connection_established');
      expect(established.event).toBe('pusher:connection_established');
    } finally {
      await conn.close();
    }
  });

  test('T2-F01-03: Unknown Web asset on port 3000 returns 404', async () => {
    const client = createApiClient(null, { baseUrl: config.WEB_URL });
    const res = await client.get(`/nonexistent_e2e_asset_${config.RUN_ID}.js`);
    expect(res.status).toBe(404);
  });

  test('T2-F01-04: CORS preflight with arbitrary Origin returns 204 without 500', async () => {
    const anon = createApiClient();
    const res = await anon.options('/auth/login', {
      headers: {
        Origin: 'http://example.com',
        'Access-Control-Request-Method': 'POST',
        'Access-Control-Request-Headers': 'Content-Type,Authorization',
      },
    });
    expect(res.status).toBe(204);
    expect(res.headers.get('access-control-allow-origin')).toBe('*');
  });

  test('T2-F01-05: Invalid HTTP method DELETE on /api returns 405 JSON', async () => {
    const anon = createApiClient();
    const res = await anon.delete('');
    expect(res.status).toBe(405);
    expect(res.headers.get('content-type') || '').toContain('application/json');
    expect(String(res.data?.message || '')).toContain('DELETE method is not supported');
  });

  test('T2-F01-06: WS private channel subscription with forged auth signature is rejected', async () => {
    const state = getSharedUsers();
    const conn = await connectRawWs(config.WS_URL, config.TIMEOUTS.ws);
    try {
      await conn.waitForMessage((m) => m.event === 'pusher:connection_established');
      conn.send({
        event: 'pusher:subscribe',
        data: {
          channel: `private-chat.${state.student.id}`,
          auth: `${config.REVERB_APP_KEY}:0000000000000000000000000000000000000000000000000000000000000000`,
        },
      });
      const reply = await conn.waitForMessage(
        (m) =>
          m.event === 'pusher:error' ||
          m.event === 'pusher:subscription_error' ||
          m.event === 'pusher_internal:subscription_succeeded',
        5000
      );
      expect(reply.event).not.toBe('pusher_internal:subscription_succeeded');
    } finally {
      await conn.close();
    }
  });
});
