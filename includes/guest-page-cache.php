<?php
/**
 * Guest page cache: tells the server's page cache (Varnish on Cloudways) that a
 * signed-out visitor's page may be kept and served again.
 *
 * WordPress sends no cache headers to a guest, so a page cache that waits for
 * them (Cloudways Varnish does) never kept the page and every visit built it
 * from scratch, 3 to 7 seconds on a slow home page. This sends one
 * Cache-Control header, and only when it is certain the page is the same for
 * everybody:
 *
 * - never for a signed-in user, or a visitor with a comment, password or cart cookie;
 * - never on the cart, checkout and account pages (WooCommerce and SureCart);
 * - never for a search, a login, a preview, a form post or a page that already
 *   said "do not cache" (nocache_headers(), DONOTCACHEPAGE, its own Cache-Control).
 *
 * The page cache is emptied by the cache refresh (cache-refresh.php) when a
 * post, comment, menu, widget, theme or plugin changes, and this
 * only runs while that automatic refresh (cache_auto) is on. A change the
 * refresh cannot see (a plugin's own settings) shows once the lifetime, one
 * hour, is up (a product's stock falling when an order is placed is one: a
 * purge per order would empty the cache all day). The visitor's own browser is not allowed to keep a page: it does
 * not notice signing in, and would show the signed-out copy.
 *
 * Tracking tags (utm_*, fbclid and friends) do not stop a page being cached, but
 * Varnish keeps one copy per address, so every different tag is its own copy.
 * A plugin cannot change how Varnish names a copy; that is the Cloudways
 * Varnish "ignore query string" setting, switched on by a person.
 *
 * @package BlueWorxLabs
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * How long the server's page cache may keep a page, in seconds.
 *
 * Never more than twelve hours: the nonces inside a signed-out page (forms,
 * guest REST and AJAX calls) stop working after twelve to twenty-four.
 *
 * @return int Seconds, 60 to twelve hours.
 */
function blueworx_guest_cache_ttl() {
	$ttl = (int) apply_filters( 'blueworx_guest_cache_ttl', HOUR_IN_SECONDS );

	return max( 60, min( 12 * HOUR_IN_SECONDS, $ttl ) );
}

/**
 * How long a visitor's own browser may keep a page, in seconds.
 *
 * None by default: a purge empties the server's cache but not a browser's, and
 * a browser does not notice its user signing in.
 *
 * @return int Seconds, 0 to ten minutes.
 */
function blueworx_guest_cache_browser_ttl() {
	return max( 0, min( 600, (int) apply_filters( 'blueworx_guest_cache_browser_ttl', 0 ) ) );
}

/**
 * The Cache-Control value a cacheable guest page is sent.
 *
 * @return string Header value.
 */
function blueworx_guest_cache_control_value() {
	return sprintf( 'public, max-age=%d, s-maxage=%d', blueworx_guest_cache_browser_ttl(), blueworx_guest_cache_ttl() );
}

/**
 * Whether a query-string name only tags a visit and changes nothing on the page.
 *
 * @param string $name Parameter name.
 * @return bool True for utm_*, fbclid and the other ad and email click tags.
 */
function blueworx_guest_cache_is_tracking_arg( $name ) {
	$name = strtolower( (string) $name );

	if ( 0 === strpos( $name, 'utm_' ) ) {
		return true;
	}

	$tags = (array) apply_filters(
		'blueworx_guest_cache_tracking_args',
		array( 'fbclid', 'gclid', 'gbraid', 'wbraid', 'dclid', 'msclkid', 'twclid', 'ttclid', 'li_fat_id', 'yclid', 'igshid', 'mc_cid', 'mc_eid', '_ga', '_gl', 'gad_source', 'srsltid' )
	);

	return in_array( $name, array_map( 'strtolower', array_map( 'strval', $tags ) ), true );
}

/**
 * Whether a query-string name is one that leaves a page the same for everybody.
 *
 * Anything not named here is left uncached, as it is today, so a page that
 * reads some other name (a token, a coupon, a form's own state) is never kept.
 *
 * @param string $name Parameter name.
 * @return bool True for a paging, language or shop filter name.
 */
function blueworx_guest_cache_is_safe_arg( $name ) {
	$name = strtolower( (string) $name );

	if ( 0 === strpos( $name, 'filter_' ) || 0 === strpos( $name, 'query_type_' ) ) {
		return true;
	}

	$safe = (array) apply_filters(
		'blueworx_guest_cache_query_args',
		array( 'paged', 'page', 'cpage', 'p', 'page_id', 'cat', 'tag', 'lang', 'orderby', 'order', 'min_price', 'max_price', 'product_cat', 'product_tag', 'rating_filter', 'product-page' )
	);

	return in_array( $name, array_map( 'strtolower', array_map( 'strval', $safe ) ), true );
}

/**
 * Whether a request's query string allows the page to be cached.
 *
 * @param array $query The request's query-string values, name => value.
 * @return bool True when it is empty, only tags, or only paging and filter names.
 */
function blueworx_guest_cache_query_ok( $query ) {
	foreach ( array_keys( (array) $query ) as $name ) {
		if ( blueworx_guest_cache_is_tracking_arg( (string) $name ) || blueworx_guest_cache_is_safe_arg( (string) $name ) ) {
			continue;
		}

		return false;
	}

	return true;
}

/**
 * Whether a cookie name says this visitor sees something of their own.
 *
 * @param string $name Cookie name, any case.
 * @return bool True for a sign-in, comment, password or cart cookie.
 */
