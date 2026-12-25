<?php
/**
 * Writes a draft of `agent/can_read`.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Looks at a plugin on a test site, and writes what agents could read of it for
 * its developer to shorten. For `bin/agent-draft.php`: the SDK never calls it.
 * The draft holds names and no values.
 *
 * @since 1.13.0
 */
final class Draft {

	/**
	 * Folders with code of others.
	 */
	const SKIP = '~/(?:vendor[\w-]*|node_modules|libraries|third-party|tests)/~';

	/**
	 * Fields that WordPress adds to any post.
	 */
	const OF_WORDPRESS = '/^_(?:edit_|wp_|thumbnail_id$|oembed_|encloseme$|pingme$)/';

	/**
	 * Words in names of options that only keep track of the plugin itself.
	 */
	const HOUSEKEEPING = '/(?:^|[_-])(?:versions?|activat(?:ed|ion)|install(?:ed|ation)?|onboarding|timeout|timestamp|migrat(?:ed|ion|ions)|upgraded?|upgrades|cron|cache|notices?|dismissed|promotions?|telemetry)(?:$|[_-])/i';

	/**
	 * Options of WordPress that plugins also write.
	 */
	const OPTIONS_OF_WORDPRESS = '/^(?:siteurl|home|blog.*|admin_email|users_can_register|default_.*|active_.*|rewrite_rules|permalink_structure|page_.*|show_on_front|template|stylesheet|sidebars_widgets|site_icon|widget_.*|theme_mods_.*|cron|recently_.*|uninstall_plugins|posts_per_page|timezone_string|gmt_offset|date_format|time_format|thumbnail_.*|medium_.*|large_.*|wp_.*|WPLANG)$/';

	/**
	 * Names of personal data, with `_` between their words. `email_template` and `billing_cycle` are none.
	 */
	const PERSONAL = '/(?:^|_)(?:(?:first|last|middle|full|nick|sur|display|user|customer|payer|billing|shipping)_?name|e_?mails?|(?:tele)?phones?|mobile(?:_(?:number|phone))?$|fax|address(?:es)?|ips?|birth\w*|dob|(?:billing|shipping)_(?:city|state|country|company)|zip(?:_code)?$|post(?:al_?)?code|iban|bic|(?:vat|tax|card|account)_(?:number|id)|user_agent|payers?|recipients?|customers?(?:_(?:ids?|notes?|data))?$)(?:_|$)/';

	/**
	 * A name that can't be a value itself, such as an email address or the name of a person.
	 */
	const PLAIN = '~^[A-Za-z_][\w.:/-]{0,63}$~D';

	/**
	 * The most names of one kind.
	 */
	const LIMIT = 40;

	/**
	 * How many posts to look at.
	 */
	const POSTS = 50;

	/**
	 * Folder of the plugin.
	 *
	 * @var string
	 */
	private $folder;

	/**
	 * Names that are left out, by the reason.
	 *
	 * @var array<string, string[]>
	 */
	private $left_out = array(
		'the name looks like one of a password or a key' => array(),
		'the name looks like personal data of the customers of the site' => array(),
		'they look like fields of other plugins'         => array(),
	);

	/**
	 * How many names are left out because they can be values themselves.
	 *
	 * @var int
	 */
	private $not_plain = 0;

	/**
	 * Names in the code of the plugin: `hooks`, `types` of posts, `options` it
	 * writes and `tables`.
	 *
	 * @var array<string, string[]>
	 */
	private $in_code = array(
		'hooks'   => array(),
		'types'   => array(),
		'options' => array(),
		'tables'  => array(),
	);

	/**
	 * Every text in the code that can be a name.
	 *
	 * @var array<string, int>
	 */
	private $texts = array();

	/**
	 * Constructor.
	 *
	 * @since 1.13.0
	 *
	 * @param string $folder Folder of the plugin.
	 */
	public function __construct( string $folder ) {
		$this->folder = $folder;
	}

