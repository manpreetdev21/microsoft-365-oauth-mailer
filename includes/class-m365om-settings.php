<?php
/**
 * Settings storage, validation and sanitisation.
 *
 * @package Microsoft_365_OAuth_Mailer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Single access point for every option the plugin owns.
 */
class M365OM_Settings {

	const OPTION_SETTINGS   = 'm365om_settings';
	const OPTION_ACCESS     = 'm365om_access_token';
	const OPTION_REFRESH    = 'm365om_refresh_token';
	const OPTION_EXPIRES    = 'm365om_token_expires';
	const OPTION_ACCOUNT    = 'm365om_account';
	const OPTION_AUTH_ERROR = 'm365om_auth_error';

	const OPTION_GROUP = 'm365om_settings_group';

	/**
	 * Runtime cache of the settings array.
	 *
	 * @var array|null
	 */
	private static ?array $cache = null;

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults(): array {
		return array(
			'tenant_id'      => '',
			'client_id'      => '',
			'client_secret'  => '', // Stored encrypted.
			'mailbox'        => '',
			'from_name'      => '',
			'from_email'     => '',
			'save_to_sent'   => 1,
			'debug_logging'  => 0,
			'test_recipient' => '',
		);
	}

	/**
	 * All settings, merged over the defaults.
	 *
	 * @return array
	 */
	public static function all(): array {
		if ( null === self::$cache ) {
			$stored = get_option( self::OPTION_SETTINGS, array() );

			if ( ! is_array( $stored ) ) {
				$stored = array();
			}

			self::$cache = array_merge( self::defaults(), $stored );
		}

		return self::$cache;
	}

