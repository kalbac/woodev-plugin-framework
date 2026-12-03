<?php
/**
 * Shape of the unit-test jobs in the CI workflow.
 *
 * @package Woodev\Tests\Unit
 */

namespace Woodev\Tests\Unit;

/**
 * Keeps one CI job to one run of the unit suite (#2124), without losing the
 * reverse-order gate (#606) on the way.
 *
 * The workflow is read as text: the repository has no YAML parser among its
 * dependencies, and the two-space job indent is all these checks need.
 */
class CiUnitTestJobsTest extends TestCase {

	/**
	 * Two full runs of the suite in one job took 11.5 of its 15 minutes.
	 *
	 * @return void
	 */
	public function test_no_job_runs_the_unit_suite_twice(): void {
		foreach ( $this->jobs() as $name => $body ) {
			$this->assertLessThanOrEqual(
				1,
				preg_match_all( '/^\s*run: (composer test:unit|vendor\/bin\/phpunit)\b/m', $body ),
				"job `{$name}` runs the unit suite more than once: give the second run its own job"
			);
		}
	}

	/**
	 * The release must not be published past a red reverse-order run.
	 *
	 * @return void
	 */
	public function test_the_release_waits_for_the_reverse_order_run(): void {
		$jobs = $this->jobs();
		$gate = array_keys(
			array_filter(
				$jobs,
				static function ( string $body ): bool {
					return 1 === preg_match( '/^\s*run: .*phpunit .*--order-by=reverse/m', $body );
				}
			)
		);

		$this->assertCount( 1, $gate, 'exactly one job must run the suite in reverse order' );
		$this->assertSame( 1, preg_match( '/^    needs: \[([^\]]+)\]/m', $jobs['release'], $needs ) );
		$this->assertContains( $gate[0], array_map( 'trim', explode( ',', $needs[1] ) ) );
	}

	/**
	 * The workflow's jobs.
	 *
	 * @return array<string, string> Job body by job id.
	 */
	private function jobs(): array {
		$workflow = (string) file_get_contents( dirname( __DIR__, 2 ) . '/.github/workflows/ci.yml' );
		$sections = explode( "\njobs:\n", str_replace( "\r\n", "\n", $workflow ), 2 );
		$parts    = preg_split( '/^  ([a-z][a-z0-9-]*):\n/m', $sections[1], -1, PREG_SPLIT_DELIM_CAPTURE );
		$jobs     = [];

		for ( $i = 1; $i < count( $parts ); $i += 2 ) {
			$jobs[ $parts[ $i ] ] = $parts[ $i + 1 ];
		}

		return $jobs;
	}
}
