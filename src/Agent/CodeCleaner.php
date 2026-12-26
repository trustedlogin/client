<?php
/**
 * Removes credentials from code.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Takes the values of credentials out of PHP, JavaScript and HTML, and leaves
 * what the code does.
 *
 * It splits the code into texts, comments, names and signs, and goes through
 * them once. So it knows what a text belongs to: the variable it is stored
 * in, the key before it, or the function it is given to. It does not run the
 * code and does not need it to be correct.
 *
 * {@see LogCleaner::code()} does the rest: secrets of the site, folders,
 * addresses, and texts that look like a key wherever they are.
 */
final class CodeCleaner {

	const REDACTED = '[redacted]';

	/**
	 * Functions and classes that are given a credential without naming it.
	 */
	const CREDENTIAL_CALLS = '/^(?:wpdb|pdo|mysqli(?:_(?:real_)?connect)?|mysql_p?connect|ftp_login|ssh2_auth_password|wp_create_user|wp_set_password|wp_signon|(?:wp_)?authenticate|log_?in|sign_?in|imap_open|ldap_bind|hash_hmac|hash_equals|openssl_(?:en|de)crypt|password_(?:hash|verify)|base64_(?:en|de)code|crypt|btoa|atob|wp_hash)$/iD';

	/**
	 * Words in names of functions that look a value up by a name. That name is no secret.
	 */
	const LOOKUPS = '/^(?:get|has|is|option|options|setting|settings|env|getenv|constant|defined|filters|meta|post|input|request|remote|load|read|find|fetch|query|var|isset|empty|config|value|param|field|rgar|rgars|rgpost|rgget|exists|key)$/D';

	/**
	 * First words in names of functions that are given a value, such as `setApiKey`.
	 */
	const SETTERS = '/^(?:set|with|use)$/D';

	/**
	 * Functions whose texts after the name of a credential are something else, such as a function or a text domain.
	 */
	const NAMES_ONLY = '/^(?:wp_error|\w*deprecated\w*|\w*doing_it_wrong|trigger_error|log|assert\w*|on|emit|trigger|dispatch|(?:add|remove|has|do)_(?:filter|action)|add_(?:shortcode|settings_\w+|menu_page|submenu_page|meta_box)|apply_filters|register_\w+|get_\w+|is_\w+|in_array|array_\w+|str_\w+|str\w+|preg_\w+|s?printf|implode|explode|rg\w+|isset|wp_(?:enqueue|register|localize|verify|create)_\w+|check_\w+)$/iD';

	/**
	 * Functions that translate a text for people, or look for elements of a page.
	 */
	const TEXTS_FOR_PEOPLE = '/^(?:_[_enx]{1,2}|_ex|_nx|esc_(?:html|attr)_[_ex]|translate|jquery|queryselector(?:all)?|getelementby\w+)$/iD';

	const KEYWORDS = '/^(?:if|elseif|while|for|foreach|switch|catch|match|use|return|echo|print|and|or|xor|not|list|isset|empty|unset|else|do|in|of|typeof|await|yield|throw|new|clone|instanceof|include|include_once|require|require_once|exit|die)$/iD';

	const ALGORITHM = '/^(?:sha\d+|md5|aes-[\w-]+|ripemd\d+|base64(?:url)?)=?$/iD';

	/**
	 * Cleans code.
	 *
	 * @param string $code     Code.
	 * @param string $language `php`, `js` or `css`. Anything else is HTML.
	 *
	 * @throws \UnexpectedValueException When a pattern fails.
	 *
	 * @return string
	 */
	public static function clean( string $code, string $language ): string {
		if ( 'php' === $language ) {
			$open  = strpos( $code, '<?' );
			$close = strpos( $code, '?>' );

			return false !== $open && ( false === $close || $open < $close ) ? self::page( $code ) : self::code( $code, true );
		}

		if ( 'css' === $language ) {
			// Only comments and texts: `.token:hover` is no name and value.
			return self::swap(
				'~/\*.*?(?:\*/|$)|"(?:[^"\\\\\n]++|\\\\.)*+"?+|\'(?:[^\'\\\\\n]++|\\\\.)*+\'?+~s',
				static function ( $m ) {
					return self::text( $m[0] );
				},
				$code
			);
		}

		// A JavaScript snippet can come with its `<script>`.
		return 'js' !== $language || preg_match( '/^\s*+</', $code ) ? self::page( $code ) : self::code( $code, false );
	}

