<?php
/**
 * Removes secrets and personal data from error messages and reports.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cleans the text of one error, or one value of a report, at a time.
 *
 * The file and line number of the error are split off first, so nothing that
 * happens to the text can remove them. Files, addresses and other text that
 * is already clean is set aside: a marker takes its place until the end, so
 * a later step cannot take a file name for a key.
 *
 * Each pattern reads a character a fixed number of times. Keep it so: use
 * possessive quantifiers and a lookbehind that lets a run of characters match
 * only from its start. A pattern that fails makes the message null, and the
 * caller leaves the error out.
 */
final class LogCleaner {

	/**
	 * Bytes of a text that are cleaned. The rest is cut off.
	 */
	const TEXT_LIMIT = 8192;

	/**
	 * Characters of a cleaned line.
	 */
	const LINE_LIMIT = 1000;

	/**
	 * How many layers of encoding are decoded, less one.
	 */
	const DECODE_LIMIT = 8;

	const CUT = ' [...]';

	/**
	 * Stands for a secret until the end, when it becomes `[secret]`. The secret
	 * can be a word such as `password` that is also part of a field's name. This
	 * word keeps the name whole, and PRIVATE_FIELD still matches it.
	 */
	const HIDDEN = 'tlsecretvalue';

	/**
	 * A folder or file name in a path. It can hold up to three spaces when
	 * another name follows, as in `/Users/Jane Doe/Local Sites/`.
	 */
	const SEGMENT = '(?:[^\s.\/\\\\:\'"(),;<>&|\[\]{}?*`\x00-\x1f]++(?:\x20[^\s.\/\\\\:\'"(),;<>&|\[\]{}?*`\x00-\x1f]++){1,3}+(?=[\\\\\/])|[^\s\/\\\\:\'"(),;<>&|\[\]{}?*`\x00-\x1f]++)';

	/**
	 * The line number after a path.
	 */
	const LINE = '(\(\d++\)(?: : eval\(\)\'d code)?+|:\d++(?::\d++)?+| on line \d++)';

	const CODE_FILE = '\.(?:php\d?|phtml|inc|phar|twig|js)';

	/**
	 * A field whose value is removed: its name, the end of quotes or brackets
	 * around the name, and what separates it from the value. Covers JSON,
	 * addresses, var_export(), print_r(), var_dump() and serialize(). The name
	 * includes the keys after it, as in `acme[secret][live]` and `password[]`.
	 * A name without a value is skipped whole, so its keys are read once.
	 */
	const FIELD = '/(?<![\w.-])([\w.-]++(?:(?:\]|%5[Dd])?+(?:\[|%5[Bb])(?:(?!%5[BbDd])[^\[\]=:>])*+(?:\]|%5[Dd]))*+)'
		. '(?:(["\']?+\s*+(?:\]|%5[Dd])?+\s*+)(=>|=(?!=)|:(?!:)|;[sa]:\d++:|;O:\d++:"[^"]*+":\d++:)\s*+|(*SKIP)(*FAIL))/u';

	const PRIVATE_FIELD = '/pass|pwd|secret|token|auth|key|cookie|session|credential|logged_in|wordpress_sec/i';

	/**
	 * Keys and tokens that their first characters give away.
	 */
	const KNOWN_KEYS = '/(?<![A-Za-z0-9])(?:'
		. 'eyJ[\w-]++\.[\w-]++\.[\w-]*+'
		. '|[spr]k_(?:live|test)_[A-Za-z0-9]++'
		. '|whsec_[A-Za-z0-9+\/=]++'
		. '|sk-[\w-]{20,}+'
		. '|gh[opusr]_[A-Za-z0-9]++'
		. '|github_pat_\w++'
		. '|glpat-[\w-]++'
		. '|(?:AKIA|ASIA)[0-9A-Z]{16}(?![A-Za-z0-9])'
		. '|AIza[\w-]{30,}+'
		. '|ya29\.[\w-]++'
		. '|GOCSPX-[\w-]++'
		. '|xox[a-z]-[A-Za-z0-9-]++'
		. '|xapp-[A-Za-z0-9-]++'
		. '|(?:SK|AC)[0-9a-f]{32}(?![A-Za-z0-9])'
		. '|SG\.[\w-]{16,}+\.[\w-]++'
		. '|shp[a-z]{2}_[0-9a-fA-F]++'
		. '|sq0[a-z]{3}-[\w-]++'
		. '|npm_[A-Za-z0-9]{30,}+'
		. '|(?:c[ks]_)?+[0-9a-fA-F]{32,}+(?![A-Za-z0-9])'
		// Hashes of passwords: phpass, bcrypt as PHP and WordPress write it, and Argon2.
		. '|\$[PH]\$[.\/0-9A-Za-z]{31}'
		. '|\$(?:wp\$)?+2[abxy]\$\d\d\$[.\/0-9A-Za-z]{53}'
		. '|\$argon2(?:id|i|d)\$[\w=,+\/$.-]++'
		. ')|(?<!\d)\d{8,10}+:[\w-]{35}(?![\w-])/';

