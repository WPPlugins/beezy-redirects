<?php
namespace BeezyRedirects;

defined( 'ABSPATH' ) || exit;

/**
 * Redirects that lead to another redirect (A → B → C) or back to where
 * they started. Each extra hop costs visitors time and search engines
 * may stop following after a few.
 */
final class Chains {

	/**
	 * @return array[] rule id, source, steps (addresses), final, loop.
	 */
	public static function find() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, source, target, code FROM %i WHERE enabled = 1 AND match_type = %s AND code < 400', Store::table(), 'exact' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$by   = array();
		foreach ( (array) $rows as $r ) {
			$by[ Url::source_key( $r['source'] ) ] = $r;
		}
		$out = array();
		foreach ( $by as $key => $r ) {
			$steps = array( $r['source'] );
			$seen  = array( $key => true );
			$cur   = $r;
			$loop  = false;
			for ( $i = 0; $i < 20; $i++ ) {
				$next = Url::internal_key( $cur['target'] );
				if ( '' === $next || ! isset( $by[ $next ] ) ) {
					break;
				}
				if ( isset( $seen[ $next ] ) ) {
					$loop = true;
					break;
				}
				$seen[ $next ] = true;
				$steps[]       = $by[ $next ]['source'];
				$cur           = $by[ $next ];
			}
			if ( count( $steps ) > 1 || $loop ) {
				$out[] = array(
					'id'    => (int) $r['id'],
					'steps' => $steps,
					'final' => $loop ? '' : $cur['target'],
					'loop'  => $loop,
				);
			}
		}
		return $out;
	}

	/**
	 * Points each chained rule straight at its final address.
	 *
	 * @param int[]|null $ids Only these rules; null for all.
	 * @return int Rules changed.
	 */
	public static function flatten( $ids = null ) {
		$n = 0;
		foreach ( self::find() as $c ) {
			if ( $c['loop'] || '' === $c['final'] || ( null !== $ids && ! in_array( $c['id'], $ids, true ) ) ) {
				continue;
			}
			Store::set_target( $c['id'], $c['final'] );
			++$n;
		}
		if ( $n ) {
			Store::rebuild_index();
		}
		return $n;
	}
}
