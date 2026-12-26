<?php
/**
 * Custom code that changes a plugin.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds the code on a site that changes the vendor's plugin: functions on its
 * hooks, templates that a theme replaces, and snippets that name one of its
 * hooks or words. Makes the operations for custom code of `agent/can_read`.
 *
 * An agent can read only what this finds, by the ID it gets in the list. It
 * can't name a file.
 */
final class CustomCode {

	/**
	 * How many of each kind are listed.
	 */
	const LIMIT = 200;

	/**
	 * How much an agent can read in one call.
	 */
	const READ_LIMIT = 10;

	/**
	 * Bytes of the code in one answer, as JSON.
	 */
	const OUTPUT_LIMIT = 200000;

	/**
	 * Bytes of a template.
	 */
	const MAX_FILE = 500000;

	/**
	 * The shortest text that is looked for. A prefix of 3 characters is looked
	 * for together with the `_`, `/` or `-` after it.
	 */
	const MIN_LENGTH = 4;

	/**
	 * Words that WordPress's own hooks start with, and words of PHP, HTML and
	 * themes. A prefix of only such words would find code that has nothing to
	 * do with the vendor's plugin.
	 */
	const COMMON_WORDS = 'abstract action actions activate activated activity add added admin after ajax all allow allowed app application apps archive array asset assets atom '
		. 'attach attachment attribute audio auth author auto automatic available avatar background before begin block blocks blog body border browse bulk button '
		. 'can cancel category change check class clean clear code color comment comments component components const content core create created cron css current '
		. 'custom customize customizer dashboard data date deactivate debug default delete deleted deprecated disable display div document domain download '
		. 'dynamic echo edit editable edited editor else email embed emoji enable end enqueue example excerpt exit export extra false feed file filesystem filter '
		. 'final flush font fonts force foreach form format found function gallery generate get global handle has header heartbeat height hidden home hook hooked '
		. 'hooks html http https icon image images img import important inc include includes index init input insert install jquery key kses lang language layout '
		. 'layouts let lib link list load locale log login logout loop mail make manage map margin media menu meta metadata module month name namespace nav '
		. 'navigation network networks new next node nonce notify null number oembed old option options padding page paginate parent parse part parts password '
		. 'pattern patterns permalink personal php plugin plugins position post posts pre preview previous print privacy private process profile protected public '
		. 'query quick random react recovery redirect register registered registration remove render replace request requests require respond rest restore '
		. 'restrict retrieve return revision rewrite robots role root rss run sanitize save saved schedule screen script scss search secure self send session set '
		. 'shortcode should show shutdown sidebar single site snippet spam span src start static status string style styles submenu switch table tables tag '
		. 'template templates term terms text the theme themes this time title transient transition translation translations true type update updated upgrader '
		. 'upload url use user username users validate value var vendor view views while widget widgets width window wordpress wpmu write xmlrpc';

	/**
	 * What to look for: `hooks`, `words`, `templates` and `skip_plugins`.
	 *
	 * @var array<string, string[]>
	 */
	private $look_for;

	/**
	 * Folders of the active theme and its parent.
	 *
	 * @var array<string, array{from: string, name: string}>|null
	 */
	private $themes;

	/**
	 * Lines of the files where a customer adds code by hand, by file.
	 *
	 * @var array<string, string[]>|null
	 */
	private $own_files;

