<?php
/**
 * Finds and replaces image references in the database.
 *
 * Nothing is written until every reference has been checked. References that cannot be
 * changed safely are reported as unresolved, and the image is then left alone.
 * Works with any storage engine: changes are applied one by one and can be reverted.
 *
 * @package Sylar_Image_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reference planner for one image.
 */
class SYIC_References {

	/**
	 * Encoded old path => encoded new path.
	 *
	 * @var array
	 */
	private $pairs = array();

	/**
	 * Regular expression that matches any old path.
	 *
	 * @var string
	 */
	private $regex = '';

	/**
	 * SQL LIKE search terms: beginning of the path => exact terms.
	 *
	 * @var array[]
	 */
	private $terms = array();

	/**
	 * URL path of the uploads folder, for example /wp-content/uploads/.
	 *
	 * @var string
	 */
	private $uploads_path;

	/**
	 * Domains that belong to this site.
	 *
	 * @var string[]
	 */
	private $hosts;

	/**
	 * Whether an unsafe reference was found in the current value.
	 *
	 * @var bool
	 */
	private $unsafe = false;

	/**
	 * Constructor.
	 *
	 * @param array $map  Old path => new path, both relative to the uploads folder.
	 * @param int   $form When several forms of an old path look the same (a Latin name is the same typed
	 *                    and percent-encoded), the form of the new path they become: see used_form().
	 */
	public function __construct( $map, $form = 0 ) {
		$base_url           = wp_get_upload_dir()['baseurl'];
		$this->uploads_path = trailingslashit( (string) wp_parse_url( $base_url, PHP_URL_PATH ) );
		$this->hosts        = self::own_hosts( $base_url );

		foreach ( $map as $old => $new ) {
			$new_forms = self::forms( $new );
			$old_forms = self::forms( $old );
			$order     = array_keys( $old_forms );
			if ( isset( $old_forms[ $form ], $old_forms[ $form + 1 ] ) && 0 === $form % 2 ) {
				$order = array_merge( array( $form, $form + 1 ), array_diff( $order, array( $form, $form + 1 ) ) );
			}
			foreach ( $order as $index ) {
				if ( ! isset( $this->pairs[ $old_forms[ $index ] ] ) ) {
					$this->pairs[ $old_forms[ $index ] ] = $new_forms[ $index ];
				}
			}

			$dir  = dirname( $old );
			$stem = (string) preg_replace( '~(?:-scaled|-rotated|-\d+x\d+)?\.[a-z0-9]+$~i', '', wp_basename( $old ) );
			$find = ( '.' === $dir ? wp_basename( $this->uploads_path ) : $dir ) . '/';

			// The character after the name matters: without it, the search for 20.jpg in the uploads folder
			// itself ("uploads/20") would also find every link to the folders 2020, 2021 and so on.
			// The shorter term rules out most rows with one comparison. It has no hyphens at the end
			// because the block editor stores two hyphens in a different way.
			$exact = array_map( null, self::forms( $find . $stem . '.' ), self::forms( $find . $stem . '-' ) );
			foreach ( self::forms( $find . rtrim( $stem, '-' ) ) as $index => $form ) {
				$known                = isset( $this->terms[ $form ] ) ? $this->terms[ $form ] : array();
				$this->terms[ $form ] = array_unique( array_merge( $known, $exact[ $index ] ) );
			}
		}

		$forms = array_map( 'strval', array_keys( $this->pairs ) );
		usort(
			$forms,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		$quoted = array();
		foreach ( $forms as $form ) {
			$quoted[] = preg_quote( $form, '~' );
		}
		$this->regex = '~(?:' . implode( '|', $quoted ) . ')(?![A-Za-z0-9_\-\x80-\xff]|\.[A-Za-z0-9])~';
	}

	/**
	 * Domains of this site, including those added in the settings.
	 *
	 * @param string $base_url Uploads URL.
	 * @return string[]
	 */
	private static function own_hosts( $base_url ) {
		$hosts = preg_split( '/\s+/', (string) SYIC_Settings::get( 'extra_domains' ) );
		foreach ( array( home_url(), site_url(), $base_url ) as $url ) {
			$hosts[] = (string) wp_parse_url( $url, PHP_URL_HOST );
		}

		$all = array();
		foreach ( array_filter( $hosts ) as $host ) {
			$host  = (string) preg_replace( '/^www\./', '', strtolower( $host ) );
			$all[] = $host;
			$all[] = 'www.' . $host;
		}

		return array_values( array_unique( $all ) );
	}

	/**
	 * Every way a path can be written in the database. The order is always the same.
	 *
	 * @param string $path Relative path.
	 * @return string[]
	 */
	private static function forms( $path ) {
		$encoded = implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
		$lower   = (string) preg_replace_callback(
			'/%[0-9A-F]{2}/',
			static function ( $match ) {
				return strtolower( $match[0] );
			},
			$encoded
		);
		$json    = trim( (string) wp_json_encode( $path, JSON_UNESCAPED_SLASHES ), '"' );
		$block   = str_replace( '--', str_repeat( chr( 92 ) . 'u002d', 2 ), $path ); // How the block editor stores "--" in attributes.

		$forms = array();
		foreach ( array( $path, $encoded, $lower, $json, $block ) as $form ) {
			$forms[] = $form;
			$forms[] = str_replace( '/', '\/', $form );
		}

		return $forms;
	}

	/**
	 * In which form these paths are written in the texts.
	 *
	 * @param string[] $paths Paths relative to the uploads folder.
	 * @param string[] $texts Values that contain links.
	 * @return int|false Index of the form in forms() (0 typed, 2 percent-encoded, 4 with lower-case codes,
	 *                   6 JSON, 8 block editor), 0 if no form is found, false if different forms are used.
	 */
	public static function used_form( $paths, $texts ) {
		$found = array();
		foreach ( $paths as $path ) {
			$forms = self::forms( $path );
			$seen  = array();
			for ( $index = 0; $index < count( $forms ); $index += 2 ) {
				// The same text in two forms (a plain Latin path) is one form.
				$plain = $forms[ $index ];
				if ( isset( $seen[ $plain ] ) ) {
					continue;
				}
				$seen[ $plain ] = true;
				foreach ( $texts as $text ) {
					if ( false !== strpos( $text, $plain ) || false !== strpos( $text, $forms[ $index + 1 ] ) ) {
						$found[ $index ] = true;
						break;
					}
				}
			}
		}

		if ( count( $found ) > 1 ) {
			return false;
		}

		return $found ? (int) key( $found ) : 0;
	}

	/**
	 * Tables and columns to search.
	 *
	 * @return array[]
	 */
	private static function sources() {
		global $wpdb;

		$sources = array(
			array(
				'table'   => $wpdb->posts,
				'id'      => 'ID',
				'columns' => array( 'post_content', 'post_excerpt', 'post_content_filtered' ),
				'where'   => '1=1',
			),
			array(
				'table'   => $wpdb->postmeta,
				'id'      => 'meta_id',
				'columns' => array( 'meta_value' ),
				'where'   => "meta_key NOT IN ('_wp_attached_file','_wp_attachment_metadata','_wp_attachment_backup_sizes','_syic_record','_syic_skip','_d2ucw_backup')",
			),
			array(
				'table'   => $wpdb->options,
				'id'      => 'option_id',
				'columns' => array( 'option_value' ),
				'where'   => "option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' AND option_name NOT IN ('syic_settings','syic_log','cron','rewrite_rules')",
			),
			array(
				'table'   => $wpdb->termmeta,
				'id'      => 'meta_id',
				'columns' => array( 'meta_value' ),
				'where'   => '1=1',
			),
			array(
				'table'   => $wpdb->term_taxonomy,
				'id'      => 'term_taxonomy_id',
				'columns' => array( 'description' ),
				'where'   => '1=1',
			),
			array(
				'table'   => $wpdb->usermeta,
				'id'      => 'umeta_id',
				'columns' => array( 'meta_value' ),
				'where'   => '1=1',
			),
			array(
				'table'   => $wpdb->comments,
				'id'      => 'comment_ID',
				'columns' => array( 'comment_content' ),
				'where'   => '1=1',
			),
		);

		/**
		 * Filters the searched tables, so custom tables can be added.
		 *
		 * Values must come from trusted code: they are used as SQL identifiers.
		 *
		 * @param array[] $sources Each item has table, id, columns and where.
		 */
		return (array) apply_filters( 'sylar_image_converter_sources', $sources );
	}

	/**
	 * Finds all references without changing anything.
	 *
	 * @return array|WP_Error array( changes, unresolved ).
	 */
	public function plan() {
		global $wpdb;

		$changes    = array();
		$unresolved = array();

		foreach ( self::sources() as $source ) {
			$conditions = array();
			$args       = array();
			foreach ( $source['columns'] as $column ) {
				foreach ( $this->terms as $term => $exact ) {
					$conditions[] = "(`{$column}` LIKE %s AND (" . implode( ' OR ', array_fill( 0, count( $exact ), "`{$column}` LIKE %s" ) ) . '))';
					foreach ( array_merge( array( (string) $term ), $exact ) as $text ) {
						$args[] = '%' . $wpdb->esc_like( $text ) . '%';
					}
				}
			}

			$columns = '`' . implode( '`,`', $source['columns'] ) . '`';
			$where   = str_replace( '%', '%%', $source['where'] );

			$wpdb->last_error = '';
			// phpcs:ignore WordPress.DB
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT `{$source['id']}` AS syic_id, {$columns} FROM `{$source['table']}` WHERE {$where} AND (" . implode( ' OR ', $conditions ) . ')', $args ), ARRAY_A );
			if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
				return new WP_Error( 'syic_db', __( 'The database could not be searched for links.', 'sylar-image-converter' ) );
			}

			foreach ( $rows as $row ) {
				foreach ( $source['columns'] as $column ) {
					$old = (string) $row[ $column ];
					if ( ! preg_match( $this->regex, $old ) ) {
						continue;
					}

					$this->unsafe = false;
					$new          = $this->replace_stored( $old );

					if ( $this->unsafe ) {
						$unresolved[] = $source['table'] . ' #' . $row['syic_id'];
					} elseif ( $new !== $old ) {
						$changes[] = array(
							'table'  => $source['table'],
							'id_col' => $source['id'],
							'id'     => (int) $row['syic_id'],
							'column' => $column,
							'old'    => $old,
							'new'    => $new,
						);
					}
				}
			}
		}

		return array(
			'changes'    => $changes,
			'unresolved' => array_values( array_unique( $unresolved ) ),
		);
	}

	/**
	 * Replaces paths in a database value, including serialized data.
	 *
	 * @param string $value Stored value.
	 * @return string
	 */
	private function replace_stored( $value ) {
		if ( ! is_serialized( $value ) ) {
			return $this->replace_text( $value );
		}

		// Objects are never created from stored data: only stdClass and arrays are allowed.
		$data = @unserialize( trim( $value ), array( 'allowed_classes' => array( 'stdClass' ) ) ); // phpcs:ignore WordPress.PHP
		if ( false === $data || serialize( $data ) !== trim( $value ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			$this->block_if_used( $value );
			return $value;
		}

		$new = serialize( $this->replace_data( $data ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions

		// Anything left after the replacement (for example in an array key) must block the conversion.
		if ( ! $this->unsafe ) {
			$this->block_if_used( $new );
		}

		return $new;
	}

	/**
	 * Blocks the conversion if a value that cannot be changed has a real reference to the image.
	 *
	 * The name of another file can have the same ending: image-1.jpg is not a reference to 1.jpg.
	 *
	 * @param string $value Value.
	 */
	private function block_if_used( $value ) {
		$this->replace_text( $value );
		if ( $this->last_count > 0 ) {
			$this->unsafe = true;
		}
	}

	/**
	 * Number of replacements made by the last replace_text() call.
	 *
	 * @var int
	 */
	private $last_count = 0;

	/**
	 * Replaces paths inside arrays and simple objects.
	 *
	 * @param mixed $data Data.
	 * @return mixed
	 */
	private function replace_data( $data ) {
		if ( is_string( $data ) ) {
			return $this->replace_stored( $data );
		}
		if ( is_array( $data ) ) {
			foreach ( $data as $key => $item ) {
				$data[ $key ] = $this->replace_data( $item );
			}
		} elseif ( $data instanceof stdClass ) {
			foreach ( get_object_vars( $data ) as $key => $item ) {
				$data->$key = $this->replace_data( $item );
			}
		} elseif ( is_object( $data ) ) {
			$this->block_if_used( serialize( $data ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		}

		return $data;
	}

	/**
	 * Replaces paths in plain text, HTML or JSON.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function replace_text( $text ) {
		$this->last_count = 0;

		if ( ! preg_match_all( $this->regex, $text, $matches, PREG_OFFSET_CAPTURE ) ) {
			return $text;
		}

		$result = '';
		$cursor = 0;
		foreach ( $matches[0] as $match ) {
			list( $found, $offset ) = $match;

			// The rest of the URL before the path, up to a space, quote or bracket.
			$before = substr( $text, max( 0, $offset - 400 ), min( 400, $offset ) );
			$prefix = preg_match( '~[^\s"\'<>()\[\]{}|,;=]*$~', $before, $part ) ? $part[0] : '';

			switch ( $this->classify( $prefix, $found, $text ) ) {
				case 'replace':
					$result .= substr( $text, $cursor, $offset - $cursor ) . $this->pairs[ $found ];
					$cursor  = $offset + strlen( $found );
					++$this->last_count;
					break;
				case 'unsafe':
					$this->unsafe = true;
					break;
			}
		}

		return $result . substr( $text, $cursor );
	}

	/**
	 * Decides what to do with one match.
	 *
	 * @param string $prefix URL part before the path.
	 * @param string $found  Matched path.
	 * @param string $text   Whole value.
	 * @return string replace, ignore or unsafe.
	 */
	private function classify( $prefix, $found, $text ) {
		$prefix = strtolower( str_replace( '\/', '/', $prefix ) );
		$path   = strtolower( $this->uploads_path );

		if ( '' === $prefix ) {
			// A path relative to uploads. A bare file name without a folder may be ordinary text.
			if ( false === strpos( $found, '/' ) ) {
				return 'ignore';
			}
			return $found === $text ? 'replace' : 'unsafe';
		}

		if ( substr( $prefix, -strlen( ltrim( $path, '/' ) ) ) !== ltrim( $path, '/' ) ) {
			return 'ignore'; // Another folder, so another file.
		}

		if ( preg_match( '~//([^/]+)(/.*)$~', $prefix, $url ) ) {
			$host = (string) preg_replace( '/:\d+$/', '', $url[1] );
			if ( in_array( $host, $this->hosts, true ) ) {
				return $url[2] === $path ? 'replace' : 'unsafe';
			}

			// An image proxy may load our file through another domain.
			foreach ( $this->hosts as $own ) {
				if ( false !== strpos( $url[2], '/' . $own . '/' ) ) {
					return 'unsafe';
				}
			}
			return 'ignore'; // Another site.
		}

		return $prefix === $path || ltrim( $path, '/' ) === $prefix ? 'replace' : 'unsafe';
	}

	/**
	 * Applies planned changes. If one fails, the previous ones are reverted.
	 *
	 * @param array $changes Changes from plan().
	 * @return true|WP_Error
	 */
	public static function apply( $changes ) {
		$done = array();

		foreach ( $changes as $change ) {
			if ( ! self::update( $change, $change['old'], $change['new'] ) ) {
				self::revert( $done );
				return new WP_Error( 'syic_update', __( 'A record changed during the conversion. Please try again.', 'sylar-image-converter' ) );
			}
			$done[] = $change;
		}
		self::clean_caches( $done );

		return true;
	}

	/**
	 * Reverts applied changes.
	 *
	 * @param array $changes Applied changes.
	 * @return bool Whether everything was reverted.
	 */
	public static function revert( $changes ) {
		$success = true;
		foreach ( array_reverse( $changes ) as $change ) {
			$success = self::update( $change, $change['new'], $change['old'] ) && $success;
		}
		self::clean_caches( $changes );

		return $success;
	}

	/**
	 * Updates one value only if nobody has changed it in the meantime.
	 *
	 * @param array  $change Change data.
	 * @param string $from   Expected value.
	 * @param string $to     New value.
	 * @return bool
	 */
	private static function update( $change, $from, $to ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB
		$sql = $wpdb->prepare( "UPDATE `{$change['table']}` SET `{$change['column']}` = %s WHERE `{$change['id_col']}` = %d AND BINARY `{$change['column']}` = BINARY %s", $to, $change['id'], $from );

		return 1 === $wpdb->query( $sql ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Clears WordPress object caches for changed rows.
	 *
	 * @param array $changes Changes.
	 */
	private static function clean_caches( $changes ) {
		global $wpdb;

		$options = false;
		foreach ( $changes as $change ) {
			$id = $change['id'];
			// phpcs:disable WordPress.DB
			switch ( $change['table'] ) {
				case $wpdb->posts:
					clean_post_cache( $id );
					break;
				case $wpdb->postmeta:
					clean_post_cache( (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_id = %d", $id ) ) );
					break;
				case $wpdb->options:
					wp_cache_delete( (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_id = %d", $id ) ), 'options' );
					$options = true;
					break;
				case $wpdb->termmeta:
					clean_term_cache( (int) $wpdb->get_var( $wpdb->prepare( "SELECT term_id FROM {$wpdb->termmeta} WHERE meta_id = %d", $id ) ) );
					break;
				case $wpdb->term_taxonomy:
					clean_term_cache( (int) $wpdb->get_var( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d", $id ) ) );
					break;
				case $wpdb->usermeta:
					clean_user_cache( (int) $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE umeta_id = %d", $id ) ) );
					break;
				case $wpdb->comments:
					clean_comment_cache( $id );
					break;
			}
			// phpcs:enable
		}

		if ( $options ) {
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}
}
