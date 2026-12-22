/**
 * Google speed checks: a round of checks runs and is kept, a page below the
 * agreed level is flagged, and the collector takes reports only from a site
 * that holds its key.
 *
 * Google is never really called. A small must-use file answers Google's
 * address with a canned result, and says the local site is public so the check
 * will run. It expires on its own and the suite removes any left-over copy.
 */

import fs from 'node:fs';
import path from 'node:path';
import { request } from '@playwright/test';
import {
  test,
  expect,
  baseURL,
  isPlaceholder,
  ADMIN_USER,
  ADMIN_PASS,
  login,
  restoreAll,
  setFeature,
  featureIsOn,
  openSectionFor,
} from './helpers.js';
import { MU_DIR } from './fake-store.js';
import { isHarness } from './test-target.js';

const SETTINGS_PATH = '/wp-admin/admin.php?page=blueworx-labs-wordpress';
const ROUTE = '/?rest_route=/blueworx/v1/speed-check';
const GOOGLE_FILE = path.join(MU_DIR, 'blueworx-test-fake-google.php');
const HUB_KEY = 'playwright-collector-key-0123456789';

function writeFakeGoogle(expires = Date.now() / 1000 + 600) {
  if (!fs.existsSync(path.join(MU_DIR, '..'))) {
    return false;
  }

  fs.mkdirSync(MU_DIR, { recursive: true });
  fs.writeFileSync(
    GOOGLE_FILE,
    [
      '<?php',
      `if ( time() <= ${Math.floor(expires)} ) {`,
      "  add_filter( 'blueworx_psi_site_is_public', '__return_true' );",
      "  add_filter( 'blueworx_psi_step_delay', '__return_zero' );",
      "  add_filter( 'pre_http_request', function ( $pre, $args, $url ) {",
      "    if ( 0 !== strpos( $url, 'https://www.googleapis.com/pagespeedonline/' ) ) { return $pre; }",
      "    $score = false !== strpos( $url, 'strategy=mobile' ) ? 0.55 : 0.93;",
      '    $body = array( "lighthouseResult" => array(',
      '      "categories" => array( "performance" => array( "score" => $score, "auditRefs" => array( array( "id" => "unused-javascript", "group" => "load-opportunities" ) ) ), "seo" => array( "score" => 0.9 ) ),',
      '      "audits" => array( "largest-contentful-paint" => array( "numericValue" => 3200 ), "unused-javascript" => array( "title" => "Reduce unused JavaScript", "score" => 0.1, "details" => array( "overallSavingsMs" => 500 ) ) ),',
      '    ) );',
      "    return array( 'headers' => array(), 'body' => wp_json_encode( $body ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );",
      '  }, 10, 3 );',
      '}',
      '',
    ].join('\n')
  );

  return true;
}

function removeFakeGoogle() {
  fs.rmSync(GOOGLE_FILE, { force: true });
}

async function save(page) {
  await page.getByRole('button', { name: 'Save Changes' }).click();
  await expect(page.locator('.bw-notice--success').first()).toContainText('Settings saved');
}