	/**
	 * Words that show where an SQL statement starts, in their order. Text for
	 * people can have the same words in small letters, so those need more of them.
	 */
	const QUERY_WORDS = array(
		array( '/\bSELECT\b/', '/\bFROM\b/' ),
		array( '/\b(?:INSERT|REPLACE)(?:\s++(?!INTO\b)[A-Z_]++)*+\s++INTO\b/' ),
		array( '/\bUPDATE\b/', '/\bSET\b/' ),
		array( '/\bDELETE\b/', '/\bFROM\b/' ),
		array( '/\bselect\b/i', '/\bfrom\b/i', '/\b(?:where|join|limit|(?:group|order)\s++by)\b/i' ),
		array( '/\b(?:insert|replace)(?:\s++ignore)?+\s++into\b/i', '/\bvalues?\b|\bset\b|\(/i' ),
		array( '/\bupdate\b/i', '/\bset\b/i', '/=/' ),
		array( '/\bdelete\b/i', '/\bfrom\b/i', '/\bwhere\b/i' ),
	);

	/**
	 * Folders of the site, as patterns, and what is shown for each.
	 *
	 * @var array<string, string>
	 */
	private $roots = array();

	/**
	 * Values removed wherever they appear, in every form.
	 *
	 * @var string[]
	 */
	private $secrets;

	/**
	 * Pattern of the names that are removed as whole words, or empty.
	 *
	 * @var string
	 */
	private $names = '';

	/**
	 * Text that is set aside.
	 *
	 * @var string[]
	 */
	private $aside = array();

	/**
	 * Constructor.
	 *
	 * @param string   $abspath     ABSPATH.
	 * @param string   $content_dir WP_CONTENT_DIR.
	 * @param string[] $secrets     Values to remove wherever they appear.
	 * @param string[] $names       Values to remove as whole words. File names in the site keep them.
	 */
	public function __construct( string $abspath, string $content_dir, array $secrets, array $names ) {
		$this->secrets = Secrets::forms( $secrets );

		if ( $names ) {
			$this->names = '/(?<![\w-])(?:' . implode( '|', array_map( 'preg_quote', $names, array_fill( 0, count( $names ), '/' ) ) ) . ')(?![\w-])/u';
		}

		$folders = array(
			$abspath                          => '.',
			(string) realpath( $abspath )     => '.',
			// A content folder outside ABSPATH keeps its own name.
			$content_dir                      => '[path]/' . basename( $content_dir ),
			(string) realpath( $content_dir ) => '[path]/' . basename( $content_dir ),
		);

		foreach ( $folders as $folder => $shown ) {
			$names = preg_split( '~[\\\\/]+~', (string) $folder, -1, PREG_SPLIT_NO_EMPTY );

			if ( ! $names ) {
				continue;
			}

			$is_windows = (bool) preg_match( '~^(?:[A-Za-z]:|\\\\\\\\)~', (string) $folder );
			$start      = preg_match( '~^[A-Za-z]:~', (string) $folder ) ? '' : '[\\\\\/]++';
			$pattern    = '/(?<![\w.\\\\\/-])' . $start . implode( '[\\\\\/]++', array_map( 'preg_quote', $names, array_fill( 0, count( $names ), '/' ) ) ) . '(?![\w-]|\.\w)/u' . ( $is_windows ? 'i' : '' );

			$this->roots += array( $pattern => $shown );
		}
	}

	/**
	 * Splits the file and line number off the end of a message.
	 *
	 * @param string $text Message.
	 *
	 * @return array{text: string, path: string, line: string} The path is empty when there is none.
	 */
	public static function split_location( string $text ): array {
		$none  = array(
			'text' => $text,
			'path' => '',
			'line' => '',
		);
		$start = max( 0, strlen( $text ) - 4096 );
		$end   = substr( $text, $start );

		if ( ! preg_match_all( '~(?:^| )in (?=/|[A-Za-z]:[\\\\/]|\\\\\\\\|phar://)~', $end, $m, PREG_OFFSET_CAPTURE ) ) {
			return $none;
		}

		list( $in, $offset ) = end( $m[0] );

		if ( ! preg_match( '~\G(.+?)( on line \d++|:\d++)$~D', $end, $m, 0, $offset + strlen( $in ) ) ) {
			return $none;
		}

		return array(
			'text' => substr( $text, 0, $start + $offset ),
			'path' => $m[1],
			'line' => $m[2],
		);
	}

