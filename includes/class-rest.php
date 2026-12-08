<?php
namespace BeezyRedirects;

defined( 'ABSPATH' ) || exit;

/**
 * REST routes for the admin screen. Every route needs manage_options; the
 * REST cookie nonce is checked by WordPress.
 */
final class Rest {

	const NS = 'beezy-redirects/v1';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function can() {
		return current_user_can( Admin::cap() );
	}

	private static function route( $path, $method, $cb, $args = array() ) {
		register_rest_route(
			self::NS,
			$path,
			array(
				'methods'             => $method,
				'callback'            => array( __CLASS__, $cb ),
				'permission_callback' => array( __CLASS__, 'can' ),
				'args'                => $args,
			)
		);
	}

	public static function routes() {
		$ids  = array(
			'type'              => 'array',
			'items'             => array( 'type' => 'integer' ),
			'sanitize_callback' => array( __CLASS__, 'clean_ids' ),
		);
		$text = array(
			'type'              => 'string',
			'sanitize_callback' => array( __CLASS__, 'clean_text' ),
		);
		self::route( '/state', 'GET', 'state' );
		self::route( '/redirects', 'GET', 'redirects' );
		self::route( '/redirects/(?P<id>\\d+)', 'GET', 'one' );
		self::route(
			'/redirects',
			'POST',
			'save',
			array(
				'id'   => array(
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
				'rule' => array(
					'type'              => 'object',
					'required'          => true,
					'sanitize_callback' => array( __CLASS__, 'clean_rule' ),
				),
			)
		);
		self::route(
			'/redirects/bulk',
			'POST',
			'bulk',
			array(
				'ids'    => $ids,
				'action' => array(
					'type' => 'string',
					'enum' => array( 'enable', 'disable', 'delete' ),
				),
			)
		);
		self::route( '/test', 'POST', 'test', array( 'url' => $text ) );
		self::route( '/404s', 'GET', 'errors' );
		self::route(
			'/404s/action',
			'POST',
			'errors_action',
			array(
				'ids'    => $ids,
				'action' => array(
					'type' => 'string',
					'enum' => array( 'ignore', 'restore', 'delete' ),
				),
			)
		);
		self::route(
			'/404s/clear',
			'POST',
			'errors_clear',
			array(
				'group' => array(
					'type' => 'string',
					'enum' => array( 'visitors', 'files', 'noise', 'ignored' ),
				),
			)
		);
		self::route( '/chains', 'GET', 'chains' );
		self::route( '/chains/flatten', 'POST', 'flatten', array( 'ids' => $ids ) );
		self::route( '/import/sources', 'GET', 'import_sources' );
		self::route(
			'/import/plugin',
			'POST',
			'import_plugin',
			array(
				'source' => array(
					'type' => 'string',
					'enum' => array_keys( Import::readers() ),
				),
			)
		);
		self::route(
			'/import/text',
			'POST',
			'import_text',
			array(
				'format' => array(
					'type' => 'string',
					'enum' => array( 'csv', 'htaccess' ),
				),
				'text'   => array(
					'type'              => 'string',
					'sanitize_callback' => array( __CLASS__, 'clean_lines' ),
				),
			)
		);
		self::route( '/export', 'GET', 'export' );
		self::route(
			'/settings',
			'POST',
			'settings',
			array(
				'settings' => array(
					'type'              => 'object',
					'required'          => true,
					'sanitize_callback' => array( __CLASS__, 'clean_settings' ),
				),
			)
		);
	}

	/* ---------- cleaning on receipt ---------- */

	public static function clean_ids( $v ) {
		return array_values( array_filter( array_map( 'absint', (array) $v ) ) );
	}

	public static function clean_text( $v ) {
		return Url::strip_controls( sanitize_text_field( (string) $v ) );
	}

	/** Multi-line text (CSV, .htaccess): control characters removed, lines kept. */
	public static function clean_lines( $v ) {
		$v = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', (string) $v );
		return substr( wp_check_invalid_utf8( $v, true ), 0, 5 * MB_IN_BYTES );
	}

	public static function clean_settings( $v ) {
		return Settings::clean( is_array( $v ) ? $v : array() );
	}

	/**
	 * A rule from the screen. Store::validate() checks the meaning;
	 * here every field is reduced to plain text first.
	 *
	 * @param mixed $v Raw rule.
	 * @return array
	 */
	public static function clean_rule( $v ) {
		$v   = is_array( $v ) ? $v : array();
		$out = array();
		foreach ( array( 'source', 'target' ) as $k ) {
			if ( isset( $v[ $k ] ) ) {
				$out[ $k ] = Url::strip_controls( trim( wp_check_invalid_utf8( (string) $v[ $k ], true ) ) );
			}
		}
		foreach ( array( 'match_type', 'query_mode' ) as $k ) {
			if ( isset( $v[ $k ] ) ) {
				$out[ $k ] = sanitize_key( (string) $v[ $k ] );
			}
		}
		foreach ( array( 'code', 'enabled' ) as $k ) {
			if ( isset( $v[ $k ] ) ) {
				$out[ $k ] = absint( $v[ $k ] );
			}
		}
		if ( isset( $v['note'] ) ) {
			$out['note'] = sanitize_text_field( (string) $v['note'] );
		}
		if ( isset( $v['origin'] ) && '404' === (string) $v['origin'] ) {
			$out['origin'] = '404';
		}
		if ( isset( $v['extra'] ) && is_array( $v['extra'] ) ) {
			$out['extra'] = apply_filters( 'beezy_redirects_sanitize_extra', array(), Store::clean_deep( $v['extra'] ) );
		}
		return $out;
	}

	/* ---------- routes ---------- */

	public static function state() {
		$chains = Chains::find();
		return rest_ensure_response(
			apply_filters(
				'beezy_redirects_rest_state',
				array(
					'settings'  => Settings::all(),
					'counts'    => Store::counts(),
					'log'       => Log::counts(),
					'chains'    => count( $chains ),
					'loops'     => count( array_filter( wp_list_pluck( $chains, 'loop' ) ) ),
					'top404'    => self::with_suggestions( Log::query( array( 'per_page' => 5 ) )['rows'] ),
					'recent'    => Store::query(
						array(
							'status'   => 'auto',
							'per_page' => 5,
						)
					)['rows'],
					'sources'   => Import::sources(),
					'home'      => home_url( '/' ),
					'homePath'  => Url::home_path(),
					'permalink' => (bool) get_option( 'permalink_structure' ),
					'pro'       => defined( 'BEEZY_REDIRECTS_PRO_VERSION' ),
					'proUrl'    => 'https://beezycode.com/product/beezy-redirects/?utm_source=wp-admin&utm_medium=pro-tab&utm_campaign=beezy-redirects-free',
				)
			)
		);
	}

	public static function redirects( \WP_REST_Request $r ) {
		$res = Store::query(
			array(
				'search'   => sanitize_text_field( (string) $r['search'] ),
				'type'     => sanitize_key( (string) $r['type'] ),
				'status'   => sanitize_key( (string) $r['status'] ),
				'orderby'  => sanitize_key( (string) $r['orderby'] ),
				'page'     => absint( $r['page'] ),
				'per_page' => absint( $r['per_page'] ),
			)
		);
		return rest_ensure_response( $res );
	}

	public static function one( \WP_REST_Request $r ) {
		$rule = Store::get( absint( $r['id'] ) );
		return $rule ? rest_ensure_response( $rule ) : new \WP_Error( 'beezy_redirects_missing', __( 'This redirect no longer exists.', 'beezy-redirects' ), array( 'status' => 404 ) );
	}

	public static function save( \WP_REST_Request $r ) {
		$saved = Store::save( (array) $r['rule'], $r['id'] ? (int) $r['id'] : null );
		if ( is_wp_error( $saved ) ) {
			$saved->add_data( array_merge( (array) $saved->get_error_data(), array( 'status' => 400 ) ) );
			return $saved;
		}
		return rest_ensure_response( $saved );
	}

	public static function bulk( \WP_REST_Request $r ) {
		$ids = (array) $r['ids'];
		switch ( $r['action'] ) {
			case 'enable':
				$n = Store::set_enabled( $ids, true );
				break;
			case 'disable':
				$n = Store::set_enabled( $ids, false );
				break;
			default:
				$n = Store::delete( $ids );
		}
		return rest_ensure_response( array( 'changed' => $n ) );
	}

	public static function test( \WP_REST_Request $r ) {
		$url = (string) $r['url'];
		$src = Url::to_source( $url );
		if ( '' === $src ) {
			return new \WP_Error( 'beezy_redirects_test', __( 'Enter an address on this site, such as /old-page/.', 'beezy-redirects' ), array( 'status' => 400 ) );
		}
		$trace = Matcher::trace( $src );
		foreach ( $trace['hops'] as &$h ) {
			$rule        = Store::get( $h['rule'] );
			$h['source'] = $rule ? $rule['source'] : '';
		}
		$trace['input']  = $src;
		$trace['exists'] = null;
		if ( ! $trace['hops'] ) {
			$trace['exists'] = (bool) url_to_postid( Url::absolute( $src ) ) || '/' === $src;
		}
		return rest_ensure_response( $trace );
	}

	private static function with_suggestions( array $rows ) {
		foreach ( $rows as &$row ) {
			$row['suggest'] = 'file' === $row['kind'] || 'probe' === $row['kind'] ? null : Suggest::for_path( $row['url'] );
			$q              = strpos( $row['url'], '?' );
			$found          = Matcher::find( false === $q ? $row['url'] : substr( $row['url'], 0, $q ), false === $q ? '' : substr( $row['url'], $q + 1 ) );
			$row['covered'] = $found ? (int) $found[0]['id'] : 0;
		}
		return $rows;
	}

	public static function errors( \WP_REST_Request $r ) {
		$res         = Log::query(
			array(
				'group'    => sanitize_key( (string) $r['group'] ),
				'search'   => sanitize_text_field( (string) $r['search'] ),
				'orderby'  => sanitize_key( (string) $r['orderby'] ),
				'page'     => absint( $r['page'] ),
				'per_page' => absint( $r['per_page'] ),
			)
		);
		$res['rows'] = self::with_suggestions( $res['rows'] );
		$res['log']  = Log::counts();
		return rest_ensure_response( $res );
	}

	public static function errors_action( \WP_REST_Request $r ) {
		$ids = (array) $r['ids'];
		switch ( $r['action'] ) {
			case 'ignore':
				$n = Log::set_status( $ids, 'ignored' );
				break;
			case 'restore':
				$n = Log::set_status( $ids, 'new' );
				break;
			default:
				$n = Log::delete( $ids );
		}
		return rest_ensure_response( array( 'changed' => $n ) );
	}

	public static function errors_clear( \WP_REST_Request $r ) {
		return rest_ensure_response( array( 'changed' => Log::clear( (string) $r['group'] ) ) );
	}

	public static function chains() {
		return rest_ensure_response( array( 'chains' => Chains::find() ) );
	}

	public static function flatten( \WP_REST_Request $r ) {
		$ids = (array) $r['ids'];
		return rest_ensure_response( array( 'changed' => Chains::flatten( $ids ? $ids : null ) ) );
	}

	public static function import_sources() {
		return rest_ensure_response( array( 'sources' => Import::sources() ) );
	}

	public static function import_plugin( \WP_REST_Request $r ) {
		return rest_ensure_response( Import::save_rows( Import::read( (string) $r['source'] ) ) );
	}

	public static function import_text( \WP_REST_Request $r ) {
		if ( 'htaccess' === $r['format'] ) {
			$p              = Import::parse_htaccess( (string) $r['text'] );
			$res            = Import::save_rows( $p['rows'] );
			$res['unknown'] = $p['unknown'];
		} else {
			$res = Import::save_rows( Import::parse_csv( (string) $r['text'] ) );
		}
		return rest_ensure_response( $res );
	}

	public static function export() {
		return rest_ensure_response(
			array(
				'csv'  => Import::export_csv(),
				'name' => 'redirects-' . sanitize_title( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) . '-' . gmdate( 'Y-m-d' ) . '.csv',
			)
		);
	}

	public static function settings( \WP_REST_Request $r ) {
		return rest_ensure_response( array( 'settings' => Settings::save( (array) $r['settings'] ) ) );
	}
}
