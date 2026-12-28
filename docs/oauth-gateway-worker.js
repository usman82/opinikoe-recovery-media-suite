/**
 * Opinikoe Disaster Recovery — Managed Google OAuth2 Gateway (Cloudflare Worker)
 *
 * Deploy this Worker once under your domain (e.g. https://auth.opinikoe.id/google)
 * with Secrets:
 *   - GOOGLE_CLIENT_ID
 *   - GOOGLE_CLIENT_SECRET
 * And KV Namespace binding:
 *   - OAUTH_CODES (TTL: 120 seconds)
 *
 * Then in any WordPress site's wp-config.php:
 *   define('ODR_GOOGLE_GATEWAY_URL', 'https://auth.opinikoe.id/google');
 * Normal WordPress users can then connect Google Drive in 1 click without
 * creating their own Google Cloud project.
 */

export default {
  async fetch(request, env) {
    const url = new URL(request.url);
    const path = url.pathname.replace(/\/+$/, '');

    // 1. /google/start?site_callback=...&state=...
    if (path.endsWith('/start') && request.method === 'GET') {
      const siteCallback = url.searchParams.get('site_callback') || '';
      const siteState = url.searchParams.get('state') || '';
      if (!siteCallback.startsWith('https://') || !siteState) {
        return new Response('Invalid site_callback or state', { status: 400 });
      }

      const gwState = crypto.randomUUID();
      await env.OAUTH_CODES.put(
        `state:${gwState}`,
        JSON.stringify({ siteCallback, siteState }),
        { expirationTtl: 600 }
      );

      const authUrl = new URL('https://accounts.google.com/o/oauth2/v2/auth');
      authUrl.searchParams.set('client_id', env.GOOGLE_CLIENT_ID);
      authUrl.searchParams.set('redirect_uri', `${url.origin}${path.replace(/\/start$/, '/callback')}`);
      authUrl.searchParams.set('response_type', 'code');
      authUrl.searchParams.set('scope', 'https://www.googleapis.com/auth/drive.file');
      authUrl.searchParams.set('access_type', 'offline');
      authUrl.searchParams.set('prompt', 'consent');
      authUrl.searchParams.set('state', gwState);

      return Response.redirect(authUrl.toString(), 302);
    }

    // 2. /google/callback (Google redirects here)
    if (path.endsWith('/callback') && request.method === 'GET') {
      const gwState = url.searchParams.get('state') || '';
      const code = url.searchParams.get('code') || '';
      const err = url.searchParams.get('error') || '';

      const raw = await env.OAUTH_CODES.get(`state:${gwState}`);
      if (!raw) {
        return new Response('Invalid or expired OAuth state', { status: 400 });
      }
      await env.OAUTH_CODES.delete(`state:${gwState}`);
      const { siteCallback, siteState } = JSON.parse(raw);

      const back = new URL(siteCallback);
      back.searchParams.set('state', siteState);

      if (err || !code) {
        back.searchParams.set('error', err || 'missing_code');
        return Response.redirect(back.toString(), 302);
      }

      const tokenRes = await fetch('https://oauth2.googleapis.com/token', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
          code,
          client_id: env.GOOGLE_CLIENT_ID,
          client_secret: env.GOOGLE_CLIENT_SECRET,
          redirect_uri: `${url.origin}${path}`,
          grant_type: 'authorization_code',
        }),
      });
      const tokenData = await tokenRes.json();
      if (!tokenData.refresh_token) {
        back.searchParams.set('error', 'no_refresh_token');
        return Response.redirect(back.toString(), 302);
      }

      const exchangeCode = crypto.randomUUID();
      await env.OAUTH_CODES.put(
        `ex:${exchangeCode}`,
        JSON.stringify({ siteCallback, tokenData }),
        { expirationTtl: 120 }
      );

      back.searchParams.set('exchange_code', exchangeCode);
      return Response.redirect(back.toString(), 302);
    }

    // 3. /google/exchange (WordPress server-to-server)
    if (path.endsWith('/exchange') && request.method === 'POST') {
      const form = await request.formData();
      const exchangeCode = String(form.get('exchange_code') || '');
      const siteCallback = String(form.get('site_callback') || '');

      const raw = await env.OAUTH_CODES.get(`ex:${exchangeCode}`);
      if (!raw) {
        return Response.json({ error: 'invalid_exchange_code' }, { status: 400 });
      }
      await env.OAUTH_CODES.delete(`ex:${exchangeCode}`);
      const { siteCallback: expectedCallback, tokenData } = JSON.parse(raw);

      if (expectedCallback !== siteCallback) {
        return Response.json({ error: 'callback_mismatch' }, { status: 403 });
      }
      return Response.json(tokenData);
    }

    // 4. /google/refresh (WordPress server-to-server)
    if (path.endsWith('/refresh') && request.method === 'POST') {
      const form = await request.formData();
      const refreshToken = String(form.get('refresh_token') || '');
      if (!refreshToken) {
        return Response.json({ error: 'missing_refresh_token' }, { status: 400 });
      }

      const res = await fetch('https://oauth2.googleapis.com/token', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
          client_id: env.GOOGLE_CLIENT_ID,
          client_secret: env.GOOGLE_CLIENT_SECRET,
          refresh_token: refreshToken,
          grant_type: 'refresh_token',
        }),
      });
      return new Response(res.body, {
        status: res.status,
        headers: { 'Content-Type': 'application/json' },
      });
    }

    return new Response('Opinikoe OAuth Gateway', { status: 200 });
  },
};
