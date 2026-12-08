<?php
namespace BeezyRedirects;

defined( 'ABSPATH' ) || exit;

/**
 * Sends visitors on: runs early on every front-end request.
 */
final class Redirector {

	/** @var array|null Rule with a 410/451 answer, served at template_redirect. */
	private static $gone = null;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'run' ), 1 );
		add_action( 'template_redirect', array( __CLASS__, 'serve_gone' ), 0 );
	}

	/** Requests that never go through the rules. */
	public static function skip() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return true;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return true; // A redirect would drop the data of a form.
		}
		list( $path ) = Url::request();
		$rest         = '/' . rest_get_url_prefix() . '/';
		if ( 0 === strpos( $path . '/', $rest ) || preg_match( '#^/(wp-login\.php|wp-admin/|wp-cron\.php|xmlrpc\.php|wp-json/)#', $path ) ) {
			return true;
		}
		return (bool) apply_filters( 'beezy_redirects_skip', false, $path );
	}

	public static function run() {
		if ( self::skip() ) {
			return;
		}
		list( $path, $query ) = Url::request();
		$found                = Matcher::find( $path, $query );
		$found                = apply_filters( 'beezy_redirects_match', $found, $path, $query );
		if ( ! $found ) {
			return;
		}
		list( $rule, $m ) = $found;

		if ( $rule['code'] >= 400 ) {
			self::$gone = $rule;
			self::count( $rule );
			return;
		}
		$to = Matcher::destination( $rule, $m, $query );
		if ( '' === $to ) {
			return;
		}
		$here = Url::key( $path, $query );
		if ( Url::internal_key( $to ) === $here ) {
			return; // Same address: never loop.
		}
		self::count( $rule );
		do_action( 'beezy_redirects_redirect', $rule, $to );
		header( 'Cache-Control: no-cache, must-revalidate, max-age=0' );
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Destinations on other sites are set on purpose by an administrator.
		wp_redirect( $to, $rule['code'], 'Beezy Redirects' );
		exit;
	}

	private static function count( array $rule ) {
		if ( Settings::get( 'count' ) ) {
			Store::hit( $rule['id'] );
		}
	}

	/** 410 Gone and 451 answers use the theme's 404 page with the right status. */
	public static function serve_gone() {
		if ( ! self::$gone ) {
			return;
		}
		global $wp_query;
		$wp_query->set_404();
		status_header( self::$gone['code'] );
		nocache_headers();
		Log::$skip = true;
	}
}
