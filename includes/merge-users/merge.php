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
 * The email SureCart holds for a customer.
 *
 * The filter is the seam the tests use.
 *
 * @param string $customer_id SureCart customer ID.
 * @param string $mode        "live" or "test".
 * @return string|WP_Error|null The address, why SureCart could not say, or null when SureCart is not on this site.
 */
function blueworx_merge_users_surecart_email( $customer_id, $mode ) {
	$short = apply_filters( 'blueworx_merge_users_surecart_email', null, $customer_id, $mode );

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

	$fields = is_object( $customer ) && method_exists( $customer, 'toArray' ) ? (array) $customer->toArray() : (array) $customer;
	$email  = $fields['email'] ?? '';

	// SureCart answering without an address is not "nobody to ask".
	return is_string( $email ) && '' !== $email
		? $email
		: new WP_Error( 'merge_users_surecart_error', __( 'SureCart gave an answer that could not be read.', 'blueworx-labs-wordpress' ) );
}

/**
 * Gives one SureCart customer an address, and checks SureCart took it.
 *
 * The filter is the seam the tests use.
 *
 * @param string $customer_id SureCart customer ID.
 * @param string $mode        "live" or "test".
 * @param string $email       Address.
 * @return bool True when SureCart now holds that address.
 */
function blueworx_merge_users_surecart_set_email( $customer_id, $mode, $email ) {
	$done = apply_filters( 'blueworx_merge_users_surecart_set_email', null, $customer_id, $mode, $email );

	if ( null === $done ) {
		try {
			$done = \SureCart\Models\Customer::update(
				array(
					'id'    => $customer_id,
					'email' => $email,
				)
			);
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	if ( is_wp_error( $done ) || false === $done ) {
		return false;
	}

	$now = blueworx_merge_users_surecart_email( $customer_id, $mode );

	return is_string( $now ) && 0 === strcasecmp( $now, $email );
}

/**
 * Works out which SureCart customers the kept account ends with.
 *
 * Where only one account has a customer in a mode, or both have the same one,
 * there is nothing to decide. Where each has its own, the one with purchases
 * stays, because SureCart cannot move them, and the other is left without a
 * link. If neither has bought, the kept account's own stays. If both have, or
 * SureCart cannot say, the merge is refused.
 *
 * @param int $kept_id  Account to keep.
 * @param int $spare_id Account to delete.
 * @return array|WP_Error {
 *     @type array $ids         Customer IDs the kept account ends with, by mode.
 *     @type array $left_behind IDs that stay in SureCart but lose their link, by mode.
 *     @type array $reasons     Why, by mode: 'spare_bought', 'kept_bought' or 'kept'.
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
					__( 'Both accounts have their own SureCart customer (%1$s / %2$s), and SureCart could not be asked which of them has purchases. Nothing has been changed. Try again in a minute.', 'blueworx-labs-wordpress' ),
					$kept_customer,
					$spare_customer
				)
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
				__( 'Both accounts have their own SureCart customer with purchases (%s), and SureCart cannot move purchases between customers. Sort them out in SureCart first. Nothing has been changed.', 'blueworx-labs-wordpress' ),
				implode( ', ', $names )
			),
			array( 'clashes' => $clashes )
		);
	}

	return $plan;
}

/**
 * Asks SureCart afresh whether a customer being let go has bought anything.
 *
 * @param array $left_behind Customer IDs losing their link, by mode.
 * @return true|WP_Error True when none has, or why the merge must stop.
 */
function blueworx_merge_users_surecart_still_empty( $left_behind ) {
	foreach ( $left_behind as $mode => $customer_id ) {
		$bought = blueworx_merge_users_surecart_has_purchases( $customer_id, $mode, true );

		if ( is_wp_error( $bought ) ) {
			return new WP_Error(
				'merge_users_surecart_unreachable',
				sprintf(
					/* translators: %s: SureCart customer ID. */
					__( 'SureCart could not be asked whether customer %s, which would be left without a link, has purchases, so the merge was stopped.', 'blueworx-labs-wordpress' ),
					$customer_id
				)
			);
		}

		if ( $bought ) {
			return new WP_Error(
				'merge_users_surecart_changed',
				sprintf(
					/* translators: %s: SureCart customer ID. */
					__( 'SureCart customer %s, which would be left without a link, has just made a purchase, so the merge was stopped. Check the preview again.', 'blueworx-labs-wordpress' ),
					$customer_id
				)
			);
		}
	}

	return true;
}

/**
 * The SureCart email changes a merge needs, read before anything changes.
 *
 * A customer whose account's email changes is given the kept account's final
 * address. SureCart keeps one customer per address, so a customer being let go
 * that holds that address gives it up first. Each change carries the address
 * SureCart holds now, so it can be given back. A merge that changes no
 * customer's email never asks SureCart, and a site without SureCart has nobody
 * to tell.
 *
 * @param array  $plan  From blueworx_merge_users_preview().
 * @param string $email The kept account's email after the merge.
 * @return array|WP_Error Customer ID => array( 'mode', 'from', 'to' ), in the order to make them, or why not.
 */
function blueworx_merge_users_surecart_changes( $plan, $email ) {
	$kept_sc = blueworx_merge_users_surecart_ids( $plan['kept']->ID );
	$tell    = array();

	foreach ( $plan['surecart'] as $mode => $customer_id ) {
		$owner = ( $kept_sc[ $mode ] ?? null ) === $customer_id ? $plan['kept'] : $plan['spare'];

		if ( 0 !== strcasecmp( $owner->user_email, $email ) ) {
			$tell[ $mode ] = $customer_id;
		}
	}

	$free = array_intersect_key( $plan['surecart_left_behind'], $tell );
	$all  = array();

	// Customers being let go give the address up before anyone is told it.
	foreach ( array( $free, $tell ) as $is_tell => $customers ) {
		foreach ( $customers as $mode => $customer_id ) {
			$held = blueworx_merge_users_surecart_email( $customer_id, $mode );

			if ( is_wp_error( $held ) ) {
				return new WP_Error(
					'merge_users_surecart_unreachable',
					sprintf(
						/* translators: %s: SureCart customer ID. */
						__( 'The merge changes the email on SureCart customer %s, and SureCart could not be asked about it. Nothing has been changed. Try again in a minute.', 'blueworx-labs-wordpress' ),
						$customer_id
					)
				);
			}

			if ( null === $held || ( $is_tell ? 0 === strcasecmp( $held, $email ) : 0 !== strcasecmp( $held, $email ) ) ) {
				continue;
			}

			$all[ $customer_id ] = array(
				'mode' => $mode,
				'from' => $held,
				'to'   => $is_tell ? $email : 'merged-' . $customer_id . '@merged.invalid',
			);
		}
	}

	return $all;
}

/**
 * Puts SureCart customers back to the addresses they held, and finishes the message.
 *
 * @param array    $changes Changes made, as blueworx_merge_users_surecart_changes().
 * @param WP_Error $error   Why the merge stopped.
 * @return WP_Error The error, saying what is left to sort out in SureCart.
 */
function blueworx_merge_users_surecart_undo( $changes, $error ) {
	$stuck = array();

	foreach ( array_reverse( $changes, true ) as $customer_id => $change ) {
		if ( ! blueworx_merge_users_surecart_set_email( $customer_id, $change['mode'], $change['from'] ) ) {
			$stuck[] = $customer_id . ' (' . $change['from'] . ')';
		}
	}

	return new WP_Error(
		$error->get_error_code(),
		$error->get_error_message() . ' ' . (
			$stuck
				/* translators: %s: SureCart customer IDs, each with the email it should have. */
				? sprintf( __( 'Nothing in WordPress has been changed, but SureCart could not be given back the email of these customers: %s. Set them back in SureCart before trying again.', 'blueworx-labs-wordpress' ), implode( ', ', $stuck ) )
				: __( 'Nothing has been changed.', 'blueworx-labs-wordpress' )
		)
	);
}

/**
 * Makes every SureCart change a merge needs, or none.
 *
 * Each change is checked with SureCart before the next. If one does not take,
 * or a customer being let go buys something meanwhile, the ones already made
 * are put back.
 *
 * @param array $changes     From blueworx_merge_users_surecart_changes().
 * @param array $left_behind Customer IDs losing their link, by mode.
 * @return true|WP_Error True when SureCart is ready for WordPress to change, or why not.
 */
function blueworx_merge_users_surecart_apply( $changes, $left_behind ) {
	$done = array();

	foreach ( $changes as $customer_id => $change ) {
		if ( ! blueworx_merge_users_surecart_set_email( $customer_id, $change['mode'], $change['to'] ) ) {
			return blueworx_merge_users_surecart_undo(
				$done,
				new WP_Error(
					'merge_users_surecart_sync',
					/* translators: %s: SureCart customer ID. */
					sprintf( __( 'SureCart did not take the new email for customer %s, so the merge was stopped.', 'blueworx-labs-wordpress' ), $customer_id )
				)
			);
		}

		$done[ $customer_id ] = $change;
	}

	$empty = $done ? blueworx_merge_users_surecart_still_empty( $left_behind ) : true;

	return is_wp_error( $empty ) ? blueworx_merge_users_surecart_undo( $done, $empty ) : true;
}

/**
 * Notes an earlier try at a merge can leave on an account.
 *
 * Earlier builds of this feature wrote these when a merge stopped part-way, and
 * tried to repair it on the next go. Nothing writes them now. A pair with one
 * is refused until someone has checked the accounts and cleared it.
 *
 * @return string[] Meta keys.
 */
function blueworx_merge_users_note_keys() {
	return array( 'blueworx_merge_started', 'blueworx_merge_moved', 'blueworx_merge_sync_pending' );
}

/**
 * Which of two accounts carry a note from an earlier try that stopped part-way.
 *
 * @param WP_User[] $users Accounts.
 * @return WP_User[] Those with a note.
 */
function blueworx_merge_users_noted( $users ) {
	$noted = array();

	foreach ( $users as $user ) {
		foreach ( blueworx_merge_users_note_keys() as $key ) {
			if ( get_user_meta( $user->ID, $key, false ) ) {
				$noted[] = $user;
				break;
			}
		}
	}

	return $noted;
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

	$noted = blueworx_merge_users_noted( array( $kept, $spare ) );

	if ( $noted ) {
		return new WP_Error(
			'merge_users_earlier_try',
			sprintf(
				/* translators: %s: username(s). */
				__( 'An earlier try at merging %s stopped part-way, so it is not merged again until someone has checked it. In Users, check each account has the email it should. In SureCart, check each customer is linked to the right account and has the right email. Then clear the note and try again. Nothing has been changed.', 'blueworx-labs-wordpress' ),
				implode( ' / ', wp_list_pluck( $noted, 'user_login' ) )
			),
			array( 'noted' => true )
		);
	}

	$customers = blueworx_merge_users_surecart_plan( $kept->ID, $spare->ID );

	return is_wp_error( $customers ) ? $customers : true;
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
 * Merges the spare account into the kept one, then deletes the spare.
 *
 * Everything that can fail outside WordPress happens first. SureCart is asked,
 * changed and checked before WordPress is touched, and if any of that fails,
 * SureCart is put back and nothing in WordPress has changed. The two sign-in
 * emails then change in one statement, and only after that does anything else
 * move.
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

	// A run that stopped part-way can leave the spare holding the placeholder
	// below. Taking that would give the kept account an address nobody reads.
	if ( preg_match( '/^merged-\d+@invalid$/', $spare->user_email ) ) {
		$email_from = 'kept';
	}

	$new_email = 'spare' === $email_from && $spare->user_email !== $kept->user_email;
	$final     = $new_email ? $spare->user_email : $kept->user_email;
	$unchanged = ' ' . __( 'Nothing has been changed.', 'blueworx-labs-wordpress' );
	$taken     = new WP_Error(
		'merge_users_email_taken',
		/* translators: %s: email address. */
		sprintf( __( 'Another account already uses %s, so the kept account cannot take it.', 'blueworx-labs-wordpress' ), $final )
	);
	$owner = $new_email ? $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE user_email = %s AND ID NOT IN ( %d, %d ) LIMIT 1", $final, $kept->ID, $spare->ID ) ) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- email_exists() names only one owner, which may be the spare.

	if ( $owner ) {
		return new WP_Error( $taken->get_error_code(), $taken->get_error_message() . $unchanged );
	}

	// SureCart first, while nothing in WordPress has changed. A customer being
	// let go is asked once more, right before SureCart is changed.
	$changes = blueworx_merge_users_surecart_changes( $applied, $final );

	if ( is_wp_error( $changes ) ) {
		return $changes;
	}

	$empty = blueworx_merge_users_surecart_still_empty( $applied['surecart_left_behind'] );

	if ( is_wp_error( $empty ) ) {
		return new WP_Error( $empty->get_error_code(), $empty->get_error_message() . $unchanged );
	}

	$ready = blueworx_merge_users_surecart_apply( $changes, $applied['surecart_left_behind'] );

	if ( is_wp_error( $ready ) ) {
		return $ready;
	}

	// Both sign-in emails change in one statement, and only if no other account
	// has the address by then, so it can never be held by two.
	if ( $new_email ) {
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One statement checks and writes both accounts together.
			$wpdb->prepare(
				"UPDATE {$wpdb->users} SET user_email = CASE WHEN ID = %d THEN %s ELSE %s END, user_activation_key = CASE WHEN ID = %d THEN '' ELSE user_activation_key END WHERE ID IN ( %d, %d ) AND NOT EXISTS ( SELECT 1 FROM ( SELECT ID FROM {$wpdb->users} WHERE user_email = %s AND ID NOT IN ( %d, %d ) ) AS taken )",
				$kept->ID,
				$final,
				'merged-' . $spare->ID . '@invalid',
				$kept->ID,
				$kept->ID,
				$spare->ID,
				$final,
				$kept->ID,
				$spare->ID
			)
		);
		clean_user_cache( $kept->ID );
		clean_user_cache( $spare->ID );

		if ( 0 !== strcasecmp( (string) get_userdata( $kept->ID )->user_email, $final ) ) {
			return blueworx_merge_users_surecart_undo( $changes, $taken );
		}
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

	// The kept account is saved when it changed, so anything that listens for
	// that hears it. Its email is already in place.
	if ( count( $update ) > 1 || $new_email ) {
		add_filter( 'send_email_change_email', '__return_false' );
		add_filter( 'send_password_change_email', '__return_false' );
		$updated = wp_update_user( wp_slash( $update ) );
		remove_filter( 'send_email_change_email', '__return_false' );
		remove_filter( 'send_password_change_email', '__return_false' );

		if ( is_wp_error( $updated ) ) {
			// Everything before this has already moved, so the screen must not
			// say nothing happened. 'started' is how it tells.
			return new WP_Error(
				'merge_users_save',
				sprintf(
					/* translators: %s: WordPress's reason. */
					__( 'Everything else moved across, but the kept account could not be saved: %s Nothing has been deleted, so it is safe to try again once that is sorted.', 'blueworx-labs-wordpress' ),
					wp_strip_all_tags( $updated->get_error_message() )
				),
				array( 'started' => true )
			);
		}
	}

	// The spare's own record of earlier merges comes too, so the history of
	// who was folded into whom survives however many merges it took.
	foreach ( get_user_meta( $spare->ID, 'blueworx_merge_log', false ) as $earlier ) {
		add_user_meta( $kept->ID, 'blueworx_merge_log', wp_slash( $earlier ) );
	}

	add_user_meta(
		$kept->ID,
		'blueworx_merge_log',
		wp_slash(
			array(
				'time'        => time(),
				'actor'       => (int) $actor_id,
				'kept_email'  => $kept->user_email,
				'spare_id'    => (int) $spare->ID,
				'spare_login' => $spare->user_login,
				'spare_email' => $spare->user_email,
				'email_from'  => 'spare' === $email_from ? 'spare' : 'kept',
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
