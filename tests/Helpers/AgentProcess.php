<?php
/**
 * Starts tests/Helpers/agent-process.php and talks to it.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Tests\Helpers;

final class AgentProcess {

	/**
	 * Process.
	 *
	 * @var resource
	 */
	private $process;

	/**
	 * Its input and output.
	 *
	 * @var resource[]
	 */
	private $pipes = array();

	/**
	 * Starts the process and waits until WordPress runs in it.
	 *
	 * @param string $job What it does: `call`, `calls`, `sql`, `load`, `disabled`, `agents-off`, `errors` or `uninstall`.
	 */
	public function __construct( string $job ) {
		$command = sprintf( 'WP_MULTISITE=%d exec %s %s %s 2>&1', is_multisite(), escapeshellarg( PHP_BINARY ), escapeshellarg( __DIR__ . '/agent-process.php' ), $job );

		$this->process = proc_open( $command, array( array( 'pipe', 'r' ), array( 'pipe', 'w' ) ), $this->pipes );

		$this->read_until( 'READY' );
	}

	/**
	 * Gives the process its work.
	 *
	 * @param array $data Data.
	 */
	public function give( array $data ) {
		fwrite( $this->pipes[0], wp_json_encode( $data ) . "\n" );
	}

	/**
	 * Waits for the answer and for the end of the process.
	 *
	 * @return mixed
	 */
	public function answer() {
		$answer = json_decode( $this->read_until( 'RESULT' ), true );

		fclose( $this->pipes[0] );
		fclose( $this->pipes[1] );
		proc_close( $this->process );

		return $answer;
	}

	/**
	 * Waits for the end of a process that stops before it answers.
	 *
	 * @return string What it printed.
	 */
	public function output(): string {
		$output = (string) stream_get_contents( $this->pipes[1] );

		fclose( $this->pipes[0] );
		fclose( $this->pipes[1] );
		proc_close( $this->process );

		return $output;
	}

	/**
	 * Reads lines until one starts with a word.
	 *
	 * @param string $word Word.
	 *
	 * @return string The rest of that line.
	 *
	 * @throws \RuntimeException When the process ends first.
	 */
	private function read_until( string $word ): string {
		$output = '';

		while ( true ) {
			$line = fgets( $this->pipes[1] );

			if ( false === $line ) {
				throw new \RuntimeException( "The process ended without {$word}: {$output}" );
			}

			if ( 0 === strpos( $line, $word ) ) {
				return trim( substr( $line, strlen( $word ) ) );
			}

			$output .= $line;
		}
	}
}