	/**
	 * Cleans a message.
	 *
	 * @param string $prefix      Start of the line, which is shown as it is.
	 * @param string $text        Text without its location.
	 * @param string $path        File, or empty.
	 * @param string $line        Line number as PHP writes it.
	 * @param bool   $is_database Whether WordPress logged it for a database error.
	 * @param bool   $is_cut      Whether more lines of the text follow, which are left out.
	 * @param string $callers     Functions that ran the query, when they are not in the text.
	 *
	 * @return string|null Null when the text can't be cleaned.
	 */
	public function message( string $prefix, string $text, string $path, string $line, bool $is_database, bool $is_cut, string $callers = '' ): ?string {
		$this->aside = array();

		try {
			$text = $this->without_sql( $text, $is_database, $is_cut ) . ( '' === $callers ? '' : ' made by ' . $callers );
			$text = str_replace( $this->secrets, self::HIDDEN, $text );

			if ( strlen( $text ) > self::TEXT_LIMIT ) {
				// The last word can be a part of a secret, and one long word can be all there is.
				$text   = substr( $text, 0, self::TEXT_LIMIT );
				$text   = substr( $text, 0, (int) strrpos( $text, ' ' ) );
				$is_cut = true;
			}

			$text     = trim( $prefix . $this->clean( $text ) );
			$location = '' === $path ? '' : ' in ' . $this->put_back( $this->path( $path ) ) . $line;
		} catch ( \UnexpectedValueException $e ) {
			return null;
		}

		$room   = max( 0, self::LINE_LIMIT - mb_strlen( $location ) );
		$is_cut = ( $is_cut && ! $is_database ) || mb_strlen( $text ) > $room;

		return $is_cut ? mb_substr( $text, 0, max( 0, $room - strlen( self::CUT ) ) ) . self::CUT . $location : $text . $location;
	}

	/**
	 * Cleans one line of a stack trace. The arguments of the call become `...`.
	 *
	 * @param string $frame Line.
	 *
	 * @return string|null Null when the line can't be cleaned.
	 */
	public function frame( string $frame ): ?string {
		if ( preg_match( '/^(?:Stack trace:|#\d++ \{main\})$/D', $frame ) ) {
			return $frame;
		}

		if ( ! preg_match( '/^(#\d++ )(?:\[internal function\]|(.+?)(\(\d++\))): ((?:\{closure[^{}]*+\}|[^({])++)/', substr( $frame, 0, self::TEXT_LIMIT ), $m ) ) {
			return null;
		}

		$this->aside = array();

		try {
			$file = '' === $m[2] ? '[internal function]' : $this->put_back( $this->path( $m[2] ) ) . $m[3];
			$call = $this->clean( str_replace( $this->secrets, self::HIDDEN, $m[4] ) );
		} catch ( \UnexpectedValueException $e ) {
			return null;
		}

		return mb_substr( $m[1] . $file . ': ' . $call . '(...)', 0, self::LINE_LIMIT );
	}

	/**
	 * Cleans one value of a report.
	 *
	 * WordPress's own values hold no keys, addresses or personal data, but a
	 * version such as 5.8.1.2 looks like an IP address and `author: ` like a
	 * credential. So only secrets, folders and database names are removed from them.
	 *
	 * @param string $text              Value, on one line.
	 * @param bool   $is_from_wordpress Whether WordPress wrote it, and not a plugin.
	 *
	 * @return string|null Null when the value can't be cleaned.
	 */
	public function value( string $text, bool $is_from_wordpress ): ?string {
		$this->aside = array();

		// Control characters mark the text that is set aside.
		$text = (string) preg_replace( '/[\x00-\x1f\x7f]++/', ' ', $text );

		try {
			$text = $is_from_wordpress ? $text : $this->without_sql( $text, false, false );
			$text = str_replace( $this->secrets, self::HIDDEN, $text );

			if ( strlen( $text ) > self::TEXT_LIMIT ) {
				$text = substr( $text, 0, self::TEXT_LIMIT );
				$text = substr( $text, 0, (int) strrpos( $text, ' ' ) ) . self::CUT;
			}

			$text = $is_from_wordpress
				? $this->put_back( $this->without_names( $this->without_folders( $this->without_queries( $text ) ) ) )
				: $this->clean( $text );
		} catch ( \UnexpectedValueException $e ) {
			return null;
		}

		return mb_strlen( $text ) > self::LINE_LIMIT ? mb_substr( $text, 0, self::LINE_LIMIT - strlen( self::CUT ) ) . self::CUT : trim( $text );
	}

