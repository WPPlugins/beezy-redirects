<?php
namespace BeezyRedirects;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin settings (one option per site).
 */
final class Settings {

	const OPTION = 'beezy_redirects_settings';

	const CODES = array( 301, 302, 307, 308, 410, 451 );

	public static function defaults() {
		return array(
			'default_code' => 301,
			'case'         => 1,        // Ignore upper and lower case.
			'slash'        => 1,        // Ignore a trailing slash.
			'query'        => 'ignore', // ignore | exact | pass.
			'count'        => 1,        // Count hits.
			'log'          => 1,        // Keep a 404 log.
			'log_noise'    => 0,        // Also log bots and probes.
			'keep_days'    => 90,
			'max_rows'     => 5000,
			'ignore'       => '',       // 404 addresses never logged, one per line, * allowed.
			'auto_posts'   => 1,
			'auto_terms'   => 1,
			'delete'       => 0,
		);
	}

	public static function all() {
		$s = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $s ) ? $s : array() );
	}

	public static function get( $key ) {
		$s = self::all();
		return $s[ $key ] ?? null;
	}

	/**
	 * Cleans a settings array. Called on values that came in through REST,
	 * so everything is checked against the known keys and ranges.
	 *
	 * @param array $in Raw values.
	 * @return array
	 */
	public static function clean( array $in ) {
		$d   = self::defaults();
		$out = array();
		foreach ( array( 'case', 'slash', 'count', 'log', 'log_noise', 'auto_posts', 'auto_terms', 'delete' ) as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$out[ $k ] = absint( $in[ $k ] ) ? 1 : 0;
			}
		}
		if ( isset( $in['default_code'] ) ) {
			$c                   = absint( $in['default_code'] );
			$out['default_code'] = in_array( $c, array( 301, 302, 307, 308 ), true ) ? $c : $d['default_code'];
		}
		if ( isset( $in['query'] ) ) {
			$q            = sanitize_key( (string) $in['query'] );
			$out['query'] = in_array( $q, array( 'ignore', 'exact', 'pass' ), true ) ? $q : $d['query'];
		}
		if ( isset( $in['keep_days'] ) ) {
			$out['keep_days'] = min( 3650, max( 1, absint( $in['keep_days'] ) ) );
		}
		if ( isset( $in['max_rows'] ) ) {
			$out['max_rows'] = min( 100000, max( 100, absint( $in['max_rows'] ) ) );
		}
		if ( isset( $in['ignore'] ) ) {
			$lines = array();
			foreach ( preg_split( '/\r\n|\r|\n/', (string) $in['ignore'] ) as $line ) {
				$line = trim( sanitize_text_field( $line ) );
				if ( '' !== $line ) {
					$lines[] = substr( $line, 0, 300 );
				}
			}
			$out['ignore'] = implode( "\n", array_slice( array_unique( $lines ), 0, 200 ) );
		}
		return $out;
	}

	public static function save( array $clean ) {
		$before = self::all();
		$after  = array_merge( $before, $clean );
		update_option( self::OPTION, $after );
		if ( $before['case'] !== $after['case'] || $before['slash'] !== $after['slash'] ) {
			Store::rebuild_index(); // Lookup keys depend on these two settings.
		}
		return $after;
	}
}
