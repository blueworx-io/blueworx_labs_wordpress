<?php
/**
 * Cookie consent: the pure parts.
 *
 * What switching on has to do, the house defaults, how a tracking script is
 * held back for consent, how the screen's fields are cleaned, and what the
 * status card says.
 *
 * Run with: php tests/php/consent-test.php
 *
 * @package BlueWorxLabs
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals
// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- Test stubs mirror core signatures.
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter
// phpcs:disable WordPress.WP.EnqueuedResources -- Tag strings under test, never printed.

require __DIR__ . '/stubs.php';

define( 'WP_PLUGIN_DIR', __DIR__ );

function add_action( $hook, $callback, $priority = 10, $args = 1 ) {}
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {}
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_url( $url ) {
	return str_replace( '&', '&#038;', (string) $url );
}
function sanitize_textarea_field( $text ) {
	return trim( strip_tags( (string) $text ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
}
function is_multisite() {
	return false;
}
function wp_get_nav_menus() {
	return array(
		(object) array(
			'term_id' => 12,
			'name'    => 'Footer',
		),
	);
}

require __DIR__ . '/../../includes/consent.php';

/**
 * A yes-or-no check.
 *
 * @param string $label What is being checked.
 * @param bool   $cond  Whether it held.
 * @return void
 */
function ok( $label, $cond ) {
	check( $label, (bool) $cond, true );
}

// What switching on has to do.
check( 'running already means nothing to do', 'nothing', blueworx_consent_plan( true, true, true ) );
check( 'installed but off means switch it on', 'activate', blueworx_consent_plan( true, false, false ) );
check( 'missing and allowed means install', 'install', blueworx_consent_plan( false, false, true ) );
check( 'missing and not allowed is said plainly', 'no-permission', blueworx_consent_plan( false, false, false ) );

// The house defaults.
$defaults = blueworx_consent_house_defaults( 12, 7 );
check( 'ask first', 'opt-in', $defaults['consent_model'] );
ok( 'block until agreed', true === $defaults['blocking_enabled'] && true === $defaults['banner_enabled'] );
ok( 'the scanner stays off', false === $defaults['auto_scan_enabled'] );
check( 'the banner links to the cookies page', 12, $defaults['cookie_policy_page_id'] );
check( 'and the privacy page', 7, $defaults['privacy_policy_page_id'] );

// The site's own look, and accept and reject side by side.
check( 'the banner wears the site palette', 'blueworx', $defaults['color_palette'] );
ok( 'and the site fonts', true === $defaults['use_site_fonts'] );
check( 'accept and reject as equals, then preferences', 'accept_all,decline,preferences', $defaults['button_order'] );

// Only the defaults a site has not had yet are applied.
check( 'a new site gets every default', array_keys( $defaults ), array_keys( blueworx_consent_defaults_due( 0, $defaults ) ) );
check( 'no footer menu means no menu link', '', $defaults['reconsent_menu_id'] );
check( 'the Cookie settings link goes in the footer menu', '5', blueworx_consent_house_defaults( 0, 7, 5 )['reconsent_menu_id'] );

// Finding the footer menu among the theme's menu locations.
check(
	'the menu in a footer location',
	5,
	blueworx_consent_footer_menu_id(
		array(
			'primary'     => 3,
			'footer-menu' => 5,
		)
	)
);
check(
	'an empty footer location is skipped',
	0,
	blueworx_consent_footer_menu_id(
		array(
			'footer'  => 0,
			'primary' => 3,
		)
	)
);
check( 'no locations, no menu', 0, blueworx_consent_footer_menu_id( array() ) );
check( 'a site that is up to date gets nothing', array(), blueworx_consent_defaults_due( BLUEWORX_CONSENT_DEFAULTS_VERSION, $defaults ) );

// The site palette, in SureCookie's shape.
$palette = blueworx_consent_site_palette(
	array(
		'--color-primary'       => '#2f5bea',
		'--color-primary-hover' => '#2649c0',
		'--color-bg'            => '#ffffff',
		'--color-text'          => '#16181d',
	)
);
check( 'the palette is the site palette', 'blueworx', $palette['id'] );
check( 'accept is the main colour', '#2f5bea', $palette['acceptButton'] );
check( 'hover is the main colour on hover', '#2649c0', $palette['acceptButtonHover'] );
check( 'reject looks exactly like accept', $palette['acceptButton'], $palette['declineButton'] );
check( 'the banner is the page background', '#ffffff', $palette['bgColor'] );
check( 'with the page text', '#16181d', $palette['textColor'] );
check( 'no main colour means no palette', array(), blueworx_consent_site_palette( array() ) );
check( 'a value that is not a colour is not passed on', array(), blueworx_consent_site_palette( array( '--color-primary' => 'red;}' ) ) );
check( 'a missing hover falls back to the main colour', '#2f5bea', blueworx_consent_site_palette( array( '--color-primary' => '#2f5bea' ) )['acceptButtonHover'] );