	/**
	 * Cleans HTML with scripts and PHP in it.
	 *
	 * @param string $text HTML.
	 *
	 * @return string
	 */
	private static function page( string $text ): string {
		$parts = self::split( '~(<\?(?:php\b|=)?.*?(?:\?>|$)|<script\b[^>]*+>.*?(?:</script|$))~is', $text );

		foreach ( $parts as $i => $part ) {
			if ( 0 === strpos( $part, '<?' ) ) {
				$start       = strlen( $part ) - strlen( (string) preg_replace( '/^<\?(?:php\b|=)?/i', '', $part ) );
				$parts[ $i ] = substr( $part, 0, $start ) . self::code( substr( $part, $start ), true );
			} elseif ( preg_match( '~^(<script\b[^>]*+>)(.*?)(</script)?+$~Dis', $part, $m ) ) {
				$script      = false === strpos( $m[2], '<?' ) ? self::code( $m[2], false ) : self::script_with_php( $m[2] );
				$parts[ $i ] = $m[1] . $script . ( $m[3] ?? '' );
			} else {
				$parts[ $i ] = self::text( $part );
			}
		}

		return implode( '', $parts );
	}

	/**
	 * Cleans JavaScript with PHP in it.
	 *
	 * @param string $script Script.
	 *
	 * @return string
	 */
	private static function script_with_php( string $script ): string {
		$php   = array();
		$parts = self::split( '~(<\?.*?(?:\?>|$))~s', $script );

		foreach ( $parts as $i => $part ) {
			if ( 0 === strpos( $part, '<?' ) ) {
				$parts[ $i ] = "\x0e" . count( $php ) . "\x0f";
				$php[]       = self::page( $part );
			}
		}

		return (string) preg_replace_callback(
			'/\x0e(\d++)\x0f/',
			static function ( $m ) use ( $php ) {
				return $php[ (int) $m[1] ];
			},
			self::code( implode( '', $parts ), false )
		);
	}

	/**
	 * Splits a text and keeps what it is split at.
	 *
	 * @param string $pattern Pattern with one group around it.
	 * @param string $text    Text.
	 *
	 * @throws \UnexpectedValueException When the pattern fails.
	 *
	 * @return string[]
	 */
	private static function split( string $pattern, string $text ): array {
		$parts = preg_split( $pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );

		if ( false === $parts ) {
			throw new \UnexpectedValueException( 'A pattern failed.' );
		}

		return $parts;
	}

	/**
	 * Splits code into its parts.
	 *
	 * @param string $code       Code.
	 * @param bool   $is_php     Whether it is PHP, and not JavaScript.
	 * @param bool   $is_comment Whether it is in a comment. There `//` starts no other one.
	 *
	 * @throws \UnexpectedValueException When the pattern fails.
	 *
	 * @return array<int, array{0: string, 1: string}> Kind and text: `space`, `comment`, `text`, `name`, `number`, `page` or `sign`.
	 */
	private static function parts( string $code, bool $is_php, bool $is_comment ): array {
		$comment  = $is_php ? '//[^\n]*?(?=\?>|\n|$)|\#(?!\[)[^\n]*?(?=\?>|\n|$)' : '//[^\n]*+';
		$comment  = $is_comment ? '' : '|(?<comment>' . $comment . '|/\*.*?(?:\*/|$))';
		$language = $is_php
			? '|(?<page>\?>.*?(?:<\?(?:php\b|=)?|$))'
				. '|(?<text><<<[ \t]*+["\']?+(?<end>\w++)["\']?+\n.*?(?:\n[ \t]*+\k<end>\b|$)|\'(?:[^\'\\\\]++|\\\\.)*+\'?+|"(?:[^"\\\\]++|\\\\.)*+"?+|`(?:[^`\\\\]++|\\\\.)*+`?+)'
			: '|(?<text>\'(?:[^\'\\\\\n]++|\\\\.)*+\'?+|"(?:[^"\\\\\n]++|\\\\.)*+"?+)';
		$pattern  = '~\G(?:(?<space>\s++)' . $comment . $language
			. '|(?<number>\d[\w.]*+)'
			. '|(?<name>\$?+[A-Za-z_\x80-\xff][\w\x80-\xff]*+)'
			. '|(?<sign>\?->|===|!==|<=>|\?\?=|\?\?|=>|->|::|==|!=|<>|\.=|\+=|\|\||&&|\.\.\.|.))~s';
		$parts    = array();
		$length   = strlen( $code );
		$before   = '';

		for ( $offset = 0; $offset < $length; $offset += strlen( $found ) ) {
			// A slash where a value is expected starts a regular expression.
			if ( ! $is_php && '/' === $code[ $offset ] && preg_match( '~^(?:|[(,=:\[!&|?{};+*%<>-]|=>|==|===|!=|!==|&&|\|\||\?\?|return|typeof)$~D', $before )
				&& preg_match( '~\G/(?![*/])(?:[^\\\\/\[\n]++|\\\\.|\[(?:[^\]\\\\\n]++|\\\\.)*+\])++/[a-z]*+~', $code, $m, 0, $offset ) ) {
				$found   = $m[0];
				$before  = 'x';
				$parts[] = array( 'pattern', $found );
				continue;
			}

			if ( ! $is_php && '`' === $code[ $offset ] ) {
				$found   = substr( $code, $offset, self::template_end( $code, $offset ) - $offset );
				$before  = $found;
				$parts[] = array( 'text', $found );
				continue;
			}

			if ( ! preg_match( $pattern, $code, $m, 0, $offset ) ) {
				throw new \UnexpectedValueException( 'A pattern failed.' );
			}

			$found = $m[0];

			foreach ( array( 'space', 'comment', 'page', 'text', 'number', 'name', 'sign' ) as $kind ) {
				if ( isset( $m[ $kind ] ) && '' !== $m[ $kind ] ) {
					$parts[] = array( $kind, $found );
					$before  = in_array( $kind, array( 'space', 'comment' ), true ) ? $before : $found;
					break;
				}
			}
		}

		return $parts;
	}

