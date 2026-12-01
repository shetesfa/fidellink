const { test, expect } = require('@playwright/test');
const config = require('../../helpers/config');
const { createApiClient, getSharedUsers } = require('../../helpers/api_client');

test.describe('F02 Tier 1 — Backend Health & Route Integrity', () => {
  test('T1-F02-01: GET /api returns expected JSON health contract', async () => {
    const anon = createApiClient();
    const res = await anon.get('');
    expect(res.status).toBe(200);
    expect(res.headers.get('content-type') || '').toContain('application/json');
    expect(res.data).toEqual({
      status: 'ok',
      message: 'EduLink API is running',
      version: '1.0.0',
    });
  });

  test('T1-F02-02: GET /up Laravel framework health endpoint responds 200 HTML', async () => {
    const rootClient = createApiClient(null, { baseUrl: config.BASE_URL });
    const res = await rootClient.get('/up', {
      headers: { Accept: 'text/html' },
    });
    expect(res.status).toBe(200);
    expect(res.headers.get('content-type') || '').toContain('text/html');
  });

  test('T1-F02-03: GET / Laravel web root returns running status JSON', async () => {
    const rootClient = createApiClient(null, { baseUrl: config.BASE_URL });
    const res = await rootClient.get('/');
    expect(res.status).toBe(200);
    expect(res.data).toMatchObject({
      app: 'EduLink API',
      status: 'running',
    });
  });

  test('T1-F02-04: Public textbook status route is reachable and returns JSON', async () => {
    const anon = createApiClient();
    const res = await anon.get('/ai/textbook/status');
    expect(res.status).toBe(200);
    expect(res.headers.get('content-type') || '').toContain('application/json');
    expect(res.data).toBeTruthy();
  });

  test('T1-F02-05: Public grade-packs index route is reachable and returns JSON', async () => {
    const anon = createApiClient();
    const res = await anon.get('/grade-packs');
    expect(res.status).toBe(200);
    expect(res.headers.get('content-type') || '').toContain('application/json');
    expect(res.data).toBeTruthy();
  });

  test('T1-F02-06: Protected routes enforce JSON auth consistently (/dashboard and /ai/ask)', async () => {
    const state = getSharedUsers();
    const studentApi = createApiClient(state.student.token);

    const dashRes = await studentApi.get('/dashboard');
    expect(dashRes.status).toBe(200);
    expect(dashRes.data?.success).toBe(true);
    expect(dashRes.data?.data?.role).toBe('student');

    const aiRes = await studentApi.post('/ai/ask', { prompt: 'Reply with OK' });
    expect(aiRes.status).toBeLessThan(500);
    expect(aiRes.headers.get('content-type') || '').toContain('application/json');
    expect(aiRes.data).toBeTruthy();
  });
});
