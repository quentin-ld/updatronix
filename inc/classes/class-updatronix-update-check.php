<?php
/**
 * Runs core update checks that the plugin initiates.
 *
 * @package updatronix
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs core update checks with scoped diagnostics.
 *
 * WordPress raises a developer warning from wp_update_plugins(),
 * wp_update_themes() and wp_version_check() when the HTTPS request to
 * WordPress.org fails. With WP_DEBUG on, that warning is printed into the
 * current response: it pollutes an admin page and corrupts the JSON body of a
 * REST endpoint. This runner suppresses that one warning for the duration of a
 * check the plugin started, and reports the transport failure to the caller.
 *
 * Only the three core function names are matched. Any other developer warning
 * raised during the window still reaches the site owner.
 *
 * @since 2.0.2
 */
final class Updatronix_Update_Check {

	/**
	 * Core functions whose WordPress.org transport warning is suppressed.
	 *
	 * @var array<int,string>
	 */
	private const CORE_FUNCTIONS = array(
		'wp_update_plugins',
		'wp_update_themes',
		'wp_version_check',
	);

	/**
	 * Checks this runner can execute.
	 *
	 * @var array<int,string>
	 */
	private const PARTS = array( 'core', 'plugin', 'theme', 'translations' );

	/**
	 * WordPress.org host used by every update-check endpoint.
	 */
	private const HOST = 'api.wordpress.org';

	/**
	 * Transport failures captured for each active run.
	 *
	 * A stack, so a check started from inside another check keeps its own
	 * result instead of replacing the outer one.
	 *
	 * @var array<int, array<int, \WP_Error>>
	 */
	private static $error_frames = array();

	/**
	 * Run the requested checks.
	 *
	 * @param array<int,string> $parts Subset of core, plugin, theme and translations. Empty runs all.
	 * @return array{ok:bool,errors:array<int,\WP_Error>}
	 */
	public static function run( array $parts = array() ): array {
		$parts = array_values( array_intersect( self::PARTS, $parts ) ); // counterfactual: equivalent array_values( -> array_filter( — PARTS holds only non-empty strings, so array_filter keeps every intersected value; only the keys differ and the result is read via in_array() and === array(), which ignore keys.
		if ( array() === $parts ) {
			$parts = self::PARTS;
		}

		$errors               = array();
		self::$error_frames[] = array();

		add_filter( 'wp_trigger_error_trigger_error', array( self::class, 'filter_trigger_error' ), 10, 4 );
		add_filter( 'pre_http_request', array( self::class, 'capture_request' ), 10, 3 );
		add_filter( 'http_response', array( self::class, 'capture_response' ), 10, 3 );

		try {
			if ( in_array( 'core', $parts, true ) ) { // counterfactual: equivalent true -> false — $parts only holds members of PARTS (non-numeric strings), so loose and strict in_array agree.
				self::run_core();
			}
			if ( in_array( 'plugin', $parts, true ) ) { // counterfactual: equivalent true -> false — $parts only holds members of PARTS (non-numeric strings), so loose and strict in_array agree.
				self::run_plugins();
			}
			if ( in_array( 'theme', $parts, true ) ) { // counterfactual: equivalent true -> false — $parts only holds members of PARTS (non-numeric strings), so loose and strict in_array agree.
				self::run_themes();
			}
			if ( in_array( 'translations', $parts, true ) ) { // counterfactual: equivalent true -> false — $parts only holds members of PARTS (non-numeric strings), so loose and strict in_array agree.
				self::run_translations();
			}
		} finally {
			remove_filter( 'wp_trigger_error_trigger_error', array( self::class, 'filter_trigger_error' ), 10 );
			remove_filter( 'pre_http_request', array( self::class, 'capture_request' ), 10 );
			remove_filter( 'http_response', array( self::class, 'capture_response' ), 10 );
			$errors = array_pop( self::$error_frames );
		}

		$errors = is_array( $errors ) ? $errors : array();

		return array(
			'ok'     => array() === $errors,
			'errors' => $errors,
		);
	}

	/**
	 * Human-readable reason for a failed run.
	 *
	 * @param array{ok:bool,errors:array<int,\WP_Error>} $result Result from run().
	 * @return string
	 */
	public static function failure_message( array $result ): string {
		$error = reset( $result['errors'] );

		return $error instanceof \WP_Error
			? $error->get_error_message()
			: __( 'WordPress.org did not respond.', 'updatronix' );
	}