	/**
	 * Where a template of JavaScript ends. It can hold code in `${...}`, and
	 * that code can hold templates.
	 *
	 * @param string $code  Code.
	 * @param int    $start Where it starts.
	 *
	 * @return int
	 */
	private static function template_end( string $code, int $start ): int {
		$length = strlen( $code );
		$inside = array( '`' );

		$i = $start + 1;

		while ( $i < $length ) {
			$is_text = '`' === end( $inside );
			$i      += strcspn( $code, $is_text ? '\\`$' : '\\`{}\'"', $i );
			$char    = $code[ $i ] ?? '';

			if ( '\\' === $char ) {
				++$i;
			} elseif ( '`' === $char && $is_text ) {
				array_pop( $inside );

				if ( ! $inside ) {
					return $i + 1;
				}
			} elseif ( '`' === $char || '{' === $char ) {
				$inside[] = $char;
			} elseif ( '}' === $char ) {
				array_pop( $inside );
			} elseif ( '$' === $char && '{' === ( $code[ $i + 1 ] ?? '' ) ) {
				$inside[] = '{';
				++$i;
			} elseif ( '"' === $char || "'" === $char ) {
				// To the end of the text, or of the line when it is an apostrophe.
				preg_match( '/\G(?:[^' . $char . '\\\\\n]++|\\\\.)*+/s', $code, $text, 0, $i + 1 );
				$i += 1 + strlen( $text[0] ?? '' );
			}

			++$i;
		}

		return $length;
	}

	/**
	 * What is known inside a pair of brackets.
	 *
	 * @param string $kind    The bracket: `(`, `[`, `{`, `index` for `$a[...]`, or empty at the top.
	 * @param string $call    Function that is called.
	 * @param int    $grade   How sure it is that texts in it are values of a credential.
	 * @param int    $returns How sure it is that what a function in it returns is one.
	 *
	 * @return array
	 */
	private static function brackets( string $kind = '', string $call = '', int $grade = 0, int $returns = 0 ): array {
		return array(
			'kind'      => $kind,
			'call'      => $call,
			'always'    => $grade,
			'private'   => $grade,
			'returns'   => $returns,
			'arguments' => 0,
			'choices'   => 0,
			'operand'   => '',
		);
	}

