<?php
namespace BeezyRedirects;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the rule for an address and builds its destination.
 */
final class Matcher {

	/** Regex delimiters used for every pattern. */
	const DELIM = '~';

	/**
	 * Wraps a user pattern in delimiters, with the case setting.
	 *
	 * @param string $pattern Pattern without delimiters.
	 * @return string
	 */
	public static function wrap( $pattern ) {
		return self::DELIM . str_replace( self::DELIM, '\\' . self::DELIM, $pattern ) . self::DELIM . 'u' . ( Settings::get( 'case' ) ? 'i' : '' );
	}

	public static function regex_ok( $pattern ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A bad pattern is an expected input; the result is checked.
		return false !== @preg_match( self::wrap( $pattern ), '' );
	}

	/**
	 * A wildcard or regex source as a full regular expression ('' if invalid).
	 *
	 * @param string $type   wildcard|regex.
	 * @param string $source Stored source.
	 * @return string
	 */
	public static function compile( $type, $source ) {
		if ( 'regex' === $type ) {
			return self::regex_ok( $source ) ? self::wrap( $source ) : '';
		}
		$source = Url::source_key( $source );
		$parts  = array_map(
			static function ( $p ) {
				return preg_quote( $p, self::DELIM );
			},
			explode( '*', $source )
		);
		$body   = implode( '(.*)', $parts );
		if ( Settings::get( 'slash' ) && '/' !== substr( $source, -1 ) ) {
			$body .= '/?';
		}
		return self::DELIM . '^' . $body . '$' . self::DELIM . 'u' . ( Settings::get( 'case' ) ? 'i' : '' );
	}

	/**
	 * The rule for a request.
	 *
	 * @param string $path  Path relative to home, starting with '/'.
	 * @param string $query Query string.
	 * @return array|null [ rule, matches ]
	 */
	public static function find( $path, $query = '' ) {
		$index = Store::index();
		$mode  = Settings::get( 'query' );
		$full  = Url::key( $path, $query );
		$bare  = Url::key( $path );

		$candidates = array( array( $full, true ) );
		if ( $full !== $bare ) {
			$candidates[] = array( $bare, false );
		}
		foreach ( $candidates as $c ) {
			if ( isset( $index['exact'][ $c[0] ] ) ) {
				$rule = Store::get( $index['exact'][ $c[0] ] );
				if ( ! $rule || ! $rule['enabled'] ) {
					continue;
				}
				$rmode = '' !== $rule['query_mode'] ? $rule['query_mode'] : $mode;
				if ( ! $c[1] && 'exact' === $rmode ) {
					continue; // The request has a query this rule does not expect.
				}
				return array( $rule, array() );
			}
		}

		foreach ( $index['patterns'] as $p ) {
			$m = array();
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Patterns were checked when saved; a backtrack limit must not break the site.
			if ( @preg_match( $p[1], $bare, $m ) || ( $full !== $bare && @preg_match( $p[1], $full, $m ) ) ) {
				$rule = Store::get( $p[0] );
				if ( $rule && $rule['enabled'] ) {
					return array( $rule, $m );
				}
			}
		}
		return null;
	}

	/**
	 * The full destination address of a rule for a request.
	 *
	 * @param array  $rule    Rule.
	 * @param array  $m       Pattern matches.
	 * @param string $query   Query string of the request.
	 * @return string
	 */
	public static function destination( array $rule, array $m, $query = '' ) {
		$target = (string) $rule['target'];
		if ( '' === $target ) {
			return '';
		}
		if ( $m ) {
			$target = preg_replace_callback(
				'/\$(\d)/',
				static function ( $x ) use ( $m ) {
					return isset( $m[ (int) $x[1] ] ) ? str_replace( '%2F', '/', rawurlencode( $m[ (int) $x[1] ] ) ) : '';
				},
				$target
			);
			if ( 'wildcard' === $rule['match_type'] && false !== strpos( $target, '*' ) ) {
				$target = str_replace( '*', isset( $m[1] ) ? str_replace( '%2F', '/', rawurlencode( $m[1] ) ) : '', $target );
			}
		}
		$url   = Url::absolute( $target );
		$rmode = '' !== $rule['query_mode'] ? $rule['query_mode'] : Settings::get( 'query' );
		if ( 'pass' === $rmode && '' !== $query && 'regex' !== $rule['match_type'] ) {
			parse_str( $query, $vars );
			$url = add_query_arg( urlencode_deep( $vars ), $url );
		}
		return (string) apply_filters( 'beezy_redirects_destination', $url, $rule, $m, $query );
	}

	/**
	 * What happens to an address: used by the tester and the chain report.
	 *
	 * @param string $input Address typed by a person.
	 * @return array hops: [ source, rule id, code, to ]; end: final address; loop: bool.
	 */
	public static function trace( $input ) {
		$hops = array();
		$seen = array();
		$cur  = Url::to_source( $input );
		$loop = false;
		for ( $i = 0; $i < 10 && '' !== $cur; $i++ ) {
			$q     = strpos( $cur, '?' );
			$path  = false === $q ? $cur : substr( $cur, 0, $q );
			$query = false === $q ? '' : substr( $cur, $q + 1 );
			$k     = Url::key( $path, $query );
			if ( isset( $seen[ $k ] ) ) {
				$loop = true;
				break;
			}
			$seen[ $k ] = true;
			$found      = self::find( $path, $query );
			if ( ! $found ) {
				break;
			}
			list( $rule, $m ) = $found;
			$to               = self::destination( $rule, $m, $query );
			$hops[]           = array(
				'from' => $cur,
				'rule' => $rule['id'],
				'code' => $rule['code'],
				'type' => $rule['match_type'],
				'to'   => $to,
			);
			if ( '' === $to || '' === Url::internal_key( $to ) ) {
				break;
			}
			$cur = Url::to_source( $to );
		}
		return array(
			'hops' => $hops,
			'end'  => $hops ? end( $hops )['to'] : Url::absolute( Url::to_source( $input ) ),
			'loop' => $loop,
		);
	}
}
