<?php
namespace BeezyRedirects;

defined( 'ABSPATH' ) || exit;

/**
 * Address helpers. Sources are stored as paths relative to the site's home
 * (so /old-page on a site installed in /blog/ means /blog/old-page).
 */
final class Url {

	/** Path of the home URL without a trailing slash ('' or '/blog'). */
	public static function home_path() {
		$p = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		return rtrim( $p, '/' );
	}

	/**
	 * Turns what a person typed into a stored source: '/path?query'.
	 * A full address on this site keeps only its path and query.
	 *
	 * @param string $raw Input.
	 * @return string
	 */
	public static function to_source( $raw ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return '';
		}
		if ( preg_match( '#^[a-z][a-z0-9+.-]*://#i', $raw ) || 0 === strpos( $raw, '//' ) ) {
			$parts = wp_parse_url( $raw );
			$home  = wp_parse_url( home_url( '/' ) );
			if ( empty( $parts['host'] ) || strtolower( $parts['host'] ) !== strtolower( (string) ( $home['host'] ?? '' ) ) ) {
				return ''; // Another site: cannot be a source here.
			}
			$raw = ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		}
		$raw = preg_replace( '/#.*$/', '', $raw );
		if ( '/' !== substr( $raw, 0, 1 ) ) {
			$raw = '/' . $raw;
		}
		$hp = self::home_path();
		if ( '' !== $hp && ( $raw === $hp || 0 === strpos( $raw, $hp . '/' ) || 0 === strpos( $raw, $hp . '?' ) ) ) {
			$raw = substr( $raw, strlen( $hp ) );
			$raw = '' === $raw || '?' === $raw[0] ? '/' . $raw : $raw;
		}
		return self::strip_controls( $raw );
	}

	public static function strip_controls( $s ) {
		return (string) preg_replace( '/[\x00-\x1F\x7F]/', '', (string) $s );
	}

	/**
	 * Sanitizes the requested address: keeps only characters that can appear
	 * in a URL (percent-encoding and UTF-8 kept), removes control characters,
	 * spaces and < > " ` { } | ^ \.
	 *
	 * @param string $uri Raw REQUEST_URI.
	 * @return string Starts with '/'.
	 */
	public static function clean_request_uri( $uri ) {
		$uri = (string) preg_replace( '/[\x00-\x20\x7F<>"`{}|\\\\^]/', '', (string) $uri );
		$uri = substr( $uri, 0, 2048 );
		return ( '' !== $uri && '/' === $uri[0] ) ? $uri : '/' . ltrim( $uri, '/' );
	}

	/**
	 * The lookup key of a path and query, following the case and
	 * trailing-slash settings: decoded, query keys sorted.
	 *
	 * @param string $path  Path starting with '/'.
	 * @param string $query Query string without '?'.
	 * @return string
	 */
	public static function key( $path, $query = '' ) {
		$path = rawurldecode( (string) $path );
		$path = '' === $path ? '/' : $path;
		$path = (string) preg_replace( '#/{2,}#', '/', $path );
		if ( Settings::get( 'slash' ) && '/' !== $path ) {
			$path = rtrim( $path, '/' );
			$path = '' === $path ? '/' : $path;
		}
		if ( Settings::get( 'case' ) ) {
			$path = function_exists( 'mb_strtolower' ) ? mb_strtolower( $path, 'UTF-8' ) : strtolower( $path );
		}
		$query = self::sort_query( $query );
		return $path . ( '' !== $query ? '?' . $query : '' );
	}

	public static function sort_query( $query ) {
		$query = ltrim( (string) $query, '?' );
		if ( '' === $query ) {
			return '';
		}
		$pairs = array_filter( explode( '&', $query ), 'strlen' );
		sort( $pairs, SORT_STRING );
		return implode( '&', $pairs );
	}

	/** Key of a stored source. */
	public static function source_key( $source ) {
		$q = strpos( $source, '?' );
		return false === $q ? self::key( $source ) : self::key( substr( $source, 0, $q ), substr( $source, $q + 1 ) );
	}

	/**
	 * The current request as [ path relative to home, query ].
	 *
	 * @return array{0:string,1:string}
	 */
	public static function request() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? self::clean_request_uri( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by clean_request_uri(); sanitize_text_field() would strip %-encoded characters the rules must match.
		$q    = strpos( $uri, '?' );
		$path = false === $q ? $uri : substr( $uri, 0, $q );
		$qs   = false === $q ? '' : substr( $uri, $q + 1 );
		$path = self::to_source( '' === $path ? '/' : $path );
		return array( $path, $qs );
	}

	/**
	 * A target as a full address. '/x' targets are on this site.
	 *
	 * @param string $target Stored target.
	 * @return string
	 */
	public static function absolute( $target ) {
		$target = trim( (string) $target );
		if ( '' === $target ) {
			return '';
		}
		if ( preg_match( '#^https?://#i', $target ) ) {
			return $target;
		}
		if ( 0 === strpos( $target, '//' ) ) {
			return set_url_scheme( $target );
		}
		return home_url( '/' === $target[0] ? $target : '/' . $target );
	}

	/**
	 * The source key of a target on this site, or '' for other sites.
	 *
	 * @param string $target Stored target.
	 * @return string
	 */
	public static function internal_key( $target ) {
		$abs  = self::absolute( $target );
		$home = wp_parse_url( home_url( '/' ) );
		$p    = wp_parse_url( $abs );
		if ( empty( $p['host'] ) || strtolower( $p['host'] ) !== strtolower( (string) ( $home['host'] ?? '' ) ) ) {
			return '';
		}
		return self::source_key( self::to_source( $abs ) );
	}

	/**
	 * Checks a target. Allowed: a path on this site or an http(s) address.
	 *
	 * @param string $target Input.
	 * @return string|\WP_Error Clean target.
	 */
	public static function clean_target( $target ) {
		$target = self::strip_controls( trim( (string) $target ) );
		if ( '' === $target ) {
			return '';
		}
		if ( preg_match( '#^https?://#i', $target ) ) {
			$clean = esc_url_raw( $target, array( 'http', 'https' ) );
			if ( '' === $clean || ! wp_parse_url( $clean, PHP_URL_HOST ) ) {
				return new \WP_Error( 'beezy_redirects_target', __( 'The destination is not a valid web address.', 'beezy-redirects' ) );
			}
			return $clean;
		}
		if ( preg_match( '#^[a-z][a-z0-9+.-]*:#i', $target ) || 0 === strpos( $target, '//' ) ) {
			return new \WP_Error( 'beezy_redirects_target', __( 'Use a path on this site, such as /new-page/, or an address starting with https://.', 'beezy-redirects' ) );
		}
		if ( '/' !== $target[0] ) {
			$target = '/' . $target;
		}
		// Keep $1 style references and URL characters; encode the rest (spaces, accents).
		return implode( '/', array_map( array( __CLASS__, 'encode_segment' ), explode( '/', $target ) ) );
	}

	public static function encode_segment( $seg ) {
		return (string) preg_replace_callback(
			'#[^A-Za-z0-9\-._~:?\#\[\]@!$&\'()*+,;=%]#u',
			static function ( $m ) {
				return rawurlencode( $m[0] );
			},
			$seg
		);
	}
}
