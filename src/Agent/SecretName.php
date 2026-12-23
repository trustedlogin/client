<?php
/**
 * Names of credentials.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Says whether a setting, a variable, a constant or a header is named like a
 * credential. Reads the name word by word: `acme_api_key`, `apiKeyLive` and
 * `X-Api-Key` are, `meta_key`, `author`, `bypass` and `license_status` are not.
 */
final class SecretName {

	/**
	 * No credential.
	 */
	const NO = 0;

	/**
	 * Can be one, such as `lock_key` or `webhook`. A value that is only words is shown.
	 */
	const MAYBE = 1;

	/**
	 * Is one, such as `api_key` or `password`.
	 */
	const YES = 2;

	/**
	 * Words that make a name one of a credential. Code and settings are not
	 * always in English, so the words for a password in other languages are here too.
	 */
	const WORDS = '/^(?:pass(?:es|phrases?|codes?)?|pw|psw|creds|credentials?|salts?|bearer|authori[sz]ation|o?auth|jwt|dsn|sid|cookies?'
		. '|\w*(?:passw|passphrase|secret|pwd|pswd)\w*|(?!by|com|sur|tres)\w{2,}pass|toks?|\w*tokens?'
		. '|\w*(?:api|access|priv|private|licen[cs]e|auth|site|pass|encryption|client|consumer)keys?'
		. '|\w*kennwort\w*|geheim(?:nis)?|passe|motdepasse|mdp|contrasenas?|senhas?|wachtwoord(?:en)?|haslo|heslo|passord|losenord|adgangskode|salasana|jelszo|sifre)$/D';

	/**
	 * Words that can make a name one of a credential.
	 */
	const MAYBE_WORDS = '/^(?:licen[cs]es?|webhooks?|sig|signatures?|sessionid|clave|chave|chiave|cle|schlu?essel|schlussel|sleutel|klucz)$/D';

	/**
	 * Words before `key` that say it opens something.
	 */
	const OPENING_KEYS = '/^(?:api|access|priv|private|secret|client|consumer|customer|app|application|auth|account|site|service|admin|licen[cs]e|encrypt(?:ion|ed)?|decryption|sign(?:ing|ature)?|shared|master|security|crypt|subscription|functions|stripe|recaptcha|captcha|aws)$/D';

	/**
	 * Words before `key` that say it opens nothing. A key alone is most often
	 * the name of a field, as in `array( 'key' => 'status' )`.
	 */
	const PLAIN_KEYS = '/^(?:meta|sort|cache|array|field|form|entry|order|group|current|last|first|next|prev|previous|transient|option|row|col|foreign|primary|unique|index|item|post|user|term|parent|child|map|hash|lookup|query|filter|step|tab|page|section|template|type|label|value|data|object|settings?|tax|taxonomy|compare|search|the|this|my|new|old|each|any|no|with|by|is|has|on|and|or|of|to|a|an|hot|short|arrow|enter|escape|down|up|press|input|output|string|name|numeric|session|storage|attribute|attr|param|arg|args|property|prop|route|action|hook|event|view|widget|block|menu|nav|list|table|db|sql|message|msg|text|translation|locale|lang|language|feed|condition|rule|choice|column|date|time|day|month|year|sorted|allowed|valid|required|missing|all|extra|known|used|empty|selected|default)$/D';

	/**
	 * Last words that say the value is about a credential and is not one.
	 */
	const ABOUT = '/^(?:status|state|types?|labels?|title|length|strength|meter|expires|expiry|expiration|expired|count|limit|enabled|disabled|required|active|valid|placeholder|description|desc|message|messages|error|errors|exception|exceptions|position|columns?|width|height|size|class|page|exists|format|mode|provider|methods?|fields?|template|icon|help|tip|tooltip|callback|capability|priority|section|group|name|names|text|button|html|css|style|color|screen|menu|slug|domain|version|visible|editable|public|requirements?|settings?|options?|policy|rules?|order|url|uri|link|links|endpoint)$/D';

	/**
	 * First words that say the same.
	 */
	const ABOUT_FIRST = '/^(?:invalid|missing|expired|unexpected|wrong|show|hide|has|is|forgot|lost|no)$/D';

	/**
	 * Answers by name.
	 *
	 * @var array<string, int>
	 */
	private static $known = array();

	/**
	 * Answers of {@see self::has_word()} by name.
	 *
	 * @var array<string, bool>
	 */
	private static $has_word = array();

	/**
	 * Whether a name is, or can be, one of a credential.
	 *
	 * @param string $name Name.
	 *
	 * @return bool
	 */
	public static function matches( string $name ): bool {
		return self::NO !== self::grade( $name );
	}