	/**
	 * Constructor.
	 *
	 * @param array $args Arguments, see docs/agent-access.md.
	 *
	 * @throws \InvalidArgumentException When they are wrong.
	 */
	public function __construct( array $args ) {
		$prefixes = array_values( (array) ( $args['prefix'] ?? array() ) );
		$own      = array();

		if ( ! $prefixes ) {
			throw new \InvalidArgumentException( 'Custom code needs a prefix: the word that names of your hooks start with, such as `acme`.' );
		}

		foreach ( $prefixes as $prefix ) {
			$problem = is_string( $prefix ) ? self::prefix_problem( $prefix ) : 'A prefix is a text.';

			if ( '' !== $problem ) {
				throw new \InvalidArgumentException( esc_html( $problem ) );
			}

			$own[] = preg_quote( $prefix, '~' );

			$args['hooks']     = array_merge( (array) ( $args['hooks'] ?? array() ), array( $prefix . '_', $prefix . '/' ) );
			$args['words']     = array_merge( (array) ( $args['words'] ?? array() ), array( '.' . $prefix . '-' ) );
			$args['templates'] = array_merge( (array) ( $args['templates'] ?? array() ), array( $prefix ) );
		}

		$rules = array(
			'hooks'        => array( '~^[\w/.-]{4,}$~D', 'A hook is the start of its name, with at least 4 characters.' ),
			'words'        => array( '~^(?=.*[\w/-]{4})\S+$~D', 'A word has at least 4 characters and no spaces.' ),
			'templates'    => array( '~^[\w-]+(?:/[\w-]+)*$~D', 'A template folder is a path in the theme, such as `acme` or `parts/acme`.' ),
			'skip_plugins' => array( '~^[\w.-]+\*?$~D', 'A plugin is the name of its folder. It can end with *.' ),
		);

		foreach ( $rules as $name => $rule ) {
			$this->look_for[ $name ] = array_values( array_unique( (array) ( $args[ $name ] ?? array() ) ) );

			foreach ( $this->look_for[ $name ] as $value ) {
				if ( ! is_string( $value ) || ! preg_match( $rule[0], $value ) ) {
					throw new \InvalidArgumentException( esc_html( $rule[1] ) );
				}

				// What is found has the whole text in it. So with the prefix anywhere in it, as in `gk/acme/` or `.wp-block-acme-`, it is about the plugin.
				if ( 'skip_plugins' !== $name && ! preg_match( '~(?<![A-Za-z0-9])(?i:' . implode( '|', $own ) . ')(?![a-z0-9])~', $value ) ) {
					throw new \InvalidArgumentException( esc_html( sprintf( '`%s` does not have your prefix in it. Each hook, word and template folder needs it. If your plugin uses more than one, list them all in `prefix`.', $value ) ) );
				}
			}
		}
	}

	/**
	 * Why a word can't be a prefix.
	 *
	 * @param string $prefix Word.
	 *
	 * @return string Empty when it can.
	 */
	public static function prefix_problem( string $prefix ): string {
		if ( ! preg_match( '~^[A-Za-z][\w-]*[A-Za-z\d]$~D', $prefix ) || strlen( $prefix ) < self::MIN_LENGTH - 1 ) {
			return 'A prefix is the word that names of your hooks start with, such as `acme`, with at least 3 characters.';
		}

		$words  = preg_split( '/[_-]+/', strtolower( $prefix ) );
		$is_own = static function ( $word ) {
			return strlen( $word ) >= self::MIN_LENGTH - 1 && false === strpos( ' ' . self::COMMON_WORDS . ' ', ' ' . $word . ' ' );
		};

		return array_filter( (array) $words, $is_own ) ? '' : sprintf( 'The prefix `%s` is too common. It would find code that has nothing to do with your plugin.', $prefix );
	}

	/**
	 * How much this finds on this site now, for the customer.
	 *
	 * @return string Empty when something on the site stops the search.
	 */
	public function finds(): string {
		try {
			$counts = array_map( 'count', $this->find() );
		} catch ( \Throwable $e ) {
			return '';
		}

		return sprintf(
			/* translators: 1: "3 functions". 2: "1 template". 3: "0 snippets". */
			__( 'Right now this matches %1$s, %2$s, %3$s.', 'trustedlogin' ),
			/* translators: %d: number of functions. */
			sprintf( _n( '%d function', '%d functions', $counts['functions'], 'trustedlogin' ), $counts['functions'] ),
			/* translators: %d: number of templates. */
			sprintf( _n( '%d template', '%d templates', $counts['templates'], 'trustedlogin' ), $counts['templates'] ),
			/* translators: %d: number of snippets. */
			sprintf( _n( '%d snippet', '%d snippets', $counts['snippets'], 'trustedlogin' ), $counts['snippets'] )
		);
	}

	/**
	 * The operation that lists the code, and the one that reads it. Code is
	 * not read on a network.
	 *
	 * @param string $name Name of the first.
	 * @param array  $args Arguments.
	 *
	 * @throws \InvalidArgumentException When `code` is wrong.
	 *
	 * @return array<string, array>
	 */
	public function definitions( string $name, array $args ): array {
		$code     = $args['code'] ?? true;
		$is_texts = is_array( $code ) && ! array_diff( array_keys( $code ), array( 'label', 'description', 'warning' ) );

		if ( ! is_bool( $code ) && ! $is_texts ) {
			throw new \InvalidArgumentException( 'code is true, false, or a list with label, description and warning.' );
		}

		$definitions = array( $name => $this->list_definition( $args ) );

		if ( false === $code || ! self::can_read() ) {
			return $definitions;
		}

		return $definitions + array( $name . '-source' => $this->read_definition( $is_texts ? $code : array() ) );
	}

