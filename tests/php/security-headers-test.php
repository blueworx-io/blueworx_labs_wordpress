<?php
/**
 * Browser security headers sent on front-end pages.
 *
 * The rules are pure — which headers, and when to hold them back — so they are
 * checked here. tests/security-headers.spec.js proves a running site sends them.
 *
 * Run with: php tests/php/security-headers-test.php
 *
 * @package BlueWorxLabs
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals

require __DIR__ . '/stubs.php';

$GLOBALS['hooks'] = array();

// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- Test stubs mirror core signatures.

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['hooks'][ $hook ] = array(
		'callback' => $callback,
		'priority' => $priority,
		'args'     => $args,
	);
}

function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	add_filter( $hook, $callback, $priority, $args );
}

function remove_action() {}

function blueworx_feature_enabled( $feature ) {
	return ! empty( $GLOBALS['features'][ $feature ] );
}

function is_ssl() {
	return ! empty( $GLOBALS['ssl'] );
}

function current_user_can( $cap, $post_id = 0 ) {
	return 'edit_post' === $cap && in_array( $post_id, (array) $GLOBALS['can_edit'], true );
}

function absint( $value ) {
	return abs( (int) $value );
}

function wp_unslash( $value ) {
	return $value;
}

function is_embed() {
	return ! empty( $GLOBALS['embed'] );
}

function is_customize_preview() {
	return ! empty( $GLOBALS['customizer'] );
}

// phpcs:enable Squiz.Commenting.FunctionComment.Missing

$GLOBALS['features']['security_headers'] = true;

require __DIR__ . '/../../includes/security-hardening.php';

echo "Which headers go out\n";

$GLOBALS['can_edit'] = array();
$GLOBALS['embed']    = false;
$GLOBALS['ssl']      = true;
$https               = blueworx_security_headers();

check( 'X-Frame-Options allows only the same site', $https['X-Frame-Options'], 'SAMEORIGIN' );
check( 'X-Content-Type-Options is nosniff', $https['X-Content-Type-Options'], 'nosniff' );
check( 'Referrer-Policy is strict-origin-when-cross-origin', $https['Referrer-Policy'], 'strict-origin-when-cross-origin' );
check( 'Strict-Transport-Security is sent over HTTPS', isset( $https['Strict-Transport-Security'] ), true );
check(
	'and lasts at least six months',
	(bool) preg_match( '/max-age=(\d+)/', $https['Strict-Transport-Security'], $m ) && (int) $m[1] >= 15552000,
	true
);

$GLOBALS['ssl'] = false;
$http           = blueworx_security_headers();

check( 'Strict-Transport-Security is never sent over plain HTTP', isset( $http['Strict-Transport-Security'] ), false );
check( 'the other three still go out over HTTP', count( $http ), 3 );

echo "\nAdded to the page headers\n";

$out = blueworx_add_security_headers( array( 'Content-Type' => 'text/html' ) );
check( 'existing headers are kept', $out['Content-Type'], 'text/html' );
check( 'the new ones are added', $out['X-Frame-Options'], 'SAMEORIGIN' );

$out = blueworx_add_security_headers( array( 'x-frame-options' => 'DENY' ) );
check( 'a header another plugin already set wins, whatever its letter case', $out['x-frame-options'], 'DENY' );
check( 'and is not sent twice', isset( $out['X-Frame-Options'] ), false );

check( 'a non-array is passed through untouched', blueworx_add_security_headers( null ), null );

$GLOBALS['filters']['blueworx_queued_headers'] = function () {
	return array( 'X-Frame-Options: DENY' );
};
$out = blueworx_add_security_headers( array() );
check( 'a header already queued with PHP wins over the default', isset( $out['X-Frame-Options'] ), false );
check( 'the others are still added', $out['X-Content-Type-Options'], 'nosniff' );
unset( $GLOBALS['filters']['blueworx_queued_headers'] );

echo "\nPost embeds on other sites\n";

$GLOBALS['embed'] = true;
check( 'the WordPress embed template may be framed by other sites', blueworx_template_is_embed( '/theme/embed.php' ), true );
check( 'so may a theme variant of it', blueworx_template_is_embed( '/theme/embed-post.php' ), true );
check(
	'but a regular page answering an embed request stays protected, as checkout does',
	blueworx_template_is_embed( '/plugin/templates/checkout.php' ),
	false
);
$GLOBALS['embed'] = false;
check( 'and an ordinary request is never an embed', blueworx_template_is_embed( '/theme/embed.php' ), false );
check( 'the template is passed through untouched', blueworx_allow_embed_framing( '/theme/index.php' ), '/theme/index.php' );

check(
	'the check runs late on template_include, after plugins have chosen their template',
	isset( $GLOBALS['hooks']['template_include']['priority'] ) ? $GLOBALS['hooks']['template_include']['priority'] : 0,
	9999
);

echo "\nWhen the headers are held back\n";

$GLOBALS['customizer'] = true;
check(
	'not in the customizer preview',
	blueworx_add_security_headers( array() ),
	array()
);
$GLOBALS['customizer'] = false;

$_GET['elementor-preview'] = '12';

check(
	'a stranger adding the Elementor parameter to a public page still gets the headers',
	isset( blueworx_add_security_headers( array() )['X-Frame-Options'] ),
	true
);

define( 'ELEMENTOR_VERSION', '3.0.0' );

check(
	'the parameter alone is not enough while nobody who can edit is signed in',
	isset( blueworx_add_security_headers( array() )['X-Frame-Options'] ),
	true
);

$GLOBALS['can_edit'] = array( 99 );
check(
	'a person who may edit some other page gets no exemption for this one',
	isset( blueworx_add_security_headers( array() )['X-Frame-Options'] ),
	true
);

$GLOBALS['can_edit'] = array( 12 );
check(
	"an editor of that very page, in Elementor's preview frame, is left alone",
	blueworx_add_security_headers( array() ),
	array()
);
$GLOBALS['can_edit'] = array();
unset( $_GET['elementor-preview'] );

$GLOBALS['filters']['blueworx_security_headers'] = function ( $headers ) {
	unset( $headers['X-Frame-Options'] );
	return $headers;
};
check(
	'a site can drop one through the filter',
	isset( blueworx_add_security_headers( array() )['X-Frame-Options'] ),
	false
);
unset( $GLOBALS['filters']['blueworx_security_headers'] );

echo "\nThe hook is registered when the feature is on\n";

check(
	'on wp_headers, which only front-end page requests use',
	isset( $GLOBALS['hooks']['wp_headers']['callback'] ) ? $GLOBALS['hooks']['wp_headers']['callback'] : null,
	'blueworx_add_security_headers'
);

finish();