	/**
	 * The draft as PHP code.
	 *
	 * @since 1.13.0
	 *
	 * @return string Empty when the plugin has no hooks of its own.
	 */
	public function text(): string {
		$this->look_at_code();

		$prefixes = self::prefixes( $this->in_code['hooks'] );

		if ( ! $prefixes ) {
			return '';
		}

		$notes = array( 'A draft to shorten. List only what your support team needs, and write the texts as your customers know them.' );
		$draft = array();

		foreach ( $this->post_types( $prefixes ) as $type ) {
			$fields = $this->fields( $type, $prefixes );

			if ( ! $fields ) {
				$notes[] = sprintf( 'There is nothing to read of the post type %s here. If support needs it, add one on this site and run this again.', $type );
				continue;
			}

			$draft[ self::name( $type, $prefixes, $draft ) ] = array(
				'post_type' => $type,
				'fields'    => $fields,
			);
		}

		$options = $this->options( $prefixes );

		if ( $options ) {
			$notes[]           = 'Options that only keep track of versions, updates or caches are left out.';
			$draft['settings'] = array( 'options' => $options );
		}

		$usable = array_values(
			array_filter(
				$prefixes,
				static function ( $prefix ) {
					return '' === CustomCode::prefix_problem( $prefix );
				}
			)
		);

		if ( $usable ) {
			$draft['custom-code'] = array( 'prefix' => 1 === count( $usable ) ? $usable[0] : $usable );
		}

		if ( $usable !== $prefixes ) {
			$notes[] = sprintf( 'Custom code is not looked for by %s, because the word is too short or too common. If your plugin has a longer word of its own, add it to prefix.', implode( ', ', array_diff( $prefixes, $usable ) ) );
		}

		$tables = $this->tables( $prefixes );

		if ( $tables ) {
			$notes[] = 'These tables are not in the draft. To read something of them, write the functions list and read: ' . implode( ', ', $tables ) . '.';
		}

		foreach ( array_filter( $this->left_out ) as $reason => $names ) {
			$notes[] = "Left out, because {$reason}: " . implode( ', ', array_unique( $names ) ) . '.';
		}

		if ( $this->not_plain ) {
			$notes[] = sprintf( 'Also left out: %d with a name that can be a value, such as an email address.', $this->not_plain );
		}

		$comment = '';

		foreach ( $notes as $note ) {
			// A name can hold anything, also the end of a line.
			$comment .= '// ' . preg_replace( '/[^\x20-\x7e]++|\?>/', ' ', $note ) . "\n";
		}

		return $comment . "'can_read' => " . self::export( $draft ) . ",\n";
	}

	/**
	 * Reads names from the code.
	 *
	 * @return void
	 */
	private function look_at_code(): void {
		$text     = '\s*+["\']([\w/.-]++)';
		$patterns = array(
			'hooks'   => '~\b(?:apply_filters|do_action)(?:_ref_array)?+\s*+\(' . $text . '~',
			'types'   => '~\bregister_post_type\s*+\(' . $text . '["\']~',
			'options' => '~\b(?:(?:add|update)_option\s*+\(|register_setting\s*+\([^,()]++,)' . $text . '["\']~',
			'tables'  => '~\$wpdb->prefix\s*+(?:\}|\.\s*+["\'])(\w++)~',
		);

		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->folder, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( 'php' !== $file->getExtension() || preg_match( self::SKIP, substr( wp_normalize_path( $file->getPathname() ), strlen( wp_normalize_path( $this->folder ) ) ) ) ) {
				continue;
			}

			$code = (string) file_get_contents( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file of the plugin.

			foreach ( $patterns as $kind => $pattern ) {
				preg_match_all( $pattern, $code, $found );
				$this->in_code[ $kind ] = array_merge( $this->in_code[ $kind ], $found[1] );
			}

			preg_match_all( '~(?<=["\'])[A-Za-z_][\w.:/-]{0,63}+(?=["\'])~', $code, $found );
			$this->texts += array_flip( $found[0] );
		}
	}

