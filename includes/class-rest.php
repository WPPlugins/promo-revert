<?php
defined( 'ABSPATH' ) || exit;

/** REST routes used by the editor sidebar. */
class Promo_Revert_REST {

	const NS = 'promo-revert/v1';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		register_rest_route(
			self::NS,
			'/page/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_page_state' ),
				'permission_callback' => array( __CLASS__, 'can_manage_page' ),
			)
		);
		register_rest_route(
			self::NS,
			'/page/(?P<id>\d+)/capture',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'capture' ),
				'permission_callback' => array( __CLASS__, 'can_manage_page' ),
			)
		);

		$actions = array( 'settings', 'start', 'confirm-baseline', 'extend', 'end', 'discard' );
		foreach ( $actions as $action ) {
			register_rest_route(
				self::NS,
				'/campaign/(?P<id>\d+)/' . $action,
				array(
					'methods'             => 'POST',
					'callback'            => function ( WP_REST_Request $request ) use ( $action ) {
						return self::campaign_action( $request, $action );
					},
					'permission_callback' => array( __CLASS__, 'can_manage_campaign' ),
				)
			);
		}
	}

	public static function can_manage_page( WP_REST_Request $request ) {
		return self::user_can_manage_page( (int) $request['id'] );
	}

	public static function can_manage_campaign( WP_REST_Request $request ) {
		$campaign = Promo_Revert_Campaigns::get( (int) $request['id'] );
		return $campaign && self::user_can_manage_page( $campaign['page_id'] );
	}

	public static function user_can_manage_page( $page_id ) {
		return current_user_can( 'publish_pages' ) && current_user_can( 'edit_post', (int) $page_id );
	}

	public static function get_page_state( WP_REST_Request $request ) {
		return rest_ensure_response( self::state( (int) $request['id'] ) );
	}

	public static function capture( WP_REST_Request $request ) {
		$page_id = (int) $request['id'];
		$id      = Promo_Revert_Campaigns::capture( $page_id, get_current_user_id() );
		if ( is_wp_error( $id ) ) {
			$id->add_data( array( 'status' => 400 ) );
			return $id;
		}
		return rest_ensure_response( self::state( $page_id ) );
	}

	private static function campaign_action( WP_REST_Request $request, $action ) {
		$id       = (int) $request['id'];
		$campaign = Promo_Revert_Campaigns::get( $id );
		$result   = true;

		switch ( $action ) {
			case 'settings':
			case 'extend':
				$end = null;
				if ( ! empty( $request['end_local'] ) ) {
					$end = Promo_Revert_Campaigns::parse_local_time( sanitize_text_field( $request['end_local'] ) );
					if ( is_wp_error( $end ) ) {
						$result = $end;
						break;
					}
				}
				$fallback = isset( $request['fallback'] ) ? sanitize_key( $request['fallback'] ) : null;
				$result   = Promo_Revert_Campaigns::update_settings( $id, $end, $fallback );
				break;
			case 'start':
				$result = Promo_Revert_Campaigns::start( $id );
				break;
			case 'confirm-baseline':
				$result = Promo_Revert_Campaigns::confirm_baseline( $id );
				break;
			case 'end':
				$result = Promo_Revert_Campaigns::end_now( $id );
				break;
			case 'discard':
				$result = Promo_Revert_Campaigns::discard( $id );
				break;
		}

		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 400 ) );
			return $result;
		}
		return rest_ensure_response( self::state( $campaign['page_id'] ) );
	}

	/** Everything the sidebar shows for one page. */
	public static function state( $page_id ) {
		$campaign = Promo_Revert_Campaigns::for_page( $page_id );
		$eligible = Promo_Revert_Campaigns::check_page_eligible( $page_id );

		$last = Promo_Revert_Campaigns::last_finished_for_page( $page_id );

		$state = array(
			'pageId'     => (int) $page_id,
			'pageTitle'  => get_the_title( $page_id ),
			'postStatus' => get_post_status( $page_id ),
			'eligibleCode' => is_wp_error( $eligible ) ? $eligible->get_error_code() : null,
			'eligible'   => is_wp_error( $eligible ) ? $eligible->get_error_message() : true,
			'campaign'   => $campaign ? self::campaign_view( $campaign ) : null,
			'last'       => $last ? array(
				'statusLabel' => self::label( $last['status'] ),
				'status'      => $last['status'],
				'restoredAt'  => $last['restored_at'] ? Promo_Revert_Campaigns::format_time( $last['restored_at'] ) : '',
				'scheduledAt' => $last['end_at'] ? Promo_Revert_Campaigns::format_time( $last['end_at'] ) : '',
				'url'         => Promo_Revert_Notifier::review_url( $last ),
			) : null,
			'timezone'   => wp_timezone_string(),
		);
		return apply_filters( 'promo_revert_rest_state', $state, $page_id, $campaign );
	}

	private static function label( $status ) {
		$labels = Promo_Revert_Campaigns::status_labels();
		return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	}

	private static function campaign_view( array $campaign ) {
		$sale = get_post( $campaign['sale_id'] );
		$sale_row = Promo_Revert_Campaigns::read_page( $campaign['sale_id'] );
		$page_row = Promo_Revert_Campaigns::read_page( $campaign['page_id'] );
		$sale_ready = $sale_row && $page_row && $sale_row->elementor === $campaign['elementor'] && '' !== trim( $sale_row->snapshot ) && $sale_row->snapshot !== $page_row->snapshot;
		if ( $sale_ready && $sale_row->elementor ) { $sale_ready = Promo_Revert_Elementor::valid( $sale_row->layout ) && ! empty( json_decode( $sale_row->layout ) ); }
		return array(
			'saleReady'        => (bool) $sale_ready,
			'endValid'         => $campaign['end_at'] > time(),
			'id'              => $campaign['id'],
			'status'          => $campaign['status'],
			'statusLabel'     => self::label( $campaign['status'] ),
			'overdue'         => Promo_Revert_Campaigns::is_overdue( $campaign ),
			'fallback'        => $campaign['fallback'],
			'endLocal'        => $campaign['end_at'] ? wp_date( 'Y-m-d\TH:i', $campaign['end_at'] ) : '',
			'endLabel'        => $campaign['end_at'] ? wp_date( __( 'l, F j \a\t g:i a', 'promo-revert' ), $campaign['end_at'] ) : '',
			'regularSavedAt'  => Promo_Revert_Campaigns::format_time( $campaign['regular_saved_at'] ),
			'saleSavedAt'     => $sale ? Promo_Revert_Campaigns::format_time( get_post_modified_time( 'U', true, $sale ) ) : '',
			'saleEditUrl'     => $campaign['sale_id'] ? Promo_Revert_Elementor::edit_link( $campaign['sale_id'] ) : '',
			'previewUrl'      => Promo_Revert_Watcher::preview_url( $campaign ),
			'recordUrl'       => Promo_Revert_Notifier::review_url( $campaign ),
			'baselineChanged' => in_array( $campaign['status'], Promo_Revert_Campaigns::pre_start_statuses(), true ) && Promo_Revert_Campaigns::baseline_changed( $campaign ),
			'problem'         => $campaign['problem'],
		);
	}
}
