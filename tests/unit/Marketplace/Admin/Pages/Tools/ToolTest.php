<?php
/**
 * Unit tests for the «Инструменты» tool descriptor.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Admin\Pages\Tools;

use Brain\Monkey\Functions;
use Woodev\Framework\Marketplace\Admin\Pages\Tools\Tool;
use Woodev\Framework\Settings\Settings_Action_Result;
use Woodev\Framework\Shipping\Settings\Tool_Result;
use Woodev\Tests\Unit\TestCase;

final class ToolTest extends TestCase {
	public function test_describe_exposes_the_presentation_and_never_the_callbacks(): void {
		$tool = Tool::create(
			'rerun',
			'Перенос данных',
			'Переносит данные заново.',
			'Запустить',
			static fn ( int $account_id ): string => 'plan',
			static fn ( int $account_id ): Tool_Result => Tool_Result::success( 'done' ),
			true
		);

		$this->assertSame(
			[
				'id'          => 'rerun',
				'title'       => 'Перенос данных',
				'description' => 'Переносит данные заново.',
				'button'      => 'Запустить',
				'takes_claim' => true,
			],
			$tool->describe()
		);
		$this->assertSame( 'rerun', $tool->id() );
		$this->assertTrue( $tool->takes_claim() );
	}

	public function test_a_tool_may_answer_without_the_shipping_module(): void {
		$tool = Tool::create(
			'rerun',
			'Перенос',
			'Описание',
			'Запустить',
			static fn ( int $account_id ): string => 'plan',
			static fn ( int $account_id ): Settings_Action_Result => Settings_Action_Result::success( 'done ' . $account_id )
		);

		$result = $tool->run( 7 );

		$this->assertInstanceOf( Tool_Result::class, $result );
		$this->assertTrue( $result->is_success() );
		$this->assertSame( 'done 7', $result->get_message() );
	}

	public function test_a_tool_is_remote_unless_it_says_otherwise(): void {
		$this->assertTrue( $this->tool( [] )->is_remote() );
	}

	public function test_a_local_tool_opts_out_of_the_remote_gate(): void {
		$this->assertFalse( $this->tool( [ false, false ] )->is_remote() );
	}

	public function test_a_local_tool_can_still_take_the_claim(): void {
		$tool = $this->tool( [ true, false ] );

		$this->assertTrue( $tool->takes_claim() );
		$this->assertFalse( $tool->is_remote() );
	}

	public function test_summary_and_run_pass_the_chosen_account_to_their_callbacks(): void {
		$seen = [];
		$tool = Tool::create(
			'rerun',
			'Перенос',
			'Описание',
			'Запустить',
			static function ( int $account_id ) use ( &$seen ): string {
				$seen[] = 'plan:' . $account_id;

				return 'Будет перенесено 3 аккаунта.';
			},
			static function ( int $account_id ) use ( &$seen ): Tool_Result {
				$seen[] = 'run:' . $account_id;

				return Tool_Result::failure( 'Не удалось.' );
			}
		);

		$this->assertSame( 'Будет перенесено 3 аккаунта.', $tool->summary( 7 ) );
		$result = $tool->run( 7 );

		$this->assertSame( [ 'plan:7', 'run:7' ], $seen );
		$this->assertFalse( $result->is_success() );
		$this->assertSame( 'Не удалось.', $result->get_message() );
		$this->assertFalse( $tool->takes_claim() );
	}

	public function test_a_tool_has_no_last_run_line_unless_the_plugin_gives_one(): void {
		$this->assertSame( '', $this->tool( [] )->last_run_line( 7 ) );
	}

	public function test_the_last_run_line_names_the_date_and_the_outcome_of_the_account(): void {
		$this->stub_date();
		$tool = $this->tool( [] )->with_last_run(
			static fn ( int $account_id ): array => [
				'time'    => 1803045900,
				'outcome' => 'перенесено товаров: ' . $account_id,
			]
		);

		$this->assertSame( 'Последний запуск: 19.02.2027 14:05 — перенесено товаров: 7', $tool->last_run_line( 7 ) );
	}

	public function test_adding_a_last_run_leaves_the_original_tool_as_it_was(): void {
		$this->stub_date();
		$plain = $this->tool( [] );
		$with  = $plain->with_last_run(
			static fn (): array => [
				'time'    => 1803045900,
				'outcome' => 'готово',
			]
		);

		$this->assertNotSame( $plain, $with );
		$this->assertSame( '', $plain->last_run_line( 7 ) );
	}

	/**
	 * @dataProvider provide_answers_without_a_run
	 *
	 * @param mixed $answer What the plugin's callback gave.
	 */
	public function test_an_answer_without_a_time_and_an_outcome_shows_no_line( $answer ): void {
		$tool = $this->tool( [] )->with_last_run( static fn () => $answer );

		$this->assertSame( '', $tool->last_run_line( 7 ) );
	}

	/**
	 * @return array<string,array{0:mixed}>
	 */
	public static function provide_answers_without_a_run(): array {
		return [
			'never run'     => [ null ],
			'not an array'  => [ 'готово' ],
			'no time'       => [ [ 'outcome' => 'готово' ] ],
			'zero time'     => [ [ 'time' => 0, 'outcome' => 'готово' ] ],
			'no outcome'    => [ [ 'time' => 1803045900 ] ],
			'empty outcome' => [ [ 'time' => 1803045900, 'outcome' => '' ] ],
		];
	}

	public function test_no_account_means_no_question_about_the_last_run(): void {
		$asked = [];
		$tool  = $this->tool( [] )->with_last_run(
			static function ( int $account_id ) use ( &$asked ): ?array {
				$asked[] = $account_id;

				return null;
			}
		);

		$this->assertSame( '', $tool->last_run_line( 0 ) );
		$this->assertSame( [], $asked );
	}

	private function stub_date(): void {
		Functions\when( 'wp_date' )->alias( static fn ( string $format, int $time ): string => gmdate( $format, $time ) );
	}

	/**
	 * A tool with the trailing `create()` arguments given: `[ takes_claim, remote ]`.
	 *
	 * @param array<int,mixed> $flags Arguments after the run callback.
	 */
	private function tool( array $flags ): Tool {
		return Tool::create(
			'rerun',
			'Перенос',
			'Описание',
			'Запустить',
			static fn ( int $account_id ): string => 'plan',
			static fn ( int $account_id ): Tool_Result => Tool_Result::success(),
			...$flags
		);
	}
}
