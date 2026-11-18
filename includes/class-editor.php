<?php
defined( 'ABSPATH' ) || exit;

/** Loads the block editor sidebar on pages and on sale documents. */
class Promo_Revert_Editor {

	public static function init() {
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue' ) );
		add_action( 'elementor/editor/after_enqueue_scripts', array( __CLASS__, 'enqueue_elementor' ) );
	}

	/** A read-only deep link: opening setup never captures or publishes a page. */
	public static function setup_url( $page_id ) {
		$url = Promo_Revert_Elementor::edit_link( $page_id );
		return $url ? add_query_arg( 'promo_revert', '1', $url ) : '';
	}

	public static function enqueue_elementor() {
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only editor asset routing; publish_pages and edit_post are checked below.
		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_type, array( 'page', Promo_Revert_Post_Types::SALE ), true ) ||
			! current_user_can( 'publish_pages' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		wp_enqueue_script(
			'promo-revert-editor',
			PROMO_REVERT_URL . 'assets/js/editor.js',
			array( 'wp-element', 'wp-components', 'wp-data', 'wp-api-fetch', 'wp-i18n', 'wp-hooks' ),
			PROMO_REVERT_VERSION . '.' . filemtime( PROMO_REVERT_DIR . 'assets/js/editor.js' ),
			true
		);
		wp_set_script_translations( 'promo-revert-editor', 'promo-revert' );
		wp_enqueue_style( 'wp-components' );
		wp_enqueue_style( 'dashicons' );
		wp_enqueue_style( 'promo-revert-editor', PROMO_REVERT_URL . 'assets/css/editor.css', array(), PROMO_REVERT_VERSION . '.' . filemtime( PROMO_REVERT_DIR . 'assets/css/editor.css' ) );
		$config = self::data( $post->post_type, $post );
		$config['elementor'] = true;
		$config['postId'] = $post_id;
		$config['title'] = promo_revert_is_pro() ? __( 'Promo Revert Pro', 'promo-revert' ) : __( 'Promo Revert', 'promo-revert' );
		wp_add_inline_script(
			'promo-revert-editor',
			'wp.apiFetch.use(wp.apiFetch.createRootURLMiddleware(' . wp_json_encode( esc_url_raw( rest_url() ) ) . '));' .
			'wp.apiFetch.use(wp.apiFetch.createNonceMiddleware(' . wp_json_encode( wp_create_nonce( 'wp_rest' ) ) . '));' .
			'window.PromoRevertEditor = ' . wp_json_encode( $config ) . ';',
			'before'
		);
	}

	public static function enqueue() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base || ! in_array( $screen->post_type, array( 'page', Promo_Revert_Post_Types::SALE ), true ) ) {
			return;
		}
		if ( ! current_user_can( 'publish_pages' ) ) {
			return;
		}

		wp_enqueue_script(
			'promo-revert-editor',
			PROMO_REVERT_URL . 'assets/js/editor.js',
			array( 'wp-plugins', 'wp-edit-post', 'wp-editor', 'wp-element', 'wp-components', 'wp-data', 'wp-api-fetch', 'wp-i18n', 'wp-hooks', 'wp-notices' ),
			PROMO_REVERT_VERSION . '.' . filemtime( PROMO_REVERT_DIR . 'assets/js/editor.js' ),
			true
		);
		wp_set_script_translations( 'promo-revert-editor', 'promo-revert' );
		wp_enqueue_style( 'promo-revert-editor', PROMO_REVERT_URL . 'assets/css/editor.css', array(), PROMO_REVERT_VERSION . '.' . filemtime( PROMO_REVERT_DIR . 'assets/css/editor.css' ) );

		wp_add_inline_script(
			'promo-revert-editor',
			'window.PromoRevertEditor = ' . wp_json_encode( self::data( $screen->post_type ) ) . ';',
			'before'
		);
	}

	private static function data( $post_type, $post = null ) {
		$data = array(
			'postType' => $post_type,
			'pollMs'   => 60000,
			'sale'     => null,
			'openPanel' => isset( $_GET['promo_revert'] ) && '1' === $_GET['promo_revert'], // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only UI preference; opening setup never captures, publishes or changes a campaign.
		);

		$post = $post ? $post : get_post();
		$data['postId'] = $post ? (int) $post->ID : 0;
		if ( $post && Promo_Revert_Post_Types::SALE === $post_type ) {
			$campaign = Promo_Revert_Campaigns::get( (int) get_post_meta( $post->ID, Promo_Revert_Campaigns::META_PREFIX . 'campaign_id', true ) );
			if ( $campaign ) {
				$data['sale'] = array(
					'kind'       => (string) get_post_meta( $post->ID, Promo_Revert_Campaigns::META_PREFIX . 'kind', true ),
					'pageTitle'  => get_the_title( $campaign['page_id'] ),
					'pageUrl'    => Promo_Revert_Elementor::edit_link( $campaign['page_id'] ),
					'setupUrl'   => self::setup_url( $campaign['page_id'] ),
					'previewUrl' => Promo_Revert_Watcher::preview_url( $campaign ),
					'recordUrl'  => Promo_Revert_Notifier::review_url( $campaign ),
					'draft'      => in_array( $campaign['status'], Promo_Revert_Campaigns::pre_start_statuses(), true ),
				);
			}
		}
		return $data;
	}
}
