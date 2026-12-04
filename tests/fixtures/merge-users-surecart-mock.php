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
 *   purchases   Customer ID => number of purchases (missing means none).
 *   down        True when SureCart cannot be asked at all.
 *   sync_fails  True when saving an account does not reach the customer's email.
 *   down_after_save  True when SureCart takes an email update, then stops answering.
 *   buy_on_save Customer ID that makes a purchase as soon as an account is saved.
 *   find_fails  Customer IDs SureCart cannot look up, while it answers everything else.
 *   refuse      Customer ID => an address SureCart will not give that customer,
 *               while it goes on answering everything else.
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
		return ! empty( $scenario['down'] ) || ( ! empty( $scenario['down_after_save'] ) && get_option( 'merge_fixture_surecart_saved' ) );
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

		if ( merge_fixture_surecart_is_down( $scenario ) ) {
			return new \WP_Error( 'merge_fixture_down', 'SureCart is not answering.' );
		}

		if ( isset( $scenario['refuse'][ $id ] ) && $scenario['refuse'][ $id ] === $email ) {
			return new \WP_Error( 'merge_fixture_refused', 'SureCart refused that address.' );
		}

		$emails        = merge_fixture_surecart_emails();
		$emails[ $id ] = $email;
		update_option( 'merge_fixture_surecart_emails', wp_json_encode( $emails ), false );

		return true;
	}

	// SureCart copies an account's email onto its customers when the account is
	// saved, and ignores any update that fails.
	add_action(
		'profile_update',
		static function ( $user_id ) {
			$scenario = merge_fixture_surecart_scenario();

			if ( null === $scenario || ! empty( $scenario['sync_fails'] ) || merge_fixture_surecart_is_down( $scenario ) ) {
				return;
			}

			$ids  = get_user_meta( $user_id, 'sc_customer_ids', true );
			$user = get_userdata( $user_id );

			foreach ( is_array( $ids ) ? $ids : array() as $id ) {
				merge_fixture_surecart_set_email( $id, $user->user_email );
			}

			update_option( 'merge_fixture_surecart_saved', '1', false );

			// A customer buys while the save is still being answered.
			if ( ! empty( $scenario['buy_on_save'] ) ) {
				$scenario['purchases'][ (string) $scenario['buy_on_save'] ] = 1;
				update_option( 'merge_fixture_surecart', wp_json_encode( $scenario ), false );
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

			if ( merge_fixture_surecart_is_down( $scenario ) ) {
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
			$scenario = \merge_fixture_surecart_scenario();

			if ( merge_fixture_surecart_is_down( $scenario ) ) {
				return new \WP_Error( 'merge_fixture_down', 'SureCart is not answering.' );
			}

			if ( in_array( $id, (array) ( $scenario['find_fails'] ?? array() ), true ) ) {
				return new \WP_Error( 'merge_fixture_find', 'SureCart cannot find that customer.' );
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
