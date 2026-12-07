// `test` comes from helpers.js, not '@playwright/test': it carries the fixture
// that opts out of core's wp-admin view transitions.
import { createHash, randomBytes } from 'node:crypto';

import { test, expect, isPlaceholder, ADMIN_USER, ADMIN_PASS, baseURL, login } from './helpers.js';

/**
 * Connect Claude, full access: site_request calls any route of the site as the
 * administrator who connected Claude (settings, content, SureCart, plugins'
 * own settings), the routes that would hand over the site stay closed, and
 * every change is recorded in the Claude changelog. The browser plays the
 * administrator; `request` plays Claude.
 */

const CONNECT = '/wp-admin/admin.php?page=blueworx-mcp';
const SCREEN = '/wp-admin/admin.php?page=blueworx-mcp-changelog';
const MCP = `${baseURL}/blueworx-mcp`;
const REDIRECT = 'https://mcp-client.invalid/callback';

const b64url = (buf) => buf.toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');

async function setSwitch(page, on) {
  await page.goto(CONNECT);
  const box = page.locator('[data-testid="bw-mcp-feature"]');
  if ((await box.isChecked()) !== on) {
    await page.locator('label.bw-switch:has([data-testid="bw-mcp-feature"])').click();
    await page.locator('[data-testid="bw-mcp-save"]').click();
    await page.waitForURL(/page=blueworx-mcp/);
  }
}

async function callTool(request, token, name, args) {
  const response = await request.post(MCP, {
    headers: { Authorization: `Bearer ${token}`, Accept: 'application/json, text/event-stream' },
    data: { jsonrpc: '2.0', id: 1, method: 'tools/call', params: { name, arguments: args } },
  });
  return (await response.json()).result;
}

async function connect(page, request, clientName, { stale = false } = {}) {
  const server = {
    authorization_endpoint: `${baseURL}/blueworx-oauth/authorize`,
    token_endpoint: `${baseURL}/blueworx-oauth/token`,
    registration_endpoint: `${baseURL}/blueworx-oauth/register`,
  };
  const registration = await request.post(server.registration_endpoint, {
    data: { client_name: clientName, redirect_uris: [REDIRECT], token_endpoint_auth_method: 'none' },
  });
  expect(registration.status()).toBe(201);
  const clientId = (await registration.json()).client_id;

  const verifier = b64url(randomBytes(40));
  const url = new URL(server.authorization_endpoint);
  Object.entries({
    response_type: 'code',
    client_id: clientId,
    redirect_uri: REDIRECT,
    code_challenge: b64url(createHash('sha256').update(verifier).digest()),
    code_challenge_method: 'S256',
    state: 'changelog-state',
    resource: MCP,
  }).forEach(([key, value]) => url.searchParams.set(key, value));

  let callback = '';
  const watch = (req) => {
    if (req.url().startsWith(REDIRECT)) {
      callback = req.url();
    }
  };
  page.on('request', watch);
  await page.goto(url.toString());
  if (stale) {
    // An approval page opened before the update has no site-wide consent in it.
    await page.evaluate(() => document.querySelector('input[name="blueworx_mcp_site_consent"]')?.remove());
  }
  await page.locator('[data-testid="bw-mcp-allow"]').click();
  await expect.poll(() => callback).toContain('code=');
  page.off('request', watch);

  const token = await request.post(server.token_endpoint, {
    form: {
      grant_type: 'authorization_code',
      code: new URL(callback).searchParams.get('code'),
      redirect_uri: REDIRECT,
      client_id: clientId,
      code_verifier: verifier,
    },
  });
  expect(token.status()).toBe(200);
  return (await token.json()).access_token;
}

