<?php
/**
 * Combining LearnDash progress when two accounts are merged.
 *
 * Run with: php tests/php/merge-users-test.php
 *
 * @package BlueWorxLabs
 */

// The shared WordPress stand-ins, then the engine under test.
require __DIR__ . '/stubs.php';
require dirname( __DIR__, 2 ) . '/includes/merge-users/merge.php';

/**
 * One course's progress record, the shape LearnDash stores.
 *
 * @param int $completed Steps done.
 * @param int $total     Steps in the course.
 * @return array Progress.
 */
function progress( $completed, $total ) {
	return array(
		'lessons'   => array(),
		'topics'    => array(),
		'completed' => $completed,
		'total'     => $total,
	);
}

echo "Course progress\n";

$merged = blueworx_merge_users_course_progress( array( 1 => progress( 1, 4 ) ), array( 2 => progress( 1, 2 ) ) );
check( 'a course only the spare had is added', array_keys( $merged ), array( 1, 2 ) );

$merged = blueworx_merge_users_course_progress( array( 1 => progress( 1, 4 ) ), array( 1 => progress( 3, 4 ) ) );
check( 'the spare wins where it was further along', $merged[1]['completed'], 3 );

$merged = blueworx_merge_users_course_progress( array( 1 => progress( 3, 4 ) ), array( 1 => progress( 1, 4 ) ) );
check( 'the kept account wins where it was further along', $merged[1]['completed'], 3 );

$merged = blueworx_merge_users_course_progress( array( 1 => progress( 3, 5 ) ), array( 1 => progress( 2, 2 ) ) );
check( 'a finished course beats an unfinished one with more steps done', $merged[1]['completed'], 2 );

$kept           = progress( 2, 4 );
$kept['marker'] = 'kept';
$merged         = blueworx_merge_users_course_progress( array( 1 => $kept ), array( 1 => progress( 2, 4 ) ) );
check( 'the kept account wins a tie', $merged[1]['marker'] ?? null, 'kept' );

check( 'nothing on either side is nothing', blueworx_merge_users_course_progress( array(), array() ), array() );
check( 'a stored non-array is treated as nothing', array_keys( blueworx_merge_users_course_progress( '', array( 5 => progress( 1, 1 ) ) ) ), array( 5 ) );

echo "\nQuiz attempts\n";

$quizzes = blueworx_merge_users_quizzes(
	array(
		array(
			'quiz' => 7,
			'time' => 100,
		),
	),
	array(
		array(
			'quiz' => 7,
			'time' => 100,
		),
		array(
			'quiz' => 8,
			'time' => 200,
		),
	)
);
check(
	'the kept attempts come first, then the spare\'s, without repeats',
	$quizzes,
	array(
		array(
			'quiz' => 7,
			'time' => 100,
		),
		array(
			'quiz' => 8,
			'time' => 200,
		),
	)
);

echo "\nSureCart before WordPress\n";

/**
 * Account meta, read by the engine's SureCart lookups.
 *
 * @param int    $id     User ID.
 * @param string $key    Meta key.
 * @param bool   $single Whether one value is wanted.
 * @return mixed
 */
function get_user_meta( $id, $key, $single = false ) {
	$value = $GLOBALS['user_meta'][ $id ][ $key ] ?? '';
	return $single ? $value : ( '' === $value ? array() : array( $value ) );
}

/**
 * Sets up a SureCart stand-in through the engine's own filters.
 *
 * @param array $emails    Customer ID => the address SureCart holds.
 * @param array $purchases Customer IDs that have bought.
 * @param array $refuse    Customer ID => an address SureCart will not take.
 * @param bool  $buy       Customer ID that buys as soon as SureCart takes an update, or ''.
 * @return void
 */
function surecart( $emails, $purchases = array(), $refuse = array(), $buy = '' ) {
	$GLOBALS['sc']       = compact( 'emails', 'purchases', 'refuse', 'buy' );
	$GLOBALS['sc_calls'] = 0;
	$GLOBALS['filters']  = array(
		'blueworx_merge_users_surecart_email'         => static function ( $none, $id ) {
			++$GLOBALS['sc_calls'];
			return $GLOBALS['sc']['emails'][ $id ] ?? new WP_Error( 'down', 'down' );
		},
		'blueworx_merge_users_surecart_set_email'     => static function ( $none, $id, $mode, $email ) {
			if ( ( $GLOBALS['sc']['refuse'][ $id ] ?? null ) === $email ) {
				return new WP_Error( 'refused', 'refused' );
			}
			$GLOBALS['sc']['emails'][ $id ] = $email;
			if ( $GLOBALS['sc']['buy'] ) {
				$GLOBALS['sc']['purchases'][] = $GLOBALS['sc']['buy'];
			}
			return true;
		},
		'blueworx_merge_users_surecart_has_purchases' => static function ( $none, $id ) {
			return in_array( $id, $GLOBALS['sc']['purchases'], true );
		},
	);
}

