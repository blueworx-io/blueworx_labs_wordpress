# Cookie consent

The same module as the BlueWorx theme's (see its `docs/cookie-consent.md`),
kept in step with it. The plugin writes no consent code of its own: it uses
the free SureCookie plugin.

**Switching it on** (Enhancements › Analytics & Tracking › Cookie consent)
installs SureCookie from wordpress.org, switches it on and applies the house
defaults: ask first, block tracking until the visitor agrees, keep a consent
log, scanner off, Accept All and Decline side by side, the site's fonts, and
a banner linking to the privacy policy. SureCookie's own menu is removed; its
screens stay reachable from the plugin's Cookie consent screen.

**Colours.** The plugin does not own the site's design, so the banner takes
its colours from the theme: Astra's global palette, then the Elementor kit's
colours, then a block theme's button, background and text colours. With none
of those, SureCookie's own default colours stay.

**Changing their answer later.** A Cookie settings link goes into the menu in
the theme's footer location, picked when consent is switched on and changeable
on the Cookie consent screen. A block theme has no classic menus, so on one
the link has to be placed by hand with SureCookie's
`[surecookie_reconsent_button]` shortcode. Free SureCookie has no floating
button for this.

**Tracking codes** wait for consent: Tag Manager and Analytics for analytics
consent, the Meta pixel for marketing consent, and each starts the moment the
visitor agrees, with no reload. The no-script fallbacks are not printed.

**Switching it off** deactivates SureCookie; its settings and consent log stay
until the plugin is deleted.
