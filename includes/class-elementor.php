<?php
defined( 'ABSPATH' ) || exit;

/** Adapts Elementor's page-local widget layout to the campaign lifecycle. */
class Promo_Revert_Elementor {
	const MODE = '_elementor_edit_mode';
	const DATA = '_elementor_data';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_support' ), 20 );
		add_action( 'elementor/document/after_save', array( __CLASS__, 'after_save' ) );
		add_filter( 'elementor/document/urls/preview', array( __CLASS__, 'editor_preview_url' ), 10, 2 );
	}

	public static function register_support() {
		if ( did_action( 'elementor/loaded' ) ) {
			add_post_type_support( Promo_Revert_Post_Types::SALE, 'elementor' );
			// Elementor's editor iframe needs to query this private document.
			$id = isset( $_GET['elementor-preview'] ) ? absint( $_GET['elementor-preview'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only Elementor iframe routing; edit_post is checked below before allowing the private document query.
			if ( $id && isset( $_GET['p'] ) && $id === absint( $_GET['p'] ) && // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only preview; matching document ID, post type and edit_post capability are required.
				Promo_Revert_Post_Types::SALE === get_post_type( $id ) && current_user_can( 'edit_post', $id ) ) {
				get_post_type_object( Promo_Revert_Post_Types::SALE )->publicly_queryable = true;
			}
		}
	}

	public static function editor_preview_url( $url, $document ) {
		$id = $document->get_main_id();
		if ( Promo_Revert_Post_Types::SALE !== get_post_type( $id ) ) {
			return $url;
		}
		return add_query_arg(
			array( 'post_type' => Promo_Revert_Post_Types::SALE, 'p' => $id, 'elementor-preview' => $id, 'ver' => time() ),
			home_url( '/' )
		);
	}

	public static function is_layout( $id ) {
		return 'builder' === get_post_meta( $id, self::MODE, true );
	}

	public static function valid( $layout ) {
		return is_string( $layout ) && is_array( json_decode( $layout ) );
	}

	public static function edit_link( $id ) {
		$link = get_edit_post_link( $id, 'raw' );
		if ( $link && self::is_layout( $id ) && did_action( 'elementor/loaded' ) ) {
			return add_query_arg( 'action', 'elementor', $link );
		}
		return $link;
	}

	public static function after_save( $document ) {
		$id = $document->get_post()->ID;
		Promo_Revert_Watcher::sync_page( $id );
	}

	/** Update the existing layout only if neither the page nor its layout has changed. */
	public static function replace( $id, $expected, $layout ) {
		global $wpdb;
		if ( ! self::valid( $layout ) || ! self::valid( $expected->layout ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- atomic compare-and-swap prevents overwriting concurrent edits; the metadata API cannot express these conditions, and clean_post_cache() runs after success.
		$rows = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta} AS layout
				 INNER JOIN {$wpdb->posts} AS page ON page.ID = layout.post_id
				 INNER JOIN {$wpdb->postmeta} AS mode ON mode.post_id = page.ID AND mode.meta_key = %s AND mode.meta_value = 'builder'
				 SET layout.meta_value = %s
				 WHERE page.ID = %d AND page.post_status = 'publish' AND page.post_modified_gmt = %s
				   AND BINARY page.post_content = BINARY %s AND layout.meta_key = %s AND BINARY layout.meta_value = BINARY %s",
				self::MODE,
				$layout,
				$id,
				$expected->post_modified_gmt,
				$expected->post_content,
				self::DATA,
				$expected->layout
			)
		);
		if ( 1 !== $rows ) {
			return false;
		}

		clean_post_cache( $id );
		delete_post_meta( $id, '_elementor_element_cache' );
		try {
			if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
				\Elementor\Core\Files\CSS\Post::create( $id )->delete();
			}
		} catch ( Throwable $error ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'Promo Revert: Elementor cache invalidation failed: ' . $error->getMessage() );
		}
		return true;
	}
}
