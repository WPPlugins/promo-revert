<?php
defined( 'ABSPATH' ) || exit;

/**
 * Asks known page caches to drop one page. Any other cache can hook promo_revert_purge_page.
 * Most caching plugins also purge on save_post, which each page write fires.
 *
 * Some caches keep separate copies of a page opened with a query string, such as a
 * ?utm_source= link from a newsletter, and a single-URL purge doesn't reach them.
 * When the "clear the whole page cache when a sale ends" setting is on, a restore
 * also empties the whole page cache. Any other cache can hook promo_revert_purge_all.
 */
class Promo_Revert_Cache {

	const OPTION_PURGE_ALL = 'promo_revert_purge_all_on_restore';

	public static function init() {
		add_action( 'promo_revert_restored', array( __CLASS__, 'after_restore' ), 5 );
	}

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

	/** Whether a restore should also empty the whole page cache. Off by default. */
	public static function purge_all_on_restore() {
		return (bool) apply_filters( 'promo_revert_purge_all_on_restore', (bool) get_option( self::OPTION_PURGE_ALL, false ) );
	}

	/** Empties the whole page cache of every supported caching plugin. */
	public static function purge_all() {
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache(); // WP Super Cache.
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all(); // W3 Total Cache.
		}
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain(); // WP Rocket.
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache(); // SiteGround Optimizer: with no URL it clears the whole page cache. sg_cachepress_purge_everything() would also flush Memcached and minified assets, which a sale ending doesn't need.
		}
		do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's documented purge hook; the third-party hook name must be preserved.
		do_action( 'promo_revert_purge_all' );
	}

	/** Runs after the regular version is back. The page itself was already purged. */
	public static function after_restore( $campaign_id ) {
		if ( ! self::purge_all_on_restore() ) {
			return;
		}
		self::purge_all();
		Promo_Revert_Campaigns::set_meta( $campaign_id, 'purged_all', 1 );
		Promo_Revert_Campaigns::log( $campaign_id, __( 'The whole page cache was cleared, including copies of links with tracking parameters.', 'promo-revert' ) );
	}
}