	/**
	 * Runs preg_replace() or preg_replace_callback().
	 *
	 * @param string          $pattern Pattern.
	 * @param string|callable $with    Replacement. A string is never called.
	 * @param string          $text    Text.
	 *
	 * @throws \UnexpectedValueException When the pattern fails, for example at a limit of the server.
	 *
	 * @return string
	 */
	private static function swap( string $pattern, $with, string $text ): string {
		$result = is_string( $with ) ? preg_replace( $pattern, $with, $text ) : preg_replace_callback( $pattern, $with, $text );

		if ( null === $result ) {
			throw new \UnexpectedValueException( 'A pattern failed.' );
		}

		return $result;
	}

	/**
	 * Sets clean text aside.
	 *
	 * @param string $text        Text.
	 * @param bool   $is_location Whether it is a file with a line number, which stays also inside a field that is removed.
	 *
	 * @return string The marker that takes its place. Markers consist of control characters, which the log reader removes from the log.
	 */
	private function set_aside( string $text, bool $is_location = false ): string {
		$this->aside[] = $text;

		return ( $is_location ? "\x01" : "\x03" ) . strtr( (string) ( count( $this->aside ) - 1 ), '0123456789', "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19" ) . "\x02";
	}

	/**
	 * Cleans text in a fixed order.
	 *
	 * Fields are looked for before each decoding, because decoding turns an
	 * `&` inside a value into one that looks like the end of the value.
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	private function clean( string $text ): string {
		for ( $i = 1; $i <= self::DECODE_LIMIT; $i++ ) {
			$text = self::swap( '/-----BEGIN (?:[A-Z]++ )*PRIVATE KEY-----.*?(?:-----END [A-Z ]*+-----|$)/s', '[redacted]', $text );
			$text = self::swap( '/\b(Bearer|Basic)\s++(?=[a-z]*+[^a-z\s]|[a-z]{12})[\w.~+\/=-]++/i', '$1 [redacted]', $text );
			$text = $this->without_elements( $text );
			$text = $this->without_queries( $text );
			$text = $this->without_folders( $text );
			$text = $this->without_fields( $text );
			$text = self::swap( '/<\/?(?:a|abbr|b|code|em|i|small|span|strong|u)(?=[\s\/>])[^<>]*+>/i', '', $text );
			$text = self::swap( '/<\/?(?:br|button|div|form|h[1-6]|hr|img|input|label|li|ol|option|p|pre|script|select|style|table|tbody|td|th|thead|tr|ul)(?=[\s\/>])[^<>]*+>/i', ' ', $text );

			$decoded = str_replace( $this->secrets, self::HIDDEN, self::decode( $text ) );

			if ( $decoded === $text || self::DECODE_LIMIT === $i ) {
				break;
			}

			$text = $decoded;
		}

		return $this->put_back( $this->without_names( self::without_values( $text ) ) );
	}

	/**
	 * Puts the text that was set aside in the place of its markers, and
	 * `[secret]` in the place of each secret.
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	private function put_back( string $text ): string {
		$text = self::swap(
			'/[\x01\x03]([\x10-\x19]++)\x02/',
			function ( $m ) {
				return $this->aside[ (int) strtr( $m[1], "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19", '0123456789' ) ];
			},
			$text
		);

		return str_replace( self::HIDDEN, '[secret]', $text );
	}

	/**
	 * Decodes one layer of string, HTML or address encoding. A space stays
	 * encoded, because a value ends at a space.
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	private static function decode( string $text ): string {
		$names    = array(
			'quot' => '"',
			'amp'  => '&',
			'lt'   => '<',
			'gt'   => '>',
			'apos' => "'",
		);
		$hex      = '(2[1-9a-f]|[3-6][0-9a-f]|7[0-9a-e])';
		$from_hex = static function ( $m ) {
			return chr( (int) hexdec( $m[1] ) );
		};
		$layers   = array(
			'/\\\\(?:u00' . $hex . '|(["\'\\\\\/]))/i' => static function ( $m ) use ( $from_hex ) {
				return $m[2] ?? $from_hex( $m );
			},
			'/&(' . implode( '|', array_keys( $names ) ) . ');/i' => static function ( $m ) use ( $names ) {
				return $names[ strtolower( $m[1] ) ];
			},
			'/&#x0*+' . $hex . ';/i'                   => $from_hex,
			'/&#0*+(3[3-9]|[4-9]\d|1[01]\d|12[0-6]);/' => static function ( $m ) {
				return chr( (int) $m[1] );
			},
			'/%' . $hex . '/i'                         => $from_hex,
		);

		foreach ( $layers as $pattern => $callback ) {
			$decoded = self::swap( $pattern, $callback, $text );

			if ( $decoded !== $text ) {
				return $decoded;
			}
		}

		return $text;
	}

	/**
	 * Removes SQL and every value that the database repeats from it. The
	 * names of tables, columns and keys stay when the database says that
	 * they are that.
	 *
	 * @param string $text        Text.
	 * @param bool   $is_database Whether WordPress logged it for a database error.
	 * @param bool   $is_cut      Whether more lines follow.
	 *
	 * @return string
	 */
	private function without_sql( string $text, bool $is_database, bool $is_cut ): string {
		$before = '';

		if ( ! $is_database ) {
			$start  = preg_match( '/SQLSTATE\[|SQL syntax|mysqli_sql_exception|WordPress database error|Duplicate entry [\'"]|Unknown column [\'"]|[Ii]ncorrect [\w ]{0,40}value: [\'"]/', $text, $m, PREG_OFFSET_CAPTURE ) ? $m[0][1] : strlen( $text );
			$before = substr( $text, 0, $start );
			$cut    = self::without_statement( $before );

			if ( $cut !== $before || strlen( $text ) === $start ) {
				return $cut;
			}

			$text = substr( $text, $start );
		}

		$callers = '';

		foreach ( array( ' for query ', ' (SQL: ', ' (Connection: ' ) as $start ) {
			$position = strpos( $text, $start );

			if ( false !== $position ) {
				$callers = $is_cut ? '' : self::callers( substr( $text, $position ) );
				$callers = '' === $callers ? '' : ' made by ' . $callers;
				$text    = substr( $text, 0, $position );
				$is_cut  = false;
			}
		}

		$near = strpos( $text, ' near ' );

		if ( false !== $near && false !== strpos( $text, 'SQL syntax' ) ) {
			$line = preg_match( '/ at line \d++$/D', $text, $m ) ? $m[0] : '';

			return $before . substr( $text, 0, $near ) . ' near [value]' . $line . $callers;
		}

		$text = self::without_statement( $text );
		$keep = function ( $m ) {
			return $this->set_aside( str_replace( $this->secrets, self::HIDDEN, $this->without_names( $m[0] ) ) );
		};
		$text = self::swap( '/(?<!Unknown )\b(?:[Tt]able|[Cc]olumn|[Ff]ield|[Kk]ey|name) \'[\w.$-]{1,130}+\'(?!\w)|\bin \'(?:field list|(?:where|order|group|having|on) clause|group statement)\'|\b(?:[Cc]an|doesn|isn|didn|couldn|wasn|aren|don|hasn)\'t\b/u', $keep, $text );

		$first = strcspn( $text, '\'"' );

		if ( strlen( $text ) === $first ) {
			return $before . $text . $callers;
		}

		$last     = max( (int) strrpos( $text, "'" ), (int) strrpos( $text, '"' ) );
		$after    = (string) substr( $text, $last + 1 );
		$is_whole = $last > $first && ! $is_cut && ! preg_match( '/^\w/u', $after );

		return $before . substr( $text, 0, $first ) . '[value]' . ( $is_whole ? $after : '' ) . $callers;
	}

