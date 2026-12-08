<?php
namespace BeezyRedirects;

defined( 'ABSPATH' ) || exit;

/**
 * Imports from other redirect plugins, CSV and .htaccess, and CSV export.
 */
final class Import {

	/** Plugins we can read, with how many rules they hold. */
	public static function sources() {
		$out = array();
		foreach ( self::readers() as $key => $r ) {
			$n = call_user_func( array( __CLASS__, 'count_' . $key ) );
			if ( $n > 0 ) {
				$out[] = array(
					'key'   => $key,
					'name'  => $r,
					'count' => $n,
				);
			}
		}
		return $out;
	}

	public static function readers() {
		return array(
			'redirection' => 'Redirection',
			'rankmath'    => 'Rank Math',
			'yoast'       => 'Yoast SEO Premium',
			'eps'         => '301 Redirects',
			'srm'         => 'Safe Redirect Manager',
			'simple301'   => 'Simple 301 Redirects',
		);
	}

	private static function table_exists( $name ) {
		global $wpdb;
		return $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function count_redirection() {
		global $wpdb;
		$t = $wpdb->prefix . 'redirection_items';
		return self::table_exists( $t ) ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE match_type = 'url' AND action_type IN ('url','error')", $t ) ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function count_rankmath() {
		global $wpdb;
		$t = $wpdb->prefix . 'rank_math_redirections';
		return self::table_exists( $t ) ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status <> %s', $t, 'trashed' ) ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function count_yoast() {
		return count( (array) get_option( 'wpseo-premium-redirects-base', array() ) );
	}

	public static function count_eps() {
		global $wpdb;
		$t = $wpdb->prefix . 'redirects';
		return self::table_exists( $t ) && self::has_column( $t, 'url_from' ) ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $t ) ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function count_srm() {
		$c = wp_count_posts( 'redirect_rule' );
		return isset( $c->publish ) ? (int) $c->publish + (int) ( $c->draft ?? 0 ) : 0;
	}

	public static function count_simple301() {
		return count( (array) get_option( '301_redirects', array() ) );
	}

	private static function has_column( $table, $col ) {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $col ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Reads one plugin's rules as raw rows for Store::save().
	 *
	 * @param string $key Reader key.
	 * @return array[]
	 */
	public static function read( $key ) {
		global $wpdb;
		$rows = array();
		switch ( $key ) {
			case 'redirection':
				$t = $wpdb->prefix . 'redirection_items';
				if ( ! self::table_exists( $t ) ) {
					break;
				}
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT url, regex, status, action_type, action_code, action_data, title FROM %i WHERE match_type = 'url' AND action_type IN ('url','error') ORDER BY position ASC, id ASC", $t ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$code = (int) $r['action_code'];
					if ( 'error' === $r['action_type'] && ! in_array( $code, array( 410, 451 ), true ) ) {
						continue;
					}
					$rows[] = array(
						'source'     => $r['url'],
						'match_type' => $r['regex'] ? 'regex' : 'exact',
						'target'     => 'url' === $r['action_type'] ? (string) $r['action_data'] : '',
						'code'       => $code,
						'enabled'    => 'enabled' === $r['status'] ? 1 : 0,
						'note'       => (string) $r['title'],
					);
				}
				break;

			case 'rankmath':
				$t = $wpdb->prefix . 'rank_math_redirections';
				if ( ! self::table_exists( $t ) ) {
					break;
				}
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT sources, url_to, header_code, status FROM %i WHERE status <> %s', $t, 'trashed' ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$sources = is_serialized( $r['sources'] ) ? @unserialize( trim( $r['sources'] ), array( 'allowed_classes' => false ) ) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- Rank Math stores arrays; objects are refused.
					foreach ( is_array( $sources ) ? $sources : array() as $s ) {
						$p   = (string) ( $s['pattern'] ?? '' );
						$cmp = (string) ( $s['comparison'] ?? 'exact' );
						if ( '' === $p ) {
							continue;
						}
						$type = 'exact';
						if ( 'regex' === $cmp ) {
							$type = 'regex';
						} elseif ( in_array( $cmp, array( 'contains', 'start', 'end' ), true ) ) {
							$type = 'wildcard';
							$p    = ( 'start' === $cmp ? '' : '*' ) . ltrim( $p, '/' ) . ( 'end' === $cmp ? '' : '*' );
						}
						$rows[] = array(
							'source'     => 'regex' === $type ? $p : '/' . ltrim( $p, '/' ),
							'match_type' => $type,
							'target'     => (string) $r['url_to'],
							'code'       => (int) $r['header_code'],
							'enabled'    => 'active' === $r['status'] ? 1 : 0,
						);
					}
				}
				break;

			case 'yoast':
				foreach ( (array) get_option( 'wpseo-premium-redirects-base', array() ) as $r ) {
					if ( ! is_array( $r ) || empty( $r['origin'] ) ) {
						continue;
					}
					$rows[] = array(
						'source'     => 'regex' === ( $r['format'] ?? '' ) ? (string) $r['origin'] : '/' . ltrim( (string) $r['origin'], '/' ),
						'match_type' => 'regex' === ( $r['format'] ?? '' ) ? 'regex' : 'exact',
						'target'     => (string) ( $r['url'] ?? '' ),
						'code'       => (int) ( $r['type'] ?? 301 ),
					);
				}
				break;

			case 'eps':
				$t = $wpdb->prefix . 'redirects';
				if ( ! self::table_exists( $t ) || ! self::has_column( $t, 'url_from' ) ) {
					break;
				}
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT url_from, url_to, status, type FROM %i', $t ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$to = 'post' === $r['type'] ? (string) get_permalink( (int) $r['url_to'] ) : (string) $r['url_to'];
					$rows[] = array(
						'source'  => '/' . ltrim( (string) $r['url_from'], '/' ),
						'target'  => $to,
						'code'    => in_array( (int) $r['status'], array( 301, 302, 307 ), true ) ? (int) $r['status'] : 301,
						'enabled' => 'inactive' === $r['status'] ? 0 : 1,
					);
				}
				break;

			case 'srm':
				$posts = get_posts(
					array(
						'post_type'      => 'redirect_rule',
						'post_status'    => array( 'publish', 'draft' ),
						'posts_per_page' => -1,
					)
				);
				foreach ( $posts as $p ) {
					$regex  = (bool) get_post_meta( $p->ID, '_redirect_rule_from_regex', true );
					$rows[] = array(
						'source'     => (string) get_post_meta( $p->ID, '_redirect_rule_from', true ),
						'match_type' => $regex ? 'regex' : 'exact',
						'target'     => (string) get_post_meta( $p->ID, '_redirect_rule_to', true ),
						'code'       => (int) get_post_meta( $p->ID, '_redirect_rule_status_code', true ),
						'enabled'    => 'publish' === $p->post_status ? 1 : 0,
						'note'       => (string) get_post_meta( $p->ID, '_redirect_rule_notes', true ),
					);
				}
				break;

			case 'simple301':
				$wild = 'true' === get_option( '301_redirects_wildcard' );
				foreach ( (array) get_option( '301_redirects', array() ) as $from => $to ) {
					$rows[] = array(
						'source'     => (string) $from,
						'match_type' => $wild && false !== strpos( (string) $from, '*' ) ? 'wildcard' : 'exact',
						'target'     => (string) $to,
						'code'       => 301,
					);
				}
				break;
		}
		return $rows;
	}

	/**
	 * Saves rows; skips the ones that already exist or are invalid.
	 *
	 * @param array[] $rows Raw rows.
	 * @return array added, skipped, errors (first 20 messages).
	 */
	public static function save_rows( array $rows ) {
		$res         = array(
			'added'   => 0,
			'skipped' => 0,
			'errors'  => array(),
		);
		Store::$bulk = true;
		foreach ( $rows as $i => $r ) {
			if ( ! in_array( (int) ( $r['code'] ?? 301 ), Settings::CODES, true ) ) {
				$r['code'] = 301;
			}
			$r['origin'] = 'import';
			$saved       = Store::save( $r );
			if ( is_wp_error( $saved ) ) {
				++$res['skipped'];
				if ( 'beezy_redirects_duplicate' !== $saved->get_error_code() && count( $res['errors'] ) < 20 ) {
					$res['errors'][] = sanitize_text_field( (string) ( $r['source'] ?? '' ) ) . ': ' . $saved->get_error_message();
				}
			} else {
				++$res['added'];
			}
			if ( $i % 200 === 199 && function_exists( 'set_time_limit' ) ) {
				set_time_limit( 60 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Large imports.
			}
		}
		Store::$bulk = false;
		Store::rebuild_index();
		return $res;
	}

	/**
	 * CSV: source, target, code, type, enabled, note. A header row is optional.
	 *
	 * @param string $text CSV text.
	 * @return array[]
	 */
	public static function parse_csv( $text ) {
		$rows  = array();
		$lines = preg_split( '/\r\n|\r|\n/', (string) $text );
		$first = (string) ( $lines[0] ?? '' );
		$sep   = substr_count( $first, ';' ) > substr_count( $first, ',' ) ? ';' : ','; // Spreadsheets in some languages use ;.
		foreach ( $lines as $n => $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$c   = array_map( 'trim', str_getcsv( $line, $sep, '"', '\\' ) );
			if ( 0 === $n && preg_match( '/^(source|from|old|url)/i', (string) ( $c[0] ?? '' ) ) ) {
				continue;
			}
			$c = array_map(
				static function ( $v ) {
					return "'" === substr( $v, 0, 1 ) && preg_match( "/^'[=+\-@]/", $v ) ? substr( $v, 1 ) : $v;
				},
				$c
			);
			$type   = strtolower( (string) ( $c[3] ?? '' ) );
			$rows[] = array(
				'source'     => (string) ( $c[0] ?? '' ),
				'target'     => (string) ( $c[1] ?? '' ),
				'code'       => (int) ( $c[2] ?? 0 ) ? (int) $c[2] : (int) Settings::get( 'default_code' ),
				'match_type' => in_array( $type, Store::TYPES, true ) ? $type : ( false !== strpos( (string) ( $c[0] ?? '' ), '*' ) ? 'wildcard' : 'exact' ),
				'enabled'    => isset( $c[4] ) && '' !== $c[4] ? ( in_array( strtolower( $c[4] ), array( '0', 'no', 'false', 'disabled' ), true ) ? 0 : 1 ) : 1,
				'note'       => (string) ( $c[5] ?? '' ),
			);
		}
		return $rows;
	}

	/**
	 * Apache rules: Redirect, RedirectPermanent, RedirectTemp, RedirectMatch.
	 * RewriteRule lines are listed as not understood.
	 *
	 * @param string $text Lines from .htaccess.
	 * @return array rows, unknown (count).
	 */
	public static function parse_htaccess( $text ) {
		$rows    = array();
		$unknown = 0;
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			$line = trim( $line );
			if ( '' === $line || '#' === $line[0] || preg_match( '/^(RewriteEngine|RewriteBase|RewriteCond|<\/?IfModule|Options)/i', $line ) ) {
				continue;
			}
			$p = preg_split( '/\s+/', $line );
			$d = strtolower( $p[0] );
			if ( in_array( $d, array( 'redirect', 'redirectpermanent', 'redirecttemp', 'redirectmatch' ), true ) ) {
				$i    = 1;
				$code = 'redirecttemp' === $d ? 302 : ( 'redirectpermanent' === $d ? 301 : 302 );
				if ( isset( $p[1] ) && preg_match( '/^(permanent|temp|seeother|gone|\d{3})$/i', $p[1] ) ) {
					$map  = array(
						'permanent' => 301,
						'temp'      => 302,
						'seeother'  => 302,
						'gone'      => 410,
					);
					$code = $map[ strtolower( $p[1] ) ] ?? (int) $p[1];
					$i    = 2;
				}
				if ( empty( $p[ $i ] ) ) {
					++$unknown;
					continue;
				}
				$rows[] = array(
					'source'     => trim( $p[ $i ], '"' ),
					'target'     => isset( $p[ $i + 1 ] ) ? trim( $p[ $i + 1 ], '"' ) : '',
					'code'       => $code,
					'match_type' => 'redirectmatch' === $d ? 'regex' : 'exact',
				);
			} else {
				++$unknown;
			}
		}
		return array(
			'rows'    => $rows,
			'unknown' => $unknown,
		);
	}

	/** All rules as CSV text, safe to open in a spreadsheet. */
	public static function export_csv() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT source, target, code, match_type, enabled, note, hits FROM %i ORDER BY id ASC', Store::table() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$out  = "source,target,code,type,enabled,note,hits\n";
		foreach ( (array) $rows as $r ) {
			$out .= implode( ',', array_map( array( __CLASS__, 'cell' ), array( $r['source'], $r['target'], $r['code'], $r['match_type'], $r['enabled'], $r['note'], $r['hits'] ) ) ) . "\n";
		}
		return $out;
	}

	public static function cell( $v ) {
		$v = (string) $v;
		if ( '' !== $v && in_array( $v[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			$v = "'" . $v; // Spreadsheets must not run it as a formula.
		}
		return '"' . str_replace( '"', '""', $v ) . '"';
	}
}
