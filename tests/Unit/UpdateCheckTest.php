<?php
/**
 * Unit tests for the core update-check runner.
 *
 * @package updatronix
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../stubs/update-check.php';
require_once dirname( __DIR__, 2 ) . '/inc/classes/class-updatronix-update-check.php';

/**
 * The runner suppresses core's WordPress.org warning and reports the failure.
 */
final class UpdateCheckTest extends TestCase {
	/**
	 * Resets the filter registry and the stub state.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['_updatronix_filters']           = array();
		$GLOBALS['updatronix_update_check_calls'] = array();
		$GLOBALS['updatronix_update_check_mode']  = 'ok';
		unset( $GLOBALS['updatronix_update_check_url'] );
	}

	/**
	 * Clears the filter registry.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$GLOBALS['_updatronix_filters'] = array();
		unset( $GLOBALS['updatronix_update_check_url'] );

		parent::tearDown();
	}

	/**
	 * A 200 response reports success and runs only the requested check.
	 *
	 * @return void
	 */
	public function test_run_reports_success_for_a_200_response(): void {
		$result = Updatronix_Update_Check::run( array( 'plugin' ) );

		self::assertTrue( $result['ok'] );
		self::assertSame( array(), $result['errors'] );
		self::assertSame( array( 'wp_update_plugins' ), $GLOBALS['updatronix_update_check_calls'] );
	}

	/**
	 * A short-circuited transport error is reported, and core's warning is suppressed.
	 *
	 * @return void
	 */
	public function test_run_reports_a_transport_error_and_suppresses_the_warning(): void {
		$warnings = 0;

		add_action(
			'wp_trigger_error_run',
			static function () use ( &$warnings ): void {
				++$warnings;
			}
		);
		add_filter(
			'pre_http_request',
			static fn() => new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' ),
			10,
			3
		);

		$result = Updatronix_Update_Check::run( array( 'plugin' ) );

		self::assertFalse( $result['ok'] );
		self::assertCount( 1, $result['errors'] );
		self::assertSame( 'http_request_failed', $result['errors'][0]->get_error_code() );
		self::assertSame( 0, $warnings, 'Core warning must be suppressed for a plugin-initiated check.' );
	}

	/**
	 * An HTTP error status is reported, and core's warning is suppressed.
	 *
	 * @return void
	 */
	public function test_run_reports_an_http_error_status_and_suppresses_the_warning(): void {
		$warnings = 0;

		$GLOBALS['updatronix_update_check_mode'] = 'http500';
		add_action(
			'wp_trigger_error_run',
			static function () use ( &$warnings ): void {
				++$warnings;
			}
		);

		$result = Updatronix_Update_Check::run( array( 'plugin' ) );

		self::assertFalse( $result['ok'] );
		self::assertSame( 'updatronix_update_check_http_500', $result['errors'][0]->get_error_code() );
		self::assertSame( 'WordPress.org returned HTTP 500.', $result['errors'][0]->get_error_message() );
		self::assertSame( 0, $warnings );
	}

	/**
	 * A failure from another host is not attributed to WordPress.org.
	 *
	 * @return void
	 */
	public function test_run_ignores_a_transport_error_from_another_host(): void {
		$GLOBALS['updatronix_update_check_url'] = 'https://example.com/update-check';

		add_filter(
			'pre_http_request',
			static fn() => new WP_Error( 'http_request_failed', 'offline' ),
			10,
			3
		);

		$result = Updatronix_Update_Check::run( array( 'plugin' ) );

		self::assertTrue( $result['ok'] );
		self::assertSame( array(), $result['errors'] );
	}

	/**
	 * An empty parts list runs every check.
	 *
	 * @return void
	 */
	public function test_run_with_no_parts_runs_every_check(): void {
		Updatronix_Update_Check::run();

		self::assertSame(
			array(
				'wp_version_check',
				'wp_update_plugins',
				'wp_update_themes',
				'wp_update_translations',
			),
			$GLOBALS['updatronix_update_check_calls']
		);
	}

	/**
	 * Unknown parts are dropped instead of widening the run.
	 *
	 * @return void
	 */
	public function test_run_ignores_unknown_parts(): void {
		Updatronix_Update_Check::run( array( 'plugin', 'nope' ) );

		self::assertSame( array( 'wp_update_plugins' ), $GLOBALS['updatronix_update_check_calls'] );
	}

	/**
	 * The warning filter suppresses each core function.
	 *
	 * @return void
	 */
	public function test_filter_trigger_error_suppresses_each_core_function(): void {
		foreach ( array( 'wp_update_plugins', 'wp_update_themes', 'wp_version_check' ) as $function ) {
			self::assertFalse( Updatronix_Update_Check::filter_trigger_error( true, $function ) );
		}
	}

	/**
	 * The warning filter leaves other warnings untouched.
	 *
	 * @return void
	 */
	public function test_filter_trigger_error_keeps_other_warnings(): void {
		self::assertTrue( Updatronix_Update_Check::filter_trigger_error( true, 'get_plugins' ) );
		self::assertFalse( Updatronix_Update_Check::filter_trigger_error( false, 'get_plugins' ) );
	}

	/**
	 * The failure message is the first captured error.
	 *
	 * @return void
	 */
	public function test_failure_message_returns_the_first_error(): void {
		$result = array(
			'ok'     => false,
			'errors' => array( new WP_Error( 'offline', 'The network is down.' ) ),
		);

		self::assertSame( 'The network is down.', Updatronix_Update_Check::failure_message( $result ) );
	}

