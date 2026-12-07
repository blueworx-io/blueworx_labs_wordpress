// `test` comes from helpers.js, not '@playwright/test': it carries the fixture
// that opts out of core's wp-admin view transitions.
import { createHash, randomBytes } from 'node:crypto';

import { test, expect, isPlaceholder, ADMIN_USER, ADMIN_PASS, baseURL, login } from './helpers.js';

/**
 * Connect Claude changelog: every add, edit and delete made through the
 * connection is recorded with who, which session, what changed and whether it
 * worked, and the admin screen lists them newest first, filtered by person and
 * by session. The browser plays the administrator; `request` plays Claude.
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

async function chooseSession(page, text) {
  const options = await page.locator('#bw-mcp-changelog-session option').allTextContents();
  await page.selectOption('#bw-mcp-changelog-session', { label: options.find((option) => option.includes(text)) });
}

async function connect(page, request, clientName) {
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

test.describe('Connect Claude changelog', () => {
  test.skip(
    isPlaceholder || !ADMIN_USER || !ADMIN_PASS,
    'No real staging/preview URL and/or WP_ADMIN_USER / WP_ADMIN_PASS configured yet.'
  );

  test('records adds, edits, deletes and failures, and filters by session and person', async ({ page, request }) => {
    const stamp = Date.now();
    const first = `Changelog first ${stamp}`;
    const edited = `Changelog edited ${stamp}`;
    const second = `Changelog second ${stamp}`;

    await login(page);
    await setSwitch(page, true);

    try {
      const tokenA = await connect(page, request, `Session A ${stamp}`);
      const tokenB = await connect(page, request, `Session B ${stamp}`);

      // Session A adds, edits and deletes.
      const created = await callTool(request, tokenA, 'create_content', { type: 'page', title: first });
      const id = created.structuredContent.id;
      await callTool(request, tokenA, 'update_content', { type: 'page', id, title: edited });
      await callTool(request, tokenA, 'trash_content', { type: 'page', id });

      // A read is not recorded.
      await callTool(request, tokenA, 'list_content', { type: 'page' });

      // Session B adds one page, and one change that cannot work.
      await callTool(request, tokenB, 'create_content', { type: 'page', title: second });
      const broken = await callTool(request, tokenB, 'update_content', { type: 'page', id: 99999999, title: 'Nothing here' });
      expect(broken.isError).toBe(true);

      await page.goto(SCREEN);
      const rows = page.locator('[data-testid="bw-mcp-changelog-row"]');
      await expect(page.getByRole('heading', { name: 'Claude changelog' })).toBeVisible();

      // Newest first: the failed change by session B is the top row.
      await expect(rows.first()).toHaveAttribute('data-outcome', 'failed');
      await expect(rows.first()).toContainText('Session B');
      await expect(rows.first()).toContainText('page #99999999');

      // Session A: three changes, none of them the read, none of them B's.
      await chooseSession(page, `Session A ${stamp}`);
      await page.getByRole('button', { name: 'Filter' }).click();
      await expect(rows).toHaveCount(3);
      await expect(rows.nth(0)).toHaveAttribute('data-kind', 'delete');
      await expect(rows.nth(1)).toHaveAttribute('data-kind', 'edit');
      await expect(rows.nth(2)).toHaveAttribute('data-kind', 'add');
      await expect(page.locator('[data-testid="bw-mcp-changelog-table"]')).not.toContainText(second);

      // The edit shows the change, before and after.
      const editRow = rows.nth(1);
      await editRow.locator('summary').click();
      await expect(editRow.locator('[data-testid="bw-mcp-changelog-before"]')).toContainText(first);
      await expect(editRow.locator('[data-testid="bw-mcp-changelog-after"]')).toContainText(edited);

      // Session B, failures only.
      await chooseSession(page, `Session B ${stamp}`);
      await page.selectOption('#bw-mcp-changelog-outcome', 'failed');
      await page.getByRole('button', { name: 'Filter' }).click();
      await expect(rows).toHaveCount(1);
      await expect(rows.first()).toContainText('Failed');

      // The administrator who made them is in the person list.
      await page.goto(SCREEN);
      const people = await page.locator('#bw-mcp-changelog-user option').allTextContents();
      expect(people.length).toBeGreaterThan(1);
      await page.selectOption('#bw-mcp-changelog-user', { index: 1 });
      await page.getByRole('button', { name: 'Filter' }).click();
      await expect(rows.first()).toBeVisible();

      // A person with no changes sees none.
      await page.goto(`${SCREEN}&cl_user=99999999`);
      await expect(rows).toHaveCount(0);
      await expect(page.getByText('Nothing matches those filters')).toBeVisible();
    } finally {
      await setSwitch(page, false);
    }
  });
});
