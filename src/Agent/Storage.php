<?php
/**
 * Agent tables: names, creation, checks, retention and removal.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Owns the four agent tables of one namespace.
 *
 * Every state decision in the agent module is a single statement whose row
 * count is the answer. No transactions and no row locks are used, so each
 * statement must commit on its own (autocommit) and be atomic across the
 * tables it touches (InnoDB).
 */
final class Storage {

	/**
	 * Version of the tables this copy creates. Later versions only add
	 * columns and indexes, so a copy also works with tables that a newer copy
	 * in another plugin of the same vendor created.
	 */
	const SCHEMA_VERSION = '7';

	/** Seconds until a database check that failed runs again. */
	const RECHECK_SECONDS = 300;

	const RETENTION_DAYS = 90;

	/**
	 * Raw namespace.
	 *
	 * @var string
	 */
	private $ns;

	/**
	 * Name stem shared by tables and options: sanitized namespace (16 chars) + `_` + 10 hex of SHA-256 of the raw namespace.
	 *
	 * @var string
	 */
	private $stem;

	/**
	 * Constructor.
	 *
	 * @param string $ns Raw namespace.
	 */
	public function __construct( string $ns ) {
		$this->ns = $ns;

		// Dashes are not valid in unquoted table names and dbDelta() reads
		// table names unquoted, so they become underscores. The hash keeps
		// namespaces that differ only by `-` and `_` apart.
		$key        = str_replace( '-', '_', substr( sanitize_key( $ns ), 0, 16 ) );
		$this->stem = $key . '_' . substr( hash( 'sha256', $ns ), 0, 10 );
	}

	/**
	 * Full table name.
	 *
	 * @param string $suffix One of grants, admissions, slots, events.
	 *
	 * @return string
	 */
	public function table( string $suffix ): string {
		global $wpdb;

		return $wpdb->prefix . 'tl' . $this->stem . '_' . $suffix;
	}

	/**
	 * Option name in this namespace.
	 *
	 * @param string $suffix Suffix.
	 *
	 * @return string
	 */
	public function option( string $suffix ): string {
		return 'tl_' . $this->stem . '_' . $suffix;
	}

	/**
	 * Table suffixes.
	 *
	 * @return string[]
	 */
	public static function suffixes(): array {
		return array( 'grants', 'admissions', 'slots', 'events' );
	}

