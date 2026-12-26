<?php
/**
 * What the cleaner takes out of the code of a site, and what it leaves.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Agent\LogCleaner;
use TrustedLogin\Agent\SecretName;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * @group agent
 */
class TrustedLoginAgentCodeCleaningTest extends AgentTestCase {

	protected $has_tables = false;

	private function cleaner( array $secrets = array( 'S3cret-Value' ) ) {
		return new LogCleaner( '/srv/site/', '/srv/site/wp-content', $secrets, array( 'shop_db' ) );
	}

	/**
	 * The cases in data-agent-code.txt.
	 *
	 * @param bool $is_private Those with something to take out, or those that stay.
	 *
	 * @return array[]
	 */
	private function cases( $is_private ) {
		preg_match_all( $is_private ? '/^(\w+)\n- (.*)\n\+ (.*)$/m' : '/^(\w+)\n  (.*)$/m', file_get_contents( __DIR__ . '/data-agent-code.txt' ), $cases, PREG_SET_ORDER );

		return array_column( array_map( 'array_slice', $cases, array_fill( 0, count( $cases ), 1 ) ), null, 1 );
	}

	public function private_code() {
		return $this->cases( true );
	}

	/**
	 * @dataProvider private_code
	 */
	public function test_takes_keys_out_of_code( $language, $code, $expected ) {
		$cleaned = $this->cleaner()->code( $code, $language );

		$this->assertSame( $expected, $cleaned['code'] );
		$this->assertStringNotContainsString( 'HIDE', $cleaned['code'] );
		$this->assertFalse( $cleaned['is_cut'] );
	}

	public function useful_code() {
		return $this->cases( false );
	}

	/**
	 * @dataProvider useful_code
	 */
	public function test_leaves_what_the_code_does( $language, $code ) {
		$this->assertSame( $code, $this->cleaner()->code( $code, $language )['code'] );
	}

	public function test_a_key_that_is_cut_in_half_is_left_out() {
		$cleaned = $this->cleaner()->code( str_repeat( ' ', LogCleaner::CODE_LIMIT - 8 ) . 'x7Kp9LmQ2vRt5WzNa', 'php' );

		$this->assertSame( array( '', true ), array( trim( $cleaned['code'] ), $cleaned['is_cut'] ), 'A part of a key does not look like one.' );
	}

	public function test_reads_code_over_several_lines() {
		$code = array(
			"\$headers = array( 'X-Api-Key: ' . \$this->key );\nif ( \$total > 100 ) {\n\t\$x = 'done';\n}\nrun( \$x );" => null,
			"// don't\n\$a = 'b';\n/*\n * It's here.\n */\n\$c = 'd';" => null,
			"\$token\n\t= // it's here\n\t'HIDE';"  => "\$token\n\t= // it's here\n\t[redacted];",
			"\$secret = <<<'END'\nHIDE\nHIDE\nEND;\n\$b = 'c';" => "\$secret = [redacted];\n\$b = 'c';",
			"\$a = <<<HTML\n<input name=\"token\" value=\"HIDE\">\nHTML;\n\$b = 'c';" => "\$a = <<<HTML\n<input name=\"token\" value=\"[redacted]\">\nHTML;\n\$b = 'c';",
			"/**\n * @var string \$api_key = 'HIDE'\n * password: HIDE\n */" => "/**\n * @var string \$api_key = [redacted]\n * password: [redacted]\n */",
			"\$token = \"HIDE"                       => '$token = [redacted]',
			"\$k = '-----BEGIN PRIVATE KEY-----\n" . str_repeat( "SElERUhJREU\n", 9 ) . "-----END PRIVATE KEY-----'; \$b = 'c';" => "\$k = '[redacted]'; \$b = 'c';",
			"\$start = '-----BEGIN PRIVATE KEY-----';\nrun( \$start );" => null,
		);

		foreach ( $code as $given => $expected ) {
			$this->assertSame( $expected ?? $given, $this->cleaner()->code( $given, 'php' )['code'] );
		}

		// A line of JavaScript can end without a semicolon.
		$script = "var token = window.t\ngo( 'shown' )";
		$this->assertSame( $script, $this->cleaner()->code( $script, 'js' )['code'] );

		$this->assertSame( "let token = null\nlet a = 'shown'\ntoken = [redacted]\na = 'shown'", $this->cleaner()->code( "let token = null\nlet a = 'shown'\ntoken = 'HIDE'\na = 'shown'", 'js' )['code'], 'A line can end a statement.' );
	}