	/**
	 * Cleans PHP or JavaScript.
	 *
	 * @param string $code       Code.
	 * @param bool   $is_php     Whether it is PHP.
	 * @param bool   $is_comment Whether it is in a comment.
	 *
	 * @return string
	 */
	private static function code( string $code, bool $is_php, bool $is_comment = false ): string {
		$parts     = self::parts( $code, $is_php, $is_comment );
		$out       = array_column( $parts, 1 );
		$outer     = array();
		$in        = self::brackets();
		$operand   = '';    // Name of what stands before: a variable, a property, a key or a text.
		$before    = '';    // The part before this one, without spaces and comments.
		$kind      = '';    // Its kind.
		$text_at   = null;  // Where the last text is.
		$compared  = null;  // The left side of a comparison.
		$is_case   = false;
		$returns   = 0;     // Whether the function that starts here returns a credential.
		$last_name = '';

		foreach ( $parts as $i => $part ) {
			list( $type, $text ) = $part;

			if ( 'space' === $type ) {
				// JavaScript can end a statement with its line.
				if ( ! $is_php && in_array( $in['kind'], array( '', '{' ), true ) && false !== strpos( $text, "\n" ) && ( 'sign' !== $kind || in_array( $before, array( ')', ']', '}' ), true ) ) ) {
					$in['private'] = $in['always'];
				}
				continue;
			}

			if ( 'comment' === $type ) {
				$out[ $i ] = self::comment( $text, $is_php );
				continue;
			}

			if ( 'page' === $type ) {
				$start         = '?>';
				$end           = preg_match( '/<\?(?:php\b|=)?$/Di', $text, $m ) ? $m[0] : '';
				$out[ $i ]     = $start . self::page( substr( $text, 2, strlen( $text ) - 2 - strlen( $end ) ) ) . $end;
				$in['private'] = $in['always'];
				$operand       = '';
				$before        = ';';
				$kind          = 'sign';
				continue;
			}

			$next = self::next( $parts, $i );

			if ( 'text' === $type ) {
				$inner     = self::inner( $text );
				$is_name   = 'index' === $in['kind'] || '=>' === $next || ( ':' === $next && ! $in['choices'] );
				$is_looked = 0 === $in['arguments'] && '(' === $in['kind'] && self::is_lookup( $in['call'] );
				$is_index  = 'index' === $in['kind'];
				$grade     = max( $is_looked ? 0 : $in['private'], $compared ? $compared['grade'] : 0 );

				// The next parameter of an address, as in `'&key=' . $key . '&page=1'`.
				if ( $in['private'] && ! $in['always'] && preg_match( '/^[&;,"]/', $inner ) ) {
					$in['private'] = 0;
					$grade         = 0;
				}

				$out[ $i ] = $is_name || self::is_harmless( $grade, $inner ) ? self::text( $text ) : self::REDACTED;

				if ( ! $is_name && self::expects_a_value( $inner ) ) {
					$in['private'] = SecretName::YES;
				}

				if ( preg_match( '/(?:\b(?:Bearer|Basic|Token)|[\w-]+[:=])\s*%(?:\d+\$)?s/i', $inner, $m ) && self::expects_a_value( (string) preg_replace( '/%(?:\d+\$)?s$/', '', $m[0] ) ) ) {
					// As in `sprintf( 'Bearer %s', '...' )`.
					$in['private'] = SecretName::YES;
					$in['always']  = SecretName::YES;
				}

				// In `'...' === $user['pass']` the text in the brackets is a part of the name.
				$compared = $is_index ? $compared : null;
				$operand  = $inner;
				$text_at  = $i;
			} elseif ( 'number' === $type ) {
				$out[ $i ] = $in['private'] && strlen( $text ) > 3 && 'index' !== $in['kind'] ? self::REDACTED : $text;
				$operand   = '';
			} elseif ( 'name' === $type ) {
				if ( 'return' === $text ) {
					$in['private'] = max( $in['always'], $in['returns'] );
				}

				$is_case   = 'case' === $text || $is_case;
				$returns   = 'function' === $last_name && '(' === $next ? SecretName::grade( $text ) : $returns;
				$operand   = $text;
				$last_name = $text;
			} elseif ( 'pattern' === $type ) {
				$operand = '';
			} else {
				// The right side of a comparison is known when something else follows it.
				if ( $compared && ( 'name' === $kind || ']' === $before ) && ! in_array( $text, array( '->', '?->', '::', '[' ), true ) && ( $is_php || '.' !== $text ) ) {
					$inner = null === $compared['text_at'] ? '' : self::inner( $parts[ $compared['text_at'] ][1] );

					if ( null !== $compared['text_at'] && ! self::is_harmless( SecretName::grade( $operand ), $inner ) ) {
						$out[ $compared['text_at'] ] = self::REDACTED;
					}

					$compared = null;
				}

				$grade = SecretName::grade( $operand );

				switch ( $text ) {
					case '(':
						$outer[] = $in;
						$in      = self::call( $in, '$' === $before ? 'jQuery' : $operand, '$' === $before ? 'name' : $kind, 'function' === $last_name || 'fn' === $last_name );
						$operand = '';
						break;

					case '[':
						$is_index                                = in_array( $kind, array( 'name', 'text' ), true ) && ! preg_match( self::KEYWORDS, $before ) || in_array( $before, array( ']', ')' ), true );
						$outer[]                                 = $in;
						$outer[ count( $outer ) - 1 ]['operand'] = $operand;
						$in                                      = $is_index ? self::brackets( 'index', '', 0, $in['returns'] ) : self::brackets( '[', '', $in['private'], $in['returns'] );
						$operand                                 = '';
						break;

					case '{':
						// An object in JavaScript belongs to what is before it. The code of a function does not.
						$is_object = in_array( $before, array( '=', ':', '=>', '(', ',', '?', '[' ), true );
						$outer[]   = $in;
						$in        = self::brackets( '{', '', $is_object ? $in['private'] : 0, max( $returns, $in['private'], $in['returns'] ) );
						$returns   = 0;
						$operand   = '';
						break;

					case ')':
					case ']':
					case '}':
						$was = $in;
						$in  = $outer ? array_pop( $outer ) : self::brackets();
						// `$a['token']` is called by its key, or by its own name.
						$operand = 'index' === $was['kind'] ? ( '' === $operand ? $in['operand'] : $operand ) : '';
						break;

					case ',':
						// A text or a constant names what comes next, a variable does not.
						if ( '(' === $in['kind'] && $grade && ( 'text' === $kind || preg_match( '/^[A-Z][A-Z\d_]*$/D', $before ) ) ) {
							$in['always']  = max( $in['always'], preg_match( self::NAMES_ONLY, $in['call'] ) ? 0 : $grade );
							$in['returns'] = max( $in['returns'], 0 === $in['arguments'] && SecretName::YES === $grade ? $grade : 0 );
						}

						$in['private'] = $in['always'];
						$in['choices'] = 0;
						++$in['arguments'];
						$operand = '';
						break;

					case ';':
						$in['private'] = $in['always'];
						$in['choices'] = 0;
						$is_case       = false;
						$operand       = '';
						break;

					case '=':
					case '.=':
					case '+=':
					case '??=':
						$in['private'] = max( $in['always'], $grade );
						$operand       = '';
						break;

					case '=>':
						$in['private'] = ')' === $before ? max( $in['private'], $in['returns'] ) : self::of_key( $in, $operand );
						$operand       = '';
						break;

					case ':':
						if ( $in['choices'] ) {
							--$in['choices'];
						} elseif ( ! $is_case ) {
							$in['private'] = self::of_key( $in, $operand );
						}

						$is_case = false;
						$operand = '';
						break;

					case '?':
						++$in['choices'];
						$in['private'] = max( $in['private'], ':' === $next && 'text' !== $kind ? $grade : 0 );
						$operand       = '';
						break;

					case '??':
					case '||':
						// In PHP, `$a || 'b'` is true or false.
						$in['private'] = max( $in['private'], 'text' !== $kind && ! ( $is_php && '||' === $text ) ? $grade : 0 );
						$operand       = '';
						break;

					case '===':
					case '!==':
					case '==':
					case '!=':
					case '<>':
						$compared = array(
							'grade'   => 'text' !== $kind ? $grade : 0,
							'text_at' => 'text' === $kind ? $text_at : null,
						);
						$operand  = '';
						break;

					default:
						$operand = '';
				}
			}

			$before = $text;
			$kind   = $type;
		}

		return implode( '', $out );
	}

