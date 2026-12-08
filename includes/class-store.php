<?php
namespace BeezyRedirects;

defined( 'ABSPATH' ) || exit;

/**
 * Redirect rules: table, saving and the lookup index used on every request.
 */
final class Store {

	const DB_VERSION = 1;
	const INDEX      = 'beezy_redirects_index';
	const TYPES      = array( 'exact', 'wildcard', 'regex' );

	/** @var bool True during imports: the index is rebuilt once at the end. */
	public static $bulk = false;

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'beezy_redirects';
	}

	public static function log_table() {
		global $wpdb;
		return $wpdb->prefix . 'beezy_redirects_404';
	}

	public static function activate() {
		self::install();
		Log::schedule();
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				source varchar(1000) NOT NULL DEFAULT '',
				source_hash char(32) NOT NULL DEFAULT '',
				match_type varchar(10) NOT NULL DEFAULT 'exact',
				target text NOT NULL,
				code smallint(5) unsigned NOT NULL DEFAULT 301,
				query_mode varchar(10) NOT NULL DEFAULT '',
				enabled tinyint(1) NOT NULL DEFAULT 1,
				position int(11) NOT NULL DEFAULT 0,
				hits bigint(20) unsigned NOT NULL DEFAULT 0,
				last_hit datetime DEFAULT NULL,
				origin varchar(20) NOT NULL DEFAULT 'manual',
				note varchar(255) NOT NULL DEFAULT '',
				extra longtext NULL,
				created datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				updated datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				PRIMARY KEY  (id),
				KEY source_hash (source_hash),
				KEY enabled (enabled)
			) $c;"
		);
		dbDelta(
			'CREATE TABLE ' . self::log_table() . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				url varchar(1000) NOT NULL DEFAULT '',
				url_hash char(32) NOT NULL DEFAULT '',
				hits bigint(20) unsigned NOT NULL DEFAULT 0,
				first_seen datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				last_seen datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				referrer varchar(500) NOT NULL DEFAULT '',
				kind varchar(10) NOT NULL DEFAULT 'human',
				status varchar(10) NOT NULL DEFAULT 'new',
				PRIMARY KEY  (id),
				UNIQUE KEY url_hash (url_hash),
				KEY last_seen (last_seen),
				KEY kind (kind)
			) $c;"
		);
		update_option( 'beezy_redirects_db', self::DB_VERSION, false );
		self::rebuild_index();
	}

	public static function maybe_upgrade() {
		if ( (int) get_option( 'beezy_redirects_db' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/* ---------- reading ---------- */

	public static function get( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $row ? self::shape( $row ) : null;
	}

	public static function shape( array $row ) {
		$row['id']       = (int) $row['id'];
		$row['code']     = (int) $row['code'];
		$row['enabled']  = (int) $row['enabled'];
		$row['position'] = (int) $row['position'];
		$row['hits']     = (int) $row['hits'];
		$row['extra']    = $row['extra'] ? json_decode( $row['extra'], true ) : array();
		$row['extra']    = is_array( $row['extra'] ) ? $row['extra'] : array();
		return $row;
	}

	/**
	 * A page of rules.
	 *
	 * @param array $q search, type, status (enabled|disabled|auto|unused), page, per_page, orderby.
	 * @return array{rows:array,total:int}
	 */
	public static function query( array $q ) {
		global $wpdb;
		$search  = (string) ( $q['search'] ?? '' );
		$like    = '%' . $wpdb->esc_like( $search ) . '%';
		$type    = in_array( $q['type'] ?? '', self::TYPES, true ) ? $q['type'] : '';
		$status  = in_array( $q['status'] ?? '', array( 'enabled', 'disabled', 'auto', 'unused' ), true ) ? $q['status'] : '';
		$orderby = in_array( $q['orderby'] ?? '', array( 'hits', 'recent', 'source' ), true ) ? $q['orderby'] : 'newest';
		$per     = min( 200, max( 1, (int) ( ! empty( $q['per_page'] ) ? $q['per_page'] : 50 ) ) );
		$page    = max( 1, (int) ( $q['page'] ?? 1 ) );
		$year    = gmdate( 'Y-m-d H:i:s', time() - YEAR_IN_SECONDS );
		$month   = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		$where   = array( self::table(), $search, $like, $like, $like, $type, $type, $status, $status, $status, $status, $year, $month );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The values come as one list, one per placeholder.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE ( %s = '' OR source LIKE %s OR target LIKE %s OR note LIKE %s ) AND ( %s = '' OR match_type = %s )
				AND ( %s <> 'enabled' OR enabled = 1 ) AND ( %s <> 'disabled' OR enabled = 0 ) AND ( %s <> 'auto' OR origin = 'auto' )
				AND ( %s <> 'unused' OR ( ( last_hit IS NULL OR last_hit < %s ) AND created < %s ) )",
				...$where
			)
		);
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE ( %s = '' OR source LIKE %s OR target LIKE %s OR note LIKE %s ) AND ( %s = '' OR match_type = %s )
				AND ( %s <> 'enabled' OR enabled = 1 ) AND ( %s <> 'disabled' OR enabled = 0 ) AND ( %s <> 'auto' OR origin = 'auto' )
				AND ( %s <> 'unused' OR ( ( last_hit IS NULL OR last_hit < %s ) AND created < %s ) )
				ORDER BY CASE WHEN %s = 'hits' THEN hits ELSE 0 END DESC, CASE WHEN %s = 'recent' THEN last_hit END DESC, CASE WHEN %s = 'source' THEN source END ASC, id DESC
				LIMIT %d OFFSET %d",
				...array_merge( $where, array( $orderby, $orderby, $orderby, $per, ( $page - 1 ) * $per ) )
			),
			ARRAY_A
		);
		// phpcs:enable
		return array(
			'rows'  => array_map( array( __CLASS__, 'shape' ), (array) $rows ),
			'total' => $total,
		);
	}

	public static function counts() {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS total, SUM(enabled = 1) AS enabled, SUM(origin = 'auto') AS auto, SUM(hits) AS hits FROM %i", self::table() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array_map( 'intval', (array) $r );
	}

	/** Enabled rules with this exact source key. */
	public static function by_key( $key, $type = 'exact' ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE source_hash = %s AND match_type = %s', self::table(), md5( $type . '|' . $key ), $type ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array_map( array( __CLASS__, 'shape' ), (array) $rows );
	}

	/* ---------- writing ---------- */

	/**
	 * Checks and normalises a rule coming from a person, an import or the
	 * automatic slug redirects.
	 *
	 * @param array    $in Raw values.
	 * @param int|null $id Rule being edited.
	 * @return array|\WP_Error
	 */
	public static function validate( array $in, $id = null ) {
		$type = in_array( $in['match_type'] ?? '', self::TYPES, true ) ? $in['match_type'] : 'exact';
		$code = absint( $in['code'] ?? Settings::get( 'default_code' ) );
		if ( ! in_array( $code, Settings::CODES, true ) ) {
			return new \WP_Error( 'beezy_redirects_code', __( 'Choose a redirect type from the list.', 'beezy-redirects' ) );
		}
		$raw = Url::strip_controls( trim( (string) ( $in['source'] ?? '' ) ) );
		if ( 'regex' === $type ) {
			$source = substr( $raw, 0, 1000 );
			if ( '' === $source ) {
				return new \WP_Error( 'beezy_redirects_source', __( 'Enter the pattern to match.', 'beezy-redirects' ) );
			}
			if ( ! Matcher::regex_ok( $source ) ) {
				return new \WP_Error( 'beezy_redirects_regex', __( 'This regular expression has an error. Check brackets and special characters.', 'beezy-redirects' ) );
			}
		} else {
			$source = substr( Url::to_source( $raw ), 0, 1000 );
			if ( '' === $source ) {
				return new \WP_Error( 'beezy_redirects_source', __( 'Enter the old address, such as /old-page/. Addresses on other websites cannot be redirected from here.', 'beezy-redirects' ) );
			}
			if ( 'wildcard' === $type && false === strpos( $source, '*' ) ) {
				$type = 'exact';
			}
		}

		$target = Url::clean_target( $in['target'] ?? '' );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		if ( '' === $target && $code < 400 ) {
			return new \WP_Error( 'beezy_redirects_target', __( 'Enter where visitors should go.', 'beezy-redirects' ) );
		}
		if ( $code >= 400 ) {
			$target = '';
		}
		$key = 'regex' === $type ? $source : Url::source_key( $source );
		if ( 'exact' === $type && '' !== $target && Url::internal_key( $target ) === $key ) {
			return new \WP_Error( 'beezy_redirects_self', __( 'This would send visitors to the same address again, in a loop.', 'beezy-redirects' ) );
		}
		foreach ( self::by_key( $key, $type ) as $other ) {
			if ( (int) $other['id'] !== (int) $id ) {
				return new \WP_Error(
					'beezy_redirects_duplicate',
					/* translators: %s: destination of the existing redirect */
					sprintf( __( 'This address already has a redirect, to %s. Edit that one instead.', 'beezy-redirects' ), '' !== $other['target'] ? $other['target'] : (string) $other['code'] ),
					array( 'existing' => (int) $other['id'] )
				);
			}
		}
		$query = sanitize_key( (string) ( $in['query_mode'] ?? '' ) );
		$extra = isset( $in['extra'] ) && is_array( $in['extra'] ) ? self::clean_deep( $in['extra'] ) : null;
		$extra = apply_filters( 'beezy_redirects_clean_extra', $extra, null === $extra ? array() : array( 'extra' => $extra ) );

		$row = array(
			'source'      => $source,
			'source_hash' => md5( $type . '|' . $key ),
			'match_type'  => $type,
			'target'      => $target,
			'code'        => $code,
			'query_mode'  => in_array( $query, array( 'ignore', 'exact', 'pass' ), true ) ? $query : '',
			'enabled'     => isset( $in['enabled'] ) ? ( absint( $in['enabled'] ) ? 1 : 0 ) : 1,
			'note'        => substr( sanitize_text_field( (string) ( $in['note'] ?? '' ) ), 0, 255 ),
			'origin'      => in_array( $in['origin'] ?? '', array( 'manual', 'auto', 'import', '404' ), true ) ? $in['origin'] : 'manual',
		);
		if ( null !== $extra ) {
			$row['extra'] = wp_json_encode( $extra );
		}
		return $row;
	}

	/**
	 * Values for add-ons, cleaned: text fields only (no tags), numbers and
	 * booleans kept, everything else dropped, at most five levels deep.
	 *
	 * @param array $data  Raw values.
	 * @param int   $depth Current depth.
	 * @return array
	 */
	public static function clean_deep( array $data, $depth = 0 ) {
		$out = array();
		if ( $depth > 5 ) {
			return $out;
		}
		foreach ( $data as $k => $v ) {
			$k = is_int( $k ) ? $k : sanitize_key( (string) $k );
			if ( is_array( $v ) ) {
				$out[ $k ] = self::clean_deep( $v, $depth + 1 );
			} elseif ( is_bool( $v ) || is_int( $v ) || is_float( $v ) ) {
				$out[ $k ] = $v;
			} elseif ( is_string( $v ) ) {
				$out[ $k ] = sanitize_text_field( $v );
			}
		}
		return $out;
	}
	/**
	 * Adds or updates a rule.
	 *
	 * @param array    $in Raw values.
	 * @param int|null $id Rule to update.
	 * @return array|\WP_Error Saved rule.
	 */
	public static function save( array $in, $id = null ) {
		global $wpdb;
		$row = self::validate( $in, $id );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		$now = current_time( 'mysql', true );
		if ( $id ) {
			if ( ! self::get( $id ) ) {
				return new \WP_Error( 'beezy_redirects_missing', __( 'This redirect no longer exists.', 'beezy-redirects' ) );
			}
			unset( $row['origin'] );
			$row['updated'] = $now;
			$ok             = $wpdb->update( self::table(), $row, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$row['created'] = $now;
			$row['updated'] = $now;
			$row['extra']   = $row['extra'] ?? '';
			$ok             = $wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$id             = (int) $wpdb->insert_id;
		}
		if ( false === $ok ) {
			return new \WP_Error( 'beezy_redirects_db', __( 'The redirect could not be saved to the database.', 'beezy-redirects' ) );
		}
		self::rebuild_index();
		$saved = self::get( $id );
		if ( 'exact' === $saved['match_type'] ) {
			Log::resolve( Url::source_key( $saved['source'] ) );
		}
		do_action( 'beezy_redirects_saved', $saved );
		return $saved;
	}

	public static function set_enabled( array $ids, $on ) {
		global $wpdb;
		$ids = array_filter( array_map( 'absint', $ids ) );
		if ( ! $ids ) {
			return 0;
		}
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET enabled = %d WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( self::table(), $on ? 1 : 0 ), $ids ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %d per id.
		self::rebuild_index();
		return (int) $n;
	}

	public static function delete( array $ids ) {
		global $wpdb;
		$ids = array_filter( array_map( 'absint', $ids ) );
		if ( ! $ids ) {
			return 0;
		}
		$n = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( self::table() ), $ids ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %d per id.
		self::rebuild_index();
		do_action( 'beezy_redirects_deleted', $ids );
		return (int) $n;
	}

	public static function set_target( $id, $target ) {
		global $wpdb;
		$wpdb->update( self::table(), array( 'target' => $target, 'updated' => current_time( 'mysql', true ) ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function hit( $id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = hits + 1, last_hit = %s WHERE id = %d', self::table(), current_time( 'mysql', true ), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/* ---------- index ---------- */

	/**
	 * The lookup index: exact keys map to rule ids; patterns are kept in
	 * order. Stored in one option so a normal page view costs no query.
	 */
	public static function rebuild_index() {
		global $wpdb;
		if ( self::$bulk ) {
			return null;
		}
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT id, source, match_type FROM %i WHERE enabled = 1 ORDER BY position ASC, id ASC', self::table() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$index = array(
			'exact'    => array(),
			'patterns' => array(),
		);
		foreach ( (array) $rows as $r ) {
			if ( 'exact' === $r['match_type'] ) {
				$k = Url::source_key( $r['source'] );
				if ( ! isset( $index['exact'][ $k ] ) ) {
					$index['exact'][ $k ] = (int) $r['id'];
				}
			} else {
				$re = Matcher::compile( $r['match_type'], $r['source'] );
				if ( '' !== $re ) {
					$index['patterns'][] = array( (int) $r['id'], $re );
				}
			}
		}
		$small = strlen( maybe_serialize( $index ) ) < 300000;
		delete_option( self::INDEX );
		add_option( self::INDEX, $index, '', $small ? 'yes' : 'no' );
		return $index;
	}

	public static function index() {
		$i = get_option( self::INDEX );
		return is_array( $i ) ? $i : self::rebuild_index();
	}
}
