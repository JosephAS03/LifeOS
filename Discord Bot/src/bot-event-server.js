const crypto = require('crypto');
const http = require('http');

function startBotEventServer(config, memory) {
  if (!config.botEventPort) {
    return null;
  }

  const server = http.createServer((request, response) => {
    if (request.method !== 'POST' || request.url !== '/events') {
      response.writeHead(404);
      response.end();
      return;
    }

    let rawBody = '';
    request.setEncoding('utf8');
    request.on('data', (chunk) => {
      rawBody += chunk;
    });
    request.on('end', () => {
      if (!verify(config.lifeOsSharedSecret, request, rawBody)) {
        response.writeHead(401, { 'Content-Type': 'application/json' });
        response.end(JSON.stringify({ success: false }));
        return;
      }

      try {
        memory.applyEvent(JSON.parse(rawBody));
        response.writeHead(202, { 'Content-Type': 'application/json' });
        response.end(JSON.stringify({ success: true }));
      } catch (error) {
        response.writeHead(400, { 'Content-Type': 'application/json' });
        response.end(JSON.stringify({ success: false, error: error.message }));
      }
    });
  });

  server.listen(config.botEventPort, () => {
    console.log(`[events] listening for signed WordPress events on port ${config.botEventPort}`);
  });

  return server;
}

function verify(secret, request, rawBody) {
  const timestamp = request.headers['x-lifeos-timestamp'];
  const nonce = request.headers['x-lifeos-nonce'];
  const signature = request.headers['x-lifeos-signature'];
  if (!secret || !timestamp || !nonce || !signature) {
    return false;
  }

  const parsedTime = Date.parse(timestamp);
  if (!Number.isFinite(parsedTime) || Math.abs(Date.now() - parsedTime) > 5 * 60 * 1000) {
    return false;
  }

  const expected = crypto
    .createHmac('sha256', secret)
    .update(`${timestamp}.${nonce}.POST./events.${rawBody}`)
    .digest('hex');

  const provided = Buffer.from(String(signature).toLowerCase());
  const expectedBuffer = Buffer.from(expected);
  return provided.length === expectedBuffer.length && crypto.timingSafeEqual(expectedBuffer, provided);
}

module.exports = {
  startBotEventServer
};
