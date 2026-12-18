<?php
/**
 * Reports the result of a mutation testing run.
 *
 * Usage: php tests/quality/mutants.php <infection-log.json> [--totals-only]
 *
 * A mutant is one small break to a line of src/. The report is printed, and appended to the file
 * named in GITHUB_STEP_SUMMARY when set.
 *
 * @package Trustedlogin_Client
 */

$arguments   = array_slice( $argv, 1 );
$totals_only = in_array( '--totals-only', $arguments, true );
$arguments   = array_values( array_diff( $arguments, array( '--totals-only' ) ) );
$log_path    = array_shift( $arguments );
$has_log     = null !== $log_path && is_readable( $log_path );
$log         = $has_log ? json_decode( (string) file_get_contents( $log_path ), true ) : null;

if ( ! is_array( $log ) || ! isset( $log['stats'] ) ) {
	fwrite( STDERR, "Usage: php tests/quality/mutants.php <infection-log.json> [--totals-only]\n" );
	exit( 2 );
}

$root  = dirname( dirname( __DIR__ ) );
$stats = $log['stats'];
$total = (int) $stats['totalMutantsCount'];

if ( 0 === $total ) {
	echo "\nThe changed lines of src/ gave Infection nothing to break.\n";
	exit( 0 );
}

/**
 * Describes each mutant of one outcome in a few lines.
 *
 * @param array  $mutants Mutants as Infection logs them.
 * @param string $root    Repository root.
 *
 * @return string[]
 */
function tl_quality_describe( $mutants, $root ) {
	$described = array();

	foreach ( $mutants as $mutant ) {
		$file    = str_replace( $root . '/', '', $mutant['mutator']['originalFilePath'] );
		$removed = array();
		$added   = array();

		foreach ( explode( "\n", $mutant['diff'] ) as $line ) {
			$sign = substr( $line, 0, 1 );

			if ( '-' === $sign ) {
				$removed[] = trim( substr( $line, 1 ) );
			} elseif ( '+' === $sign ) {
				$added[] = trim( substr( $line, 1 ) );
			}
		}

		// The count keeps two mutants of one kind on one line apart.
		$key               = sprintf( '%s:%06d:%s:%04d', $file, $mutant['mutator']['originalStartLine'], $mutant['mutator']['mutatorName'], count( $described ) );
		$described[ $key ] = sprintf(
			"%s:%d [%s]\n    - %s\n    + %s",
			$file,
			$mutant['mutator']['originalStartLine'],
			$mutant['mutator']['mutatorName'],
			implode( ' ', $removed ),
			implode( ' ', $added )
		);
	}

	ksort( $described );

	return array_values( $described );
}

$caught  = (int) $stats['killedCount'] + (int) $stats['killedByStaticAnalysisCount'];
$counts  = sprintf(
	'%d caught, %d not caught, %d on lines no test runs, %d timed out, %d errors, %d skipped',
	$caught,
	$stats['escapedCount'],
	$stats['notCoveredCount'],
	$stats['timeOutCount'],
	(int) $stats['errorCount'] + (int) $stats['syntaxErrorCount'],
	(int) $stats['skippedCount'] + (int) $stats['ignoredCount']
);
$scores  = sprintf(
	'%s%% of all mutants made a test fail or time out; %s%% of the mutants on lines a test runs.',
	$stats['msi'],
	$stats['coveredCodeMsi']
);
$text    = sprintf( "\nMutation testing of the changed lines of src/: %d mutants\n  %s\n  %s\n", $total, $counts, $scores );
$details = array(
	'Not caught'            => tl_quality_describe( $log['escaped'], $root ),
	'On lines no test runs' => tl_quality_describe( $log['uncovered'], $root ),
	'Timed out'             => tl_quality_describe( $log['timeouted'], $root ),
	'Errors'                => tl_quality_describe( array_merge( $log['errored'], $log['syntaxErrors'] ), $root ),
);

if ( ! $totals_only ) {
	foreach ( $details as $heading => $mutants ) {
		if ( $mutants ) {
			$text .= sprintf( "\n%s (%d):\n  %s\n", $heading, count( $mutants ), implode( "\n  ", $mutants ) );
		}
	}
}

echo $text;

$summary = getenv( 'GITHUB_STEP_SUMMARY' );

if ( $summary ) {
	$markdown = sprintf( "## Mutation testing of the changed lines of `src/`\n\n%d mutants: %s.\n\n%s\n\n", $total, $counts, $scores );

	file_put_contents( $summary, $markdown, FILE_APPEND );
}