	/**
	 * Removes everything from the start of an SQL statement, because nothing
	 * says where a value in it ends.
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	private static function without_statement( string $text ): string {
		$starts   = array( strlen( $text ) );
		$position = strpos( $text, ' for query ' );

		if ( false !== $position ) {
			$starts[] = $position + strlen( ' for query ' );
		}

		foreach ( self::QUERY_WORDS as $words ) {
			$start = null;
			$from  = 0;

			foreach ( $words as $word ) {
				if ( ! preg_match( $word, $text, $m, PREG_OFFSET_CAPTURE, $from ) ) {
					continue 2;
				}

				$start = $start ?? $m[0][1];
				$from  = $m[0][1] + strlen( $m[0][0] );
			}

			$starts[] = $start;
		}

		$start = min( $starts );

		return strlen( $text ) === $start ? $text : substr( $text, 0, $start ) . '[query]';
	}

	/**
	 * The functions WordPress names at the end of a database error.
	 *
	 * @param string $text Text that ends with ` made by ` and the functions.
	 *
	 * @return string Empty when the end holds anything else, such as words of the query.
	 */
	public static function callers( string $text ): string {
		$start = strrpos( $text, ' made by ' );

		if ( false === $start ) {
			return '';
		}

		$callers  = substr( $text, $start + 9 );
		$function = '(?:[\w\\\\]++(?:->|::))?+(?:[\w\\\\]*+\{closure[^{}]*+\}|[\w\\\\]++)(?:\(\'[^\'()]*+\'\))?+';

		// WordPress writes the files in the content folder without that folder.
		return preg_match( "/^{$function}(?:, {$function})*+$/D", $callers ) ? (string) preg_replace( '~\(\'/(?=(?:mu-)?plugins/|themes/)~', "('./", $callers ) : '';
	}

