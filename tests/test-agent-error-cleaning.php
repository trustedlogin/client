<?php
/**
 * What tl-php-errors removes from log lines, and what it leaves in them.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Agent\ErrorLog;
use TrustedLogin\Agent\LogCleaner;

/**
 * Writes lines as real sites log them and reads them back.
 *
 * @group agent
 */
class TrustedLoginAgentErrorCleaningTest extends WP_UnitTestCase {

	const ROOT = '/home/example/public_html/';

	/**
	 * The site's own log, `debug.log` in its content folder.
	 *
	 * @var string
	 */
	private $log;

	public function setUp(): void {
		parent::setUp();

		$folder = realpath( sys_get_temp_dir() ) . '/tl-agent-' . bin2hex( random_bytes( 8 ) );
		mkdir( $folder );
		$this->log = $folder . '/debug.log';
	}

	public function tearDown(): void {
		if ( file_exists( $this->log ) ) {
			unlink( $this->log );
		}

		rmdir( dirname( $this->log ) );

		parent::tearDown();
	}

	/**
	 * Writes a log and reads it.
	 *
	 * @param string $text    The log. `{time}` becomes the time of a line.
	 * @param array  $changes Changes to the site's settings.
	 * @param float  $seconds Time to clean them in.
	 *
	 * @return array
	 */
	private function read( $text, array $changes = array(), $seconds = ErrorLog::TIME_LIMIT ) {
		$now = time();

		file_put_contents( $this->log, str_replace( '{time}', '[' . gmdate( 'd-M-Y H:i:s', $now - 30 ) . ' UTC]', $text ) . "\n" );

		$log = new ErrorLog(
			array_merge(
				array(
					'wp_debug_log'   => true,
					'ini_cfg'        => false,
					'ini_runtime'    => $this->log,
					'secrets'        => array(),
					'names'          => array(),
					'abspath'        => self::ROOT,
					'content_dir'    => dirname( $this->log ),
					'forbidden_dirs' => array(),
					'wp_config'      => self::ROOT . 'wp-config.php',
				),
				$changes
			)
		);

		return $log->read( array( 'max_entries' => 100 ), $now, $seconds );
	}

	/**
	 * The only message of a log.
	 *
	 * @param string $text    The log.
	 * @param array  $changes Changes to the site's settings.
	 *
	 * @return string
	 */
	private function message( $text, array $changes = array() ) {
		$read = $this->read( $text, $changes );

		$this->assertCount( 1, $read['entries'], 'The error is returned.' );

		return $read['entries'][0]['message'];
	}