	/**
	 * Read one setting.
	 *
	 * @param string $key      Setting key.
	 * @param mixed  $fallback Value returned when the key is unknown.
	 * @return mixed
	 */
	public static function get( string $key, $fallback = null ) {
		$all = self::all();

		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/**
	 * Persist a partial settings update.
	 *
	 * @param array $values Key => value pairs.
	 * @return void
	 */
	public static function update( array $values ): void {
		$settings = array_merge( self::all(), $values );

		update_option( self::OPTION_SETTINGS, $settings, false );
		self::$cache = $settings;
	}

	/**
	 * Forget the runtime cache (used after external writes).
	 *
	 * @return void
	 */
	public static function flush_cache(): void {
		self::$cache = null;
	}

	/**
	 * The decrypted client secret.
	 *
	 * @return string Empty string when unset or undecryptable.
	 */
	public static function get_client_secret(): string {
		$stored = (string) self::get( 'client_secret', '' );

		if ( '' === $stored ) {
			return '';
		}

		$plain = M365OM_Crypto::decrypt( $stored );

		if ( false === $plain ) {
			M365OM_Logger::log( 'Stored client secret could not be decrypted. Re-enter it in the settings.' );

			return '';
		}

		return (string) $plain;
	}

	/**
	 * Whether a client secret is on file (without revealing it).
	 *
	 * @return bool
	 */
	public static function has_client_secret(): bool {
		return '' !== (string) self::get( 'client_secret', '' );
	}

	/**
	 * Whether the Entra application details are complete.
	 *
	 * @return bool
	 */
	public static function is_configured(): bool {
		return '' !== (string) self::get( 'tenant_id', '' )
			&& '' !== (string) self::get( 'client_id', '' )
			&& self::has_client_secret();
	}

	/**
	 * Whether a usable Microsoft 365 connection exists.
	 *
	 * @return bool
	 */
	public static function is_connected(): bool {
		if ( ! self::is_configured() ) {
			return false;
		}

		if ( '' !== self::get_auth_error() ) {
			return false;
		}

		return '' !== (string) get_option( self::OPTION_REFRESH, '' );
	}

	/**
	 * Connected account details.
	 *
	 * @return array
	 */
	public static function get_account(): array {
		$account = get_option( self::OPTION_ACCOUNT, array() );

		if ( ! is_array( $account ) ) {
			$account = array();
		}

		return array_merge(
			array(
				'display_name' => '',
				'email'        => '',
				'connected_at' => 0,
			),
			$account
		);
	}

	/**
	 * Store connected account details.
	 *
	 * @param array $account Account fields.
	 * @return void
	 */
	public static function set_account( array $account ): void {
		update_option(
			self::OPTION_ACCOUNT,
			array(
				'display_name' => sanitize_text_field( (string) ( $account['display_name'] ?? '' ) ),
				'email'        => sanitize_email( (string) ( $account['email'] ?? '' ) ),
				'connected_at' => (int) ( $account['connected_at'] ?? time() ),
			),
			false
		);
	}

	/**
	 * Current authentication error message, if any.
	 *
	 * @return string
	 */
	public static function get_auth_error(): string {
		return (string) get_option( self::OPTION_AUTH_ERROR, '' );
	}

	/**
	 * Record an authentication error that requires reconnecting.
	 *
	 * @param string $message Admin facing message.
	 * @return void
	 */
	public static function set_auth_error( string $message ): void {
		update_option( self::OPTION_AUTH_ERROR, sanitize_text_field( $message ), false );
	}

	/**
	 * Clear the authentication error.
	 *
	 * @return void
	 */
	public static function clear_auth_error(): void {
		delete_option( self::OPTION_AUTH_ERROR );
	}

	/**
	 * Register the option with the Settings API.
	 *
	 * @return void
	 */
	public static function register(): void {
		register_setting(
			self::OPTION_GROUP,
			self::OPTION_SETTINGS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	/**
	 * Sanitise submitted settings.
	 *
	 * The client secret field is write-only: an empty submission keeps the
	 * stored value, a non-empty submission replaces it (encrypted).
	 *
	 * @param mixed $input Raw submitted values.
	 * @return array
	 */
	public static function sanitize( $input ): array {
		$existing = self::all();
		$input    = is_array( $input ) ? $input : array();
		$clean    = $existing;

		$clean['tenant_id'] = self::sanitize_tenant( (string) ( $input['tenant_id'] ?? '' ) );
		$clean['client_id'] = self::sanitize_guid( (string) ( $input['client_id'] ?? '' ) );

		if ( isset( $input['tenant_id'] ) && '' !== trim( (string) $input['tenant_id'] ) && '' === $clean['tenant_id'] ) {
			add_settings_error(
				self::OPTION_SETTINGS,
				'm365om_tenant_id',
				__( 'The Tenant ID must be a directory (tenant) GUID, a verified domain such as contoso.onmicrosoft.com, or one of: common, organizations, consumers.', 'microsoft-365-oauth-mailer' )
			);
			$clean['tenant_id'] = $existing['tenant_id'];
		}

		if ( isset( $input['client_id'] ) && '' !== trim( (string) $input['client_id'] ) && '' === $clean['client_id'] ) {
			add_settings_error(
				self::OPTION_SETTINGS,
				'm365om_client_id',
				__( 'The Application (client) ID must be a GUID, for example 11111111-2222-3333-4444-555555555555.', 'microsoft-365-oauth-mailer' )
			);
			$clean['client_id'] = $existing['client_id'];
		}

		// Write-only secret handling.
		$submitted_secret = isset( $input['client_secret'] ) ? trim( (string) $input['client_secret'] ) : '';

		// Guard against a second sanitisation pass re-encrypting our own ciphertext.
		if ( str_starts_with( $submitted_secret, 'm365om.' ) ) {
			$clean['client_secret'] = $submitted_secret;
			$submitted_secret       = '';
		}

		if ( '' !== $submitted_secret ) {
			$encrypted = M365OM_Crypto::encrypt( $submitted_secret );

			if ( false === $encrypted ) {
				add_settings_error(
					self::OPTION_SETTINGS,
					'm365om_client_secret',
					__( 'The client secret could not be encrypted. This server needs either the Sodium extension or OpenSSL with AES-256-GCM support.', 'microsoft-365-oauth-mailer' )
				);
			} else {
				$clean['client_secret'] = $encrypted;
			}
		}

		if ( ! empty( $input['clear_client_secret'] ) ) {
			$clean['client_secret'] = '';
		}

		$mailbox          = sanitize_text_field( (string) ( $input['mailbox'] ?? '' ) );
		$clean['mailbox'] = ( '' === $mailbox || is_email( $mailbox ) ) ? $mailbox : '';

		if ( '' !== $mailbox && '' === $clean['mailbox'] ) {
			add_settings_error(
				self::OPTION_SETTINGS,
				'm365om_mailbox',
				__( 'The mailbox must be a valid email address.', 'microsoft-365-oauth-mailer' )
			);
		}

		$clean['from_name'] = sanitize_text_field( (string) ( $input['from_name'] ?? '' ) );

		$from_email          = sanitize_email( (string) ( $input['from_email'] ?? '' ) );
		$clean['from_email'] = ( '' !== $from_email && is_email( $from_email ) ) ? $from_email : '';

		$test_recipient          = sanitize_email( (string) ( $input['test_recipient'] ?? '' ) );
		$clean['test_recipient'] = ( '' !== $test_recipient && is_email( $test_recipient ) ) ? $test_recipient : '';

		$clean['save_to_sent']  = empty( $input['save_to_sent'] ) ? 0 : 1;
		$clean['debug_logging'] = empty( $input['debug_logging'] ) ? 0 : 1;

		self::$cache = null;

		return $clean;
	}

	/**
	 * Validate a tenant identifier.
	 *
	 * @param string $value Raw value.
	 * @return string Empty string when invalid.
	 */
	public static function sanitize_tenant( string $value ): string {
		$value = strtolower( trim( sanitize_text_field( $value ) ) );

		if ( '' === $value ) {
			return '';
		}

		if ( in_array( $value, array( 'common', 'organizations', 'consumers' ), true ) ) {
			return $value;
		}

		if ( preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value ) ) {
			return $value;
		}

		// Verified domain, e.g. contoso.onmicrosoft.com.
		if ( preg_match( '/^(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/', $value ) ) {
			return $value;
		}

		return '';
	}

	/**
	 * Validate a GUID.
	 *
	 * @param string $value Raw value.
	 * @return string Empty string when invalid.
	 */
	public static function sanitize_guid( string $value ): string {
		$value = strtolower( trim( sanitize_text_field( $value ) ) );

		return preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value ) ? $value : '';
	}
}