	/**
	 * Removes the text and attributes of XML elements such as `<Password>`
	 * and of form fields such as `<input name="password">`.
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	private function without_elements( string $text ): string {
		return self::swap(
			'/<([a-z][\w:.-]*+)([^<>]*+)>(?:<!\[CDATA\[)?+[^<\x01]*+/iu',
			static function ( $m ) {
				$is_private = preg_match( self::PRIVATE_FIELD, $m[1] )
					|| ( preg_match( '/\s(?:name|type|key|id)\s*+=\s*+["\']?+([\w.:-]++)/i', $m[2], $attribute ) && preg_match( self::PRIVATE_FIELD, $attribute[1] ) );

				return $is_private ? "<{$m[1]}>[redacted]" : $m[0];
			},
			$text
		);
	}

	/**
	 * Cuts addresses down to their host and path, and sets them aside.
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	private function without_queries( string $text ): string {
		$text = self::swap(
			'/(?<![\w+.-])([a-z][a-z0-9+.-]*+):\/\/((?:[^\s<>"\'\\\\\x00-\x1f]|\'(?=\w)|\\\\++(?!["\'&%]))++)/iu',
			function ( $m ) {
				// The account can hold a slash in its password. Digits and a slash after the colon are a port.
				$address = self::swap( '~^(?:[^/?#:@]*+:(?!\d++(?:/|$)).*@|[^/?#@]*+@)~u', '', $m[2] );
				$length  = strcspn( $address, '?#;' );
				$whole   = rtrim( $address, '.,:)]' );
				$end     = substr( $address, strlen( $whole ) );
				$address = substr( $whole, 0, $length );

				if ( '' !== $address && ( '/' === $address[0] || preg_match( '~^[A-Za-z]:/~', $address ) ) ) {
					// A file, such as file:///home/example/a.txt.
					return $this->set_aside( $m[1] . '://' . $this->path( $address ) ) . $end;
				}

				$address = self::swap( '~/services/T\w++/B\w++/\w++~', '/services/[redacted]', $address );

				return $this->set_aside( $m[1] . '://' . $this->without_names( $this->clean_segments( $address ) ) ) . $end;
			},
			$text
		);

		return self::swap( '/(?<=[\w\/])\?[\w%.\[\]-]++=(?:[^\s<>"\'\\\\\x01]|\'(?=\w)|\\\\++(?!["\'&%]))*+/u', '', $text );
	}

	/**
	 * Shortens every path and sets it aside.
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	private function without_folders( string $text ): string {
		$shorten = function ( $m ) {
			$is_file = isset( $m[1] ) && preg_match( '/' . self::CODE_FILE . '$/D', substr( $m[0], 0, - strlen( $m[1] ) ) );
			$line    = $m[1] ?? '';

			return $this->set_aside( $this->path( '' === $line ? $m[0] : substr( $m[0], 0, - strlen( $line ) ) ) . $line, (bool) $is_file );
		};

		$separator = '[\\\\\/]++';
		$text      = $this->mark_roots( $text );
		$starts    = array(
			// In a folder of the site.
			'[\x04-\x07](?:' . $separator . self::SEGMENT . ')*+',
			// Windows drives and network folders.
			'(?<!\w)[A-Za-z]:(?:' . $separator . self::SEGMENT . ')++',
			'(?<![\w\\\\:])\\\\\\\\[\w.-]++(?:\\\\(?!\\\\)' . self::SEGMENT . '){2,}+',
			// Anywhere else on the server.
			'(?:(?<![\w.<\\\\\/+~-])(?<!&lt;)|(?<=@anonymous))\/(?=[^\s\/\\\\])' . self::SEGMENT . '(?:\/++' . self::SEGMENT . ')*+',
		);

		foreach ( $starts as $start ) {
			// A backslash that ends a path is not one that escapes a quote.
			$text = self::swap( '/' . $start . '(?:\/|\\\\(?=[\s)\],;]|$))?+' . self::LINE . '?+/u', $shorten, $text );
		}

		// A relative file with a line number.
		return self::swap(
			'/(?<![\w.@+\\\\\/$-])[\w.@+\\\\\/-]*?\w' . self::CODE_FILE . self::LINE . '/u',
			function ( $m ) {
				return $this->set_aside( $this->clean_segments( substr( $m[0], 0, - strlen( $m[1] ) ) ) . $m[1], true );
			},
			$text
		);
	}

	/**
	 * Puts a control character in the place of each folder of the site.
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	private function mark_roots( string $text ): string {
		$mark = 4;

		foreach ( array_keys( $this->roots ) as $pattern ) {
			$text = self::swap( $pattern, chr( $mark++ ), $text );
		}

		return $text;
	}

	/**
	 * How a path is shown. In the site it is relative to WordPress. Of any
	 * other path the last two names are left.
	 *
	 * @param string $path Path.
	 *
	 * @return string
	 */
	private function path( string $path ): string {
		$path  = str_replace( $this->secrets, self::HIDDEN, $this->mark_roots( $path ) );
		$path  = self::swap( '~[\\\\/]++~', '/', preg_replace( '~^phar://~', '', $path ) ?? '' );
		$mark  = '' === $path ? 0 : ord( $path[0] );
		$shown = array_values( $this->roots )[ $mark - 4 ] ?? '';

		if ( '' !== $shown ) {
			return $shown . '/' . $this->clean_segments( ltrim( substr( $path, 1 ), '/' ) );
		}

		$names = array_slice( explode( '/', trim( $path, '/' ) ), -2 );
		$file  = (string) array_pop( $names );

		return '[path]/' . $this->without_names( $this->clean_segments( implode( '/', array_merge( $names, array( '' ) ) ) ) ) . $this->clean_segments( $file );
	}

