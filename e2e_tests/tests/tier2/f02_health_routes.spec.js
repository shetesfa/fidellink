const { test, expect } = require('@playwright/test');
const config = require('../../helpers/config');
const { createApiClient, getSharedUsers } = require('../../helpers/api_client');

test.describe('F02 Tier 2 — Route Integrity & JSON Error Structure', () => {
  test('T2-F02-01: Unknown API route returns JSON 404 (not HTML)', async () => {
    const anon = createApiClient();
    const res = await anon.get(`/nonexistent_route_${config.RUN_ID}`);
    expect(res.status).toBe(404);
    expect(res.headers.get('content-type') || '').toContain('application/json');
    expect(typeof res.data?.message).toBe('string');
    expect(res.data.message.length).toBeGreaterThan(0);
  });

  test('T2-F02-02: Unauthenticated protected endpoint returns JSON 401', async () => {
    const anon = createApiClient();
    const res = await anon.get('/auth/me');
    expect(res.status).toBe(401);
    expect(res.headers.get('content-type') || '').toContain('application/json');
    expect(res.data?.message).toBe('Unauthenticated.');
  });

  test('T2-F02-03: Student accessing admin endpoint returns JSON 403', async () => {
    const state = getSharedUsers();
    const studentApi = createApiClient(state.student.token);
    const res = await studentApi.get('/admin/users');
    expect(res.status).toBe(403);
    expect(res.headers.get('content-type') || '').toContain('application/json');
    expect(res.data).toMatchObject({
      success: false,
      message: 'You do not have permission to access this resource.',
    });
  });

  test('T2-F02-04: Invalid Bearer token returns JSON 401', async () => {
    const badClient = createApiClient('999999|invalid_token_e2e_xyz');
    const res = await badClient.get('/dashboard');
    expect(res.status).toBe(401);
    expect(res.headers.get('content-type') || '').toContain('application/json');
    expect(res.data?.message).toBe('Unauthenticated.');
  });

  test('T2-F02-05: Unsupported HTTP method GET on /api/auth/login returns JSON 405', async () => {
    const anon = createApiClient();
    const res = await anon.get('/auth/login');
    expect(res.status).toBe(405);
    expect(res.headers.get('content-type') || '').toContain('application/json');
    expect(String(res.data?.message || '')).toContain('not supported');
  });

  test('T2-F02-06: POST /api/ai/ask without auth returns JSON 401', async () => {
    const anon = createApiClient();
    const res = await anon.post('/ai/ask', { prompt: 'unauthenticated test' });
    expect(res.status).toBe(401);
    expect(res.headers.get('content-type') || '').toContain('application/json');
    expect(res.data?.message).toBe('Unauthenticated.');
  });
});
