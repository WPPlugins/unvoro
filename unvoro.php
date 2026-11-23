<?php
/**
 * Plugin Name:       Unvoro
 * Plugin URI:        https://unvoro.com/wordpress
 * Description:        Publish AI-generated, SEO-optimized blog posts from Unvoro straight to WordPress — with meta description, Open Graph, Twitter cards, canonical, JSON-LD and featured image applied automatically.
 * Version:           1.6.0
 * Requires at least: 5.6
 * Requires PHP:      7.4
 * Author:            Unvoro
 * Author URI:        https://unvoro.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       unvoro
 * Domain Path:       /languages
 *
 * @package Unvoro
 */

// No direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'UNVORO_VERSION', '1.6.0' );
define( 'UNVORO_FILE', __FILE__ );
define( 'UNVORO_DIR', plugin_dir_path( __FILE__ ) );
define( 'UNVORO_URL', plugin_dir_url( __FILE__ ) );
define( 'UNVORO_REST_NAMESPACE', 'unvoro/v1' );

require_once UNVORO_DIR . 'includes/class-unvoro-auth.php';
require_once UNVORO_DIR . 'includes/class-unvoro-seo.php';
require_once UNVORO_DIR . 'includes/class-unvoro-publisher.php';
require_once UNVORO_DIR . 'includes/class-unvoro-rest.php';
require_once UNVORO_DIR . 'includes/class-unvoro-fixes.php';
require_once UNVORO_DIR . 'includes/class-unvoro-recommendations.php';
require_once UNVORO_DIR . 'includes/class-unvoro-native-lead.php';
require_once UNVORO_DIR . 'includes/class-unvoro-landing.php';
require_once UNVORO_DIR . 'includes/class-unvoro-theme-styles.php';
require_once UNVORO_DIR . 'includes/class-unvoro-admin.php';
require_once UNVORO_DIR . 'includes/class-unvoro-connector.php';

/**
 * On activation, mint an API key (once) so the site is connectable immediately,
 * and seed default publishing options.
 */
function unvoro_activate() {
	Unvoro_Auth::maybe_generate_key();

	$defaults = array(
		'default_status'   => 'publish',
		'default_author'   => 0, // 0 → resolved to first admin at publish time.
		'default_category' => 0,
		'render_head'      => 'auto', // auto = only when no other SEO plugin is active.
	);
	$existing = get_option( 'unvoro_settings', array() );
	update_option( 'unvoro_settings', wp_parse_args( $existing, $defaults ) );
}
register_activation_hook( __FILE__, 'unvoro_activate' );

/**
 * Boot the plugin once all plugins are loaded (so SEO-plugin detection is reliable).
 */
function unvoro_boot() {
	Unvoro_Connector::instance();
}
add_action( 'plugins_loaded', 'unvoro_boot' );