function blueworx_guest_cache_is_personal_cookie( $name ) {
	$low = strtolower( (string) $name );

	foreach ( array( 'wordpress_logged_in', 'wordpress_sec_', 'wp-postpass_', 'comment_author_', 'wp_woocommerce_session_', 'woocommerce_items_in_cart', 'woocommerce_cart_hash', 'edd_wp_session', 'sc_cart', 'surecart_cart' ) as $start ) {
		if ( 0 === strpos( $low, $start ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Whether any cookie of the request says this visitor sees something of their own.
 *
 * @param array $cookies Cookie names as keys, as in $_COOKIE.
 * @return bool True when one is personal, or the store's own cart check finds one.
 */
function blueworx_guest_cache_cookie_blocks( $cookies ) {
	foreach ( array_keys( (array) $cookies ) as $name ) {
		if ( blueworx_guest_cache_is_personal_cookie( (string) $name ) ) {
			return true;
		}
	}

	return function_exists( 'blueworx_visitor_has_cart_cookie' ) && blueworx_visitor_has_cart_cookie();
}

/**
 * Whether this is a store page that belongs to one person.
 *
 * The cart, checkout and account pages of WooCommerce, and the checkout,
 * dashboard and order pages SureCart is set up with.
 *
 * @return bool True on one of them.
 */
function blueworx_guest_cache_is_personal_page() {
	if ( function_exists( 'is_cart' ) && is_cart() ) {
		return true;
	}

	if ( function_exists( 'is_checkout' ) && is_checkout() ) {
		return true;
	}

	if ( function_exists( 'is_account_page' ) && is_account_page() ) {
		return true;
	}

	if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url() ) {
		return true;
	}

	if ( function_exists( 'is_page' ) && is_page() ) {
		$id = (int) get_queried_object_id();

		foreach ( array( 'checkout', 'dashboard', 'order-confirmation', 'cart' ) as $key ) {
			if ( $id > 0 && (int) get_option( 'surecart_' . $key . '_page_id', 0 ) === $id ) {
				return true;
			}
		}
	}

	return false;
}

/**
 * Whether a header list already carries a Cache-Control line.
 *
 * @param string[] $headers Lines such as "Cache-Control: no-store", from headers_list().
 * @return bool True when something has already said how the page may be cached.
 */
function blueworx_guest_cache_has_cache_control( $headers ) {
	foreach ( (array) $headers as $line ) {
		if ( 0 === stripos( ltrim( (string) $line ), 'cache-control:' ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Whether the page being built may be kept by the page cache for guests.
 *
 * Read on template_redirect, when WordPress knows which page it is.
 *
 * @return bool True when the page is the same for every signed-out visitor.
 */
function blueworx_guest_cache_allowed() {
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

	if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
		return false;
	}

	if ( is_user_logged_in() || is_admin() || is_feed() || is_search() || is_404() || is_preview() || is_customize_preview() || is_robots() || is_embed() ) {
		return false;
	}

	if ( ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
		return false;
	}

	// False on the command line, where there is no response to read.
	$status = http_response_code();

	if ( false !== $status && 200 !== $status ) {
		return false;
	}

	// A page behind a post password, or one that asks for sign-in, is personal.
	if ( function_exists( 'post_password_required' ) && is_singular() && post_password_required() ) {
		return false;
	}

	// Cookies and the query string are read for their names only.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Names are compared; no value is read or output.
	if ( ! blueworx_guest_cache_query_ok( $_GET ) || blueworx_guest_cache_cookie_blocks( $_COOKIE ) ) {
		return false;
	}

	if ( blueworx_guest_cache_is_personal_page() ) {
		return false;
	}

	return (bool) apply_filters( 'blueworx_guest_cache_allowed', true );
}

/**
 * Sends the cache header as the page is finished, if it is still cacheable.
 *
 * A shortcode or block can say "do not cache" (DONOTCACHEPAGE, or its own
 * Cache-Control) while the page is being built, long after template_redirect.
 * The page is held until it is done and asked again, before anything is sent.
 *
 * @param string $buffer The finished page.
 * @return string The page, unchanged.
 */
function blueworx_guest_cache_finish( $buffer ) {
	if ( blueworx_guest_cache_finish_wants_header( headers_sent(), headers_list(), http_response_code() ) ) {
		header( 'Cache-Control: ' . blueworx_guest_cache_control_value() );
	}

	return $buffer;
}

/**
 * Whether a finished page is still to be sent the cache header.
 *
 * @param bool      $headers_sent Whether output has already started.
 * @param string[]  $headers      Header lines so far.
 * @param int|false $status       Response status; false on the command line.
 * @return bool False when the page said "do not cache" while it was built, or has gone out already.
 */
function blueworx_guest_cache_finish_wants_header( $headers_sent, $headers, $status ) {
	if ( $headers_sent || ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) || blueworx_guest_cache_has_cache_control( $headers ) ) {
		return false;
	}

	return false === $status || 200 === $status;
}

/**
 * Starts holding a page that may be kept, so the header can be decided last.
 *
 * Late on template_redirect, so a plugin that has already said the page must
 * not be cached (WooCommerce, a membership plugin) is believed, and so a page
 * that redirected never gets here.
 *
 * @return void
 */
function blueworx_guest_cache_send() {
	if ( headers_sent() || blueworx_guest_cache_has_cache_control( headers_list() ) || ! blueworx_guest_cache_allowed() ) {
		return;
	}

	ob_start( 'blueworx_guest_cache_finish' );
}

/**
 * Hooks the guest page cache when its switch is on.
 *
 * Also needs the automatic cache refresh: without it nothing empties the
 * server's cache when the site changes, and a page would stay out of date.
 *
 * @return void
 */
function blueworx_guest_page_cache_hooks() {
	if ( blueworx_feature_enabled( 'guest_page_cache' ) && blueworx_feature_enabled( 'cache_auto' ) ) {
		add_action( 'template_redirect', 'blueworx_guest_cache_send', 9999 );
	}
}
blueworx_guest_page_cache_hooks();