	/**
	 * Lines that hold something private.
	 *
	 * @return array[] The line, what has to be left in it and what has to be gone.
	 */
	public function private_lines() {
		$in  = ' in ' . self::ROOT . 'wp-content/plugins/acme/acme.php on line 7';
		$at  = './wp-content/plugins/acme/acme.php on line 7';
		$sql = 'You have an error in your SQL syntax; check the manual that corresponds to your MySQL server version for the right syntax to use near ';

		$lines = array(
			'names in other languages'        => array( "PHP Warning:  SMTP failed: kennwort=Sommer-24x, Contraseña: Verano-24x; pw2=Winter-24x{$in}", array( 'SMTP failed: kennwort=[redacted]', $at ), array( 'Sommer', 'Verano', 'Winter' ) ),
			// What MySQL repeats of a query.
			'SQL syntax error'                => array( "WordPress database error {$sql}'Brien', '12 Elm St, Boston', '555-123-4567')' at line 1 for query INSERT INTO t VALUES ('O'Brien', '12 Elm St, Boston') made by acme_save_order", array( 'error in your SQL syntax', 'near [value] at line 1', 'made by acme_save_order' ), array( 'Brien', 'Elm', 'Boston', '555', 'INSERT' ) ),
			'SQL error in a longer query'     => array( "WordPress database error {$sql}'Brien', '12 Elm St'\n  AND city = 'Boston'' at line 3 for query SELECT *\n FROM t WHERE name = 'O'Brien'\n AND x = 1 made by require('wp-blog-header.php'), do_action('init'), Acme\\Orders->save", array( 'near [value]', "made by require('wp-blog-header.php'), do_action('init'), Acme\\Orders->save" ), array( 'Brien', 'Elm', 'Boston', 'SELECT' ) ),
			'SQL error cut by a new line'     => array( "WordPress database error {$sql}'Brien', '12 Elm\nStreet'' at line 1 for query X", array( 'near [value]' ), array( 'Brien', 'Elm', 'Street' ) ),
			'one word that looks like a caller' => array( "WordPress database error Duplicate entry 'a' for key 'b' for query INSERT INTO t VALUES (1, 'A cake made by Jane\nof Boston') made by acme_save", array( 'Duplicate entry', 'made by acme_save' ), array( 'Jane', 'Boston' ) ),
			'words that look like callers'    => array( "WordPress database error Duplicate entry 'a' for key 'b' for query INSERT INTO t VALUES (1,\n'A cake made by Jane Smith, 12 Elm St')", array( 'Duplicate entry' ), array( 'Jane', 'Elm' ) ),
			'duplicate key'                   => array( "WordPress database error Duplicate entry 'Jane O'Brien-1980-01-02' for key 'wp_leads.name_born' for query INSERT INTO wp_leads VALUES (1) made by a", array( "Duplicate entry [value] for key 'wp_leads.name_born'", 'made by a' ), array( 'Jane', 'Brien', '1980', 'INSERT' ) ),
			'duplicate key in German'         => array( "WordPress database error Doppelter Eintrag 'Jane Smith' für Schlüssel 'x' for query INSERT made by a", array( 'Doppelter Eintrag [value]', 'made by a' ), array( 'Jane', 'Smith' ) ),
			'wrong value for a column'        => array( "WordPress database error Incorrect integer value: 'Jane Smith' for column 'age' at row 1 for query INSERT made by a", array( "Incorrect integer value: [value] for column 'age' at row 1" ), array( 'Jane', 'Smith' ) ),
			'value without quotes'            => array( "WordPress database error Unknown column 'jane' in 'where clause' for query SELECT made by a", array( "Unknown column [value] in 'where clause'" ), array( 'jane' ) ),
			'missing table'                   => array( "WordPress database error Table 'shop.wp_leads' doesn't exist for query SELECT * FROM wp_leads WHERE mail = 'jane' made by require_once('/plugins/acme/includes/class-loader.php'), Acme->load", array( "Table 'shop.wp_leads' doesn't exist", 'plugins/acme/includes/class-loader.php', 'Acme->load' ), array( 'SELECT', 'jane' ) ),
			'SQL error in an exception'       => array( "PHP Fatal error:  Uncaught mysqli_sql_exception: {$sql}'Brien', '12 Elm St')' at line 1" . str_replace( ' on line ', ':', $in ), array( 'mysqli_sql_exception', 'near [value] at line 1', './wp-content/plugins/acme/acme.php:7' ), array( 'Brien', 'Elm' ) ),
			'duplicate key in an exception'   => array( "PHP Fatal error:  Uncaught PDOException: SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'jane.smith' for key 'login' (SQL: insert into users values (Jane)){$in}", array( 'SQLSTATE[23000]', "[value] for key 'login'", $at ), array( 'jane', 'Jane', 'insert' ) ),
			'SQL in a warning'                => array( "PHP Warning:  Query failed: INSERT INTO wp_orders (name,street) VALUES ('Jane Smith','12 Elm Street'){$in}", array( 'Query failed: [query]', $at ), array( 'Jane', 'Elm', 'wp_orders' ) ),
			'SQL after a database message'    => array( "PHP Notice:  Unknown column 'jane' in 'where clause' for query SELECT * FROM wp_users WHERE phone=555-0100{$in}", array( "Unknown column [value] in 'where clause'", $at ), array( 'jane', '555', 'wp_users' ) ),
			'SQL in brackets'                 => array( "PHP Warning:  Table 'acme_db.wp_x' doesn't exist (query: UPDATE wp_x SET name='Jane Smith' WHERE id=4){$in}", array( "Table 'acme_db.wp_x' doesn't exist (query: [query]", $at ), array( 'Jane' ) ),
			'SQL in an exception'             => array( "PHP Fatal error:  Uncaught StorageException: Deadlock found; SELECT * FROM wp_x WHERE n=Jane" . str_replace( ' on line ', ':', $in ), array( 'StorageException: Deadlock found; [query]' ), array( 'Jane' ) ),
			'SQL before its error'            => array( "PHP Fatal error:  Uncaught DBALException: An exception occurred while executing 'DELETE FROM x WHERE n = ?' with params [\"Jane Smith\"]: SQLSTATE[22001]: String data in " . self::ROOT . 'wp-content/a.php:5', array( 'while executing', '[query]', './wp-content/a.php:5' ), array( 'Jane', 'Smith' ) ),
			'SQL before its error on another line' => array( "PHP Fatal error:  Uncaught DBALException: An exception occurred while executing 'INSERT INTO wp_x (city) VALUES (?)' with params [\"Jane\", \"Elm Street 12\"]:\n\nSQLSTATE[22001]: Data too long for column 'city' in " . self::ROOT . "wp-content/a.php:5\nStack trace:\n#0 {main}", array( '[query]', './wp-content/a.php:5' ), array( 'Jane', 'Elm' ) ),
			'SQL in small letters'            => array( "PHP Warning:  Slow: select name from users where name = Jane and insert into x (a) values (Smith) and update x set a=Elm{$in}", array( 'Slow: [query]', $at ), array( 'Jane', 'Smith', 'Elm' ) ),
			'search words'                    => array( "PHP Warning:  Nothing found for query Jane Smith{$in}", array( 'Nothing found', $at ), array( 'Jane', 'Smith' ) ),
			'wrong value in a warning'        => array( "PHP Warning:  Truncated incorrect DOUBLE value: 'Jane Smith'{$in}", array( 'incorrect DOUBLE value: [value]', $at ), array( 'Jane' ) ),

			// Passwords and keys with their name.
			'var_export'                      => array( "PHP Warning:  array ( 'password' => 'hunter2 horse', 'api_key' => 'abc123def', 'size' => 5, ){$in}", array( "'size' => 5", $at ), array( 'hunter2', 'horse', 'abc123def' ) ),
			'var_export with quotes'          => array( "PHP Warning:  array ( 'password' => 'hun\\'ter2 horse', 'size' => 5 ){$in}", array( "'size' => 5", $at ), array( 'hun', 'ter2', 'horse' ) ),
			'print_r'                         => array( "PHP Warning:  Array ( [password] => hunter2 horse [token] => abc123def [size] => 5 ){$in}", array( '[size] => 5', $at ), array( 'hunter2', 'horse', 'abc123def' ) ),
			'print_r of a list'               => array( "PHP Warning:  Array ( [api_keys] => Array ( [0] => abc123 [1] => def456 ) [size] => 5 ){$in}", array( '[size] => 5', $at ), array( 'abc123', 'def456' ) ),
			'var_dump'                        => array( "PHP Warning:  array(2) { [\"password\"]=> string(13) \"hunter2 horse\" [\"size\"]=> int(5) }{$in}", array( '["size"]=> int(5)', $at ), array( 'hunter2', 'horse' ) ),
			'serialized'                      => array( "PHP Warning:  a:2:{s:8:\"password\";s:13:\"hunter2 horse\";s:4:\"size\";i:5;}{$in}", array( 's:4:"size";i:5', $at ), array( 'hunter2', 'horse' ) ),
			'JSON'                            => array( "PHP Warning:  {\"password\":\"hun\\\"ter2 horse\",\"tokens\":[\"abc123\",\"def456\"],\"size\":5}{$in}", array( '"size":5', $at ), array( 'hun', 'ter2', 'horse', 'abc123', 'def456' ) ),
			'escaped JSON'                    => array( "PHP Warning:  \"{\\\"password\\\":\\\"hun\\\\\\\"ter2 horse\\\",\\\"size\\\":5}\"{$in}", array( '"size":5', $at ), array( 'hun', 'ter2', 'horse' ) ),
			'escaped JSON with a slash'       => array( "PHP Warning:  {\\\"secret\\\":\\\"\\/hun\\/ter2\\\",\\\"size\\\":5}{$in}", array( '"size":5', $at ), array( 'hun', 'ter2' ) ),
			'var_export in JSON'              => array( "PHP Warning:  \"array ( 'password' => 'hun\\\\'ter2 horse', 'size' => 5 )\"{$in}", array( "'size' => 5", $at ), array( 'hun', 'ter2', 'horse' ) ),
			'JSON with a slash and a quote'   => array( "PHP Warning:  {\"password\":\"(/hun\\\"ter2 horse\",\"size\":5}{$in}", array( '"size":5', $at ), array( 'hun', 'ter2', 'horse' ) ),
			'JSON with a question mark'       => array( "PHP Warning:  {\\\"password\\\":\\\"a?hun=\\\\\\\"ter2 horse\\\",\\\"size\\\":5}{$in}", array( '"size":5', $at ), array( 'hun', 'ter2', 'horse' ) ),
			'JSON with number escapes'        => array( "PHP Warning:  {\\u0022password\\u0022:\\u0022hunter2 horse\\u0022}{$in}", array( $at ), array( 'hunter2', 'horse' ) ),
			'URL-encoded'                     => array( "PHP Warning:  password%3Dhunter2%20horse%26email%3Djane%40example.com%26size%3D5{$in}", array( 'size=5', '[email]', $at ), array( 'hunter2', 'horse', 'jane' ) ),
			'URL-encoded twice'               => array( "PHP Warning:  password%253Dhun%252526ter2%2526size%253D5{$in}", array( 'size=5', $at ), array( 'hun', 'ter2' ) ),
			'URL-encoded JSON'                => array( "PHP Warning:  %7B%22password%22%3A%22hunter2%20horse%22%2C%22size%22%3A5%7D{$in}", array( '"size":5', $at ), array( 'hunter2', 'horse' ) ),
			'form body'                       => array( "PHP Warning:  user=5&pwd=hun%26ter2,horse&size=5{$in}", array( 'size=5', $at ), array( 'hun', 'ter2', 'horse' ) ),
			'form body with a group'          => array( "PHP Warning:  acme_settings[secret_key][live]=hunter2&mode=1{$in}", array( 'mode=1', $at ), array( 'hunter2' ) ),
			'password with an ampersand'      => array( "PHP Warning:  password=Tr0ub4dor&3 for user, pass: hunter2&x& next{$in}", array( 'for user', 'next', $at ), array( 'Tr0ub4dor', '&3', 'hunter2', '&x' ) ),
			'form body with a list'           => array( "PHP Warning:  password[]=hunter2&size=5{$in}", array( 'size=5', $at ), array( 'hunter2' ) ),
			'end of a form body'              => array( "PHP Warning:  [acme][password][0]=hunter2&size=5{$in}", array( 'size=5', $at ), array( 'hunter2' ) ),
			'encoded form body with a group'  => array( "PHP Warning:  user%5Bpassword%5D%5B0%5D=hun%26ter2&user%5bpwd%5d=horse%26x9&size=5{$in}", array( 'size=5', $at ), array( 'hun', 'ter2', 'horse', 'x9' ) ),
			'field in brackets'               => array( "PHP Warning:  options[password=hunter2] and more[size=5]{$in}", array( 'size=5', $at ), array( 'hunter2' ) ),
			'PHP array'                       => array( "PHP Warning:  \$_POST['password']['new'] = 'hunter2 horse', \$size = 5{$in}", array( 'size = 5', $at ), array( 'hunter2', 'horse' ) ),
			'login header in a group'         => array( "PHP Warning:  headers[Authorization]: Digest jane, hunter2{$in}", array( $at ), array( 'jane', 'hunter2' ) ),
			'HTML-encoded JSON'               => array( "PHP Warning:  {&quot;password&quot;:&quot;hunter2 horse&quot;,&quot;size&quot;:5}{$in}", array( '"size":5', $at ), array( 'hunter2', 'horse' ) ),
			'XML'                             => array( "PHP Warning:  <ns:Password Type=\"x\">hunter2 horse</ns:Password><Size>5</Size>{$in}", array( '<Size>5</Size>', $at ), array( 'hunter2', 'horse' ) ),
			'XML in HTML'                     => array( "PHP Warning:  &lt;Password&gt;hunter2 horse&lt;/Password&gt;&lt;Size&gt;5{$in}", array( '<Size>5', $at ), array( 'hunter2', 'horse' ) ),
			'XML that is cut'                 => array( "PHP Warning:  <Token id=\"horse\">hunter2{$in}", array( $at ), array( 'hunter2', 'horse' ) ),
			'form field'                      => array( "PHP Warning:  <input value=\"hunter2\" name=\"pass1\"> <b>size</b>{$in}", array( 'size', $at ), array( 'hunter2' ) ),
			'password that looks like a path' => array( "PHP Warning:  password=/hun/ter2 and secret: \"/horse/x\"{$in}", array( $at ), array( 'hun', 'ter2', 'horse' ) ),
			'cookies'                         => array( "PHP Warning:  Cookie: a=1; wordpress_logged_in_0a1b=admin|17|hunter2; b=horse{$in}", array( $at ), array( 'admin', 'hunter2', 'horse' ) ),
			'login header'                    => array( "PHP Warning:  Authorization: Digest username=\"jane\", response=\"hunter2\"{$in}", array( $at ), array( 'hunter2' ) ),
			'bearer'                          => array( "PHP Warning:  token: Bearer hunter2.horse and Basic amFuZTpodW50ZXIy{$in}", array( $at ), array( 'hunter2', 'horse', 'amFuZTpodW50ZXIy' ) ),

			// Text encoded in a path or an address.
			'account in an address'           => array( "PHP Warning:  mysql://root:p@ss/hunter2@db.example.com/shop?x=horse{$in}", array( 'mysql://db.example.com/shop', $at ), array( 'root', 'ss/', 'hunter2', 'horse' ) ),
			'query of an address'             => array( "PHP Warning:  https://example.com/a/?name=O'Brien&phone=555{$in}", array( 'https://example.com/a/', $at ), array( 'Brien', '555' ) ),
			'query of a relative address'     => array( "PHP Warning:  /checkout/?billing_first_name=Jane&billing_phone=5551234567 and admin.php?page=x&user=horse{$in}", array( 'admin.php', $at ), array( 'Jane', '5551234567', 'horse' ) ),
			'token in an address'             => array( "PHP Warning:  https://api.example.com/reset/k3jd9s8f7g6h5j4k3l2m1n0b9v8c7x6z5a4s3d2f1g0h/x{$in}", array( 'https://api.example.com/reset/[redacted]/x', $at ), array( 'k3jd9s8f7' ) ),

			// Personal data.
			'email'                           => array( "PHP Warning:  mail 'jane@example.com', o'brien+x@example.co.uk, jané@exämple.org{$in}", array( '[email]', $at ), array( 'jane', 'brien', 'jan', 'org' ) ),
			'cards'                           => array( "PHP Warning:  4111 1111 1111 1111, 5500-0000-0000-0004, 3782 822463 10005, 4111+1111+1111+1111 and 4111111111111111{$in}", array( '[number]', $at ), array( '1111', '5500', '0004', '3782', '10005' ) ),
			'IP addresses'                    => array( "PHP Warning:  2001:db8::1: refused, [2001:db8::2]:443, 2001:db8:0:0:0:0:0:3:443, fe80::4%eth0 and ::ffff:203.0.113.9{$in}", array( '[ip]', $at ), array( '2001', 'db8', 'fe80', '203.0' ) ),

			// Folders of the server.
			'include_path'                    => array( "PHP Fatal error:  Uncaught Error: Failed opening required 'x.php' (include_path='.:/usr/share/php:/home/example/private/lib:/home/example/public_html'){$in}", array( "Failed opening required 'x.php'", $at ), array( '/usr', '/home', 'public_html' ) ),
			'open_basedir'                    => array( "PHP Warning:  File(/etc/x/y/z) is not within the allowed path(s): (/home/example/public_html:/home/example/tmp:/var/www/vhosts/acme.com/private){$in}", array( 'allowed path(s)', $at ), array( '/etc', '/home', '/var', 'vhosts' ) ),
			'folder with a space'             => array( "PHP Warning:  require(/Users/John Smith/Local Sites/shop/a.php): Failed to open stream in /Users/John Smith/Local Sites/shop/b.php on line 2", array( '[path]/shop/a.php', '[path]/shop/b.php on line 2' ), array( 'John', 'Smith', 'Local' ) ),
			'path in escaped JSON'            => array( "PHP Warning:  {\\\"file\\\":\\\"\\/home\\/example\\/private\\/lib\\/a.php\\\"} and \\/home\\/example\\/public_html\\/wp-content\\/a.php{$in}", array( '[path]/lib/a.php', './wp-content/a.php', $at ), array( 'home', 'private' ) ),
			'path in a file address'          => array( "PHP Warning:  file:///home/example/private/lib/a.txt and phar:///home/example/private/lib/b.phar/c.php{$in}", array( '[path]/lib/a.txt', $at ), array( '/home', 'private' ) ),
			'anonymous class'                 => array( "PHP Fatal error:  Uncaught Error: Call to undefined method class@anonymous\0/home/example/private/lib/a.php:3\$0::go(){$in}", array( 'class@anonymous', 'lib/a.php:3', '::go()', $at ), array( '/home', 'private' ) ),
		);

		foreach ( array(
			'sk_test_' . '4eC39HqLyjWDarjtT1zdp7dc',
			'rk_test_' . '4eC39HqLyjWDarjtT1zdp7dc',
			'whsec_' . 'abcdefghijklmnopqrstuvwxyzABCDEF',
			'AIza' . 'SyA1234567890abcdefghijklmnopqrstuv',
			'SK' . '0123456789abcdef0123456789abcdef',
			'123456789:' . 'AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw0',
			'SG.' . 'abcdefghijklmnopqrstuv.abcdefghijklmnopqrstuvwxyz0123456789ABCDEFG',
			'sk-proj-' . 'abcDEF123abcDEF123abc',
			'sk-ant-' . 'api03-abcDEF123abcDEF123abc',
			'gho_' . 'abcdefghijABCDEFGHIJ0123456789',
			'github_pat_' . '11ABCDEFG0abcdefghijkl',
			'ck_' . '0123456789abcdef0123456789abcdef01234567',
			'shpat_' . '0123456789abcdef0123456789abcdef',
			'xapp-' . '1-A0123-456-abcdef',
			'ASIA' . 'ABCDEFGHIJKLMNOP',
			'wJalrXUtnFEMI' . '/K7MDENG+bPxRfiCYzEXAMPLEKEY12',
			'-----BEGIN RSA PRIVATE KEY----- MIIEpAIBAAKCAQEA7/bq+x -----END RSA PRIVATE KEY-----',
			// Hashes of passwords, as WordPress and PHP store them.
			'$P$BWcT0xk9DZoJWqRxTbkS3sLRjRRL7e.',
			'$wp$2y$10$N9qo8uLOickgx2ZMRZoMyeIjZAgcfl7p92ldGxad68LJZdL17lhWy',
			'$2y$10$N9qo8uLOickgx2ZMRZoMyeIjZAgcfl7p92ldGxad68LJZdL17lhWy',
			'$argon2id$v=19$m=65536,t=4,p=1$c29tZXNhbHQxMjM0NTY$RdescudvJCsgt3ub+b+dWRWJTmaaJObG',
		) as $key ) {
			$lines[ 'key ' . substr( $key, 0, 12 ) ] = array( "PHP Warning:  Got {$key} back{$in}", array( 'Got [redacted] back', $at ), array( $key ) );
		}

		$lines['Slack address'] = array( "PHP Warning:  https://hooks.slack.com/services/T01234567/" . "B01234567/abcDEF123abcDEF123abcDEF{$in}", array( 'https://hooks.slack.com/services/[redacted]', $at ), array( 'abcDEF' ) );

		return $lines;
	}