	public function test_other_private_text_is_taken_out() {
		$code = array(
			"\$x = '<input name=\"api_key\" value=abcd-1234>';" => "\$x = '<input name=\"api_key\" value=[redacted]>';",
			"\$x = '<input value=abcd-1234 name=api_key />';" => "\$x = '<input value=[redacted] name=api_key />';",
			"\$x = '<input name=\"color\" value=blue>';"  => "\$x = '<input name=\"color\" value=blue>';",
			"\$x = '<textarea name=\"api_key\" rows=\"2\">abcd-1234 efgh</textarea><b>x</b>';" => "\$x = '<textarea name=\"api_key\" rows=\"2\">[redacted]</textarea><b>x</b>';",
			"\$x = '<textarea name=\"note\">Hello you</textarea>';" => "\$x = '<textarea name=\"note\">Hello you</textarea>';",
			"\$x = '<textarea name=\"api_key\">' . \$key . '</textarea>';" => "\$x = '<textarea name=\"api_key\">' . \$key . '</textarea>';",
			"\$x = 'x7Kp9LmQ2vRt5WzNa';"                => "\$x = '[redacted]';",
			"\$x = '3f2504e0-4f89-11d3-9a0c-0305e82c3301';" => "\$x = '[redacted]';",
			"\$x = 'AIza" . "SyA1234567890abcdefghijklmnopqrstuv';" => "\$x = '[redacted]';",
			"\$x = '6LeIx" . "AcTAAAAAGG-q7RkX2mWv9TzLp4H';" => "\$x = '[redacted]';",
			"\$x = 'A1B2-C3D4-E5F6-G7H8';"               => "\$x = '[redacted]';",
			"\$x = '9F3A-77BC-D41E-88AF';"               => "\$x = '[redacted]';",
			"\$x = 'aB3d Ef6h iJ9k Lm2n oP5q Rs8t';"     => "\$x = '[redacted]';",
			"mail( 'jane@customer.example' );"          => "mail( '[email]' );",
			"include '/srv/janedoe/private/x.php';"    => "include '[path]/private/x.php';",
			"include '/srv/site/wp-content/x.php';"     => "include './wp-content/x.php';",
			"\$a = 'S3cret-Value'; use_db( 'shop_db' );" => "\$a = '[secret]'; use_db( '[secret]' );",
			"\$a = 'https://api.example.com/x7Kp9LmQ2vRt5WzNa/send';" => "\$a = 'https://api.example.com/[redacted]/send';",
			"\$a = 'https://a.example/x/webhook/abc';"  => "\$a = 'https://a.example/x/webhook/[redacted]';",
			"\$a = 'https://a.example/x?name=a-long-value-1&page=2';" => "\$a = 'https://a.example/x?name=[...]&page=2';",
		);

		foreach ( $code as $given => $expected ) {
			$this->assertSame( $expected, $this->cleaner()->code( $given, 'php' )['code'] );
		}
	}

	public function names() {
		$names = array(
			SecretName::YES   => 'api_key apiKey apiKeyLive ACME_API_KEY X-Api-Key x-functions-key subscription_key consumerKeyId password userPassword user_pass smtp_pass smtppass pw pwd CURLOPT_USERPWD client_secret accessToken Authorization auth auth_token license_key license dsn connection_string Cookie AUTH_SALT private_key site_key credentials recaptcha-secret-key passphrase aws_access_key_id accesstoken authtoken refreshtoken apitoken licensekey privatekey accesskey authkey pswd psw passw pw2 password2 jwt oauth passwort db_kennwort contrasena contraseña mot_de_passe mdp senha wachtwoord hasło geheim tok privkey priv_key sitekey',
			SecretName::MAYBE => 'lock_key unit_key webhook webhook_url slack_webhook license_saved signature sig sessionid session_id setKey clave chave schluessel schlüssel sleutel',
			SecretName::NO    => 'key keys meta_key sort_key metaKey cache_key field_key author authors keywords passing_score passed bypass compass license_status password_strength token_type cookie_notice monkey passport passenger invalid_token has_password token_url authority description title status TokenException tokenizer turkey hotkey keyboard accessory passe_partout oauth_version session_length',
		);
		$out   = array();

		foreach ( $names as $grade => $list ) {
			foreach ( explode( ' ', $list ) as $name ) {
				$out[ $name ] = array( $name, $grade );
			}
		}

		return $out;
	}