	/**
	 * What most hooks start with, such as `acme` or `code_snippets`, and other
	 * words that start the same, as in `edd_` and `edds_`.
	 *
	 * @param string[] $hooks Names of hooks. One can be only the start of a name.
	 *
	 * @return string[]
	 */
	private static function prefixes( array $hooks ): array {
		$counts = self::count_starts( $hooks, '' );
		$first  = (string) key( $counts );

		if ( '' === $first ) {
			return array();
		}

		$prefixes = array();

		foreach ( $counts as $word => $count ) {
			if ( (string) $word !== $first && ( ! self::is_long( $first ) || 0 !== strpos( (string) $word, $first ) || $count < $counts[ $first ] / 100 ) ) {
				continue;
			}

			$prefix = (string) $word;

			// Longer while nearly all of them go on with the same word.
			do {
				$next = self::count_starts( $hooks, $prefix );
				$more = $next && reset( $next ) > 0.8 * $count ? (string) key( $next ) : '';

				$prefix .= $more;
			} while ( '' !== $more );

			$prefixes[] = $prefix;
		}

		return $prefixes;
	}

	/**
	 * Counts the next word of names.
	 *
	 * @param string[] $names  Names.
	 * @param string   $before What they start with.
	 *
	 * @return array<string, int> The most frequent first.
	 */
	private static function count_starts( array $names, string $before ): array {
		$pattern = '' === $before ? '~^([A-Za-z][A-Za-z0-9]*+)[_/.-]~' : '~^' . preg_quote( $before, '~' ) . '([_-][A-Za-z0-9]++)[_/.-]~';
		$counts  = array();

		foreach ( $names as $name ) {
			if ( preg_match( $pattern, $name, $found ) ) {
				$counts[ $found[1] ] = ( $counts[ $found[1] ] ?? 0 ) + 1;
			}
		}

		arsort( $counts );

		return $counts;
	}

	/**
	 * Whether a word is long enough for `prefix`.
	 *
	 * @param string $word Word.
	 *
	 * @return bool
	 */
	private static function is_long( string $word ): bool {
		return strlen( $word ) > 2;
	}

	/**
	 * A pattern for names that start with one of the words.
	 *
	 * @param string[] $prefixes Words.
	 *
	 * @return string
	 */
	private static function pattern( array $prefixes ): string {
		return '/^_?(?:' . implode( '|', $prefixes ) . ')(?:$|[_-])/i';
	}

	/**
	 * Post types of the plugin that exist on this site.
	 *
	 * @param string[] $prefixes Words its names start with.
	 *
	 * @return string[]
	 */
	private function post_types( array $prefixes ): array {
		$in_code = $this->in_code['types'];

		return array_values(
			array_filter(
				get_post_types(),
				static function ( $type ) use ( $in_code, $prefixes ) {
					return in_array( $type, $in_code, true ) || preg_match( self::pattern( $prefixes ), $type );
				}
			)
		);
	}

	/**
	 * Fields of a post type, from the newest posts of this site.
	 *
	 * @param string   $type     Post type.
	 * @param string[] $prefixes Words its names start with.
	 *
	 * @return array For `fields`.
	 */
	private function fields( string $type, array $prefixes ): array {
		$posts = get_posts(
			array(
				'post_type'        => $type,
				'post_status'      => 'any',
				'numberposts'      => self::POSTS,
				'orderby'          => 'ID',
				'suppress_filters' => true,
			)
		);

		$values = array();

		foreach ( $posts as $post ) {
			// Only when it holds settings. A text for visitors is no answer to a question of support.
			$content = json_decode( $post->post_content, true );
			$found   = is_array( $content ) ? array( 'post_content' => $content ) : array();

			foreach ( array_keys( (array) get_post_meta( $post->ID ) ) as $key ) {
				if ( preg_match( self::OF_WORDPRESS, (string) $key ) ) {
					continue;
				}

				// Any plugin can add fields to a post.
				if ( preg_match( self::pattern( $prefixes ), (string) $key ) || $this->is_in_code( (string) $key ) ) {
					$found[ $key ] = get_post_meta( $post->ID, (string) $key, true );
				} else {
					$this->leave_out( 'they look like fields of other plugins', (string) $key );
				}
			}

			foreach ( $found as $key => $value ) {
				$values[ $key ] = is_array( $value ) && is_array( $values[ $key ] ?? null ) ? $values[ $key ] + $value : $value;
			}
		}

		return $this->names( $values, $prefixes );
	}

