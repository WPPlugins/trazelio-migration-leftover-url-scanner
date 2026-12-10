<?php
/**
 * Database sources that are scanned and fixed.
 *
 * @package Trazelio
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and writes the database columns Trazelio works on. Direct queries are
 * used on purpose: batches must be resumable by primary key, and values must
 * be written byte for byte without content filters changing them.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
 */
class Trazelio_Sources {

	/**
	 * Source identifiers in scan order.
	 *
	 * @return string[]
	 */
	public static function all() {
		return array( 'posts', 'postmeta', 'termmeta', 'options' );
	}

	/**
	 * Human readable source label.
	 *
	 * @param string $source Source identifier.
	 * @return string
	 */
	public static function label( $source ) {
		$labels = array(
			'posts'    => __( 'Post content', 'trazelio-migration-leftover-url-scanner' ),
			'postmeta' => __( 'Post meta', 'trazelio-migration-leftover-url-scanner' ),
			'termmeta' => __( 'Term meta', 'trazelio-migration-leftover-url-scanner' ),
			'options'  => __( 'Options', 'trazelio-migration-leftover-url-scanner' ),
		);
		return isset( $labels[ $source ] ) ? $labels[ $source ] : $source;
	}

	/**
	 * Fetches the next batch of rows of a source.
	 *
	 * @param string $source   Source identifier.
	 * @param int    $after_id Only rows with a greater primary key are returned.
	 * @param int    $limit    Batch size.
	 * @param string $needle   Optional text that must appear in the value.
	 * @return array[] Rows with the keys id, label, link and fields (field => raw value).
	 */
	public static function fetch( $source, $after_id, $limit, $needle = '' ) {
		global $wpdb;

		$after_id = (int) $after_id;
		$limit    = max( 1, (int) $limit );
		$like     = '' === $needle ? '' : '%' . $wpdb->esc_like( $needle ) . '%';
		$rows     = array();

		switch ( $source ) {
			case 'posts':
				if ( '' === $like ) {
					$results = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_type, post_content, post_excerpt FROM {$wpdb->posts} WHERE ID > %d AND post_type <> 'revision' AND post_status <> 'auto-draft' ORDER BY ID ASC LIMIT %d", $after_id, $limit ) );
				} else {
					$results = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_type, post_content, post_excerpt FROM {$wpdb->posts} WHERE ID > %d AND post_type <> 'revision' AND post_status <> 'auto-draft' AND ( post_content LIKE %s OR post_excerpt LIKE %s ) ORDER BY ID ASC LIMIT %d", $after_id, $like, $like, $limit ) );
				}
				foreach ( (array) $results as $row ) {
					$rows[] = array(
						'id'     => (int) $row->ID,
						'label'  => sprintf( '%s #%d: %s', $row->post_type, $row->ID, wp_trim_words( $row->post_title, 8 ) ),
						'parent' => (int) $row->ID,
						'fields' => array(
							'post_content' => (string) $row->post_content,
							'post_excerpt' => (string) $row->post_excerpt,
						),
					);
				}
				break;

			case 'postmeta':
			case 'termmeta':
				$table  = 'postmeta' === $source ? $wpdb->postmeta : $wpdb->termmeta;
				$parent = 'postmeta' === $source ? 'post_id' : 'term_id';
				if ( '' === $like ) {
					$results = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_id, %i AS parent_id, meta_key, meta_value FROM %i WHERE meta_id > %d AND meta_key NOT LIKE %s ORDER BY meta_id ASC LIMIT %d', $parent, $table, $after_id, '\_trazelio%', $limit ) );
				} else {
					$results = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_id, %i AS parent_id, meta_key, meta_value FROM %i WHERE meta_id > %d AND meta_key NOT LIKE %s AND meta_value LIKE %s ORDER BY meta_id ASC LIMIT %d', $parent, $table, $after_id, '\_trazelio%', $like, $limit ) );
				}
				foreach ( (array) $results as $row ) {
					$rows[] = array(
						'id'     => (int) $row->meta_id,
						'label'  => sprintf( '%s #%d → %s', 'postmeta' === $source ? 'post' : 'term', $row->parent_id, $row->meta_key ),
						'parent' => (int) $row->parent_id,
						'fields' => array( 'meta_value' => (string) $row->meta_value ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Array key of the result, not a query argument.
					);
				}
				break;

			case 'options':
				// Core URLs, cron, rewrite rules, transients and Trazelio's own data are never touched.
				if ( '' === $like ) {
					$results = $wpdb->get_results( $wpdb->prepare( "SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_id > %d AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT IN ( 'siteurl', 'home', 'cron', 'rewrite_rules' ) ORDER BY option_id ASC LIMIT %d", $after_id, '\_transient\_%', '\_site\_transient\_%', 'trazelio\_%', $limit ) );
				} else {
					$results = $wpdb->get_results( $wpdb->prepare( "SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_id > %d AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT IN ( 'siteurl', 'home', 'cron', 'rewrite_rules' ) AND option_value LIKE %s ORDER BY option_id ASC LIMIT %d", $after_id, '\_transient\_%', '\_site\_transient\_%', 'trazelio\_%', $like, $limit ) );
				}
				foreach ( (array) $results as $row ) {
					$rows[] = array(
						'id'     => (int) $row->option_id,
						'label'  => sprintf( 'option → %s', $row->option_name ),
						'parent' => 0,
						'name'   => (string) $row->option_name,
						'fields' => array( 'option_value' => (string) $row->option_value ),
					);
				}
				break;
		}

		return $rows;
	}

	/**
	 * Reads one raw value.
	 *
	 * @param string $source Source identifier.
	 * @param int    $id     Primary key.
	 * @param string $field  Column.
	 * @return string|null Null when the row no longer exists.
	 */
	public static function get_raw( $source, $id, $field ) {
		global $wpdb;

		$target = self::target( $source, $field );
		if ( ! $target ) {
			return null;
		}
		list( $table, $column, $key ) = $target;

		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT %i FROM %i WHERE %i = %d', $column, $table, $key, $id ) );
		return null === $value ? null : (string) $value;
	}

	/**
	 * Writes one raw value and clears the related object caches.
	 *
	 * @param string $source Source identifier.
	 * @param int    $id     Primary key.
	 * @param string $field  Column.
	 * @param string $value  New raw value.
	 * @return bool
	 */
	public static function write_raw( $source, $id, $field, $value ) {
		global $wpdb;

		$target = self::target( $source, $field );
		if ( ! $target ) {
			return false;
		}
		list( $table, $column, $key ) = $target;

		$result = $wpdb->update( $table, array( $column => $value ), array( $key => (int) $id ), array( '%s' ), array( '%d' ) );
		if ( false === $result ) {
			return false;
		}

		self::flush_cache( $source, (int) $id );
		return true;
	}

	/**
	 * Clears object caches after a direct write.
	 *
	 * @param string $source Source identifier.
	 * @param int    $id     Primary key.
	 */
	private static function flush_cache( $source, $id ) {
		global $wpdb;

		switch ( $source ) {
			case 'posts':
				clean_post_cache( $id );
				break;

			case 'postmeta':
				$post_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_id = %d", $id ) );
				if ( $post_id ) {
					wp_cache_delete( $post_id, 'post_meta' );
					clean_post_cache( $post_id );
				}
				break;

			case 'termmeta':
				$term_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT term_id FROM {$wpdb->termmeta} WHERE meta_id = %d", $id ) );
				if ( $term_id ) {
					wp_cache_delete( $term_id, 'term_meta' );
				}
				break;

			case 'options':
				$name = $wpdb->get_var( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_id = %d", $id ) );
				if ( $name ) {
					wp_cache_delete( $name, 'options' );
				}
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				break;
		}
	}

	/**
	 * Maps a source and field to table, column and primary key.
	 *
	 * @param string $source Source identifier.
	 * @param string $field  Column.
	 * @return array|null
	 */
	private static function target( $source, $field ) {
		global $wpdb;

		$map = array(
			'posts'    => array( $wpdb->posts, array( 'post_content', 'post_excerpt' ), 'ID' ),
			'postmeta' => array( $wpdb->postmeta, array( 'meta_value' ), 'meta_id' ),
			'termmeta' => array( $wpdb->termmeta, array( 'meta_value' ), 'meta_id' ),
			'options'  => array( $wpdb->options, array( 'option_value' ), 'option_id' ),
		);

		if ( ! isset( $map[ $source ] ) || ! in_array( $field, $map[ $source ][1], true ) ) {
			return null;
		}
		return array( $map[ $source ][0], $field, $map[ $source ][2] );
	}

	/**
	 * Admin link to the object behind a location, when there is one.
	 *
	 * @param string $source    Source identifier.
	 * @param int    $object_id Post or term ID.
	 * @return string
	 */
	public static function edit_link( $source, $object_id ) {
		if ( ! $object_id ) {
			return '';
		}
		if ( 'termmeta' === $source ) {
			$link = get_edit_term_link( $object_id );
		} else {
			$link = get_edit_post_link( $object_id, 'raw' );
		}
		return $link ? (string) $link : '';
	}
}
