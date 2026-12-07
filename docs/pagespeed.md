# Google speed checks

Built in 1.107.0 (Forge card wrk_06610badc9a9cdeead2b2381d5, GitHub issue 272).

## What it is

Every site that runs this plugin asks Google (PageSpeed Insights, which runs
Lighthouse) to check its own home page and up to four other pages, on a phone and
on a desktop, once a week. It keeps the last 26 rounds, flags what is poor, and
sends the result to one place.

It sits beside the two older speed functions and does not replace them:

| Function | Measures | Where |
|---|---|---|
| Slow-page log, Weekly speed report | How long the **server** takes, the object cache, slow pages | `speed-monitor.php`, `speed-report.php` |
| Google speed checks (new) | What a **visitor's browser** gets: Google's score, load times, what to fix | `pagespeed.php` |
| Collector (new, off by default) | Gathers every site's Google results into one email | `pagespeed-hub.php` |

## Setting it up across all sites

1. **One Google API key.** In Google Cloud, create a key with the PageSpeed Insights
   API switched on. Put it on every site as `define( 'BLUEWORX_PSI_API_KEY', '...' );`
   in `wp-config.php` (kept out of the database and the repo). Without a key Google
   refuses after a few checks.
2. **One collecting site.** Pick the site that will send the combined email (the
   Forge site is the natural choice). Under Enhancements, Performance, switch on
   **Collect speed checks from other sites** and set a collector key of 24 or more
   letters and numbers (or `define( 'BLUEWORX_PSI_HUB_KEY', '...' );`). The collector
   is off everywhere else: it opens a route.
3. **Every other site** gets two lines in `wp-config.php`:
   `define( 'BLUEWORX_PSI_HUB_URL', 'https://the-collector.example' );` and
   `define( 'BLUEWORX_PSI_HUB_SITE_KEY', '...' );` (the same key). Both can instead be
   set on the screen. The address must be https.
4. The combined email goes to the speed report address (`info@blueworx.com` unless
   changed). A site with no collector set emails only when one of its pages is
   flagged.

The check runs by itself on every site after the update, a few hours apart per site
so Google is not asked by all of them at once. A site that Google cannot reach
(local, private or `.test` addresses) says so on its screen and runs nothing.

Knobs, for code that needs them: filters `blueworx_psi_paths`, `blueworx_psi_max_pages`,
`blueworx_psi_threshold`, `blueworx_psi_drop_points`, `blueworx_psi_api_key`,
`blueworx_psi_site_is_public`, `blueworx_psi_step_delay`.

## The first full round (not done yet)

The card asks for one run across every site and a list of findings. That needs the
plugin live on those sites and the keys above in place, so it is a step for after
this version is released, not part of the code change:

1. Release 1.107.0 and let the sites update themselves.
2. Set up the key and the collector as above.
3. On the collector, press **Send the combined email now** once the sites have
   reported (or wait for the weekly one). Use **Check speed now** on any site to
   start it sooner.
4. Sort the findings into three piles:
   - **Safe for every site**: add it to this plugin as a function with its own switch.
   - **A rule for new sites**: add it to the Foundation repo (draft below).
   - **One site only**: a Forge task on that site.

## Draft rules for the Foundation repo

These are written from what Google's checks and our own speed defaults reward. They
belong in the Foundation repo's docs as a "fast sites" page, with a line in the
plugin starter prompt that points at it. They are a draft: the first full round
should confirm or change them before they are final.

1. **Pass the Google check before launch.** A new site scores 90 or more on the
   phone for its home page and its key pages (the agreed floor for any live site is
   70, the level the plugin flags below).
2. **The page cache must answer signed-out visitors.** Nothing on a public page may
   set a cookie or send `no-cache` for a guest. See the Guest page cache function.
3. **A persistent object cache** (Redis) on every server, and the weekly speed
   report must call it "Working".
4. **Images.** Every image has its width and height in the markup, is no bigger than
   it is shown, is served as WebP or AVIF, and is lazy-loaded unless it is the main
   picture at the top of the page. The main top picture is preloaded and never
   lazy-loaded.
5. **Fonts.** Self-hosted, WOFF2, `font-display: swap`, no more than two families and
   four weights, the first ones preloaded.
6. **Scripts.** No script blocks the page's first paint: everything is deferred or
   loaded after the page. Tracking codes and chat widgets load after the page is
   interactive. A new third-party script needs a reason written in the pull request.
7. **No layout jump.** Nothing that loads late (banners, cookie notices, embeds,
   fonts) may move text that is already on screen.
8. **Section blocks stay server-rendered**, with no client framework added to a page
   that does not need one.
9. **Animation** uses transforms and opacity only, and GSAP loads only on pages that
   use it.
10. **Everything stays measurable.** Switch the Google speed checks and the weekly
    speed report on for every new site from day one, and send results to the
    collector.
