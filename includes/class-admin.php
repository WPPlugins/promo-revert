<?php
defined( 'ABSPATH' ) || exit;

/** Promo Revert admin screens: the campaign list, the campaign record and the review screen. */
class Promo_Revert_Admin {

	const SLUG = 'promo-revert';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_promo_revert_action', array( __CLASS__, 'handle_action' ) );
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
		add_menu_page( __( 'Promo Revert', 'promo-revert' ), $title, 'publish_pages', self::SLUG, array( __CLASS__, 'render' ), 'dashicons-megaphone' );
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
		foreach ( $campaigns as $campaign ) {
			$is_active = in_array( $campaign['status'], Promo_Revert_Campaigns::active_statuses(), true );
			$is_history = in_array( $campaign['status'], array( Promo_Revert_Campaigns::STATUS_RESTORED, Promo_Revert_Campaigns::STATUS_KEPT ), true );
			$matches = array( 'all' => true, 'active' => $is_active, 'review' => Promo_Revert_Campaigns::STATUS_REVIEW === $campaign['status'], 'history' => $is_history );
			foreach ( $matches as $key => $match ) { if ( $match ) { ++$counts[ $key ]; } }
			if ( $matches[ $filter ] ) { $visible[] = $campaign; }
		}
		$limited = count( $campaigns ) >= 100;
		if ( $limited && 'all' !== $filter ) {
			$statuses = 'active' === $filter ? Promo_Revert_Campaigns::active_statuses() : ( 'review' === $filter ? array( Promo_Revert_Campaigns::STATUS_REVIEW ) : array( Promo_Revert_Campaigns::STATUS_RESTORED, Promo_Revert_Campaigns::STATUS_KEPT ) );
			$visible = Promo_Revert_Campaigns::query( $statuses, 100, $search, $options );
		}
		echo '<div class="pr-list-header"><div><h1>' . esc_html__( 'Promo Revert', 'promo-revert' ) . '</h1><p>' . esc_html__( 'Manage your promotions and the pages that come back when they end.', 'promo-revert' ) . '</p></div><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&create=1' ) ) . '">' . esc_html__( 'Create promo', 'promo-revert' ) . '</a></div>';

		do_action( 'promo_revert_list_top' );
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
		echo '</tbody></table></div>';

		if ( ! promo_revert_is_pro() ) {
			echo '<p class="description">' . esc_html__( 'Running recurring sales or several pages at once?', 'promo-revert' ) . ' <a href="' . esc_url( (string) apply_filters( 'promo_revert_upgrade_url', 'https://persjay.com/plugins/promo-revert/' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'See Promo Revert Pro', 'promo-revert' ) . '</a></p>';
		}
	}

	private static function render_page_picker() {
		$search = isset( $_GET['page_search'] ) && is_string( $_GET['page_search'] ) ? sanitize_text_field( wp_unslash( $_GET['page_search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- sanitized read-only page search; render() checks publish_pages.
		$number = isset( $_GET['page_number'] ) ? max( 1, absint( $_GET['page_number'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- validated read-only pagination; render() checks publish_pages.
		$args = array( 'post_type' => 'page', 'post_status' => array( 'publish', 'draft', 'pending' ), 'posts_per_page' => 20, 'paged' => $number, 'orderby' => 'title', 'order' => 'ASC', 's' => $search, 'search_columns' => array( 'post_title' ) );
		if ( ! current_user_can( 'edit_others_pages' ) ) { $args['author'] = get_current_user_id(); }
		$pages = new WP_Query( $args );
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">&larr; ' . esc_html__( 'All campaigns', 'promo-revert' ) . '</a></p>';
		echo '<h1>' . esc_html__( 'Create promo', 'promo-revert' ) . '</h1><p>' . esc_html__( 'Choose a page to open promo setup in its editor. Nothing is saved or published until you choose to do so.', 'promo-revert' ) . '</p>';
		echo '<form class="pr-page-search" method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="create" value="1">';
		echo '<label for="pr-page-search">' . esc_html__( 'Find a page', 'promo-revert' ) . '</label><div class="pr-list-search"><input type="search" id="pr-page-search" name="page_search" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Search page titles', 'promo-revert' ) . '"><button class="button" type="submit">' . esc_html__( 'Search', 'promo-revert' ) . '</button>';
		if ( '' !== $search ) { echo '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&create=1' ) ) . '">' . esc_html__( 'Clear search', 'promo-revert' ) . '</a>'; }
		echo '</div></form><div class="pr-table-scroll"><table class="widefat striped pr-page-picker"><thead><tr><th scope="col">' . esc_html__( 'Page', 'promo-revert' ) . '</th><th scope="col">' . esc_html__( 'Status', 'promo-revert' ) . '</th><th scope="col">' . esc_html__( 'Action', 'promo-revert' ) . '</th></tr></thead><tbody>';
		$shown = 0;
		foreach ( $pages->posts as $post ) {
			$action = self::page_action( $post );
			if ( ! $action ) { continue; }
			++$shown;
			$title = get_the_title( $post->ID );
			if ( '' === trim( $title ) ) { $title = __( '(Untitled page)', 'promo-revert' ); }
			$status = get_post_status_object( $post->post_status );
			echo '<tr><td><strong>' . esc_html( $title ) . '</strong><span class="pr-list-meta">' . esc_html( sprintf( /* translators: %d: page ID */ __( 'Page #%d', 'promo-revert' ), $post->ID ) ) . '</span></td><td>' . esc_html( $status ? $status->label : $post->post_status ) . '</td><td><a class="button" href="' . esc_url( $action['url'] ) . '" aria-label="' . esc_attr( sprintf( /* translators: 1: action name, 2: page title */ __( '%1$s for %2$s', 'promo-revert' ), $action['label'], $title ) ) . '">' . esc_html( $action['label'] ) . '</a></td></tr>';
		}
		if ( ! $shown ) { echo '<tr><td colspan="3">' . esc_html__( 'No editable pages found. Try another title or choose another results page.', 'promo-revert' ) . '</td></tr>'; }
		echo '</tbody></table></div>';
		$base = admin_url( 'admin.php?page=' . self::SLUG . '&create=1&page_search=' . rawurlencode( $search ) );
		$links = paginate_links( array( 'base' => $base . '&page_number=%#%', 'current' => $number, 'total' => $pages->max_num_pages, 'type' => 'list' ) );
		if ( $links ) { echo '<nav class="pr-picker-pagination" aria-label="' . esc_attr__( 'Page search results', 'promo-revert' ) . '">' . wp_kses_post( $links ) . '</nav>'; }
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

		echo '<div class="pr-record">';
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">&larr; ' . esc_html__( 'All campaigns', 'promo-revert' ) . '</a></p>';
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
			'ok'      => __( 'Shows the regular version', 'promo-revert' ),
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

		echo '<div class="pr-card pr-review"><h2>' . esc_html__( 'Review this change', 'promo-revert' ) . '</h2>';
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
		echo $diff ? $diff : '<p>' . esc_html__( 'No differences.', 'promo-revert' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_text_diff() escapes its output.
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
