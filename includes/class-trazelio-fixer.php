<?php
/**
 * Preview, apply and roll back fixes.
 *
 * @package Trazelio
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs a fix in resumable batches. Every changed value is backed up to a
 * custom table first, and a rollback only restores values that were not
 * edited again after the fix.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
 */
class Trazelio_Fixer {

	const OPTION = 'trazelio_runs';

	/**
	 * Rows per batch.
	 */
	const BATCH = 50;

	/**
	 * Number of finished runs kept in the history.
	 */
	const KEEP_RUNS = 20;

	/**
	 * Seconds after which an unfinished run no longer blocks a new one.
	 */
	const STALE_AFTER = 900;

	/**
	 * Backup table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'trazelio_backups';
	}

	/**
	 * Creates or updates the backup table.
	 */
	public static function install_table() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				run_id varchar(32) NOT NULL,
				source varchar(20) NOT NULL,
				object_id bigint(20) unsigned NOT NULL,
				field varchar(64) NOT NULL,
				label text NOT NULL,
				original_value longtext NOT NULL,
				new_hash char(32) NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY run_id (run_id)
			) {$charset};"
		);

		update_option( 'trazelio_db_version', TRAZELIO_DB_VERSION, false );
	}

	/**
	 * All stored runs, newest first.
	 *
	 * @return array[]
	 */
	public static function get_runs() {
		$runs = get_option( self::OPTION, array() );
		return is_array( $runs ) ? $runs : array();
	}

	/**
	 * One run.
	 *
	 * @param string $run_id Run id.
	 * @return array|null
	 */
	public static function get_run( $run_id ) {
		$runs = self::get_runs();
		return isset( $runs[ $run_id ] ) ? $runs[ $run_id ] : null;
	}

	/**
	 * Stores a run.
	 *
	 * @param array $run Run.
	 */
	private static function save_run( array $run ) {
		$runs               = self::get_runs();
		$run['updated']     = time();
		$runs[ $run['id'] ] = $run;

		uasort(
			$runs,
			function ( $a, $b ) {
				return $b['created'] <=> $a['created'];
			}
		);

		// Drop previews and keep the history bounded. Runs that still own
		// backups are never dropped automatically.
		$kept = 0;
		foreach ( $runs as $id => $item ) {
			if ( 'preview' === $item['mode'] && $id !== $run['id'] ) {
				unset( $runs[ $id ] );
				continue;
			}
			if ( 'apply' === $item['mode'] && ++$kept > self::KEEP_RUNS && in_array( $item['status'], array( 'rolled_back', 'empty' ), true ) ) {
				unset( $runs[ $id ] );
			}
		}

		update_option( self::OPTION, $runs, false );
	}

	/**
	 * Which replacement an item needs.
	 *
	 * @param array $item Scan item.
	 * @return array|WP_Error Array with from, to_scheme, to_host and only_scheme.
	 */
	public static function plan_for( array $item ) {
		if ( 'path' === $item['type'] ) {
			return new WP_Error( 'trazelio_not_fixable', __( 'Server paths are reported only. Update them in the settings of the plugin that stored them.', 'trazelio' ), array( 'status' => 400 ) );
		}

		if ( 'insecure' === $item['type'] ) {
			return array(
				'from'        => $item['key'],
				'to_scheme'   => 'https',
				'to_host'     => $item['key'],
				'only_scheme' => 'http',
			);
		}

		$home   = home_url();
		$scheme = wp_parse_url( $home, PHP_URL_SCHEME );
		$host   = wp_parse_url( $home, PHP_URL_HOST );
		$port   = wp_parse_url( $home, PHP_URL_PORT );

		return array(
			'from'        => $item['key'],
			'to_scheme'   => $scheme ? $scheme : 'https',
			'to_host'     => $host . ( $port ? ':' . $port : '' ),
			'only_scheme' => '',
		);
	}

	/**
	 * Starts a preview or an apply run.
	 *
	 * @param array  $item Scan item.
	 * @param string $mode "preview" or "apply".
	 * @return array|WP_Error
	 */
	public static function start( array $item, $mode ) {
		$plan = self::plan_for( $item );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		if ( 'apply' === $mode ) {
			foreach ( self::get_runs() as $run ) {
				if ( 'apply' === $run['mode'] && in_array( $run['status'], array( 'running', 'rolling_back' ), true ) && ( time() - $run['updated'] ) < self::STALE_AFTER ) {
					return new WP_Error( 'trazelio_busy', __( 'Another fix or rollback is still running. Wait for it to finish.', 'trazelio' ), array( 'status' => 409 ) );
				}
			}
		}

		$changed = array();
		foreach ( Trazelio_Sources::all() as $source ) {
			$changed[ $source ] = 0;
		}

		$run = array(
			'id'           => strtolower( wp_generate_password( 16, false, false ) ),
			'item'         => $item['id'],
			'type'         => $item['type'],
			'plan'         => $plan,
			'mode'         => 'apply' === $mode ? 'apply' : 'preview',
			'status'       => 'running',
			'source'       => 0,
			'cursor'       => 0,
			'created'      => time(),
			'updated'      => time(),
			'finished'     => 0,
			'changed'      => $changed,
			'replacements' => 0,
			'skipped'      => array(),
			'examples'     => array(),
			'restored'     => 0,
			'conflicts'    => array(),
			'backup_pos'   => 0,
		);
		self::save_run( $run );
		return $run;
	}

	/**
	 * Processes one batch of a run.
	 *
	 * @param string $run_id Run id.
	 * @return array|WP_Error
	 */
	public static function step( $run_id ) {
		global $wpdb;

		$run = self::get_run( $run_id );
		if ( ! $run ) {
			return new WP_Error( 'trazelio_no_run', __( 'This fix no longer exists.', 'trazelio' ), array( 'status' => 404 ) );
		}
		if ( 'running' !== $run['status'] ) {
			return $run;
		}

		$sources = Trazelio_Sources::all();
		if ( ! isset( $sources[ $run['source'] ] ) ) {
			return self::finish( $run );
		}

		$plan     = $run['plan'];
		$replacer = new Trazelio_Replacer( $plan['from'], $plan['to_scheme'], $plan['to_host'], $plan['only_scheme'] );
		$source   = $sources[ $run['source'] ];
		$rows     = Trazelio_Sources::fetch( $source, $run['cursor'], self::BATCH, $plan['from'] );

		foreach ( $rows as $row ) {
			$run['cursor'] = $row['id'];
			$row_changed   = false;

			foreach ( $row['fields'] as $field => $raw ) {
				$count  = 0;
				$unsafe = false;
				$new    = $replacer->replace_raw( $raw, $count, $unsafe );

				if ( $unsafe ) {
					if ( count( $run['skipped'] ) < 50 ) {
						$run['skipped'][] = $row['label'];
					}
					continue;
				}
				if ( 0 === $count || $new === $raw ) {
					continue;
				}

				if ( 'apply' === $run['mode'] ) {
					$saved = $wpdb->insert(
						self::table(),
						array(
							'run_id'         => $run['id'],
							'source'         => $source,
							'object_id'      => $row['id'],
							'field'          => $field,
							'label'          => $row['label'],
							'original_value' => $raw,
							'new_hash'       => md5( $new ),
							'created_at'     => current_time( 'mysql', true ),
						),
						array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
					);

					// Never change a value that could not be backed up.
					if ( ! $saved || ! Trazelio_Sources::write_raw( $source, $row['id'], $field, $new ) ) {
						if ( count( $run['skipped'] ) < 50 ) {
							$run['skipped'][] = $row['label'];
						}
						continue;
					}
				}

				$run['replacements'] += $count;
				$row_changed          = true;

				if ( count( $run['examples'] ) < 10 ) {
					$run['examples'][] = array(
						'label'  => $row['label'],
						'source' => $source,
						'count'  => $count,
						'before' => self::excerpt( $raw, $plan['from'] ),
						'after'  => self::excerpt( $new, $plan['to_host'] ),
					);
				}
			}

			if ( $row_changed ) {
				++$run['changed'][ $source ];
			}
		}

		if ( count( $rows ) < self::BATCH ) {
			++$run['source'];
			$run['cursor'] = 0;
			if ( ! isset( $sources[ $run['source'] ] ) ) {
				return self::finish( $run );
			}
		}

		self::save_run( $run );
		return $run;
	}

	/**
	 * Marks a run as finished.
	 *
	 * @param array $run Run.
	 * @return array
	 */
	private static function finish( array $run ) {
		$run['status']   = array_sum( $run['changed'] ) > 0 ? 'done' : 'empty';
		$run['finished'] = time();
		self::save_run( $run );

		if ( 'apply' === $run['mode'] ) {
			Trazelio_Scanner::forget( $run['item'] );
		}
		return $run;
	}

	/**
	 * Restores one batch of backups of a run.
	 *
	 * @param string $run_id Run id.
	 * @return array|WP_Error
	 */
	public static function rollback_step( $run_id ) {
		global $wpdb;

		$run = self::get_run( $run_id );
		if ( ! $run || 'apply' !== $run['mode'] ) {
			return new WP_Error( 'trazelio_no_run', __( 'This fix no longer exists.', 'trazelio' ), array( 'status' => 404 ) );
		}
		if ( 'running' === $run['status'] && ( time() - $run['updated'] ) < self::STALE_AFTER ) {
			return new WP_Error( 'trazelio_busy', __( 'This fix is still running. Wait for it to finish before rolling it back.', 'trazelio' ), array( 'status' => 409 ) );
		}
		if ( 'rolled_back' === $run['status'] ) {
			return $run;
		}

		$run['status'] = 'rolling_back';
		$table         = self::table();
		$backups       = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE run_id = %s AND id > %d ORDER BY id ASC LIMIT %d', $table, $run['id'], $run['backup_pos'], self::BATCH ) );

		foreach ( (array) $backups as $backup ) {
			$run['backup_pos'] = (int) $backup->id;
			$current           = Trazelio_Sources::get_raw( $backup->source, (int) $backup->object_id, $backup->field );

			if ( null !== $current && md5( $current ) === $backup->new_hash ) {
				Trazelio_Sources::write_raw( $backup->source, (int) $backup->object_id, $backup->field, $backup->original_value );
				++$run['restored'];
			} elseif ( count( $run['conflicts'] ) < 50 ) {
				$run['conflicts'][] = $backup->label;
			}
		}

		if ( count( (array) $backups ) < self::BATCH ) {
			$run['status'] = 'rolled_back';
			$wpdb->delete( $table, array( 'run_id' => $run['id'] ), array( '%s' ) );
		}

		self::save_run( $run );
		return $run;
	}

	/**
	 * Deletes a finished run and its backups. The fix itself stays in place.
	 *
	 * @param string $run_id Run id.
	 * @return true|WP_Error
	 */
	public static function delete( $run_id ) {
		global $wpdb;

		$runs = self::get_runs();
		if ( ! isset( $runs[ $run_id ] ) ) {
			return new WP_Error( 'trazelio_no_run', __( 'This fix no longer exists.', 'trazelio' ), array( 'status' => 404 ) );
		}
		$run = $runs[ $run_id ];
		if ( in_array( $run['status'], array( 'running', 'rolling_back' ), true ) && ( time() - $run['updated'] ) < self::STALE_AFTER ) {
			return new WP_Error( 'trazelio_busy', __( 'This fix is still running.', 'trazelio' ), array( 'status' => 409 ) );
		}

		$wpdb->delete( self::table(), array( 'run_id' => $run_id ), array( '%s' ) );
		unset( $runs[ $run_id ] );
		update_option( self::OPTION, $runs, false );
		return true;
	}

	/**
	 * Number of stored backups of a run.
	 *
	 * @param string $run_id Run id.
	 * @return int
	 */
	public static function backup_count( $run_id ) {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE run_id = %s', $table, $run_id ) );
	}

	/**
	 * A short excerpt around the first occurrence of a needle.
	 *
	 * @param string $value  Value.
	 * @param string $needle Needle.
	 * @return string
	 */
	private static function excerpt( $value, $needle ) {
		$pos = stripos( $value, $needle );
		if ( false === $pos ) {
			return wp_html_excerpt( $value, 120, '…' );
		}
		$start = max( 0, $pos - 40 );
		$text  = substr( $value, $start, strlen( $needle ) + 100 );
		return ( $start > 0 ? '…' : '' ) . wp_check_invalid_utf8( $text, true ) . '…';
	}
}
