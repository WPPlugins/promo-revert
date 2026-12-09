<?php
defined( 'ABSPATH' ) || exit;

/**
 * Campaign data and state machine. Every write to the target page goes through write_content(), which
 * only succeeds if the page still holds the content that was just checked.
 *
 * Page writes use SQL rather than wp_update_post() for two reasons: the update has to be conditional, and
 * a scheduled restore runs with no logged-in user, so wp_update_post() would run the content through kses
 * and could strip markup that the page's author was allowed to use.
 */
class Promo_Revert_Campaigns {

	const STATUS_DRAFT    = 'draft';
	const STATUS_LIVE     = 'live';
	const STATUS_REVIEW   = 'needs_review';
	const STATUS_RESTORED = 'restored';
	const STATUS_KEPT     = 'kept';

	const FALLBACK_RESTORE = 'restore';
	const FALLBACK_KEEP    = 'keep';

	const META_PREFIX = '_promo_revert_';

	/** Seconds past the end time before a live campaign is reported as overdue. */
	const OVERDUE_GRACE = 120;

	/** True while this plugin writes a page, so the edit watcher ignores its own writes. */
	public static $writing = false;

	/* ------------------------------------------------------------------ *
	 * Reading
	 * ------------------------------------------------------------------ */

	public static function active_statuses() {
		return (array) apply_filters( 'promo_revert_active_statuses', array( self::STATUS_DRAFT, self::STATUS_LIVE, self::STATUS_REVIEW ) );
	}

	/** Statuses in which the sale content is on the live page. */
	public static function running_statuses() {
		return array( self::STATUS_LIVE, self::STATUS_REVIEW );
	}

	public static function status_labels() {
		return (array) apply_filters(
			'promo_revert_status_labels',
			array(
				self::STATUS_DRAFT    => __( 'Being prepared', 'promo-revert' ),
				self::STATUS_LIVE     => __( 'Live', 'promo-revert' ),
				self::STATUS_REVIEW   => __( 'Needs review', 'promo-revert' ),
				self::STATUS_RESTORED => __( 'Restored', 'promo-revert' ),
				self::STATUS_KEPT     => __( 'Restore cancelled', 'promo-revert' ),
			)
		);
	}

	public static function meta( $id, $key, $default_value = '' ) {
		$value = get_post_meta( $id, self::META_PREFIX . $key, true );
		return '' === $value ? $default_value : $value;
	}

	public static function set_meta( $id, $key, $value ) {
		update_post_meta( $id, self::META_PREFIX . $key, wp_slash( $value ) );
	}

	/**
	 * @return array|null Normalized campaign, or null when the ID is not a campaign.
	 */
	public static function get( $id ) {
		$post = get_post( (int) $id );
		if ( ! $post || Promo_Revert_Post_Types::CAMPAIGN !== $post->post_type ) {
			return null;
		}
		$id = (int) $post->ID;
		wp_cache_delete( $id, 'post_meta' );

		return array(
			'id'               => $id,
			'page_id'          => (int) self::meta( $id, 'page_id', 0 ),
			'sale_id'          => (int) self::meta( $id, 'sale_id', 0 ),
			'owner'            => (int) $post->post_author,
			'status'           => (string) self::meta( $id, 'status', self::STATUS_DRAFT ),
			'end_at'           => (int) self::meta( $id, 'end_at', 0 ),
			'fallback'         => (string) self::meta( $id, 'fallback', self::FALLBACK_RESTORE ),
			'elementor'        => (bool) self::meta( $id, 'elementor', false ),
			'regular_content'  => (string) self::meta( $id, 'regular_content' ),
			'regular_hash'     => (string) self::meta( $id, 'regular_hash' ),
			'regular_saved_at' => (int) self::meta( $id, 'regular_saved_at', 0 ),
			'launched_content' => (string) self::meta( $id, 'launched_content' ),
			'approved_content' => (string) self::meta( $id, 'approved_content' ),
			'approved_hash'    => (string) self::meta( $id, 'approved_hash' ),
			'started_at'       => (int) self::meta( $id, 'started_at', 0 ),
			'restored_at'      => (int) self::meta( $id, 'restored_at', 0 ),
			'due_at'           => (int) self::meta( $id, 'due_at', 0 ),
			'edited_at'        => (int) self::meta( $id, 'edited_at', 0 ),
			'edited_by'        => (int) self::meta( $id, 'edited_by', 0 ),
			'deadline_handled' => (bool) self::meta( $id, 'deadline_handled', 0 ),
			'problem'          => (string) self::meta( $id, 'problem' ),
			'public_check'     => (string) self::meta( $id, 'public_check' ),
			'purged_all'       => (bool) self::meta( $id, 'purged_all', 0 ),
			'copies'           => (array) self::meta( $id, 'copies', array() ),
			'log'              => (array) self::meta( $id, 'log', array() ),
		);
	}

