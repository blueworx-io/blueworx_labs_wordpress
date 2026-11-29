/**
 * Guest page cache: a signed-out visitor's page is sent with a header that lets
 * the server's page cache keep it, and a signed-in user, the cart, checkout and
 * account pages, a cart cookie and a search never get it.
 *
 * The store pages need WooCommerce, which the test site does not have, so a small
 * must-use file stands in for its three page checks. Like the stand-in in
 * tests/fake-store.js it only answers a request that sends its header, and stops
 * by itself after ten minutes.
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
import { MU_DIR, standInMustLoad } from './fake-store.js';

const SETTINGS_PATH = '/wp-admin/admin.php?page=blueworx-labs-wordpress';
const PAGES_FILE = path.join(MU_DIR, 'blueworx-test-store-pages.php');
const PAGES_HEADER = 'X-Bw-Fake-Pages';

function pagesSource(expires) {
  return [
    '<?php',
    `if ( time() <= ${Math.floor(expires)} && isset( $_SERVER['HTTP_X_BW_FAKE_PAGES'] ) ) {`,
    "  function is_cart() { return isset( $_SERVER['HTTP_X_BW_FAKE_PAGE'] ) && 'cart' === $_SERVER['HTTP_X_BW_FAKE_PAGE']; }",
    "  function is_checkout() { return isset( $_SERVER['HTTP_X_BW_FAKE_PAGE'] ) && 'checkout' === $_SERVER['HTTP_X_BW_FAKE_PAGE']; }",
    "  function is_account_page() { return isset( $_SERVER['HTTP_X_BW_FAKE_PAGE'] ) && 'account' === $_SERVER['HTTP_X_BW_FAKE_PAGE']; }",
    "  // A shortcode that says 'do not cache' while the page is being built.",
    "  add_action( 'wp_footer', function () { if ( isset( $_SERVER['HTTP_X_BW_FAKE_LATE'] ) && ! defined( 'DONOTCACHEPAGE' ) ) { define( 'DONOTCACHEPAGE', true ); } } );",
    '}',
    '',
  ].join('\n');
}

function removePages() {
  fs.rmSync(PAGES_FILE, { force: true });
}

async function save(page) {
  await page.getByRole('button', { name: 'Save Changes' }).click();
  await expect(page.locator('.bw-notice--success').first()).toContainText('Settings saved');
}

/** Whether a response tells the server's page cache it may keep the page. */
function isCacheable(res) {
  const cc = res.headers()['cache-control'] || '';
  return /\bpublic\b/.test(cc) && /s-maxage=\d+/.test(cc);
}

test.describe('Guest page cache', () => {
  test.skip(
    isPlaceholder || !ADMIN_USER || !ADMIN_PASS,
    'No real staging/preview URL and/or WP_ADMIN_USER / WP_ADMIN_PASS configured yet.'
  );

  test.afterEach(() => {
    removePages();
  });

  test('a repeat guest load is sent the cache header, and a tag on the link does not stop it', async () => {
    const guest = await request.newContext({ baseURL });
    try {
      for (let i = 0; i < 2; i += 1) {
        const res = await guest.get('/');
        expect(res.status()).toBe(200);
        expect(isCacheable(res), `visit ${i + 1}: ${res.headers()['cache-control']}`).toBe(true);
        expect(res.headers()['cache-control']).toMatch(/s-maxage=3600/);
      }

      const tagged = await guest.get('/?utm_source=news&utm_medium=email&fbclid=abc');
      expect(isCacheable(tagged)).toBe(true);
    } finally {
      await guest.dispose();
    }
  });

  test('a signed-in user, a search, a cart cookie and a form post never get it', async ({ page }) => {
    const guest = await request.newContext({ baseURL });
    const withCart = await request.newContext({
      baseURL,
      extraHTTPHeaders: { Cookie: 'woocommerce_items_in_cart=1; woocommerce_cart_hash=abc' },
    });
    try {
      expect(isCacheable(await guest.get('/?s=hello'))).toBe(false);
      expect(isCacheable(await guest.get('/?add-to-cart=12', { maxRedirects: 0 }))).toBe(false);
      expect(isCacheable(await guest.post('/'))).toBe(false);
      expect(isCacheable(await withCart.get('/'))).toBe(false);

      await login(page);
      const mine = await page.request.get('/');
      expect(mine.status()).toBe(200);
      expect(isCacheable(mine)).toBe(false);
      expect(mine.headers()['cache-control'] || '').toMatch(/no-cache|no-store|private/);
    } finally {
      await guest.dispose();
      await withCart.dispose();
    }
  });

  test('the cart, checkout and account pages never get it', async () => {
    fs.mkdirSync(MU_DIR, { recursive: true });
    fs.writeFileSync(PAGES_FILE, pagesSource(Date.now() / 1000 + 600));

    const guest = await request.newContext({ baseURL, extraHTTPHeaders: { [PAGES_HEADER]: '1' } });
    try {
      // The stand-in has to be answering, or the checks below prove nothing.
      const control = await guest.get('/');
      const loaded = isCacheable(control);
      if (standInMustLoad()) {
        expect(loaded, 'an ordinary page must still be cacheable with the stand-in loaded').toBe(true);
      } else {
        test.skip(!loaded, 'Needs the local test site.');
      }

      // A page that says 'do not cache' only while it is being built is caught too.
      const late = await guest.get('/', { headers: { 'X-Bw-Fake-Late': '1' } });
      expect(isCacheable(late), 'late DONOTCACHEPAGE').toBe(false);

      for (const kind of ['cart', 'checkout', 'account']) {
        const res = await guest.get('/', { headers: { 'X-Bw-Fake-Page': kind } });
        expect(res.status()).toBe(200);
        expect(isCacheable(res), kind).toBe(false);
      }
    } finally {
      removePages();
      await guest.dispose();
    }
  });

  test('it needs the automatic cache refresh, or nothing would empty the cache', async ({ page }) => {
    await login(page);
    await page.goto(SETTINGS_PATH);
    await openSectionFor(page, 'cache_auto');
    const was = await featureIsOn(page, 'cache_auto');
    const guest = await request.newContext({ baseURL });

    await restoreAll([
      [
        'refresh off',
        async () => {
          await setFeature(page, 'cache_auto', false);
          await save(page);
          expect(isCacheable(await guest.get('/'))).toBe(false);
        },
      ],
      [
        'restore',
        async () => {
          await page.goto(SETTINGS_PATH);
          await setFeature(page, 'cache_auto', was);
          await save(page);
          await guest.dispose();
        },
      ],
    ]);
  });

  test('it can be switched off per site, and back on', async ({ page }) => {
    await login(page);
    await page.goto(SETTINGS_PATH);
    await openSectionFor(page, 'guest_page_cache');
    const was = await featureIsOn(page, 'guest_page_cache');
    const guest = await request.newContext({ baseURL });

    await restoreAll([
      [
        'off',
        async () => {
          await setFeature(page, 'guest_page_cache', false);
          await save(page);
          expect(isCacheable(await guest.get('/'))).toBe(false);
        },
      ],
      [
        'on',
        async () => {
          await page.goto(SETTINGS_PATH);
          await setFeature(page, 'guest_page_cache', true);
          await save(page);
          expect(isCacheable(await guest.get('/'))).toBe(true);
        },
      ],
      [
        'restore',
        async () => {
          await page.goto(SETTINGS_PATH);
          await setFeature(page, 'guest_page_cache', was);
          await save(page);
          await guest.dispose();
        },
      ],
    ]);
  });
});
