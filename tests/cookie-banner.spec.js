/* global document, window, getComputedStyle */
/**
 * The cookie banner, as a visitor meets it.
 *
 * What the card asks for, checked in a real browser: the banner shows on a
 * first visit, Accept All and Decline are equally easy, nothing from Google
 * Analytics runs or sets a cookie before accepting or after declining, a
 * visit counts once accepted, the choice is remembered, the banner wears the
 * theme's colours and fonts, and it fits a phone screen.
 *
 * The test site runs a block theme, so the banner's colour is checked against
 * the theme's own button colour. The Cookie settings link goes into a classic
 * footer menu, which a block theme does not have, so it is not checked here.
 *
 * Google itself is not contacted: the Analytics script is answered by a stand
 * in that does what matters here, sets _ga and sends a page view, so the test
 * proves when the site lets Analytics run, without depending on Google.
 *
 * Switching consent on downloads SureCookie from wordpress.org (about 7MB)
 * the first time it runs on a site.
 */

import {
  test,
  expect,
  isPlaceholder,
  ADMIN_USER,
  ADMIN_PASS,
  login,
  cacheBust,
  setFeature,
  featureIsOn,
  saveEnhancements,
  restoreAll,
} from './helpers.js';

const SETTINGS_PATH = '/wp-admin/admin.php?page=blueworx-labs-wordpress';
const TRACKING_PATH = '/wp-admin/admin.php?page=blueworx-tracking';
const GA_ID = 'G-BANNER123';

// The stand-in for gtag.js: what real Analytics does on a page view.
const FAKE_GTAG = `
  document.cookie = '_ga=GA1.1.1234567890.1234567890; path=/; max-age=63072000';
  fetch('https://www.google-analytics.com/g/collect?v=2&en=page_view&tid=${GA_ID}', { method: 'POST', mode: 'no-cors' });
`;

async function switchFeature(page, feature, on) {
  await page.goto(SETTINGS_PATH);
  await setFeature(page, feature, on);
  await saveEnhancements(page);
}

/** As in cookie-consent.spec.js: the save may install SureCookie inside the request. */
async function switchConsent(page, on) {
  await page.goto(SETTINGS_PATH);
  await setFeature(page, 'cookie_consent', on);
  await page.getByRole('button', { name: 'Save Changes' }).click({ timeout: 300_000 });
  await expect(page.locator('.bw-notice--success').first()).toContainText('Settings saved', { timeout: 300_000 });
}

async function readGa(page) {
  await page.goto(TRACKING_PATH);
  return page.inputValue('#blueworx_tracking_ga');
}

async function saveGa(page, ga) {
  await page.goto(TRACKING_PATH);
  await page.fill('#blueworx_tracking_ga', ga);
  await page.locator('.bw-savebar button[type="submit"]').click();
  await page.waitForLoadState('domcontentloaded');
}

/**
 * A first-time visitor: a fresh browser with no cookies, with Analytics
 * answered by the stand in and every page view it sends counted.
 */
async function newVisitor(browser, options = {}) {
  const context = await browser.newContext(options);
  const hits = [];

  await context.route('**/gtag/js**', (route) =>
    route.fulfill({ status: 200, contentType: 'application/javascript', body: FAKE_GTAG })
  );
  await context.route('**/g/collect**', (route) => {
    hits.push(route.request().url());
    return route.fulfill({ status: 204, body: '' });
  });

  const page = await context.newPage();
  await page.emulateMedia({ reducedMotion: 'reduce' });

  return {
    context,
    page,
    hits,
    gaCookie: async () => (await context.cookies()).find((c) => c.name === '_ga'),
  };
}

