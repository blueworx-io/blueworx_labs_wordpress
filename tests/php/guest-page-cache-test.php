<?php
/**
 * Guest page cache: a signed-out visitor's page gets a cache header, and a
 * signed-in user, a cart, checkout or account page, a cart cookie, a search,
 * a form post and a page that already said "do not cache" never do.
 *
 * Run with: php tests/php/guest-page-cache-test.php
 *
 * @package BlueWorxLabs
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals
// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- Test stubs mirror core signatures.
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter

require __DIR__ . '/stubs.php';

define( 'WEEK_IN_SECONDS', 604800 );

$GLOBALS['page'] = array();

/**
 * Whether a conditional tag is true for the page a check set up.
 *
 * @param string $tag Tag name.
 * @return bool
 */
function page_is( $tag ) {
	return in_array( $tag, $GLOBALS['page'], true );
}
function is_user_logged_in() {
	return page_is( 'logged_in' );
}
function is_admin() {
	return page_is( 'admin' );
}
function is_feed() {
	return page_is( 'feed' );
}
function is_search() {
	return page_is( 'search' );
}
function is_404() {
	return page_is( '404' );
}
function is_preview() {
	return page_is( 'preview' );
}
function is_customize_preview() {
	return false;
}
function is_robots() {
	return false;
}
function is_embed() {
	return false;
}
function is_singular() {
	return page_is( 'singular' );
}
function post_password_required() {
	return page_is( 'password' );
}
function is_cart() {
	return page_is( 'cart' );
}
function is_checkout() {
	return page_is( 'checkout' );
}
function is_account_page() {
	return page_is( 'account' );
}
function is_wc_endpoint_url() {
	return page_is( 'endpoint' );
}
function is_page() {
	return page_is( 'surecart_checkout' );
}
function get_queried_object_id() {
	return 42;
}
$GLOBALS['hooks'] = array();
function blueworx_feature_enabled( $key ) {
	return true;
}
function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['hooks'][ $hook ][] = array( $callback, $priority );
}
function hooked( $hook, $callback ) {
	foreach ( isset( $GLOBALS['hooks'][ $hook ] ) ? $GLOBALS['hooks'][ $hook ] : array() as $entry ) {
		if ( $entry[0] === $callback ) {
			return true;
		}
	}
	return false;
}
function wp_unslash( $value ) {
	return $value;
}

require __DIR__ . '/../../includes/guest-page-cache.php';

/**
 * Decides for one request.
 *
 * @param string[] $tags    True conditional tags.
 * @param array    $query   Query string values.
 * @param array    $cookies Cookies.
 * @param string   $method  Request method.
 * @return bool
 */
function decide( $tags, $query = array(), $cookies = array(), $method = 'GET' ) {
	$GLOBALS['page']           = $tags;
	$_GET                      = $query;
	$_COOKIE                   = $cookies;
	$_SERVER['REQUEST_METHOD'] = $method;
	$GLOBALS['options']['surecart_checkout_page_id'] = 42;
	return blueworx_guest_cache_allowed();
}

check( 'a guest on the home page is cached', decide( array() ), true );
check( 'a guest on a single post is cached', decide( array( 'singular' ) ), true );
check( 'a HEAD request is cached', decide( array(), array(), array(), 'HEAD' ), true );
check( 'a form post is not', decide( array(), array(), array(), 'POST' ), false );
check( 'a signed-in user is not', decide( array( 'logged_in' ) ), false );
check( 'the admin is not', decide( array( 'admin' ) ), false );
check( 'a search is not', decide( array( 'search' ) ), false );
check( 'a feed is not', decide( array( 'feed' ) ), false );
check( 'a preview is not', decide( array( 'preview' ) ), false );
check( 'a missing page is not', decide( array( '404' ) ), false );
check( 'a password-protected post is not', decide( array( 'singular', 'password' ) ), false );
check( 'the cart is not', decide( array( 'cart' ) ), false );
check( 'the checkout is not', decide( array( 'checkout' ) ), false );
check( 'the account page is not', decide( array( 'account' ) ), false );
check( 'an account endpoint (orders, say) is not', decide( array( 'endpoint' ) ), false );
check( "SureCart's checkout page is not", decide( array( 'surecart_checkout' ) ), false );