	/**
	 * Whether the code of the plugin has a name, also without the `_` that hides a field.
	 *
	 * @param string $name Name.
	 *
	 * @return bool
	 */
	private function is_in_code( string $name ): bool {
		return isset( $this->texts[ $name ] ) || isset( $this->texts[ ltrim( $name, '_' ) ] );
	}

	/**
	 * Leaves a name out of the draft, and says so in its comment when the name is no value.
	 *
	 * @param string $reason One of the reasons in `$left_out`.
	 * @param string $name   Name.
	 *
	 * @return void
	 */
	private function leave_out( string $reason, string $name ): void {
		if ( preg_match( self::PLAIN, $name ) ) {
			$this->left_out[ $reason ][] = $name;
		} else {
			++$this->not_plain;
		}
	}

	/**
	 * Options of the plugin.
	 *
	 * @param string[] $prefixes Words its names start with.
	 *
	 * @return array For `options`.
	 */
	private function options( array $prefixes ): array {
		global $wpdb;

		$names  = array_unique( $this->in_code['options'] );
		$values = array();

		foreach ( $prefixes as $prefix ) {
			$found = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name", $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress has no function for it.
			$names = array_merge( $names, preg_grep( self::pattern( $prefixes ), $found ) );
		}

		sort( $names );

		foreach ( array_unique( $names ) as $name ) {
			$value = get_option( $name, null );

			if ( null !== $value && ! preg_match( self::HOUSEKEEPING, $name ) && ! preg_match( self::OPTIONS_OF_WORDPRESS, $name ) ) {
				$values[ $name ] = $value;
			}
		}

		return $this->names( $values, $prefixes );
	}

	/**
	 * Tables of the plugin.
	 *
	 * @param string[] $prefixes Words its names start with.
	 *
	 * @return string[]
	 */
	private function tables( array $prefixes ): array {
		global $wpdb;

		$tables = array();

		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ) as $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress has no function for it.
			$name = substr( $table, strlen( $wpdb->prefix ) );

			if ( in_array( $table, $wpdb->tables(), true ) ) {
				continue;
			}