test.describe('Cookie banner', () => {
  test.skip(
    isPlaceholder || !ADMIN_USER || !ADMIN_PASS,
    'No real staging/preview URL and/or WP_ADMIN_USER / WP_ADMIN_PASS configured yet.'
  );

  test('asks first, keeps Analytics out until accepted, remembers the answer and wears the site look', async ({ page, browser }) => {
    test.setTimeout(480_000);
    page.setDefaultNavigationTimeout(300_000);

    await login(page);
    await page.goto(SETTINGS_PATH);
    const trackingWasOn = await featureIsOn(page, 'tracking_codes');
    const consentWasOn = await featureIsOn(page, 'cookie_consent');
    let gaBefore = null;
    const visitors = [];

    try {
      if (!trackingWasOn) await switchFeature(page, 'tracking_codes', true);
      gaBefore = await readGa(page);
      await saveGa(page, GA_ID);
      if (!consentWasOn) await switchConsent(page, true);

      // A first visit: the banner asks, and nothing has run yet.
      const first = await newVisitor(browser);
      visitors.push(first);
      await first.page.goto(cacheBust('/'));
      const banner = first.page.locator('#surecookie-public-root');
      const accept = banner.getByRole('button', { name: 'Accept All' });
      const decline = banner.getByRole('button', { name: 'Decline' });
      await expect(accept).toBeVisible();
      await expect(decline).toBeVisible();
      // Only Essential is left off: it says no in different words.
      await expect(banner.getByRole('button', { name: 'Only Essential' })).toHaveCount(0);

      // Equally easy: the same size of button, in the same colour.
      const look = (el) =>
        el.evaluate((node) => {
          const s = getComputedStyle(node);
          return { bg: s.backgroundColor, color: s.color, font: s.fontSize, padding: s.padding, family: s.fontFamily };
        });
      const acceptLook = await look(accept);
      const declineLook = await look(decline);
      expect(declineLook.bg).toBe(acceptLook.bg);
      expect(declineLook.color).toBe(acceptLook.color);
      expect(declineLook.font).toBe(acceptLook.font);
      expect(declineLook.padding).toBe(acceptLook.padding);

      // The theme's look: the colour of the theme's own buttons, and the
      // page's own font.
      const primary = await first.page.evaluate(() => {
        const probe = document.createElement('button');
        probe.className = 'wp-element-button';
        document.body.appendChild(probe);
        const parse = (c) => (c.match(/[\d.]+/g) || []).map(Number);
        const [r, g, b, a = 1] = parse(getComputedStyle(probe).backgroundColor);
        probe.remove();
        if (a === 0) return 'rgba(0, 0, 0, 0)';
        // A see-through button colour, as it looks on the page.
        const [br, bgr, bb] = parse(getComputedStyle(document.body).backgroundColor || 'rgb(255, 255, 255)');
        const mix = (f, k) => Math.floor(f * a + k * (1 - a));
        return `rgb(${mix(r, br)}, ${mix(g, bgr)}, ${mix(b, bb)})`;
      });
      expect(primary).not.toBe('rgba(0, 0, 0, 0)');
      expect(acceptLook.bg).toBe(primary);
      const bodyFont = await first.page.evaluate(() => getComputedStyle(document.body).fontFamily);
      expect(acceptLook.family).toBe(bodyFont);
      expect(acceptLook.family).not.toContain('Figtree');


      // Before anyone answers: no Analytics, no cookie, no page view.
      await first.page.waitForTimeout(1500);
      expect(await first.gaCookie()).toBeUndefined();
      expect(first.hits).toHaveLength(0);

      // Declined: still nothing, on this page or the next.
      await decline.click();
      await expect(accept).toBeHidden();
      await first.page.waitForTimeout(1500);
      expect(await first.gaCookie()).toBeUndefined();
      expect(first.hits).toHaveLength(0);
      await first.page.goto(cacheBust('/'));
      // Remembered: the banner does not ask again.
      await expect(first.page.locator('#surecookie-public-root').getByRole('button', { name: 'Decline' })).toBeHidden();
      await first.page.waitForTimeout(1500);
      expect(await first.gaCookie()).toBeUndefined();
      expect(first.hits).toHaveLength(0);

      // Accepted on a first visit: the visit counts straight away, and so
      // does every page after it, without the banner asking again.
      const second = await newVisitor(browser);
      visitors.push(second);
      await second.page.goto(cacheBust('/'));
      await second.page.locator('#surecookie-public-root').getByRole('button', { name: 'Accept All' }).click();
      await expect.poll(() => second.hits.length).toBe(1);
      expect(await second.gaCookie()).toBeDefined();
      await second.page.goto(cacheBust('/'));
      await expect.poll(() => second.hits.length).toBe(2);
      await expect(second.page.locator('#surecookie-public-root').getByRole('button', { name: 'Accept All' })).toBeHidden();

      // On a phone: both answers are on screen without scrolling.
      const phone = await newVisitor(browser, { viewport: { width: 375, height: 667 }, isMobile: true, hasTouch: true });
      visitors.push(phone);
      await phone.page.goto(cacheBust('/'));
      const phoneBanner = phone.page.locator('#surecookie-public-root');
      for (const name of ['Accept All', 'Decline']) {
        const button = phoneBanner.getByRole('button', { name });
        await expect(button).toBeInViewport({ ratio: 1 });
      }
      const overflow = await phone.page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      expect(overflow).toBeLessThanOrEqual(0);
    } finally {
      await restoreAll([
        ['visitors', async () => { for (const v of visitors) await v.context.close(); }],
        [
          'cookie consent',
          async () => {
            await login(page);
            await page.goto(SETTINGS_PATH);
            if ((await featureIsOn(page, 'cookie_consent')) !== consentWasOn) {
              await switchConsent(page, consentWasOn);
            }
          },
        ],
        ['analytics id', async () => { if (gaBefore !== null) await saveGa(page, gaBefore); }],
        ['tracking codes', async () => { if (!trackingWasOn) await switchFeature(page, 'tracking_codes', false); }],
      ]);
    }
  });
});
