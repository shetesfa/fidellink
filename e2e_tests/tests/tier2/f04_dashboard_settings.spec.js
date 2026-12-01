const { test, expect } = require('@playwright/test');
const config = require('../../helpers/config');
const { createApiClient, getSharedUsers } = require('../../helpers/api_client');
const { openFlutterApp } = require('../../helpers/browser_helper');

test.describe('F04 Tier 2 — Dashboard, Settings & Web UI Boundary / Negative Cases', () => {
  test('T2-F04-01: GET /api/dashboard without auth returns 401', async () => {
    const anon = createApiClient();
    const res = await anon.get('/dashboard');
    expect(res.status).toBe(401);
    expect(res.data?.message).toBe('Unauthenticated.');
  });

  test('T2-F04-02: PUT /api/settings rejects unsupported language codes', async () => {
    const state = getSharedUsers();
    const studentApi = createApiClient(state.student.token);

    for (const badLang of ['xx', 'es']) {
      const res = await studentApi.put('/settings', { language: badLang });
      expect(res.status).toBe(422);
      expect(res.data?.errors?.language).toBeTruthy();
    }
  });

  test('T2-F04-03: PUT /api/settings rejects non-boolean dark_mode, invalid font_size, and invalid allow_messages_from', async () => {
    const state = getSharedUsers();
    const studentApi = createApiClient(state.student.token);

    const res = await studentApi.put('/settings', {
      dark_mode: 'maybe',
      font_size: 'huge',
      allow_messages_from: 'strangers',
    });
    expect(res.status).toBe(422);
    expect(res.data?.errors?.dark_mode).toBeTruthy();
    expect(res.data?.errors?.font_size).toBeTruthy();
    expect(res.data?.errors?.allow_messages_from).toBeTruthy();
  });

  test('T2-F04-04: PUT /api/settings rejects theme exceeding 20 characters', async () => {
    const state = getSharedUsers();
    const studentApi = createApiClient(state.student.token);

    const res = await studentApi.put('/settings', {
      theme: 'a'.repeat(21),
    });
    expect(res.status).toBe(422);
    expect(res.data?.errors?.theme).toBeTruthy();
  });

  test('T2-F04-05: POST /api/auth/profile rejects future date_of_birth and invalid gender', async () => {
    const state = getSharedUsers();
    const studentApi = createApiClient(state.student.token);

    const res = await studentApi.post('/auth/profile', {
      date_of_birth: '2099-01-01',
      gender: 'invalid',
    });
    expect(res.status).toBe(422);
    expect(res.data?.errors?.date_of_birth).toBeTruthy();
    expect(res.data?.errors?.gender).toBeTruthy();
  });

  test('T2-F04-06: Flutter Web LoginScreen client-side validation prevents invalid submit cleanly', async ({ page }) => {
    const app = await openFlutterApp(page, { apiBaseUrlOverride: config.API_URL });
    await app.activateSemantics();

    const emailField = page.getByLabel('Email').first();
    await emailField.waitFor({ state: 'visible', timeout: 15000 });
    await emailField.fill('not-an-email');

    await page.getByRole('button', { name: 'Log in' }).first().click();
    await page.waitForTimeout(400);

    await expect(page.getByText('Enter a valid email').first()).toBeVisible({ timeout: 10000 });
    await expect(page.getByText('Enter your password').first()).toBeVisible({ timeout: 10000 });

    expect(app.errors).toEqual([]);
    expect(app.networkFailures).toEqual([]);
  });
});
