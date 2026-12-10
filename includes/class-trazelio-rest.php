<?php
/**
 * REST API used by the admin screen.
 *
 * @package Trazelio
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the trazelio/v1 routes. Every route requires manage_options.
 */
class Trazelio_Rest {

	const NAMESPACE_V1 = 'trazelio/v1';

	/**
	 * Registers routes.
	 */
	public static function register() {
		$admin = array( __CLASS__, 'can_manage' );

		register_rest_route(
			self::NAMESPACE_V1,
			'/scan',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_scan' ),
					'permission_callback' => $admin,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'start_scan' ),
					'permission_callback' => $admin,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/scan/step',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'step_scan' ),
				'permission_callback' => $admin,
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/items/locations',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_locations' ),
				'permission_callback' => $admin,
				'args'                => array(
					'item' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/settings',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'save_settings' ),
				'permission_callback' => $admin,
				'args'                => array(
					'ignored_hosts' => array(
						'type'     => 'string',
						'required' => false,
					),
					'add_host'      => array(
						'type'     => 'string',
						'required' => false,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/fix',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'start_fix' ),
				'permission_callback' => $admin,
				'args'                => array(
					'item' => array(
						'type'     => 'string',
						'required' => true,
					),
					'mode' => array(
						'type'     => 'string',
						'enum'     => array( 'preview', 'apply' ),
						'required' => true,
					),
				),
			)
		);

		$run_arg = array(
			'run' => array(
				'type'     => 'string',
				'pattern'  => '^[a-z0-9]{16}$',
				'required' => true,
			),
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/fix/step',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'step_fix' ),
				'permission_callback' => $admin,
				'args'                => $run_arg,
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/runs',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_runs' ),
					'permission_callback' => $admin,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( __CLASS__, 'delete_run' ),
					'permission_callback' => $admin,
					'args'                => $run_arg,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/runs/rollback',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'rollback' ),
				'permission_callback' => $admin,
				'args'                => $run_arg,
			)
		);
	}

	/**
	 * Permission check.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * GET /scan.
	 *
	 * @return WP_REST_Response
	 */
	public static function get_scan() {
		return rest_ensure_response( self::scan_payload( Trazelio_Scanner::get_state() ) );
	}

	/**
	 * POST /scan.
	 *
	 * @return WP_REST_Response
	 */
	public static function start_scan() {
		return rest_ensure_response( self::scan_payload( Trazelio_Scanner::start() ) );
	}

	/**
	 * POST /scan/step.
	 *
	 * @return WP_REST_Response
	 */
	public static function step_scan() {
		return rest_ensure_response( self::scan_payload( Trazelio_Scanner::step() ) );
	}

	/**
	 * Public shape of the scan state, without the stored locations.
	 *
	 * @param array $state State.
	 * @return array
	 */
	private static function scan_payload( array $state ) {
		$items = array();
		foreach ( $state['items'] as $item ) {
			$plan    = Trazelio_Fixer::plan_for( $item );
			$items[] = array(
				'id'        => $item['id'],
				'type'      => $item['type'],
				'key'       => $item['key'],
				'count'     => (int) $item['count'],
				'rows'      => (int) $item['rows'],
				'sample'    => $item['sample'],
				'confirmed' => (bool) $item['confirmed'],
				'sources'   => $item['sources'],
				'fixable'   => ! is_wp_error( $plan ),
				'target'    => is_wp_error( $plan ) ? '' : $plan['to_scheme'] . '://' . $plan['to_host'],
			);
		}

		$order = array(
			'dev'      => 0,
			'staging'  => 1,
			'foreign'  => 2,
			'insecure' => 3,
			'path'     => 4,
		);
		usort(
			$items,
			function ( $a, $b ) use ( $order ) {
				if ( $a['confirmed'] !== $b['confirmed'] ) {
					return $a['confirmed'] ? -1 : 1;
				}
				if ( $order[ $a['type'] ] !== $order[ $b['type'] ] ) {
					return $order[ $a['type'] ] <=> $order[ $b['type'] ];
				}
				return $b['count'] <=> $a['count'];
			}
		);

		$sources = Trazelio_Sources::all();
		return array(
			'status'   => $state['status'],
			'started'  => (int) $state['started'],
			'finished' => (int) $state['finished'],
			'current'  => isset( $sources[ $state['source'] ] ) ? Trazelio_Sources::label( $sources[ $state['source'] ] ) : '',
			'progress' => count( $sources ) ? min( 100, (int) floor( $state['source'] * 100 / count( $sources ) ) ) : 100,
			'scanned'  => $state['scanned'],
			'items'    => $items,
		);
	}

	/**
	 * GET /items/locations.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_locations( WP_REST_Request $request ) {
		$item = self::find_item( $request['item'] );
		if ( is_wp_error( $item ) ) {
			return $item;
		}

		$locations = array();
		foreach ( $item['locations'] as $location ) {
			list( $source, $id, $field, $label, $parent ) = $location;

			$locations[] = array(
				'source' => Trazelio_Sources::label( $source ),
				'id'     => (int) $id,
				'field'  => $field,
				'label'  => $label,
				'edit'   => Trazelio_Sources::edit_link( $source, (int) $parent ),
			);
		}

		return rest_ensure_response(
			array(
				'item'      => $item['id'],
				'total'     => (int) $item['rows'],
				'locations' => $locations,
			)
		);
	}

	/**
	 * POST /settings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function save_settings( WP_REST_Request $request ) {
		$hosts = Trazelio_Plugin::ignored_hosts();

		if ( null !== $request['ignored_hosts'] ) {
			$hosts = Trazelio_Plugin::parse_hosts( (string) $request['ignored_hosts'] );
		}

		if ( null !== $request['add_host'] ) {
			$add = Trazelio_Plugin::parse_hosts( (string) $request['add_host'] );
			foreach ( $add as $host ) {
				Trazelio_Scanner::forget_host( $host );
			}
			$hosts = array_values( array_unique( array_merge( $hosts, $add ) ) );
		}

		Trazelio_Plugin::save_ignored_hosts( $hosts );

		return rest_ensure_response( array( 'ignored_hosts' => Trazelio_Plugin::ignored_hosts() ) );
	}

	/**
	 * POST /fix.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function start_fix( WP_REST_Request $request ) {
		$item = self::find_item( $request['item'] );
		if ( is_wp_error( $item ) ) {
			return $item;
		}

		$run = Trazelio_Fixer::start( $item, $request['mode'] );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		return rest_ensure_response( self::run_payload( $run ) );
	}

	/**
	 * POST /fix/step.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function step_fix( WP_REST_Request $request ) {
		$run = Trazelio_Fixer::step( $request['run'] );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		return rest_ensure_response( self::run_payload( $run ) );
	}

	/**
	 * GET /runs.
	 *
	 * @return WP_REST_Response
	 */
	public static function get_runs() {
		$runs = array();
		foreach ( Trazelio_Fixer::get_runs() as $run ) {
			if ( 'apply' === $run['mode'] ) {
				$runs[] = self::run_payload( $run );
			}
		}
		return rest_ensure_response( $runs );
	}

	/**
	 * DELETE /runs.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function delete_run( WP_REST_Request $request ) {
		$result = Trazelio_Fixer::delete( $request['run'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * POST /runs/rollback.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rollback( WP_REST_Request $request ) {
		$run = Trazelio_Fixer::rollback_step( $request['run'] );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		return rest_ensure_response( self::run_payload( $run ) );
	}

	/**
	 * Public shape of a run.
	 *
	 * @param array $run Run.
	 * @return array
	 */
	private static function run_payload( array $run ) {
		$sources = Trazelio_Sources::all();
		$changed = array();
		foreach ( $run['changed'] as $source => $rows ) {
			$changed[] = array(
				'source' => Trazelio_Sources::label( $source ),
				'rows'   => (int) $rows,
			);
		}

		return array(
			'id'           => $run['id'],
			'type'         => $run['type'],
			'mode'         => $run['mode'],
			'status'       => $run['status'],
			'from'         => $run['plan']['from'],
			'to'           => $run['plan']['to_scheme'] . '://' . $run['plan']['to_host'],
			'only_scheme'  => $run['plan']['only_scheme'],
			'created'      => (int) $run['created'],
			'finished'     => (int) $run['finished'],
			'stale'        => in_array( $run['status'], array( 'running', 'rolling_back' ), true ) && ( time() - $run['updated'] ) >= Trazelio_Fixer::STALE_AFTER,
			'progress'     => count( $sources ) ? min( 100, (int) floor( $run['source'] * 100 / count( $sources ) ) ) : 100,
			'changed'      => $changed,
			'total_rows'   => array_sum( $run['changed'] ),
			'replacements' => (int) $run['replacements'],
			'skipped'      => $run['skipped'],
			'examples'     => $run['examples'],
			'restored'     => (int) $run['restored'],
			'conflicts'    => $run['conflicts'],
			'backups'      => 'apply' === $run['mode'] ? Trazelio_Fixer::backup_count( $run['id'] ) : 0,
		);
	}

	/**
	 * Looks up a scan item.
	 *
	 * @param string $id Item id.
	 * @return array|WP_Error
	 */
	private static function find_item( $id ) {
		$state = Trazelio_Scanner::get_state();
		if ( ! isset( $state['items'][ $id ] ) ) {
			return new WP_Error( 'trazelio_no_item', __( 'This finding is no longer in the scan results. Run a new scan.', 'trazelio-migration-leftover-url-scanner' ), array( 'status' => 404 ) );
		}
		return $state['items'][ $id ];
	}
}
