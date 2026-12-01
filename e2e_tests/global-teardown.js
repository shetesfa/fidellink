const fs = require('fs');
const config = require('./helpers/config');
const cleanup = require('./helpers/cleanup');

module.exports = async function globalTeardown() {
  try {
    await cleanup.runCleanups();
  } catch (_) {
    // Continue teardown
  }

  try {
    if (fs.existsSync(config.SQLITE_PATH)) {
      cleanup.purgeE2EUsersFromDb(config.SQLITE_PATH);
    }
  } catch (err) {
    console.error('[global-teardown] Failed to purge E2E users from SQLite:', err.message);
  }

  try {
    if (fs.existsSync(config.STATE_FILE)) {
      fs.unlinkSync(config.STATE_FILE);
    }
  } catch (err) {
    console.error('[global-teardown] Failed to remove state file:', err.message);
  }
};
