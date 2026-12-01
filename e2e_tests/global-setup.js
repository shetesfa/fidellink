const fs = require('fs');
const config = require('./helpers/config');
const fixtureAdmin = require('./helpers/fixture_admin');
const { createApiClient } = require('./helpers/api_client');

module.exports = async function globalSetup() {
  const runId = config.RUN_ID;
  process.env.E2E_RUN_ID = runId;

  let liveApiReady = false;
  try {
    const anon = createApiClient(null, { timeoutMs: 5000 });
    const res = await anon.get('', { retryOn429: false });
    liveApiReady = res.status === 200;
  } catch (_) {
    liveApiReady = false;
  }

  const password = 'Password123!';
  const sharedDefinitions = [
    {
      key: 'student',
      firstName: 'E2E',
      lastName: 'Student',
      email: `e2e.student.${runId}@edulink.test`,
      roleName: 'student',
    },
    {
      key: 'teacher',
      firstName: 'E2E',
      lastName: 'Teacher',
      email: `e2e.teacher.${runId}@edulink.test`,
      roleName: 'teacher',
    },
    {
      key: 'admin',
      firstName: 'E2E',
      lastName: 'Admin',
      email: `e2e.admin.${runId}@edulink.test`,
      roleName: 'super_admin',
    },
  ];

  const state = {
    runId,
    liveApiReady,
    createdAt: new Date().toISOString(),
  };

  if (fs.existsSync(config.SQLITE_PATH)) {
    for (const def of sharedDefinitions) {
      const seeded = fixtureAdmin.seedE2EUser({
        firstName: def.firstName,
        lastName: def.lastName,
        email: def.email,
        password,
        roleName: def.roleName,
        verified: true,
        isActive: true,
        issueToken: true,
      });

      state[def.key] = {
        id: seeded.id,
        email: seeded.email,
        password,
        role: def.roleName,
        token: seeded.token,
        first_name: seeded.first_name,
        last_name: seeded.last_name,
      };
    }
  }

  fs.writeFileSync(config.STATE_FILE, JSON.stringify(state, null, 2), 'utf8');
};