$palettes = blueworx_consent_with_site_palette( array( 'green-lime' => array( 'id' => 'green-lime' ) ), $palette );
ok( 'the site palette joins SureCookie\'s own', isset( $palettes['green-lime'], $palettes['blueworx'] ) );
check( 'and nothing joins when there is none', array( 'green-lime' ), array_keys( blueworx_consent_with_site_palette( array( 'green-lime' => array() ), array() ) ) );

// The theme's colours, wherever the theme keeps them.
$astra  = array(
	'acceptButton'      => '#0170b9',
	'acceptButtonHover' => '#3a3a3a',
	'bgColor'           => '#ffffff',
	'textColor'         => '#4b4f58',
);
$colors = blueworx_consent_theme_colors( $astra, array( 'primary' => '#ff0000' ), array() );
check( 'Astra\'s palette comes first', '#0170b9', $colors['--color-primary'] );
check( 'with its hover, background and text', array( '#3a3a3a', '#ffffff', '#4b4f58' ), array( $colors['--color-primary-hover'], $colors['--color-bg'], $colors['--color-text'] ) );
$colors = blueworx_consent_theme_colors(
	array(),
	array(
		'primary' => '#6ec1e4',
		'text'    => '#7a7a7a',
	),
	array()
);
check( 'then the Elementor kit', array( '#6ec1e4', '#7a7a7a' ), array( $colors['--color-primary'], $colors['--color-text'] ) );
$styles = array(
	'background' => 'var:preset|color|base',
	'text'       => 'var(--wp--preset--color--contrast)',
	'button'     => 'var:preset|color|accent-1',
	'presets'    => array(
		'base'     => '#FFFFFF',
		'contrast' => '#111111',
		'accent-1' => '#FFEE58',
	),
);
$colors = blueworx_consent_theme_colors( array(), array(), $styles );
check( 'then a block theme\'s button colour', '#FFEE58', $colors['--color-primary'] );
check( 'and its named background and text', array( '#FFFFFF', '#111111' ), array( $colors['--color-bg'], $colors['--color-text'] ) );
unset( $styles['button'] );
check( 'without a button colour, the colour named primary', '', blueworx_consent_theme_colors( array(), array(), $styles )['--color-primary'] );
$styles['presets']['primary'] = '#2f5bea';
check( 'is used when there is one', '#2f5bea', blueworx_consent_theme_colors( array(), array(), $styles )['--color-primary'] );
check( 'a pointer to a colour that is not there is nothing', '', blueworx_consent_style_color( 'var:preset|color|missing', array() ) );
check( 'a plain colour is itself', '#123456', blueworx_consent_style_color( '#123456', array() ) );
// See-through theme colours are flattened onto the page, as the eye sees them.
check( 'a colour with see-through is laid over the background', '#3f3f3f', blueworx_consent_flatten_color( '#000000bf', '#fcfcfc' ) );
check( 'the short form too', '#777777', blueworx_consent_flatten_color( '#0008', '#ffffff' ) );
check( 'a solid colour is left alone', '#3355ff', blueworx_consent_flatten_color( '#3355ff', '#ffffff' ) );
check( 'with no background, over white', '#7f7f7f', blueworx_consent_flatten_color( '#00000080', '' ) );
$colors = blueworx_consent_theme_colors(
	array(),
	array(),
	array(
		'background' => 'var:preset|color|base',
		'text'       => 'var:preset|color|contrast',
		'button'     => 'var:preset|color|contrast',
		'presets'    => array(
			'base'     => '#fcfcfc',
			'contrast' => '#000000bf',
		),
	)
);
check( 'a block theme\'s see-through button colour comes out solid', array( '#3f3f3f', '#3f3f3f' ), array( $colors['--color-primary'], $colors['--color-text'] ) );
check( 'nothing to read means no palette', array(), blueworx_consent_site_palette( blueworx_consent_theme_colors( array(), array(), array() ) ) );

// The banner's own message links to the cookie policy.
check(
	'a link to the policy follows the message',
	'We use cookies. <a href="http://x/cookies/">Cookies</a>',
	blueworx_consent_message_with_policy( 'We use cookies.', 'http://x/cookies/', 'Cookies' )
);
check( 'a message with its own link is left alone', 'See <a href="/p">our policy</a>.', blueworx_consent_message_with_policy( 'See <a href="/p">our policy</a>.', 'http://x/cookies/', 'Cookies' ) );
check( 'no policy page, no link', 'We use cookies.', blueworx_consent_message_with_policy( 'We use cookies.', '', 'Cookies' ) );
check( 'the label is escaped', 'Hi <a href="http://x/c/">A &amp; B</a>', blueworx_consent_message_with_policy( 'Hi', 'http://x/c/', 'A & B' ) );

