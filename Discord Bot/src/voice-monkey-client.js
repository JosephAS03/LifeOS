const https = require('https');

class VoiceMonkeyClient {
  async announce(config, alert) {
    if (!config?.enabled || !config?.configured || !config?.token) {
      throw new Error('Voice Monkey delivery is not configured for bot dispatch.');
    }

    const payload = {
      token: config.token,
      device: alert.target || config.default_target,
      speech: alert.message || alert.title
    };

    return this.request('POST', 'https://api-v3.voicemonkey.io/announce', payload);
  }

  request(method, url, payload) {
    return new Promise((resolve, reject) => {
      const body = JSON.stringify(payload || {});
      const request = https.request(url, {
        method,
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          'Content-Length': Buffer.byteLength(body)
        }
      }, (response) => {
        let rawBody = '';
        response.setEncoding('utf8');
        response.on('data', (chunk) => {
          rawBody += chunk;
        });
        response.on('end', () => {
          let json = {};
          try {
            json = rawBody ? JSON.parse(rawBody) : {};
          } catch (error) {
            json = { raw: rawBody };
          }

          if ((response.statusCode || 0) >= 400) {
            reject(new Error(json.message || json.error || `Voice Monkey failed with status ${response.statusCode}`));
            return;
          }

          resolve(json);
        });
      });

      request.on('error', reject);
      request.write(body);
      request.end();
    });
  }
}

module.exports = {
  VoiceMonkeyClient
};
