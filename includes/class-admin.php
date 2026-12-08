<?php
namespace BeezyRedirects;

defined( 'ABSPATH' ) || exit;

/**
 * The Redirects screen (drawn by assets/admin.js).
 */
final class Admin {

	const SLUG = 'beezy-redirects';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( BEEZY_REDIRECTS_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
	}

	public static function cap() {
		return (string) apply_filters( 'beezy_redirects_capability', 'manage_options' );
	}

	public static function url( $tab = '' ) {
		return admin_url( 'admin.php?page=' . self::SLUG ) . ( '' !== $tab ? '#' . $tab : '' );
	}

	public static function asset( $file ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin file, printed inline.
		return (string) file_get_contents( BEEZY_REDIRECTS_PATH . 'assets/' . $file );
	}

	public static function icon() {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" fill-rule="evenodd" d="M10 1.2l7.6 4.4v8.8L10 18.8l-7.6-4.4V5.6zM5 7.2h5.2V5.3l3.6 2.9-3.6 2.9V9.2H6.8v3H5zm10 5.6H9.8v1.9l-3.6-2.9 3.6-2.9v1.9h3.4v-3H15z"/></svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Menu icon.
	}

	public static function menu() {
		$hook = add_menu_page( __( 'Redirects', 'beezy-redirects' ), __( 'Redirects', 'beezy-redirects' ), self::cap(), self::SLUG, array( __CLASS__, 'page' ), self::icon(), 82 );
		add_action( 'load-' . $hook, array( __CLASS__, 'assets' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Open', 'beezy-redirects' ) . '</a>' );
		return $links;
	}

	public static function assets() {
		add_action(
			'admin_enqueue_scripts',
			static function () {
				wp_register_style( 'beezy-redirects-admin', false, array(), BEEZY_REDIRECTS_VERSION );
				wp_add_inline_style( 'beezy-redirects-admin', self::asset( 'admin.css' ) );
				wp_enqueue_style( 'beezy-redirects-admin' );
				wp_register_script( 'beezy-redirects-admin', false, array( 'wp-api-fetch', 'wp-i18n', 'wp-hooks' ), BEEZY_REDIRECTS_VERSION, true );
				wp_add_inline_script( 'beezy-redirects-admin', self::asset( 'admin.js' ) );
				wp_enqueue_script( 'beezy-redirects-admin' );
				wp_set_script_translations( 'beezy-redirects-admin', 'beezy-redirects' );
				do_action( 'beezy_redirects_admin_assets' );
			}
		);
	}

	public static function page() {
		echo '<div class="wrap bzr" id="beezy-redirects-app"><h1 class="screen-reader-text">' . esc_html__( 'Redirects', 'beezy-redirects' ) . '</h1><p class="bzr-loading">' . esc_html__( 'Loading…', 'beezy-redirects' ) . '</p></div>';
	}

	public static function notices() {
		$screen = get_current_screen();
		if ( ! $screen || false === strpos( (string) $screen->id, self::SLUG ) || get_option( 'permalink_structure' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html__( 'Your site uses plain permalinks (?p=123). Redirects work, but addresses with a path only exist with another permalink structure.', 'beezy-redirects' ),
			esc_url( admin_url( 'options-permalink.php' ) ),
			esc_html__( 'Permalink settings', 'beezy-redirects' )
		);
	}
}