	/**
	 * @dataProvider names
	 */
	public function test_knows_the_names_of_credentials( $name, $grade ) {
		$this->assertSame( $grade, SecretName::grade( $name ) );
	}

	public function test_a_name_that_can_be_one_hides_only_what_is_not_words() {
		$this->assertSame( "\$lock_key = 'my_lock'; \$lock_key = [redacted]; \$webhook = [redacted];", $this->cleaner()->code( "\$lock_key = 'my_lock'; \$lock_key = 'a1b2'; \$webhook = 'https://a.example/in';", 'php' )['code'] );
		$this->assertSame( SecretName::NO, SecretName::grade( 'Enter the password of your account' ), 'A sentence is no name.' );
	}

	public function test_a_database_password_that_is_a_word_does_not_hide_a_name() {
		$this->assertSame( "\$[secret] = [redacted]; \$db_[secret]_old = [redacted];", $this->cleaner( array( 'password' ) )->code( "\$password = 'HIDE'; \$db_password_old = 'HIDE';", 'php' )['code'] );
	}

	public function test_long_code_is_cut_and_a_key_there_is_still_known() {
		$code    = str_repeat( "echo 1;\n", (int) ( LogCleaner::CODE_LIMIT / 8 ) - 2 ) . "\$token =\n'" . str_repeat( 'HIDE ', 20 );
		$cleaned = $this->cleaner()->code( $code, 'php' );

		$this->assertTrue( $cleaned['is_cut'] );
		$this->assertStringEndsWith( "echo 1;\n\$token =\n[redacted]", $cleaned['code'] );
		$this->assertStringNotContainsString( 'HIDE', $cleaned['code'] );
	}

	public function test_a_very_long_value_is_cut_before_it_is_looked_at() {
		$started = microtime( true );
		$cleaned = $this->cleaner()->field( str_repeat( "SELECT a FROM b WHERE c = 'x' ", 140000 ) );

		$this->assertNotNull( $cleaned );
		$this->assertLessThan( 1, microtime( true ) - $started );
	}

	public function test_a_long_value_does_not_show_the_start_of_what_was_cut() {
		$this->assertStringNotContainsString( 'HIDE', $this->cleaner()->field( "Duplicate entry 'a' or '" . str_repeat( ' HIDE', LogCleaner::TEXT_LIMIT ) . "'" ) );
	}

	public function test_text_with_a_broken_character_is_not_lost() {
		$this->assertStringContainsString( "';\n\$b = 'c';", $this->cleaner()->code( "\$a = 'Caf\xe9';\n\$b = 'c';", 'php' )['code'] );
		$this->assertStringEndsWith( ' and more', $this->cleaner()->field( "Caf\xe9 and more" ) );
	}

	public function test_code_that_a_pattern_fails_on_is_left_out() {
		// Taking away half of a character breaks the text, and patterns fail on broken text.
		$this->assertNull( $this->cleaner( array( "\xA9" ) )->code( "\$token = 'é';", 'php' ) );
		$this->assertNull( $this->cleaner( array( "\xA9" ) )->field( 'é' ) );
	}

	public function slow_code() {
		$code = array();

		foreach ( array( "\$token = '", '$token = "\\"', "\$token = <<<A\nx\n", 'token=', "'a' === ", "'", '$tokens=[', 'aB3', '/home/a', "'a' . ", 'https://hook/', 'https://a(b) ', 'token ', 'x', '\\', '(', 'https://', '`${', '`${`', '`', "`\${'", '/[', 'a=/', '<script>', '<?', '?>', '<input name=', 'Authorization: ', '"a":"b",', '-----BEGIN PRIVATE KEY-----', '//a', '#a', '/*a', "//' ", 'aB3-', 'aB3d ' ) as $part ) {
			// Below the limit. Above it, one long word is left out whole.
			$code[ $part ] = array( str_repeat( $part, (int) ( ( LogCleaner::CODE_LIMIT - 9 ) / strlen( $part ) ) ) );
		}

		return $code;
	}

	/**
	 * @dataProvider slow_code
	 */
	public function test_is_fast_with_any_code( $code ) {
		$started = microtime( true );

		foreach ( array( 'php', 'js', 'html' ) as $language ) {
			$this->assertNotNull( $this->cleaner()->code( '$token = ' . $code, $language ) );
		}

		$this->cleaner()->field( $code );

		$this->assertLessThan( 2, microtime( true ) - $started );
	}
}