	/**
	 * Removes private values from each name of a path.
	 *
	 * @param string $path Path.
	 *
	 * @return string
	 */
	private function clean_segments( string $path ): string {
		return implode( '/', array_map( array( __CLASS__, 'without_values' ), explode( '/', $path ) ) );
	}

	/**
	 * Removes the value of every field named like a credential.
	 *
	 * @param string $text Text.
	 *
	 * @throws \UnexpectedValueException When the pattern fails.
	 *
	 * @return string
	 */
	private function without_fields( string $text ): string {
		if ( false === preg_match_all( self::FIELD, $text, $fields, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			throw new \UnexpectedValueException( 'A pattern failed.' );
		}

		$out  = '';
		$done = 0;

		foreach ( $fields as $field ) {
			$name  = $field[1][0];
			$start = $field[0][1] + strlen( $field[0][0] );

			// `TokenException: Expired` is a class and its message.
			if ( $field[0][1] < $done || ! preg_match( self::PRIVATE_FIELD, $name ) || preg_match( '/(?:Exception|Error|\.php)$/D', $name ) ) {
				continue;
			}

			$is_print_r = false !== strpos( $field[2][0], ']' ) && '=>' === $field[3][0];
			$before     = $field[0][1] > 0 ? $text[ $field[0][1] - 1 ] : '';
			$quote      = in_array( $before, array( '"', "'" ), true ) ? $before : '';
			$end        = self::value_end( $text, $start, $name, $is_print_r, $quote );

			if ( $end > $start ) {
				$out .= substr( $text, $done, $start - $done ) . '[redacted]';
				$done = $end;
			}
		}

		return $out . substr( $text, $done );
	}

	/**
	 * Where the value of a field ends. When it is not clear, that is after
	 * too much rather than too little.
	 *
	 * @param string $text       Text.
	 * @param int    $start      Where the value starts.
	 * @param string $name       Name of the field.
	 * @param bool   $is_print_r Whether print_r() wrote the field. Its values have no quotes.
	 * @param string $quote      The quote that comes before the name, or empty.
	 *
	 * @throws \UnexpectedValueException When a pattern fails.
	 *
	 * @return int
	 */
	private static function value_end( string $text, int $start, string $name, bool $is_print_r, string $quote ): int {
		$rest = $start + strcspn( $text, "\x01", $start );

		if ( preg_match( '/\G(?:string\(\d++\)\s*+)?+(["\'])/', $text, $m, 0, $start ) ) {
			$from = $start + strlen( $m[0] );

			for ( $end = strpos( $text, $m[1], $from ); false !== $end; $end = strpos( $text, $m[1], $end + 1 ) ) {
				if ( $end === $from || '\\' !== $text[ $end - 1 ] ) {
					return $end + 1;
				}
			}

			return $rest;
		}

		if ( preg_match( '/\G(?:array(?:\(\d*+\))?+|object\([\w\\\\]++\)|[\w\\\\]++ Object)?+(?:#\d++)?+\s*+(?:\(\d++\)\s*+)?+[\[({]/i', $text, $m, 0, $start ) ) {
			$depth = 1;
			$end   = $start + strlen( $m[0] );

			while ( $depth > 0 ) {
				$end += strcspn( $text, '[](){}', $end );

				if ( ! isset( $text[ $end ] ) ) {
					return $rest;
				}

				$depth += false === strpos( '[({', $text[ $end ] ) ? -1 : 1;
				++$end;
			}

			return $end;
		}

		if ( $is_print_r ) {
			return preg_match( '/\s++(?:\[[^\[\]]*+\]\s*+=>|\))/', $text, $m, PREG_OFFSET_CAPTURE, $start ) ? min( $rest, $m[0][1] ) : $rest;
		}

		$is_header = preg_match( '/authorization\W*+$/i', $name ) || ( preg_match( '/cookie\W*+$/i', $name ) && preg_match( '/\G[^\s=;]++=/', $text, $m, 0, $start ) );

		if ( $is_header ) {
			return $start + strcspn( $text, "\x01" . $quote, $start );
		}

		// A comma or a bracket is part of the value unless it is followed by a space, another mark or another field.
		if ( false === preg_match( '/\G(?:[^\s,;&)\]}\x01]|[,;)\]}](?=[^\s,;&)\]}"\'\x01])(?![\w.-]++["\']?\s*+[=:]))*+/u', $text, $m, 0, $start ) ) {
			throw new \UnexpectedValueException( 'A pattern failed.' );
		}

		return $start + strlen( $m[0] ?? '' );
	}

	/**
	 * Removes the names of the database as whole words.
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	private function without_names( string $text ): string {
		return '' === $this->names ? $text : self::swap( $this->names, '[secret]', $text );
	}

	/**
	 * Removes values that can be recognized without a name: email addresses,
	 * keys, IP addresses and card numbers.
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	private static function without_values( string $text ): string {
		$text = self::swap( '/(?<![\w.%+-])(?:[\w.%+-]|(?<=\w)\'(?=\w))++@(?:[\w-]++\.)+[\w-]{2,}+/u', '[email]', $text );
		$text = self::swap( self::KNOWN_KEYS, '[redacted]', $text );
		$text = self::swap(
			'~(?<![A-Za-z0-9+/_-])[A-Za-z0-9+/_-]{40,}+={0,2}+~',
			static function ( $m ) {
				return self::is_name( $m[0] ) ? $m[0] : '[redacted]';
			},
			$text
		);

		$text = self::swap( '/\b(?:25[0-5]|2[0-4]\d|1?\d?\d)(?:\.(?:25[0-5]|2[0-4]\d|1?\d?\d)){3}\b/', '[ip]', $text );
		$text = self::swap(
			'/(?<![0-9A-Za-z:])[0-9A-Fa-f]{0,4}+(?::[0-9A-Fa-f]{0,4}+){2,9}+(?![0-9A-Za-z])/',
			static function ( $m ) {
				// A colon or a port can follow the address.
				foreach ( array( '', '/:$/D', '/:\d++$/D' ) as $end ) {
					$address = '' === $end ? $m[0] : (string) preg_replace( $end, '', $m[0] );

					if ( preg_match( '/\d/', $address ) && filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
						return '[ip]' . substr( $m[0], strlen( $address ) );
					}
				}

				return $m[0];
			},
			$text
		);

		return self::swap(
			'/(?<!\d)(?:\d{13,19}|\d{4}([ .+-]|%20)\d{4}\1\d{4}\1\d{1,7}|\d{4}([ .+-]|%20)\d{6}\2\d{4,5})(?!\d)/',
			static function ( $m ) {
				return self::is_card( str_replace( array( '%20', ' ', '.', '+', '-' ), '', $m[0] ) ) ? '[number]' : $m[0];
			},
			$text
		);
	}

	/**
	 * Whether a long run of characters is a name made of words, such as
	 * `OrdersTableDataStore` or `wp-content/plugins/acme`, and not a key.
	 *
	 * In a random key the letters, capitals and digits alternate, so its
	 * "words" have two or three characters.
	 *
	 * @param string $run Letters, digits and `+/_-`.
	 *
	 * @return bool
	 */
	private static function is_name( string $run ): bool {
		$words      = (int) preg_match_all( '/[A-Z]?[a-z]++|[A-Z]++|\d++/', $run );
		$numbers    = (int) preg_match_all( '/\d++/', $run );
		$characters = (int) preg_match_all( '/[A-Za-z0-9]/', $run );

		return $characters >= 4 * $words && $numbers <= 3;
	}

	/**
	 * Whether digits pass the check of card numbers (Luhn).
	 *
	 * @param string $digits Digits.
	 *
	 * @return bool
	 */
	private static function is_card( string $digits ): bool {
		$sum = 0;

		foreach ( array_reverse( str_split( $digits ) ) as $position => $digit ) {
			$value = (int) $digit * ( 1 + $position % 2 );
			$sum  += $value > 9 ? $value - 9 : $value;
		}

		return 0 === $sum % 10;
	}
}