	/**
	 * @param string[] $statuses Statuses to include. Empty for all.
	 * @return array[]
	 */
	public static function query( array $statuses = array(), $limit = 100, $search = '', array $options = array() ) {
		$args = array(
			'post_type'        => Promo_Revert_Post_Types::CAMPAIGN,
			'post_status'      => 'private',
			'posts_per_page'   => (int) $limit,
			'orderby'          => 'date',
			'order'            => 'DESC',
			'fields'           => 'ids',
			'no_found_rows'    => true,
			'suppress_filters' => false,
		);
		if ( $statuses ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- small private post type.
			$args['meta_query'] = array(
				array(
					'key'     => self::META_PREFIX . 'status',
					'value'   => $statuses,
					'compare' => 'IN',
				),
			);
		}
		if ( ! empty( $options['owner'] ) ) { $args['author'] = absint( $options['owner'] ); }
		if ( ! empty( $options['page_id'] ) ) {
			$args['meta_query'][] = array( 'key' => self::META_PREFIX . 'page_id', 'value' => absint( $options['page_id'] ) );
		}
		if ( '' !== $search ) {
			// Match current page titles, including renamed pages, before applying the result limit.
			$page_ids = get_posts( array(
				'post_type' => 'page', 'post_status' => 'any', 's' => $search,
				'search_columns' => array( 'post_title' ), 'posts_per_page' => -1,
				'fields' => 'ids', 'no_found_rows' => true, 'suppress_filters' => false,
			) );
			$matches = array();
			if ( $page_ids ) {
				$matches = get_posts( array(
					'post_type' => Promo_Revert_Post_Types::CAMPAIGN, 'post_status' => 'private',
					'posts_per_page' => -1, 'fields' => 'ids', 'no_found_rows' => true,
					'meta_key' => self::META_PREFIX . 'page_id', 'meta_value' => $page_ids, 'meta_compare' => 'IN', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- resolves private campaign-to-page relationships stored in plugin metadata, only during an explicit admin search.
					'orderby' => 'date', 'order' => 'DESC', 'suppress_filters' => false,
				) );
			}
			if ( ctype_digit( ltrim( $search, '#' ) ) ) {
				$match = self::get( (int) ltrim( $search, '#' ) );
				if ( $match ) { $matches[] = $match['id']; }
			}
			$args['post__in'] = $matches ? array_unique( $matches ) : array( 0 );
		}
		$out = array();
		$ids = array();
		if ( ! empty( $options['priority'] ) ) {
			$buckets = array( array( self::STATUS_REVIEW ), array( self::STATUS_LIVE ), array_diff( self::active_statuses(), self::running_statuses() ), array( self::STATUS_RESTORED, self::STATUS_KEPT ) );
			foreach ( $buckets as $bucket ) {
				if ( $limit > 0 && count( $ids ) >= $limit ) { break; }
				$batch = $args;
				$batch['posts_per_page'] = $limit > 0 ? $limit - count( $ids ) : -1;
				$batch['meta_query'][] = array( 'key' => self::META_PREFIX . 'status', 'value' => array_values( $bucket ), 'compare' => 'IN' );
				$ids = array_merge( $ids, get_posts( $batch ) );
			}
		} else { $ids = get_posts( $args ); }
		foreach ( $ids as $id ) {
			$campaign = self::get( $id );
			if ( $campaign ) {
				$out[] = $campaign;
			}
		}
		return $out;
	}

