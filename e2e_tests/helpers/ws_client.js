const WebSocket = require('ws');
const config = require('./config');
const { createApiClient } = require('./api_client');

function connectRawWs(wsUrl = config.WS_URL, timeoutMs = config.TIMEOUTS.ws) {
  return new Promise((resolve, reject) => {
    const ws = new WebSocket(wsUrl);
    const messages = [];
    const waiters = [];
    let closed = false;

    const timer = setTimeout(() => {
      try {
        ws.terminate();
      } catch (_) {}
      reject(new Error(`WebSocket connection/handshake timed out after ${timeoutMs}ms (${wsUrl})`));
    }, timeoutMs);

    ws.on('message', (raw) => {
      const text = raw.toString();
      let parsed;
      try {
        parsed = JSON.parse(text);
        if (typeof parsed.data === 'string' && (parsed.data.startsWith('{') || parsed.data.startsWith('['))) {
          try {
            parsed.parsedData = JSON.parse(parsed.data);
          } catch (_) {}
        }
      } catch (_) {
        parsed = { event: 'raw', data: text };
      }

      if (parsed.event === 'pusher:ping' && ws.readyState === WebSocket.OPEN) {
        ws.send(JSON.stringify({ event: 'pusher:pong', data: {} }));
      }

      messages.push(parsed);
      for (let i = waiters.length - 1; i >= 0; i -= 1) {
        const w = waiters[i];
        if (w.predicate(parsed)) {
          waiters.splice(i, 1);
          clearTimeout(w.timer);
          w.resolve(parsed);
        }
      }
    });

    ws.on('open', () => {
      clearTimeout(timer);
      resolve({
        ws,
        messages,
        waitForMessage(predicate, waitMs = timeoutMs) {
          const existing = messages.find(predicate);
          if (existing) {
            return Promise.resolve(existing);
          }
          return new Promise((res, rej) => {
            const wt = setTimeout(() => {
              const idx = waiters.findIndex((item) => item.resolve === res);
              if (idx >= 0) waiters.splice(idx, 1);
              rej(new Error(`Timed out waiting for WS message after ${waitMs}ms`));
            }, waitMs);
            waiters.push({ predicate, resolve: res, reject: rej, timer: wt });
          });
        },
        send(obj) {
          ws.send(typeof obj === 'string' ? obj : JSON.stringify(obj));
        },
        close() {
          if (closed) return Promise.resolve();
          closed = true;
          return new Promise((res) => {
            if (ws.readyState === WebSocket.CLOSED) return res();
            ws.once('close', () => res());
            ws.close();
            setTimeout(res, 500);
          });
        },
      });
    });

    ws.on('error', (err) => {
      clearTimeout(timer);
      reject(err);
    });
  });
}

async function connectReverb(token, channelName = null, options = {}) {
  const wsUrl = options.wsUrl || config.WS_URL;
  const apiUrl = options.apiUrl || config.API_URL;
  const timeoutMs = options.timeoutMs || config.TIMEOUTS.ws;

  const conn = await connectRawWs(wsUrl, timeoutMs);
  const established = await conn.waitForMessage(
    (m) => m.event === 'pusher:connection_established' || m.event === 'pusher:error',
    timeoutMs
  );

  if (established.event === 'pusher:error') {
    await conn.close();
    throw new Error(`Reverb handshake error: ${JSON.stringify(established)}`);
  }

  const establishedData = established.parsedData || JSON.parse(established.data);
  const socketId = establishedData.socket_id;
  if (!socketId) {
    await conn.close();
    throw new Error(`Missing socket_id in connection_established: ${JSON.stringify(established)}`);
  }

  if (channelName) {
    let authPayload = {};
    if (channelName.startsWith('private-') || channelName.startsWith('presence-')) {
      if (options.forgedAuth) {
        authPayload = { auth: options.forgedAuth };
      } else {
        const api = createApiClient(token, { baseUrl: apiUrl, timeoutMs: config.TIMEOUTS.api });
        const authRes = await api.post('/broadcasting/auth', {
          channel_name: channelName,
          socket_id: socketId,
        });
        if (!authRes.ok || !authRes.data?.auth) {
          await conn.close();
          throw new Error(
            `Broadcasting auth failed (${authRes.status}) for ${channelName}: ${authRes.text}`
          );
        }
        authPayload = authRes.data;
      }
    }

    conn.send({
      event: 'pusher:subscribe',
      data: {
        channel: channelName,
        ...authPayload,
      },
    });

    const subResult = await conn.waitForMessage(
      (m) =>
        m.event === 'pusher_internal:subscription_succeeded' ||
        m.event === 'pusher:subscription_error' ||
        m.event === 'pusher:error',
      timeoutMs
    );

    if (subResult.event !== 'pusher_internal:subscription_succeeded') {
      await conn.close();
      throw new Error(`Reverb subscription rejected for ${channelName}: ${JSON.stringify(subResult)}`);
    }
  }

  return {
    ws: conn.ws,
    socketId,
    channelName,
    events: conn.messages,
    waitForEvent(eventName, waitMs = timeoutMs) {
      return conn.waitForMessage((m) => m.event === eventName, waitMs);
    },
    send: conn.send,
    close: conn.close,
  };
}

module.exports = {
  connectReverb,
  connectRawWs,
};