	/**
	 * Suppress core's WordPress.org transport warning for the listed functions.
	 *
	 * The `wp_trigger_error_trigger_error` filter ships with WordPress 7.0. On
	 * older versions the filter is never applied, so registering it is inert
	 * rather than fatal.
	 *
	 * @param bool   $trigger       Whether WordPress should raise the error.
	 * @param string $function_name Function that raised it.
	 * @param string $message       Message.
	 * @param int    $error_level   Error level.
	 * @return bool
	 */
	public static function filter_trigger_error( $trigger, $function_name, $message = '', $error_level = E_USER_NOTICE ): bool {
		unset( $message, $error_level );

		if ( in_array( (string) $function_name, self::CORE_FUNCTIONS, true ) ) { // counterfactual: equivalent true -> false — CORE_FUNCTIONS holds no numeric string, so loose in_array agrees with strict for every (string) $function_name.
			return false;
		}

		return (bool) $trigger; // counterfactual: equivalent (bool) -> (int) — no strict_types in this file and the : bool return type coerces, so (int) $trigger is indistinguishable from (bool) $trigger for the filter's bool contract.
	}

	/**
	 * Record a short-circuited WordPress.org request that returned an error.
	 *
	 * A `pre_http_request` filter can return a WP_Error before the transport
	 * runs, in which case `http_response` never fires.
	 *
	 * @param mixed               $pre  Short-circuit value.
	 * @param array<string,mixed> $args Request arguments.
	 * @param string              $url  Request URL.
	 * @return mixed Unchanged short-circuit value.
	 */
	public static function capture_request( $pre, $args, $url ) {
		unset( $args );

		if ( $pre instanceof \WP_Error && self::is_update_endpoint( (string) $url ) ) {
			self::push_error( $pre );
		}

		return $pre;
	}

	/**
	 * Record a WordPress.org transport failure.
	 *
	 * @param array<string,mixed>|\WP_Error $response HTTP response or error.
	 * @param array<string,mixed>           $args     Request arguments.
	 * @param string                        $url      Request URL.
	 * @return array<string,mixed>|\WP_Error Unchanged response.
	 */
	public static function capture_response( $response, $args, $url ) {
		unset( $args );

		if ( ! self::is_update_endpoint( (string) $url ) ) {
			return $response;
		}

		$error = self::error_from_response( $response );
		if ( $error instanceof \WP_Error ) {
			self::push_error( $error );
		}

		return $response;
	}

	/**
	 * Append one captured error to the innermost active run.
	 *
	 * @param \WP_Error $error Transport error.
	 * @return void
	 */
	private static function push_error( \WP_Error $error ): void {
		$index = array_key_last( self::$error_frames );

		if ( null === $index ) {
			return;
		}

		self::$error_frames[ $index ][] = $error;
	}

	/**
	 * Run the core version check.
	 *
	 * @return void
	 */
	private static function run_core(): void {
		if ( ! function_exists( 'wp_version_check' ) ) {
			$path = ABSPATH . 'wp-includes/update.php';
			if ( is_file( $path ) ) {
				require_once $path;
			}
		}
		if ( function_exists( 'wp_version_check' ) ) {
			wp_version_check();
		}
	}

	/**
	 * Run the plugin update check.
	 *
	 * @return void
	 */
	private static function run_plugins(): void {
		if ( ! function_exists( 'wp_update_plugins' ) ) {
			$path = ABSPATH . 'wp-admin/includes/update.php';
			if ( is_file( $path ) ) {
				require_once $path;
			}
		}
		if ( function_exists( 'wp_update_plugins' ) ) {
			wp_update_plugins();
		}
	}

	/**
	 * Run the theme update check.
	 *
	 * @return void
	 */
	private static function run_themes(): void {
		if ( ! function_exists( 'wp_update_themes' ) ) {
			$path = ABSPATH . 'wp-admin/includes/update.php';
			if ( is_file( $path ) ) {
				require_once $path;
			}
		}
		if ( function_exists( 'wp_update_themes' ) ) {
			wp_update_themes();
		}
	}

	/**
	 * Run the translation update check when the core function exists.
	 *
	 * @return void
	 */
	private static function run_translations(): void {
		if ( ! function_exists( 'wp_update_translations' ) ) {
			$path = ABSPATH . 'wp-admin/includes/update.php';
			if ( is_file( $path ) ) {
				require_once $path;
			}
		}
		if ( function_exists( 'wp_update_translations' ) ) {
			wp_update_translations();
		}
	}

	/**
	 * Whether a URL points at the WordPress.org update API.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function is_update_endpoint( string $url ): bool {
		$host = wp_parse_url( $url, PHP_URL_HOST );

		return self::HOST === (string) $host;
	}

	/**
	 * Turn a response into a WP_Error when the request did not succeed.
	 *
	 * @param array<string,mixed>|\WP_Error $response HTTP response or error.
	 * @return \WP_Error|null
	 */
	private static function error_from_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response ); // counterfactual: equivalent (int) -> (string) — wp_remote_retrieve_response_code() returns int|'', and '' < 400 is true both as 0 and as a non-numeric string, so the branch below agrees.
		if ( $code < 400 ) {
			return null;
		}

		return new \WP_Error(
			'updatronix_update_check_http_' . $code,
			sprintf(
				/* translators: %d: HTTP status code returned by WordPress.org. */
				__( 'WordPress.org returned HTTP %d.', 'updatronix' ),
				$code
			)
		);
	}
}
