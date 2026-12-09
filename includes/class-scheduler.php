<?php
defined( 'ABSPATH' ) || exit;

/**
 * Timing. Each campaign has a single-run event at its end time, and a five-minute tick re-creates anything
 * lost and notices edits made outside WordPress's save path. If WP-Cron isn't firing at all, requests to the
 * site catch up on overdue restores, and the campaign record shows the scheduled and actual times.
 */
class Promo_Revert_Scheduler {

	const RESTORE_HOOK = 'promo_revert_restore_due';
	const TICK_HOOK    = 'promo_revert_tick';
	const CHECK_HOOK   = 'promo_revert_check_public';
	const CHECK_DELAYS = array( 60, 300, 900 );

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_interval' ) );
		add_action( 'init', array( __CLASS__, 'ensure_tick' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'maybe_catch_up' ) );
		add_action( self::RESTORE_HOOK, array( 'Promo_Revert_Campaigns', 'process_due' ) );
		add_action( self::TICK_HOOK, array( __CLASS__, 'tick' ) );
		add_action( self::CHECK_HOOK, array( __CLASS__, 'check_public' ), 10, 2 );
	}

	public static function add_interval( $schedules ) {
		$schedules['promo_revert_five_minutes'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every five minutes (Promo Revert)', 'promo-revert' ),
		);
		return $schedules;
	}

	public static function ensure_tick() {
		if ( ! wp_next_scheduled( self::TICK_HOOK ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'promo_revert_five_minutes', self::TICK_HOOK );
		}
	}

	public static function on_deactivate() {
		wp_clear_scheduled_hook( self::TICK_HOOK );
	}

	public static function schedule_restore( $id, $at ) {
		self::clear_restore( $id );
		wp_schedule_single_event( (int) $at, self::RESTORE_HOOK, array( (int) $id ) );
	}

	public static function clear_restore( $id ) {
		wp_clear_scheduled_hook( self::RESTORE_HOOK, array( (int) $id ) );
	}

	public static function tick() {
		update_option( 'promo_revert_last_tick', time(), false );
		foreach ( Promo_Revert_Campaigns::query( Promo_Revert_Campaigns::running_statuses() ) as $campaign ) {
			Promo_Revert_Campaigns::sync( $campaign['id'] );
			if ( $campaign['end_at'] <= time() ) {
				Promo_Revert_Campaigns::process_due( $campaign['id'] );
			} elseif ( ! wp_next_scheduled( self::RESTORE_HOOK, array( $campaign['id'] ) ) ) {
				self::schedule_restore( $campaign['id'], $campaign['end_at'] );
			}
		}
		Promo_Revert_Campaigns::refresh_indexes();
		do_action( 'promo_revert_after_tick' );
	}

	/** Runs an overdue restore at the end of any request when cron has fallen behind. At most once a minute. */
	public static function maybe_catch_up() {
		$next = (int) get_option( 'promo_revert_next_due', 0 );
		if ( ! $next || time() < $next + 60 || wp_doing_cron() ) {
			return;
		}
		if ( (int) get_transient( 'promo_revert_catch_up' ) ) {
			return;
		}
		set_transient( 'promo_revert_catch_up', 1, MINUTE_IN_SECONDS );
		add_action( 'shutdown', array( __CLASS__, 'tick' ) );
	}

	/* ------------------------------------------------------------------ *
	 * Is the sale really gone from the public page?
	 * ------------------------------------------------------------------ */

	public static function schedule_public_check( $id ) {
		Promo_Revert_Campaigns::set_meta( $id, 'public_check', 'pending' );
		wp_schedule_single_event( time() + self::CHECK_DELAYS[0], self::CHECK_HOOK, array( (int) $id, 0 ) );
	}

	/**
	 * While a sale runs, the page carries an HTML comment naming the campaign. If the public page still has that
	 * comment after the restore, a page cache or CDN is serving the sale.
	 */
	public static function check_public( $id, $attempt ) {
		$campaign = Promo_Revert_Campaigns::get( $id );
		if ( ! $campaign || Promo_Revert_Campaigns::STATUS_RESTORED !== $campaign['status'] ) {
			return;
		}
		$result = self::fetch_public_state( $campaign );
		if ( 'ok' === $result ) {
			Promo_Revert_Campaigns::set_meta( $id, 'public_check', 'ok' );
			Promo_Revert_Campaigns::log(
				$id,
				$campaign['purged_all']
					? __( 'The public page shows the regular version.', 'promo-revert' )
					: __( 'The page’s main address shows the regular version. Copies cached under links with tracking parameters, such as ?utm_source=, aren’t checked. To clear those too, turn on “Clear the whole page cache when a sale ends” on the Promo Revert dashboard.', 'promo-revert' )
			);
			return;
		}

		$next = (int) $attempt + 1;
		if ( isset( self::CHECK_DELAYS[ $next ] ) ) {
			Promo_Revert_Cache::purge( $campaign['page_id'] );
			wp_schedule_single_event( time() + self::CHECK_DELAYS[ $next ], self::CHECK_HOOK, array( (int) $id, $next ) );
			return;
		}

		if ( 'stale' === $result ) {
			Promo_Revert_Campaigns::set_meta( $id, 'public_check', 'stale' );
			Promo_Revert_Campaigns::log( $id, __( 'The public page still showed the sale after several checks. A page cache or CDN may need clearing.', 'promo-revert' ) );
			Promo_Revert_Notifier::cache_stale( Promo_Revert_Campaigns::get( $id ) );
		} else {
			Promo_Revert_Campaigns::set_meta( $id, 'public_check', 'unknown' );
			Promo_Revert_Campaigns::log( $id, __( 'The public page could not be checked from the server. Open it in a private window to confirm.', 'promo-revert' ) );
		}
	}

	/** @return string ok, stale or unknown */
	public static function fetch_public_state( array $campaign ) {
		$response = wp_remote_get(
			get_permalink( $campaign['page_id'] ),
			array(
				'timeout'     => 15,
				'redirection' => 3,
				'user-agent'  => 'PromoRevert/' . PROMO_REVERT_VERSION . '; ' . home_url(),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return 'unknown';
		}
		return false === strpos( wp_remote_retrieve_body( $response ), Promo_Revert_Watcher::marker( $campaign['id'] ) ) ? 'ok' : 'stale';
	}
}
