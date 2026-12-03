<?php
/**
 * Plugin Name: BlueWorx merge users SureCart test double
 * Description: Answers for SureCart on a test site, so a merge can be tried with customers that have, or have not, bought. Test fixture only.
 *
 * Copied into mu-plugins by tests/fixtures/merge-users.php when it seeds a
 * SureCart case, and removed again by its cleanup. What it answers comes from
 * the merge_fixture_surecart option:
 *
 *   purchases  Customer ID => number of purchases (missing means none).
 *   down       True when SureCart cannot be asked at all.
 *
 * @package BlueWorxLabsTests
 */

// A test double WordPress loads only on a test site.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals

/**
 * The scenario the fixture set up, or null when there is none.
 *
 * @return array|null Scenario.
 */
function merge_fixture_surecart_scenario() {
	$raw = get_option( 'merge_fixture_surecart', '' );

	return is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
}

add_filter(
	'blueworx_merge_users_surecart_has_purchases',
	static function ( $short, $customer_id ) {
		$scenario = merge_fixture_surecart_scenario();

		if ( null === $scenario ) {
			return $short;
		}

		if ( ! empty( $scenario['down'] ) ) {
			return new WP_Error( 'merge_fixture_down', 'SureCart is not answering.' );
		}

		return ! empty( $scenario['purchases'][ $customer_id ] );
	},
	10,
	2
);

add_filter(
	'blueworx_merge_users_surecart_customer',
	static function ( $short, $customer_id ) {
		$scenario = merge_fixture_surecart_scenario();

		if ( null === $scenario ) {
			return $short;
		}

		if ( ! empty( $scenario['down'] ) ) {
			return new WP_Error( 'merge_fixture_down', 'SureCart is not answering.' );
		}

		return array(
			'id'    => $customer_id,
			'email' => 'customer@example.invalid',
		);
	},
	10,
	2
);