check(
	'a utm tag does not stop it',
	decide(
		array(),
		array(
			'utm_source' => 'x',
			'utm_medium' => 'y',
		)
	),
	true
);
check( 'fbclid does not stop it', decide( array(), array( 'fbclid' => 'abc' ) ), true );
check( 'paging does not stop it', decide( array(), array( 'paged' => '2' ) ), true );
check(
	'a shop filter does not stop it',
	decide(
		array(),
		array(
			'filter_colour' => 'red',
			'orderby'       => 'price',
		)
	),
	true
);
check( 'add-to-cart does', decide( array(), array( 'add-to-cart' => '12' ) ), false );
check(
	'a name nobody has vouched for does, even beside a utm tag',
	decide(
		array(),
		array(
			'utm_source' => 'x',
			'token'      => 'abc',
		)
	),
	false
);

check( 'a WooCommerce cart cookie stops it', decide( array(), array(), array( 'woocommerce_items_in_cart' => '1' ) ), false );
check( 'a WooCommerce cart hash cookie stops it', decide( array(), array(), array( 'woocommerce_cart_hash' => 'x' ) ), false );
check( 'a WooCommerce session cookie stops it', decide( array(), array(), array( 'wp_woocommerce_session_abc' => 'x' ) ), false );
check( 'a sign-in cookie stops it', decide( array(), array(), array( 'wordpress_logged_in_abc' => 'x' ) ), false );
check( 'a comment cookie stops it', decide( array(), array(), array( 'comment_author_abc' => 'x' ) ), false );
check( 'a post-password cookie stops it', decide( array(), array(), array( 'wp-postpass_abc' => 'x' ) ), false );
check(
	'an analytics cookie does not',
	decide(
		array(),
		array(),
		array(
			'_ga'          => 'x',
			'_fbp'         => 'y',
			'sbjs_session' => 'z',
		)
	),
	true
);

$GLOBALS['filters']['blueworx_guest_cache_allowed'] = function () {
	return false;
};
check( 'a site can still say no with the filter', decide( array() ), false );
unset( $GLOBALS['filters'] );
check( 'and without it the same page is cached', decide( array() ), true );

// A page that says so late, while it is built, is caught as it is finished.
check( 'a finished page with nothing against it is sent the header', blueworx_guest_cache_finish_wants_header( false, array( 'Content-Type: text/html' ), 200 ), true );
check( 'one that gave another Cache-Control while it was built is not', blueworx_guest_cache_finish_wants_header( false, array( 'Cache-Control: no-store' ), 200 ), false );
check( 'one already sent is not', blueworx_guest_cache_finish_wants_header( true, array(), 200 ), false );
check( 'one that turned into an error is not', blueworx_guest_cache_finish_wants_header( false, array(), 500 ), false );
define( 'DONOTCACHEPAGE', true );
check( 'a page that said DONOTCACHEPAGE is not cacheable', decide( array() ), false );
check( 'and a finished page that said so late gets no header', blueworx_guest_cache_finish_wants_header( false, array(), 200 ), false );

check( 'a page that already has a Cache-Control line is left alone', blueworx_guest_cache_has_cache_control( array( 'X-A: 1', 'cache-control: no-store, no-cache' ) ), true );
check( 'no Cache-Control line means ours may go', blueworx_guest_cache_has_cache_control( array( 'X-A: 1', 'Content-Type: text/html' ) ), false );

check( 'the header lets Varnish keep it for an hour and the browser not at all', blueworx_guest_cache_control_value(), 'public, max-age=0, s-maxage=3600' );
$GLOBALS['filters']['blueworx_guest_cache_ttl'] = function () {
	return 999999999;
};
check( 'the server lifetime is capped at twelve hours, before nonces expire', blueworx_guest_cache_ttl(), 43200 );
unset( $GLOBALS['filters'] );

check( 'the header goes out on template_redirect, last', hooked( 'template_redirect', 'blueworx_guest_cache_send' ), true );

finish();