	/**
	 * How sure it is that the value after a key is a credential. In
	 * `'password' => array( 'icon' => '...' )` the icon is none.
	 *
	 * @param array  $in  What is known inside the brackets.
	 * @param string $key Key.
	 *
	 * @return int
	 */
	private static function of_key( array $in, string $key ): int {
		return '(' !== $in['kind'] && SecretName::is_about( $key ) ? SecretName::NO : max( $in['always'], SecretName::grade( $key ) );
	}

	/**
	 * What is known inside the brackets of a call or a group.
	 *
	 * @param array  $in          What is known outside.
	 * @param string $name        Name before the bracket.
	 * @param string $kind        Kind of the part before it.
	 * @param bool   $is_function Whether a function starts here, and the brackets hold its parameters.
	 *
	 * @return array
	 */
	private static function call( array $in, string $name, string $kind, bool $is_function ): array {
		if ( 'name' !== $kind ) {
			return self::brackets( '[', '', $in['private'], $in['returns'] );
		}

		if ( 'array' === strtolower( $name ) ) {
			return self::brackets( '[', '', $in['private'], $in['returns'] );
		}

		if ( $is_function || preg_match( self::KEYWORDS, $name ) || preg_match( self::TEXTS_FOR_PEOPLE, $name ) ) {
			return self::brackets( '[', '', 0, $in['returns'] );
		}

		$own = preg_match( self::CREDENTIAL_CALLS, $name ) ? SecretName::YES : ( self::is_lookup( $name ) ? 0 : SecretName::grade( $name ) );

		return self::brackets( '(', $name, max( $in['private'], $own ), $in['returns'] );
	}

