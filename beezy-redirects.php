<?php
/**
 * Plugin Name:       Beezy Redirects
 * Plugin URI:        https://beezycode.com/product/beezy-redirects/
 * Description:       Redirects and 404 errors in one clear screen: 301, 302, 307, 308 and 410 rules, wildcards and regex with a live tester, automatic redirects when a slug changes, a 404 log with suggested pages, chain and loop repair, and imports from other redirect plugins.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            BeezyCode
 * Author URI:        https://beezycode.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       beezy-redirects
 *
 * @package BeezyRedirects
 */

defined( 'ABSPATH' ) || exit;

define( 'BEEZY_REDIRECTS_VERSION', '1.0.0' );
define( 'BEEZY_REDIRECTS_FILE', __FILE__ );
define( 'BEEZY_REDIRECTS_PATH', plugin_dir_path( __FILE__ ) );

spl_autoload_register(
	static function ( $class ) {
		if ( 0 !== strpos( $class, 'BeezyRedirects\\' ) ) {
			return;
		}
		$file = BEEZY_REDIRECTS_PATH . 'includes/class-' . strtolower( str_replace( '_', '-', substr( $class, 15 ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'BeezyRedirects\\Store', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'BeezyRedirects\\Log', 'unschedule' ) );

add_action(
	'plugins_loaded',
	static function () {
		\BeezyRedirects\Store::maybe_upgrade();
		\BeezyRedirects\Redirector::init();
		\BeezyRedirects\Log::init();
		\BeezyRedirects\Auto::init();
		\BeezyRedirects\Suggest::init();
		\BeezyRedirects\Rest::init();
		if ( is_admin() ) {
			\BeezyRedirects\Admin::init();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\BeezyRedirects\Cli::init();
		}
		do_action( 'beezy_redirects_loaded' );
	}
);
