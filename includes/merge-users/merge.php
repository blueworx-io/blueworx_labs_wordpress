<?php
/**
 * Merging two accounts into one.
 *
 * The engine only: what may be merged, what a merge would change, and the merge
 * itself. The screen that drives it lives in screen.php beside this file. Both
 * are kept to this folder so the theme can take the feature as it is.
 *
 * One account is kept and the other, the spare, is deleted at the end. The kept
 * account's own values always win; the spare only fills gaps. Nothing that
 * signs somebody in or grants access is carried across.
 *
 * The order of a run matters. The spare is deleted last, so a failure part-way
 * leaves it in place for the admin to see and try again, and every step before
 * that is safe to repeat.
 *
 * @package BlueWorxLabs
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether a user meta key must never be copied from the spare.
 *
 * These are sign-ins, permissions, access windows and screen preferences: the
 * things that belong to an account rather than to the person. SureCart and
 * LearnDash progress keys are listed because they have rules of their own.
 *
 * @param string $key Meta key.
 * @return bool True to leave it behind.
 */
function blueworx_merge_users_skip_meta( $key ) {
	global $wpdb;

	$exact = array(
		$wpdb->prefix . 'capabilities',
		$wpdb->prefix . 'user_level',
		$wpdb->prefix . 'user-settings',
		$wpdb->prefix . 'user-settings-time',
		$wpdb->prefix . 'persisted_preferences',
		$wpdb->prefix . 'dashboard_quick_press_last_post_id',
		// "View as" lives under the site's table prefix, not under its own name.
		$wpdb->prefix . '_blueworx_view_as_role',
		'session_tokens',
		'_application_passwords',
		'default_password_nag',
		// A pending "change my email" link, which would otherwise be able to
		// change the kept account's email.
		'_new_email',
		'sc_customer_ids',
		'_sfwd-course_progress',
		'_sfwd-quizzes',
		'community-events-location',
	);

	if ( in_array( $key, $exact, true ) ) {
		return true;
	}

	$prefixes = array(
		'blueworx_sso_',
		'_blueworx_external_',
		'_blueworx_view_as',
		'blueworx_merge_',
		'manage',
		'metaboxhidden_',
		'closedpostboxes_',
		'meta-box-order_',
		'screen_layout_',
		'_two_factor_',
	);

	foreach ( $prefixes as $prefix ) {
		if ( 0 === strpos( $key, $prefix ) ) {
			return true;
		}
	}

	return false;
}

/**
 * A user's SureCart customer IDs, by mode.
 *
 * @param int $user_id User ID.
 * @return array Customer IDs keyed by mode ("live", "test").
 */
function blueworx_merge_users_surecart_ids( $user_id ) {
	$ids = get_user_meta( (int) $user_id, 'sc_customer_ids', true );

	// An empty ID is no customer at all, and must not read as a clash.
	return is_array( $ids )
		? array_filter(
			$ids,
			static function ( $id ) {
				return is_string( $id ) && '' !== $id;
			}
		)
		: array();
}

/**
 * Whether a SureCart customer has bought anything.
 *
 * SureCart cannot move purchases from one customer to another, so a customer
 * with any is the one a merge has to keep. The filter is the seam the tests use,
 * since there is no SureCart account to talk to from a test site.
 *
 * @param string $customer_id SureCart customer ID.
 * @param string $mode        "live" or "test".
 * @param bool   $fresh       Ask SureCart again even if it was asked earlier in this request.
 * @return bool|WP_Error True when there is at least one purchase, or why SureCart could not say.
 */
function blueworx_merge_users_surecart_has_purchases( $customer_id, $mode, $fresh = false ) {
	// The preview, the check and the run all ask; SureCart is only asked once.
	static $known = array();

	$short = apply_filters( 'blueworx_merge_users_surecart_has_purchases', null, $customer_id, $mode );

	if ( null !== $short ) {
		return $short;
	}

	if ( ! $fresh && isset( $known[ $mode . '|' . $customer_id ] ) ) {
		return $known[ $mode . '|' . $customer_id ];
	}

	if ( ! class_exists( '\SureCart\Models\Purchase' ) ) {
		return new WP_Error( 'merge_users_surecart_off', __( 'SureCart is not running on this site.', 'blueworx-labs-wordpress' ) );
	}

	try {
		$found = \SureCart\Models\Purchase::where(
			array(
				'customer_ids' => array( $customer_id ),
				'live_mode'    => 'test' !== $mode,
			)
		)->paginate(
			array(
				'per_page' => 1,
				'page'     => 1,
			)
		);

		if ( is_wp_error( $found ) ) {
			return $found;
		}

		// SureCart's collection hands "data" out through __get() and has no
		// __isset(), so empty() or isset() on it always say "nothing". Read it
		// straight, and refuse to guess if it is not a list.
		$list = is_object( $found ) ? $found->data : ( is_array( $found ) ? ( $found['data'] ?? null ) : null );
	} catch ( \Throwable $error ) {
		return new WP_Error( 'merge_users_surecart_error', wp_strip_all_tags( $error->getMessage() ) );
	}

	if ( ! is_array( $list ) ) {
		return new WP_Error( 'merge_users_surecart_error', __( 'SureCart gave an answer that could not be read.', 'blueworx-labs-wordpress' ) );
	}

	$known[ $mode . '|' . $customer_id ] = count( $list ) > 0;

	return $known[ $mode . '|' . $customer_id ];
}

/**
 * Asks SureCart for one customer.
 *
 * Used before a merge that would change a customer's email, to know SureCart
 * is there to be told. The filter is the seam the tests use.
 *
 * @param string $customer_id SureCart customer ID.
 * @param string $mode        "live" or "test".
 * @return array|WP_Error|null The customer, why SureCart could not be asked, or null when SureCart is not on this site (there is nothing to tell then).
 */
function blueworx_merge_users_surecart_customer( $customer_id, $mode ) {
	$short = apply_filters( 'blueworx_merge_users_surecart_customer', null, $customer_id, $mode );

	if ( null !== $short ) {
		return $short;
	}

	if ( ! class_exists( '\SureCart\Models\Customer' ) ) {
		return null;
	}

	try {
		$customer = \SureCart\Models\Customer::find( $customer_id );
	} catch ( \Throwable $error ) {
		return new WP_Error( 'merge_users_surecart_error', wp_strip_all_tags( $error->getMessage() ) );
	}

	if ( is_wp_error( $customer ) ) {
		return $customer;
	}

	return is_object( $customer ) && method_exists( $customer, 'toArray' ) ? (array) $customer->toArray() : (array) $customer;
}

/**
 * Which SureCart customers a merge leaves linked to the kept account.
 *
 * Where only one account has a customer, or both have the same one, nothing
 * needs deciding. Where each has its own in the same mode, the one that has
 * purchases stays, because SureCart cannot move them. If neither has bought,
 * the kept account's own stays. If both have, or SureCart cannot say, the merge
 * is refused.
 *
 * @param int $kept_id  Account to keep.
 * @param int $spare_id Account to delete.
 * @return array|WP_Error {
 *     @type array $ids         Customer IDs the kept account ends with, by mode.
 *     @type array $left_behind IDs that stay in SureCart but lose their link, by mode.
 *     @type array $reasons     Why each differing mode went the way it did, by mode: 'spare_bought' or 'kept'.
 * }
 */
