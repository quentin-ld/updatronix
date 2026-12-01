<?php

/**
 * Stubs for the core update-check runner unit tests.
 *
 * Simulates WordPress core's transport warning path: the check applies
 * `pre_http_request`, then `http_response`, then asks
 * `wp_trigger_error_trigger_error` whether to warn and fires
 * `wp_trigger_error_run` when it may.
 *
 * @package updatronix
 */

declare(strict_types=1);

if ( ! function_exists( 'is_wp_error' ) ) {
	/**
	 * Stub for the WP_Error check.
	 *
	 * @param mixed $thing Value.
	 * @return bool
	 */
	function is_wp_error( $thing ): bool {
		return $thing instanceof WP_Error;
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	/**
	 * Stub for wp_parse_url().
	 *
	 * @param string $url       URL.
	 * @param int    $component Component constant.
	 * @return array|string|int|false|null
	 */
	function wp_parse_url( string $url, int $component = -1 ) {
		return -1 === $component ? parse_url( $url ) : parse_url( $url, $component );
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	/**
	 * Stub for wp_remote_retrieve_response_code().
	 *
	 * @param mixed $response Response array.
	 * @return int
	 */
	function wp_remote_retrieve_response_code( $response ): int {
		return is_array( $response ) ? (int) ( $response['response']['code'] ?? 0 ) : 0;
	}
}

if ( ! function_exists( 'updatronix_update_check_stub_warn' ) ) {
	/**
	 * Mirror core's warning decision for one check.
	 *
	 * @param string $function Function name.
	 * @return void
	 */
	function updatronix_update_check_stub_warn( string $function ): void {
		$trigger = apply_filters(
			'wp_trigger_error_trigger_error',
			true,
			$function,
			'transport failed',
			E_USER_WARNING
		);

		if ( $trigger ) {
			do_action( 'wp_trigger_error_run', $function, 'transport failed', E_USER_WARNING );
		}
	}
}

if ( ! function_exists( 'updatronix_update_check_stub_run' ) ) {
	/**
	 * Simulate one core update check.
	 *
	 * @param string $function Function name.
	 * @return void
	 */
	function updatronix_update_check_stub_run( string $function ): void {
		$GLOBALS['updatronix_update_check_calls'][] = $function;
		$url = $GLOBALS['updatronix_update_check_url'] ?? ( 'https://api.wordpress.org/' . $function );

		$pre = apply_filters( 'pre_http_request', false, array(), $url );
		if ( is_wp_error( $pre ) ) {
			updatronix_update_check_stub_warn( $function );
			return;
		}

		if ( is_array( $pre ) ) {
			$response = $pre;
		} else {
			$mode     = $GLOBALS['updatronix_update_check_mode'] ?? 'ok';
			$code     = 'http500' === $mode ? 500 : ( 'http400' === $mode ? 400 : 200 );
			$response = array( 'response' => array( 'code' => $code ) );
		}

		$response = apply_filters( 'http_response', $response, array(), $url );
		if ( is_wp_error( $response ) || 400 <= wp_remote_retrieve_response_code( $response ) ) {
			updatronix_update_check_stub_warn( $function );
		}
	}
}

if ( ! function_exists( 'wp_version_check' ) ) {
	/**
	 * Stub for wp_version_check().
	 *
	 * @return void
	 */
	function wp_version_check(): void {
		updatronix_update_check_stub_run( 'wp_version_check' );
	}
}

if ( ! function_exists( 'wp_update_plugins' ) ) {
	/**
	 * Stub for wp_update_plugins().
	 *
	 * @return void
	 */
	function wp_update_plugins(): void {
		updatronix_update_check_stub_run( 'wp_update_plugins' );
	}
}

if ( ! function_exists( 'wp_update_themes' ) ) {
	/**
	 * Stub for wp_update_themes().
	 *
	 * @return void
	 */
	function wp_update_themes(): void {
		updatronix_update_check_stub_run( 'wp_update_themes' );
	}
}

if ( ! function_exists( 'wp_update_translations' ) ) {
	/**
	 * Stub for wp_update_translations().
	 *
	 * @return void
	 */
	function wp_update_translations(): void {
		updatronix_update_check_stub_run( 'wp_update_translations' );
	}
}