	/**
	 * The failure message falls back when no error was captured.
	 *
	 * @return void
	 */
	public function test_failure_message_falls_back_without_an_error(): void {
		self::assertSame(
			'WordPress.org did not respond.',
			Updatronix_Update_Check::failure_message(
				array(
					'ok'     => false,
					'errors' => array(),
				)
			)
		);
	}

	/**
	 * A successful response passes through unchanged.
	 *
	 * @return void
	 */
	public function test_capture_response_returns_the_original_response(): void {
		$response = array( 'response' => array( 'code' => 200 ) );

		self::assertSame(
			$response,
			Updatronix_Update_Check::capture_response(
				$response,
				array(),
				'https://api.wordpress.org/core/version-check/1.7/'
			)
		);
	}

	/**
	 * Returns the runner's callbacks registered for a tag.
	 *
	 * @param string $tag Filter tag.
	 * @return array<int,array{0:mixed,1:int,2:int}>
	 */
	private static function runner_entries( string $tag ): array {
		$entries = $GLOBALS['_updatronix_filters'][ $tag ] ?? array();

		return array_values(
			array_filter(
				$entries,
				static fn( array $entry ): bool => is_array( $entry[0] )
					&& 'Updatronix_Update_Check' === $entry[0][0]
			)
		);
	}

	/**
	 * A 400 response is a failure, not a success at the boundary.
	 *
	 * @return void
	 */
	public function test_run_reports_an_http_400_status(): void {
		$GLOBALS['updatronix_update_check_mode'] = 'http400';

		$result = Updatronix_Update_Check::run( array( 'plugin' ) );

		self::assertFalse( $result['ok'] );
		self::assertSame( 'updatronix_update_check_http_400', $result['errors'][0]->get_error_code() );
	}

	/**
	 * The runner removes every filter it adds.
	 *
	 * @return void
	 */
	public function test_run_removes_its_filters(): void {
		Updatronix_Update_Check::run( array( 'plugin' ) );

		foreach ( array( 'wp_trigger_error_trigger_error', 'pre_http_request', 'http_response' ) as $tag ) {
			self::assertCount( 0, self::runner_entries( $tag ) );
		}
	}

	/**
	 * The runner registers each filter at priority 10 with the right arity.
	 *
	 * @return void
	 */
	public function test_run_registers_its_filters_at_priority_ten(): void {
		$captured = array();

		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$captured ) {
				foreach ( array( 'wp_trigger_error_trigger_error', 'pre_http_request', 'http_response' ) as $tag ) {
					$captured[ $tag ] = self::runner_entries( $tag );
				}

				return $pre;
			},
			5,
			1
		);

		Updatronix_Update_Check::run( array( 'plugin' ) );

		self::assertCount( 1, $captured['wp_trigger_error_trigger_error'] );
		self::assertSame( 10, $captured['wp_trigger_error_trigger_error'][0][1] );
		self::assertSame( 4, $captured['wp_trigger_error_trigger_error'][0][2] );

		self::assertCount( 1, $captured['pre_http_request'] );
		self::assertSame( 10, $captured['pre_http_request'][0][1] );
		self::assertSame( 3, $captured['pre_http_request'][0][2] );

		self::assertCount( 1, $captured['http_response'] );
		self::assertSame( 10, $captured['http_response'][0][1] );
		self::assertSame( 3, $captured['http_response'][0][2] );
	}

	/**
	 * An unknown part alone widens to every check.
	 *
	 * @return void
	 */
	public function test_run_treats_an_unknown_part_as_all_checks(): void {
		Updatronix_Update_Check::run( array( 'nope' ) );

		self::assertSame(
			array(
				'wp_version_check',
				'wp_update_plugins',
				'wp_update_themes',
				'wp_update_translations',
			),
			$GLOBALS['updatronix_update_check_calls']
		);
	}

	/**
	 * A throwing filter still releases the runner's filters.
	 *
	 * @return void
	 */
	public function test_run_removes_its_filters_after_an_exception(): void {
		add_filter(
			'pre_http_request',
			static function () {
				throw new \RuntimeException( 'boom' );
			},
			10,
			3
		);

		$caught = null;

		try {
			Updatronix_Update_Check::run( array( 'plugin' ) );
		} catch ( \RuntimeException $exception ) {
			$caught = $exception;
		}

		self::assertInstanceOf( \RuntimeException::class, $caught, 'Expected the filter exception to bubble.' );
		self::assertSame( 'boom', $caught->getMessage() );

		foreach ( array( 'wp_trigger_error_trigger_error', 'pre_http_request', 'http_response' ) as $tag ) {
			self::assertCount( 0, self::runner_entries( $tag ) );
		}
	}

	/**
	 * A nested run keeps the outer run's earlier errors.
	 *
	 * @return void
	 */
	public function test_nested_run_keeps_the_outer_errors_separate(): void {
		$nested = false;

		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$nested ) {
				unset( $args );

				if ( is_string( $url ) && false !== strpos( $url, 'wp_update_plugins' ) ) {
					return new WP_Error( 'outer_plugin', 'The outer plugin check failed.' );
				}

				if ( is_string( $url ) && false !== strpos( $url, 'wp_update_themes' ) ) {
					if ( ! $nested ) {
						$nested = true;
						Updatronix_Update_Check::run( array( 'theme' ) );
					}

					return new WP_Error( 'outer_theme', 'The outer theme check failed.' );
				}

				return $pre;
			},
			10,
			3
		);

		$result = Updatronix_Update_Check::run( array( 'plugin', 'theme' ) );

		self::assertTrue( $nested );
		self::assertFalse( $result['ok'] );
		self::assertCount( 2, $result['errors'] );
		self::assertSame( 'outer_plugin', $result['errors'][0]->get_error_code() );
		self::assertSame( 'outer_theme', $result['errors'][1]->get_error_code() );
	}
}