	/**
	 * The next part that is no space and no comment.
	 *
	 * @param array $parts Parts.
	 * @param int   $i     Where to start.
	 *
	 * @return string
	 */
	private static function next( array $parts, int $i ): string {
		do {
			++$i;
		} while ( isset( $parts[ $i ] ) && in_array( $parts[ $i ][0], array( 'space', 'comment' ), true ) );

		return $parts[ $i ][1] ?? '';
	}

	/**
	 * A text without its quotes.
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	private static function inner( string $text ): string {
		return 0 === strpos( $text, '<<<' ) ? (string) preg_replace( '/^[^\n]*+\n|\n[ \t]*+\w++$/D', '', $text ) : trim( $text, $text[0] );
	}

	/**
	 * Whether a function looks a value up by its name.
	 *
	 * @param string $name Function.
	 *
	 * @return bool
	 */
	private static function is_lookup( string $name ): bool {
		$words = SecretName::words( $name );

		return $words && ! preg_match( self::SETTERS, $words[0] ) && preg_grep( self::LOOKUPS, $words );
	}

	/**
	 * Whether a text is no secret where it is.
	 *
	 * @param int    $grade How sure it is that it belongs to a credential.
	 * @param string $text  Text.
	 *
	 * @return bool
	 */
	private static function is_harmless( int $grade, string $text ): bool {
		return SecretName::shows( $grade, $text ) || preg_match( self::ALGORITHM, $text ) || preg_match( '/^(?:https?:|[\s:\/,.;=&?+|<>{}()\[\]"\'#*_-]|%(?:\d\$)?+[sdf]|\\\\[nrt0])*+$/D', $text );
	}

	/**
	 * Whether a text ends where the value of a credential follows, as in
	 * `'&api_key='`, `'X-Api-Key: '` and `'Bearer '`.
	 *
	 * @param string $text Text.
	 *
	 * @return bool
	 */
	private static function expects_a_value( string $text ): bool {
		$end = substr( $text, -80 );

		return (bool) preg_match( '/\b(?:Bearer|Basic) $/Di', $end )
			|| ( preg_match( '/([?&]?+)([\w-]++)["\']?\s*+[:=]\s*+["\']?(?:(?:Bearer|Basic|Token) )?+$/Di', $end, $m ) && ( '' === $m[1] ? SecretName::YES === SecretName::grade( $m[2] ) : self::is_secret_in_query( $m[2] ) ) );
	}

	/**
	 * Whether a name in the query of an address is one of a credential. There
	 * a `key` alone is one too.
	 *
	 * @param string $name Name.
	 *
	 * @return bool
	 */
	public static function is_secret_in_query( string $name ): bool {
		return SecretName::matches( $name ) || preg_match( '/^(?:key|sig|signature|hmac)$/iD', $name );
	}

	/**
	 * Cleans a comment. It can hold code that was turned off.
	 *
	 * @param string $text   Comment.
	 * @param bool   $is_php Whether it is in PHP.
	 *
	 * @return string
	 */
	private static function comment( string $text, bool $is_php ): string {
		$start = '#' === $text[0] ? 1 : 2;
		$body  = substr( $text, $start );
		$lines = explode( "\n", $body );

		// Line by line, because an apostrophe in a sentence is no start of a text.
		foreach ( $lines as $i => $line ) {
			$mark        = strspn( $line, " \t*/#" );
			$lines[ $i ] = substr( $line, 0, $mark ) . self::text( self::code( substr( $line, $mark ), $is_php, true ) );
		}

		return substr( $text, 0, $start ) . implode( "\n", $lines );
	}

