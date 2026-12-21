<?php
/**
 * Reports which changed lines of src/ no test runs.
 *
 * Usage: php tests/quality/changed-lines.php <base> <clover.xml>... [--totals-only]
 *
 * Compares the working tree with the commit where it left <base>. Each Clover file is the coverage of one suite,
 * named after the file. The report is printed, and appended to the file named in GITHUB_STEP_SUMMARY when set.
 *
 * @package Trustedlogin_Client
 */

$arguments   = array_slice( $argv, 1 );
$totals_only = in_array( '--totals-only', $arguments, true );
$arguments   = array_values( array_diff( $arguments, array( '--totals-only' ) ) );
$base        = array_shift( $arguments );
$reports     = $arguments;

if ( null === $base || ! $reports ) {
	fwrite( STDERR, "Usage: php tests/quality/changed-lines.php <base> <clover.xml>... [--totals-only]\n" );
	exit( 2 );
}

$root = dirname( dirname( __DIR__ ) );
chdir( $root );

/**
 * Runs a git command and returns its output.
 *
 * @param string $command Arguments for git, already escaped.
 *
 * @return string
 */
function tl_quality_git( $command ) {
	exec( 'git ' . $command, $lines, $status );

	if ( 0 !== $status ) {
		fwrite( STDERR, "git $command failed.\n" );
		exit( 2 );
	}

	return implode( "\n", $lines );
}

/**
 * Lists the lines of src/ that differ from a commit.
 *
 * @param string $commit Commit to compare the working tree with.
 *
 * @return array<string, int[]> Line numbers by file path.
 */
function tl_quality_changed_lines( $commit ) {
	// Without rename detection, a renamed file reads as a new one, so its lines stay in the report.
	$options = '-U0 --no-color --no-renames --src-prefix=a/ --dst-prefix=b/ --diff-filter=AM';
	$diff    = tl_quality_git( 'diff ' . $options . ' ' . escapeshellarg( $commit ) . ' -- src' );
	$changed = array();
	$file    = null;

	foreach ( explode( "\n", $diff ) as $line ) {
		if ( preg_match( '#^\+\+\+ b/(.+\.php)$#', $line, $match ) ) {
			$file = $match[1];
			continue;
		}

		if ( 0 === strpos( $line, '+++ ' ) ) {
			$file = null;
			continue;
		}

		$is_hunk = null !== $file && preg_match( '#^@@ -\d+(?:,\d+)? \+(\d+)(?:,(\d+))? @@#', $line, $match );

		if ( ! $is_hunk ) {
			continue;
		}

		$count = isset( $match[2] ) ? (int) $match[2] : 1;

		for ( $offset = 0; $offset < $count; $offset++ ) {
			$changed[ $file ][] = (int) $match[1] + $offset;
		}
	}

	return $changed;
}

/**
 * Reads how often each executable line ran in one suite.
 *
 * @param string $report Path to a Clover file.
 * @param string $root   Repository root.
 *
 * @return array<string, array<int, int>> Run counts by file path and line number.
 */
function tl_quality_line_counts( $report, $root ) {
	$xml = simplexml_load_file( $report );

	if ( false === $xml ) {
		fwrite( STDERR, "Could not read $report.\n" );
		exit( 2 );
	}

	$counts = array();

	foreach ( $xml->xpath( '//file' ) as $file ) {
		$path      = (string) $file['name'];
		$in_root   = 0 === strpos( $path, $root . '/' );
		$src_start = strpos( $path, '/src/' );

		if ( $in_root ) {
			$path = substr( $path, strlen( $root ) + 1 );
		} elseif ( false !== $src_start ) {
			$path = substr( $path, $src_start + 1 );
		}

		foreach ( $file->line as $line ) {
			if ( 'stmt' !== (string) $line['type'] ) {
				continue;
			}

			$counts[ $path ][ (int) $line['num'] ] = (int) $line['count'];
		}
	}

	return $counts;
}

$fork    = tl_quality_git( 'merge-base ' . escapeshellarg( $base ) . ' HEAD' );
$changed = tl_quality_changed_lines( $fork );
$suites  = array();

foreach ( $reports as $report ) {
	$suites[ basename( $report, '.xml' ) ] = tl_quality_line_counts( $report, $root );
}

$rows      = array();
$untested  = array();
$one_suite = array();
$total     = array(
	'lines'  => 0,
	'tested' => 0,
);

foreach ( $changed as $file => $lines ) {
	$source = file( $root . '/' . $file );
	$row    = array(
		'lines'  => 0,
		'tested' => 0,
	);

	foreach ( $lines as $number ) {
		$can_run = false;
		$ran_in  = array();

		foreach ( $suites as $suite => $counts ) {
			if ( ! isset( $counts[ $file ][ $number ] ) ) {
				continue;
			}

			$can_run = true;

			if ( $counts[ $file ][ $number ] > 0 ) {
				$ran_in[] = $suite;
			}
		}

		if ( ! $can_run ) {
			continue;
		}

		++$row['lines'];

		if ( ! $ran_in ) {
			$untested[] = sprintf( '%s:%d  %s', $file, $number, trim( $source[ $number - 1 ] ) );
			continue;
		}

		++$row['tested'];

		if ( 1 === count( $ran_in ) ) {
			$one_suite[ $ran_in[0] ][ $file ][] = $number;
		}
	}

	if ( 0 === $row['lines'] ) {
		continue;
	}

	$rows[ $file ]    = $row;
	$total['lines']  += $row['lines'];
	$total['tested'] += $row['tested'];
}

if ( 0 === $total['lines'] ) {
	echo "\nNo executable line of src/ differs from $base.\n";
	exit( 0 );
}

$rows['Total'] = $total;
$text          = sprintf( "\nChanged lines of src/ a test runs (compared with %s)\n\n%-34s %7s %7s %7s\n", $base, 'File', 'Lines', 'Run', 'Share' );
$markdown      = "## Changed lines of `src/` a test runs\n\nCompared with `$base`.\n\n| File | Lines | Run by a test | Share |\n|---|---:|---:|---:|\n";

if ( $totals_only ) {
	$rows = array( 'Total' => $total );
}

foreach ( $rows as $file => $row ) {
	$share     = sprintf( '%.1f%%', 100 * $row['tested'] / $row['lines'] );
	$text     .= sprintf( "%-34s %7d %7d %7s\n", $file, $row['lines'], $row['tested'], $share );
	$markdown .= sprintf( "| %s | %d | %d | %s |\n", $file, $row['lines'], $row['tested'], $share );
}

if ( ! $totals_only ) {
	if ( $untested ) {
		$text .= "\nLines no test runs:\n  " . implode( "\n  ", $untested ) . "\n";
	}

	foreach ( $one_suite as $suite => $files ) {
		foreach ( $files as $file => $lines ) {
			$text .= sprintf( "\nRun only by the %s suite: %s lines %s\n", $suite, $file, implode( ', ', $lines ) );
		}
	}
}

echo $text;

$summary = getenv( 'GITHUB_STEP_SUMMARY' );

if ( $summary ) {
	file_put_contents( $summary, $markdown . "\n", FILE_APPEND );
}
