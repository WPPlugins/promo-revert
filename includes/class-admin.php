<?php
defined( 'ABSPATH' ) || exit;

/** Promo Revert admin screens: the campaign list, the campaign record and the review screen. */
class Promo_Revert_Admin {

	const SLUG = 'promo-revert';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_promo_revert_action', array( __CLASS__, 'handle_action' ) );
		add_action( 'admin_post_promo_revert_cache_setting', array( __CLASS__, 'handle_cache_setting' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'wp_ajax_promo_revert_dismiss_notice', array( __CLASS__, 'dismiss_notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'toolbar' ), 90 );
		add_filter( 'display_post_states', array( __CLASS__, 'post_states' ), 10, 2 );
		add_filter( 'page_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( PROMO_REVERT_FILE ), array( __CLASS__, 'plugin_links' ) );
	}

	public static function menu() {
		$needing = count( Promo_Revert_Campaigns::query( array( Promo_Revert_Campaigns::STATUS_REVIEW ) ) );
		$title   = __( 'Promo Revert', 'promo-revert' );
		if ( $needing ) {
			$title .= ' <span class="awaiting-mod"><span class="pending-count">' . (int) $needing . '</span></span>';
		}
		$menu_svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="black" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12.5 2H5a3 3 0 0 0-3 3v7.5a2 2 0 0 0 .59 1.41l7.5 7.5a2 2 0 0 0 2.82 0l7.5-7.5a2 2 0 0 0 0-2.82l-7.5-7.5A2 2 0 0 0 12.5 2Z"/><line x1="9" y1="15" x2="15" y2="9"/><circle cx="9.5" cy="9.5" r="1" fill="black"/><circle cx="14.5" cy="14.5" r="1" fill="black"/></svg>';
		$menu_icon = 'data:image/svg+xml;base64,' . base64_encode( $menu_svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- standard WP menu SVG data URI.
		add_menu_page( __( 'Promo Revert', 'promo-revert' ), $title, 'publish_pages', self::SLUG, array( __CLASS__, 'render' ), $menu_icon );
		add_submenu_page( self::SLUG, __( 'Campaigns', 'promo-revert' ), __( 'Campaigns', 'promo-revert' ), 'publish_pages', self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function assets( $hook ) {
		if ( false !== strpos( (string) $hook, 'promo-revert' ) ) {
			wp_enqueue_style( 'promo-revert-admin', PROMO_REVERT_URL . 'assets/css/admin.css', array(), PROMO_REVERT_VERSION . '.' . filemtime( PROMO_REVERT_DIR . 'assets/css/admin.css' ) );
			wp_enqueue_script( 'promo-revert-admin', PROMO_REVERT_URL . 'assets/js/admin.js', array(), PROMO_REVERT_VERSION, true );
		}
	}

	public static function plugin_links( $links ) {
		if ( get_option( 'promo_revert_running_pages', array() ) ) {
			$links[] = '<strong>' . esc_html__( 'A sale is live. Deactivating stops its automatic restore.', 'promo-revert' ) . '</strong>';
		}
		return $links;
	}

	public static function post_states( $states, $post ) {
		$pages = (array) get_option( 'promo_revert_running_pages', array() );
		if ( isset( $pages[ $post->ID ] ) ) {
			$states['promo_revert'] = esc_html__( 'Sale live', 'promo-revert' );
		}
		return $states;
	}

	public static function row_actions( $actions, $post ) {
		$action = self::page_action( $post );
		if ( $action ) {
			$actions['promo_revert'] = '<a href="' . esc_url( $action['url'] ) . '" aria-label="' . esc_attr( sprintf( /* translators: 1: action name, 2: page title */ __( '%1$s for %2$s', 'promo-revert' ), $action['label'], get_the_title( $post->ID ) ) ) . '">' . esc_html( $action['label'] ) . '</a>';
		}
		return $actions;
	}

	/** Shared routing for Pages row actions and the dashboard page picker. */
	public static function page_action( $post ) {
		if ( ! $post || 'page' !== $post->post_type || ! in_array( $post->post_status, array( 'publish', 'draft', 'pending' ), true ) || ! Promo_Revert_REST::user_can_manage_page( $post->ID ) ) {
			return null;
		}
		if ( ! Promo_Revert_Elementor::is_layout( $post->ID ) && ! use_block_editor_for_post( $post ) ) { return null; }
		$campaign = Promo_Revert_Campaigns::for_page( $post->ID );
		$label = __( 'Create promo', 'promo-revert' );
		$url = Promo_Revert_Editor::setup_url( $post->ID );
		if ( $campaign ) {
			if ( Promo_Revert_Campaigns::STATUS_DRAFT === $campaign['status'] ) {
				$label = __( 'Continue promo', 'promo-revert' );
			} else {
				$label = Promo_Revert_Campaigns::STATUS_REVIEW === $campaign['status'] ? __( 'Review changes', 'promo-revert' ) : __( 'Manage promo', 'promo-revert' );
				$url = Promo_Revert_Notifier::review_url( $campaign );
			}
		}
		return $url ? array( 'label' => $label, 'url' => $url ) : null;
	}

	public static function toolbar( $bar ) {
		if ( ! current_user_can( 'publish_pages' ) ) { return; }
		if ( is_admin() ) {
			$screen = get_current_screen();
			if ( ! $screen || 'post' !== $screen->base || 'page' !== $screen->post_type ) { return; }
			$post = get_post();
		} else {
			if ( ! is_singular( 'page' ) ) { return; }
			$post = get_queried_object();
		}
		$action = self::page_action( $post );
		if ( $action ) {
			$bar->add_node( array( 'id' => 'promo-revert-page', 'title' => esc_html( $action['label'] ), 'href' => $action['url'], 'meta' => array( 'title' => sprintf( /* translators: 1: action name, 2: page title */ __( '%1$s for %2$s', 'promo-revert' ), $action['label'], get_the_title( $post->ID ) ) ) ) );
		}
	}

	/** Accept only known list state; never accept an arbitrary return URL. */
	public static function list_context( array $source ) {
		$view = isset( $source['view'] ) && is_string( $source['view'] ) ? sanitize_key( $source['view'] ) : 'all';
		return array(
			'view' => in_array( $view, array( 'all', 'active', 'review', 'history' ), true ) ? $view : 'all',
			's' => isset( $source['s'] ) && is_string( $source['s'] ) ? sanitize_text_field( wp_unslash( $source['s'] ) ) : '',
			'owner' => isset( $source['owner'] ) && is_scalar( $source['owner'] ) ? absint( $source['owner'] ) : 0,
			'page_id' => isset( $source['page_id'] ) && is_scalar( $source['page_id'] ) ? absint( $source['page_id'] ) : 0,
		);
	}

	public static function list_url( array $context ) {
		$query = array_filter( $context, function ( $value ) { return '' !== $value && 0 !== $value; } );
		if ( isset( $query['view'] ) && 'all' === $query['view'] ) { unset( $query['view'] ); }
		return admin_url( 'admin.php?page=' . self::SLUG . ( $query ? '&' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) : '' ) );
	}

	const DISMISSED_META = 'promo_revert_dismissed_notices';

	/** Dismissal is per user and per event: a new edit or a new deadline shows the notice again. */
	private static function notice_key( array $campaign, $review ) {
		return $review ? $campaign['id'] . ':review:' . (int) $campaign['edited_at'] : $campaign['id'] . ':overdue:' . (int) $campaign['end_at'];
	}

	/** A site-wide reminder for campaigns that need someone, hidden on the campaign screens. */
	public static function notices() {
		if ( ! current_user_can( 'publish_pages' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( $screen && false !== strpos( (string) $screen->id, 'promo-revert' ) ) {
			return;
		}
		$dismissed = (array) get_user_meta( get_current_user_id(), self::DISMISSED_META, true );
		$current   = array();
		$shown     = 0;
		foreach ( Promo_Revert_Campaigns::query( Promo_Revert_Campaigns::running_statuses() ) as $campaign ) {
			$review  = Promo_Revert_Campaigns::STATUS_REVIEW === $campaign['status'];
			$overdue = Promo_Revert_Campaigns::is_overdue( $campaign );
			if ( ! $review && ! $overdue ) {
				continue;
			}
			$key       = self::notice_key( $campaign, $review );
			$current[] = $key;
			if ( in_array( $key, $dismissed, true ) ) {
				continue;
			}
			++$shown;
			printf(
				'<div class="notice notice-warning is-dismissible pr-dismissible-notice" data-pr-notice="%s"><p>%s <a href="%s">%s</a></p></div>',
				esc_attr( $key ),
				esc_html(
					sprintf(
						$review
							/* translators: %s: page title */
							? __( 'Promo Revert: “%s” was edited during its sale and needs a decision.', 'promo-revert' )
							/* translators: %s: page title */
							: __( 'Promo Revert: the restore of “%s” is overdue.', 'promo-revert' ),
						get_the_title( $campaign['page_id'] )
					)
				),
				esc_url( Promo_Revert_Notifier::review_url( $campaign ) ),
				esc_html__( 'Open campaign', 'promo-revert' )
			);
		}

		// Forget dismissals for notices that no longer apply, so the list stays small.
		$kept = array_values( array_intersect( $dismissed, $current ) );
		if ( count( $kept ) !== count( array_filter( $dismissed ) ) ) {
			update_user_meta( get_current_user_id(), self::DISMISSED_META, $kept );
		}

		if ( $shown ) {
			// Printed in the footer, so enqueuing here (after admin_enqueue_scripts) still works.
			wp_enqueue_script( 'promo-revert-notices', PROMO_REVERT_URL . 'assets/js/notices.js', array(), PROMO_REVERT_VERSION, true );
			wp_add_inline_script(
				'promo-revert-notices',
				'window.promoRevertNotices = ' . wp_json_encode(
					array(
						'nonce'   => wp_create_nonce( 'promo_revert_dismiss_notice' ),
						'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					)
				) . ';',
				'before'
			);
		}
	}

	public static function dismiss_notice() {
		check_ajax_referer( 'promo_revert_dismiss_notice' );
		if ( ! current_user_can( 'publish_pages' ) ) {
			wp_send_json_error( null, 403 );
		}
		$key = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		if ( ! preg_match( '/^\d+:(review|overdue):\d+$/', $key ) ) {
			wp_send_json_error( null, 400 );
		}
		$dismissed   = (array) get_user_meta( get_current_user_id(), self::DISMISSED_META, true );
		$dismissed[] = $key;
		// Keep the list bounded; notices() also forgets keys that no longer apply.
		update_user_meta( get_current_user_id(), self::DISMISSED_META, array_slice( array_values( array_unique( array_filter( $dismissed ) ) ), -50 ) );
		wp_send_json_success();
	}

	/* ------------------------------------------------------------------ *
	 * Actions
	 * ------------------------------------------------------------------ */

	public static function handle_action() {
		$id = isset( $_POST['campaign'] ) ? absint( $_POST['campaign'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified next line.
		check_admin_referer( 'promo_revert_action_' . $id );

		$campaign = Promo_Revert_Campaigns::get( $id );
		if ( ! $campaign || ! Promo_Revert_REST::user_can_manage_page( $campaign['page_id'] ) ) {
			wp_die( esc_html__( 'You can’t manage this campaign.', 'promo-revert' ), 403 );
		}

		$action = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$result = new WP_Error( 'promo_revert_action', __( 'Unknown action.', 'promo-revert' ) );

		switch ( $action ) {
			case 'approve':
				$result = Promo_Revert_Campaigns::review_approve( $id );
				break;
			case 'restore_now':
				$result = Promo_Revert_Campaigns::review_restore_now( $id );
				break;
			case 'keep':
				$result = Promo_Revert_Campaigns::review_keep( $id );
				break;
			case 'end_now':
				$result = Promo_Revert_Campaigns::end_now( $id );
				break;
			case 'discard':
				$result = Promo_Revert_Campaigns::discard( $id );
				break;
			case 'delete_record':
				$result = Promo_Revert_Campaigns::delete_record( $id );
				break;
			case 'extend':
				$local  = isset( $_POST['end_local'] ) ? sanitize_text_field( wp_unslash( $_POST['end_local'] ) ) : '';
				$result = Promo_Revert_Campaigns::parse_local_time( $local );
				if ( ! is_wp_error( $result ) ) {
					$result = Promo_Revert_Campaigns::update_settings( $id, $result );
				}
				break;
			case 'recheck':
				$state = Promo_Revert_Scheduler::fetch_public_state( $campaign );
				Promo_Revert_Campaigns::set_meta( $id, 'public_check', $state );
				$result = true;
				break;
			default:
				$result = apply_filters( 'promo_revert_admin_action', $result, $action, $id );
		}

		$url = Promo_Revert_Notifier::review_url( $campaign );
		$from_list = isset( $_POST['return_to'] ) && 'list' === $_POST['return_to'];
		if ( $from_list || ( in_array( $action, array( 'discard', 'delete_record' ), true ) && ! is_wp_error( $result ) ) ) {
			$url = admin_url( 'admin.php?page=' . self::SLUG );
			if ( $from_list && isset( $_POST['list_state'] ) && is_array( $_POST['list_state'] ) ) {
				$url = self::list_url( self::list_context( $_POST['list_state'] ) ) . '&focus_campaign=' . (int) $id; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- list_context() validates and sanitizes each key.
			}
		}
		if ( is_wp_error( $result ) ) {
			set_transient( 'promo_revert_error_' . get_current_user_id(), $result->get_error_message(), MINUTE_IN_SECONDS );
		} else {
			// Re-read the status: a restore may have flagged a problem requiring review.
			$updated = Promo_Revert_Campaigns::get( $id );
			if ( 'end_now' === $action && $updated && Promo_Revert_Campaigns::STATUS_RESTORED !== $updated['status'] ) {
				set_transient( 'promo_revert_error_' . get_current_user_id(), __( 'The regular version was not restored. Open the campaign to review the problem.', 'promo-revert' ), MINUTE_IN_SECONDS );
			} else {
				$message = 'discard' === $action ? __( 'Campaign discarded.', 'promo-revert' ) : __( 'Campaign updated.', 'promo-revert' );
				if ( 'delete_record' === $action ) {
					$message = __( 'Campaign record and its saved versions deleted. Your page was not changed.', 'promo-revert' );
				}
				if ( 'end_now' === $action ) {
					$message = __( 'Sale ended. The regular version has been restored.', 'promo-revert' );
				}
				set_transient( 'promo_revert_success_' . get_current_user_id(), $message, MINUTE_IN_SECONDS );
			}
		}
		wp_safe_redirect( $url );
		exit;
	}

	/** Saves the "clear the whole page cache when a sale ends" setting. It affects the whole site, so it needs manage_options. */
	public static function handle_cache_setting() {
		check_admin_referer( 'promo_revert_cache_setting' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You can’t change this setting.', 'promo-revert' ), 403 );
		}
		$on = isset( $_POST['purge_all'] ) && '1' === sanitize_key( wp_unslash( $_POST['purge_all'] ) );
		update_option( Promo_Revert_Cache::OPTION_PURGE_ALL, $on ? 1 : 0, false );
		set_transient(
			'promo_revert_success_' . get_current_user_id(),
			$on
				? __( 'Saved. When a sale ends, Promo Revert will clear the whole page cache.', 'promo-revert' )
				: __( 'Saved. When a sale ends, Promo Revert will clear only the campaign page.', 'promo-revert' ),
			MINUTE_IN_SECONDS
		);
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/* ------------------------------------------------------------------ *
	 * Screens
	 * ------------------------------------------------------------------ */

	public static function render() {
		if ( ! current_user_can( 'publish_pages' ) ) {
			wp_die( esc_html__( 'You can’t manage promotions.', 'promo-revert' ), 403 );
		}
		$id = isset( $_GET['campaign'] ) ? absint( $_GET['campaign'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
		echo '<div class="wrap promo-revert">';
		$error = get_transient( 'promo_revert_error_' . get_current_user_id() );
		if ( $error ) {
			delete_transient( 'promo_revert_error_' . get_current_user_id() );
			echo '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>';
		}
		$success = get_transient( 'promo_revert_success_' . get_current_user_id() );
		if ( $success ) {
			delete_transient( 'promo_revert_success_' . get_current_user_id() );
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $success ) . '</p></div>';
		}
		$campaign = $id ? Promo_Revert_Campaigns::get( $id ) : null;
		if ( isset( $_GET['create'] ) && '1' === $_GET['create'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation to the page picker; no campaign is created here.
			self::render_page_picker();
		} elseif ( $campaign && Promo_Revert_REST::user_can_manage_page( $campaign['page_id'] ) ) {
			self::render_campaign( $campaign );
		} else {
			self::render_list();
		}
		echo '</div>';
	}

	public static function status_badge( array $campaign ) {
		$labels = Promo_Revert_Campaigns::status_labels();
		$label  = isset( $labels[ $campaign['status'] ] ) ? $labels[ $campaign['status'] ] : $campaign['status'];
		$class  = $campaign['status'];
		if ( Promo_Revert_Campaigns::is_overdue( $campaign ) ) {
			$label = __( 'Overdue', 'promo-revert' );
			$class = 'overdue';
		}
		return '<span class="pr-badge pr-badge--' . esc_attr( $class ) . '">' . esc_html( $label ) . '</span>';
	}

	/** Compact human-readable countdown or duration (works with or without WP's human_time_diff). */
	private static function format_delta( $seconds ) {
		$seconds = abs( (int) $seconds );
		if ( $seconds < 60 ) {
			return __( 'less than a min', 'promo-revert' );
		}
		$days  = (int) floor( $seconds / 86400 );
		$hours = (int) floor( ( $seconds % 86400 ) / 3600 );
		$mins  = (int) floor( ( $seconds % 3600 ) / 60 );
		if ( $days > 0 ) {
			/* translators: 1: days, 2: hours */
			return sprintf( __( '%1$dd %2$dh', 'promo-revert' ), $days, $hours );
		}
		if ( $hours > 0 ) {
			/* translators: 1: hours, 2: minutes */
			return sprintf( __( '%1$dh %2$dm', 'promo-revert' ), $hours, $mins );
		}
		/* translators: %d: minutes */
		return sprintf( __( '%dm', 'promo-revert' ), $mins );
	}

	/** Inline Promo Revert SVG mark for the Persjay Apps masthead. */
	private static function brand_icon_svg() {
		return '<svg class="pr-logo" width="36" height="36" viewBox="0 0 256 256" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">'
			. '<rect width="256" height="256" rx="44" fill="#3730A3"/>'
			. '<rect x="104" y="52" width="104" height="132" rx="16" fill="#C7D2FE"/>'
			. '<rect x="122" y="78" width="66" height="10" rx="5" fill="#3730A3" opacity="0.5"/>'
			. '<rect x="122" y="98" width="48" height="10" rx="5" fill="#3730A3" opacity="0.5"/>'
			. '<g transform="rotate(-10 102 132)"><rect x="50" y="72" width="104" height="132" rx="16" fill="#F5A524"/>'
			. '<g stroke="#3730A3" stroke-width="9" stroke-linecap="round" fill="none"><line x1="82" y1="160" x2="122" y2="112"/><circle cx="84" cy="114" r="9"/><circle cx="120" cy="158" r="9"/></g></g>'
			. '<g fill="none" stroke="#FFFFFF" stroke-width="10" stroke-linecap="round" stroke-linejoin="round"><path d="M78 222 Q 132 240 186 206"/><path d="M170 204 L186 206 L179 220"/></g>'
			. '</svg>';
	}

	/**
	 * Shared Persjay Apps masthead across Promo Revert (and Pro) admin screens.
	 *
	 * @param string $active   Active tab key (dashboard|review|groups|presets|overview|picker).
	 * @param string $subtitle Optional contextual subtitle below the brand title.
	 * @param string $cta_html Optional pre-escaped CTA button HTML on the right.
	 */
	public static function render_masthead( $active = 'dashboard', $subtitle = '', $cta_html = '', $review_count = null ) {
		if ( null === $review_count ) {
			$review_count = count( Promo_Revert_Campaigns::query( array( Promo_Revert_Campaigns::STATUS_REVIEW ) ) );
		}
		if ( '' === $subtitle ) {
			$subtitle = __( 'Manage your promotions and the pages that come back when they end.', 'promo-revert' );
		}
		$tabs = array(
			'dashboard' => array(
				'label' => __( 'Dashboard', 'promo-revert' ),
				'url'   => admin_url( 'admin.php?page=' . self::SLUG ),
				'count' => 0,
			),
			'review'    => array(
				'label' => __( 'Needs review', 'promo-revert' ),
				'url'   => self::list_url( array( 'view' => 'review' ) ),
				'count' => (int) $review_count,
			),
		);
		$tabs = (array) apply_filters( 'promo_revert_masthead_tabs', $tabs );

		if ( '' === $cta_html ) {
			$cta_html = '<a class="pr-btn-ink" href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&create=1' ) ) . '">+ ' . esc_html__( 'Create promo', 'promo-revert' ) . '</a>';
		}

		echo '<header class="pr-masthead"><div class="pr-masthead-brand">';
		echo self::brand_icon_svg(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG.
		echo '<div class="pr-masthead-title"><div class="pr-masthead-row"><h1>' . esc_html__( 'Promo Revert', 'promo-revert' ) . '</h1>';
		if ( function_exists( 'promo_revert_is_pro' ) && promo_revert_is_pro() ) {
			echo '<span class="pr-plan-pill">' . esc_html__( 'Pro', 'promo-revert' ) . '</span>';
		}
		echo '</div><p class="pr-masthead-sub">' . wp_kses_post( $subtitle ) . '</p></div></div>';
		echo '<div class="pr-masthead-right"><nav class="pr-masthead-nav" aria-label="' . esc_attr__( 'Promo Revert sections', 'promo-revert' ) . '">';
		foreach ( $tabs as $key => $tab ) {
			$is_active = ( $key === $active );
			echo '<a class="pr-masthead-tab' . ( $is_active ? ' is-active' : '' ) . '" href="' . esc_url( $tab['url'] ) . '"' . ( $is_active ? ' aria-current="page"' : '' ) . '>' . esc_html( $tab['label'] );
			if ( ! empty( $tab['count'] ) ) {
				echo ' <span class="pr-masthead-count">' . (int) $tab['count'] . '</span>';
			}
			echo '</a>';
		}
		echo '</nav>' . $cta_html . '</div></header><hr class="wp-header-end">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped CTA HTML.
	}

	/** 7-Day Promotion Schedule Gantt card (Concept A). */
	private static function render_timeline( array $campaigns ) {
		$now        = time();
		$day_start  = (int) strtotime( wp_date( 'Y-m-d 00:00:00', $now ) );
		$window_len = 7 * 86400;
		$window_end = $day_start + $window_len;
		$now_pct    = max( 0, min( 100, ( ( $now - $day_start ) / $window_len ) * 100 ) );

		$items      = array();
		$live_count = 0;
		$rev_count  = 0;
		$sch_count  = 0;
		foreach ( $campaigns as $c ) {
			$status  = $c['status'];
			$overdue = Promo_Revert_Campaigns::is_overdue( $c );
			if ( Promo_Revert_Campaigns::STATUS_REVIEW === $status || $overdue ) {
				++$rev_count;
				$items[] = $c;
			} elseif ( Promo_Revert_Campaigns::STATUS_LIVE === $status ) {
				++$live_count;
				$items[] = $c;
			} elseif ( 'scheduled' === $status ) {
				++$sch_count;
				$items[] = $c;
			}
		}

		echo '<section class="pr-card pr-timeline-card">';
		echo '<div class="pr-section-head"><div><h2>' . esc_html__( '7-Day Promotion Schedule', 'promo-revert' ) . '</h2><p class="description">' . esc_html__( 'Live and queued swap windows at a glance. Click any bar to inspect or review.', 'promo-revert' ) . '</p></div>';
		echo '<div class="pr-legend">';
		echo '<span class="pr-legend-item"><i class="is-live"></i>' . esc_html( sprintf( /* translators: %d: count */ __( 'Live (%d)', 'promo-revert' ), $live_count ) ) . '</span>';
		echo '<span class="pr-legend-item"><i class="is-review"></i>' . esc_html( sprintf( /* translators: %d: count */ __( 'Needs decision (%d)', 'promo-revert' ), $rev_count ) ) . '</span>';
		if ( $sch_count || ( function_exists( 'promo_revert_is_pro' ) && promo_revert_is_pro() ) ) {
			echo '<span class="pr-legend-item"><i class="is-scheduled"></i>' . esc_html( sprintf( /* translators: %d: count */ __( 'Scheduled (%d)', 'promo-revert' ), $sch_count ) ) . '</span>';
		}
		echo '</div></div>';

		if ( ! $items ) {
			echo '<div class="pr-timeline-empty"><p>' . esc_html__( 'No active or scheduled promotions in the next 7 days.', 'promo-revert' ) . '</p>';
			echo '<a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&create=1' ) ) . '">' . esc_html__( 'Create your first promo', 'promo-revert' ) . '</a></div>';
			echo '</section>';
			return;
		}

		echo '<div class="pr-timeline-scroll"><div class="pr-timeline-inner">';
		echo '<div class="pr-timeline-head"><div class="pr-timeline-label-col">' . esc_html__( 'Page', 'promo-revert' ) . '</div><div class="pr-timeline-days">';
		for ( $d = 0; $d < 7; $d++ ) {
			$ts    = $day_start + ( $d * 86400 );
			$label = 0 === $d ? sprintf( /* translators: %s: day of month */ __( 'Today (%s)', 'promo-revert' ), wp_date( 'j', $ts ) ) : wp_date( 'D j', $ts );
			echo '<div class="pr-timeline-day' . ( 0 === $d ? ' is-today' : '' ) . '">' . esc_html( $label ) . '</div>';
		}
		echo '</div></div>';

		echo '<div class="pr-timeline-rows">';
		foreach ( $items as $c ) {
			$is_review  = Promo_Revert_Campaigns::STATUS_REVIEW === $c['status'] || Promo_Revert_Campaigns::is_overdue( $c );
			$is_sched   = 'scheduled' === $c['status'];
			$start_ts   = ! empty( $c['started_at'] ) ? (int) $c['started_at'] : $day_start;
			if ( $is_sched && ! empty( $c['due_at'] ) ) {
				$start_ts = (int) $c['due_at'];
			}
			$end_ts     = ! empty( $c['end_at'] ) ? (int) $c['end_at'] : ( $start_ts + 2 * 86400 );
			$clamped_s  = max( $day_start, min( $window_end - 3600, $start_ts ) );
			$clamped_e  = max( $clamped_s + 10800, min( $window_end, $end_ts ) );
			$left_pct   = ( ( $clamped_s - $day_start ) / $window_len ) * 100;
			$width_pct  = max( 10, min( 100 - $left_pct, ( ( $clamped_e - $clamped_s ) / $window_len ) * 100 ) );
			$bar_class  = $is_review ? 'is-review' : ( $is_sched ? 'is-scheduled' : 'is-live' );
			$owner      = get_userdata( $c['owner'] );
			$builder    = ! empty( $c['elementor'] ) ? __( 'Elementor', 'promo-revert' ) : __( 'Block Editor', 'promo-revert' );
			$url        = Promo_Revert_Notifier::review_url( $c );
			$bar_label  = $is_review
				? __( 'Review edit', 'promo-revert' )
				: ( $is_sched
					/* translators: %s: time until start */
					? sprintf( __( 'Starts in %s', 'promo-revert' ), self::format_delta( max( 60, $start_ts - $now ) ) )
					/* translators: %s: time remaining */
					: sprintf( __( '%s left', 'promo-revert' ), self::format_delta( max( 60, $end_ts - $now ) ) ) );

			echo '<div class="pr-timeline-row">';
			echo '<div class="pr-timeline-label-col"><a class="pr-timeline-page" href="' . esc_url( $url ) . '">' . esc_html( get_the_title( $c['page_id'] ) ) . '</a>';
			echo '<span class="pr-list-meta">' . esc_html( $builder . ' · ' . ( $owner ? $owner->display_name : '—' ) ) . '</span></div>';
			echo '<div class="pr-timeline-track"><span class="pr-timeline-now" style="left:' . esc_attr( number_format( $now_pct, 2, '.', '' ) ) . '%"></span>';
			echo '<a class="pr-timeline-bar ' . esc_attr( $bar_class ) . '" href="' . esc_url( $url ) . '" style="left:' . esc_attr( number_format( $left_pct, 2, '.', '' ) ) . '%;width:' . esc_attr( number_format( $width_pct, 2, '.', '' ) ) . '%">';
			echo '<span class="pr-timeline-bar-text">' . esc_html( $bar_label ) . '</span>';
			if ( ! empty( $c['end_at'] ) ) {
				echo '<span class="pr-timeline-bar-end">&#8634; ' . esc_html( wp_date( 'M j', $c['end_at'] ) ) . '</span>';
			}
			echo '</a></div></div>';
		}
		echo '</div></div></div></section>';
	}

	/** 3-Column Lifecycle Board: Needs Decision, Live Now, Scheduled Next (Concept B). */
	private static function render_board( array $campaigns ) {
		$needs     = array();
		$live      = array();
		$scheduled = array();
		$now       = time();

		foreach ( $campaigns as $c ) {
			if ( Promo_Revert_Campaigns::STATUS_REVIEW === $c['status'] || Promo_Revert_Campaigns::is_overdue( $c ) ) {
				$needs[] = $c;
			} elseif ( Promo_Revert_Campaigns::STATUS_LIVE === $c['status'] ) {
				$live[] = $c;
			} elseif ( in_array( $c['status'], array( 'scheduled', Promo_Revert_Campaigns::STATUS_DRAFT ), true ) ) {
				$scheduled[] = $c;
			}
		}

		$is_pro = function_exists( 'promo_revert_is_pro' ) && promo_revert_is_pro();

		echo '<section class="pr-board-section">';
		echo '<div class="pr-section-head"><div><h2>' . esc_html__( 'Campaign Board', 'promo-revert' ) . '</h2><p class="description">' . esc_html__( 'Pages grouped by stage — Needs Decision, Live Now, and Scheduled Next.', 'promo-revert' ) . '</p></div></div>';
		echo '<div class="pr-board">';

		// Column 1: Needs Decision
		self::render_board_column(
			__( 'Needs Decision', 'promo-revert' ),
			'is-amber',
			$needs,
			__( 'All live edits reviewed.', 'promo-revert' ),
			$now
		);

		// Column 2: Live Now
		self::render_board_column(
			__( 'Live Now', 'promo-revert' ),
			'is-green',
			$live,
			__( 'No sales currently live.', 'promo-revert' ),
			$now
		);

		// Column 3: Scheduled Next (or Pro teaser when Free and no drafts/scheduled)
		if ( ! $is_pro && ! $scheduled ) {
			$upgrade_url = (string) apply_filters( 'promo_revert_upgrade_url', 'https://persjay.com/plugins/promo-revert/' );
			echo '<div class="pr-board-col">';
			echo '<div class="pr-board-col-head is-indigo"><span class="pr-board-title"><i class="pr-dot is-indigo"></i>' . esc_html__( 'Scheduled Next', 'promo-revert' ) . '</span><span class="pr-board-count">Pro</span></div>';
			echo '<div class="pr-board-upsell"><span class="pr-plan-pill">' . esc_html__( 'Pro', 'promo-revert' ) . '</span>';
			echo '<strong>' . esc_html__( 'Schedule promos in advance', 'promo-revert' ) . '</strong>';
			echo '<p>' . esc_html__( 'Queue upcoming launches, coordinate multi-page groups, and reuse 1-click presets.', 'promo-revert' ) . '</p>';
			echo '<a class="button button-primary" href="' . esc_url( $upgrade_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'See Promo Revert Pro', 'promo-revert' ) . '</a></div></div>';
		} else {
			self::render_board_column(
				__( 'Scheduled & Drafts', 'promo-revert' ),
				'is-indigo',
				$scheduled,
				__( 'Nothing queued yet.', 'promo-revert' ),
				$now
			);
		}

		echo '</div></section>';
	}

	private static function render_board_column( $title, $accent_class, array $items, $empty_text, $now ) {
		echo '<div class="pr-board-col">';
		echo '<div class="pr-board-col-head ' . esc_attr( $accent_class ) . '"><span class="pr-board-title"><i class="pr-dot ' . esc_attr( $accent_class ) . '"></i>' . esc_html( $title ) . '</span><span class="pr-board-count">' . (int) count( $items ) . '</span></div>';
		echo '<div class="pr-board-cards">';
		if ( ! $items ) {
			echo '<div class="pr-board-empty">' . esc_html( $empty_text ) . '</div>';
		}
		foreach ( $items as $c ) {
			$is_draft  = Promo_Revert_Campaigns::STATUS_DRAFT === $c['status'];
			$is_review = Promo_Revert_Campaigns::STATUS_REVIEW === $c['status'] || Promo_Revert_Campaigns::is_overdue( $c );
			$url       = $is_draft ? Promo_Revert_Editor::setup_url( $c['page_id'] ) : Promo_Revert_Notifier::review_url( $c );
			$builder   = ! empty( $c['elementor'] ) ? __( 'Elementor', 'promo-revert' ) : __( 'Block Editor', 'promo-revert' );
			$owner     = get_userdata( $c['owner'] );

			echo '<article class="pr-board-card">';
			echo '<div class="pr-board-card-top"><a class="pr-board-card-title" href="' . esc_url( $url ) . '">' . esc_html( get_the_title( $c['page_id'] ) ) . '</a><span class="pr-builder-tag">' . esc_html( $builder ) . '</span></div>';
			echo '<div class="pr-board-card-meta">' . esc_html( sprintf( /* translators: 1: campaign ID, 2: owner */ __( '#%1$d · %2$s', 'promo-revert' ), $c['id'], $owner ? $owner->display_name : '—' ) ) . '</div>';

			if ( $is_review ) {
				$editor = ! empty( $c['edited_by'] ) ? get_userdata( $c['edited_by'] ) : false;
				$note   = Promo_Revert_Campaigns::is_overdue( $c )
					? __( 'Restore is overdue — check scheduler or end now.', 'promo-revert' )
					: ( $editor
						/* translators: %s: editor display name */
						? sprintf( __( 'Edited during sale by %s.', 'promo-revert' ), $editor->display_name )
						: __( 'Live page changed — needs a decision.', 'promo-revert' ) );
				echo '<div class="pr-board-alert">' . esc_html( $note ) . '</div>';
			} elseif ( $is_draft ) {
				$val = ! empty( $c['end_at'] ) ? wp_date( 'M j, g:i a', $c['end_at'] ) : __( 'Not set yet', 'promo-revert' );
				echo '<div class="pr-board-timer"><span>' . esc_html__( 'Planned end', 'promo-revert' ) . '</span><strong>' . esc_html( $val ) . '</strong></div>';
			} elseif ( ! empty( $c['end_at'] ) ) {
				$label = 'scheduled' === $c['status'] ? __( 'Scheduled end', 'promo-revert' ) : __( 'Auto-reverts in', 'promo-revert' );
				$val   = 'scheduled' === $c['status'] ? wp_date( 'M j, g:i a', $c['end_at'] ) : self::format_delta( max( 60, (int) $c['end_at'] - $now ) );
				echo '<div class="pr-board-timer"><span>' . esc_html( $label ) . '</span><strong>' . esc_html( $val ) . '</strong></div>';
			} else {
				echo '<div class="pr-board-timer"><span>' . esc_html__( 'Status', 'promo-revert' ) . '</span><strong>' . esc_html__( 'Being prepared', 'promo-revert' ) . '</strong></div>';
			}

			echo '<div class="pr-board-card-foot">';
			if ( ! empty( $c['public_check'] ) && 'stale' === $c['public_check'] ) {
				echo '<span class="pr-stale-flag">' . esc_html__( 'Cache may be stale', 'promo-revert' ) . '</span>';
			} else {
				echo '<span class="pr-list-meta">' . esc_html( ! empty( $c['end_at'] ) ? wp_date( 'M j', $c['end_at'] ) : __( 'Draft', 'promo-revert' ) ) . '</span>';
			}
			if ( $is_review ) {
				echo '<a class="button button-primary pr-btn-sm" href="' . esc_url( $url ) . '">' . esc_html__( 'Review changes', 'promo-revert' ) . '</a>';
			} elseif ( $is_draft ) {
				echo '<a class="pr-board-link" href="' . esc_url( $url ) . '">' . esc_html__( 'Continue setup', 'promo-revert' ) . ' &rarr;</a>';
			} else {
				echo '<a class="pr-board-link" href="' . esc_url( $url ) . '">' . esc_html__( 'Manage', 'promo-revert' ) . ' &rarr;</a>';
			}
			echo '</div></article>';
		}
		echo '</div></div>';
	}

	/** Compact scheduler & cache diagnostic bar on the main dashboard. */
	private static function render_health_strip() {
		$last     = (int) get_option( 'promo_revert_last_tick', 0 );
		$is_cron  = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$is_stale = $last && ( time() - $last > 15 * MINUTE_IN_SECONDS );
		$dot      = $is_stale ? 'is-amber' : 'is-green';
		$mode     = $is_cron ? __( 'Server scheduler', 'promo-revert' ) : __( 'WP-Cron', 'promo-revert' );
		$checked  = $last
			/* translators: %s: relative time */
			? sprintf( __( 'Last check %s ago', 'promo-revert' ), self::format_delta( time() - $last ) )
			: __( 'Waiting for first check', 'promo-revert' );

		echo '<div class="pr-health-grid">';
		echo '<section class="pr-card pr-health-card"><div class="pr-health-main"><i class="pr-dot ' . esc_attr( $dot ) . '"></i><div>';
		echo '<h3>' . esc_html__( 'Scheduler & Restore Timing', 'promo-revert' ) . '</h3>';
		echo '<p class="description">' . esc_html( $mode . ' · ' . $checked . '.' ) . ' ';
		echo '<a href="https://developer.wordpress.org/plugins/cron/hooking-wp-cron-into-the-system-task-scheduler/" target="_blank" rel="noopener">' . esc_html__( 'Server cron guide', 'promo-revert' ) . '</a></p>';
		echo '</div></div></section>';

		self::render_cache_setting();

		if ( ! ( function_exists( 'promo_revert_is_pro' ) && promo_revert_is_pro() ) ) {
			$upgrade_url = (string) apply_filters( 'promo_revert_upgrade_url', 'https://persjay.com/plugins/promo-revert/' );
			echo '<section class="pr-card pr-upsell-card"><div><span class="pr-plan-pill">' . esc_html__( 'Promo Revert Pro', 'promo-revert' ) . '</span>';
			echo '<h3>' . esc_html__( 'Running recurring sales or several pages at once?', 'promo-revert' ) . '</h3>';
			echo '<p class="description">' . esc_html__( 'Unlock scheduled starts, reusable presets, coordinated page groups, and cross-site overview.', 'promo-revert' ) . '</p></div>';
			echo '<a class="button button-primary" href="' . esc_url( $upgrade_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'See Promo Revert Pro', 'promo-revert' ) . '</a></section>';
		}
		echo '</div>';
	}

	private static function render_list() {
		$context = self::list_context( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- read-only list filters, sanitized in list_context().
		$search = $context['s'];
		$options = array( 'owner' => $context['owner'], 'page_id' => $context['page_id'], 'priority' => true );
		$campaigns = Promo_Revert_Campaigns::query( array(), 100, $search, $options );
		$filter = $context['view'];
		$views = array( 'all' => __( 'All campaigns', 'promo-revert' ), 'active' => __( 'Active', 'promo-revert' ), 'review' => __( 'Needs review', 'promo-revert' ), 'history' => __( 'History', 'promo-revert' ) );
		if ( ! isset( $views[ $filter ] ) ) { $filter = 'all'; }
		$counts = array_fill_keys( array_keys( $views ), 0 );
		$visible = array();
		$next_live = null;
		foreach ( $campaigns as $campaign ) {
			$is_active = in_array( $campaign['status'], Promo_Revert_Campaigns::active_statuses(), true );
			$is_history = in_array( $campaign['status'], array( Promo_Revert_Campaigns::STATUS_RESTORED, Promo_Revert_Campaigns::STATUS_KEPT ), true );
			$matches = array( 'all' => true, 'active' => $is_active, 'review' => Promo_Revert_Campaigns::STATUS_REVIEW === $campaign['status'], 'history' => $is_history );
			foreach ( $matches as $key => $match ) { if ( $match ) { ++$counts[ $key ]; } }
			if ( $matches[ $filter ] ) { $visible[] = $campaign; }
			if ( Promo_Revert_Campaigns::STATUS_LIVE === $campaign['status'] && ! empty( $campaign['end_at'] ) && $campaign['end_at'] > time() ) {
				if ( null === $next_live || $campaign['end_at'] < $next_live['end_at'] ) {
					$next_live = $campaign;
				}
			}
		}
		$limited = count( $campaigns ) >= 100;
		if ( $limited && 'all' !== $filter ) {
			$statuses = 'active' === $filter ? Promo_Revert_Campaigns::active_statuses() : ( 'review' === $filter ? array( Promo_Revert_Campaigns::STATUS_REVIEW ) : array( Promo_Revert_Campaigns::STATUS_RESTORED, Promo_Revert_Campaigns::STATUS_KEPT ) );
			$visible = Promo_Revert_Campaigns::query( $statuses, 100, $search, $options );
		}

		$subtitle = '';
		if ( $next_live ) {
			$subtitle = sprintf(
				/* translators: 1: page title, 2: time remaining */
				__( 'Next auto-revert: %1$s in %2$s', 'promo-revert' ),
				'<strong>' . esc_html( get_the_title( $next_live['page_id'] ) ) . '</strong>',
				'<strong>' . esc_html( self::format_delta( $next_live['end_at'] - time() ) ) . '</strong>'
			);
		}
		self::render_masthead( 'review' === $filter ? 'review' : 'dashboard', $subtitle, '', $counts['review'] );

		do_action( 'promo_revert_list_top' );

		// Show the 7-Day Promotion Schedule + 3-Column Lifecycle Board on the main overview (when not filtered down to history/search).
		if ( 'all' === $filter && '' === $search && ! $context['owner'] && ! $context['page_id'] ) {
			self::render_timeline( $campaigns );
			self::render_board( $campaigns );
		}

		echo '<section class="pr-card pr-table-card">';
		echo '<div class="pr-list-toolbar"><nav class="pr-list-filters" aria-label="' . esc_attr__( 'Filter campaigns', 'promo-revert' ) . '">';
		foreach ( $views as $key => $label ) {
			$link_context = array_merge( $context, array( 'view' => $key ) );
			echo '<a class="pr-list-filter' . ( $key === $filter ? ' is-current' : '' ) . '" href="' . esc_url( self::list_url( $link_context ) ) . '"' . ( $key === $filter ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . ( $limited ? '' : ' <span>' . (int) $counts[ $key ] . '</span>' ) . '</a>';
		}
		echo '</nav><form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="pr-list-search">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="view" value="' . esc_attr( $filter ) . '">';
		echo '<label class="screen-reader-text" for="pr-owner-filter">' . esc_html__( 'Campaign owner', 'promo-revert' ) . '</label><select id="pr-owner-filter" name="owner"><option value="0">' . esc_html__( 'All owners', 'promo-revert' ) . '</option>';
		foreach ( get_users( array( 'capability' => 'publish_pages', 'orderby' => 'display_name' ) ) as $user ) {
			echo '<option value="' . (int) $user->ID . '"' . ( $context['owner'] === (int) $user->ID ? ' selected' : '' ) . '>' . esc_html( $user->display_name ) . '</option>';
		}
		echo '</select><label class="screen-reader-text" for="pr-page-filter">' . esc_html__( 'Campaign page', 'promo-revert' ) . '</label><select id="pr-page-filter" name="page_id"><option value="0">' . esc_html__( 'All pages', 'promo-revert' ) . '</option>';
		foreach ( get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) ) as $page ) {
			if ( ! Promo_Revert_REST::user_can_manage_page( $page->ID ) ) { continue; }
			echo '<option value="' . (int) $page->ID . '"' . ( $context['page_id'] === (int) $page->ID ? ' selected' : '' ) . '>' . esc_html( get_the_title( $page->ID ) ?: __( '(Untitled page)', 'promo-revert' ) ) . '</option>';
		}
		echo '</select>';
		echo '<label class="screen-reader-text" for="pr-campaign-search">' . esc_html__( 'Search by page title or campaign ID', 'promo-revert' ) . '</label><input type="search" id="pr-campaign-search" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Page title or campaign ID', 'promo-revert' ) . '">';
		echo '<button class="button" type="submit">' . esc_html__( 'Search', 'promo-revert' ) . '</button>';
		if ( '' !== $search || $context['owner'] || $context['page_id'] ) {
			echo '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&view=' . $filter ) ) . '">' . esc_html__( 'Clear', 'promo-revert' ) . '</a>';
		}
		echo '</form></div>';
		if ( $limited ) { echo '<p class="description">' . esc_html__( 'Showing up to 100 campaigns per view, with reviews and live sales first. Search or filter to narrow the results.', 'promo-revert' ) . '</p>'; }

		echo '<div class="pr-table-scroll"><table class="widefat striped pr-campaign-list"><thead><tr>';
		foreach ( array( __( 'Page', 'promo-revert' ), __( 'Status', 'promo-revert' ), __( 'Scheduled end', 'promo-revert' ), __( 'Restored', 'promo-revert' ), __( 'Owner', 'promo-revert' ), __( 'Actions', 'promo-revert' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $visible ) {
			echo '<tr><td colspan="6" class="pr-list-empty">' . esc_html( '' !== $search ? __( 'No campaigns match your search in this view.', 'promo-revert' ) : __( 'No campaigns in this view.', 'promo-revert' ) ) . '</td></tr>';
		}
		foreach ( $visible as $campaign ) {
			$owner = get_userdata( $campaign['owner'] );
			echo '<tr id="pr-campaign-' . (int) $campaign['id'] . '" tabindex="-1">';
			echo '<td class="pr-list-page"><a href="' . esc_url( Promo_Revert_Notifier::review_url( $campaign ) ) . '"><strong>' . esc_html( get_the_title( $campaign['page_id'] ) ) . '</strong></a><span class="pr-list-meta">' . esc_html( sprintf( /* translators: %d: campaign ID */ __( 'Campaign #%d', 'promo-revert' ), $campaign['id'] ) ) . '</span></td>';
			echo '<td>' . self::status_badge( $campaign ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in status_badge().
			echo '<td>' . esc_html( $campaign['end_at'] ? Promo_Revert_Campaigns::format_time( $campaign['end_at'] ) : '—' ) . '</td>';
			echo '<td>' . esc_html( $campaign['restored_at'] ? Promo_Revert_Campaigns::format_time( $campaign['restored_at'] ) : '—' ) . '</td>';
			echo '<td>' . esc_html( $owner ? $owner->display_name : '—' ) . '</td>';
			echo '<td><div class="pr-list-actions">';
			self::list_actions( $campaign );
			echo '</div></td>';
			echo '</tr>';
		}
		echo '</tbody></table></div></section>';

		self::render_health_strip();
	}

	private static function render_page_picker() {
		$search = isset( $_GET['page_search'] ) && is_string( $_GET['page_search'] ) ? sanitize_text_field( wp_unslash( $_GET['page_search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- sanitized read-only page search; render() checks publish_pages.
		$number = isset( $_GET['page_number'] ) ? max( 1, absint( $_GET['page_number'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- validated read-only pagination; render() checks publish_pages.
		$args = array( 'post_type' => 'page', 'post_status' => array( 'publish', 'draft', 'pending' ), 'posts_per_page' => 20, 'paged' => $number, 'orderby' => 'title', 'order' => 'ASC', 's' => $search, 'search_columns' => array( 'post_title' ) );
		if ( ! current_user_can( 'edit_others_pages' ) ) { $args['author'] = get_current_user_id(); }
		$pages = new WP_Query( $args );
		$back_cta = '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">&larr; ' . esc_html__( 'All campaigns', 'promo-revert' ) . '</a>';
		self::render_masthead( 'picker', esc_html__( 'Choose a page to open promo setup in its editor. Nothing is saved or published until you choose to do so.', 'promo-revert' ), $back_cta );
		echo '<section class="pr-card pr-picker-card"><h2>' . esc_html__( 'Create promo', 'promo-revert' ) . '</h2>';
		echo '<form class="pr-page-search" method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="create" value="1">';
		echo '<label for="pr-page-search">' . esc_html__( 'Find a page', 'promo-revert' ) . '</label><div class="pr-list-search"><input type="search" id="pr-page-search" name="page_search" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Search page titles', 'promo-revert' ) . '"><button class="button" type="submit">' . esc_html__( 'Search', 'promo-revert' ) . '</button>';
		if ( '' !== $search ) { echo '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&create=1' ) ) . '">' . esc_html__( 'Clear search', 'promo-revert' ) . '</a>'; }
		echo '</div></form><div class="pr-table-scroll"><table class="widefat striped pr-campaign-list pr-page-picker"><thead><tr><th scope="col">' . esc_html__( 'Page', 'promo-revert' ) . '</th><th scope="col">' . esc_html__( 'Status', 'promo-revert' ) . '</th><th scope="col">' . esc_html__( 'Action', 'promo-revert' ) . '</th></tr></thead><tbody>';
		$shown = 0;
		foreach ( $pages->posts as $post ) {
			$action = self::page_action( $post );
			if ( ! $action ) { continue; }
			++$shown;
			$title = get_the_title( $post->ID );
			if ( '' === trim( $title ) ) { $title = __( '(Untitled page)', 'promo-revert' ); }
			$status = get_post_status_object( $post->post_status );
			$builder = Promo_Revert_Elementor::is_layout( $post->ID ) ? __( 'Elementor', 'promo-revert' ) : __( 'Block Editor', 'promo-revert' );
			echo '<tr><td><strong>' . esc_html( $title ) . '</strong><span class="pr-list-meta">' . esc_html( sprintf( /* translators: 1: page ID, 2: builder name */ __( 'Page #%1$d · %2$s', 'promo-revert' ), $post->ID, $builder ) ) . '</span></td><td>' . esc_html( $status ? $status->label : $post->post_status ) . '</td><td><a class="button button-primary" href="' . esc_url( $action['url'] ) . '" aria-label="' . esc_attr( sprintf( /* translators: 1: action name, 2: page title */ __( '%1$s for %2$s', 'promo-revert' ), $action['label'], $title ) ) . '">' . esc_html( $action['label'] ) . '</a></td></tr>';
		}
		if ( ! $shown ) { echo '<tr><td colspan="3" class="pr-list-empty">' . esc_html__( 'No editable pages found. Try another title or choose another results page.', 'promo-revert' ) . '</td></tr>'; }
		echo '</tbody></table></div>';
		$base = admin_url( 'admin.php?page=' . self::SLUG . '&create=1&page_search=' . rawurlencode( $search ) );
		$links = paginate_links( array( 'base' => $base . '&page_number=%#%', 'current' => $number, 'total' => $pages->max_num_pages, 'type' => 'list' ) );
		if ( $links ) { echo '<nav class="pr-picker-pagination" aria-label="' . esc_attr__( 'Page search results', 'promo-revert' ) . '">' . wp_kses_post( $links ) . '</nav>'; }
		echo '</section>';
	}

	private static function list_actions( array $campaign ) {
		if ( ! Promo_Revert_REST::user_can_manage_page( $campaign['page_id'] ) ) {
			echo '—';
			return;
		}
		$status = $campaign['status'];
		$label = __( 'View record', 'promo-revert' );
		if ( Promo_Revert_Campaigns::STATUS_DRAFT === $status ) {
			$label = __( 'Continue setup', 'promo-revert' );
		} elseif ( Promo_Revert_Campaigns::STATUS_REVIEW === $status ) {
			$label = __( 'Review changes', 'promo-revert' );
		} elseif ( in_array( $status, Promo_Revert_Campaigns::active_statuses(), true ) ) {
			$label = __( 'Manage campaign', 'promo-revert' );
		}
		$manage_url = Promo_Revert_Campaigns::STATUS_DRAFT === $status ? Promo_Revert_Editor::setup_url( $campaign['page_id'] ) : Promo_Revert_Notifier::review_url( $campaign );
		if ( $manage_url ) {
			echo '<a class="pr-list-primary" href="' . esc_url( $manage_url ) . '">' . esc_html( $label ) . '</a>';
		}
		if ( Promo_Revert_Campaigns::STATUS_DRAFT === $status ) {
			$edit_url = Promo_Revert_Elementor::edit_link( $campaign['sale_id'] );
			if ( $edit_url && current_user_can( 'edit_post', $campaign['sale_id'] ) ) {
				echo '<a class="pr-list-secondary" href="' . esc_url( $edit_url ) . '">' . esc_html__( 'Edit sale version', 'promo-revert' ) . '</a>';
			}
			self::action_button( $campaign, 'discard', __( 'Discard', 'promo-revert' ), false, __( 'Discard this campaign and delete its private sale version? This cannot be undone.', 'promo-revert' ), true );
		} else {
			$view_url = get_permalink( $campaign['page_id'] );
			if ( $view_url ) {
				echo '<a class="pr-list-secondary" href="' . esc_url( $view_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'View page', 'promo-revert' ) . '</a>';
			}
			if ( Promo_Revert_Campaigns::STATUS_LIVE === $status ) {
				self::action_button( $campaign, 'end_now', __( 'End sale now', 'promo-revert' ), false, __( 'End this sale now and restore the regular version on the live page?', 'promo-revert' ), true );
			}
			if ( in_array( $status, array( Promo_Revert_Campaigns::STATUS_RESTORED, Promo_Revert_Campaigns::STATUS_KEPT ), true ) && current_user_can( 'delete_post', $campaign['id'] ) ) {
				self::action_button( $campaign, 'delete_record', __( 'Delete', 'promo-revert' ), false, __( 'Permanently delete this campaign record, its sale version and saved copies? Your page will stay as it is. This cannot be undone.', 'promo-revert' ), true );
			}
		}
	}

	private static function action_button( array $campaign, $action, $label, $primary = false, $confirm = '', $return_to_list = false ) {
		if ( $confirm ) { $confirm = sprintf( /* translators: 1: page title, 2: confirmation question */ __( 'Page “%1$s”: %2$s', 'promo-revert' ), get_the_title( $campaign['page_id'] ), $confirm ); }
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pr-inline-form"' . ( $confirm ? ' onsubmit="return confirm(this.dataset.confirm)" data-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>';
		wp_nonce_field( 'promo_revert_action_' . $campaign['id'] );
		echo '<input type="hidden" name="action" value="promo_revert_action">';
		echo '<input type="hidden" name="campaign" value="' . (int) $campaign['id'] . '">';
		echo '<input type="hidden" name="do" value="' . esc_attr( $action ) . '">';
		if ( $return_to_list ) {
			echo '<input type="hidden" name="return_to" value="list">';
			foreach ( self::list_context( $_GET ) as $key => $value ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- read-only list filters, sanitized in list_context().
				echo '<input type="hidden" name="list_state[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '">';
			}
		}
		$danger = in_array( $action, array( 'end_now', 'discard', 'delete_record', 'restore_now', 'keep' ), true );
		echo '<button class="button' . ( $primary ? ' button-primary' : '' ) . ( $danger ? ' pr-button-danger' : '' ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	private static function render_campaign( array $campaign ) {
		$title   = get_the_title( $campaign['page_id'] );
		$running = in_array( $campaign['status'], Promo_Revert_Campaigns::running_statuses(), true );
		$draft = Promo_Revert_Campaigns::STATUS_DRAFT === $campaign['status'];
		$owner = get_userdata( $campaign['owner'] );
		$descriptions = array(
			'draft' => __( 'Prepare your private sale version, then return to setup to start the promo.', 'promo-revert' ),
			'live' => __( 'Your sale is live. Manage its end time and automatic restore below.', 'promo-revert' ),
			'needs_review' => __( 'The live page was edited. Review the changes before deciding what comes back.', 'promo-revert' ),
			'restored' => __( 'The regular version was restored. This record keeps the campaign’s history.', 'promo-revert' ),
			'kept' => __( 'The current page was kept and its automatic restore was cancelled.', 'promo-revert' ),
		);

		$back_cta = '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">&larr; ' . esc_html__( 'All campaigns', 'promo-revert' ) . '</a>';
		self::render_masthead( Promo_Revert_Campaigns::STATUS_REVIEW === $campaign['status'] ? 'review' : 'dashboard', '', $back_cta );

		echo '<div class="pr-record">';
		echo '<header class="pr-record-header"><div><p class="pr-record-eyebrow">' . esc_html( sprintf( /* translators: %d: campaign ID */ __( 'Campaign #%d', 'promo-revert' ), $campaign['id'] ) ) . '</p><h1>' . esc_html( $title ) . ' ' . wp_kses_post( self::status_badge( $campaign ) ) . '</h1>';
		if ( isset( $descriptions[ $campaign['status'] ] ) ) { echo '<p class="pr-record-description">' . esc_html( $descriptions[ $campaign['status'] ] ) . '</p>'; }
		echo '<p class="pr-record-meta">' . esc_html( sprintf( /* translators: 1: user display name, 2: time zone name */ __( 'Owner: %1$s · Time zone: %2$s', 'promo-revert' ), $owner ? $owner->display_name : '—', wp_timezone_string() ) ) . '</p></div><div class="pr-campaign-actions">';
		$edit_url = Promo_Revert_Elementor::edit_link( $campaign['page_id'] );
		if ( $edit_url ) { echo '<a class="button" href="' . esc_url( $edit_url ) . '">' . esc_html__( 'Open page editor', 'promo-revert' ) . '</a>'; }
		$view_url = get_permalink( $campaign['page_id'] );
		if ( $view_url ) { echo '<a class="button" href="' . esc_url( $view_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'View page', 'promo-revert' ) . '</a>'; }
		echo '</div></header>';

		if ( $campaign['problem'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $campaign['problem'] ) . '</p></div>';
		}
		if ( Promo_Revert_Campaigns::is_overdue( $campaign ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This restore should have run by now. The site’s scheduler may not be running. You can end the sale below.', 'promo-revert' ) . '</p></div>';
		}

		if ( Promo_Revert_Campaigns::STATUS_REVIEW === $campaign['status'] ) {
			self::render_review( $campaign );
		}

		echo '<div class="pr-columns pr-record-columns"><div class="pr-card"><h2>' . esc_html__( 'Campaign details', 'promo-revert' ) . '</h2><dl class="pr-facts">';
		$facts = array(
			__( 'Scheduled end', 'promo-revert' )  => $campaign['end_at'] ? Promo_Revert_Campaigns::format_time( $campaign['end_at'] ) : '—',
			__( 'Actually restored', 'promo-revert' ) => $campaign['restored_at'] ? Promo_Revert_Campaigns::format_time( $campaign['restored_at'] ) : '—',
			__( 'Started', 'promo-revert' )        => $campaign['started_at'] ? Promo_Revert_Campaigns::format_time( $campaign['started_at'] ) : '—',
			__( 'If an edit isn’t reviewed', 'promo-revert' ) => Promo_Revert_Campaigns::FALLBACK_KEEP === $campaign['fallback']
				? __( 'Keep the current page live until someone decides', 'promo-revert' )
				: __( 'Save the current page as a copy and restore on time', 'promo-revert' ),
		);
		$public = array(
			'pending' => __( 'Waiting to check', 'promo-revert' ),
			'ok'      => $campaign['purged_all']
				? __( 'Shows the regular version. The whole page cache was cleared.', 'promo-revert' )
				: __( 'Main address shows the regular version. Links with tracking parameters aren’t checked.', 'promo-revert' ),
			'stale'   => __( 'Still showed the sale. Clear your page cache or CDN.', 'promo-revert' ),
			'unknown' => __( 'Couldn’t be checked from the server', 'promo-revert' ),
		);
		if ( isset( $public[ $campaign['public_check'] ] ) ) {
			$facts[ __( 'Public page', 'promo-revert' ) ] = $public[ $campaign['public_check'] ];
		}
		foreach ( $facts as $label => $value ) {
			echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
		}
		echo '</dl><div class="pr-campaign-actions">';
		if ( $draft ) {
			echo '<a class="button button-primary" href="' . esc_url( Promo_Revert_Editor::setup_url( $campaign['page_id'] ) ) . '">' . esc_html__( 'Continue setup', 'promo-revert' ) . '</a>';
			if ( current_user_can( 'edit_post', $campaign['sale_id'] ) ) {
				echo '<a class="button" href="' . esc_url( Promo_Revert_Elementor::edit_link( $campaign['sale_id'] ) ) . '">' . esc_html__( 'Edit sale version', 'promo-revert' ) . '</a>';
			}
			self::action_button( $campaign, 'discard', __( 'Discard draft', 'promo-revert' ), false, __( 'Discard this campaign and delete its private sale version? This cannot be undone.', 'promo-revert' ) );
		}
		if ( 'stale' === $campaign['public_check'] || 'unknown' === $campaign['public_check'] ) {
			self::action_button( $campaign, 'recheck', __( 'Check again', 'promo-revert' ) );
		}
		if ( Promo_Revert_Campaigns::STATUS_LIVE === $campaign['status'] ) {
			self::action_button( $campaign, 'end_now', __( 'End sale now', 'promo-revert' ), false, __( 'Restore the regular version now?', 'promo-revert' ) );
		}
		if ( in_array( $campaign['status'], array( Promo_Revert_Campaigns::STATUS_RESTORED, Promo_Revert_Campaigns::STATUS_KEPT ), true ) && current_user_can( 'delete_post', $campaign['id'] ) ) {
			self::action_button( $campaign, 'delete_record', __( 'Delete record', 'promo-revert' ), false, __( 'Permanently delete this record and its saved versions? Your page will stay as it is.', 'promo-revert' ), true );
		}
		echo '</div>';

		if ( $running ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="pr-extend">';
			wp_nonce_field( 'promo_revert_action_' . $campaign['id'] );
			echo '<input type="hidden" name="action" value="promo_revert_action"><input type="hidden" name="campaign" value="' . (int) $campaign['id'] . '"><input type="hidden" name="do" value="extend">';
			echo '<label for="pr-record-end">' . esc_html__( 'Change end time', 'promo-revert' ) . ' <input id="pr-record-end" type="datetime-local" name="end_local" aria-describedby="pr-record-timezone" required value="' . esc_attr( wp_date( 'Y-m-d\TH:i', $campaign['end_at'] ) ) . '"></label> ';
			echo '<button class="button">' . esc_html__( 'Save end time', 'promo-revert' ) . '</button> <span id="pr-record-timezone" class="description">' . esc_html( sprintf( /* translators: %s: time zone name */ __( 'Time zone: %s', 'promo-revert' ), wp_timezone_string() ) ) . '</span></form>';
		}

		do_action( 'promo_revert_campaign_actions', $campaign );

		if ( $campaign['copies'] ) {
			echo '<h3>' . esc_html__( 'Saved copies', 'promo-revert' ) . '</h3><ul>';
			foreach ( $campaign['copies'] as $copy_id ) {
				echo '<li><a href="' . esc_url( (string) Promo_Revert_Elementor::edit_link( $copy_id ) ) . '">' . esc_html( get_the_title( $copy_id ) ) . '</a></li>';
			}
			echo '</ul><p class="description">' . esc_html__( 'Edits aren’t merged. If a change should stay on the regular page, copy it from here.', 'promo-revert' ) . '</p>';
		}

		echo '</div><div class="pr-card pr-history-card"><h2>' . esc_html__( 'Activity', 'promo-revert' ) . '</h2><p class="description">' . esc_html__( 'Most recent activity first.', 'promo-revert' ) . '</p><ol class="pr-log">';
		foreach ( array_reverse( $campaign['log'] ) as $entry ) {
			echo '<li><time datetime="' . esc_attr( gmdate( 'c', $entry['at'] ) ) . '">' . esc_html( Promo_Revert_Campaigns::format_time( $entry['at'] ) ) . '</time><p>' . esc_html( $entry['message'] ) . '</p></li>';
		}
		if ( ! $campaign['log'] ) { echo '<li>' . esc_html__( 'No activity recorded yet.', 'promo-revert' ) . '</li>'; }
		echo '</ol></div></div>';

		self::render_scope_note();
		if ( $running ) {
			self::render_timing();
		}
		echo '</div>';
	}

	private static function render_review( array $campaign ) {
		$row     = Promo_Revert_Campaigns::read_page( $campaign['page_id'] );
		$current = $row ? $row->snapshot : '';
		$editor  = $campaign['edited_by'] ? get_userdata( $campaign['edited_by'] ) : false;

		echo '<div class="pr-card pr-review">';
		echo '<div class="pr-stepper" aria-label="' . esc_attr__( 'Campaign version state', 'promo-revert' ) . '">';
		echo '<div class="pr-step"><span class="pr-step-num is-indigo">1</span><div><strong>' . esc_html__( 'Regular snapshot', 'promo-revert' ) . '</strong><span>' . esc_html__( 'Saved backup', 'promo-revert' ) . '</span></div></div>';
		echo '<span class="pr-step-arrow" aria-hidden="true">&#8594;</span>';
		echo '<div class="pr-step"><span class="pr-step-num is-green">2</span><div><strong>' . esc_html__( 'Approved sale', 'promo-revert' ) . '</strong><span>' . esc_html( ! empty( $campaign['started_at'] ) ? wp_date( 'M j', $campaign['started_at'] ) : __( 'Launched', 'promo-revert' ) ) . '</span></div></div>';
		echo '<span class="pr-step-arrow is-amber" aria-hidden="true">&#8594;</span>';
		echo '<div class="pr-step is-alert"><span class="pr-step-num is-amber">!</span><div><strong>' . esc_html__( 'Edited live page', 'promo-revert' ) . '</strong><span>' . esc_html( $editor ? $editor->display_name : __( 'Needs decision', 'promo-revert' ) ) . '</span></div></div>';
		echo '</div>';
		echo '<h2>' . esc_html__( 'Review this change', 'promo-revert' ) . '</h2>';
		echo '<p>';
		if ( $editor && $campaign['edited_at'] ) {
			echo esc_html(
				sprintf(
					/* translators: 1: person's name, 2: date and time */
					__( '%1$s edited the live page on %2$s.', 'promo-revert' ),
					$editor->display_name,
					Promo_Revert_Campaigns::format_time( $campaign['edited_at'] )
				)
			) . ' ';
		}
		if ( $campaign['deadline_handled'] ) {
			esc_html_e( 'The end time has passed, so this needs a decision now.', 'promo-revert' );
		} elseif ( Promo_Revert_Campaigns::FALLBACK_KEEP === $campaign['fallback'] ) {
			echo esc_html(
				sprintf(
					/* translators: %s: date and time */
					__( 'If nobody decides by %s, the current page stays live.', 'promo-revert' ),
					Promo_Revert_Campaigns::format_time( $campaign['end_at'] )
				)
			);
		} else {
			echo esc_html(
				sprintf(
					/* translators: %s: date and time */
					__( 'If nobody decides by %s, a copy of the current page is saved and the regular version comes back.', 'promo-revert' ),
					Promo_Revert_Campaigns::format_time( $campaign['end_at'] )
				)
			);
		}
		echo '</p>';

		if ( $campaign['elementor'] ) {
			self::diff_table(
				wp_json_encode( json_decode( $campaign['approved_content'] ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
				wp_json_encode( json_decode( $current ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES )
			);
		} else {
			$old = self::readable( $campaign['approved_content'] );
			$new = self::readable( $current );
			if ( $old === $new ) {
				echo '<p><em>' . esc_html__( 'The text is the same. Only formatting or block settings changed. See the block markup below.', 'promo-revert' ) . '</em></p>';
			} else {
				self::diff_table( $old, $new );
			}
			echo '<details><summary>' . esc_html__( 'Compare block markup', 'promo-revert' ) . '</summary>';
			self::diff_table( $campaign['approved_content'], $current );
			echo '</details>';
		}

		echo '<p class="pr-warning">' . esc_html__( 'Edits aren’t merged. If this change should stay on the regular page, such as a new phone number, add it again after the restore.', 'promo-revert' ) . '</p>';

		echo '<div class="pr-choices">';
		echo '<div>';
		self::action_button( $campaign, 'approve', __( 'Approve the current sale version', 'promo-revert' ), true );
		echo '<p class="description">' . esc_html__( 'Accept the edit and keep the restore time.', 'promo-revert' ) . '</p></div>';
		echo '<div>';
		self::action_button( $campaign, 'restore_now', __( 'Restore the regular version now', 'promo-revert' ), false, __( 'Save a copy of the current page, then restore the regular version now?', 'promo-revert' ) );
		echo '<p class="description">' . esc_html__( 'Save a copy of the current page, then restore.', 'promo-revert' ) . '</p></div>';
		echo '<div>';
		self::action_button( $campaign, 'keep', __( 'Keep the current page', 'promo-revert' ), false, __( 'Keep the current page and cancel the automatic restore?', 'promo-revert' ) );
		echo '<p class="description">' . esc_html__( 'Cancel the automatic restore.', 'promo-revert' ) . '</p></div>';
		echo '</div></div>';
	}

	private static function diff_table( $old, $new ) {
		if ( ! function_exists( 'wp_text_diff' ) ) {
			require_once ABSPATH . WPINC . '/pluggable.php';
		}
		$diff = wp_text_diff(
			$old,
			$new,
			array(
				'title_left'  => __( 'Approved sale version', 'promo-revert' ),
				'title_right' => __( 'Current page', 'promo-revert' ),
			)
		);
		echo $diff ? '<div class="pr-diff-scroll">' . $diff . '</div>' : '<p>' . esc_html__( 'No differences.', 'promo-revert' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_text_diff() escapes its output.
	}

	/** Block markup as plain lines of text, for a diff people can read. */
	private static function readable( $content ) {
		$text = preg_replace( '/<!--.*?-->/s', '', (string) $content );
		$text = preg_replace( '#</(p|h[1-6]|li|div|figure|blockquote|tr|td|th)>|<br\s*/?>#i', "\n", $text );
		$text = wp_strip_all_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$rows = array_filter( array_map( 'trim', explode( "\n", $text ) ), 'strlen' );
		return implode( "\n", $rows );
	}

	private static function render_cache_setting() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$on = (bool) get_option( Promo_Revert_Cache::OPTION_PURGE_ALL, false );
		echo '<section class="pr-card pr-health-card pr-cache-card"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'promo_revert_cache_setting' );
		echo '<input type="hidden" name="action" value="promo_revert_cache_setting">';
		echo '<h3>' . esc_html__( 'Page cache when a sale ends', 'promo-revert' ) . '</h3>';
		echo '<label class="pr-cache-toggle"><input type="checkbox" name="purge_all" value="1"' . checked( $on, true, false ) . '> ' . esc_html__( 'Clear the whole page cache when a sale ends', 'promo-revert' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Some caches keep separate copies of a page opened from a link with tracking parameters, such as ?utm_source= from a newsletter. Clearing only the campaign page doesn’t reach those copies. Turn this on if you link to sales from emails or ads. Your site may load a little slower for a few minutes while the cache refills.', 'promo-revert' ) . '</p>';
		echo '<p><button type="submit" class="button pr-btn-sm">' . esc_html__( 'Save', 'promo-revert' ) . '</button></p>';
		echo '</form></section>';
	}

	private static function render_scope_note() {
		echo '<p class="description pr-scope">' . esc_html__( 'Promo Revert swaps the page’s block content or Elementor widget layout. Page settings, templates, global styles, shared content, and WooCommerce prices and coupons stay outside the campaign.', 'promo-revert' ) . '</p>';
	}

	private static function render_timing() {
		$last = (int) get_option( 'promo_revert_last_tick', 0 );
		echo '<div class="pr-card"><h2>' . esc_html__( 'Timing on this site', 'promo-revert' ) . '</h2><p>';
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			esc_html_e( 'This site uses a server scheduler instead of WP-Cron.', 'promo-revert' );
		} else {
			esc_html_e( 'This site uses WP-Cron, which runs when someone visits. On a quiet site or a late-night deadline, the restore can run late.', 'promo-revert' );
		}
		echo ' ';
		if ( $last ) {
			echo esc_html(
				sprintf(
					/* translators: %s: time since last check, such as "4 mins" */
					__( 'Last scheduler check: %s ago.', 'promo-revert' ),
					human_time_diff( $last )
				)
			);
			if ( time() - $last > 15 * MINUTE_IN_SECONDS ) {
				echo ' <strong>' . esc_html__( 'That’s longer than expected, so check that your scheduler is running.', 'promo-revert' ) . '</strong>';
			}
		} else {
			esc_html_e( 'The scheduler hasn’t checked in yet.', 'promo-revert' );
		}
		echo '</p><p><a href="https://developer.wordpress.org/plugins/cron/hooking-wp-cron-into-the-system-task-scheduler/" target="_blank" rel="noopener">' . esc_html__( 'How to run cron from your server', 'promo-revert' ) . '</a></p></div>';
	}
}
