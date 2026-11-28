<?php
/**
 * WP-CLI commands.
 *
 * @package Trazelio
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Scan for and fix migration leftovers from the command line.
 */
class Trazelio_CLI {

	/**
	 * Scans the database and lists migration leftovers.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp trazelio scan
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function scan( $args, $assoc_args ) {
		$state = Trazelio_Scanner::run_all();
		$rows  = array();

		foreach ( $state['items'] as $item ) {
			$plan   = Trazelio_Fixer::plan_for( $item );
			$rows[] = array(
				'id'        => $item['id'],
				'type'      => $item['type'],
				'address'   => $item['key'],
				'found'     => $item['count'],
				'values'    => $item['rows'],
				'confirmed' => $item['confirmed'] ? 'yes' : 'no',
				'fix_to'    => is_wp_error( $plan ) ? '-' : $plan['to_scheme'] . '://' . $plan['to_host'],
			);
		}

		if ( ! $rows ) {
			WP_CLI::success( 'No migration leftovers found.' );
			return;
		}

		WP_CLI\Utils\format_items( WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' ), $rows, array_keys( $rows[0] ) );
	}

	/**
	 * Fixes one finding from the last scan.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Finding id from `wp trazelio scan`, for example "dev|localhost:8080".
	 *
	 * [--dry-run]
	 * : Only count what would change.
	 *
	 * [--yes]
	 * : Skip the confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp trazelio fix "foreign|old-domain.com" --dry-run
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function fix( $args, $assoc_args ) {
		$state = Trazelio_Scanner::get_state();
		$id    = $args[0];

		if ( ! isset( $state['items'][ $id ] ) ) {
			WP_CLI::error( 'Finding not found. Run `wp trazelio scan` first and copy the id.' );
		}

		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$plan    = Trazelio_Fixer::plan_for( $state['items'][ $id ] );
		if ( is_wp_error( $plan ) ) {
			WP_CLI::error( $plan->get_error_message() );
		}

		if ( ! $dry_run ) {
			WP_CLI::confirm( sprintf( 'Replace %s with %s://%s? A backup of every changed value is kept for rollback.', $plan['from'], $plan['to_scheme'], $plan['to_host'] ), $assoc_args );
		}

		$run = Trazelio_Fixer::start( $state['items'][ $id ], $dry_run ? 'preview' : 'apply' );
		if ( is_wp_error( $run ) ) {
			WP_CLI::error( $run->get_error_message() );
		}

		while ( 'running' === $run['status'] ) {
			$run = Trazelio_Fixer::step( $run['id'] );
			if ( is_wp_error( $run ) ) {
				WP_CLI::error( $run->get_error_message() );
			}
		}

		foreach ( $run['skipped'] as $label ) {
			WP_CLI::warning( 'Skipped (not safe to rewrite): ' . $label );
		}

		$message = sprintf( '%d addresses in %d values', $run['replacements'], array_sum( $run['changed'] ) );
		if ( $dry_run ) {
			WP_CLI::success( 'Dry run: would replace ' . $message . '.' );
		} else {
			WP_CLI::success( 'Replaced ' . $message . '. Roll back with: wp trazelio rollback ' . $run['id'] );
		}
	}

	/**
	 * Rolls back a fix.
	 *
	 * ## OPTIONS
	 *
	 * <run>
	 * : Run id printed by `wp trazelio fix`.
	 *
	 * @param array $args Positional arguments.
	 */
	public function rollback( $args ) {
		do {
			$run = Trazelio_Fixer::rollback_step( $args[0] );
			if ( is_wp_error( $run ) ) {
				WP_CLI::error( $run->get_error_message() );
			}
		} while ( 'rolling_back' === $run['status'] );

		foreach ( $run['conflicts'] as $label ) {
			WP_CLI::warning( 'Edited after the fix, left alone: ' . $label );
		}
		WP_CLI::success( sprintf( 'Restored %d values.', $run['restored'] ) );
	}
}

WP_CLI::add_command( 'trazelio', 'Trazelio_CLI' );
