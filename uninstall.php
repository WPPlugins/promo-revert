<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Removes this plugin's data. If a sale is still running on a site, that site's campaign data is kept,
 * because it holds the only plugin copy of the regular page.
 */
function promo_revert_uninstall_site() {
	wp_clear_scheduled_hook( 'promo_revert_tick' );
	$running = get_option( 'promo_revert_running_pages', array() );
	delete_option( 'promo_revert_next_due' );
	delete_option( 'promo_revert_last_tick' );
	delete_option( 'promo_revert_purge_all_on_restore' );
	if ( $running ) {
		return;
	}
	delete_option( 'promo_revert_running_pages' );

	$ids = get_posts(
		array(
			'post_type'      => array( 'promo_revert_camp', 'promo_revert_sale' ),
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
		)
	);
	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 1000 ) ) as $promo_revert_site ) {
		switch_to_blog( $promo_revert_site );
		promo_revert_uninstall_site();
		restore_current_blog();
	}
} else {
	promo_revert_uninstall_site();
}

// Notice dismissals are user meta, which is shared by every site on a network.
delete_metadata( 'user', 0, 'promo_revert_dismissed_notices', '', true );
