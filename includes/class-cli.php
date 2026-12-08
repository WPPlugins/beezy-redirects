<?php
namespace BeezyRedirects;

defined( 'ABSPATH' ) || exit;

/**
 * Manage redirects from the command line.
 */
final class Cli {

	public static function init() {
		\WP_CLI::add_command( 'beezy-redirects', __CLASS__ );
	}

	/**
	 * Lists redirects.
	 *
	 * ## OPTIONS
	 *
	 * [--search=<text>]
	 * : Only rules containing this text.
	 *
	 * [--format=<format>]
	 * : table, csv, json. Default: table.
	 *
	 * @subcommand list
	 *
	 * @param array $args  Arguments.
	 * @param array $assoc Options.
	 */
	public function list_( $args, $assoc ) {
		$res = Store::query(
			array(
				'search'   => $assoc['search'] ?? '',
				'per_page' => 200,
			)
		);
		\WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $res['rows'], array( 'id', 'source', 'target', 'code', 'match_type', 'enabled', 'hits' ) );
	}

	/**
	 * Adds a redirect.
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : Old address, such as /old-page/.
	 *
	 * [<target>]
	 * : New address. Not needed for 410 and 451.
	 *
	 * [--code=<code>]
	 * : 301, 302, 307, 308, 410 or 451. Default: the setting.
	 *
	 * [--type=<type>]
	 * : exact, wildcard or regex. Default: exact.
	 *
	 * @param array $args  Arguments.
	 * @param array $assoc Options.
	 */
	public function add( $args, $assoc ) {
		$saved = Store::save(
			array(
				'source'     => $args[0],
				'target'     => $args[1] ?? '',
				'code'       => $assoc['code'] ?? Settings::get( 'default_code' ),
				'match_type' => $assoc['type'] ?? 'exact',
			)
		);
		if ( is_wp_error( $saved ) ) {
			\WP_CLI::error( $saved->get_error_message() );
		}
		\WP_CLI::success( sprintf( 'Redirect %d added.', $saved['id'] ) );
	}

	/**
	 * Deletes redirects by id.
	 *
	 * <id>...
	 * : One or more ids.
	 *
	 * @param array $args Arguments.
	 */
	public function delete( $args ) {
		\WP_CLI::success( sprintf( '%d deleted.', Store::delete( $args ) ) );
	}

	/**
	 * Shows where an address goes.
	 *
	 * <url>
	 * : Address on this site.
	 *
	 * @param array $args Arguments.
	 */
	public function test( $args ) {
		$t = Matcher::trace( $args[0] );
		if ( ! $t['hops'] ) {
			\WP_CLI::log( 'No redirect.' );
			return;
		}
		foreach ( $t['hops'] as $h ) {
			\WP_CLI::log( sprintf( '%s  →  %s  (%d, rule %d)', $h['from'], $h['to'] ? $h['to'] : '-', $h['code'], $h['rule'] ) );
		}
		if ( $t['loop'] ) {
			\WP_CLI::warning( 'Loop.' );
		}
	}

	/**
	 * Imports a CSV file (source, target, code, type, enabled, note) or another plugin's rules.
	 *
	 * ## OPTIONS
	 *
	 * <from>
	 * : A CSV file path, or one of: redirection, rankmath, yoast, eps, srm, simple301.
	 *
	 * @param array $args Arguments.
	 */
	public function import( $args ) {
		$from = $args[0];
		if ( isset( Import::readers()[ $from ] ) ) {
			$res = Import::save_rows( Import::read( $from ) );
		} elseif ( is_readable( $from ) ) {
			$res = Import::save_rows( Import::parse_csv( (string) file_get_contents( $from ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file given on the command line.
		} else {
			\WP_CLI::error( 'Not a readable file or a known plugin.' );
			return;
		}
		\WP_CLI::success( sprintf( '%d added, %d skipped.', $res['added'], $res['skipped'] ) );
		foreach ( $res['errors'] as $e ) {
			\WP_CLI::warning( $e );
		}
	}

	/**
	 * Prints all redirects as CSV.
	 */
	public function export() {
		\WP_CLI::line( rtrim( Import::export_csv() ) );
	}
}