	/** The unfinished campaign on a page, if any. */
	public static function for_page( $page_id ) {
		$ids = get_posts( array(
			'post_type' => Promo_Revert_Post_Types::CAMPAIGN, 'post_status' => 'private',
			'posts_per_page' => 1, 'fields' => 'ids', 'no_found_rows' => true, 'suppress_filters' => false,
			'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- matches the page relationship and unfinished status stored in private campaign metadata; only one campaign ID is returned.
				array( 'key' => self::META_PREFIX . 'page_id', 'value' => (int) $page_id ),
				array( 'key' => self::META_PREFIX . 'status', 'value' => self::active_statuses(), 'compare' => 'IN' ),
			),
		) );
		return $ids ? self::get( $ids[0] ) : null;
	}

	/** The most recent finished campaign on a page, if any. */
	public static function last_finished_for_page( $page_id ) {
		foreach ( self::query( array( self::STATUS_RESTORED, self::STATUS_KEPT ), 50 ) as $campaign ) {
			if ( (int) $page_id === $campaign['page_id'] ) {
				return $campaign;
			}
		}
		return null;
	}

	/** Live and past its end time without having finished. */
	public static function is_overdue( array $campaign ) {
		return self::STATUS_LIVE === $campaign['status']
			&& $campaign['end_at'] > 0
			&& time() > $campaign['end_at'] + self::OVERDUE_GRACE;
	}

	public static function hash_content( $content ) {
		return hash( 'sha256', (string) $content );
	}

	/**
	 * Reads directly from the database so that a stale object cache can't make the check pass.
	 *
	 * @return object|null post_content, post_modified_gmt and post_status
	 */
	public static function read_page( $page_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT post_content, post_modified_gmt, post_status, post_type FROM {$wpdb->posts} WHERE ID = %d", $page_id ) );
		if ( $row ) {
			$row->elementor = Promo_Revert_Elementor::is_layout( $page_id );
			$row->layout    = $row->elementor ? get_post_meta( $page_id, Promo_Revert_Elementor::DATA, true ) : null;
			$row->snapshot  = $row->elementor && is_string( $row->layout ) ? $row->layout : $row->post_content;
		}
		return $row;
	}

	/** @return true|WP_Error */
	public static function check_page_eligible( $page_id ) {
		$post = get_post( (int) $page_id );
		if ( ! $post || 'page' !== $post->post_type ) {
			return new WP_Error( 'promo_revert_not_page', __( 'Promo Revert works with pages.', 'promo-revert' ) );
		}
		if ( 'publish' !== $post->post_status ) {
			return new WP_Error( 'promo_revert_not_published', __( 'Publish this page before starting a campaign.', 'promo-revert' ) );
		}
		if ( Promo_Revert_Elementor::is_layout( $post->ID ) && ( ! did_action( 'elementor/loaded' ) || ! Promo_Revert_Elementor::valid( get_post_meta( $post->ID, Promo_Revert_Elementor::DATA, true ) ) ) ) {
			return new WP_Error( 'promo_revert_builder', __( 'Activate Elementor and save a valid layout before starting a campaign for this page.', 'promo-revert' ) );
		}
		$eligible = apply_filters( 'promo_revert_page_eligible', true, $post );
		if ( is_wp_error( $eligible ) ) {
			return $eligible;
		}
		return true;
	}

	/* ------------------------------------------------------------------ *
	 * Lifecycle
	 * ------------------------------------------------------------------ */

	/**
	 * Save as regular version: snapshots the page and creates a private sale copy to edit.
	 *
	 * @return int|WP_Error Campaign ID.
	 */
	public static function capture( $page_id, $owner_id ) {
		$page_id  = (int) $page_id;
		$eligible = self::check_page_eligible( $page_id );
		if ( is_wp_error( $eligible ) ) {
			return $eligible;
		}
		if ( self::for_page( $page_id ) ) {
			return new WP_Error( 'promo_revert_exists', __( 'This page already has a campaign.', 'promo-revert' ) );
		}

		$row = self::read_page( $page_id );
		if ( ! $row || ( $row->elementor && ! Promo_Revert_Elementor::valid( $row->layout ) ) ) {
			return new WP_Error( 'promo_revert_missing', __( 'The page could not be read.', 'promo-revert' ) );
		}

		$title   = get_the_title( $page_id );
		$sale_id = self::insert_document(
			/* translators: %s: page title */
			sprintf( __( 'Sale version of %s', 'promo-revert' ), $title ),
			$row->snapshot,
			$owner_id,
			'sale',
			$row->elementor
		);
		if ( is_wp_error( $sale_id ) ) {
			return $sale_id;
		}

		$id = wp_insert_post(
			array(
				'post_type'   => Promo_Revert_Post_Types::CAMPAIGN,
				'post_status' => 'private',
				'post_title'  => wp_slash( $title ),
				'post_author' => (int) $owner_id,
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			wp_delete_post( $sale_id, true );
			return $id;
		}

		update_post_meta( $sale_id, self::META_PREFIX . 'campaign_id', $id );
		self::set_meta( $id, 'page_id', $page_id );
		self::set_meta( $id, 'sale_id', $sale_id );
		self::set_meta( $id, 'elementor', $row->elementor );
		self::set_meta( $id, 'status', self::STATUS_DRAFT );
		self::set_meta( $id, 'fallback', self::FALLBACK_RESTORE );
		self::store_regular( $id, $row->snapshot );
		self::log( $id, __( 'Regular version saved.', 'promo-revert' ) );

		self::refresh_indexes();
		do_action( 'promo_revert_captured', $id );
		return (int) $id;
	}

	private static function store_regular( $id, $content ) {
		self::set_meta( $id, 'regular_content', $content );
		self::set_meta( $id, 'regular_hash', self::hash_content( $content ) );
		self::set_meta( $id, 'regular_saved_at', time() );
	}

	/** Has the live page changed since the regular version was saved? */
	public static function baseline_changed( array $campaign ) {
		$row = self::read_page( $campaign['page_id'] );
		return $row && ( $row->elementor !== $campaign['elementor'] || self::hash_content( $row->snapshot ) !== $campaign['regular_hash'] );
	}

	/** Use the page as it is now as the version that comes back. */
	public static function confirm_baseline( $id ) {
		$campaign = self::get( $id );
		if ( ! $campaign || ! in_array( $campaign['status'], self::pre_start_statuses(), true ) ) {
			return new WP_Error( 'promo_revert_state', __( 'The regular version can only be changed before the sale starts.', 'promo-revert' ) );
		}
		$row = self::read_page( $campaign['page_id'] );
		if ( ! $row || $row->elementor !== $campaign['elementor'] || ( $row->elementor && ! Promo_Revert_Elementor::valid( $row->layout ) ) ) {
			return new WP_Error( 'promo_revert_missing', __( 'The page could not be read.', 'promo-revert' ) );
		}
		self::store_regular( $id, $row->snapshot );
		self::log( $id, __( 'Regular version updated to match the current page.', 'promo-revert' ) );
		return true;
	}

	public static function pre_start_statuses() {
		return (array) apply_filters( 'promo_revert_startable_statuses', array( self::STATUS_DRAFT ) );
	}

	/**
	 * Parses a datetime-local value in the site's time zone.
	 *
	 * @return int|WP_Error Unix timestamp.
	 */
	public static function parse_local_time( $value ) {
		try {
			$date = new DateTimeImmutable( (string) $value, wp_timezone() );
		} catch ( Exception $e ) {
			return new WP_Error( 'promo_revert_time', __( 'That date and time could not be read.', 'promo-revert' ) );
		}
		return $date->getTimestamp();
	}

	/** Updates end time and fallback. Either may be null to leave it alone. */
	public static function update_settings( $id, $end_at = null, $fallback = null ) {
		$campaign = self::get( $id );
		if ( ! $campaign || ! in_array( $campaign['status'], self::active_statuses(), true ) ) {
			return new WP_Error( 'promo_revert_state', __( 'This campaign has finished.', 'promo-revert' ) );
		}
		if ( null !== $fallback ) {
			if ( ! in_array( $fallback, array( self::FALLBACK_RESTORE, self::FALLBACK_KEEP ), true ) ) {
				return new WP_Error( 'promo_revert_fallback', __( 'Unknown fallback.', 'promo-revert' ) );
			}
			self::set_meta( $id, 'fallback', $fallback );
		}
		if ( null !== $end_at ) {
			$end_at = (int) $end_at;
			if ( $end_at <= time() ) {
				return new WP_Error( 'promo_revert_past', __( 'Choose an end time in the future.', 'promo-revert' ) );
			}
			self::set_meta( $id, 'end_at', $end_at );
			if ( in_array( $campaign['status'], self::running_statuses(), true ) ) {
				self::set_meta( $id, 'deadline_handled', 0 );
				Promo_Revert_Scheduler::schedule_restore( $id, $end_at );
				self::log(
					$id,
					sprintf(
						/* translators: %s: date and time */
						__( 'End time changed to %s.', 'promo-revert' ),
						self::format_time( $end_at )
					)
				);
				self::refresh_indexes();
				do_action( 'promo_revert_extended', $id, $end_at );
			}
		}
		return true;
	}

	/** @return true|WP_Error Whether start() would be allowed right now. */
	public static function can_start( $id ) {
		$campaign = self::get( $id );
		if ( ! $campaign || ! in_array( $campaign['status'], self::pre_start_statuses(), true ) ) {
			return new WP_Error( 'promo_revert_state', __( 'This campaign can’t be started from its current state.', 'promo-revert' ) );
		}
		$eligible = self::check_page_eligible( $campaign['page_id'] );
		if ( is_wp_error( $eligible ) ) {
			return $eligible;
		}
		if ( $campaign['end_at'] <= time() ) {
			return new WP_Error( 'promo_revert_past', __( 'Choose an end time in the future.', 'promo-revert' ) );
		}
		$row = self::read_page( $campaign['page_id'] );
		if ( ! $row || $row->elementor !== $campaign['elementor'] || self::hash_content( $row->snapshot ) !== $campaign['regular_hash'] ) {
			return new WP_Error( 'promo_revert_baseline', __( 'The page changed after the regular version was saved. Confirm which version should come back.', 'promo-revert' ) );
		}
		$sale = self::read_page( $campaign['sale_id'] );
		if ( ! $sale || $sale->elementor !== $campaign['elementor'] || ( $sale->elementor && ( ! Promo_Revert_Elementor::valid( $sale->layout ) || empty( json_decode( $sale->layout ) ) ) ) || '' === trim( $sale->snapshot ) ) {
			return new WP_Error( 'promo_revert_empty', __( 'The sale version is empty or missing.', 'promo-revert' ) );
		}
		if ( $sale->snapshot === $row->snapshot ) {
			return new WP_Error( 'promo_revert_same', __( 'The sale version is the same as the regular page. Edit it first.', 'promo-revert' ) );
		}
		return true;
	}

	/** Start now: puts the sale content on the page and schedules the restore. */
	public static function start( $id ) {
		// Serialize starts so two simultaneous requests cannot start the same campaign twice.
		if ( ! self::lock( 0 ) ) {
			return new WP_Error( 'promo_revert_busy', __( 'Another campaign is starting. Try again in a moment.', 'promo-revert' ) );
		}
		try {
			return self::start_locked( $id );
		} finally {
			self::unlock( 0 );
		}
	}

	private static function start_locked( $id ) {
		$can = self::can_start( $id );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		if ( ! self::lock( $id ) ) {
			return new WP_Error( 'promo_revert_busy', __( 'This campaign is being updated. Try again in a moment.', 'promo-revert' ) );
		}
		$campaign = self::get( $id );
		if ( ! $campaign || ! in_array( $campaign['status'], self::pre_start_statuses(), true ) || $campaign['end_at'] <= time() ) {
			self::unlock( $id );
			return new WP_Error( 'promo_revert_state', __( 'This campaign can’t be started from its current state.', 'promo-revert' ) );
		}
		$row      = self::read_page( $campaign['page_id'] );
		$sale     = self::read_page( $campaign['sale_id'] );

		if ( ! $row || ! $sale || $sale->elementor !== $campaign['elementor'] ||
			self::hash_content( $row->snapshot ) !== $campaign['regular_hash'] ||
			! self::write_content( $campaign['page_id'], $row, $sale->snapshot, $campaign['elementor'] ) ) {
			self::unlock( $id );
			return new WP_Error( 'promo_revert_conflict', __( 'The page was saved at the same moment, so nothing was changed. Try again.', 'promo-revert' ) );
		}

		self::set_meta( $id, 'launched_content', $sale->snapshot );
		self::set_meta( $id, 'approved_content', $sale->snapshot );
		self::set_meta( $id, 'approved_hash', self::hash_content( $sale->snapshot ) );
		self::set_meta( $id, 'started_at', time() );
		self::set_meta( $id, 'due_at', $campaign['end_at'] );
		self::set_meta( $id, 'status', self::STATUS_LIVE );
		self::set_meta( $id, 'problem', '' );
		self::log( $id, __( 'Sale went live.', 'promo-revert' ) );

		Promo_Revert_Scheduler::schedule_restore( $id, $campaign['end_at'] );
		self::refresh_indexes();
		self::unlock( $id );

		Promo_Revert_Cache::purge( $campaign['page_id'] );
		do_action( 'promo_revert_started', $id );
		return true;
	}

	/** Discards a campaign that hasn't started, including its sale copy. */
	public static function discard( $id ) {
		$campaign = self::get( $id );
		if ( ! $campaign || ! in_array( $campaign['status'], self::pre_start_statuses(), true ) ) {
			return new WP_Error( 'promo_revert_state', __( 'Only a campaign that hasn’t started can be discarded.', 'promo-revert' ) );
		}
		do_action( 'promo_revert_discarding', $id );
		wp_delete_post( $campaign['sale_id'], true );
		wp_delete_post( $id, true );
		self::refresh_indexes();
		return true;
	}

	/** Delete finished campaign data and its owned documents, without writing to the page. */
	public static function delete_record( $id ) {
		$campaign = self::get( $id );
		if ( ! $campaign || ! in_array( $campaign['status'], array( self::STATUS_RESTORED, self::STATUS_KEPT ), true ) ) {
			return new WP_Error( 'promo_revert_state', __( 'Only finished campaigns can be deleted. End or discard an active campaign first.', 'promo-revert' ) );
		}
		if ( ! current_user_can( 'delete_post', $id ) ) {
			return new WP_Error( 'promo_revert_permission', __( 'You can’t delete this campaign.', 'promo-revert' ) );
		}
		$documents = array();
		foreach ( array_unique( array_merge( array( $campaign['sale_id'] ), $campaign['copies'] ) ) as $document_id ) {
			$document_id = (int) $document_id;
			// A corrupted or outdated reference must never delete a page or another campaign's copy.
			if ( $document_id === $campaign['page_id'] || Promo_Revert_Post_Types::SALE !== get_post_type( $document_id ) || (int) self::meta( $document_id, 'campaign_id', 0 ) !== (int) $id ) {
				continue;
			}
			if ( ! current_user_can( 'delete_post', $document_id ) ) {
				return new WP_Error( 'promo_revert_permission', __( 'You can’t delete one of this campaign’s saved versions.', 'promo-revert' ) );
			}
			$documents[] = $document_id;
		}
		foreach ( $documents as $document_id ) {
			if ( ! wp_delete_post( $document_id, true ) ) {
				return new WP_Error( 'promo_revert_delete', __( 'A saved version could not be deleted. The campaign record was kept. Try again.', 'promo-revert' ) );
			}
		}
		if ( ! wp_delete_post( $id, true ) ) {
			return new WP_Error( 'promo_revert_delete', __( 'The campaign record could not be deleted. Try again.', 'promo-revert' ) );
		}
		Promo_Revert_Scheduler::clear_restore( $id );
		foreach ( array_keys( Promo_Revert_Scheduler::CHECK_DELAYS ) as $attempt ) {
			wp_clear_scheduled_hook( Promo_Revert_Scheduler::CHECK_HOOK, array( (int) $id, $attempt ) );
		}
		self::refresh_indexes();
		do_action( 'promo_revert_campaign_deleted', (int) $id, $campaign );
		return true;
	}

	/**
	 * Compares the live page with the approved sale content and updates the campaign's state.
	 * Called on every page save and every scheduler tick, so edits made outside WordPress's normal save path
	 * are still noticed.
	 */
	public static function sync( $id, $editor_id = 0 ) {
		$campaign = self::get( $id );
		if ( ! $campaign || ! in_array( $campaign['status'], self::running_statuses(), true ) ) {
			return;
		}
		$row = self::read_page( $campaign['page_id'] );
		if ( ! $row ) {
			return;
		}
		$matches = $row->elementor === $campaign['elementor'] && self::hash_content( $row->snapshot ) === $campaign['approved_hash'];

		if ( self::STATUS_LIVE === $campaign['status'] && ! $matches ) {
			self::set_meta( $id, 'status', self::STATUS_REVIEW );
			self::set_meta( $id, 'edited_at', time() );
			self::set_meta( $id, 'edited_by', (int) $editor_id );
			$name = $editor_id ? get_the_author_meta( 'display_name', $editor_id ) : '';
			self::log(
				$id,
				$name
					/* translators: %s: person's name */
					? sprintf( __( '%s edited the live page.', 'promo-revert' ), $name )
					: __( 'The live page was edited.', 'promo-revert' )
			);
			Promo_Revert_Notifier::needs_review( self::get( $id ) );
			self::refresh_indexes();
		} elseif ( self::STATUS_REVIEW === $campaign['status'] && $matches && '' === $campaign['problem'] ) {
			self::set_meta( $id, 'status', self::STATUS_LIVE );
			self::log( $id, __( 'The edit was undone, so no review is needed.', 'promo-revert' ) );
			self::refresh_indexes();
		} elseif ( self::STATUS_REVIEW === $campaign['status'] && ! $matches ) {
			self::set_meta( $id, 'edited_at', time() );
		}
	}

	/**
	 * Runs when the end time arrives. Safe to call repeatedly or concurrently: a lock admits one run, and
	 * a finished campaign does nothing.
	 */
	public static function process_due( $id ) {
		$campaign = self::get( $id );
		if ( ! $campaign || ! in_array( $campaign['status'], self::running_statuses(), true ) || $campaign['end_at'] > time() ) {
			return;
		}
		// Already reported and waiting for a person. Running again would only repeat the alert.
		if ( $campaign['deadline_handled'] ) {
			return;
		}
		if ( ! self::lock( $id ) ) {
			return;
		}
		self::sync( $id );
		$campaign = self::get( $id );
		self::run_deadline( $campaign );
		self::unlock( $id );
		self::refresh_indexes();
	}

	private static function run_deadline( array $campaign ) {
		$id = $campaign['id'];
		if ( ! in_array( $campaign['status'], self::running_statuses(), true ) ) {
			return;
		}

		$blocked = apply_filters( 'promo_revert_can_restore', true, $campaign );
		if ( true !== $blocked ) {
			if ( ! $campaign['deadline_handled'] ) {
				self::set_meta( $id, 'deadline_handled', 1 );
				$message = is_string( $blocked ) ? $blocked : __( 'The restore was paused.', 'promo-revert' );
				self::log( $id, $message );
			}
			return;
		}

		// Two attempts: a save can land between the read and the conditional write.
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$row = self::read_page( $campaign['page_id'] );
			if ( ! $row || 'publish' !== $row->post_status ) {
				self::flag_problem( $id, __( 'The end time passed, but the page is missing or no longer published, so nothing was restored.', 'promo-revert' ) );
				return;
			}

			if ( self::hash_content( $row->snapshot ) === $campaign['approved_hash'] ) {
				if ( self::apply_restore( $campaign, $row, false ) ) {
					return;
				}
				continue;
			}

			if ( self::FALLBACK_KEEP === $campaign['fallback'] ) {
				if ( self::STATUS_REVIEW !== $campaign['status'] ) {
					self::set_meta( $id, 'status', self::STATUS_REVIEW );
				}
				if ( ! $campaign['deadline_handled'] ) {
					self::set_meta( $id, 'deadline_handled', 1 );
					self::log( $id, __( 'The end time passed with an unreviewed edit. The current page stays live until someone decides.', 'promo-revert' ) );
					Promo_Revert_Notifier::deadline_unresolved( self::get( $id ) );
				}
				return;
			}

			if ( self::apply_restore( $campaign, $row, true ) ) {
				return;
			}
		}

		self::flag_problem( $id, __( 'The page kept changing while the restore ran, so nothing was restored.', 'promo-revert' ) );
	}

	/**
	 * Restores the regular version.
	 *
	 * @param bool $save_copy Save the current page first. If the copy can't be saved, the page is left alone.
	 * @return bool False when the page changed after it was read.
	 */
	private static function apply_restore( array $campaign, $row, $save_copy ) {
		$id      = $campaign['id'];
		$copy_id = 0;
		if ( $row->elementor !== $campaign['elementor'] ) {
			self::flag_problem( $id, __( 'The page changed editors. Restore its original editor before retrying the campaign restore.', 'promo-revert' ) );
			return true;
		}

		if ( $save_copy ) {
			$copy_id = self::save_copy( $campaign, $row->snapshot );
			if ( is_wp_error( $copy_id ) ) {
				self::flag_problem( $id, __( 'A copy of the current page could not be saved, so nothing was restored.', 'promo-revert' ) );
				return true;
			}
		}

		if ( ! self::write_content( $campaign['page_id'], $row, $campaign['regular_content'], $campaign['elementor'] ) ) {
			if ( $copy_id ) {
				wp_delete_post( $copy_id, true );
			}
			return false;
		}

		if ( $copy_id ) {
			$copies   = $campaign['copies'];
			$copies[] = $copy_id;
			self::set_meta( $id, 'copies', $copies );
		}
		self::set_meta( $id, 'status', self::STATUS_RESTORED );
		self::set_meta( $id, 'restored_at', time() );
		self::set_meta( $id, 'problem', '' );
		self::log(
			$id,
			$copy_id
				? __( 'Regular version restored. A copy of the edited page was saved.', 'promo-revert' )
				: __( 'Regular version restored.', 'promo-revert' )
		);

		Promo_Revert_Scheduler::clear_restore( $id );
		self::refresh_indexes();
		Promo_Revert_Cache::purge( $campaign['page_id'] );
		Promo_Revert_Scheduler::schedule_public_check( $id );
		Promo_Revert_Notifier::restored( self::get( $id ) );
		do_action( 'promo_revert_restored', $id );
		return true;
	}

	/** Ends a live campaign now. Fails when there's an edit nobody has reviewed. */
	public static function end_now( $id ) {
		$campaign = self::get( $id );
		if ( ! $campaign || ! in_array( $campaign['status'], self::running_statuses(), true ) ) {
			return new WP_Error( 'promo_revert_state', __( 'This campaign isn’t live.', 'promo-revert' ) );
		}
		self::sync( $id );
		$campaign = self::get( $id );
		if ( self::STATUS_REVIEW === $campaign['status'] ) {
			return new WP_Error( 'promo_revert_review', __( 'The page was edited. Review the change before ending the sale.', 'promo-revert' ) );
		}
		if ( ! self::lock( $id ) ) {
			return new WP_Error( 'promo_revert_busy', __( 'This campaign is being updated. Try again in a moment.', 'promo-revert' ) );
		}
		$row  = self::read_page( $campaign['page_id'] );
		$done = $row && $row->elementor === $campaign['elementor'] && self::hash_content( $row->snapshot ) === $campaign['approved_hash'] && self::apply_restore( $campaign, $row, false );
		self::unlock( $id );
		return $done ? true : new WP_Error( 'promo_revert_conflict', __( 'The page was saved at the same moment, so nothing was changed. Try again.', 'promo-revert' ) );
	}

	/* ------------------------------------------------------------------ *
	 * Review decisions
	 * ------------------------------------------------------------------ */

	/** Accept the current page as the sale version and keep the restore time. */
	public static function review_approve( $id ) {
		$campaign = self::get( $id );
		if ( ! $campaign || self::STATUS_REVIEW !== $campaign['status'] ) {
			return new WP_Error( 'promo_revert_state', __( 'This campaign isn’t waiting for a review.', 'promo-revert' ) );
		}
		$row = self::read_page( $campaign['page_id'] );
		if ( ! $row || 'publish' !== $row->post_status ) {
			return new WP_Error( 'promo_revert_missing', __( 'The page is missing or no longer published.', 'promo-revert' ) );
		}
		if ( $row->elementor !== $campaign['elementor'] || ( $row->elementor && ! Promo_Revert_Elementor::valid( $row->layout ) ) ) {
			return new WP_Error( 'promo_revert_builder', __( 'The page changed editors or its Elementor layout is invalid.', 'promo-revert' ) );
		}
		self::set_meta( $id, 'approved_content', $row->snapshot );
		self::set_meta( $id, 'approved_hash', self::hash_content( $row->snapshot ) );
		self::set_meta( $id, 'status', self::STATUS_LIVE );
		self::set_meta( $id, 'problem', '' );
		self::set_meta( $id, 'deadline_handled', 0 );
		self::log( $id, self::actor_note( __( 'approved the current sale version.', 'promo-revert' ) ) );
		self::refresh_indexes();

		self::process_due( $id );
		do_action( 'promo_revert_review_resolved', $id, 'approve' );
		return true;
	}

	/** Save a copy of the current page, then restore. */
	public static function review_restore_now( $id ) {
		$campaign = self::get( $id );
		if ( ! $campaign || self::STATUS_REVIEW !== $campaign['status'] ) {
			return new WP_Error( 'promo_revert_state', __( 'This campaign isn’t waiting for a review.', 'promo-revert' ) );
		}
		if ( ! self::lock( $id ) ) {
			return new WP_Error( 'promo_revert_busy', __( 'This campaign is being updated. Try again in a moment.', 'promo-revert' ) );
		}
		$done = false;
		for ( $attempt = 0; $attempt < 2 && ! $done; $attempt++ ) {
			$row = self::read_page( $campaign['page_id'] );
			if ( ! $row || 'publish' !== $row->post_status ) {
				self::unlock( $id );
				return new WP_Error( 'promo_revert_missing', __( 'The page is missing or no longer published.', 'promo-revert' ) );
			}
			$done = self::apply_restore( $campaign, $row, true );
		}
		self::unlock( $id );
		if ( ! $done ) {
			return new WP_Error( 'promo_revert_conflict', __( 'The page kept changing, so nothing was restored. Try again.', 'promo-revert' ) );
		}
		$campaign = self::get( $id );
		if ( self::STATUS_RESTORED !== $campaign['status'] ) {
			return new WP_Error( 'promo_revert_copy', $campaign['problem'] );
		}
		do_action( 'promo_revert_review_resolved', $id, 'restore' );
		return true;
	}

	/** Keep the current page and cancel the automatic restore. */
	public static function review_keep( $id ) {
		$campaign = self::get( $id );
		if ( ! $campaign || self::STATUS_REVIEW !== $campaign['status'] ) {
			return new WP_Error( 'promo_revert_state', __( 'This campaign isn’t waiting for a review.', 'promo-revert' ) );
		}
		self::set_meta( $id, 'status', self::STATUS_KEPT );
		self::set_meta( $id, 'problem', '' );
		self::log( $id, self::actor_note( __( 'kept the current page and cancelled the restore.', 'promo-revert' ) ) );
		Promo_Revert_Scheduler::clear_restore( $id );
		self::refresh_indexes();
		do_action( 'promo_revert_review_resolved', $id, 'keep' );
		return true;
	}

	/* ------------------------------------------------------------------ *
	 * Helpers
	 * ------------------------------------------------------------------ */

	public static function flag_problem( $id, $message ) {
		$campaign = self::get( $id );
		if ( ! $campaign ) {
			return;
		}
		self::set_meta( $id, 'problem', $message );
		self::set_meta( $id, 'deadline_handled', 1 );
		if ( in_array( $campaign['status'], self::running_statuses(), true ) ) {
			self::set_meta( $id, 'status', self::STATUS_REVIEW );
		}
		self::log( $id, $message );
		Promo_Revert_Notifier::problem( self::get( $id ), $message );
		self::refresh_indexes();
	}

	/**
	 * Conditional write: updates the page only if it still holds what was just read.
	 *
	 * @param object $expected Row from read_page().
	 * @return bool
	 */
	private static function write_content( $page_id, $expected, $new_content, $elementor ) {
		if ( ! $expected || 'publish' !== $expected->post_status || $expected->elementor !== $elementor ) {
			return false;
		}
		if ( $elementor ) {
			return $expected->snapshot === $new_content || Promo_Revert_Elementor::replace( $page_id, $expected, $new_content );
		}
		global $wpdb;

		if ( $expected->post_content === $new_content ) {
			return true;
		}

		clean_post_cache( $page_id );
		$before = get_post( $page_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->posts} AS page SET post_content = %s, post_modified = %s, post_modified_gmt = %s
				 WHERE ID = %d AND post_status = 'publish' AND post_modified_gmt = %s AND BINARY post_content = BINARY %s
				   AND NOT EXISTS (
					SELECT 1 FROM {$wpdb->postmeta} AS mode
					WHERE mode.post_id = page.ID AND mode.meta_key = %s AND mode.meta_value = 'builder'
				   )",
				$new_content,
				current_time( 'mysql' ),
				current_time( 'mysql', true ),
				$page_id,
				$expected->post_modified_gmt,
				$expected->post_content,
				Promo_Revert_Elementor::MODE
			)
		);
		if ( 1 !== (int) $rows ) {
			return false;
		}

		clean_post_cache( $page_id );
		$after = get_post( $page_id );

		// Caches, search indexes and revisions listen to these. A failure in someone else's handler must not
		// stop the campaign from recording that the write happened.
		self::$writing = true;
		try {
			do_action( 'post_updated', $page_id, $after, $before ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook replayed after the conditional page write for cache, revision and index integrations.
			do_action( "save_post_{$after->post_type}", $page_id, $after, true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core post-type save hook; its name must match core for existing integrations.
			do_action( 'save_post', $page_id, $after, true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core save hook; its name must match core for existing integrations.
			wp_after_insert_post( $after, true, $before );
		} catch ( Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'Promo Revert: a save_post handler failed: ' . $e->getMessage() );
		}
		self::$writing = false;
		return true;
	}

	/** Creates a sale or copy document without kses, because the content is already on this site. */
	public static function insert_document( $title, $content, $author, $kind, $elementor = false ) {
		$had_kses = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $had_kses ) {
			kses_remove_filters();
		}
		$id = wp_insert_post(
			array(
				'post_type'    => Promo_Revert_Post_Types::SALE,
				'post_status'  => 'private',
				'post_title'   => wp_slash( $title ),
				'post_content' => $elementor ? '<!-- Created With Elementor -->' : wp_slash( $content ),
				'post_author'  => (int) $author,
			),
			true
		);
		if ( $had_kses ) {
			kses_init_filters();
		}
		if ( ! is_wp_error( $id ) ) {
			update_post_meta( $id, self::META_PREFIX . 'kind', $kind );
			if ( $elementor && ( ! add_post_meta( $id, Promo_Revert_Elementor::MODE, 'builder', true ) || ! add_post_meta( $id, Promo_Revert_Elementor::DATA, wp_slash( $content ), true ) ) ) {
				wp_delete_post( $id, true );
				return new WP_Error( 'promo_revert_elementor_copy', __( 'The Elementor layout could not be copied.', 'promo-revert' ) );
			}
		}
		return $id;
	}

	/** Replaces the sale document's content, used by presets. */
	public static function set_sale_content( $id, $content ) {
		$campaign = self::get( $id );
		if ( ! $campaign || $campaign['elementor'] ) {
			return;
		}
		$had_kses = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $had_kses ) {
			kses_remove_filters();
		}
		wp_update_post(
			array(
				'ID'           => $campaign['sale_id'],
				'post_content' => wp_slash( $content ),
			)
		);
		if ( $had_kses ) {
			kses_init_filters();
		}
	}

	private static function save_copy( array $campaign, $content ) {
		$id = self::insert_document(
			sprintf(
				/* translators: 1: page title, 2: date and time */
				__( 'Saved copy of %1$s, %2$s', 'promo-revert' ),
				get_the_title( $campaign['page_id'] ),
				self::format_time( time() )
			),
			$content,
			$campaign['owner'],
			'copy',
			$campaign['elementor']
		);
		if ( ! is_wp_error( $id ) ) {
			update_post_meta( $id, self::META_PREFIX . 'campaign_id', $campaign['id'] );
		}
		return $id;
	}

	public static function log( $id, $message ) {
		$log   = (array) self::meta( $id, 'log', array() );
		$log[] = array(
			'at'      => time(),
			'message' => (string) $message,
		);
		self::set_meta( $id, 'log', array_slice( $log, -100 ) );
	}

	private static function actor_note( $action ) {
		$user = wp_get_current_user();
		$name = $user && $user->exists() ? $user->display_name : __( 'Someone', 'promo-revert' );
		return $name . ' ' . $action;
	}

	public static function format_time( $timestamp ) {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $timestamp );
	}

	/** Atomic: only one request can hold a campaign's lock. A lock older than five minutes is abandoned. */
	public static function lock( $id ) {
		global $wpdb;
		$name = 'promo_revert_lock_' . (int) $id;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( null !== $held && (int) $held < time() - 300 ) {
			$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
		}
		$rows = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) time() ) );
		// phpcs:enable
		return 1 === (int) $rows;
	}

	public static function unlock( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $wpdb->options, array( 'option_name' => 'promo_revert_lock_' . (int) $id ) );
	}

	/**
	 * Two autoloaded options that let front-end and save hooks skip all campaign work on ordinary requests:
	 * which pages are running a sale, and when the next deadline is.
	 */
	public static function refresh_indexes() {
		$pages = array();
		$next  = 0;
		foreach ( self::query( self::running_statuses() ) as $campaign ) {
			$pages[ $campaign['page_id'] ] = $campaign['id'];
			if ( ! $campaign['deadline_handled'] && ( ! $next || $campaign['end_at'] < $next ) ) {
				$next = $campaign['end_at'];
			}
		}
		update_option( 'promo_revert_running_pages', $pages, true );
		update_option( 'promo_revert_next_due', $next, true );
	}
}
