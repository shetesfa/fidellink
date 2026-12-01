const { test, expect } = require('@playwright/test');
const { createApiClient, createTestUser, uniqueName } = require('../../helpers/api_client');
const cleanup = require('../../helpers/cleanup');

const createdEmails = [];

test.describe('F03 Tier 2 — Auth, OTP & Password Boundary / Negative Cases', () => {
  test.describe.configure({ mode: 'serial' });

  test.afterAll(() => {
    cleanup.deleteE2EUsersByEmails(createdEmails);
  });

  test('T2-F03-01: Register rejects short password, confirmation mismatch, and duplicate email', async () => {
    test.setTimeout(150000);
    const existing = await createTestUser('student', { issueDbToken: true });
    createdEmails.push(existing.email);

    const anon = createApiClient();
    const shortRes = await anon.post('/auth/register', {
      first_name: 'Bad',
      last_name: 'Pass',
      email: `e2e.${uniqueName('short')}@edulink.test`,
      password: '123',
      password_confirmation: '123',
    });
    expect(shortRes.status).toBe(422);
    expect(shortRes.data?.errors?.password).toBeTruthy();

    const mismatchRes = await anon.post('/auth/register', {
      first_name: 'Bad',
      last_name: 'Confirm',
      email: `e2e.${uniqueName('mis')}@edulink.test`,
      password: 'Password123!',
      password_confirmation: 'Different123!',
    });
    expect(mismatchRes.status).toBe(422);
    expect(mismatchRes.data?.errors?.password).toBeTruthy();

    const dupRes = await anon.post('/auth/register', {
      first_name: 'Dup',
      last_name: 'User',
      email: existing.email,
      password: 'Password123!',
      password_confirmation: 'Password123!',
    });
    expect(dupRes.status).toBe(422);
    expect(dupRes.data?.errors?.email).toBeTruthy();
  });

  test('T2-F03-02: Login with wrong password returns 401', async () => {
    test.setTimeout(150000);
    const user = await createTestUser('student', { issueDbToken: true });
    createdEmails.push(user.email);

    const anon = createApiClient();
    const res = await anon.post('/auth/login', {
      email: user.email,
      password: 'WrongPassword999!',
    });
    expect(res.status).toBe(401);
    expect(res.data?.success).toBe(false);
    expect(res.data?.message).toBe('The provided credentials are incorrect.');
  });

  test('T2-F03-03: Login with unverified or deactivated user returns 403', async () => {
    test.setTimeout(150000);
    const unverified = await createTestUser('student', {
      verified: false,
      issueDbToken: true,
    });
    createdEmails.push(unverified.email);

    const deactivated = await createTestUser('student', {
      verified: true,
      isActive: false,
      issueDbToken: true,
    });
    createdEmails.push(deactivated.email);

    const anon = createApiClient();
    const unvRes = await anon.post('/auth/login', {
      email: unverified.email,
      password: unverified.password,
    });
    expect(unvRes.status).toBe(403);
    expect(unvRes.data?.success).toBe(false);
    expect(unvRes.data?.data?.requires_verification).toBe(true);

    const deactRes = await anon.post('/auth/login', {
      email: deactivated.email,
      password: deactivated.password,
    });
    expect(deactRes.status).toBe(403);
    expect(deactRes.data?.success).toBe(false);
  });

  test('T2-F03-04: Bad or non-6-digit OTP and update-role super_admin are rejected with 422', async () => {
    test.setTimeout(150000);
    const unverified = await createTestUser('student', {
      verified: false,
      issueDbToken: true,
    });
    createdEmails.push(unverified.email);

    const anon = createApiClient();
    const badFormatOtp = await anon.post('/auth/verify-email', {
      email: unverified.email,
      otp: '123',
    });
    expect(badFormatOtp.status).toBe(422);

    const wrongOtp = await anon.post('/auth/verify-email', {
      email: unverified.email,
      otp: '000000',
    });
    expect(wrongOtp.status).toBe(422);

    const verifiedUser = await createTestUser('student', { issueDbToken: true });
    createdEmails.push(verifiedUser.email);
    const authClient = createApiClient(verifiedUser.token);
    const adminRoleRes = await authClient.post('/auth/update-role', {
      role: 'super_admin',
    });
    expect(adminRoleRes.status).toBe(422);
  });

  test('T2-F03-05: change-password rejects wrong current password and same-as-current password', async () => {
    const user = await createTestUser('student', { issueDbToken: true });
    createdEmails.push(user.email);

    const authClient = createApiClient(user.token);
    const wrongCurrent = await authClient.post('/auth/change-password', {
      current_password: 'WrongCurrentPassword!',
      new_password: 'NewPassword789!',
      new_password_confirmation: 'NewPassword789!',
    });
    expect(wrongCurrent.status).toBe(422);

    const samePassword = await authClient.post('/auth/change-password', {
      current_password: user.password,
      new_password: user.password,
      new_password_confirmation: user.password,
    });
    expect(samePassword.status).toBe(422);
  });

  test('T2-F03-06: reset-password rejects invalid token and public auth throttle:6,1 returns 429', async () => {
    test.setTimeout(150000);
    const user = await createTestUser('student', { issueDbToken: true });
    createdEmails.push(user.email);

    const anon = createApiClient();
    const resetRes = await anon.post('/auth/reset-password', {
      email: user.email,
      token: 'invalid-reset-token-000',
      password: 'NewPassword999!',
      password_confirmation: 'NewPassword999!',
    });
    expect(resetRes.status).toBe(422);
    expect(resetRes.data?.success).toBe(false);

    let got429 = null;
    for (let i = 0; i < 8; i += 1) {
      const burstRes = await anon.post(
        '/auth/login',
        { email: user.email, password: 'WrongPassword!' },
        { retryOn429: false }
      );
      if (burstRes.status === 429) {
        got429 = burstRes;
        break;
      }
    }
    expect(got429).not.toBeNull();
    expect(got429.status).toBe(429);
    expect(got429.headers.get('retry-after')).toBeTruthy();
  });
});
