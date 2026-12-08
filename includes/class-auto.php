<?php
namespace BeezyRedirects;

defined( 'ABSPATH' ) || exit;

/**
 * Automatic redirects when the address of a published post, page or term
 * changes (new slug, new parent, new category base…).
 */
final class Auto {

	/** @var array Term links before an edit, by term id. */
	private static $term_before = array();

	public static function init() {
		add_action( 'post_updated', array( __CLASS__, 'post_updated' ), 10, 3 );
		add_action( 'edit_terms', array( __CLASS__, 'term_before' ), 10, 2 );
		add_action( 'edited_term', array( __CLASS__, 'term_after' ), 10, 3 );
	}

	/**
	 * @param int      $id     Post ID.
	 * @param \WP_Post $after  Post after the update.
	 * @param \WP_Post $before Post before the update.
	 */
	public static function post_updated( $id, $after, $before ) {
		if ( ! Settings::get( 'auto_posts' ) || 'publish' !== $before->post_status || 'publish' !== $after->post_status ) {
			return;
		}
		if ( ! is_post_type_viewable( $after->post_type ) || wp_is_post_revision( $id ) || ! apply_filters( 'beezy_redirects_auto_post', true, $after, $before ) ) {
			return;
		}
		if ( $before->post_name === $after->post_name && (int) $before->post_parent === (int) $after->post_parent ) {
			return;
		}
		$old = get_permalink( $before );
		$new = get_permalink( $after );
		if ( ! $old || ! $new || $old === $new ) {
			return;
		}
		/* translators: %s: post title */
		self::add( $old, $new, sprintf( __( 'Address of "%s" changed', 'beezy-redirects' ), wp_strip_all_tags( $after->post_title ) ) );

		// Children of a page move with it.
		if ( is_post_type_hierarchical( $after->post_type ) ) {
			$old_base = Url::to_source( $old );
			$new_base = Url::to_source( $new );
			$kids     = get_pages(
				array(
					'child_of'    => $id,
					'post_type'   => $after->post_type,
					'post_status' => 'publish',
					'number'      => 300,
				)
			);
			foreach ( (array) $kids as $kid ) {
				$kid_new = Url::to_source( get_permalink( $kid ) );
				if ( 0 === strpos( $kid_new, $new_base ) ) {
					/* translators: %s: page title */
					self::add( $old_base . substr( $kid_new, strlen( $new_base ) ), $kid_new, sprintf( __( 'Parent page of "%s" changed', 'beezy-redirects' ), wp_strip_all_tags( $kid->post_title ) ) );
				}
			}
		}
	}

	public static function term_before( $term_id, $taxonomy ) {
		if ( ! Settings::get( 'auto_terms' ) || ! is_taxonomy_viewable( $taxonomy ) ) {
			return;
		}
		$link = get_term_link( (int) $term_id, $taxonomy );
		if ( ! is_wp_error( $link ) ) {
			self::$term_before[ (int) $term_id ] = $link;
		}
	}

	public static function term_after( $term_id, $tt_id, $taxonomy ) {
		if ( empty( self::$term_before[ (int) $term_id ] ) ) {
			return;
		}
		clean_term_cache( (int) $term_id, $taxonomy );
		$new = get_term_link( (int) $term_id, $taxonomy );
		$old = self::$term_before[ (int) $term_id ];
		unset( self::$term_before[ (int) $term_id ] );
		if ( is_wp_error( $new ) || $new === $old ) {
			return;
		}
		$term = get_term( (int) $term_id, $taxonomy );
		/* translators: %s: category or tag name */
		self::add( $old, $new, sprintf( __( 'Address of "%s" changed', 'beezy-redirects' ), $term && ! is_wp_error( $term ) ? $term->name : '' ) );
	}

	/**
	 * Adds old → new, removes a rule that would now loop (new → old) and
	 * points rules that went to the old address straight to the new one.
	 *
	 * @param string $old  Old address.
	 * @param string $new  New address.
	 * @param string $note Note on the rule.
	 * @return array|\WP_Error|null
	 */
	public static function add( $old, $new, $note ) {
		$old_src = Url::to_source( $old );
		$new_src = Url::to_source( $new );
		if ( '' === $old_src || '' === $new_src || Url::source_key( $old_src ) === Url::source_key( $new_src ) ) {
			return null;
		}
		$old_key = Url::source_key( $old_src );
		$new_key = Url::source_key( $new_src );

		// The new address had a rule (an earlier rename back): it must go.
		foreach ( Store::by_key( $new_key ) as $r ) {
			Store::delete( array( $r['id'] ) );
		}
		// Rules that ended at the old address now end at the new one.
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, target FROM %i WHERE target <> %s', Store::table(), '' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $rows as $r ) {
			if ( Url::internal_key( $r['target'] ) === $old_key ) {
				Store::set_target( (int) $r['id'], $new_src );
			}
		}
		$existing = Store::by_key( $old_key );
		$data     = array(
			'source'     => $old_src,
			'target'     => $new_src,
			'match_type' => 'exact',
			'code'       => 301,
			'origin'     => 'auto',
			'note'       => $note,
		);
		$saved    = Store::save( $data, $existing ? $existing[0]['id'] : null );
		do_action( 'beezy_redirects_auto_added', $saved, $old, $new );
		return $saved;
	}
}