	/**
	 * Cleans a text: a sentence, HTML, a header, JSON or a part of an address.
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	private static function text( string $text ): string {
		// The value of a form field that is named like a credential.
		$text = self::swap(
			'~<(?:input|(textarea)|meta|option|data)\b[^>]*+>(?(1)[^<]*+)~i',
			static function ( $m ) {
				$is_private = false;

				if ( preg_match_all( '~\b(?:name|id|type|property|class|placeholder)\s*+=\s*+\\\\*+["\']?+([\w.\[\]-]++)~i', $m[0], $names ) ) {
					$is_private = (bool) array_filter( $names[1], array( SecretName::class, 'matches' ) );
				}

				if ( ! $is_private ) {
					return $m[0];
				}

				if ( ! empty( $m[1] ) ) {
					$tag = substr( $m[0], 0, strpos( $m[0], '>' ) + 1 );
					// The quote that ends the text in the code is not part of the value.
					preg_match( '~^(.*?)(\\\\*+["\']?\s*+)$~Ds', substr( $m[0], strlen( $tag ) ), $body );

					$is_open = preg_match( '~^\s*+(?:%(?:\d++\$)?+s|\{?\$[\w>\[\]{}-]++)?+\s*+$~D', $body[1] );

					return $tag . ( $is_open ? $body[1] : self::REDACTED ) . $body[2];
				}

				$tag = self::swap( '~(\b(?:value|content)\s*+=\s*+)(\\\\*+)(["\'])(?!\s*+<\?)[^"\'\\\\]*+\2\3~i', '$1$2$3' . self::REDACTED . '$2$3', $m[0] );

				// HTML also takes a value without quotes.
				return self::swap( '~(\b(?:value|content)\s*+=\s*+)(?![\\\\"\'\s{$%<\[])[^\s>"\'\\\\]++~i', '$1' . self::REDACTED, $tag );
			},
			$text
		);

		// A header, to the end of its line. One that only holds a variable or a placeholder stays.
		$text = self::swap(
			'~(?<=^|["\'\n])([ \t]*+([A-Za-z][\w-]{0,60}+):(?!:)[ \t]*+)(?!(?:[A-Za-z]++ ){3})([^"\'\n]++)~',
			static function ( $m ) {
				$is_open = preg_match( '~^(?:(?:Bearer|Basic|Token) *+)?+(?:%(?:\d++\$)?+s|\{?\$[\w>\[\]{}-]++)?+\s*+$~iD', $m[3] );

				return $is_open || SecretName::shows( SecretName::grade( $m[2] ), trim( $m[3] ) ) ? $m[0] : $m[1] . self::REDACTED;
			},
			$text
		);

		// A name, a sign and a value, as addresses, JSON, serialize() and sentences have them. `&` is part of the value unless another name follows.
		return self::swap(
			'~([?&]?+)(?<![\w.\x80-\xff-])([\w.\x80-\xff-]++(?: (?:key|token|secret|password))?+)(\\\\*+["\']?+\]?+\s{0,3}+(?:=>|={1,3}+|;s:\d++:|:(?!:))\s{0,3}+\\\\*+["\']?+)(?!new |(?:[A-Za-z]++ ){3})([^\s"\'&;,<>\\\\(){}$%\[\]|](?:[^\s"\'&;,<>\\\\(){}$%\[\]|]|&(?!(?:amp;|#0*+38;)?+[\w.\[\]%-]++=))*+)(?!\()~i',
			static function ( $m ) {
				$grade = '' !== $m[1] && self::is_secret_in_query( $m[2] ) ? SecretName::YES : SecretName::grade( $m[2] );

				return SecretName::shows( $grade, $m[4] ) || preg_match( '/^(?:Bearer|Basic|Token)$/iD', $m[4] ) ? $m[0] : $m[1] . $m[2] . $m[3] . self::REDACTED;
			},
			$text
		);
	}

	/**
	 * Runs preg_replace() or preg_replace_callback().
	 *
	 * @param string          $pattern Pattern.
	 * @param string|callable $with    Replacement. A string is never called.
	 * @param string          $text    Text.
	 *
	 * @throws \UnexpectedValueException When the pattern fails.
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
}
