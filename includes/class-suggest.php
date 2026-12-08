<?php
namespace BeezyRedirects;

defined( 'ABSPATH' ) || exit;

/**
 * Suggests an existing page for an address that gives a 404, by comparing
 * the words of the address with the slugs of published content.
 */
final class Suggest {

	const CACHE = 'beezy_redirects_slugs';

	public static function init() {
		add_action( 'save_post', array( __CLASS__, 'flush' ) );
		add_action( 'deleted_post', array( __CLASS__, 'flush' ) );
		add_action( 'edited_term', array( __CLASS__, 'flush' ) );
	}

	public static function flush() {
		delete_transient( self::CACHE );
	}

	/** Slugs of published content: [ [ slug, kind, id ] ]. */
	public static function candidates() {
		$c = get_transient( self::CACHE );
		if ( is_array( $c ) ) {
			return $c;
		}
		global $wpdb;
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		$c     = array();
		if ( $types ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ID, post_name FROM %i WHERE post_status = %s AND post_name <> %s AND post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') ORDER BY post_date DESC LIMIT 6000', array_merge( array( $wpdb->posts, 'publish', '' ), $types ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %s per post type.
			foreach ( (array) $rows as $r ) {
				$c[] = array( rawurldecode( $r['post_name'] ), 'p', (int) $r['ID'] );
			}
		}
		$tax = array_values( get_taxonomies( array( 'public' => true ) ) );
		if ( $tax ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $tax,
					'hide_empty' => true,
					'number'     => 1500,
					'fields'     => 'all',
				)
			);
			foreach ( is_array( $terms ) ? $terms : array() as $t ) {
				$c[] = array( rawurldecode( $t->slug ), 't', (int) $t->term_id );
			}
		}
		set_transient( self::CACHE, $c, 12 * HOUR_IN_SECONDS );
		return $c;
	}

	/** The words of the last useful part of an address. */
	public static function words_of( $path ) {
		$path  = rawurldecode( (string) strtok( $path, '?' ) );
		$parts = array_values( array_filter( explode( '/', strtolower( $path ) ), 'strlen' ) );
		while ( $parts && preg_match( '#^(page|\d+|amp|feed|embed|index\.(php|html?))$#', end( $parts ) ) ) {
			array_pop( $parts );
		}
		if ( ! $parts ) {
			return '';
		}
		$last = (string) preg_replace( '#\.(html?|php|aspx?)$#', '', end( $parts ) );
		return sanitize_title( $last );
	}

	public static function score( $a, $b ) {
		if ( $a === $b ) {
			return 1.0;
		}
		$wa = array_filter( explode( '-', $a ), 'strlen' );
		$wb = array_filter( explode( '-', $b ), 'strlen' );
		$j  = ( $wa && $wb ) ? count( array_intersect( $wa, $wb ) ) / count( array_unique( array_merge( $wa, $wb ) ) ) : 0;
		$l  = 0;
		if ( strlen( $a ) <= 255 && strlen( $b ) <= 255 ) {
			$l = 1 - levenshtein( $a, $b ) / max( strlen( $a ), strlen( $b ) );
		}
		return max( $j, $l );
	}

	/**
	 * The best page for an address, or null.
	 *
	 * @param string $path Address that gives a 404.
	 * @return array|null url, title, score (0-100).
	 */
	public static function for_path( $path ) {
		$want = self::words_of( $path );
		if ( strlen( $want ) < 3 ) {
			return null;
		}
		$pre = apply_filters( 'beezy_redirects_suggest', null, $path, $want );
		if ( is_array( $pre ) ) {
			return $pre;
		}
		$best = null;
		$top  = 0.0;
		foreach ( self::candidates() as $c ) {
			$s = self::score( $want, $c[0] );
			if ( $s > $top ) {
				$top  = $s;
				$best = $c;
				if ( 1.0 === $s ) {
					break;
				}
			}
		}
		if ( ! $best || $top < 0.6 ) {
			return null;
		}
		if ( 'p' === $best[1] ) {
			$url   = get_permalink( $best[2] );
			$title = get_the_title( $best[2] );
		} else {
			$term  = get_term( $best[2] );
			$url   = $term && ! is_wp_error( $term ) ? get_term_link( $term ) : '';
			$title = $term && ! is_wp_error( $term ) ? $term->name : '';
		}
		if ( ! $url || is_wp_error( $url ) || Url::source_key( Url::to_source( $url ) ) === Url::source_key( Url::to_source( $path ) ) ) {
			return null;
		}
		return array(
			'url'   => Url::to_source( $url ),
			'title' => html_entity_decode( wp_strip_all_tags( (string) $title ), ENT_QUOTES ),
			'score' => (int) round( $top * 100 ),
		);
	}
}