			// Action Scheduler comes with many plugins.
			if ( ( in_array( $name, $this->in_code['tables'], true ) && 0 !== strpos( $name, 'actionscheduler_' ) ) || preg_match( self::pattern( $prefixes ), $name ) ) {
				$tables[] = $table;
			}
		}

		return array_slice( $tables, 0, self::LIMIT );
	}

	/**
	 * Names with a text for the customer. Of an array, the names in it.
	 *
	 * @param array    $values   Values by name.
	 * @param string[] $prefixes Words its names start with.
	 * @param string   $before   Name above it.
	 *
	 * @return array
	 */
	private function names( array $values, array $prefixes, string $before = '' ): array {
		$names = array();

		foreach ( $values as $name => $value ) {
			if ( count( $names ) >= self::LIMIT ) {
				break;
			}

			// Numbers of versions and objects are no names of settings.
			if ( preg_match( '/^[\d.]*+$/D', (string) $name ) || ( '' !== $before && preg_match( self::HOUSEKEEPING, $name ) ) ) {
				continue;
			}

			if ( ! preg_match( self::PLAIN, $name ) ) {
				++$this->not_plain;
				continue;
			}

			if ( SecretName::matches( $name ) ) {
				$this->leave_out( 'the name looks like one of a password or a key', $before . $name );
				continue;
			}

			if ( self::is_personal( $name ) ) {
				$this->leave_out( 'the name looks like personal data of the customers of the site', $before . $name );
				continue;
			}

			$inner = '' === $before && is_array( $value ) ? $this->names( $value, $prefixes, $name . '.' ) : array();

			// Nothing can be left of an array.
			if ( $inner || ! is_array( $value ) || ! array_filter( array_keys( $value ), 'is_string' ) || '' !== $before ) {
				$names[ $name ] = $inner ? $inner : self::label( $name, $prefixes );
			}
		}

		return $names;
	}

	/**
	 * Whether a name is one of personal data, such as `_billing_phone`.
	 *
	 * @param string $name Name.
	 *
	 * @return bool
	 */
	private static function is_personal( string $name ): bool {
		$name  = implode( '_', SecretName::words( $name ) );
		$is_of = (bool) preg_match( '/name(?:_\d+)?$/D', $name );

		// `email_template` is about an email. `first_name` ends like that and is not.
		return preg_match( self::PERSONAL, $name ) && ( $is_of || ! SecretName::is_about( $name ) );
	}

	/**
	 * A name in words, such as "Default layout" for `_acme_default_layout`.
	 *
	 * @param string   $name     Name.
	 * @param string[] $prefixes Words to leave out at the start.
	 *
	 * @return string
	 */
	private static function label( string $name, array $prefixes ): string {
		$text = (string) preg_replace( '/^_?(?:' . implode( '|', $prefixes ) . ')[_-]/i', '', $name );
		$text = trim( (string) preg_replace( array( '/(?<=[a-z])(?=[A-Z])/', '/[_\s-]++/' ), ' ', $text ) );

		return '' === $text ? $name : ucfirst( strtolower( $text ) );
	}

	/**
	 * A name for an entry that is not taken.
	 *
	 * @param string   $type     Post type.
	 * @param string[] $prefixes Words to leave out at the start.
	 * @param array    $taken    Entries by name.
	 *
	 * @return string
	 */
	private static function name( string $type, array $prefixes, array $taken ): string {
		$short = str_replace( ' ', '-', strtolower( self::label( $type, $prefixes ) ) );
		$long  = str_replace( '_', '-', strtolower( $type ) );
		$used  = array_merge( array_keys( $taken ), array( 'end', 'check', 'settings', 'custom-code' ) );

		return in_array( $short, $used, true ) || ! preg_match( '/^(?!tl-)[a-z][a-z0-9-]*$/D', $short ) ? $long : $short;
	}

	/**
	 * An array as PHP code.
	 *
	 * @param array $values Names, texts and lists of them.
	 * @param int   $depth  Tabs before it.
	 *
	 * @return string
	 */
	private static function export( array $values, int $depth = 0 ): string {
		if ( ! $values ) {
			return 'array()';
		}

		$is_list = array_keys( $values ) === range( 0, count( $values ) - 1 );
		$keys    = array();

		foreach ( array_keys( $values ) as $key ) {
			$keys[ $key ] = $is_list ? '' : self::quote( (string) $key );
		}

		$width = max( array_map( 'strlen', $keys ) );
		$code  = "array(\n";

		foreach ( $values as $key => $value ) {
			$code .= str_repeat( "\t", $depth + 1 ) . ( $is_list ? '' : str_pad( $keys[ $key ], $width ) . ' => ' );
			$code .= ( is_array( $value ) ? self::export( $value, $depth + 1 ) : self::quote( $value ) ) . ",\n";
		}

		return $code . str_repeat( "\t", $depth ) . ')';
	}

	/**
	 * A text as PHP code.
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	private static function quote( string $text ): string {
		return "'" . addcslashes( $text, "'\\" ) . "'";
	}
}