	/**
	 * @dataProvider private_lines
	 *
	 * @param string   $line Line.
	 * @param string[] $kept Text that has to be left.
	 * @param string[] $gone Text that has to be gone.
	 */
	public function test_removes_what_is_private( $line, array $kept, array $gone ) {
		$message = $this->message( '{time} ' . $line );

		foreach ( $kept as $text ) {
			$this->assertStringContainsString( $text, $message );
		}

		foreach ( $gone as $text ) {
			$this->assertStringNotContainsString( $text, $message );
		}
	}

	/**
	 * A short secret is not caught by the rule for long keys, so its Base64 form has to be on the list of secrets.
	 */
	public function test_removes_a_secret_written_in_base64() {
		$secret  = 'horse-7-stable';
		$encoded = base64_encode( $secret ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The form under test.
		$line    = "{time} PHP Warning:  sent {$encoded} to the server in " . self::ROOT . 'wp-content/plugins/acme/acme.php on line 7';

		$this->assertStringContainsString( $encoded, $this->message( $line ), 'Nothing else removes it.' );
		$this->assertStringNotContainsString( rtrim( $encoded, '=' ), $this->message( $line, array( 'secrets' => array( $secret ) ) ) );
	}

	/**
	 * Lines that hold nothing private, and what an agent has to see of them.
	 *
	 * @return array[]
	 */
	public function useful_lines() {
		$plugins = self::ROOT . 'wp-content/plugins/';
		$windows = array( 'abspath' => 'C:\\inetpub\\My Sites\\shop/' );

		return array(
			'WooCommerce class'          => array( "PHP Fatal error:  Uncaught Error: Call to a member function get_id() on null in {$plugins}woocommerce/src/Internal/DataStores/Orders/OrdersTableDataStore.php:512", 'PHP Fatal error: Uncaught Error: Call to a member function get_id() on null in ./wp-content/plugins/woocommerce/src/Internal/DataStores/Orders/OrdersTableDataStore.php:512' ),
			'GravityView folder'         => array( "PHP Warning:  Undefined array key \"x\" in {$plugins}GravityView/includes/extensions/entry-approval/class-entry-approval.php on line 5", 'PHP Warning: Undefined array key "x" in ./wp-content/plugins/GravityView/includes/extensions/entry-approval/class-entry-approval.php on line 5' ),
			'long file name'             => array( "PHP Warning:  x in {$plugins}woocommerce/includes/rest-api/Controllers/Version3/class-wc-rest-product-attribute-terms-v3-controller.php on line 5", 'PHP Warning: x in ./wp-content/plugins/woocommerce/includes/rest-api/Controllers/Version3/class-wc-rest-product-attribute-terms-v3-controller.php on line 5' ),
			'file named like a secret'   => array( "PHP Warning:  include({$plugins}a/class-session.php): Failed in {$plugins}woocommerce/includes/class-wc-session-handler.php on line 55", 'PHP Warning: include(./wp-content/plugins/a/class-session.php): Failed in ./wp-content/plugins/woocommerce/includes/class-wc-session-handler.php on line 55' ),
			'class named like a secret'  => array( "PHP Fatal error:  Uncaught Acme\\Auth\\TokenException: Call to undefined method WC_Session_Handler::foo() in {$plugins}acme/src/Auth/Token.php:9", 'PHP Fatal error: Uncaught Acme\\Auth\\TokenException: Call to undefined method WC_Session_Handler::foo() in ./wp-content/plugins/acme/src/Auth/Token.php:9' ),
			'long class name'            => array( "PHP Fatal error:  Uncaught Error: Class \"Automattic\\WooCommerce\\Blocks\\BlockTypes\\ProductCollectionQueryBuilderForCollectionsController\" not found in {$plugins}a/b.php:9", 'PHP Fatal error: Uncaught Error: Class "Automattic\\WooCommerce\\Blocks\\BlockTypes\\ProductCollectionQueryBuilderForCollectionsController" not found in ./wp-content/plugins/a/b.php:9' ),
			'path of another plugin'     => array( "PHP Fatal error:  Cannot redeclare acme() (previously declared in {$plugins}GravityView/src/Internal/Long/Functions.php:12) in {$plugins}a/b.php on line 9", 'PHP Fatal error: Cannot redeclare acme() (previously declared in ./wp-content/plugins/GravityView/src/Internal/Long/Functions.php:12) in ./wp-content/plugins/a/b.php on line 9' ),
			'address in a call'          => array( "PHP Warning:  file_get_contents(https://api.example.com/v1/?key=1): Failed. See https://example.com/docs/. in {$plugins}a/b.php on line 9", 'PHP Warning: file_get_contents(https://api.example.com/v1/): Failed. See https://example.com/docs/. in ./wp-content/plugins/a/b.php on line 9' ),
			'HTML in a notice'           => array( "PHP Notice:  Function wp_enqueue_script was called <strong>incorrectly</strong>. Please see <a href=\"https://developer.wordpress.org/advanced-administration/debug/debug-wordpress/\">Debugging in WordPress</a> for more information. (This message was added in version 3.3.0.) in " . self::ROOT . 'wp-includes/functions.php on line 6131', 'PHP Notice: Function wp_enqueue_script was called incorrectly. Please see Debugging in WordPress for more information. (This message was added in version 3.3.0.) in ./wp-includes/functions.php on line 6131' ),
			'eval'                       => array( "PHP Parse error:  syntax error, unexpected end of file in {$plugins}insert-headers-and-footers/includes/class-wpcode-snippet-execute.php(419) : eval()'d code on line 3", "PHP Parse error: syntax error, unexpected end of file in ./wp-content/plugins/insert-headers-and-footers/includes/class-wpcode-snippet-execute.php(419) : eval()'d code on line 3" ),
			'words of SQL in a sentence' => array( "PHP Notice:  Update the plugin, then select a page from the list to set it, or delete it from the menu in {$plugins}a/b.php on line 9", 'PHP Notice: Update the plugin, then select a page from the list to set it, or delete it from the menu in ./wp-content/plugins/a/b.php on line 9' ),
			'database rights'            => array( "PHP Warning:  SELECT command denied for table 'wp_x' in {$plugins}a/b.php on line 9", "PHP Warning: SELECT command denied for table 'wp_x' in ./wp-content/plugins/a/b.php on line 9" ),
			'shared library'             => array( 'PHP Warning:  x in /usr/share/php/PEAR/Registry.php on line 5', 'PHP Warning: x in [path]/PEAR/Registry.php on line 5' ),
			'no file'                    => array( 'PHP Warning:  Module "imagick" is already loaded in Unknown on line 0', 'PHP Warning: Module "imagick" is already loaded in Unknown on line 0' ),
			'Windows'                    => array( 'PHP Warning:  include(C:\\inetpub\\My Sites\\shop\\wp-content\\plugins\\GravityView\\includes\\class-frontend-views.php): Failed (include_path=\'.;C:\\php\\8.3\\pear\') in C:\\inetpub\\My Sites\\shop\\wp-content\\plugins\\GravityView\\class-gravity-view.php on line 5', "PHP Warning: include(./wp-content/plugins/GravityView/includes/class-frontend-views.php): Failed (include_path='.;[path]/8.3/pear') in ./wp-content/plugins/GravityView/class-gravity-view.php on line 5", $windows ),
			'Windows network folder'     => array( 'PHP Warning:  x in \\\\server7\\web\\sites\\acme\\lib\\a.php on line 5', 'PHP Warning: x in [path]/lib/a.php on line 5' ),
		);
	}

	/**
	 * @dataProvider useful_lines
	 *
	 * @param string $line    Line.
	 * @param string $expect  What the agent gets.
	 * @param array  $changes Changes to the site's settings.
	 */
	public function test_keeps_files_line_numbers_and_names( $line, $expect, array $changes = array() ) {
		$this->assertSame( $expect, $this->message( '{time} ' . $line, $changes ) );
	}

	public function test_a_content_folder_outside_of_wordpress_keeps_its_name() {
		$folder = dirname( $this->log );

		$this->assertSame( 'PHP Warning: x in [path]/' . basename( $folder ) . '/plugins/acme/src/A.php on line 5', $this->message( "{time} PHP Warning:  x in {$folder}/plugins/acme/src/A.php on line 5" ) );
	}

	public function test_a_message_of_many_lines_keeps_its_file_and_loses_its_other_lines() {
		$message = $this->message(
			'{time} PHP Fatal error:  Uncaught Exception: Array
(
    [password] => hunter2
    [name] => Jane
)
 in ' . self::ROOT . 'wp-content/plugins/acme/src/Order.php:12
Stack trace:
#0 ' . self::ROOT . 'wp-content/plugins/acme/acme.php(3): Acme\\Order->save(\'Jane
Smith\', 5)
#1 [internal function]: Acme\\{closure}(Array)
#2 {main}

Next RuntimeException: Not saved in ' . self::ROOT . 'wp-content/plugins/acme/src/Api.php:40
Stack trace:
#0 {main}
  thrown in ' . self::ROOT . 'wp-content/plugins/acme/src/Api.php on line 40'
		);

		$this->assertSame(
			'PHP Fatal error: Uncaught Exception: Array [...] in ./wp-content/plugins/acme/src/Order.php:12
Stack trace:
#0 ./wp-content/plugins/acme/acme.php(3): Acme\\Order->save(...)
#1 [internal function]: Acme\\{closure}(...)
#2 {main}
Next RuntimeException: Not saved in ./wp-content/plugins/acme/src/Api.php:40
Stack trace:
#0 {main}',
			$message
		);
	}

	public function test_a_long_line_keeps_its_file_and_its_line_number() {
		foreach ( array( str_repeat( 'word ', 5000 ), str_repeat( 'a', 100000 ) ) as $text ) {
			$message = $this->message( "{time} PHP Warning:  Undefined array key \"{$text}\" in " . self::ROOT . 'wp-content/plugins/acme/acme.php on line 7' );

			$this->assertStringStartsWith( 'PHP Warning: Undefined array key', $message );
			$this->assertStringEndsWith( ' [...] in ./wp-content/plugins/acme/acme.php on line 7', $message );
			$this->assertLessThanOrEqual( 1000, mb_strlen( $message ) );
		}
	}

	public function test_a_secret_where_a_long_line_is_cut_is_gone() {
		for ( $length = 8150; $length < 8192; $length += 3 ) {
			$message = $this->message( '{time} PHP Warning:  password=' . str_repeat( 'x', $length ) . ' jane@example.com and more' );

			$this->assertStringNotContainsString( 'jan', $message );
		}

		for ( $length = 8150; $length < 8200; $length += 7 ) {
			$message = $this->message( '{time} PHP Warning:  ' . str_repeat( ' ', $length ) . ' Zq3 x9Vb7 Kp2 and more' . str_repeat( ' x', 100 ), array( 'secrets' => array( 'Zq3 x9Vb7 Kp2' ) ) );

			$this->assertStringNotContainsString( 'Zq3', $message );
			$this->assertStringNotContainsString( 'x9V', $message );
		}
	}

	/**
	 * Logs that take a pattern a long time when its work grows with the square of the length.
	 *
	 * @return array[]
	 */
	public function slow_logs() {
		$logs = array();

		foreach ( array( 'a', 'key', '&', '&a', 'key=&', '&a[', '/a', ' in /', 'x=', '"', '\\"', '%253D', '&quot;', 'a@', '1 ', '1:', "' ", '[', 'key=[', '<b', 'https://', '?a=', 'é', 'a.php', ' a b/', '[a]', 'a[', 'a[a', 'a]', 'a%5B', 'a%5D%5Ba', 'SELECT ', 'select from ', 'INSERT ', 'update set ' ) as $part ) {
			$logs[ 'one line of ' . $part ] = array( '{time} PHP Warning:  ' . str_repeat( $part, (int) ( 2097152 / strlen( $part ) ) ) . ' in /x/a.php on line 5' );
			$logs[ 'long lines of ' . $part ] = array( rtrim( str_repeat( '{time} PHP Warning:  ' . str_repeat( $part, (int) ( 8000 / strlen( $part ) ) ) . "%d in /x/a.php on line 5\n", 70 ) ) );
		}

		return $logs;
	}

	/**
	 * @dataProvider slow_logs
	 *
	 * @param string $text Log.
	 */
	public function test_is_done_long_before_the_deadline( $text ) {
		// Every line has to be different, because equal lines are cleaned once.
		$number = 0;
		$text   = preg_replace_callback(
			'/%d in/',
			static function () use ( &$number ) {
				return ( ++$number ) . ' in';
			},
			$text
		);

		$started = microtime( true );
		$read    = $this->read( $text );

		$this->assertTrue( $read['available'] );
		$this->assertLessThan( 3, microtime( true ) - $started );
	}

	public function test_stops_when_its_time_is_over() {
		$read = $this->read( '{time} PHP Warning:  x in /x/a.php on line 5', array(), 0 );

		$this->assertSame( array(), $read['entries'] );
		$this->assertTrue( $read['truncated'] );
	}

	public function test_a_line_that_a_pattern_fails_on_is_left_out() {
		$text = "{time} PHP Warning:  fine\n{time} PHP Warning:  é jane@example.com password=hunter2";

		// Taking away half of a character breaks the text, and patterns fail on broken text.
		$read = $this->read( $text, array( 'secrets' => array( "\xA9" ) ) );

		$this->assertSame( array( 'PHP Warning: fine' ), wp_list_pluck( $read['entries'], 'message' ) );
		$this->assertTrue( $read['truncated'], 'The agent learns that something is missing.' );
		$this->assertCount( 2, $this->read( $text )['entries'] );
	}

	public function test_no_step_hands_back_the_text_that_its_pattern_failed_on() {
		$swap = new ReflectionMethod( LogCleaner::class, 'swap' );

		if ( PHP_VERSION_ID < 80100 ) {
			$swap->setAccessible( true );
		}

		$this->expectException( UnexpectedValueException::class );
		$swap->invoke( null, '/hunter2/u', '', "\xC3 hunter2" );
	}

	public function test_known_secrets_are_gone_in_every_form() {
		$secret = 'p@ss/w0rd"<x>&9%41é';
		$lines  = array();

		foreach ( array( $secret, wp_json_encode( $secret ), addslashes( $secret ), htmlspecialchars( $secret ), rawurlencode( $secret ), wp_json_encode( wp_json_encode( $secret ) ) ) as $number => $form ) {
			$lines[] = "{time} PHP Warning:  Number {$number} is {$form} here";
		}

		$read = $this->read( implode( "\n", $lines ), array( 'secrets' => array( $secret ) ) );

		$this->assertCount( count( $lines ), $read['entries'] );

		foreach ( $read['entries'] as $entry ) {
			$this->assertStringContainsString( '[secret]', $entry['message'] );
			$this->assertStringNotContainsString( 'w0rd', $entry['message'] );
		}
	}

	/**
	 * A database password can be a word that also occurs in the names of fields.
	 *
	 * @dataProvider fields_named_like_the_database_password
	 *
	 * @param string $text     Text.
	 * @param string $expected Cleaned text.
	 */
	public function test_a_database_password_that_is_a_word_does_not_hide_a_field( $text, $expected ) {
		$settings = array( 'secrets' => array( 'password' ) );

		$this->assertSame( 'PHP Warning: ' . $expected, $this->message( "{time} PHP Warning:  {$text}", $settings ) );

		$cleaner = new LogCleaner( self::ROOT, self::ROOT . 'wp-content', array( 'password' ), array() );

		$this->assertSame( $expected, $cleaner->value( $text, false ) );
	}

	public function test_a_database_password_in_a_path_is_shown_as_a_secret() {
		$settings = array( 'secrets' => array( 'password' ) );
		$fatal    = "{time} PHP Fatal error:  Uncaught Error: x in /srv/password/acme.php:3\nStack trace:\n#0 /srv/password/b.php(4): my_password_check()\n#1 {main}\n  thrown in /srv/password/acme.php on line 3";

		$this->assertSame( 'PHP Warning: x in [path]/[secret]/acme.php on line 7', $this->message( '{time} PHP Warning:  x in /srv/password/acme.php on line 7', $settings ) );
		$this->assertSame( "PHP Fatal error: Uncaught Error: x in [path]/[secret]/acme.php:3\nStack trace:\n#0 [path]/[secret]/b.php(4): my_[secret]_check(...)\n#1 {main}", $this->message( $fatal, $settings ) );
	}

	public function fields_named_like_the_database_password() {
		return array(
			'JSON'             => array( '{"password":"hunter2","mode":"live"}', '{"[secret]":[redacted],"mode":"live"}' ),
			'end of a name'    => array( '{"smtp_password":"hunter2"}', '{"smtp_[secret]":[redacted]}' ),
			'start of a name'  => array( '{"password_hash":"hunter2"}', '{"[secret]_hash":[redacted]}' ),
			'middle of a name' => array( 'user_password_old=hunter2 end', 'user_[secret]_old=[redacted] end' ),
			'array key'        => array( "array( 'password' => 'hunter2', 'port' => 25 )", "array( '[secret]' => [redacted], 'port' => 25 )" ),
			'print_r'          => array( 'Array ( [password] => hunter2 [port] => 25 )', 'Array ( [[secret]] => [redacted] [port] => 25 )' ),
			'encoded'          => array( '{\"password\":\"hunter2\"}', '{"[secret]":[redacted]}' ),
			'element'          => array( 'x <password>hunter2</password> y', 'x <[secret]>[redacted]</[secret]> y' ),
			'plain text'       => array( 'The password is wrong', 'The [secret] is wrong' ),
		);
	}

	public function test_names_of_the_database_are_removed_as_words() {
		$settings = array( 'names' => array( 'WordPress', 'database', 'acme', 'example' ) );
		$sql      = "{time} WordPress database error Table 'acme.wp_x' doesn't exist for query SELECT 'Jane' made by a";
		$file     = '{time} PHP Warning:  Unknown host database, acme-shop in ' . self::ROOT . 'wp-content/plugins/acme/acme.php on line 7';

		$this->assertSame( "WordPress database error: Table '[secret].wp_x' doesn't exist made by a", $this->message( $sql, $settings ) );
		$this->assertSame( 'PHP Warning: Unknown host [secret], acme-shop in ./wp-content/plugins/acme/acme.php on line 7', $this->message( $file, $settings ) );
		$this->assertSame( 'PHP Warning: x in [path]/[secret]/acme.php on line 7', $this->message( '{time} PHP Warning:  x in /home/example/acme.php on line 7', $settings ) );
	}

	public function test_a_fatal_error_with_a_long_trace_does_not_hide_the_others() {
		$warnings = '';
		$frames   = '';

		for ( $i = 0; $i < 20; $i++ ) {
			$warnings .= "{time} PHP Warning:  useful {$i} in /x/a.php on line 3\n";
		}

		for ( $i = 0; $i < 2000; $i++ ) {
			$frames .= "#{$i} " . self::ROOT . "wp-content/plugins/acme/render.php(12): acme_render_children(Array, 5)\n";
		}

		$read = $this->read( "{$warnings}{time} PHP Fatal error:  Uncaught Error: deep in /x/a.php:3\nStack trace:\n{$frames}#2000 {main}" );

		$this->assertCount( 21, $read['entries'] );
		$this->assertSame( 'fatal', $read['entries'][0]['level'], 'The newest error comes first.' );
		$this->assertStringContainsString( "\n#29 ./wp-content/plugins/acme/render.php(12): acme_render_children(...)\n[1971 more frames]", $read['entries'][0]['message'] );
	}

	public function test_an_error_that_does_not_fit_leaves_room_for_smaller_ones() {
		$text = '{time} PHP Warning:  small';

		for ( $i = 0; $i < 4; $i++ ) {
			$text .= "\n{time} PHP Fatal error:  Uncaught Error: large {$i} in /x/a.php:3\nStack trace:" . str_repeat( "\n#1 /x/a.php(1): " . str_repeat( 'word', 230 ) . '()', 30 );
		}

		$read = $this->read( $text );

		$this->assertTrue( $read['truncated'] );
		$this->assertStringContainsString( 'large 3', $read['entries'][0]['message'], 'The newest error is in it.' );
		$this->assertSame( 'PHP Warning: small', end( $read['entries'] )['message'] );
		$this->assertLessThanOrEqual( 65536, strlen( wp_json_encode( $read ) ) );
	}

	public function test_says_when_recent_errors_lie_before_the_part_it_reads() {
		$frames = str_repeat( '#5 ' . self::ROOT . "wp-content/plugins/acme/render.php(12): acme_render_children(Array, 5)\n", 9000 );

		$read = $this->read( "{time} PHP Fatal error:  Uncaught Error: deep in /x/a.php:3\nStack trace:\n{$frames}" );

		$this->assertSame( array(), $read['entries'] );
		$this->assertTrue( $read['truncated'] );

		$old = '[' . gmdate( 'd-M-Y H:i:s', time() - DAY_IN_SECONDS ) . " UTC] PHP Warning:  old\n";

		$this->assertFalse( $this->read( str_repeat( $old, 15000 ) . '{time} PHP Warning:  new' )['truncated'], 'What lies before is older than asked for.' );
	}

	public function test_broken_text_is_read() {
		$this->assertStringContainsString( 'bad', $this->message( "{time} PHP Warning:  bad \xC3\x28 bytes" ) );
	}

	public function test_agent_code_runs_without_mbstring() {
		$code = '';

		foreach ( glob( dirname( __DIR__ ) . '/src/Agent/*.php' ) as $file ) {
			$code .= php_strip_whitespace( $file );
		}

		preg_match_all( '/\bmb_\w+(?=\()/', $code, $used );
		preg_match_all( "/function_exists\( '(mb_\w+)'/", $code, $checked );

		// WordPress brings these two for a server without the extension.
		$missing = array_diff( array_unique( $used[0] ), array( 'mb_substr', 'mb_strlen' ), $checked[1] );

		$this->assertSame( array(), array_values( $missing ) );
	}

	/**
	 * Settings of sites whose log other sites can write to. `{log}` is the log.
	 *
	 * @return array[]
	 */
	public function shared_logs() {
		$other = array( 'content_dir' => WP_CONTENT_DIR );

		return array(
			'the log of php.ini'                   => array(
				$other + array(
					'wp_debug_log' => null,
					'ini_cfg'      => '{log}',
				),
			),
			'a file that WP_DEBUG_LOG names'       => array( $other + array( 'wp_debug_log' => '{log}' ) ),
			'the same file in both'                => array(
				$other + array(
					'wp_debug_log' => '{log}',
					'ini_cfg'      => '{log}',
				),
			),
			'the debug.log of the site in php.ini' => array( array( 'ini_cfg' => '{log}' ) ),
		);
	}

	/**
	 * Reads a log that other sites can write to.
	 *
	 * @param string $text     The log.
	 * @param array  $settings See shared_logs().
	 *
	 * @return array
	 */
	private function read_shared( $text, array $settings ) {
		return $this->read( $text, array( 'abspath' => ABSPATH ) + str_replace( '{log}', $this->log, $settings ) );
	}

	public function test_the_debug_log_of_the_site_gives_every_error() {
		$read = $this->read( "{time} PHP Warning:  x in /srv/other/x.php on line 3\n{time} WordPress database error Table 'x.y' doesn't exist for query SELECT 1 made by a" );

		$this->assertCount( 2, $read['entries'] );
		$this->assertSame( 0, $read['lines_left_out'] );
	}

	public function test_a_shared_log_gives_no_errors_of_a_site_in_a_subfolder() {
		$folder = 'tl-' . bin2hex( random_bytes( 6 ) );
		$sites  = array( ABSPATH . $folder, WP_CONTENT_DIR . '/' . $folder );

		foreach ( $sites as $site ) {
			mkdir( $site . '/lib', 0777, true );
			touch( $site . '/wp-config.php' );
			touch( $site . '/lib/x.php' );
		}

		try {
			$read = $this->read_shared( "{time} PHP Warning:  Jane in {$sites[0]}/lib/x.php on line 3\n{time} PHP Warning:  Jane in {$sites[1]}/lib/x.php on line 3\n{time} PHP Warning:  ours in " . ABSPATH . 'wp-load.php on line 3', $this->shared_logs()['the log of php.ini'][0] );
		} finally {
			foreach ( $sites as $site ) {
				unlink( $site . '/lib/x.php' );
				unlink( $site . '/wp-config.php' );
				rmdir( $site . '/lib' );
				rmdir( $site );
			}
		}

		$this->assertSame( array( 'PHP Warning: ours in ./wp-load.php on line 3' ), wp_list_pluck( $read['entries'], 'message' ) );
		$this->assertSame( 2, $read['lines_left_out'] );
	}

	/**
	 * @dataProvider shared_logs
	 *
	 * @param array $settings Settings of the site.
	 */
	public function test_a_shared_log_gives_every_error_that_this_site_raised_and_no_other( array $settings ) {
		$file   = ABSPATH . 'wp-includes/functions.php';
		$folder = getcwd();
		chdir( ABSPATH . 'wp-admin' );

		$read = $this->read_shared(
			"{time} PHP Notice:  Called <strong>incorrectly</strong> in {$file} on line 3\n"
			. "{time} PHP Warning:  include(" . ABSPATH . "wp-content/none.php): Failed to open stream in {$file} on line 4\n"
			. "{time} PHP Warning:  include(): Failed opening 'x.php' for inclusion (include_path='.:/usr/share/php') in {$file} on line 5\n"
			. "{time} WordPress database error Table 'x.y' doesn't exist for query SELECT 1 made by a\n"
			. "{time} PHP Warning:  in " . ABSPATH . "wp-includes/functions.php of /srv/other/x.php on line 6\n"
			. "{time} PHP Warning:  theirs in /srv/other/{$file} on line 7",
			$settings
		);
		chdir( $folder );

		$this->assertSame( array( 5, 4, 3 ), array_map( 'intval', preg_replace( '/.* on line /', '', wp_list_pluck( $read['entries'], 'message' ) ) ) );
		$this->assertSame( 3, $read['lines_left_out'], 'Nothing in the other lines says that they are of this site.' );
	}
}
