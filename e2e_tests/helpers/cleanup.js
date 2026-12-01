const fixtureAdmin = require('./fixture_admin');
const config = require('./config');

const cleanupStack = [];

function registerCleanup(fn) {
  if (typeof fn === 'function') {
    cleanupStack.push(fn);
  }
}

async function runCleanups() {
  const errors = [];
  while (cleanupStack.length > 0) {
    const fn = cleanupStack.pop();
    try {
      await fn();
    } catch (err) {
      errors.push(err);
    }
  }
  return errors;
}

async function safeDelete(client, endpoint) {
  if (!client || !endpoint) return;
  try {
    await client.delete(endpoint, { retryOn429: true });
  } catch (_) {
    // Best-effort cleanup
  }
}

async function deleteClass(client, classId) {
  return safeDelete(client, `/classes/${classId}`);
}

async function deleteLesson(client, lessonId) {
  return safeDelete(client, `/lessons/${lessonId}`);
}

async function deleteAssignment(client, assignmentId) {
  return safeDelete(client, `/assignments/${assignmentId}`);
}

async function deleteQuiz(client, quizId) {
  return safeDelete(client, `/quizzes/${quizId}`);
}

async function deleteMeeting(client, meetingId) {
  return safeDelete(client, `/meetings/${meetingId}`);
}

async function deleteStudyRoom(client, roomId) {
  return safeDelete(client, `/study-rooms/${roomId}`);
}

async function deleteGradePack(client, packId) {
  return safeDelete(client, `/grade-packs/${packId}`);
}

async function leaveGroup(client, groupId) {
  if (!client || !groupId) return;
  try {
    await client.post(`/chat/groups/${groupId}/leave`, {});
  } catch (_) {
    // Best-effort cleanup
  }
}

function deleteE2EUsersByEmails(emails, dbPath = config.SQLITE_PATH) {
  return fixtureAdmin.deleteE2EUsersByEmails(emails, dbPath);
}

function purgeE2EUsersFromDb(dbPath = config.SQLITE_PATH) {
  return fixtureAdmin.purgeE2EUsers(dbPath);
}

module.exports = {
  registerCleanup,
  runCleanups,
  deleteClass,
  deleteLesson,
  deleteAssignment,
  deleteQuiz,
  deleteMeeting,
  deleteStudyRoom,
  deleteGradePack,
  leaveGroup,
  deleteE2EUsersByEmails,
  purgeE2EUsersFromDb,
};