	/**
	 * Whether every table name fits MySQL's 64-character limit.
	 *
	 * @return bool
	 */
	public function names_fit(): bool {
		foreach ( self::suffixes() as $suffix ) {
			if ( strlen( $this->table( $suffix ) ) > 64 ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Why agents are unavailable for this namespace, or an empty string when they are available.
	 *
	 * @return string
	 */
	public function unavailable_reason(): string {
		if ( ! $this->names_fit() ) {
			return __( 'The database table prefix on this site is too long for agent tables.', 'trustedlogin' );
		}

		$status = get_option( $this->option( 'agent_status' ) );

		if ( $this->schema_is_older() || ! is_array( $status ) ) {
			return __( 'Agent access has not been set up on this site yet.', 'trustedlogin' );
		}

		if ( empty( $status['ok'] ) ) {
			return isset( $status['reason'] ) ? (string) $status['reason'] : __( 'The database check failed.', 'trustedlogin' );
		}

		return '';
	}

	/**
	 * Whether the tables are missing or older than this copy needs.
	 *
	 * @return bool
	 */
	public function schema_is_older(): bool {
		return version_compare( (string) get_option( $this->option( 'agent_schema' ), '0' ), self::SCHEMA_VERSION, '<' );
	}

	/**
	 * Whether the schema is present and passed its checks.
	 *
	 * @return bool
	 */
	public function ready(): bool {
		return '' === $this->unavailable_reason();
	}

	/**
	 * Whether the agent tables were created on this site, at any schema
	 * version. They are created at the first agent grant.
	 *
	 * @return bool
	 */
	public function installed(): bool {
		return false !== get_option( $this->option( 'agent_schema' ), false );
	}

	/**
	 * Whether agent access can be offered: the tables can be created at the
	 * first grant, or exist and passed their checks.
	 *
	 * @return bool
	 */
	public function available(): bool {
		return $this->names_fit() && ( ! $this->installed() || $this->ready() );
	}

	/**
	 * The charge statement: counts the call, moves the rate window, marks the
	 * admission charged and records its slot, in one statement. Arguments:
	 * minute, minute, slot, admission id, minute, per-minute limit. Changes
	 * two rows when the call is charged.
	 *
	 * @return string
	 */
	public function charge_sql(): string {
		$grants = $this->table( 'grants' );
		$adm    = $this->table( 'admissions' );

		return "UPDATE {$grants} g JOIN {$adm} a ON a.grant_id = g.id SET g.call_count = g.call_count + 1, g.rate_slot = IF( FLOOR( g.rate_slot / 1000 ) = %d, g.rate_slot + 1, %d * 1000 + 1 ), a.charged = 1, a.slot = %d WHERE a.id = %s AND a.charged = 0 AND a.state = 'running' AND g.status = 'active' AND g.epoch = a.epoch AND g.call_count < g.call_cap AND ( FLOOR( g.rate_slot / 1000 ) <> %d OR MOD( g.rate_slot, 1000 ) < %d )";
	}

	/**
	 * Whether the current connection commits each statement on its own.
	 *
	 * @return bool
	 */
	public function autocommit_on(): bool {
		global $wpdb;

		return '1' === (string) $wpdb->get_var( 'SELECT @@autocommit' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Session setting, no table read.
	}

	/**
	 * Creates or migrates the tables when needed, then checks engine,
	 * autocommit and statement shapes. Stores the result. A failed check runs
	 * again after five minutes, so a site works once its owner fixed the cause.
	 *
	 * @param bool $force Re-run the checks also when they passed.
	 *
	 * @return string Empty on success, otherwise why agents are unavailable.
	 */
	public function install( bool $force = false ): string {
		if ( ! $this->names_fit() ) {
			return $this->unavailable_reason();
		}

		$is_older   = $this->schema_is_older();
		$status     = get_option( $this->option( 'agent_status' ) );
		$is_settled = is_array( $status ) && ( ! empty( $status['ok'] ) || time() - (int) $status['checked_at'] < self::RECHECK_SECONDS );

		if ( ! $force && ! $is_older && $is_settled ) {
			return $this->unavailable_reason();
		}

		// Tables from a newer copy stay as they are: dbDelta() would change their columns back.
		if ( $is_older || self::SCHEMA_VERSION === get_option( $this->option( 'agent_schema' ) ) ) {
			$this->create_tables();
			update_option( $this->option( 'agent_schema' ), self::SCHEMA_VERSION, false );
		}

		return $this->store_check();
	}

	/**
	 * Checks the tables and stores the result.
	 *
	 * @return string Empty on success, otherwise why agents are unavailable.
	 */
	private function store_check(): string {
		$reason = $this->check();

		update_option(
			$this->option( 'agent_status' ),
			array(
				'ok'         => '' === $reason,
				'reason'     => $reason,
				'checked_at' => time(),
			),
			false
		);

		return $reason;
	}

	/**
	 * Creates the tables, or adds what an older version of them lacks.
	 *
	 * @return void
	 */
	private function create_tables(): void {
		global $wpdb;

		$current = get_option( $this->option( 'agent_schema' ) );

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$collate = $wpdb->get_charset_collate();
		$grants  = $this->table( 'grants' );
		$adm     = $this->table( 'admissions' );
		$slots   = $this->table( 'slots' );
		$events  = $this->table( 'events' );

		$sql = array(
			"CREATE TABLE {$grants} (
  id char(32) NOT NULL,
  request_id char(32) NULL DEFAULT NULL,
  support_id varchar(64) NOT NULL DEFAULT '',
  status varchar(10) NOT NULL DEFAULT 'active',
  epoch bigint(20) unsigned NOT NULL DEFAULT 1,
  end_reason varchar(64) NOT NULL DEFAULT '',
  blog_id bigint(20) unsigned NOT NULL DEFAULT 1,
  audience varchar(255) NOT NULL DEFAULT '',
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at bigint(20) unsigned NOT NULL DEFAULT 0,
  expires_at bigint(20) unsigned NOT NULL DEFAULT 0,
  inactivity_seconds int(10) unsigned NOT NULL DEFAULT 86400,
  last_activity_at bigint(20) unsigned NOT NULL DEFAULT 0,
  operations longtext NOT NULL,
  actor_policy varchar(10) NOT NULL DEFAULT 'bot',
  key_id char(16) NOT NULL DEFAULT '',
  key_pub char(64) NOT NULL DEFAULT '',
  adm_count bigint(20) unsigned NOT NULL DEFAULT 0,
  adm_cap bigint(20) unsigned NOT NULL DEFAULT 6000,
  adm_slot bigint(20) unsigned NOT NULL DEFAULT 0,
  call_count bigint(20) unsigned NOT NULL DEFAULT 0,
  call_cap bigint(20) unsigned NOT NULL DEFAULT 5000,
  rate_slot bigint(20) unsigned NOT NULL DEFAULT 0,
  reclaim_count int(10) unsigned NOT NULL DEFAULT 0,
  denied_logged int(10) unsigned NOT NULL DEFAULT 0,
  denied_count bigint(20) unsigned NOT NULL DEFAULT 0,
  reference varchar(191) NOT NULL DEFAULT '',
  run_ref char(32) NULL DEFAULT NULL,
  ended_at bigint(20) unsigned NOT NULL DEFAULT 0,
  end_reported tinyint(1) unsigned NOT NULL DEFAULT 0,
  end_emailed tinyint(1) unsigned NOT NULL DEFAULT 0,
  checkin_run varchar(64) NOT NULL DEFAULT '',
  checkin_state varchar(8) NOT NULL DEFAULT '',
  checkin_at bigint(20) unsigned NOT NULL DEFAULT 0,
  agent_code varchar(10) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY request_id (request_id),
  KEY support_id (support_id),
  KEY status_expires (status,expires_at)
) ENGINE=InnoDB {$collate};",
			"CREATE TABLE {$adm} (
  id char(32) NOT NULL,
  grant_id char(32) NOT NULL,
  nonce_key varchar(64) NOT NULL,
  epoch bigint(20) unsigned NOT NULL DEFAULT 0,
  operation varchar(64) NOT NULL DEFAULT '',
  admitted_at bigint(20) unsigned NOT NULL DEFAULT 0,
  deadline_at bigint(20) unsigned NOT NULL DEFAULT 0,
  slot tinyint(3) unsigned NOT NULL DEFAULT 0,
  charged tinyint(1) unsigned NOT NULL DEFAULT 0,
  state varchar(10) NOT NULL DEFAULT 'running',
  PRIMARY KEY  (id),
  UNIQUE KEY nonce_key (nonce_key),
  KEY grant_admitted (grant_id,admitted_at),
  KEY state_deadline (state,deadline_at)
) ENGINE=InnoDB {$collate};",
			"CREATE TABLE {$slots} (
  grant_id char(32) NOT NULL,
  slot tinyint(3) unsigned NOT NULL,
  holder varchar(32) NOT NULL DEFAULT '',
  claimed_at bigint(20) unsigned NOT NULL DEFAULT 0,
  UNIQUE KEY grant_slot (grant_id,slot)
) ENGINE=InnoDB {$collate};",
			"CREATE TABLE {$events} (
  id char(32) NOT NULL,
  grant_id char(32) NOT NULL,
  kind varchar(10) NOT NULL,
  dedupe_key varchar(80) NOT NULL,
  request_id varchar(32) NOT NULL DEFAULT '',
  nonce_key varchar(64) NOT NULL DEFAULT '',
  admission_id varchar(32) NOT NULL DEFAULT '',
  operation varchar(64) NOT NULL DEFAULT '',
  actor_type varchar(10) NOT NULL DEFAULT '',
  actor_id varchar(64) NOT NULL DEFAULT '',
  run_id varchar(64) NOT NULL DEFAULT '',
  actor_approved_by varchar(100) NOT NULL DEFAULT '',
  canonical text NULL,
  signature varchar(128) NOT NULL DEFAULT '',
  key_id varchar(16) NOT NULL DEFAULT '',
  body mediumtext NULL,
  result_status varchar(64) NOT NULL DEFAULT '',
  output_bytes int(10) unsigned NOT NULL DEFAULT 0,
  output_hash varchar(64) NOT NULL DEFAULT '',
  created_at bigint(20) unsigned NOT NULL DEFAULT 0,
  created_us bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY grant_dedupe (grant_id,dedupe_key),
  KEY grant_created (grant_id,created_at)
) ENGINE=InnoDB {$collate};",
		);

		dbDelta( $sql );

		// dbDelta() changes column types but not whether a column allows NULL.
		$not_null = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Schema introspection.
			$wpdb->prepare(
				"SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME IN ('request_id','run_ref') AND IS_NULLABLE = 'NO'",
				$grants
			)
		);
		foreach ( (array) $not_null as $column ) {
			$wpdb->query( "ALTER TABLE {$grants} MODIFY {$column} char(32) NULL DEFAULT NULL" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Column names from the fixed list above.
		}

		// Grants that ended before end emails existed get none.
		if ( is_string( $current ) && version_compare( $current, '5', '<' ) ) {
			$wpdb->query( "UPDATE {$grants} SET end_emailed = 1 WHERE status = 'ended'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.
		}

		// The key-refresh gate row exists before any request can race on it.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Gate row read and written only by direct SQL.
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no')",
				$this->option( 'keyfetch' )
			)
		);
	}

	/**
	 * Checks engine, autocommit and statement shapes.
	 *
	 * @return string Empty on success, otherwise the reason.
	 */
	private function check(): string {
		global $wpdb;

		$names = array();
		foreach ( self::suffixes() as $suffix ) {
			$names[] = $this->table( $suffix );
		}

		$placeholders = implode( ',', array_fill( 0, count( $names ), '%s' ) );

		$engines = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Schema introspection.
			$wpdb->prepare(
				"SELECT TABLE_NAME AS t, ENGINE AS e FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholder list built above.
				$names
			),
			ARRAY_A
		);

		if ( count( (array) $engines ) !== count( $names ) ) {
			return __( 'The agent tables could not be created.', 'trustedlogin' );
		}

		foreach ( $engines as $row ) {
			if ( 'innodb' !== strtolower( (string) $row['e'] ) ) {
				return __( 'Agent access needs InnoDB database tables, and this site created them with another storage engine.', 'trustedlogin' );
			}
		}

		if ( ! $this->autocommit_on() ) {
			return __( 'Agent access needs the database connection to commit each statement on its own (autocommit), and it is turned off on this site.', 'trustedlogin' );
		}

		if ( ! $this->self_test() ) {
			return __( 'The database on this site did not run the statements agent access depends on.', 'trustedlogin' );
		}

		return '';
	}

	/**
	 * Runs every statement shape the route uses on throwaway rows.
	 *
	 * @return bool
	 */
	private function self_test(): bool {
		global $wpdb;

		$grants = $this->table( 'grants' );
		$adm    = $this->table( 'admissions' );
		$slots  = $this->table( 'slots' );

		$gid   = Codec::random_id();
		$aid   = Codec::random_id();
		$nonce = 'selftest:' . Codec::random_id();
		$now   = time();
		$min   = (int) floor( $now / 60 );

		$suppress = $wpdb->suppress_errors( true );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Statement-shape self-test on throwaway rows; table names come from $wpdb->prefix.
		try {
			$ok = 1 === $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$grants} (id, request_id, status, epoch, created_at, expires_at, last_activity_at, inactivity_seconds, operations, adm_cap, call_cap) VALUES (%s, %s, 'active', 1, %d, %d, %d, 1800, '{}', 10, 1)",
					$gid,
					$gid,
					$now,
					$now + 600,
					$now
				)
			);

			$ok = $ok && 1 === $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$grants} SET adm_count = adm_count + 1, adm_slot = IF( FLOOR( adm_slot / 1000 ) = %d, adm_slot + 1, %d * 1000 + 1 ) WHERE id = %s AND status = 'active' AND expires_at > %d AND last_activity_at > %d - inactivity_seconds AND blog_id = %d AND adm_count < adm_cap AND ( FLOOR( adm_slot / 1000 ) <> %d OR MOD( adm_slot, 1000 ) < %d )",
					$min,
					$min,
					$gid,
					$now,
					$now,
					1,
					$min,
					60
				)
			);

			$ok = $ok && 1 === $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$adm} (id, grant_id, nonce_key, epoch, operation, admitted_at, deadline_at, charged, state) SELECT %s, g.id, %s, g.epoch, %s, %d, %d, 0, 'running' FROM {$grants} g WHERE g.id = %s AND g.status = 'active'",
					$aid,
					$nonce,
					'selftest',
					$now,
					$now + 10,
					$gid
				)
			);

			$dup = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$adm} (id, grant_id, nonce_key, epoch, operation, admitted_at, deadline_at, charged, state) SELECT %s, g.id, %s, g.epoch, %s, %d, %d, 0, 'running' FROM {$grants} g WHERE g.id = %s AND g.status = 'active'",
					Codec::random_id(),
					$nonce,
					'selftest',
					$now,
					$now + 10,
					$gid
				)
			);
			$ok  = $ok && false === $dup;

			$ok = $ok && 1 === $wpdb->query(
				$wpdb->prepare( "INSERT INTO {$slots} (grant_id, slot, holder, claimed_at) VALUES (%s, 1, '', 0)", $gid )
			);

			$ok = $ok && 1 === $wpdb->query(
				$wpdb->prepare( "UPDATE {$slots} SET holder = %s, claimed_at = %d WHERE grant_id = %s AND slot = 1 AND holder = ''", $aid, $now, $gid )
			);

			$charge = $this->charge_sql();

			$ok = $ok && 2 === $wpdb->query( $wpdb->prepare( $charge, $min, $min, 1, $aid, $min, 60 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
			$ok = $ok && 0 === $wpdb->query( $wpdb->prepare( $charge, $min, $min, 1, $aid, $min, 60 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
			$ok = $ok && '1' === (string) $wpdb->get_var( $wpdb->prepare( "SELECT call_count FROM {$grants} WHERE id = %s", $gid ) );

			$ok = $ok && 1 === $wpdb->query(
				$wpdb->prepare( "UPDATE {$grants} SET last_activity_at = GREATEST( last_activity_at, %d ) WHERE id = %s AND epoch = %d AND status = 'active'", $now + 1, $gid, 1 )
			);

			$ok = $ok && 1 === $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$adm} a JOIN {$grants} g ON g.id = a.grant_id JOIN {$slots} s ON s.grant_id = a.grant_id AND s.holder = a.id SET a.state = 'released' WHERE a.id = %s AND a.state = 'running' AND a.charged = 1 AND g.status = 'active' AND g.epoch = a.epoch AND g.expires_at > %d AND g.last_activity_at > %d - g.inactivity_seconds AND a.deadline_at > %d",
					$aid,
					$now,
					$now,
					$now
				)
			);
		} catch ( \Throwable $e ) {
			$ok = false;
		}

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$adm} WHERE grant_id = %s", $gid ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$slots} WHERE grant_id = %s", $gid ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$grants} WHERE id = %s", $gid ) );
		// phpcs:enable

		$wpdb->suppress_errors( $suppress );

		return $ok;
	}

	/**
	 * Deletes up to $limit rows past retention, and aborts admissions whose
	 * worker is long past its deadline.
	 *
	 * @param int $limit Rows per kind.
	 *
	 * @return void
	 */
	public function purge( int $limit = 100 ): void {
		global $wpdb;

		if ( ! $this->ready() ) {
			return;
		}

		$grants = $this->table( 'grants' );
		$adm    = $this->table( 'admissions' );
		$slots  = $this->table( 'slots' );
		$events = $this->table( 'events' );
		$now    = time();

		/**
		 * Filters how many days events and ended grants are kept after a grant ends.
		 *
		 * @since 1.13.0
		 *
		 * @param int $days Days. Default 90.
		 */
		$days      = max( 1, (int) apply_filters( 'trustedlogin/' . $this->ns . '/agent/retention_days', self::RETENTION_DAYS ) );
		$retention = $now - $days * DAY_IN_SECONDS;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Retention cleanup; table names come from $wpdb->prefix.
		$stale = $wpdb->get_col(
			$wpdb->prepare( "SELECT id FROM {$adm} WHERE state = 'running' AND deadline_at < %d LIMIT %d", $now - 600, $limit )
		);

		foreach ( $stale as $admission_id ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$adm} SET state = 'aborted' WHERE id = %s AND state = 'running'", $admission_id ) );
		}

		// Found with a plain read and deleted by id: a DELETE that searches the
		// table locks rows of calls that are running.
		$finished = $wpdb->get_col(
			$wpdb->prepare( "SELECT id FROM {$adm} WHERE state IN ('released','withheld','aborted') AND admitted_at < %d LIMIT %d", $now - DAY_IN_SECONDS, $limit )
		);

		if ( $finished ) {
			$in = implode( ',', array_fill( 0, count( $finished ), '%s' ) );

			$wpdb->query( $wpdb->prepare( "DELETE FROM {$adm} WHERE id IN ({$in})", $finished ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholder list built above.
		}

		$old_grants = $wpdb->get_col(
			$wpdb->prepare( "SELECT id FROM {$grants} WHERE status = 'ended' AND ended_at > 0 AND ended_at < %d LIMIT 10", $retention )
		);

		if ( $old_grants ) {
			$in = implode( ',', array_fill( 0, count( $old_grants ), '%s' ) );

			$wpdb->query( $wpdb->prepare( "DELETE FROM {$events} WHERE grant_id IN ({$in}) LIMIT %d", array_merge( $old_grants, array( $limit ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholder list built above.

			foreach ( $old_grants as $grant_id ) {
				$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$events} WHERE grant_id = %s", $grant_id ) );
				if ( 0 === $left ) {
					$wpdb->query( $wpdb->prepare( "DELETE FROM {$slots} WHERE grant_id = %s", $grant_id ) );
					$wpdb->query( $wpdb->prepare( "DELETE FROM {$adm} WHERE grant_id = %s", $grant_id ) );
					$wpdb->query( $wpdb->prepare( "DELETE FROM {$grants} WHERE id = %s AND status = 'ended'", $grant_id ) );
				}
			}
		}
		// phpcs:enable
	}

	/**
	 * The file by which this copy of the SDK is known, relative to the plugins
	 * folder when it is part of a plugin.
	 *
	 * @return string
	 */
	private static function this_copy(): string {
		$file = plugin_basename( __FILE__ );

		return is_file( WP_PLUGIN_DIR . '/' . $file ) ? $file : wp_normalize_path( __FILE__ );
	}

	/**
	 * Records that this copy of the SDK uses the tables. Plugins of one vendor
	 * can share them.
	 *
	 * @return void
	 */
	public function remember_copy(): void {
		$copies = (array) get_option( $this->option( 'agent_copies' ), array() );
		$copy   = self::this_copy();

		if ( ! in_array( $copy, $copies, true ) ) {
			$copies[] = $copy;
			update_option( $this->option( 'agent_copies' ), $copies, false );
		}
	}

	/**
	 * Copies of the SDK that use the tables and stay installed when the plugin
	 * that is being deleted is gone.
	 *
	 * @return string[]
	 */
	private function other_copies(): array {
		$copies   = array_unique( array_merge( (array) get_option( $this->option( 'agent_copies' ), array() ), array( self::this_copy() ) ) );
		$deleted  = defined( 'WP_UNINSTALL_PLUGIN' ) ? dirname( (string) constant( 'WP_UNINSTALL_PLUGIN' ) ) : '';
		$active   = array_merge( (array) get_option( 'active_plugins', array() ), array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		$active   = array_map( 'dirname', $active );
		$is_other = static function ( $copy ) use ( $deleted, $active ) {
			$folder = path_is_absolute( $copy ) ? '' : strtok( $copy, '/' );
			$file   = '' === $folder ? $copy : WP_PLUGIN_DIR . '/' . $copy;

			if ( '' !== $folder && $folder === $deleted ) {
				return false;
			}

			// This code runs from the plugin that is being deleted, or from an active plugin with the same PHP prefix.
			$is_deleted = self::this_copy() === $copy && ! in_array( $folder, $active, true );

			return ! $is_deleted && is_file( $file );
		};

		return array_values( array_filter( $copies, $is_other ) );
	}

	/**
	 * Drops this namespace's agent tables and options on the current site.
	 * Keeps them while another installed plugin uses them. End the open grants
	 * first.
	 *
	 * @return array{tables: int, options: int}
	 */
	public function uninstall(): array {
		global $wpdb;

		$other_copies = $this->other_copies();

		if ( $other_copies ) {
			update_option( $this->option( 'agent_copies' ), $other_copies, false );

			return array(
				'tables'  => 0,
				'options' => 0,
			);
		}

		$tables = 0;
		foreach ( self::suffixes() as $suffix ) {
			if ( false !== $wpdb->query( 'DROP TABLE IF EXISTS ' . $this->table( $suffix ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Documented uninstall; table name from $wpdb->prefix.
				++$tables;
			}
		}

		foreach ( array( 'agent_schema', 'agent_status', 'agent_copies', 'agent_page', 'keys', 'keyfetch' ) as $suffix ) {
			delete_option( $this->option( $suffix ) );
		}

		$options = (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Documented uninstall.
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( 'tl_' . $this->stem . '_' ) . '%'
			)
		);

		wp_cache_delete( 'alloptions', 'options' );

		return array(
			'tables'  => $tables,
			'options' => $options,
		);
	}
}
