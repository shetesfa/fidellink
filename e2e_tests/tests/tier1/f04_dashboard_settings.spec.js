const { test, expect } = require('@playwright/test');
const config = require('../../helpers/config');
const { createApiClient, getSharedUsers } = require('../../helpers/api_client');
const { openFlutterApp } = require('../../helpers/browser_helper');

test.describe('F04 Tier 1 — Role-Based Dashboard, Settings & Flutter Web UI Shell', () => {
  test('T1-F04-01: Student role-based dashboard returns expected structure', async () => {
    const state = getSharedUsers();
    const studentApi = createApiClient(state.student.token);

    const res = await studentApi.get('/dashboard');
    expect(res.status).toBe(200);
    expect(res.data?.success).toBe(true);
    const data = res.data.data;
    expect(data.role).toBe('student');
    expect(data.stats).toMatchObject({
      classes: expect.any(Number),
      lessons: expect.any(Number),
      assignments: expect.any(Number),
      avg_quiz: expect.any(Number),
    });
    expect(Array.isArray(data.classes)).toBe(true);
    expect(Array.isArray(data.upcoming_assignments)).toBe(true);
    expect(Array.isArray(data.recent_lessons)).toBe(true);
  });

  test('T1-F04-02: Teacher role-based dashboard returns expected structure', async () => {
    const state = getSharedUsers();
    const teacherApi = createApiClient(state.teacher.token);

    const res = await teacherApi.get('/dashboard');
    expect(res.status).toBe(200);
    expect(res.data?.success).toBe(true);
    const data = res.data.data;
    expect(data.role).toBe('teacher');
    expect(data.stats).toMatchObject({
      total_classes: expect.any(Number),
      total_students: expect.any(Number),
      pending_grades: expect.any(Number),
      avg_quiz: expect.any(Number),
    });
  });

  test('T1-F04-03: Admin role-based dashboard returns expected structure', async () => {
    const state = getSharedUsers();
    const adminApi = createApiClient(state.admin.token);

    const res = await adminApi.get('/dashboard');
    expect(res.status).toBe(200);
    expect(res.data?.success).toBe(true);
    const data = res.data.data;
    expect(data.role).toBe('admin');
    expect(typeof data.total_users).toBe('number');
    expect(data.users_by_role).toBeTruthy();
    expect(typeof data.total_classes).toBe('number');
    expect(typeof data.active_classes).toBe('number');
    expect(typeof data.new_users_last_7_days).toBe('number');
  });

  test('T1-F04-04: PUT /api/settings updates dark_mode and all 7 supported languages with persistence', async () => {
    const state = getSharedUsers();
    const studentApi = createApiClient(state.student.token);
    const languages = ['en', 'am', 'om', 'ti', 'so', 'ar', 'fr'];

    for (let i = 0; i < languages.length; i += 1) {
      const lang = languages[i];
      const darkMode = i % 2 === 1;
      const putRes = await studentApi.put('/settings', {
        language: lang,
        dark_mode: darkMode,
      });
      expect(putRes.status).toBe(200);
      expect(putRes.data?.success).toBe(true);
      expect(putRes.data?.data?.settings?.language).toBe(lang);
      expect(Boolean(putRes.data?.data?.settings?.dark_mode)).toBe(darkMode);
    }

    const meRes = await studentApi.get('/auth/me');
    expect(meRes.status).toBe(200);
    expect(meRes.data?.data?.user?.settings?.language).toBe('fr');

    // Restore default English + light mode for downstream UI tests
    await studentApi.put('/settings', { language: 'en', dark_mode: false });
  });

  test('T1-F04-05: Flutter Web LoginScreen loads accessible semantics and toggles EN to Amharic', async ({ page }) => {
    const app = await openFlutterApp(page, { apiBaseUrlOverride: config.API_URL });
    await app.activateSemantics();

    await expect(page.getByText('Log in', { exact: true }).first()).toBeVisible({ timeout: 15000 });
    await expect(page.getByText('Email', { exact: false }).first()).toBeVisible();
    await expect(page.getByText('Password', { exact: false }).first()).toBeVisible();

    await page.getByRole('button', { name: 'EN' }).first().click();
    await page.waitForTimeout(400);

    await expect(page.getByText('ግባ', { exact: true }).first()).toBeVisible({ timeout: 10000 });
    await expect(page.getByText('ኢሜይል', { exact: false }).first()).toBeVisible();
    await expect(page.getByText('የይለፍ ቃል', { exact: false }).first()).toBeVisible();

    expect(app.errors).toEqual([]);
    expect(app.networkFailures).toEqual([]);
  });

  test('T1-F04-06: Authenticated Flutter Web Dashboard and Settings UI shell render cleanly', async ({ page }) => {
    const state = getSharedUsers();
    const app = await openFlutterApp(page, {
      token: state.student.token,
      user: state.student,
      apiBaseUrlOverride: config.API_URL,
    });
    await app.activateSemantics();

    await expect(
      page.getByText(/Good (morning|afternoon|evening)/i).first()
    ).toBeVisible({ timeout: 20000 });
    await expect(page.getByText('Classes Joined').first()).toBeVisible({ timeout: 10000 });

    await page.getByText('Settings', { exact: true }).first().click();
    await page.waitForTimeout(500);

    await expect(page.getByText('Settings & Profile').first()).toBeVisible({ timeout: 10000 });
    await expect(page.getByText('Dark Mode').first()).toBeVisible();
    await expect(page.getByText('Log Out').first()).toBeVisible();

    expect(app.errors).toEqual([]);
    expect(app.networkFailures).toEqual([]);
  });
});
