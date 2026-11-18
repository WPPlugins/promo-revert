<?php
defined( 'ABSPATH' ) || exit;

/**
 * Asks known page caches to drop one page. Any other cache can hook promo_revert_purge_page.
 * Most caching plugins also purge on save_post, which each page write fires.
 */
class Promo_Revert_Cache {

	public static function purge( $page_id ) {
		$page_id = (int) $page_id;

		if ( function_exists( 'wp_cache_post_change' ) ) {
			wp_cache_post_change( $page_id ); // WP Super Cache.
		}
		if ( function_exists( 'w3tc_flush_post' ) ) {
			w3tc_flush_post( $page_id ); // W3 Total Cache.
		}
		if ( function_exists( 'rocket_clean_post' ) ) {
			rocket_clean_post( $page_id ); // WP Rocket.
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache( get_permalink( $page_id ) ); // SiteGround Optimizer.
		}
		do_action( 'litespeed_purge_post', $page_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's documented purge hook; the third-party hook name must be preserved.
		do_action( 'promo_revert_purge_page', $page_id );
	}
}
