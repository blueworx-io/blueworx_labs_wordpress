import {
  test,
  expect,
  isPlaceholder,
  ADMIN_USER,
  ADMIN_PASS,
  baseURL,
  login,
} from './helpers.js';

const USERS_ROUTE = '/wp-json/wp/v2/users';

test.describe('Browser security headers', () => {
  test.skip(
    isPlaceholder || !ADMIN_USER || !ADMIN_PASS,
    'No real staging/preview URL and/or WP_ADMIN_USER / WP_ADMIN_PASS configured yet.'
  );

  test('the home page carries the security headers', async ({ request }) => {
    const response = await request.get(`${baseURL}/`);
    const headers = response.headers();

    expect(headers['x-frame-options']).toBe('SAMEORIGIN');
    expect(headers['x-content-type-options']).toBe('nosniff');
    expect(headers['referrer-policy']).toBe('strict-origin-when-cross-origin');

    // Only meaningful over HTTPS; the local test site is plain HTTP.
    if (baseURL.startsWith('https://')) {
      expect(headers['strict-transport-security']).toContain('max-age=');
    } else {
      expect(headers['strict-transport-security']).toBeUndefined();
    }
  });

  test('a post embed can still be framed by other sites, a normal page cannot', async ({ request }) => {
    // Any published post will do; the sample post may have been deleted.
    const posts = await request.get(`${baseURL}/wp-json/wp/v2/posts?per_page=1&_fields=id`);
    const [post] = posts.ok() ? await posts.json() : [];
    test.skip(!post, 'This site has no published post to embed.');

    const embed = await request.get(`${baseURL}/?p=${post.id}&embed=true`);
    expect(embed.status()).toBe(200);
    expect(embed.headers()['x-frame-options']).toBeUndefined();
    // Everything else on the embed response is still protected.
    expect(embed.headers()['x-content-type-options']).toBe('nosniff');

    const page = await request.get(`${baseURL}/?p=${post.id}`);
    expect(page.headers()['x-frame-options']).toBe('SAMEORIGIN');
  });

  test('the block editor still loads and works', async ({ page }) => {
    await login(page);
    await page.goto('/wp-admin/post-new.php');
    await page.waitForFunction(() => window.wp && window.wp.apiFetch);

    const me = await page.evaluate(async () => {
      const user = await window.wp.apiFetch({ path: '/wp/v2/users/me' });
      return typeof user.id;
    });

    expect(me).toBe('number');
  });

  test('the customizer preview still loads', async ({ page }) => {
    await login(page);

    // The preview frame's own page, as the server sent it.
    const previewResponse = page.waitForResponse(
      (r) => r.url().includes('customize_messenger_channel') && r.request().resourceType() === 'document',
      { timeout: 60_000 }
    );
    const response = await page.goto('/wp-admin/customize.php');

    expect(response.status()).toBeLessThan(400);
    await expect(page.locator('#customize-controls, .wp-full-overlay')).not.toHaveCount(0);

    // The controls appear even when the browser refuses the preview frame, so
    // check the frame itself holds a rendered site page. WordPress puts classes
    // on a page's body; a browser error page has none.
    await expect
      .poll(
        async () => {
          const frame = page.frames().find((f) => f.url().includes('customize_messenger_channel'));
          if (!frame) return '';
          return frame.evaluate(() => document.body.className).catch(() => '');
        },
        { timeout: 60_000 }
      )
      .toMatch(/\b(home|blog|page|single|archive)\b/);

    // A themed error page also has body classes, so rule that out, and check
    // the frame is the site's own page.
    const preview = await previewResponse;
    expect(preview.status()).toBeLessThan(400);
    expect(preview.headers()['content-type']).toContain('text/html');

    const frame = page.frames().find((f) => f.url().includes('customize_messenger_channel'));
    expect(frame.url().startsWith(baseURL)).toBe(true);
    expect(await frame.evaluate(() => document.body.className)).not.toMatch(/\berror404\b/);
    expect(await frame.evaluate(() => document.querySelectorAll('body *').length)).toBeGreaterThan(5);
  });
});

test.describe('The public user list stays shut', () => {
  test.skip(
    isPlaceholder || !ADMIN_USER || !ADMIN_PASS,
    'No real staging/preview URL and/or WP_ADMIN_USER / WP_ADMIN_PASS configured yet.'
  );

  test('capital letters in the route do not get past the rule', async ({ request }) => {
    // Core matches routes without regard to case, so this reaches the same
    // handler as /wp/v2/users.
    const response = await request.get(`${baseURL}/wp-json/WP/v2/Users`);

    expect(response.status()).toBe(401);
  });

  test('the ?rest_route form is refused too', async ({ request }) => {
    const response = await request.get(`${baseURL}/?rest_route=/wp/v2/users`);

    expect(response.status()).toBe(401);
  });

  test('the plain route is refused', async ({ request }) => {
    const response = await request.get(`${baseURL}${USERS_ROUTE}`);

    expect(response.status()).toBe(401);
  });
});
