<?php
namespace BeezyRedirects;

defined( 'ABSPATH' ) || exit;

/**
 * The 404 log: one row per address, with a hit count. No IP addresses are
 * stored; the referring page is kept without its query string.
 */
final class Log {

	const CRON = 'beezy_redirects_cleanup';

	/** @var bool Set when this request is not a real 404 (a 410 rule). */
	public static $skip = false;

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'record' ), 999 );
		add_action( self::CRON, array( __CLASS__, 'cleanup' ) );
		if ( ! wp_next_scheduled( self::CRON ) ) {
			self::schedule();
		}
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON );
	}

	/** Who asked: human, search (search engines), file, bot or probe. */
	public static function kind( $path, $agent ) {
		$p = strtolower( $path );
		if ( preg_match( '#(wp-config|\.env|\.git/|\.svn|\.ds_store|phpmyadmin|/pma/|adminer|/cgi-bin/|/vendor/|/\.well-known/(?!acme)|eval-stdin|shell\.php|\.sql|\.bak|\.old$|\.swp|\.ini$|/xmlrpc|wp-includes/.*\.php|/wp-content/(plugins|themes)/[^/]+/.*\.php|\.(asp|aspx|jsp|cgi)$)#', $p ) ) {
			return 'probe';
		}
		$a = strtolower( (string) $agent );
		if ( preg_match( '#(googlebot|bingbot|yandex|baiduspider|duckduckbot|applebot|slurp|petalbot|seznam|qwant)#', $a ) ) {
			return 'search';
		}
		if ( '' === $a || preg_match( '#(bot|crawl|spider|scan|curl|wget|python|go-http|httpclient|okhttp|java/|libwww|headless|scrapy|axios|node-fetch|semrush|ahrefs|mj12|dotbot|wordpress/)#', $a ) ) {
			return 'bot';
		}
		if ( preg_match( '#\.(jpe?g|png|gif|webp|avif|svg|ico|css|js|map|woff2?|ttf|eot|pdf|zip|mp4|mp3|webm|json|xml|txt)$#', $p ) ) {
			return 'file';
		}
		return 'human';
	}

	/** Is this address on the "never log" list? */
	public static function ignored( $path ) {
		$lines = array_filter( explode( "\n", (string) Settings::get( 'ignore' ) ) );
		foreach ( $lines as $line ) {
			$re = '~^' . str_replace( '\*', '.*', preg_quote( trim( $line ), '~' ) ) . '$~i';
			if ( preg_match( $re, $path ) ) {
				return true;
			}
		}
		return false;
	}

	public static function record() {
		if ( self::$skip || ! is_404() || ! Settings::get( 'log' ) || Redirector::skip() ) {
			return;
		}
		list( $path, $query ) = Url::request();
		$url                  = substr( $path . ( '' !== $query ? '?' . $query : '' ), 0, 1000 );
		$agent                = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$kind                 = self::kind( $path, $agent );
		if ( ( 'bot' === $kind || 'probe' === $kind ) && ! Settings::get( 'log_noise' ) ) {
			return;
		}
		if ( self::ignored( $path ) || ! apply_filters( 'beezy_redirects_log_404', true, $url, $kind ) ) {
			return;
		}
		$ref = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
		$ref = substr( (string) preg_replace( '/[?#].*$/', '', $ref ), 0, 500 );
		self::add( $url, $kind, $ref );
	}

	public static function add( $url, $kind, $ref ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Upsert on our own table.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (url, url_hash, hits, first_seen, last_seen, referrer, kind, status) VALUES (%s, %s, 1, %s, %s, %s, %s, %s)
				ON DUPLICATE KEY UPDATE hits = hits + 1, last_seen = VALUES(last_seen), referrer = IF(VALUES(referrer) <> %s, VALUES(referrer), referrer)',
				Store::log_table(),
				$url,
				self::hash( $url ),
				$now,
				$now,
				$ref,
				$kind,
				'new',
				''
			)
		);
		do_action( 'beezy_redirects_404', $url, $kind, $ref );
	}

	public static function hash( $url ) {
		$q = strpos( $url, '?' );
		return md5( false === $q ? Url::key( $url ) : Url::key( substr( $url, 0, $q ), substr( $url, $q + 1 ) ) );
	}

	/** A redirect now covers this address: it leaves the log. */
	public static function resolve( $key ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE url_hash = %s', Store::log_table(), md5( $key ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * A page of the log.
	 *
	 * @param array $q group (visitors|files|noise|ignored), search, page, per_page, orderby.
	 * @return array
	 */
	public static function query( array $q ) {
		global $wpdb;
		$group   = in_array( $q['group'] ?? '', array( 'visitors', 'files', 'noise', 'ignored' ), true ) ? $q['group'] : 'visitors';
		$search  = (string) ( $q['search'] ?? '' );
		$orderby = ( $q['orderby'] ?? '' ) === 'recent' ? 'recent' : 'hits';
		$per     = min( 100, max( 1, (int) ( ! empty( $q['per_page'] ) ? $q['per_page'] : 25 ) ) );
		$page    = max( 1, (int) ( $q['page'] ?? 1 ) );
		$where   = array( Store::log_table(), $group, $group, $group, $group, $search, '%' . $wpdb->esc_like( $search ) . '%' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The values come as one list, one per placeholder.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE ( ( %s = 'visitors' AND kind IN ('human','search') AND status = 'new' ) OR ( %s = 'files' AND kind = 'file' AND status = 'new' )
				OR ( %s = 'noise' AND kind IN ('bot','probe') AND status = 'new' ) OR ( %s = 'ignored' AND status = 'ignored' ) ) AND ( %s = '' OR url LIKE %s )",
				...$where
			)
		);
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE ( ( %s = 'visitors' AND kind IN ('human','search') AND status = 'new' ) OR ( %s = 'files' AND kind = 'file' AND status = 'new' )
				OR ( %s = 'noise' AND kind IN ('bot','probe') AND status = 'new' ) OR ( %s = 'ignored' AND status = 'ignored' ) ) AND ( %s = '' OR url LIKE %s )
				ORDER BY CASE WHEN %s = 'recent' THEN last_seen END DESC, hits DESC, last_seen DESC LIMIT %d OFFSET %d",
				...array_merge( $where, array( $orderby, $per, ( $page - 1 ) * $per ) )
			),
			ARRAY_A
		);
		// phpcs:enable
		foreach ( $rows as &$r ) {
			$r['id']   = (int) $r['id'];
			$r['hits'] = (int) $r['hits'];
		}
		return array(
			'rows'  => (array) $rows,
			'total' => $total,
		);
	}

	public static function counts() {
		global $wpdb;
		$r = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT SUM(kind IN ('human','search') AND status = 'new') AS visitors, SUM(kind = 'file' AND status = 'new') AS files, SUM(kind IN ('bot','probe') AND status = 'new') AS noise, SUM(status = 'ignored') AS ignored,
				SUM(kind IN ('human','search') AND status = 'new' AND last_seen >= %s) AS week, SUM(CASE WHEN kind IN ('human','search') AND status = 'new' AND last_seen >= %s THEN hits ELSE 0 END) AS week_hits FROM %i",
				gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS ),
				gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS ),
				Store::log_table()
			),
			ARRAY_A
		);
		return array_map( 'intval', (array) $r );
	}

	public static function get_many( array $ids ) {
		global $wpdb;
		$ids = array_filter( array_map( 'absint', $ids ) );
		if ( ! $ids ) {
			return array();
		}
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Store::log_table() ), $ids ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %d per id.
	}

	public static function set_status( array $ids, $status ) {
		global $wpdb;
		$ids = array_filter( array_map( 'absint', $ids ) );
		if ( ! $ids ) {
			return 0;
		}
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Store::log_table(), 'ignored' === $status ? 'ignored' : 'new' ), $ids ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %d per id.
	}

	public static function delete( array $ids ) {
		global $wpdb;
		$ids = array_filter( array_map( 'absint', $ids ) );
		if ( ! $ids ) {
			return 0;
		}
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Store::log_table() ), $ids ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %d per id.
	}

	/** Empties one group of the log. */
	public static function clear( $group ) {
		global $wpdb;
		if ( ! in_array( $group, array( 'visitors', 'files', 'noise', 'ignored' ), true ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE ( %s = 'visitors' AND kind IN ('human','search') AND status = 'new' ) OR ( %s = 'files' AND kind = 'file' AND status = 'new' )
				OR ( %s = 'noise' AND kind IN ('bot','probe') AND status = 'new' ) OR ( %s = 'ignored' AND status = 'ignored' )",
				Store::log_table(),
				$group,
				$group,
				$group,
				$group
			)
		);
	}

	/** Daily: drop old rows and keep the table under its size limit. */
	public static function cleanup() {
		global $wpdb;
		$t = Store::log_table();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE last_seen < %s', $t, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS * (int) Settings::get( 'keep_days' ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$over  = $count - (int) Settings::get( 'max_rows' );
		if ( $over > 0 ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i ORDER BY hits ASC, last_seen ASC LIMIT %d', $t, $over ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		do_action( 'beezy_redirects_cleanup' );
	}
}