// Holding a script back, the way SureCookie does it.
check(
	'an inline script',
	'<script type="text/plain" data-surecookie-category="analytics" data-surecookie-name="Google Tag Manager" data-surecookie-original-type="none">',
	blueworx_consent_gate_script_tag( '<script>', 'analytics', 'Google Tag Manager' )
);
check(
	'a script with an address keeps its other attributes and moves the address',
	'<script type="text/plain" data-surecookie-category="analytics" data-surecookie-name="Google Analytics" data-surecookie-original-type="none" data-surecookie-src="https://www.googletagmanager.com/gtag/js?id=G-1" async>',
	blueworx_consent_gate_script_tag( '<script async src="https://www.googletagmanager.com/gtag/js?id=G-1">', 'analytics', 'Google Analytics' )
);
check(
	'marketing is marketing, anything else is analytics',
	'marketing',
	preg_match( '/data-surecookie-category="([a-z]+)"/', blueworx_consent_gate_script_tag( '<script>', 'marketing', 'Meta Pixel' ), $m ) ? $m[1] : ''
);
check( 'an unknown category is analytics', 'analytics', preg_match( '/data-surecookie-category="([a-z]+)"/', blueworx_consent_gate_script_tag( '<script>', 'other', 'X' ), $m ) ? $m[1] : '' );
check( 'a tag already held back is left alone', '<script type="text/plain" data-surecookie-category="marketing">', blueworx_consent_gate_script_tag( '<script type="text/plain" data-surecookie-category="marketing">', 'analytics', 'X' ) );
check( 'something that is not an opening script tag is left alone', '<noscript>', blueworx_consent_gate_script_tag( '<noscript>', 'analytics', 'X' ) );
ok( 'a type attribute is replaced, not doubled', 1 === substr_count( blueworx_consent_gate_script_tag( '<script type="text/javascript">', 'analytics', 'X' ), ' type=' ) );

// Cleaning the screen.
$clean = blueworx_consent_clean_settings(
	array(
		'blueworx_consent_message_heading'     => '  Cookies <b>here</b> ',
		'blueworx_consent_message_description' => "We use them.\nSecond line.",
		'blueworx_consent_banner_position'     => 'sideways',
	)
);
check( 'the heading is plain text', 'Cookies here', $clean['message_heading'] );
check( 'the message keeps its lines', "We use them.\nSecond line.", $clean['message_description'] );
check( 'an unknown position falls back to the first', 'bottom', $clean['banner_position'] );
// The way back to the choices: a Cookie settings link in a menu, through
// SureCookie's own menu setting. Free SureCookie has no floating button.
ok( 'the floating button is not offered, free SureCookie does not have one', ! isset( blueworx_consent_fields()['floating_widget_enabled'] ) );
check( 'no menu by default', '', $clean['reconsent_menu_id'] );
check( 'a menu on the site can be chosen', '12', blueworx_consent_clean_settings( array( 'blueworx_consent_reconsent_menu_id' => '12' ) )['reconsent_menu_id'] );
check( 'a menu that is not on the site cannot', '', blueworx_consent_clean_settings( array( 'blueworx_consent_reconsent_menu_id' => '99' ) )['reconsent_menu_id'] );
check( 'menus are offered by name', 'Footer', blueworx_consent_fields()['reconsent_menu_id']['options']['12'] );
check( 'top is allowed', 'top', blueworx_consent_clean_settings( array( 'blueworx_consent_banner_position' => 'top' ) )['banner_position'] );

// The status card.
check( 'off', 'info', blueworx_consent_status( false, false, false, null )['tone'] );
check( 'running', 'success', blueworx_consent_status( true, true, true, null )['tone'] );
$failed = blueworx_consent_status(
	true,
	false,
	false,
	array(
		'status'  => 'failed',
		'message' => 'No connection.',
		'time'    => 1,
	)
);
check( 'a failed install is a danger', 'danger', $failed['tone'] );
check( 'and says what went wrong', 'No connection.', $failed['text'] );
check( 'installed but off is a warning', 'warning', blueworx_consent_status( true, false, true, null )['tone'] );
ok( 'and says so', false !== strpos( blueworx_consent_status( true, false, true, null )['title'], 'switched off' ) );
ok( 'not installed says so', false !== strpos( blueworx_consent_status( true, false, false, null )['title'], 'not installed' ) );

finish();