	/**
	 * How sure it is that a name is one of a credential.
	 *
	 * @param string $name Name.
	 *
	 * @return int `NO`, `MAYBE` or `YES`.
	 */
	public static function grade( string $name ): int {
		// A sentence is no name.
		if ( '' === $name || strlen( $name ) > 200 || substr_count( $name, ' ' ) > 2 ) {
			return self::NO;
		}

		if ( ! isset( self::$known[ $name ] ) ) {
			// Code can hold any number of names.
			self::$known          = count( self::$known ) > 5000 ? array() : self::$known;
			self::$known[ $name ] = self::look_at( self::words( $name ) );
		}

		return self::$known[ $name ];
	}

	/**
	 * Whether any word of a name is one of a credential, also where the name
	 * as a whole is not, as in `pw_hint`.
	 *
	 * @param string $name Name.
	 *
	 * @return bool
	 */
	public static function has_word( string $name ): bool {
		$name = substr( $name, 0, 200 );

		if ( ! isset( self::$has_word[ $name ] ) ) {
			// The same few names come back in a log.
			self::$has_word          = count( self::$has_word ) > 5000 ? array() : self::$has_word;
			self::$has_word[ $name ] = (bool) preg_grep( self::WORDS, self::words( $name ) );
		}

		return self::$has_word[ $name ];
	}

	/**
	 * Whether a value may be shown.
	 *
	 * @param int    $grade How sure it is that its name is one of a credential.
	 * @param string $value Value.
	 *
	 * @return bool
	 */
	public static function shows( int $grade, string $value ): bool {
		return self::NO === $grade
			|| preg_match( LogCleaner::STATE, $value )
			|| ( self::MAYBE === $grade && preg_match( '/^(?!https?:)[A-Za-z]*+(?:[\s_.,:\/\\\\#%()-]++[A-Za-z]*+)*+$/D', $value ) );
	}

	/**
	 * Whether a name says that its value is about a credential, such as `status`.
	 *
	 * @param string $name Name.
	 *
	 * @return bool
	 */
	public static function is_about( string $name ): bool {
		$words = self::words( $name );

		return $words && preg_match( self::ABOUT, end( $words ) );
	}

	/**
	 * The words of a name, in small letters and without accents.
	 *
	 * @param string $name Name such as `X-Api-Key`, `apiKeyLive` or `ACME_API_KEY`.
	 *
	 * @return string[]
	 */
	public static function words( string $name ): array {
		preg_match_all( '/[A-Z]+(?![a-z])|[A-Z]?[a-z]+|\d+/', remove_accents( $name ), $m );

		return array_map( 'strtolower', $m[0] );
	}

	/**
	 * Looks at the words.
	 *
	 * @param string[] $words Words.
	 *
	 * @return int
	 */
	private static function look_at( array $words ): int {
		// `password_2` is a password.
		while ( isset( $words[1] ) && ctype_digit( end( $words ) ) ) {
			array_pop( $words );
		}

		$last = end( $words );

		if ( ! $words || ( count( $words ) > 1 && ( preg_match( self::ABOUT_FIRST, $words[0] ) || preg_match( self::ABOUT, $last ) ) && ! ( preg_match( '/^(?:url|uri|link|endpoint)$/D', $last ) && preg_grep( '/^webhooks?$/D', $words ) ) ) ) {
			return self::NO;
		}

		$grade = self::NO;

		foreach ( $words as $i => $word ) {
			$before = $i > 0 ? $words[ $i - 1 ] : '';

			// `cookie_notice` and `oauth_scope` are not one, `Cookie: ...` is.
			if ( preg_match( self::WORDS, $word ) && ( count( $words ) < 2 || ! preg_match( '/^(?:cookies?|pw|sid|passe?|oauth|jwt)$/D', $word ) || $last === $word ) ) {
				return self::YES;
			}

			if ( preg_match( self::MAYBE_WORDS, $word ) ) {
				// `$license` is the key itself, `license_saved` can be anything.
				$grade = $last === $word && 0 === strpos( $word, 'licen' ) ? self::YES : self::MAYBE;
			}

			if ( 'string' === $word && 'connection' === $before ) {
				return self::YES;
			}

			if ( 'id' === $word && 'session' === $before ) {
				$grade = self::MAYBE;
			}

			if ( in_array( $word, array( 'key', 'keys' ), true ) && '' !== $before && ! ctype_digit( $before ) ) {
				if ( preg_match( self::OPENING_KEYS, $before ) ) {
					return self::YES;
				}

				$grade = preg_match( self::PLAIN_KEYS, $before ) ? $grade : self::MAYBE;
			}
		}

		return $grade;
	}
}