function blueworx_merge_users_surecart_plan( $kept_id, $spare_id ) {
	$kept_sc  = blueworx_merge_users_surecart_ids( $kept_id );
	$spare_sc = blueworx_merge_users_surecart_ids( $spare_id );
	$plan     = array(
		'ids'         => $kept_sc + $spare_sc,
		'left_behind' => array(),
		'reasons'     => array(),
	);
	$clashes  = array();
	$moved    = blueworx_merge_users_moved( $kept_id, $spare_id );
	$closing  = $moved
		? __( 'Nothing has been deleted. What an earlier try already moved stays as it was.', 'blueworx-labs-wordpress' )
		: __( 'Nothing has been changed.', 'blueworx-labs-wordpress' );

	foreach ( array_intersect_key( $kept_sc, $spare_sc ) as $mode => $kept_customer ) {
		$spare_customer = $spare_sc[ $mode ];

		if ( $kept_customer === $spare_customer ) {
			continue;
		}

		$kept_bought  = blueworx_merge_users_surecart_has_purchases( $kept_customer, $mode );
		$spare_bought = is_wp_error( $kept_bought ) ? $kept_bought : blueworx_merge_users_surecart_has_purchases( $spare_customer, $mode );

		if ( is_wp_error( $kept_bought ) || is_wp_error( $spare_bought ) ) {
			return new WP_Error(
				'merge_users_surecart_unreachable',
				sprintf(
					/* translators: 1: kept customer ID, 2: spare customer ID. */
					__( 'Both accounts have their own SureCart customer (%1$s / %2$s), and SureCart could not be asked which of them has purchases. Try again in a minute.', 'blueworx-labs-wordpress' ),
					$kept_customer,
					$spare_customer
				) . ' ' . $closing,
				$moved ? array( 'started' => true ) : ''
			);
		}

		if ( $kept_bought && $spare_bought ) {
			$clashes[ $mode ] = array( $kept_customer, $spare_customer );
			continue;
		}

		if ( $spare_bought ) {
			$plan['ids'][ $mode ]         = $spare_customer;
			$plan['left_behind'][ $mode ] = $kept_customer;
			$plan['reasons'][ $mode ]     = 'spare_bought';
		} else {
			$plan['left_behind'][ $mode ] = $spare_customer;
			$plan['reasons'][ $mode ]     = $kept_bought ? 'kept_bought' : 'kept';
		}
	}

	if ( $clashes ) {
		$names = array();
		foreach ( $clashes as $pair ) {
			$names[] = implode( ' / ', $pair );
		}

		return new WP_Error(
			'merge_users_surecart',
			sprintf(
				/* translators: %s: SureCart customer IDs. */
				__( 'Both accounts have their own SureCart customer with purchases (%s), and SureCart cannot move purchases between customers. Sort them out in SureCart first.', 'blueworx-labs-wordpress' ),
				implode( ', ', $names )
			) . ' ' . $closing,
			array(
				'clashes' => $clashes,
				'started' => $moved,
			)
		);
	}

	return $plan;
}

/**
 * Checks that no customer the merge started with, but does not keep, has bought.
 *
 * After a try that stopped part-way, the links have moved, so the plan sees only
 * the customer left on the kept account. A customer that was left behind may
 * have bought something in the meantime, and deleting the spare would then strand
 * those purchases, so every customer either account started with, other than the
 * one that stays, is asked before anything moves, and asked afresh just before
 * the spare is deleted, because the save and SureCart's answer take time.
 *
 * @param array $started From blueworx_merge_users_started().
 * @param array $keeping Customer IDs the kept account ends with, by mode.
 * @param bool  $fresh   Ask SureCart again rather than reuse an answer from earlier in this request.
 * @return true|WP_Error True when it is safe, or why not.
 */
function blueworx_merge_users_surecart_recheck( $started, $keeping, $fresh = false ) {
	foreach ( (array) $started['customers'] as $by_mode ) {
		foreach ( (array) $by_mode as $mode => $customer_id ) {
			if ( ( $keeping[ $mode ] ?? null ) === $customer_id ) {
				continue;
			}

			$bought = blueworx_merge_users_surecart_has_purchases( $customer_id, $mode, $fresh );

			if ( is_wp_error( $bought ) ) {
				return new WP_Error(
					'merge_users_surecart_unreachable',
					sprintf(
						/* translators: %s: SureCart customer ID. */
						__( 'SureCart could not be asked whether customer %s, which would be left without a link, has purchases. Try again in a minute.', 'blueworx-labs-wordpress' ),
						$customer_id
					)
				);
			}

			if ( $bought ) {
				return new WP_Error(
					'merge_users_surecart_purchases',
					sprintf(
						/* translators: %s: SureCart customer ID. */
						__( 'SureCart customer %s, which would be left without a link, has purchases now. SureCart cannot move purchases between customers. Sort them out in SureCart first.', 'blueworx-labs-wordpress' ),
						$customer_id
					)
				);
			}
		}
	}

	return true;
}

/**
 * Whether an earlier try at merging these two accounts already moved things.
 *
 * Written when the first thing moves and kept until the merge is done, even if a
 * try then puts the links and addresses back, since roles, comments and other
 * details stay moved.
 *
 * @param WP_User|int $kept  Account kept.
 * @param WP_User|int $spare Account to delete.
 * @return bool
 */
function blueworx_merge_users_moved( $kept, $spare ) {
	$pair = array( is_object( $kept ) ? (int) $kept->ID : (int) $kept, is_object( $spare ) ? (int) $spare->ID : (int) $spare );
	sort( $pair );

	foreach ( $pair as $account_id ) {
		if ( get_user_meta( $account_id, 'blueworx_merge_moved', true ) === $pair ) {
			return true;
		}
	}

	return false;
}

/**
 * Finishes the message of an error that stops a merge before anything moves.
 *
 * A retry that is turned away is still a partly merged pair, so the screen has
 * to say so, and must not say nothing has been changed.
 *
 * @param WP_Error $error   The error.
 * @param array    $started From blueworx_merge_users_started().
 * @param WP_User  $kept    Account kept.
 * @param WP_User  $spare   Account to delete.
 * @return WP_Error
 */
function blueworx_merge_users_after_earlier_try( $error, $started, $kept, $spare ) {
	$saved = ! empty( $started['saved'] ) || blueworx_merge_users_moved( $kept, $spare );
	$data  = (array) $error->get_error_data();

	if ( $saved ) {
		$data['started'] = true;
	}

	return new WP_Error(
		$error->get_error_code(),
		$error->get_error_message() . ' ' . (
			$saved
				? __( 'Nothing has been deleted. What an earlier try already moved stays as it was, so it is safe to try again.', 'blueworx-labs-wordpress' )
				: __( 'Nothing has been changed.', 'blueworx-labs-wordpress' )
		),
		$data ? $data : ''
	);
}

/**
 * Whether an address either account started with now belongs to someone else.
 *
 * @param array   $started From blueworx_merge_users_started().
 * @param WP_User $kept    Account kept.
 * @param WP_User $spare   Account to delete.
 * @return bool
 */