	/**
	 * The operation that lists the code.
	 *
	 * @param array $args Arguments.
	 *
	 * @return array
	 */
	private function list_definition( array $args ): array {
		$str = array( 'type' => 'string' );

		return Description::with_texts(
			$args,
			array(
				/* translators: %s: name of a plugin. */
				'label'            => sprintf( __( 'List custom code that changes %s', 'trustedlogin' ), $args['plugin'] ),
				'description'      => sprintf(
					/* translators: %s: starts of names of hooks, words and folders. */
					__( 'Functions of your theme, other plugins and snippets that change this plugin, and templates your theme replaces: their names, files and titles. Not the code. It looks for: %s.', 'trustedlogin' ),
					implode( ', ', array_unique( array_merge( $this->look_for['hooks'], $this->look_for['words'], $this->look_for['templates'] ) ) )
				),
				'finds'            => array( $this, 'finds' ),
				'input_schema'     => array(),
				'output_schema'    => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'looked_for' => $this->looked_for_schema(),
						'functions'  => self::items(
							array(
								'id'       => $str,
								'hook'     => $str,
								'priority' => $str,
								'function' => $str,
								'from'     => array(
									'type' => 'string',
									'enum' => array( 'theme', 'parent theme', 'plugin', 'must-use plugin', 'snippet', 'other' ),
								),
								'name'     => $str,
								'file'     => $str,
								'line'     => array( 'type' => 'integer' ),
								'readable' => array( 'type' => 'boolean' ),
							)
						),
						'templates'  => self::items(
							array(
								'id'       => $str,
								'theme'    => $str,
								'file'     => $str,
								'readable' => array( 'type' => 'boolean' ),
							)
						),
						'snippets'   => self::items(
							array(
								'id'       => $str,
								'plugin'   => $str,
								'title'    => $str,
								'language' => $str,
								'runs'     => $str,
								'names'    => array(
									'type'  => 'array',
									'items' => $str,
								),
								'readable' => array( 'type' => 'boolean' ),
							)
						),
						'truncated'  => array( 'type' => 'boolean' ),
					),
				),
				'execute'          => array( $this, 'list_code' ),
				'max_output_bytes' => 400000,
			)
		);
	}

	/**
	 * The operation that reads code from the list.
	 *
	 * @param array $texts Texts of the vendor.
	 *
	 * @return array
	 */
	private function read_definition( array $texts ): array {
		$str = array( 'type' => 'string' );

		return Description::with_texts(
			$texts,
			array(
				'label'            => __( 'Read the custom code itself', 'trustedlogin' ),
				'description'      => __( 'The code of the functions, templates and snippets in the list. From your theme, must-use plugins and snippet plugins, not from other plugins.', 'trustedlogin' ),
				'warning'          => __( 'Code can hold keys and passwords. Keys that are named as one or look random are removed. A password you chose yourself, a name or a phone number in the code can stay. The agent\'s AI provider will read the code.', 'trustedlogin' ),
				'input_schema'     => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'ids' ),
					'properties'           => array(
						'ids' => array(
							'type'        => 'array',
							'minItems'    => 1,
							'maxItems'    => self::READ_LIMIT,
							'description' => 'IDs from the list of custom code.',
							'items'       => array(
								'type'      => 'string',
								'maxLength' => 32,
							),
						),
					),
				),
				'output_schema'    => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'looked_for' => $this->looked_for_schema(),
						'code'       => self::items(
							array(
								'id'        => $str,
								'found'     => array( 'type' => 'boolean' ),
								'title'     => $str,
								'language'  => $str,
								'text'      => $str,
								'truncated' => array( 'type' => 'boolean' ),
							)
						),
					),
				),
				'execute'          => array( $this, 'read_code' ),
				'max_output_bytes' => 262144,
			)
		);
	}

	/**
	 * Schema of a list of objects.
	 *
	 * @param array $properties Properties.
	 *
	 * @return array
	 */
	private static function items( array $properties ): array {
		return array(
			'type'  => 'array',
			'items' => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => $properties,
			),
		);
	}

	/**
	 * What was looked for, as an `enum`. So it is part of the operation's
	 * hash, and the customer has to allow a wider search again.
	 *
	 * @return array
	 */
	private function looked_for_schema(): array {
		return array(
			'type'  => 'array',
			'items' => array(
				'type' => 'string',
				'enum' => $this->looked_for(),
			),
		);
	}

	/**
	 * What was looked for, such as `hook: acme_`. The kind is a part of it: a
	 * word finds snippets, and a hook of the same name also functions.
	 *
	 * @return string[]
	 */
	private function looked_for(): array {
		$kinds = array(
			'hooks'        => 'hook',
			'words'        => 'word',
			'templates'    => 'template',
			'skip_plugins' => 'not in plugin',
		);
		$out   = array();

		foreach ( $kinds as $name => $kind ) {
			foreach ( $this->look_for[ $name ] as $value ) {
				$out[] = $kind . ': ' . $value;
			}
		}

		return $out;
	}

	/**
	 * Lists the code.
	 *
	 * @return array
	 */
	public function list_code(): array {
		$found   = array( 'looked_for' => $this->looked_for() );
		$cleaner = LogCleaner::for_site();
		$is_cut  = false;

		foreach ( $this->find() as $kind => $items ) {
			$is_cut         = $is_cut || count( $items ) > self::LIMIT;
			$found[ $kind ] = array();

			foreach ( array_slice( $items, 0, self::LIMIT ) as $id => $item ) {
				$shown = array( 'id' => (string) $id );

				foreach ( $item['shown'] as $name => $value ) {
					$is_file = 'file' === $name;
					$clean   = static function ( $text ) use ( $cleaner, $is_file ) {
						return is_string( $text ) && '' !== $text ? (string) $cleaner->value( wp_strip_all_tags( $text ), $is_file ) : $text;
					};

					$shown[ $name ] = is_array( $value ) ? array_map( $clean, $value ) : $clean( $value );
				}

				$shown['readable'] = is_callable( $item['read'] );
				$found[ $kind ][]  = $shown;
			}
		}

		return $found + array( 'truncated' => $is_cut );
	}

	/**
	 * Reads code from the list.
	 *
	 * @param mixed $grant Grant.
	 * @param array $input Input.
	 *
	 * @return array
	 */
	public function read_code( $grant, array $input ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Operation callable signature.
		$found   = array();
		$out     = array();
		$bytes   = 0;
		$cleaner = LogCleaner::for_site();

		foreach ( $this->find() as $items ) {
			$found += $items;
		}

		foreach ( array_unique( $input['ids'] ) as $id ) {
			$item   = $found[ $id ] ?? null;
			$code   = $item && is_callable( $item['read'] ) ? call_user_func( $item['read'] ) : null;
			$clean  = is_string( $code ) ? $cleaner->code( $code, $item['language'] ) : null;
			$size   = $clean ? strlen( (string) wp_json_encode( $clean['code'] ) ) : 0;
			$is_big = $bytes + $size > self::OUTPUT_LIMIT;
			$bytes += $is_big ? 0 : $size;

			$out[] = array(
				'id'        => $item ? (string) $id : '',
				'found'     => null !== $clean,
				'title'     => $item ? (string) $cleaner->value( wp_strip_all_tags( $item['title'] ), false ) : '',
				'language'  => $item ? $item['language'] : '',
				'text'      => $clean && ! $is_big ? $clean['code'] : '',
				'truncated' => $clean && ( $is_big || $clean['is_cut'] ),
			);
		}

		return array(
			'looked_for' => $this->looked_for(),
			'code'       => $out,
		);
	}

	/**
	 * Finds the code. Each item has what the list shows, a title, a language,
	 * and a function that reads it, or null when it can't be read.
	 *
	 * @return array{functions: array, templates: array, snippets: array} Items by ID.
	 */
	private function find(): array {
		return array(
			'functions' => $this->functions(),
			'templates' => $this->templates(),
			'snippets'  => $this->snippets(),
		);
	}

	/**
	 * ID of an item. The same code has the same ID in the next call. It starts
	 * with a letter, because PHP makes a number of an array key with only digits.
	 *
	 * @param string ...$parts What makes it different from the others.
	 *
	 * @return string
	 */
	private static function id( string ...$parts ): string {
		return 'c' . substr( hash( 'sha256', implode( "\n", $parts ) ), 0, 12 );
	}

	/**
	 * Functions of others on the vendor's hooks.
	 *
	 * @return array
	 */
	private function functions(): array {
		$found = array();

		foreach ( $GLOBALS['wp_filter'] as $hook => $filter ) {
			$hook = (string) $hook;

			if ( ! self::starts_with_one( $hook, $this->look_for['hooks'] ) || ! $filter instanceof \WP_Hook ) {
				continue;
			}

			foreach ( $filter->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = self::reflect( $callback['function'] ?? null );

					if ( ! $function ) {
						continue;
					}

					$name  = $function->isClosure() ? '{closure}' : ( $function instanceof \ReflectionMethod ? $function->class . '::' . $function->name : $function->name );
					$file  = wp_normalize_path( (string) $function->getFileName() );
					$line  = (int) $function->getStartLine();
					$end   = (int) $function->getEndLine();
					$added = self::is_from_wordpress( $file ) ? $this->added_at( $hook, $name ) : null;

					if ( $added ) {
						list( $file, $line ) = $added;
						$end                 = $line;
					}

					$place = $this->place( $file );

					if ( ! $place ) {
						continue;
					}

					$file = $place['file'];
					$id   = self::id( $hook, (string) $priority, $name, $file, (string) $line );

					$found[ $id ] = array(
						'shown'    => array(
							'hook'     => $hook,
							'priority' => (string) $priority,
							'function' => $name,
							'from'     => $place['from'],
							'name'     => $place['name'],
							'file'     => $file,
							'line'     => '' === $file ? 0 : $line,
						),
						'title'    => $name . ' on ' . $hook,
						'language' => 'php',
						'read'     => ! $place['is_readable'] ? null : static function () use ( $file, $line, $end ) {
							$lines = file( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file -- A file of this site.

							return $lines ? implode( '', array_slice( $lines, $line - 1, $end - $line + 1 ) ) : null;
						},
					);
				}
			}
		}

		return $found;
	}

	/**
	 * Looks a callback up.
	 *
	 * @param mixed $callback Callback.
	 *
	 * @return \ReflectionFunctionAbstract|null
	 */
	public static function reflect( $callback ) {
		try {
			if ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}

			if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) ) {
				// Loading a class runs its file, and one whose parent is missing stops PHP.
				$is_loaded = is_object( $callback[0] ) || class_exists( (string) $callback[0], false );

				return $is_loaded ? new \ReflectionMethod( $callback[0], $callback[1] ) : null;
			}

			if ( is_string( $callback ) || $callback instanceof \Closure ) {
				return new \ReflectionFunction( $callback );
			}

			return is_object( $callback ) ? new \ReflectionMethod( $callback, '__invoke' ) : null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Whether a function is WordPress's or PHP's own. Such a function, often
	 * `__return_false`, does not say who put it on the hook.
	 *
	 * @param string $file Its file. Empty for a function of PHP.
	 *
	 * @return bool
	 */
	public static function is_from_wordpress( string $file ): bool {
		return '' === $file || null !== self::in_folder( $file, wp_normalize_path( ABSPATH . WPINC ) ) || null !== self::in_folder( $file, wp_normalize_path( ABSPATH . 'wp-admin' ) );
	}

	/**
	 * Where the customer puts a function of WordPress or PHP on a hook, as in
	 * `add_filter( 'acme_total', '__return_false' );`. Looks in the PHP files
	 * at the top of the theme and among the must-use plugins. When it is in
	 * none of them, a plugin does it, most often the vendor's own.
	 *
	 * @param string $hook Hook.
	 * @param string $name Function.
	 *
	 * @return array{0: string, 1: int}|null File and line.
	 */
	private function added_at( string $hook, string $name ): ?array {
		if ( null === $this->own_files ) {
			$this->own_files = array();

			foreach ( array_merge( array_keys( $this->themes() ), array( wp_normalize_path( WPMU_PLUGIN_DIR ) ) ) as $folder ) {
				foreach ( array_slice( (array) glob( $folder . '/*.php' ), 0, self::LIMIT ) as $file ) {
					$this->own_files[ (string) $file ] = filesize( $file ) <= self::MAX_FILE ? (array) file( $file ) : array(); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file -- A file of this site.
				}
			}
		}

		// Not a line that is turned off, and not another hook that starts the same.
		$pattern = '~^(?!\s*+(?://|#|/?\*)).*?\badd_(?:filter|action)\s*+\(\s*+(["\'])' . preg_quote( $hook, '~' ) . '\1\s*+,\s*+(["\'])' . preg_quote( $name, '~' ) . '\2~';

		foreach ( $this->own_files as $file => $lines ) {
			foreach ( preg_grep( $pattern, $lines ) as $number => $line ) {
				return array( wp_normalize_path( $file ), $number + 1 );
			}
		}

		return null;
	}

	/**
	 * Where a function comes from.
	 *
	 * @param string $file Its file, as PHP names it.
	 *
	 * @return array{from: string, name: string, file: string, is_readable: bool}|null Null when it is the vendor's own or WordPress's.
	 */
	private function place( string $file ): ?array {
		if ( self::is_from_wordpress( $file ) ) {
			return null;
		}

		$place = array(
			'from'        => 'other',
			'name'        => '',
			'file'        => $file,
			'is_readable' => false,
		);

		$plugin     = (string) strtok( self::in_folder( $file, wp_normalize_path( WP_PLUGIN_DIR ) ) ?? self::from_plugins( $file ), '/(' );
		$snippet_of = false === strpos( $file, "eval()'d code" ) ? null : ( Snippets::PLUGINS[ $plugin ] ?? $plugin );

		foreach ( Snippets::folders() as $name => $folder ) {
			$snippet_of = null === self::in_folder( $file, wp_normalize_path( $folder ) ) ? $snippet_of : $name;
		}

		// Its code is read as a snippet, which has a title.
		if ( null !== $snippet_of ) {
			return array(
				'from' => 'snippet',
				'name' => $snippet_of,
				'file' => '',
			) + $place;
		}

		foreach ( $this->themes() as $folder => $theme ) {
			if ( null !== self::in_folder( $file, $folder ) ) {
				return array(
					'from'        => $theme['from'],
					'name'        => $theme['name'],
					'is_readable' => self::can_read(),
				) + $place;
			}
		}

		if ( null !== self::in_folder( $file, wp_normalize_path( WPMU_PLUGIN_DIR ) ) ) {
			return array(
				'from'        => 'must-use plugin',
				'name'        => basename( $file ),
				'is_readable' => self::can_read(),
			) + $place;
		}

		if ( '' !== $plugin ) {
			return $this->is_skipped( $plugin ) ? null : array(
				'from' => 'plugin',
				'name' => $plugin,
			) + $place;
		}

		return $place;
	}

	/**
	 * A file as WordPress names it in the plugin folder. Finds also plugins
	 * whose folder is a link.
	 *
	 * @param string $file File.
	 *
	 * @return string Empty when it is in no plugin.
	 */
	private static function from_plugins( string $file ): string {
		$name = plugin_basename( $file );

		return trim( $file, '/' ) === $name || false === strpos( $name, '/' ) ? '' : $name;
	}

	/**
	 * A file without its folder.
	 *
	 * @param string $file   File.
	 * @param string $folder Folder.
	 *
	 * @return string|null Null when it is not in it.
	 */
	private static function in_folder( string $file, string $folder ): ?string {
		foreach ( array( $folder, wp_normalize_path( (string) realpath( $folder ) ) ) as $start ) {
			$start = untrailingslashit( $start ) . '/';

			if ( '/' !== $start && 0 === strpos( $file, $start ) ) {
				return substr( $file, strlen( $start ) );
			}
		}

		return null;
	}

	/**
	 * Whether a plugin is the vendor's own: the one this copy of the SDK is
	 * in, or one that the vendor named.
	 *
	 * @param string $plugin Folder.
	 *
	 * @return bool
	 */
	private function is_skipped( string $plugin ): bool {
		if ( strtok( plugin_basename( __FILE__ ), '/' ) === $plugin ) {
			return true;
		}

		foreach ( $this->look_for['skip_plugins'] as $skipped ) {
			if ( $skipped === $plugin || ( '*' === substr( $skipped, -1 ) && 0 === strpos( $plugin, substr( $skipped, 0, -1 ) ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Folders of the active theme and its parent.
	 *
	 * @return array<string, array{from: string, name: string}>
	 */
	private function themes(): array {
		if ( null === $this->themes ) {
			$this->themes = array(
				wp_normalize_path( get_stylesheet_directory() ) => array(
					'from' => 'theme',
					'name' => (string) wp_get_theme()->get( 'Name' ),
				),
			);

			// Without a parent theme it is the same folder, and the entry above stays.
			$this->themes += array(
				wp_normalize_path( get_template_directory() ) => array(
					'from' => 'parent theme',
					'name' => (string) wp_get_theme( get_template() )->get( 'Name' ),
				),
			);
		}

		return $this->themes;
	}

	/**
	 * Whether an agent can read code on this site. On a network, a site's
	 * administrator can't see the code of the network.
	 *
	 * @return bool
	 */
	public static function can_read(): bool {
		return ! is_multisite();
	}

	/**
	 * Templates of the vendor that a theme replaces.
	 *
	 * @return array
	 */
	private function templates(): array {
		$found = array();

		foreach ( $this->themes() as $root => $theme ) {
			foreach ( $this->look_for['templates'] as $folder ) {
				foreach ( self::files( $root, $folder ) as $file ) {
					$found[ self::id( $file ) ] = array(
						'shown'    => array(
							'theme' => $theme['name'],
							'file'  => $file,
						),
						'title'    => substr( $file, strlen( $root ) + 1 ),
						'language' => strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ),
						'read'     => ! self::can_read() ? null : static function () use ( $file ) {
							return filesize( $file ) <= self::MAX_FILE ? (string) file_get_contents( $file ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file of this site.
						},
					);
				}
			}
		}

		return $found;
	}

	/**
	 * Code files in a folder of a theme. A folder that is a link counts when it
	 * leads to a place in the theme, and links in it are not followed.
	 *
	 * @param string $theme Folder of the theme.
	 * @param string $name  Folder in it.
	 *
	 * @return string[]
	 */
	private static function files( string $theme, string $name ): array {
		$folder = $theme . '/' . $name;
		$place  = wp_normalize_path( (string) realpath( $folder ) ) . '/';

		if ( ! is_dir( $folder ) || 0 !== strpos( $place, wp_normalize_path( (string) realpath( $theme ) ) . '/' ) ) {
			return array();
		}

		$files = array();

		try {
			$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $folder, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD );
			$iterator->setMaxDepth( 6 );

			foreach ( $iterator as $file ) {
				if ( $file->isFile() && ! $file->isLink() && preg_match( '/^(?:php|html?|twig|css|js)$/iD', $file->getExtension() ) ) {
					$files[] = wp_normalize_path( $file->getPathname() );
				}

				if ( count( $files ) > self::LIMIT ) {
					break;
				}
			}
		} catch ( \UnexpectedValueException $e ) {
			// The server may not open the folder.
			return $files;
		}

		sort( $files );

		return $files;
	}

	/**
	 * Active snippets that name one of the hooks or words.
	 *
	 * @return array
	 */
	private function snippets(): array {
		$found = array();
		$names = array();

		foreach ( array_merge( $this->look_for['hooks'], $this->look_for['words'] ) as $name ) {
			$names[] = ( preg_match( '/^\w/', $name ) ? '(?<![A-Za-z0-9_])' : '' ) . preg_quote( $name, '~' );
		}

		if ( ! $names ) {
			return array();
		}

		foreach ( Snippets::active() as $snippet ) {
			$count = preg_match_all( '~(?:' . implode( '|', $names ) . ')[\w/-]*+~', $snippet['code'], $m );

			// The code is not looked at when the pattern fails.
			if ( ! $count ) {
				continue;
			}

			$code = $snippet['code'];

			$found[ self::id( $snippet['key'] ) ] = array(
				'shown'    => array(
					'plugin'   => $snippet['from'],
					'title'    => $snippet['title'],
					'language' => $snippet['language'],
					'runs'     => $snippet['runs'],
					'names'    => array_map(
						static function ( $name ) {
							return substr( $name, 0, 100 );
						},
						array_slice( array_values( array_unique( $m[0] ) ), 0, 20 )
					),
				),
				'title'    => $snippet['title'],
				'language' => $snippet['language'],
				'read'     => ! self::can_read() ? null : static function () use ( $code ) {
					return $code;
				},
			);
		}

		return $found;
	}

	/**
	 * Whether a text starts with one of these.
	 *
	 * @param string   $text   Text.
	 * @param string[] $starts Starts.
	 *
	 * @return bool
	 */
	private static function starts_with_one( string $text, array $starts ): bool {
		foreach ( $starts as $start ) {
			if ( 0 === strpos( $text, $start ) ) {
				return true;
			}
		}

		return false;
	}
}
