<?php
/**
 * Operations that read the objects and settings of a plugin.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Makes the operations for objects and settings of `agent/can_read`.
 */
final class Objects {

	/**
	 * Objects in one answer.
	 */
	const PAGE = 50;

	/**
	 * Fields of a post that a vendor can list next to its meta keys.
	 */
	const POST_FIELDS = array( 'post_content', 'post_excerpt', 'post_name', 'post_parent', 'menu_order' );

	/**
	 * What the vendor gave.
	 *
	 * @var array
	 */
	private $args;

	/**
	 * The fields to read.
	 *
	 * @var Fields
	 */
	private $fields;

	/**
	 * Cleaner.
	 *
	 * @var LogCleaner|null
	 */
	private $cleaner;

	/**
	 * Constructor.
	 *
	 * @param array  $args   Arguments.
	 * @param Fields $fields Fields.
	 */
	private function __construct( array $args, Fields $fields ) {
		$this->args   = $args;
		$this->fields = $fields;
	}

	/**
	 * The operation for objects.
	 *
	 * @param string $name Name.
	 * @param array  $args Arguments, see docs/agent-access.md.
	 *
	 * @throws \InvalidArgumentException When they are wrong.
	 *
	 * @return array
	 */
	public static function definition( string $name, array $args ): array {
		$fields       = new Fields( (array) ( $args['fields'] ?? array() ) );
		$type         = $args['post_type'] ?? '';
		$is_post_type = is_string( $type ) && '' !== $type;

		if ( ! $is_post_type && ! ( is_callable( $args['list'] ?? null ) && is_callable( $args['read'] ?? null ) ) ) {
			throw new \InvalidArgumentException( 'Objects need a post_type, or the functions list and read.' );
		}

		$registered = $is_post_type ? get_post_type_object( $type ) : null;

		if ( ! $registered && empty( $args['label'] ) ) {
			throw new \InvalidArgumentException( $is_post_type ? esc_html( sprintf( 'There is no post type `%s`. Check its name. When it is not always registered, give it a label.', $type ) ) : 'Objects from functions need a label.' );
		}

		$objects = new self( $args, $fields );
		$str     = array( 'type' => 'string' );

		return Description::with_texts(
			$args,
			array(
				/* translators: %s: a type of content on the site, such as Forms. */
				'label'            => $registered ? sprintf( __( 'Read %s', 'trustedlogin' ), $registered->labels->name ) : '',
				/* translators: %s: names of fields, such as Layout, Rules. */
				'description'      => sprintf( __( 'A list with titles, status and dates. Of each one also: %s.', 'trustedlogin' ), $fields->summary() ) . ( $fields->has_parts() ? ' ' . self::about_others() : '' ),
				'reads'            => array(
					'of'     => $is_post_type ? $type : '',
					'fields' => $fields->texts(),
				),
				'selection'        => $fields->selection(),
				'vendor_code'      => $is_post_type ? array() : array( $args['list'], $args['read'] ),
				'input_schema'     => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'id'     => array(
							'type'        => 'string',
							'maxLength'   => 64,
							'description' => 'Read this one with its fields. Leave out for a list.',
						),
						'search' => array(
							'type'        => 'string',
							'maxLength'   => 100,
							'description' => 'Part of the title.',
						),
						'page'   => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 1000,
							'default' => 1,
						),
					),
				),
				'output_schema'    => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'type'    => array(
							'type' => 'string',
							'enum' => array( $is_post_type ? $type : $name ),
						),
						'objects' => array(
							'type'  => 'array',
							'items' => array(
								'type'                 => 'object',
								'additionalProperties' => false,
								'properties'           => array(
									'id'       => $str,
									'title'    => $str,
									'status'   => $str,
									'created'  => $str,
									'modified' => $str,
								) + $fields->schema(),
							),
						),
						'more'    => array( 'type' => 'boolean' ),
					),
				),
				'execute'          => static function ( $grant, array $input ) use ( $objects, $name ) {
					$is_one = isset( $input['id'] ) && '' !== $input['id'];

					return array( 'type' => $objects->type( $name ) ) + ( $is_one ? $objects->one( $input['id'] ) : $objects->page( $input['search'] ?? '', $input['page'] ) );
				},
				'max_output_bytes' => 262144,
			)
		);
	}

	/**
	 * The operation for settings.
	 *
	 * @param array $args Arguments, see docs/agent-access.md.
	 *
	 * @throws \InvalidArgumentException When they are wrong.
	 *
	 * @return array
	 */
	public static function settings_definition( array $args ): array {
		$fields = new Fields( (array) $args['options'] );
		$read   = $args['read'] ?? null;

		if ( null !== $read && ! is_callable( $read ) ) {
			throw new \InvalidArgumentException( 'read must be a function.' );
		}

		return Description::with_texts(
			$args,
			array(
				/* translators: %s: name of a plugin. */
				'label'            => sprintf( __( 'Read the settings of %s', 'trustedlogin' ), $args['plugin'] ),
				/* translators: %s: names of settings. */
				'description'      => sprintf( __( 'These settings: %s.', 'trustedlogin' ), $fields->summary() ) . ' ' . self::about_others(),
				'reads'            => array( 'fields' => $fields->texts() ),
				'selection'        => $fields->selection(),
				'vendor_code'      => null === $read ? array() : array( $read ),
				'input_schema'     => array(),
				'output_schema'    => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => $fields->schema(),
				),
				'execute'          => static function () use ( $fields, $read ) {
					$values = null === $read ? array() : (array) call_user_func( $read );

					return $fields->read(
						static function ( $name ) use ( $read, $values ) {
							return null === $read ? get_option( $name, null ) : ( $values[ $name ] ?? null );
						},
						true
					);
				},
				'max_output_bytes' => 262144,
			)
		);
	}

	/**
	 * Tells the customer about `not_shown`. An option can turn out to hold
	 * many settings, so it is said of all settings.
	 *
	 * @return string
	 */
	private static function about_others(): string {
		return __( 'Of others that are stored with them, only the name.', 'trustedlogin' );
	}

	/**
	 * What the objects are.
	 *
	 * @param string $name Name of the operation.
	 *
	 * @return string
	 */
	private function type( string $name ): string {
		return isset( $this->args['post_type'] ) && '' !== $this->args['post_type'] ? $this->args['post_type'] : $name;
	}

	/**
	 * A page of the list, the last changed first.
	 *
	 * @param string $search Part of the title.
	 * @param int    $page   Page.
	 *
	 * @return array
	 */
	private function page( string $search, int $page ): array {
		$offset = ( $page - 1 ) * self::PAGE;
		$found  = empty( $this->args['post_type'] )
			? array_values( (array) call_user_func( $this->args['list'], $search, self::PAGE + 1, $offset ) )
			: $this->posts( $search, self::PAGE + 1, $offset );

		$objects = array_map( array( $this, 'head' ), array_slice( $found, 0, self::PAGE ) );

		// Without this, a search for an address says whether it is in a title that was cleaned.
		$is_shown = static function ( $item ) use ( $search ) {
			return '' === $search || false !== stripos( remove_accents( $item['title'] ), remove_accents( $search ) );
		};

		return array(
			'objects' => array_values( array_filter( $objects, $is_shown ) ),
			'more'    => count( $found ) > self::PAGE,
		);
	}

	/**
	 * One object with its fields.
	 *
	 * @param string $id ID.
	 *
	 * @return array
	 */
	private function one( string $id ): array {
		$found = array();

		if ( empty( $this->args['post_type'] ) ) {
			$object = call_user_func( $this->args['read'], $id );

			if ( is_array( $object ) ) {
				$found = $this->head( array( 'id' => $id ) + $object ) + $this->fields->read(
					static function ( $name ) use ( $object ) {
						return $object[ $name ] ?? null;
					}
				);
			}
		} else {
			$post = ctype_digit( $id ) ? get_post( (int) $id ) : null;

			if ( $post && $this->args['post_type'] === $post->post_type && 'auto-draft' !== $post->post_status ) {
				$found = $this->head( self::from_post( $post ) ) + $this->fields->read(
					static function ( $name ) use ( $post ) {
						if ( in_array( $name, self::POST_FIELDS, true ) ) {
							return $post->$name;
						}

						$values = get_post_meta( $post->ID, $name );

						return is_array( $values ) && count( $values ) > 1 ? $values : ( $values[0] ?? null );
					}
				);
			}
		}

		return array(
			'objects' => $found ? array( $found ) : array(),
			'more'    => false,
		);
	}

	/**
	 * Posts, read without WP_Query, which other plugins can change.
	 *
	 * @param string $search Part of the title.
	 * @param int    $limit  How many.
	 * @param int    $offset How many to skip.
	 *
	 * @return array[]
	 */
	private function posts( string $search, int $limit, int $offset ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- See above.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_title, post_status, post_date, post_date_gmt, post_modified, post_modified_gmt FROM {$wpdb->posts} WHERE post_type = %s AND post_status <> 'auto-draft' AND post_title LIKE %s ORDER BY post_modified DESC, ID DESC LIMIT %d OFFSET %d",
				$this->args['post_type'],
				'%' . $wpdb->esc_like( $search ) . '%',
				$limit,
				$offset
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		return array_map( array( __CLASS__, 'from_post' ), (array) $rows );
	}

	/**
	 * What the list shows of a post.
	 *
	 * @param object $post Post or its row.
	 *
	 * @return array
	 */
	private static function from_post( $post ): array {
		// A draft has only the dates in the time of the site.
		$date = static function ( $gmt, $local ) {
			$gmt = 0 === strpos( (string) $gmt, '0000' ) ? get_gmt_from_date( (string) $local ) : (string) $gmt;

			return 0 === strpos( $gmt, '0000' ) ? '' : str_replace( ' ', 'T', $gmt ) . 'Z';
		};

		return array(
			'id'       => (string) $post->ID,
			'title'    => $post->post_title,
			'status'   => $post->post_status,
			'created'  => $date( $post->post_date_gmt, $post->post_date ),
			'modified' => $date( $post->post_modified_gmt, $post->post_modified ),
		);
	}

	/**
	 * Cleans what the list shows of an object.
	 *
	 * @param mixed $item Object.
	 *
	 * @return array
	 */
	private function head( $item ): array {
		$this->cleaner = $this->cleaner ?? LogCleaner::for_site();
		$out           = array();

		foreach ( array( 'id', 'title', 'status', 'created', 'modified' ) as $name ) {
			$text         = is_array( $item ) && is_scalar( $item[ $name ] ?? null ) ? wp_strip_all_tags( (string) $item[ $name ] ) : '';
			$is_plain     = preg_match( '/^[A-Za-z0-9:_.-]{0,64}$/D', $text ) && 'title' !== $name;
			$out[ $name ] = $is_plain ? $text : (string) $this->cleaner->value( mb_substr( $text, 0, 200 ), false );
		}

		return $out;
	}
}