function blueworx_merge_users_emails_taken( $started, $kept, $spare ) {
	foreach ( (array) $started['emails'] as $email ) {
		$owner = email_exists( $email );

		if ( $owner && ! in_array( (int) $owner, array( (int) $kept->ID, (int) $spare->ID ), true ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Gives an account an address back, unless someone else holds it by now.
 *
 * One statement does the looking and the writing, so an address taken a moment
 * earlier is never handed to two accounts.
 *
 * @param int     $account_id Account to change.
 * @param string  $email      Address to give.
 * @param WP_User $kept       Account kept.
 * @param WP_User $spare      Account to delete.
 * @return bool True when the account has the address now.
 */
function blueworx_merge_users_give_back_email( $account_id, $email, $kept, $spare ) {
	global $wpdb;

	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->users} SET user_email = %s WHERE ID = %d AND NOT EXISTS ( SELECT 1 FROM ( SELECT ID FROM {$wpdb->users} WHERE user_email = %s AND ID NOT IN ( %d, %d ) ) AS taken )", $email, $account_id, $email, $kept->ID, $spare->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One statement checks and writes together.
	clean_user_cache( $account_id );

	$now = get_userdata( $account_id );

	return $now && 0 === strcasecmp( $now->user_email, $email );
}

/**
 * Whether an address is the placeholder a half-finished merge leaves.
 *
 * @param string $email Address.
 * @return bool
 */
function blueworx_merge_users_is_placeholder( $email ) {
	return (bool) preg_match( '/^merged-\d+@invalid$/', (string) $email );
}

/**
 * Which account's email the kept account ends with.
 *
 * A merge that stopped part-way can leave the placeholder on one of the two.
 * Nobody reads that address, so it is never the one taken.
 *
 * @param WP_User $kept       Account to keep.
 * @param WP_User $spare      Account to delete.
 * @param string  $email_from What was asked for: 'kept' or 'spare'.
 * @return string 'kept' or 'spare'.
 */
function blueworx_merge_users_email_from( $kept, $spare, $email_from ) {
	if ( blueworx_merge_users_is_placeholder( $spare->user_email ) ) {
		return 'kept';
	}

	if ( blueworx_merge_users_is_placeholder( $kept->user_email ) ) {
		return 'spare';
	}

	return 'spare' === $email_from ? 'spare' : 'kept';
}

/**
 * Where a merge of these two accounts started.
 *
 * Written down before the first try moves anything, and kept until a try
 * finishes or puts everything back. A retry reads it, so it knows each
 * customer's real first owner and address even when an earlier try left the
 * link or the addresses moved. Either account may hold it, so swapping which
 * one is kept still finds it.
 *
 * @param WP_User $kept  Account to keep.
 * @param WP_User $spare Account to delete.
 * @return array {
 *     @type int[] $pair      Both account IDs, lowest first.
 *     @type array $emails    Account ID => the address it started with.
 *     @type array $customers Account ID => its customer IDs by mode at the start.
 *     @type array $customer_emails SureCart customer ID => the address SureCart held for it at the start.
 *     @type bool  $saved     Whether this record is already stored.
 * }
 */
function blueworx_merge_users_started( $kept, $spare ) {
	$pair = array( (int) $kept->ID, (int) $spare->ID );
	sort( $pair );

	foreach ( array( $kept->ID, $spare->ID ) as $account_id ) {
		$noted = get_user_meta( $account_id, 'blueworx_merge_started', true );

		if ( is_array( $noted ) && ( $noted['pair'] ?? null ) === $pair ) {
			$noted['saved'] = true;
			return $noted;
		}
	}

	return array(
		'pair'            => $pair,
		'emails'          => array(
			(int) $kept->ID  => $kept->user_email,
			(int) $spare->ID => $spare->user_email,
		),
		'customers'       => array(
			(int) $kept->ID  => blueworx_merge_users_surecart_ids( $kept->ID ),
			(int) $spare->ID => blueworx_merge_users_surecart_ids( $spare->ID ),
		),
		'customer_emails' => array(),
		'saved'           => false,
	);
}

/**
 * The address a customer had before any try at this merge.
 *
 * That is the address of the account it was first linked to, as that account
 * started. A customer no try has changed still has it.
 *
 * @param array   $started     From blueworx_merge_users_started().
 * @param string  $customer_id SureCart customer ID.
 * @param string  $mode        "live" or "test".
 * @param WP_User $kept        Account to keep, asked first.
 * @param WP_User $spare       Account to delete.
 * @return string|null The address, or null when neither account started with this customer.
 */
function blueworx_merge_users_started_email( $started, $customer_id, $mode, $kept, $spare ) {
	foreach ( array( (int) $kept->ID, (int) $spare->ID ) as $account_id ) {
		if ( ( $started['customers'][ $account_id ][ $mode ] ?? null ) === $customer_id ) {
			return $started['emails'][ $account_id ] ?? null;
		}
	}

	return null;
}

/**
 * Customers an earlier try never confirmed, from either account.
 *
 * @param int[] $account_ids Accounts to read.
 * @return array Mode => customer IDs.
 */
function blueworx_merge_users_pending( $account_ids ) {
	$pending = array();

	foreach ( $account_ids as $account_id ) {
		$noted = get_user_meta( $account_id, 'blueworx_merge_sync_pending', true );

		foreach ( is_array( $noted ) ? $noted : array() as $mode => $customer_id ) {
			$pending[ $mode ][] = $customer_id;
		}
	}

	return $pending;
}

/**
 * Makes sure SureCart can be told about an email change before anything moves.
 *
 * SureCart is told the new address when the kept account is saved, after the
 * rest has been moved. If it could not be reached then, the merge would stop
 * part-way, so this asks first, for each customer whose address would change,
 * and refuses while nothing has been touched. What a customer holds now is
 * read from where the merge started, not from where an earlier try left the
 * link, and a customer an earlier try could not confirm is always asked about
 * again. A merge that changes no customer's address never depends on SureCart,
 * and a site without SureCart has nobody to tell.
 *
 * @param array  $plan       From blueworx_merge_users_preview().
 * @param string $email_from Which email the kept account ends with: 'kept' or 'spare'.
 * @param array  $held       Filled with customer ID => the address SureCart holds for it now, for each customer to be told.
 * @return array|WP_Error The customers (IDs by mode) that must hear the kept account's address, or why not.
 */
function blueworx_merge_users_surecart_ready( $plan, $email_from, &$held = array() ) {
	$kept    = $plan['kept'];
	$spare   = $plan['spare'];
	$final   = 'spare' === blueworx_merge_users_email_from( $kept, $spare, $email_from ) ? $spare->user_email : $kept->user_email;
	$started = blueworx_merge_users_started( $kept, $spare );
	$pending = blueworx_merge_users_pending( array( $kept->ID, $spare->ID ) );
	$tell    = array();

	foreach ( $plan['surecart'] as $mode => $customer_id ) {
		$now = blueworx_merge_users_started_email( $started, $customer_id, $mode, $kept, $spare );

		if ( null !== $now && 0 === strcasecmp( $now, $final ) && ! in_array( $customer_id, $pending[ $mode ] ?? array(), true ) ) {
			continue;
		}

		$tell[ $mode ] = $customer_id;

		$customer = blueworx_merge_users_surecart_customer( $customer_id, $mode );

		if ( is_wp_error( $customer ) ) {
			return new WP_Error(
				'merge_users_surecart_unreachable',
				sprintf(
					/* translators: %s: SureCart customer ID. */
					__( 'The email on SureCart customer %s would change, and SureCart could not be asked. Try again in a minute.', 'blueworx-labs-wordpress' ),
					$customer_id
				)
			);
		}

		// What SureCart really holds, which need not be the account's address,
		// so a failed merge can give back exactly that.
		if ( is_array( $customer ) && '' !== (string) ( $customer['email'] ?? '' ) ) {
			$held[ $customer_id ] = (string) $customer['email'];
		}
	}

	// SureCart copies the account's address onto every customer linked to it when
	// the account is saved, not only the ones told above. A failed merge has to
	// give each of those back what it held too, so it is noted now.
	if ( $tell ) {
		foreach ( $plan['surecart'] as $mode => $customer_id ) {
			if ( isset( $held[ $customer_id ] ) ) {
				continue;
			}

			$customer = blueworx_merge_users_surecart_customer( $customer_id, $mode );

			// Saving the account would change this customer's address too, and a
			// failed merge could not give it back if it was never read.
			if ( is_wp_error( $customer ) ) {
				return new WP_Error(
					'merge_users_surecart_unreachable',
					sprintf(
						/* translators: %s: SureCart customer ID. */
						__( 'The email on SureCart customer %s could change, and SureCart could not be asked. Try again in a minute.', 'blueworx-labs-wordpress' ),
						$customer_id
					)
				);
			}

			if ( is_array( $customer ) && '' !== (string) ( $customer['email'] ?? '' ) ) {
				$held[ $customer_id ] = (string) $customer['email'];
			}
		}
	}

	return $tell;
}

/**
 * Whether SureCart says a customer has an address.
 *
 * @param string $customer_id SureCart customer ID.
 * @param string $mode        "live" or "test".
 * @param string $email       Address expected.
 * @return bool True when it has, or when SureCart is not on this site.
 */
function blueworx_merge_users_surecart_has_email( $customer_id, $mode, $email ) {
	$customer = blueworx_merge_users_surecart_customer( $customer_id, $mode );

	if ( null === $customer ) {
		return true;
	}

	$theirs = is_array( $customer ) ? (string) ( $customer['email'] ?? '' ) : '';

	return '' !== $theirs && 0 === strcasecmp( $theirs, (string) $email );
}

/**
 * Tells one SureCart customer an address, without saving any account.
 *
 * Used to put a customer's address back after a failed check. The filter is
 * the seam the tests use.
 *
 * @param string $customer_id SureCart customer ID.
 * @param string $mode        "live" or "test".
 * @param string $email       Address.
 * @return true|WP_Error|null True when SureCart took it, why not, or null when SureCart is not on this site.
 */
function blueworx_merge_users_surecart_set_email( $customer_id, $mode, $email ) {
	$short = apply_filters( 'blueworx_merge_users_surecart_set_email', null, $customer_id, $mode, $email );

	if ( null !== $short ) {
		return $short;
	}

	if ( ! class_exists( '\SureCart\Models\Customer' ) ) {
		return null;
	}

	try {
		$done = \SureCart\Models\Customer::update(
			array(
				'id'    => $customer_id,
				'email' => $email,
			)
		);
	} catch ( \Throwable $error ) {
		return new WP_Error( 'merge_users_surecart_error', wp_strip_all_tags( $error->getMessage() ) );
	}

	return is_wp_error( $done ) ? $done : true;
}

/**
 * Checks SureCart took the kept account's email after the save.
 *
 * SureCart's own hook ignores a failed update, so the save looks fine either
 * way. Each customer that was to be told is asked what address it has now.
 * Anything but the kept account's address is a failure, and the merge stops
 * before the spare is deleted.
 *
 * @param array $customers Customer IDs by mode.
 * @param int   $kept_id   Kept account.
 * @return true|WP_Error True when every customer has the address.
 */
function blueworx_merge_users_surecart_synced( $customers, $kept_id ) {
	clean_user_cache( $kept_id );
	$email = get_userdata( $kept_id )->user_email;

	foreach ( $customers as $mode => $customer_id ) {
		if ( ! blueworx_merge_users_surecart_has_email( $customer_id, $mode, $email ) ) {
			return new WP_Error(
				'merge_users_surecart_sync',
				'',
				array(
					'started'  => true,
					'customer' => $customer_id,
				)
			);
		}
	}

	return true;
}

/**
 * Puts back the address each told customer had before the merge.
 *
 * Every customer is set straight, to its own first owner's address, so one
 * customer that came from the spare never holds the others back, and none is
 * given an address that was never its own. Each one is read back, and the
 * first SureCart will not take or confirm stops the rest.
 *
 * @param array   $customers Customer IDs by mode that were told the new address.
 * @param array   $started   From blueworx_merge_users_started().
 * @param WP_User $kept      Account kept.
 * @param WP_User $spare     Account to delete.
 * @return array {
 *     @type bool  $ok   True when every customer has its first address again.
 *     @type array $done Customer IDs by mode that were put back.
 * }
 */
function blueworx_merge_users_surecart_put_back( $customers, $started, $kept, $spare ) {
	$done = array();

	foreach ( $customers as $mode => $customer_id ) {
		// The address SureCart held, which need not be the account's; the first
		// owner's address only for a record that did not note it.
		$email = $started['customer_emails'][ $customer_id ] ?? blueworx_merge_users_started_email( $started, $customer_id, $mode, $kept, $spare );

		if ( null === $email ) {
			return array(
				'ok'   => false,
				'done' => $done,
			);
		}

		$set = blueworx_merge_users_surecart_set_email( $customer_id, $mode, $email );

		if ( is_wp_error( $set ) || ! blueworx_merge_users_surecart_has_email( $customer_id, $mode, $email ) ) {
			return array(
				'ok'   => false,
				'done' => $done,
			);
		}

		$done[ $mode ] = $customer_id;
	}

	return array(
		'ok'   => true,
		'done' => $done,
	);
}

/**
 * Puts a user's SureCart links back as they were.
 *
 * @param int   $user_id User ID.
 * @param array $ids     Customer IDs by mode; empty for none.
 */
function blueworx_merge_users_restore_links( $user_id, $ids ) {
	if ( $ids ) {
		update_user_meta( $user_id, 'sc_customer_ids', $ids );
	} else {
		delete_user_meta( $user_id, 'sc_customer_ids' );
	}
}

/**
 * Whether any meta value is worth having.
 *
 * Core writes first_name, last_name and description as empty strings on every
 * account, so "has the key" is not "has a value". '0' is a value.
 *
 * @param array $values Raw values for one key.
 * @return bool True when at least one is not an empty string.
 */
function blueworx_merge_users_has_value( $values ) {
	foreach ( (array) $values as $value ) {
		if ( '' !== $value && null !== $value ) {
			return true;
		}
	}

	return false;
}

/**
 * Whether a LearnDash course record is finished.
 *
 * @param mixed $progress One course from _sfwd-course_progress.
 * @return bool True when every step is done.
 */
function blueworx_merge_users_course_done( $progress ) {
	return is_array( $progress )
		&& ! empty( $progress['total'] )
		&& (int) ( $progress['completed'] ?? 0 ) >= (int) $progress['total'];
}

/**
 * Whether the spare got further through a course than the kept account.
 *
 * Finishing beats any number of steps; otherwise more steps done wins. A tie
 * goes to the kept account, like everything else in a merge.
 *
 * @param mixed $kept  Kept account's record for the course.
 * @param mixed $spare Spare account's record for the course.
 * @return bool True when the spare's record should win.
 */
function blueworx_merge_users_spare_further( $kept, $spare ) {
	$kept_done  = blueworx_merge_users_course_done( $kept );
	$spare_done = blueworx_merge_users_course_done( $spare );

	if ( $kept_done !== $spare_done ) {
		return $spare_done;
	}

	return (int) ( $spare['completed'] ?? 0 ) > (int) ( $kept['completed'] ?? 0 );
}

/**
 * Combines two LearnDash progress records, course by course.
 *
 * @param mixed $kept  Kept account's _sfwd-course_progress.
 * @param mixed $spare Spare account's _sfwd-course_progress.
 * @return array Combined progress, keyed by course ID.
 */
function blueworx_merge_users_course_progress( $kept, $spare ) {
	$kept = is_array( $kept ) ? $kept : array();

	foreach ( is_array( $spare ) ? $spare : array() as $course_id => $progress ) {
		if ( ! isset( $kept[ $course_id ] ) || blueworx_merge_users_spare_further( $kept[ $course_id ], $progress ) ) {
			$kept[ $course_id ] = $progress;
		}
	}

	return $kept;
}

/**
 * Combines two lists of LearnDash quiz attempts.
 *
 * @param mixed $kept  Kept account's _sfwd-quizzes.
 * @param mixed $spare Spare account's _sfwd-quizzes.
 * @return array The kept attempts, then any of the spare's not already there.
 */
function blueworx_merge_users_quizzes( $kept, $spare ) {
	$merged = array_values( is_array( $kept ) ? $kept : array() );
	$seen   = array();

	foreach ( $merged as $attempt ) {
		$seen[ ( $attempt['quiz'] ?? '' ) . '|' . ( $attempt['time'] ?? '' ) ] = true;
	}

	foreach ( is_array( $spare ) ? $spare : array() as $attempt ) {
		$key = ( $attempt['quiz'] ?? '' ) . '|' . ( $attempt['time'] ?? '' );

		if ( ! isset( $seen[ $key ] ) ) {
			$merged[]     = $attempt;
			$seen[ $key ] = true;
		}
	}

	return $merged;
}

/**
 * Which courses a merge adds, and where the spare's progress wins.
 *
 * @param int $kept_id  Account to keep.
 * @param int $spare_id Account to delete.
 * @return array 'added' and 'from_spare', each a list of course IDs.
 */
function blueworx_merge_users_learndash_preview( $kept_id, $spare_id ) {
	$kept  = get_user_meta( (int) $kept_id, '_sfwd-course_progress', true );
	$kept  = is_array( $kept ) ? $kept : array();
	$spare = get_user_meta( (int) $spare_id, '_sfwd-course_progress', true );
	$out   = array(
		'added'      => array(),
		'from_spare' => array(),
	);

	foreach ( is_array( $spare ) ? $spare : array() as $course_id => $progress ) {
		if ( ! isset( $kept[ $course_id ] ) ) {
			$out['added'][] = (int) $course_id;
		} elseif ( blueworx_merge_users_spare_further( $kept[ $course_id ], $progress ) ) {
			$out['from_spare'][] = (int) $course_id;
		}
	}

	return $out;
}

/**
 * Moves LearnDash progress, quiz attempts and activity to the kept account.
 *
 * Course access, completion dates and group membership are plain user meta and
 * come across with the rest. Each table is only touched if LearnDash made it.
 *
 * @param int $kept_id  Account to keep.
 * @param int $spare_id Account to delete.
 * @return void
 */
function blueworx_merge_users_learndash( $kept_id, $spare_id ) {
	global $wpdb;

	$spare = get_user_meta( (int) $spare_id, '_sfwd-course_progress', true );
	if ( is_array( $spare ) && $spare ) {
		$kept = get_user_meta( (int) $kept_id, '_sfwd-course_progress', true );
		update_user_meta( (int) $kept_id, '_sfwd-course_progress', wp_slash( blueworx_merge_users_course_progress( $kept, $spare ) ) );
	}

	$spare = get_user_meta( (int) $spare_id, '_sfwd-quizzes', true );
	if ( is_array( $spare ) && $spare ) {
		$kept = get_user_meta( (int) $kept_id, '_sfwd-quizzes', true );
		update_user_meta( (int) $kept_id, '_sfwd-quizzes', wp_slash( blueworx_merge_users_quizzes( $kept, $spare ) ) );
	}

	blueworx_merge_users_learndash_access( $kept_id, $spare_id );

	foreach ( blueworx_merge_users_learndash_tables() as $table ) {
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( 'learndash_user_activity' === substr( $table, -strlen( 'learndash_user_activity' ) ) ) {
				blueworx_merge_users_learndash_activity( $table, $kept_id, $spare_id );
			}

			$wpdb->update( $table, array( 'user_id' => (int) $kept_id ), array( 'user_id' => (int) $spare_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- LearnDash has no API to move a user's records.
		}
	}
}

/**
 * Leaves one activity record per step when both accounts have one.
 *
 * Both accounts may have started the same course or lesson. LearnDash expects
 * a single record for each, so before the spare's move across, the weaker of
 * every pair goes: the finished one wins, and a tie goes to the kept account.
 * Any details LearnDash kept against a removed record go with it.
 *
 * @param string $table    The activity table.
 * @param int    $kept_id  Account to keep.
 * @param int    $spare_id Account to delete.
 * @return void
 */
function blueworx_merge_users_learndash_activity( $table, $kept_id, $spare_id ) {
	global $wpdb;

	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- LearnDash's own table, named by the code above.
	$pairs = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT k.activity_id AS kept_row, s.activity_id AS spare_row, k.activity_status AS kept_status, s.activity_status AS spare_status
			FROM {$table} k
			JOIN {$table} s ON s.post_id = k.post_id AND s.course_id = k.course_id AND s.activity_type = k.activity_type
			WHERE k.user_id = %d AND s.user_id = %d",
			(int) $kept_id,
			(int) $spare_id
		)
	);

	$drop = array();
	foreach ( (array) $pairs as $pair ) {
		$drop[] = (int) $pair->spare_status > (int) $pair->kept_status ? (int) $pair->kept_row : (int) $pair->spare_row;
	}

	$drop = array_values( array_unique( $drop ) );

	if ( ! $drop ) {
		return;
	}

	$in = implode( ',', $drop );
	$wpdb->query( "DELETE FROM {$table} WHERE activity_id IN ({$in})" );

	$meta = $table . '_meta';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $meta ) ) ) === $meta ) {
		$wpdb->query( "DELETE FROM {$meta} WHERE activity_id IN ({$in})" );
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

/**
 * The LearnDash tables that hold records against a user.
 *
 * LearnDash renamed its quiz tables, and a site that never ran that upgrade
 * still has the old names, so both are listed. Only the ones that exist are
 * touched.
 *
 * @return string[] Table names.
 */
function blueworx_merge_users_learndash_tables() {
	global $wpdb;

	$tables = array(
		$wpdb->prefix . 'learndash_user_activity',
		$wpdb->prefix . 'learndash_pro_quiz_statistic_ref',
		$wpdb->prefix . 'learndash_pro_quiz_toplist',
		$wpdb->prefix . 'wp_pro_quiz_statistic_ref',
		$wpdb->prefix . 'wp_pro_quiz_toplist',
	);

	if ( class_exists( 'LDLMS_DB' ) && method_exists( 'LDLMS_DB', 'get_table_name' ) ) {
		foreach ( array( 'user_activity', 'quiz_statistic_ref', 'quiz_toplist' ) as $name ) {
			$tables[] = LDLMS_DB::get_table_name( $name );
		}
	}

	return array_values( array_unique( array_filter( $tables ) ) );
}

/**
 * Keeps course access from being cut short by a merge.
 *
 * The kept account normally wins every key, but for access that could leave
 * somebody locked out of a course they can open today: an expiring course
 * counts from the access date, so the later of the two dates wins, and an
 * "expired" mark goes when the spare still had access.
 *
 * @param int $kept_id  Account to keep.
 * @param int $spare_id Account to delete.
 * @return void
 */
function blueworx_merge_users_learndash_access( $kept_id, $spare_id ) {
	foreach ( get_user_meta( (int) $spare_id ) as $key => $values ) {
		if ( ! preg_match( '/^course_(\d+)_access_from$/', $key, $match ) ) {
			continue;
		}

		$spare_from = (int) reset( $values );
		$kept_from  = (int) get_user_meta( (int) $kept_id, $key, true );

		if ( $spare_from > $kept_from ) {
			update_user_meta( (int) $kept_id, $key, $spare_from );
		}

		if ( '' === (string) get_user_meta( (int) $spare_id, 'learndash_course_expired_' . $match[1], true ) ) {
			delete_user_meta( (int) $kept_id, 'learndash_course_expired_' . $match[1] );
		}
	}
}

/**
 * Whether two accounts may be merged.
 *
 * @param int $kept_id  Account to keep.
 * @param int $spare_id Account to delete.
 * @param int $actor_id Person running the merge.
 * @return true|WP_Error True, or why not.
 */
function blueworx_merge_users_check( $kept_id, $spare_id, $actor_id ) {
	if ( is_multisite() ) {
		return new WP_Error( 'merge_users_multisite', __( 'Merging accounts is not available on a multisite network, because deleting an account there removes it from every site.', 'blueworx-labs-wordpress' ) );
	}

	$kept  = get_userdata( (int) $kept_id );
	$spare = get_userdata( (int) $spare_id );

	if ( ! $kept || ! $spare ) {
		return new WP_Error( 'merge_users_missing', __( 'One of those accounts no longer exists. It may have been merged or deleted in another tab.', 'blueworx-labs-wordpress' ) );
	}

	if ( (int) $kept->ID === (int) $spare->ID ) {
		return new WP_Error( 'merge_users_same', __( 'Pick two different accounts.', 'blueworx-labs-wordpress' ) );
	}

	if ( (int) $actor_id === (int) $spare->ID ) {
		return new WP_Error( 'merge_users_self', __( 'You cannot delete the account you are signed in as. Keep that one instead.', 'blueworx-labs-wordpress' ) );
	}

	// A merge hands the kept account the spare's roles, which is the same as
	// assigning them, so it needs the same permission WordPress asks for that.
	if ( array_diff( (array) $spare->roles, (array) $kept->roles ) && ! user_can( (int) $actor_id, 'promote_users' ) ) {
		return new WP_Error( 'merge_users_roles', __( 'The account being deleted has roles the kept one does not, and this account is not allowed to hand out roles. Ask an administrator.', 'blueworx-labs-wordpress' ) );
	}

	foreach ( array( $kept, $spare ) as $user ) {
		foreach ( blueworx_readonly_roles() as $slug ) {
			if ( blueworx_readonly_user_has_role( $user, $slug ) ) {
				return new WP_Error(
					'merge_users_readonly',
					sprintf(
						/* translators: %s: username. */
						__( '%s is a support, read-only or external account. Those cannot be merged.', 'blueworx-labs-wordpress' ),
						$user->user_login
					)
				);
			}
		}
	}

	$customers = blueworx_merge_users_surecart_plan( $kept->ID, $spare->ID );

	if ( is_wp_error( $customers ) ) {
		return $customers;
	}

	return true;
}

/**
 * What a merge would change, without changing anything.
 *
 * @param int $kept_id  Account to keep.
 * @param int $spare_id Account to delete.
 * @return array {
 *     @type WP_User  $kept                        Account kept.
 *     @type WP_User  $spare                       Account deleted.
 *     @type array    $emails                      'kept' and 'spare' addresses.
 *     @type string[] $meta_filled                 Keys filled from the spare.
 *     @type string[] $roles_added                 Roles the kept account gains.
 *     @type int      $posts                       Posts of any type moving.
 *     @type int      $comments                    Comments moving.
 *     @type int[]    $courses_added               LearnDash courses only the spare had.
 *     @type int[]    $courses_progress_from_spare Courses where the spare was further along.
 *     @type array    $surecart                    Customer IDs the kept account ends with.
 *     @type array    $surecart_before             Customer IDs the kept account started with.
 *     @type array    $surecart_left_behind        Customer IDs that stay in SureCart without a link, by mode.
 *     @type array    $surecart_reasons            Why each customer was chosen, by mode.
 * }
 */
function blueworx_merge_users_preview( $kept_id, $spare_id ) {
	global $wpdb;

	$kept       = get_userdata( (int) $kept_id );
	$spare      = get_userdata( (int) $spare_id );
	$kept_meta  = get_user_meta( $kept->ID );
	$spare_meta = get_user_meta( $spare->ID );
	$filled     = array();

	foreach ( $spare_meta as $key => $values ) {
		if ( blueworx_merge_users_skip_meta( $key ) || ! blueworx_merge_users_has_value( $values ) ) {
			continue;
		}

		// The spare's "expired" mark must not lock the kept account out of a
		// course it can still open.
		if ( preg_match( '/^learndash_course_expired_(\d+)$/', $key, $match )
			&& isset( $kept_meta[ 'course_' . $match[1] . '_access_from' ] ) ) {
			continue;
		}

		if ( ! isset( $kept_meta[ $key ] ) || ! blueworx_merge_users_has_value( $kept_meta[ $key ] ) ) {
			$filled[] = $key;
		}
	}

	$customers = blueworx_merge_users_surecart_plan( $kept->ID, $spare->ID );
	$customers = is_wp_error( $customers )
		? array(
			'ids'         => blueworx_merge_users_surecart_ids( $kept->ID ) + blueworx_merge_users_surecart_ids( $spare->ID ),
			'left_behind' => array(),
			'reasons'     => array(),
		)
		: $customers;

	$courses = function_exists( 'blueworx_merge_users_learndash_preview' )
		? blueworx_merge_users_learndash_preview( $kept->ID, $spare->ID )
		: array(
			'added'      => array(),
			'from_spare' => array(),
		);

	return array(
		'kept'                        => $kept,
		'spare'                       => $spare,
		'emails'                      => array(
			'kept'  => $kept->user_email,
			'spare' => $spare->user_email,
		),
		'meta_filled'                 => $filled,
		'roles_added'                 => array_values( array_diff( (array) $spare->roles, (array) $kept->roles ) ),
		'posts'                       => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_author = %d AND post_type <> 'revision'", $spare->ID ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A count across every post type; no API gives one.
		'comments'                    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE user_id = %d", $spare->ID ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Same.
		'courses_added'               => $courses['added'],
		'courses_progress_from_spare' => $courses['from_spare'],
		'surecart'                    => $customers['ids'],
		'surecart_before'             => blueworx_merge_users_surecart_ids( $kept->ID ),
		'surecart_left_behind'        => $customers['left_behind'],
		'surecart_reasons'            => $customers['reasons'],
	);
}

/**
 * Puts SureCart, both sign-in addresses and both links back as the merge found them.
 *
 * Nothing is written to WordPress unless SureCart has every address back and no
 * address either account started with has been taken. Both addresses are written
 * together: if the second cannot be, the first goes back to what it had.
 *
 * @param array   $ready   Customers told the new address, by mode.
 * @param array   $restore Customers to give an address back, by mode.
 * @param array   $applied From blueworx_merge_users_preview().
 * @param array   $started From blueworx_merge_users_started().
 * @param WP_User $kept    Account kept.
 * @param WP_User $spare   Account to delete.
 * @return array {
 *     @type bool   $ok   Whether everything is as it was.
 *     @type string $why  When not: 'down', 'taken' or 'unknown'.
 *     @type array  $done Customers SureCart was given back.
 * }
 */
function blueworx_merge_users_roll_back( $ready, $restore, $applied, $started, $kept, $spare ) {
	global $wpdb;

	$taken    = blueworx_merge_users_emails_taken( $started, $kept, $spare );
	$why      = $taken ? 'taken' : 'down';
	$put_back = $taken
		? array(
			'ok'   => false,
			'done' => array(),
		)
		: blueworx_merge_users_surecart_put_back( $restore, $started, $kept, $spare );

	// A customer whose address was never read cannot be given it back, so the
	// merge cannot say everything is as it was.
	if ( $put_back['ok'] && $ready ) {
		foreach ( $applied['surecart'] as $customer_id ) {
			if ( ! isset( $started['customer_emails'][ $customer_id ] ) ) {
				$put_back['ok'] = false;
				$why            = 'unknown';
			}
		}
	}

	// An address can be taken while SureCart is being put back, so each is
	// written only if it is still free at that moment, and none stays written if
	// the other cannot be.
	if ( $put_back['ok'] ) {
		$before  = array();
		$written = array();

		foreach ( array_keys( $started['emails'] ) as $account_id ) {
			clean_user_cache( (int) $account_id );
			$before[ $account_id ] = get_userdata( (int) $account_id )->user_email;
		}

		foreach ( $started['emails'] as $account_id => $email ) {
			if ( blueworx_merge_users_give_back_email( (int) $account_id, $email, $kept, $spare ) ) {
				$written[] = $account_id;
				continue;
			}

			foreach ( $written as $done_id ) {
				$wpdb->update( $wpdb->users, array( 'user_email' => $before[ $done_id ] ), array( 'ID' => (int) $done_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				clean_user_cache( (int) $done_id );
			}

			$put_back['ok'] = false;
			$why            = 'taken';
			break;
		}
	}

	if ( ! $put_back['ok'] ) {
		return array(
			'ok'   => false,
			'why'  => $why,
			'done' => $put_back['done'],
		);
	}

	foreach ( $started['customers'] as $account_id => $ids ) {
		blueworx_merge_users_restore_links( (int) $account_id, $ids );
	}

	foreach ( array( $kept->ID, $spare->ID ) as $account_id ) {
		delete_user_meta( $account_id, 'blueworx_merge_started' );
		delete_user_meta( $account_id, 'blueworx_merge_sync_pending' );
	}

	return array(
		'ok'   => true,
		'why'  => '',
		'done' => $put_back['done'],
	);
}

/**
 * Merges the spare account into the kept one, then deletes the spare.
 *
 * @param int    $kept_id    Account to keep.
 * @param int    $spare_id   Account to delete.
 * @param string $email_from Which email the kept account ends with: 'kept' or 'spare'.
 * @param int    $actor_id   Person running the merge.
 * @param array  $expected   Customer IDs by mode the person was shown in the preview, or null when not asked.
 * @return array|WP_Error What was applied (as blueworx_merge_users_preview()), or why not.
 */
function blueworx_merge_users_run( $kept_id, $spare_id, $email_from, $actor_id, $expected = null ) {
	global $wpdb;

	$check = blueworx_merge_users_check( $kept_id, $spare_id, $actor_id );

	if ( is_wp_error( $check ) ) {
		return $check;
	}

	$applied = blueworx_merge_users_preview( $kept_id, $spare_id );
	$kept    = $applied['kept'];
	$spare   = $applied['spare'];

	// Which customer stays can change between the preview and the click, if
	// one of them buys something. The confirmation was for the one shown.
	if ( is_array( $expected ) ) {
		$shown = $expected;
		$now   = $applied['surecart'];
		ksort( $shown );
		ksort( $now );

		if ( $shown !== $now ) {
			return new WP_Error(
				'merge_users_surecart_changed',
				__( 'The SureCart customer that would be kept has changed since you looked at the preview, because one of them has made a purchase. Nothing has been changed. Check the preview again.', 'blueworx-labs-wordpress' )
			);
		}
	}

	// Before anything moves: if a customer's email would change, SureCart has to
	// be there to hear it.
	$started = blueworx_merge_users_started( $kept, $spare );
	$held    = array();
	$ready   = blueworx_merge_users_surecart_ready( $applied, $email_from, $held );

	if ( is_wp_error( $ready ) ) {
		return blueworx_merge_users_after_earlier_try( $ready, $started, $kept, $spare );
	}

	// Where the merge started, written down before anything moves, so a retry
	// knows each customer's first owner and address however this try ends. A
	// retry adds a customer it has not met yet, for example after the two
	// accounts were swapped; nothing has touched that customer's address.
	if ( $started['saved'] ) {
		$told = array();

		foreach ( blueworx_merge_users_pending( array( $kept->ID, $spare->ID ) ) as $ids ) {
			$told = array_merge( $told, $ids );
		}

		$noted = false;

		foreach ( $held as $customer_id => $email ) {
			if ( ! isset( $started['customer_emails'][ $customer_id ] ) && ! in_array( $customer_id, $told, true ) ) {
				$started['customer_emails'][ $customer_id ] = $email;
				$noted                                      = true;
			}
		}

		if ( $noted ) {
			$record = $started;
			unset( $record['saved'] );
			update_user_meta( $kept->ID, 'blueworx_merge_started', $record );
		}
	}

	// Customers a failed merge puts back: the ones told, and any other whose
	// address SureCart holds, since saving the account reaches them all.
	$restore = array_filter(
		$applied['surecart'],
		static function ( $customer_id ) use ( $ready, $started ) {
			return in_array( $customer_id, $ready, true ) || isset( $started['customer_emails'][ $customer_id ] );
		}
	);

	// Every customer either account started with, not only the one left on the
	// kept account, is asked about before anything moves.
	$recheck = blueworx_merge_users_surecart_recheck( $started, $applied['surecart'] );

	if ( is_wp_error( $recheck ) ) {
		// An earlier try moved things. A customer that bought since must be linked
		// to the account that had it, or its purchase stays on nobody and a retry
		// never sees it. Everything goes back if it can, the links at least if not.
		if ( 'merge_users_surecart_purchases' === $recheck->get_error_code() && ( $started['saved'] || blueworx_merge_users_moved( $kept, $spare ) ) ) {
			$back = blueworx_merge_users_roll_back( $ready, $restore, $applied, $started, $kept, $spare );

			if ( ! $back['ok'] ) {
				foreach ( $started['customers'] as $account_id => $ids ) {
					blueworx_merge_users_restore_links( (int) $account_id, $ids );
				}
			}
		}

		return blueworx_merge_users_after_earlier_try( $recheck, $started, $kept, $spare );
	}

	$email_from = blueworx_merge_users_email_from( $kept, $spare, $email_from );
	$links      = array(
		'kept'  => blueworx_merge_users_surecart_ids( $kept->ID ),
		'spare' => blueworx_merge_users_surecart_ids( $spare->ID ),
	);

	if ( ! $started['saved'] ) {
		$started['customer_emails'] = $held;
		$record                     = $started;
		unset( $record['saved'] );
		update_user_meta( $kept->ID, 'blueworx_merge_started', $record );

		// $restore above was worked out before the first try's record was filled.
		$restore = array_filter(
			$applied['surecart'],
			static function ( $customer_id ) use ( $ready, $started ) {
				return in_array( $customer_id, $ready, true ) || isset( $started['customer_emails'][ $customer_id ] );
			}
		);
	}

	update_user_meta( $kept->ID, 'blueworx_merge_moved', $started['pair'] );

	// Written down before anything moves, and only cleared once SureCart is
	// confirmed to have the address. Any stop in between, however it happens,
	// makes the next try ask SureCart again instead of trusting what moved.
	if ( $ready ) {
		update_user_meta( $kept->ID, 'blueworx_merge_sync_pending', $ready );
	}

	if ( function_exists( 'blueworx_merge_users_learndash' ) ) {
		blueworx_merge_users_learndash( $kept->ID, $spare->ID );
	}

	// The link moves before the spare is deleted, so nothing that listens for a
	// deleted account can find a customer on it.
	if ( $applied['surecart'] ) {
		update_user_meta( $kept->ID, 'sc_customer_ids', $applied['surecart'] );
	}
	delete_user_meta( $spare->ID, 'sc_customer_ids' );

	foreach ( $applied['meta_filled'] as $key ) {
		delete_user_meta( $kept->ID, $key );

		foreach ( get_user_meta( $spare->ID, $key, false ) as $value ) {
			add_user_meta( $kept->ID, $key, wp_slash( $value ) );
		}
	}

	$kept_user = new WP_User( $kept->ID );
	foreach ( $applied['roles_added'] as $role ) {
		$kept_user->add_role( $role );
	}

	$comment_ids = $wpdb->get_col( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE user_id = %d", $spare->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- No API moves comments between users.
	$wpdb->update( $wpdb->comments, array( 'user_id' => $kept->ID ), array( 'user_id' => $spare->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Same.
	clean_comment_cache( array_map( 'intval', $comment_ids ) );

	/**
	 * Fires before the spare account is deleted, for anything else to move.
	 *
	 * @param int $kept_id  Account kept.
	 * @param int $spare_id Account about to be deleted.
	 */
	do_action( 'blueworx_merge_users', $kept->ID, $spare->ID );

	$update = array( 'ID' => $kept->ID );

	if ( '' === $kept->user_url && '' !== $spare->user_url ) {
		$update['user_url'] = $spare->user_url;
	}

	if ( 'spare' === $email_from && $spare->user_email !== $kept->user_email ) {
		// WordPress refuses two accounts with one address, so the spare lets go
		// of it first. Written straight to the table: through wp_update_user()
		// SureCart would push the placeholder onto the spare's customer.
		$wpdb->update( $wpdb->users, array( 'user_email' => 'merged-' . $spare->ID . '@invalid' ), array( 'ID' => $spare->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_user_cache( $spare->ID );
		$update['user_email'] = $spare->user_email;
	}

	// SureCart copies an account's email onto its customers only when the
	// account is saved. A customer that came from the spare still has the
	// spare's address until then, and receipts would keep going there.
	$moved_customer = array_diff_assoc( $applied['surecart'], $applied['surecart_before'] );

	if ( count( $update ) > 1 || $moved_customer || $ready ) {
		add_filter( 'send_email_change_email', '__return_false' );
		add_filter( 'send_password_change_email', '__return_false' );
		$updated = wp_update_user( wp_slash( $update ) );
		remove_filter( 'send_email_change_email', '__return_false' );
		remove_filter( 'send_password_change_email', '__return_false' );

		if ( is_wp_error( $updated ) ) {
			// The save never reached SureCart, so the spare takes its address back,
			// unless someone else has it by now (the spare then keeps the placeholder,
			// which nobody reads), and both links go back to where this try found them.
			blueworx_merge_users_give_back_email( (int) $spare->ID, $spare->user_email, $kept, $spare );
			blueworx_merge_users_restore_links( $kept->ID, $links['kept'] );
			blueworx_merge_users_restore_links( $spare->ID, $links['spare'] );

			if ( ! $started['saved'] ) {
				delete_user_meta( $kept->ID, 'blueworx_merge_started' );
			}

			// Everything before this has already moved, so the screen must not
			// say nothing happened. 'started' is how it tells.
			return new WP_Error(
				'merge_users_email',
				sprintf(
					/* translators: %s: WordPress's reason. */
					__( 'Everything else moved across, but the kept account could not be saved: %s Nothing has been deleted, so it is safe to try again once that is sorted.', 'blueworx-labs-wordpress' ),
					wp_strip_all_tags( $updated->get_error_message() )
				),
				array( 'started' => true )
			);
		}
	}

	$synced = $ready ? blueworx_merge_users_surecart_synced( $ready, $kept->ID ) : true;

	if ( is_wp_error( $synced ) ) {
		$customer = $synced->get_error_data()['customer'] ?? '';

		// SureCart may have taken the new address for some customers and not
		// others. Each one is set straight back to the address it held.
		$back = blueworx_merge_users_roll_back( $ready, $restore, $applied, $started, $kept, $spare );

		if ( $back['ok'] ) {
			return new WP_Error(
				'merge_users_surecart_sync',
				sprintf(
					/* translators: %s: SureCart customer ID. */
					__( 'Everything else moved across, but SureCart did not take the new email for customer %s. Both accounts have their own addresses back, in WordPress and in SureCart. Nothing has been deleted, so it is safe to try again.', 'blueworx-labs-wordpress' ),
					$customer
				),
				array( 'started' => true )
			);
		}

		$why = $back['why'];

		// It could not all be put back. The kept account keeps the new address,
		// which is the one SureCart was told, rather than leave WordPress saying one
		// thing and SureCart another. Any customer already set back is told the new
		// address again. Every customer told stays noted, and the record of where
		// the merge started stays, so the next try checks each of them before the
		// spare can be deleted.
		clean_user_cache( $kept->ID );
		$final = get_userdata( $kept->ID )->user_email;

		// Unless WordPress is back to the address the kept account started with,
		// which is what SureCart was just given back.
		if ( 0 !== strcasecmp( $final, (string) ( $started['emails'][ (int) $kept->ID ] ?? '' ) ) ) {
			foreach ( $back['done'] as $mode => $customer_id ) {
				blueworx_merge_users_surecart_set_email( $customer_id, $mode, $final );
			}
		}

		return new WP_Error(
			'merge_users_surecart_sync',
			sprintf(
				'unknown' === $why
					/* translators: 1: SureCart customer ID, 2: email address. */
					? __( 'Everything else moved across, but SureCart did not take the new email for customer %1$s, and the address SureCart held for another customer was not noted, so everything cannot be put back as it was. The kept account now uses %2$s. Nothing has been deleted: try again.', 'blueworx-labs-wordpress' )
					: ( 'taken' === $why
					/* translators: 1: SureCart customer ID, 2: email address. */
					? __( 'Everything else moved across, but SureCart did not take the new email for customer %1$s, and an address one of the accounts started with has since been given to another account, so the accounts cannot be put back. The kept account now uses %2$s. Nothing has been deleted: sort out that address, then try again.', 'blueworx-labs-wordpress' )
					/* translators: 1: SureCart customer ID, 2: email address. */
					: __( 'Everything else moved across, but SureCart stopped answering before it confirmed the new email for customer %1$s. The kept account now uses %2$s, and SureCart may still send receipts to the old address until a retry succeeds. Nothing has been deleted: try again once SureCart is answering, and SureCart will be checked before the spare account is removed.', 'blueworx-labs-wordpress' ) ),
				$customer,
				$final
			),
			array( 'started' => true )
		);
	}

	// SureCart took time to answer. A customer left without a link may have bought
	// in that time, so it is asked afresh now, just before the spare goes.
	$late = blueworx_merge_users_surecart_recheck( $started, $applied['surecart'], true );

	if ( is_wp_error( $late ) ) {
		// Everything goes back as it was, sign-in addresses and links together, so
		// the next try keeps the customer that bought. If that cannot be done, the
		// links at least go back, so the purchase is not left on nobody.
		$back = blueworx_merge_users_roll_back( $ready, $restore, $applied, $started, $kept, $spare );

		if ( ! $back['ok'] ) {
			foreach ( $started['customers'] as $account_id => $ids ) {
				blueworx_merge_users_restore_links( (int) $account_id, $ids );
			}
		}

		return blueworx_merge_users_after_earlier_try( $late, $started, $kept, $spare );
	}

	foreach ( array( $kept->ID, $spare->ID ) as $account_id ) {
		delete_user_meta( $account_id, 'blueworx_merge_sync_pending' );
		delete_user_meta( $account_id, 'blueworx_merge_started' );
		delete_user_meta( $account_id, 'blueworx_merge_moved' );
	}

	// The spare's own record of earlier merges comes too, so the history of
	// who was folded into whom survives however many merges it took.
	foreach ( get_user_meta( $spare->ID, 'blueworx_merge_log', false ) as $earlier ) {
		add_user_meta( $kept->ID, 'blueworx_merge_log', wp_slash( $earlier ) );
	}

	// The addresses both accounts started with, even when an earlier try left
	// the new one in place.
	clean_user_cache( $kept->ID );
	$first_kept  = $started['emails'][ (int) $kept->ID ] ?? $kept->user_email;
	$first_spare = $started['emails'][ (int) $spare->ID ] ?? $spare->user_email;
	$final       = get_userdata( $kept->ID )->user_email;

	add_user_meta(
		$kept->ID,
		'blueworx_merge_log',
		wp_slash(
			array(
				'time'        => time(),
				'actor'       => (int) $actor_id,
				'kept_email'  => $first_kept,
				'spare_id'    => (int) $spare->ID,
				'spare_login' => $spare->user_login,
				'spare_email' => $first_spare,
				'email_from'  => 0 !== strcasecmp( $final, $first_kept ) && 0 === strcasecmp( $final, $first_spare ) ? 'spare' : 'kept',
			)
		)
	);

	require_once ABSPATH . 'wp-admin/includes/user.php';

	if ( ! wp_delete_user( $spare->ID, $kept->ID ) ) {
		return new WP_Error(
			'merge_users_delete',
			__( 'Everything was moved across, but the spare account could not be deleted. Delete it from the Users list.', 'blueworx-labs-wordpress' ),
			array( 'started' => true )
		);
	}

	return $applied;
}