test.describe('Connect Claude: full access to the site', () => {
  test.skip(
    isPlaceholder || !ADMIN_USER || !ADMIN_PASS,
    'No real staging/preview URL and/or WP_ADMIN_USER / WP_ADMIN_PASS configured yet.'
  );

  test('an approval without the site-wide consent stays content only', async ({ page, request }) => {
    const stamp = Date.now();

    await login(page);
    await setSwitch(page, true);

    try {
      const token = await connect(page, request, `Content only ${stamp}`, { stale: true });
      const tools = (await (await request.post(MCP, {
        headers: { Authorization: `Bearer ${token}`, Accept: 'application/json, text/event-stream' },
        data: { jsonrpc: '2.0', id: 1, method: 'tools/list' },
      })).json()).result.tools.map((tool) => tool.name);
      expect(tools).toContain('list_content');
      expect(tools).not.toContain('site_request');
      expect(tools).not.toContain('list_site_routes');

      const refused = await callTool(request, token, 'site_request', { method: 'GET', path: '/wp/v2/settings' });
      expect(refused.isError).toBe(true);
      expect(refused.content[0].text).toContain('content only');

      await page.goto(CONNECT);
      await expect(page.locator('[data-testid="bw-mcp-content-only"]')).toHaveCount(1);
    } finally {
      await setSwitch(page, false);
    }
  });

  test('an administrator changes settings and content through site_request, and it is all recorded', async ({ page, request }) => {
    const stamp = Date.now();
    const title = `Site request page ${stamp}`;
    const rows = page.locator('[data-testid="bw-mcp-changelog-row"]');

    await login(page);
    await setSwitch(page, true);

    let token = '';
    let originalTitle = null;

    try {
      // The approval screen says what is being allowed.
      token = await connect(page, request, `Site session ${stamp}`);
      await page.goto(CONNECT);
      await expect(page.locator('[data-testid="bw-mcp-grants"]')).toBeVisible();
      await expect(page.locator('[data-testid="bw-mcp-content-only"]')).toHaveCount(0);

      const tools = (await (await request.post(MCP, {
        headers: { Authorization: `Bearer ${token}`, Accept: 'application/json, text/event-stream' },
        data: { jsonrpc: '2.0', id: 1, method: 'tools/list' },
      })).json()).result.tools.map((tool) => tool.name);
      expect(tools).toEqual(expect.arrayContaining(['list_site_routes', 'site_request']));

      // The routes can be found.
      const groups = await callTool(request, token, 'list_site_routes', {});
      expect(groups.isError, groups.content[0].text).toBeFalsy();
      expect(groups.structuredContent.namespaces.map((group) => group.namespace)).toContain('wp/v2');
      const found = await callTool(request, token, 'list_site_routes', { search: 'settings' });
      expect(found.structuredContent.routes).toEqual(expect.arrayContaining([{ method: 'GET', path: '/wp/v2/settings' }]));
      // Closed routes are not offered.
      const plugins = await callTool(request, token, 'list_site_routes', { search: 'plugins' });
      expect(plugins.structuredContent.routes.filter((route) => route.method !== 'GET')).toEqual([]);

      // A site setting is read, changed and put back.
      const settings = await callTool(request, token, 'site_request', { method: 'GET', path: '/wp/v2/settings' });
      expect(settings.isError, settings.content[0].text).toBeFalsy();
      originalTitle = settings.structuredContent.data.title;
      const renamed = await callTool(request, token, 'site_request', { method: 'POST', path: '/wp/v2/settings', body: { title: `Renamed ${stamp}` } });
      expect(renamed.isError, renamed.content[0].text).toBeFalsy();
      expect(renamed.structuredContent.data.title).toBe(`Renamed ${stamp}`);

      // Content is made, changed and removed for good.
      const made = await callTool(request, token, 'site_request', { method: 'POST', path: '/wp/v2/pages', body: { title, status: 'draft' } });
      expect(made.isError, made.content[0].text).toBeFalsy();
      const id = made.structuredContent.data.id;
      const edited = await callTool(request, token, 'site_request', { method: 'POST', path: `/wp/v2/pages/${id}`, body: { title: `${title} edited` } });
      expect(edited.isError, edited.content[0].text).toBeFalsy();
      const removed = await callTool(request, token, 'site_request', { method: 'DELETE', path: `/wp/v2/pages/${id}`, query: { force: true } });
      expect(removed.isError, removed.content[0].text).toBeFalsy();

      // A refused change comes back in words, and a bad route too.
      const refused = await callTool(request, token, 'site_request', { method: 'POST', path: '/wp/v2/plugins', body: { slug: 'hello-dolly' } });
      expect(refused.isError).toBe(true);
      expect(refused.content[0].text).toContain('plugins');
      const users = await callTool(request, token, 'site_request', { method: 'POST', path: '/wp/v2/users', body: { username: `x${stamp}`, email: `x${stamp}@example.test`, password: 'Aa1!aaaaaaaaaa' } });
      expect(users.isError).toBe(true);
      const gone = await callTool(request, token, 'site_request', { method: 'DELETE', path: '/wp/v2/media/1', query: { force: true } });
      expect(gone.isError).toBe(true);
      const media = await callTool(request, token, 'site_request', { method: 'POST', path: '/wp/v2/media', body: { source_url: 'https://example.test/a.jpg' } });
      expect(media.isError).toBe(true);
      const batch = await callTool(request, token, 'site_request', { method: 'POST', path: '/batch/v1', body: { requests: [{ path: '/wp/v2/users' }] } });
      expect(batch.isError).toBe(true);
      const query = await callTool(request, token, 'site_request', { method: 'GET', path: '/wp/v2/pages?per_page=1' });
      expect(query.isError).toBe(true);
      const missing = await callTool(request, token, 'site_request', { method: 'PATCH', path: '/wp/v2/pages/99999999', body: { title: 'x' } });
      expect(missing.isError).toBe(true);

      // Every change is in the changelog; reading is not.
      await page.goto(SCREEN);
      const table = page.locator('[data-testid="bw-mcp-changelog-table"]');
      await expect(rows.first()).toContainText('Site PATCH /wp/v2/pages/99999999');
      await expect(rows.first()).toHaveAttribute('data-outcome', 'failed');
      await expect(table).toContainText('Site DELETE /wp/v2/pages/' + id);
      await expect(table).toContainText('Site POST /wp/v2/pages/' + id);
      await expect(table).toContainText('Site POST /wp/v2/settings');
      await expect(table).not.toContainText('Site GET');

      // The settings change shows what it was and what it became.
      const settingsRow = rows.filter({ hasText: 'Site POST /wp/v2/settings' }).first();
      await expect(settingsRow).toHaveAttribute('data-kind', 'edit');
      await settingsRow.locator('summary').click();
      await expect(settingsRow.locator('[data-testid="bw-mcp-changelog-before"]')).toContainText(originalTitle);
      await expect(settingsRow.locator('[data-testid="bw-mcp-changelog-after"]')).toContainText(`Renamed ${stamp}`);

      // The edit to the page shows its old and new title; the delete is a delete.
      const editRow = rows.filter({ hasText: 'Site POST /wp/v2/pages/' + id }).first();
      await expect(editRow).toHaveAttribute('data-kind', 'edit');
      await editRow.locator('summary').click();
      await expect(editRow.locator('[data-testid="bw-mcp-changelog-before"]')).toContainText(title);
      await expect(editRow.locator('[data-testid="bw-mcp-changelog-after"]')).toContainText(`${title} edited`);
      await expect(rows.filter({ hasText: 'Site DELETE /wp/v2/pages/' + id }).first()).toHaveAttribute('data-kind', 'delete');
      await expect(rows.filter({ hasText: 'Site POST /wp/v2/pages' }).filter({ hasNotText: '/pages/' }).first()).toHaveAttribute('data-kind', 'add');
    } finally {
      // Put the site's name back, whatever happened.
      if (token && originalTitle !== null) {
        await callTool(request, token, 'site_request', { method: 'POST', path: '/wp/v2/settings', body: { title: originalTitle } });
      }
      await setSwitch(page, false);
    }
  });
});
