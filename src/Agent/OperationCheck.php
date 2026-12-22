<?php
/**
 * Test helper for vendors.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs a registered operation as an agent's call does, and reports what would
 * leave the site and what changed on it. For the vendor's own tests: the SDK
 * never calls it. It reads every table, so do not run it on a customer's site.
 *
 * @since 1.13.0
 */
final class OperationCheck {

	/**
	 * Module.
	 *
	 * @var Agent
	 */
	private $agent;

	/**
	 * Folders to compare.
	 *
	 * @var string[]
	 */
	private $folders;

	/**
	 * Database connections to compare the tables through. A test usually runs
	 * in a transaction. The site's own connection sees what the operation
	 * writes in it, and the second one sees what it writes outside it.
	 *
	 * @var \wpdb[]
	 */
	private $connections;

	/**
	 * Constructor.
	 *
	 * @since 1.13.0
	 *
	 * @param Agent    $agent   From `$client->agent()`.
	 * @param string[] $folders Folders to compare. Default: wp-content. Links in them are not followed.
	 */
	public function __construct( Agent $agent, array $folders = array() ) {
		global $wpdb;

		$this->agent       = $agent;
		$this->folders     = $folders ? $folders : array( WP_CONTENT_DIR );
		$this->connections = array( $wpdb, new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST ) );
	}

	/**
	 * Runs an operation once, without a logged-in user, inside the guard.
	 *
	 * @since 1.13.0
	 *
	 * @param string $name  Operation.
	 * @param array  $input Input.
	 *
	 * @throws \RuntimeException When the database cannot be compared.
	 *
	 * @return array{error: string, detail: string, result: array|null, refused: string[], changes: string[]}
	 *               `error` is empty when an agent gets the result, or a code of the call log, and `detail` says more.
	 *               `result` is what leaves the site. `refused` holds what the guard stopped: `sql`, `switch_blog`,
	 *               `output`, `http` or `mail`. `changes` names each table, option and file that changed.
	 */
	public function run( string $name, array $input = array() ): array {
		$op = $this->agent->registry()->get( $name );

		if ( ! $op ) {
			$errors = $this->agent->registry()->errors();

			return self::report( 'unknown_operation', isset( $errors[ $name ] ) ? $errors[ $name ]->get_error_message() : 'No operation with this name is registered.' );
		}

		$input = Registry::prepare_input( $op, $input );

		if ( is_wp_error( $input ) ) {
			return self::report( 'invalid_input', $input->get_error_message() );
		}

		$detail = '';

		foreach ( array( 'permission', 'execute' ) as $part ) {
			$op[ $part ] = self::with_detail( $op[ $part ], 'execute' === $part ? $op['output_schema'] : array(), $detail );
		}

		$grant = new Grant(
			array(
				'id'         => Codec::random_id(),
				'blog_id'    => get_current_blog_id(),
				'reference'  => 'TEST',
				'operations' => wp_json_encode( array( $name => $op['hash'] ) ),
				'expires_at' => time() + HOUR_IN_SECONDS,
			),
			array(
				'type' => 'bot',
				'id'   => 'test',
				'run'  => 'test',
			)
		);

		$user_id = get_current_user_id();
		wp_set_current_user( 0 );

		$before  = $this->snapshot();
		$started = time();
		$outcome = $this->agent->run_operation( $op, $grant, $input );
		$is_late = time() >= $started + (int) $op['deadline_seconds'];
		$after   = $this->snapshot();

		wp_set_current_user( $user_id );

		$error = $outcome['ok'] ? '' : (string) $outcome['error'];

		if ( '' === $error && $is_late ) {
			$error  = 'deadline';
			$detail = sprintf( 'It took longer than its %d seconds.', $op['deadline_seconds'] );
		}

		return array_merge(
			self::report( $error, '' === $error ? '' : $detail ),
			array(
				'result'  => '' === $error ? json_decode( $outcome['json'], true ) : null,
				'refused' => $this->agent->guard()->refused(),
				'changes' => self::compare( $before, $after ),
			)
		);
	}

	/**
	 * A report of an operation that did not run.
	 *
	 * @param string $error  Code.
	 * @param string $detail Text.
	 *
	 * @return array
	 */
	private static function report( string $error, string $detail ): array {
		return array(
			'error'   => $error,
			'detail'  => $detail,
			'result'  => null,
			'refused' => array(),
			'changes' => array(),
		);
	}

	/**
	 * Wraps a callable of an operation, to keep the text that an agent's call
	 * does not record.
	 *
	 * @param callable $callback Callable.
	 * @param array    $schema   Schema of what it returns, or empty.
	 * @param string   $detail   Set to the text.
	 *
	 * @return callable
	 */
	private static function with_detail( callable $callback, array $schema, string &$detail ): callable {
		return static function ( $grant, $input ) use ( $callback, $schema, &$detail ) {
			try {
				$result = call_user_func( $callback, $grant, $input );
			} catch ( \Throwable $e ) {
				$detail = sprintf( '%s in %s:%d', $e->getMessage(), $e->getFile(), $e->getLine() );
				throw $e;
			}

			$error = is_wp_error( $result ) || ! $schema ? $result : rest_validate_value_from_schema( $result, $schema, 'output' );

			if ( is_wp_error( $error ) ) {
				$detail = $error->get_error_message();
			}

			return $result;
		};
	}

	/**
	 * What the site looks like now: a checksum for each table, option and file.
	 *
	 * @throws \RuntimeException When the database gives no checksum.
	 *
	 * @return array[] Checksums by name, for each connection and for the files.
	 */
	private function snapshot(): array {
		$sums = array();

		foreach ( $this->connections as $i => $connection ) {
			$options = $GLOBALS['wpdb']->options;

			// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Reads the database itself, not a cache. Table names come from the database.
			$tables = $connection->get_col( $connection->prepare( "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE' AND `Tables_in_" . DB_NAME . '` LIKE %s', $connection->esc_like( $GLOBALS['wpdb']->base_prefix ) . '%' ) );

			if ( ! in_array( $options, $tables, true ) ) {
				throw new \RuntimeException( 'The tables of this site could not be read.' );
			}

			foreach ( array_diff( $tables, array( $options ) ) as $table ) {
				$sum = $connection->get_row( "CHECKSUM TABLE `{$table}`", ARRAY_N );

				if ( ! isset( $sum[1] ) ) {
					throw new \RuntimeException( esc_html( "The table {$table} could not be read." ) );
				}

				$sums[ $i ][ 'table ' . $table ] = $sum[1];
			}

			foreach ( $connection->get_results( "SELECT option_name, option_value, autoload FROM `{$options}`", ARRAY_N ) as $row ) {
				$sums[ $i ][ 'option ' . $row[0] ] = md5( $row[1] . '|' . $row[2] );
			}
			// phpcs:enable
		}

		return array_merge( $sums, array( $this->files() ) );
	}

	/**
	 * A checksum for each file, and an entry for each folder.
	 *
	 * @return string[]
	 */
	private function files(): array {
		$sums = array();

		foreach ( $this->folders as $folder ) {
			$files = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $folder, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::SELF_FIRST,
				\RecursiveIteratorIterator::CATCH_GET_CHILD
			);

			foreach ( $files as $path => $file ) {
				$sums[ 'file ' . $path ] = $file->isFile() && $file->isReadable() ? (string) md5_file( $path ) : '';
			}
		}

		return $sums;
	}

	/**
	 * Names what differs between two snapshots.
	 *
	 * @param array[] $before Snapshot.
	 * @param array[] $after  Snapshot.
	 *
	 * @return string[]
	 */
	private static function compare( array $before, array $after ): array {
		$changes = array();

		foreach ( $before as $part => $sums ) {
			$changes = array_merge( $changes, array_keys( array_diff_assoc( $sums, $after[ $part ] ) + array_diff_assoc( $after[ $part ], $sums ) ) );
		}

		$changes = array_values( array_unique( $changes ) );
		sort( $changes );

		return $changes;
	}
}