$kept_user  = (object) array(
	'ID'         => 1,
	'user_email' => 'kept@example.invalid',
);
$spare_user = (object) array(
	'ID'         => 2,
	'user_email' => 'spare@example.invalid',
);

$GLOBALS['user_meta'] = array( 1 => array( 'sc_customer_ids' => array( 'live' => 'cus_k' ) ) );
$plan                 = array(
	'kept'                 => $kept_user,
	'spare'                => $spare_user,
	'surecart'             => array( 'live' => 'cus_s' ),
	'surecart_left_behind' => array( 'live' => 'cus_k' ),
);

surecart(
	array(
		'cus_k' => 'kept@example.invalid',
		'cus_s' => 'spare@example.invalid',
	)
);
$changes = blueworx_merge_users_surecart_changes( $plan, 'kept@example.invalid' );
check( 'the customer let go gives up the address before the one kept is told it', array_keys( $changes ), array( 'cus_k', 'cus_s' ) );
check( 'each change remembers what SureCart held', $changes['cus_s']['from'], 'spare@example.invalid' );

surecart( array() );
check( 'a merge that changes no customer email never asks SureCart', blueworx_merge_users_surecart_changes( $plan, 'spare@example.invalid' ), array() );
check( '...at all', $GLOBALS['sc_calls'], 0 );

surecart( array( 'cus_k' => 'kept@example.invalid' ) );
check( 'a customer SureCart cannot read stops the merge before anything changes', blueworx_merge_users_surecart_changes( $plan, 'kept@example.invalid' )->get_error_code(), 'merge_users_surecart_unreachable' );

surecart(
	array(
		'cus_k' => 'kept@example.invalid',
		'cus_s' => 'spare@example.invalid',
	)
);
check( 'every change made and checked is ready', blueworx_merge_users_surecart_apply( blueworx_merge_users_surecart_changes( $plan, 'kept@example.invalid' ), $plan['surecart_left_behind'] ), true );
check( 'SureCart has the kept email on the customer kept', $GLOBALS['sc']['emails']['cus_s'], 'kept@example.invalid' );

surecart(
	array(
		'cus_k' => 'kept@example.invalid',
		'cus_s' => 'billing@example.invalid',
	),
	array(),
	array( 'cus_s' => 'kept@example.invalid' )
);
$result = blueworx_merge_users_surecart_apply( blueworx_merge_users_surecart_changes( $plan, 'kept@example.invalid' ), $plan['surecart_left_behind'] );
check( 'a refused update stops the merge', $result->get_error_code(), 'merge_users_surecart_sync' );
check( 'and puts back the change already made', $GLOBALS['sc']['emails']['cus_k'], 'kept@example.invalid' );
check( 'and says nothing has changed', str_ends_with( $result->get_error_message(), 'Nothing has been changed.' ), true );

surecart(
	array(
		'cus_k' => 'kept@example.invalid',
		'cus_s' => 'billing@example.invalid',
	),
	array(),
	array(),
	'cus_k'
);
$result = blueworx_merge_users_surecart_apply( blueworx_merge_users_surecart_changes( $plan, 'kept@example.invalid' ), $plan['surecart_left_behind'] );
check( 'a purchase made while SureCart changes stops the merge', $result->get_error_code(), 'merge_users_surecart_changed' );
check( 'and SureCart gets back what it held, not the account address', $GLOBALS['sc']['emails']['cus_s'], 'billing@example.invalid' );
check( 'for every customer changed', $GLOBALS['sc']['emails']['cus_k'], 'kept@example.invalid' );

surecart(
	array(
		'cus_k' => 'kept@example.invalid',
		'cus_s' => 'spare@example.invalid',
	),
	array(),
	array(
		'cus_s' => 'kept@example.invalid',
		'cus_k' => 'kept@example.invalid',
	)
);
$result = blueworx_merge_users_surecart_undo(
	array(
		'cus_k' => array(
			'mode' => 'live',
			'from' => 'kept@example.invalid',
			'to'   => 'merged-cus_k@merged.invalid',
		),
	),
	new WP_Error( 'merge_users_surecart_sync', 'Stopped.' )
);
check( 'a customer SureCart will not take back is named, with its address', str_contains( $result->get_error_message(), 'cus_k (kept@example.invalid)' ), true );

surecart( array(), array( 'cus_k' ) );
check( 'a customer that bought since is never let go', blueworx_merge_users_surecart_still_empty( array( 'live' => 'cus_k' ) )->get_error_code(), 'merge_users_surecart_changed' );

finish();
