const { test, expect } = require('@playwright/test');
const { createApiClient, createTestUser, uniqueName } = require('../../helpers/api_client');
const otpReader = require('../../helpers/otp_reader');
const cleanup = require('../../helpers/cleanup');

const createdEmails = [];

test.describe('F03 Tier 1 — Auth, OTP, Role & Profile Happy Path', () => {
  test.afterAll(() => {
    cleanup.deleteE2EUsersByEmails(createdEmails);
  });

  test('T1-F03-01: Register new student, read OTP from laravel.log, and verify email', async () => {
    const anon = createApiClient();
    const tag = uniqueName('reg');
    const email = `e2e.${tag}@edulink.test`;
    const password = 'Password123!';
    createdEmails.push(email);

    const offset = otpReader.getLogByteOffset();
    const regRes = await anon.post('/auth/register', {
      first_name: 'Abebe',
      last_name: 'Kebede',
      email,
      password,
      password_confirmation: password,
    });
    expect(regRes.status).toBe(201);
    expect(regRes.data?.success).toBe(true);
    expect(regRes.data?.data?.email).toBe(email);

    const otp = await otpReader.extractOtpForEmail(email, offset);
    expect(otp).toMatch(/^\d{6}$/);

    const verifyRes = await anon.post('/auth/verify-email', { email, otp });
    expect(verifyRes.status).toBe(200);
    expect(verifyRes.data?.success).toBe(true);
    expect(verifyRes.data?.data?.token).toBeTruthy();
    expect(verifyRes.data?.data?.user?.email).toBe(email);
    expect(verifyRes.data?.data?.user?.role?.name).toBe('student');
  });

  test('T1-F03-02: Login with verified credentials and verify /auth/me', async () => {
    const user = await createTestUser('student', { issueDbToken: true });
    createdEmails.push(user.email);

    const anon = createApiClient();
    const loginRes = await anon.post('/auth/login', {
      email: user.email,
      password: user.password,
    });
    expect(loginRes.status).toBe(200);
    expect(loginRes.data?.success).toBe(true);
    const token = loginRes.data?.data?.token;
    expect(token).toBeTruthy();

    const authClient = createApiClient(token);
    const meRes = await authClient.get('/auth/me');
    expect(meRes.status).toBe(200);
    expect(meRes.data?.data?.user?.email).toBe(user.email);
    expect(meRes.data?.data?.user?.role?.name).toBe('student');
  });

  test('T1-F03-03: Passwordless login OTP send and verify via laravel.log', async () => {
    const user = await createTestUser('student', { issueDbToken: true });
    createdEmails.push(user.email);

    const anon = createApiClient();
    const offset = otpReader.getLogByteOffset();
    const sendRes = await anon.post('/auth/send-login-otp', { email: user.email });
    expect(sendRes.status).toBe(200);
    expect(sendRes.data?.success).toBe(true);
    expect(sendRes.data?.data?.email).toBe(user.email);

    const otp = await otpReader.extractOtpForEmail(user.email, offset);
    expect(otp).toMatch(/^\d{6}$/);

    const verifyRes = await anon.post('/auth/verify-login-otp', {
      email: user.email,
      otp,
    });
    expect(verifyRes.status).toBe(200);
    expect(verifyRes.data?.success).toBe(true);
    expect(verifyRes.data?.data?.token).toBeTruthy();
    expect(verifyRes.data?.data?.user?.email).toBe(user.email);
  });

  test('T1-F03-04: Update role between student and teacher', async () => {
    const user = await createTestUser('student', { issueDbToken: true });
    createdEmails.push(user.email);

    const authClient = createApiClient(user.token);
    const toTeacher = await authClient.post('/auth/update-role', { role: 'teacher' });
    expect(toTeacher.status).toBe(200);
    expect(toTeacher.data?.data?.user?.role?.name).toBe('teacher');

    const toStudent = await authClient.post('/auth/update-role', { role: 'student' });
    expect(toStudent.status).toBe(200);
    expect(toStudent.data?.data?.user?.role?.name).toBe('student');
  });

  test('T1-F03-05: Update profile fields and change password', async () => {
    const user = await createTestUser('student', { issueDbToken: true });
    createdEmails.push(user.email);

    const authClient = createApiClient(user.token);
    const profRes = await authClient.post('/auth/profile', {
      first_name: 'UpdatedE2E',
      bio: 'Automated E2E profile bio',
      gender: 'female',
      date_of_birth: '2004-05-15',
    });
    expect(profRes.status).toBe(200);
    expect(profRes.data?.data?.user?.first_name).toBe('UpdatedE2E');

    const meRes = await authClient.get('/auth/me');
    expect(meRes.status).toBe(200);
    expect(meRes.data?.data?.user?.first_name).toBe('UpdatedE2E');
    expect(meRes.data?.data?.user?.bio).toBe('Automated E2E profile bio');

    const pwRes = await authClient.post('/auth/change-password', {
      current_password: user.password,
      new_password: 'NewPassword456!',
      new_password_confirmation: 'NewPassword456!',
    });
    expect(pwRes.status).toBe(200);
    expect(pwRes.data?.success).toBe(true);
  });

  test('T1-F03-06: Google OAuth redirect and Logout token revocation', async () => {
    const user = await createTestUser('student', { issueDbToken: true });
    createdEmails.push(user.email);

    const anon = createApiClient();
    const googleRes = await anon.get('/auth/google', { redirect: 'manual' });
    expect([301, 302]).toContain(googleRes.status);
    const location = googleRes.headers.get('location') || '';
    expect(location).toContain('accounts.google.com');

    const authClient = createApiClient(user.token);
    const logoutRes = await authClient.post('/auth/logout', {});
    expect(logoutRes.status).toBe(200);
    expect(logoutRes.data?.success).toBe(true);

    const afterMe = await authClient.get('/auth/me');
    expect(afterMe.status).toBe(401);
  });
});
