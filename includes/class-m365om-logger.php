<?php
/**
 * Optional debug logging.
 *
 * @package Microsoft_365_OAuth_Mailer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Writes [M365OM] prefixed lines to the PHP error log when debug logging is on,
 * and keeps a capped copy in the database so the Logs tab has something to show.
 *
 * Secrets are never passed in by callers, and a defensive redaction pass runs
 * over every line as a second line of defence.
 */
class M365OM_Logger {

	const OPTION_LOG = 'm365om_log';

	/**
	 * How many entries the Logs tab keeps. Older entries roll off.
	 */
	const MAX_ENTRIES = 200;

	/**
	 * Whether debug logging is enabled in the plugin settings.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return (bool) M365OM_Settings::get( 'debug_logging', false );
	}

	/**
	 * Log a message.
	 *
	 * @param string $message Human readable message. Must not contain secrets.
	 * @param array  $context Optional scalar context values.
	 * @return void
	 */
	public static function log( string $message, array $context = array() ): void {
		if ( ! self::is_enabled() ) {
			return;
		}

		if ( ! empty( $context ) ) {
			$pairs = array();

			foreach ( $context as $key => $value ) {
				if ( is_scalar( $value ) || null === $value ) {
					$pairs[] = sanitize_key( (string) $key ) . '=' . (string) $value;
				}
			}

			if ( $pairs ) {
				$message .= ' [' . implode( ' ', $pairs ) . ']';
			}
		}

		$line = self::redact( $message );

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( '[M365OM] ' . $line );

		self::store( $line );
	}

	/**
	 * Append a line to the in-database ring buffer.
	 *
	 * @param string $line Already redacted line.
	 * @return void
	 */
	private static function store( string $line ): void {
		$entries = self::raw_entries();

		$entries[] = array(
			't' => time(),
			'm' => $line,
		);

		if ( count( $entries ) > self::MAX_ENTRIES ) {
			$entries = array_slice( $entries, -self::MAX_ENTRIES );
		}

		update_option( self::OPTION_LOG, $entries, false );
	}

	/**
	 * Stored entries, oldest first.
	 *
	 * @return array
	 */
	private static function raw_entries(): array {
		$entries = get_option( self::OPTION_LOG, array() );

		return is_array( $entries ) ? $entries : array();
	}

	/**
	 * Stored entries, newest first, for display.
	 *
	 * @return array List of array{time:int,message:string}.
	 */
	public static function get_entries(): array {
		$entries = array_reverse( self::raw_entries() );
		$out     = array();

		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$out[] = array(
				'time'    => (int) ( $entry['t'] ?? 0 ),
				'message' => (string) ( $entry['m'] ?? '' ),
			);
		}

		return $out;
	}

	/**
	 * Number of stored entries.
	 *
	 * @return int
	 */
	public static function count_entries(): int {
		return count( self::raw_entries() );
	}

	/**
	 * Empty the stored log.
	 *
	 * @return void
	 */
	public static function clear(): void {
		delete_option( self::OPTION_LOG );
	}

	/**
	 * Strip anything that looks like a credential out of a log line.
	 *
	 * @param string $message Message.
	 * @return string
	 */
	private static function redact( string $message ): string {
		/*
		 * Only credential-bearing names are matched. A bare "code" is
		 * deliberately not in the list: nothing ever logs an authorization
		 * code, while OAuth error codes such as code=invalid_grant are the
		 * whole point of the log.
		 */
		$names = 'access_token|refresh_token|id_token|authorization_code|client_secret|password|secret|assertion';

		$patterns = array(
			'/(Bearer\s+)[A-Za-z0-9\-\._~\+\/]+=*/i'                   => '$1[redacted]',
			'/((?:' . $names . ')"?\s*[:=]\s*"?)[^"\s,&\]]+/i'          => '$1[redacted]',
			'/\beyJ[A-Za-z0-9\-_]+\.[A-Za-z0-9\-_]+\.[A-Za-z0-9\-_]*/' => '[redacted-jwt]',
		);

		return (string) preg_replace( array_keys( $patterns ), array_values( $patterns ), $message );
	}
}
