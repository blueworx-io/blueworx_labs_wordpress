<?php
/**
 * Plugin Name: BlueWorx merge users SureCart test double
 * Description: Stands in for SureCart's models on a test site, so a merge can be tried with customers that have, or have not, bought. Test fixture only.
 *
 * Copied into mu-plugins by tests/fixtures/merge-users.php when it seeds a
 * SureCart case, and removed again by its cleanup. The plugin's own lookups run
 * for real against these classes, shaped like SureCart's: a list comes back as
 * a collection that reads "data" through __get() and has no __isset(). What
 * they answer comes from the merge_fixture_surecart option:
 *
 *   purchases          Customer ID => number of purchases (missing means none).
 *   down               True when SureCart cannot be asked at all.
 *   down_after_update  True when SureCart takes one email update, then stops answering.
 *   buy_on_update      Customer ID that makes a purchase as soon as SureCart takes an email update.
 *   refuse             Customer ID => an address SureCart will not give that customer.
 *
 * Like SureCart, it keeps one customer per address, and copies an account's
 * email onto its customers when the account is saved, ignoring any failure.
 *
 * @package BlueWorxLabsTests
 */

// A test double WordPress loads only on a test site.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals

namespace {
	/**
	 * The scenario the fixture set up, or null when there is none.
	 *
	 * @return array|null Scenario.
	 */
	function merge_fixture_surecart_scenario() {
		$raw = get_option( 'merge_fixture_surecart', '' );

		return is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
	}

	/**
	 * The email each customer has, as SureCart would hold it.
	 *
	 * @return array Customer ID => email.
	 */
	function merge_fixture_surecart_emails() {
		$raw = get_option( 'merge_fixture_surecart_emails', '' );

		return is_string( $raw ) && '' !== $raw ? (array) json_decode( $raw, true ) : array();
	}

	/**
	 * Whether SureCart is not answering right now.
	 *
	 * @param array|null $scenario The scenario.
	 * @return bool
	 */
	function merge_fixture_surecart_is_down( $scenario ) {
		return ! empty( $scenario['down'] ) || ( ! empty( $scenario['down_after_update'] ) && get_option( 'merge_fixture_surecart_updated' ) );
	}

	/**
	 * Gives one customer an address, as SureCart would, or says why not.
	 *
	 * @param string $id    Customer ID.
	 * @param string $email Address.
	 * @return true|\WP_Error
	 */
	function merge_fixture_surecart_set_email( $id, $email ) {
		$scenario = merge_fixture_surecart_scenario();
		$emails   = merge_fixture_surecart_emails();

		if ( merge_fixture_surecart_is_down( $scenario ) ) {
			return new \WP_Error( 'merge_fixture_down', 'SureCart is not answering.' );
		}

		if ( isset( $scenario['refuse'][ $id ] ) && $scenario['refuse'][ $id ] === $email ) {
			return new \WP_Error( 'merge_fixture_refused', 'SureCart refused that address.' );
		}

		foreach ( $emails as $other => $held ) {
			if ( $other !== $id && 0 === strcasecmp( $held, $email ) ) {
				return new \WP_Error( 'merge_fixture_taken', 'Another customer has that address.' );
			}
		}

		$emails[ $id ] = $email;
		update_option( 'merge_fixture_surecart_emails', wp_json_encode( $emails ), false );
		update_option( 'merge_fixture_surecart_updated', '1', false );

		// A customer buys while SureCart is being changed.
		if ( ! empty( $scenario['buy_on_update'] ) ) {
			$scenario['purchases'][ (string) $scenario['buy_on_update'] ] = 1;
			update_option( 'merge_fixture_surecart', wp_json_encode( $scenario ), false );
		}

		return true;
	}

	add_action(
		'profile_update',
		static function ( $user_id ) {
			$ids  = get_user_meta( $user_id, 'sc_customer_ids', true );
			$user = get_userdata( $user_id );

			if ( null === merge_fixture_surecart_scenario() ) {
				return;
			}

			foreach ( is_array( $ids ) ? $ids : array() as $id ) {
				merge_fixture_surecart_set_email( $id, $user->user_email );
			}
		}
	);
}

namespace SureCart\Models {
	/**
	 * A list as SureCart returns it: "data" through __get(), and no __isset().
	 */
	class Collection {
		/**
		 * The records.
		 *
		 * @var array
		 */
		private $items;

		/**
		 * Constructor.
		 *
		 * @param array $items Records.
		 */
		public function __construct( $items ) {
			$this->items = $items;
		}

		/**
		 * Reads a property the way SureCart's collection does.
		 *
		 * @param string $name Property.
		 * @return mixed
		 */
		public function __get( $name ) {
			return 'data' === $name ? $this->items : null;
		}
	}

	/**
	 * A purchase query.
	 */
	class Purchase {
		/**
		 * Query arguments.
		 *
		 * @var array
		 */
		private $args = array();

		/**
		 * Starts a query.
		 *
		 * @param array $args Arguments.
		 * @return Purchase
		 */
		public static function where( $args ) {
			$query       = new self();
			$query->args = $args;

			return $query;
		}

		/**
		 * Runs the query.
		 *
		 * @return Collection|\WP_Error
		 */
		public function paginate() {
			$scenario = \merge_fixture_surecart_scenario();

			if ( \merge_fixture_surecart_is_down( $scenario ) ) {
				return new \WP_Error( 'merge_fixture_down', 'SureCart is not answering.' );
			}

			$customer = (string) ( $this->args['customer_ids'][0] ?? '' );

			return new Collection( empty( $scenario['purchases'][ $customer ] ) ? array() : array( array( 'id' => 'pur_1' ) ) );
		}
	}

	/**
	 * A customer.
	 */
	class Customer {
		/**
		 * The customer's fields.
		 *
		 * @var array
		 */
		private $fields = array();

		/**
		 * Looks one up.
		 *
		 * @param string $id Customer ID.
		 * @return Customer|\WP_Error
		 */
		public static function find( $id ) {
			if ( \merge_fixture_surecart_is_down( \merge_fixture_surecart_scenario() ) ) {
				return new \WP_Error( 'merge_fixture_down', 'SureCart is not answering.' );
			}

			$emails           = \merge_fixture_surecart_emails();
			$customer         = new self();
			$customer->fields = array(
				'id'    => $id,
				'email' => $emails[ $id ] ?? 'old@example.invalid',
			);

			return $customer;
		}

		/**
		 * Changes one, the way SureCart's static update() does.
		 *
		 * @param array $fields Fields, with the ID.
		 * @return Customer|\WP_Error
		 */
		public static function update( $fields ) {
			$done = \merge_fixture_surecart_set_email( (string) $fields['id'], (string) $fields['email'] );

			return is_wp_error( $done ) ? $done : self::find( $fields['id'] );
		}

		/**
		 * The customer as an array.
		 *
		 * @return array
		 */
		public function toArray() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- SureCart's own name for it.
			return $this->fields;
		}
	}
}