test.describe('Google speed checks', () => {
  test.skip(
    isPlaceholder || !ADMIN_USER || !ADMIN_PASS,
    'No real staging/preview URL and/or WP_ADMIN_USER / WP_ADMIN_PASS configured yet.'
  );

  test.beforeAll(() => removeFakeGoogle());
  test.afterEach(() => removeFakeGoogle());
  test.afterAll(() => removeFakeGoogle());

  test('is off by default, with its settings, and the collector is off', async ({ page }) => {
    await login(page);
    await page.goto(SETTINGS_PATH);
    await openSectionFor(page, 'pagespeed');

    // Off until a Google key is set up, so a new site asks Google nothing.
    await expect(page.locator('input.blueworx-feature-toggle[data-blueworx-feature="pagespeed"]')).toHaveCount(1);
    await expect(page.locator('input.blueworx-feature-toggle[data-blueworx-feature="pagespeed"]')).not.toBeChecked();
    await expect(page.locator('#blueworx_psi_threshold')).toHaveValue(/^\d+$/);
    await expect(page.locator('[data-testid="bw-psi-now"]')).toHaveCount(1);
    await expect(page.locator('input.blueworx-feature-toggle[data-blueworx-feature="pagespeed_hub"]')).toHaveCount(1);
    // A key is never written back into the page.
    await expect(page.locator('#blueworx_psi_api_key')).toHaveValue('');
    await expect(page.locator('#blueworx_psi_hub_site_key')).toHaveValue('');
  });

  test('a site Google cannot reach says so and runs nothing', async ({ page }) => {
    // The local test site is on 127.0.0.1, which Google cannot reach.
    await login(page);
    await page.goto(SETTINGS_PATH);
    await openSectionFor(page, 'pagespeed');
    const wasOn = await featureIsOn(page, 'pagespeed');

    await restoreAll([
      [
        'ask for a round',
        async () => {
          // Off by default, and a round only starts once it is saved on.
          await setFeature(page, 'pagespeed', true);
          await save(page);
          await openSectionFor(page, 'pagespeed');
          await expect(page.locator('[data-blueworx-detail="pagespeed"]')).toContainText('not on a public address');

          await page.locator('[data-testid="bw-psi-now"]').click();
          await page.waitForURL(/blueworx_speed=private/);
          await openSectionFor(page, 'pagespeed');
          await expect(page.locator('[data-blueworx-detail="pagespeed"] .bw-notice').first()).toContainText('Google cannot reach this site');
        },
      ],
      [
        'restore',
        async () => {
          await page.goto(SETTINGS_PATH);
          await setFeature(page, 'pagespeed', wasOn);
          await save(page);
        },
      ],
    ]);
  });

  test('a round runs page by page, is kept, and flags the page below the level', async ({ page }) => {
    if (!writeFakeGoogle()) {
      test.skip(true, 'Needs the local test site: its folder is not on this machine.');
    }

    const cron = await request.newContext({ baseURL });

    try {
      await login(page);
      await page.goto(SETTINGS_PATH);
      await openSectionFor(page, 'pagespeed');

      const wasOn = await featureIsOn(page, 'pagespeed');
      const wasLevel = await page.locator('#blueworx_psi_threshold').inputValue();
      const wasPages = await page.locator('#blueworx_psi_pages').inputValue();

      await restoreAll([
        [
          'run a round',
          async () => {
            await setFeature(page, 'pagespeed', true);
            await page.locator('#blueworx_psi_threshold').fill('70');
            await page.locator('#blueworx_psi_pages').fill('/sample-page');
            await save(page);

            await openSectionFor(page, 'pagespeed');
            await expect(page.locator('#blueworx_psi_pages')).toHaveValue('/sample-page');

            await page.locator('[data-testid="bw-psi-now"]').click();
            await page.waitForURL(/blueworx_speed=(started|running)/);

            // Each check is its own cron event, so each visit to wp-cron makes one.
            const detail = page.locator('[data-blueworx-detail="pagespeed"]');
            let done = false;

            for (let i = 0; i < 30 && !done; i += 1) {
              // No token: WordPress makes its own, and runs whatever is due.
              await cron.get('/wp-cron.php');
              await page.goto(SETTINGS_PATH);
              await openSectionFor(page, 'pagespeed');
              done = !(await detail.innerText()).includes('A speed check is running now');
            }

            expect(done, 'the round did not finish').toBe(true);

            const table = page.locator('[data-testid="bw-psi-table"]');
            await expect(table).toBeVisible();
            const home = table.locator('tbody tr').filter({ has: page.locator('td:first-child', { hasText: /^\s*\/\s*$/ }) });
            await expect(home).toContainText('55');
            await expect(home).toContainText('93');
            await expect(table.locator('tbody tr', { hasText: '/sample-page' })).toHaveCount(1);
            await expect(table).toContainText('3.2');
            await expect(detail).toContainText('2 pages need a look');
            // Why it is flagged, and what Google says to fix first.
            const notes = page.locator('[data-testid="bw-psi-notes"]');
            await expect(notes).toContainText('below 70');
            await expect(notes).toContainText('Fix first: Reduce unused JavaScript');
            await expect(page.locator('[data-testid="bw-psi-history"] tbody tr').first()).toBeVisible();
          },
        ],
        [
          'a stranger cannot start one',
          async () => {
            const api = await request.newContext({ baseURL });

            try {
              const res = await api.post(SETTINGS_PATH, {
                form: { blueworx_psi_now: '1', blueworx_psi_nonce: 'nope' },
                maxRedirects: 0,
              });
              expect(res.status()).toBe(302);
              expect(res.headers().location).not.toContain('blueworx_speed=');
            } finally {
              await api.dispose();
            }
          },
        ],
        [
          'restore',
          async () => {
            await page.goto(SETTINGS_PATH);
            await setFeature(page, 'pagespeed', true);
            await page.locator('#blueworx_psi_threshold').fill(wasLevel);
            await page.locator('#blueworx_psi_pages').fill(wasPages);
            await setFeature(page, 'pagespeed', wasOn);
            await save(page);
          },
        ],
      ]);
    } finally {
      await cron.dispose();
      removeFakeGoogle();
    }
  });

  test('the collector takes a report only with its key, and lists the site', async ({ page }) => {
    // It replaces the collector's shared key, so it never runs against a site that is in use.
    test.skip(!isHarness, 'Only on a disposable local WordPress: this replaces the collector key.');


    await login(page);
    await page.goto(SETTINGS_PATH);
    await openSectionFor(page, 'pagespeed_hub');
    const wasOn = await featureIsOn(page, 'pagespeed_hub');
    const api = await request.newContext({ baseURL });
    const report = {
      site: 'https://playwright-site.example.com/',
      name: 'Playwright Site',
      plugin: '1.107.0',
      level: 70,
      results: [
        { path: '/', strategy: 'mobile', score: 41, lcp: 5200 },
        { path: '/', strategy: 'desktop', score: 88, lcp: 1900 },
      ],
      flags: [{ path: '/', strategy: 'mobile', score: 41, reason: 'below' }],
    };

    try {
      await restoreAll([
        [
          'switched off, it refuses',
          async () => {
            if (wasOn) {
              await setFeature(page, 'pagespeed_hub', false);
              await save(page);
            }
            const res = await api.post(ROUTE, { data: report, headers: { Authorization: `Bearer ${HUB_KEY}` } });
            expect(res.status()).toBe(404);
          },
        ],
        [
          'switched on with a key',
          async () => {
            await page.goto(SETTINGS_PATH);
            await setFeature(page, 'pagespeed_hub', true);
            await page.locator('#blueworx_psi_hub_key').fill(HUB_KEY);
            await save(page);

            await openSectionFor(page, 'pagespeed_hub');
            // The key is not shown again.
            await expect(page.locator('#blueworx_psi_hub_key')).toHaveValue('');
            await expect(page.locator('#blueworx_psi_hub_key')).toHaveAttribute('placeholder', 'A key is saved');
          },
        ],
        [
          'only the key gets in',
          async () => {
            expect((await api.post(ROUTE, { data: report })).status()).toBe(403);
            expect((await api.post(ROUTE, { data: report, headers: { Authorization: 'Bearer wrong-key' } })).status()).toBe(403);
            expect((await api.post(ROUTE, { data: report, headers: { Authorization: HUB_KEY } })).status()).toBe(403);
            expect((await api.post(ROUTE, { data: { site: 'x' }, headers: { Authorization: `Bearer ${HUB_KEY}` } })).status()).toBe(400);

            const ok = await api.post(ROUTE, { data: report, headers: { Authorization: `Bearer ${HUB_KEY}` } });
            expect(ok.status()).toBe(200);
            expect((await ok.json()).stored).toBe(true);
          },
        ],
        [
          'the site is listed and the combined email answers either way',
          async () => {
            await page.goto(SETTINGS_PATH);
            await openSectionFor(page, 'pagespeed_hub');
            const table = page.locator('[data-testid="bw-psi-hub-table"]');
            await expect(table).toContainText('Playwright Site');
            await expect(table).toContainText('41');

            await page.locator('[data-testid="bw-psi-digest-now"]').click({ timeout: 60000 });
            await page.waitForURL(/blueworx_speed=digest_(sent|failed)/, { timeout: 60000 });
          },
        ],
        [
          'restore',
          async () => {
            await page.goto(SETTINGS_PATH);
            await setFeature(page, 'pagespeed_hub', wasOn);
            await save(page);
          },
        ],
      ]);
    } finally {
      await api.dispose();
    }
  });
});
