<?php
defined( 'ABSPATH' ) || exit;

/**
 * Two private post types:
 *  - promo_revert_camp: the campaign record. Everything lives in its meta, including snapshots, so that
 *    pruning WordPress revisions can never break a restore.
 *  - promo_revert_sale: an editable block-editor document, used for the sale version and for saved copies
 *    of edits that a restore replaced.
 */
class Promo_Revert_Post_Types {

	const CAMPAIGN = 'promo_revert_camp';
	const SALE     = 'promo_revert_sale';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
	}

	public static function register() {
		register_post_type(
			self::CAMPAIGN,
			array(
				'label'           => __( 'Promo campaigns', 'promo-revert' ),
				'public'          => false,
				'show_ui'         => false,
				'show_in_rest'    => false,
				'rewrite'         => false,
				'query_var'       => false,
				'supports'        => array( 'title' ),
				'capability_type' => 'page',
				'map_meta_cap'    => true,
			)
		);

		register_post_type(
			self::SALE,
			array(
				'labels'          => array(
					'name'          => __( 'Sale versions', 'promo-revert' ),
					'singular_name' => __( 'Sale version', 'promo-revert' ),
					'edit_item'     => __( 'Edit sale version', 'promo-revert' ),
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => false,
				'show_in_rest'    => true,
				'rest_base'       => 'promo-revert-sales',
				'rewrite'         => false,
				'query_var'       => false,
				'supports'        => array( 'title', 'editor', 'revisions' ),
				'capability_type' => 'page',
				'map_meta_cap'    => true,
			)
		);
	}
}
