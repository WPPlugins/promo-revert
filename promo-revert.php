<?php
/**
 * Plugin Name:       Promo Revert – Schedule Sale Page Changes & Auto-Revert
 * Plugin URI:        https://persjay.com/plugins/promo-revert/
 * Description:       Put a sale page live and set when the regular page comes back. If someone edits the sale page, see what changed and keep a copy of their work.
 * Version:           1.0.5
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Jaypee Peros
 * Author URI:        https://persjay.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       promo-revert
 */

defined( 'ABSPATH' ) || exit;

define( 'PROMO_REVERT_VERSION', '1.0.5' );
define( 'PROMO_REVERT_FILE', __FILE__ );
define( 'PROMO_REVERT_DIR', plugin_dir_path( __FILE__ ) );
define( 'PROMO_REVERT_URL', plugin_dir_url( __FILE__ ) );

/**
 * Is the Pro add-on licensed and active? Promo Revert Pro hooks this filter.
 * Pro features are registered by the Pro plugin, not by this one.
 */
function promo_revert_is_pro() {
	return (bool) apply_filters( 'promo_revert_is_pro', false );
}

require_once PROMO_REVERT_DIR . 'includes/class-post-types.php';
require_once PROMO_REVERT_DIR . 'includes/class-elementor.php';
require_once PROMO_REVERT_DIR . 'includes/class-campaigns.php';
require_once PROMO_REVERT_DIR . 'includes/class-cache.php';
require_once PROMO_REVERT_DIR . 'includes/class-notifier.php';
require_once PROMO_REVERT_DIR . 'includes/class-scheduler.php';
require_once PROMO_REVERT_DIR . 'includes/class-watcher.php';
require_once PROMO_REVERT_DIR . 'includes/class-rest.php';
require_once PROMO_REVERT_DIR . 'includes/class-editor.php';
require_once PROMO_REVERT_DIR . 'includes/class-admin.php';

Promo_Revert_Post_Types::init();
Promo_Revert_Elementor::init();
Promo_Revert_Cache::init();
Promo_Revert_Scheduler::init();
Promo_Revert_Watcher::init();
Promo_Revert_REST::init();
Promo_Revert_Editor::init();
Promo_Revert_Admin::init();

register_deactivation_hook( __FILE__, array( 'Promo_Revert_Scheduler', 'on_deactivate' ) );
