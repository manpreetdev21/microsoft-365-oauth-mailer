<?php
/**
 * Microsoft Entra ID (Azure AD) OAuth 2.0 authorization code flow.
 *
 * @package Microsoft_365_OAuth_Mailer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles connect, callback, disconnect and token lifecycle.
 */
class M365OM_OAuth {

	const AUTHORITY = 'https://login.microsoftonline.com';

	/**
	 * Delegated scopes requested at consent time.
	 *
	 * openid/profile/email identify the signing-in account, offline_access
	 * yields a refresh token and Mail.Send is the only Graph permission needed
	 * for /me/sendMail.
	 */
	const SCOPES = 'openid profile email offline_access https://graph.microsoft.com/Mail.Send';

	const STATE_PREFIX = 'm365om_state_';
	const STATE_TTL    = 600; // 10 minutes.

	/**
	 * Guard so a single request never refreshes more than once per attempt.
	 *
	 * @var bool
	 */
	private static bool $refresh_attempted = false;

	/**
	 * Register endpoints.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_post_m365om_connect', array( $this, 'handle_connect' ) );
		add_action( 'admin_post_m365om_oauth_callback', array( $this, 'handle_callback' ) );
		add_action( 'admin_post_nopriv_m365om_oauth_callback', array( $this, 'handle_callback_logged_out' ) );
		add_action( 'admin_post_m365om_disconnect', array( $this, 'handle_disconnect' ) );
	}

	/**
	 * The OAuth redirect URI for this site.
	 *
	 * @return string
	 */
	public static function get_redirect_uri(): string {
		return add_query_arg( 'action', 'm365om_oauth_callback', admin_url( 'admin-post.php' ) );
	}

	/**
	 * URL of one of the plugin's admin pages.
	 *
	 * @param array $args Extra query args. Pass 'page' to target a sub-page.
	 * @return string
	 */
	public static function settings_url( array $args = array() ): string {
		$page = isset( $args['page'] ) ? sanitize_key( (string) $args['page'] ) : M365OM_Admin::PAGE_SLUG;

		unset( $args['page'] );

		return add_query_arg(
			array_merge( array( 'page' => $page ), $args ),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Authority base for the configured tenant.
	 *
	 * @return string
	 */
	private static function authority(): string {
		$tenant = M365OM_Settings::sanitize_tenant( (string) M365OM_Settings::get( 'tenant_id', '' ) );

		if ( '' === $tenant ) {
			$tenant = 'common';
		}

		return self::AUTHORITY . '/' . rawurlencode( $tenant ) . '/oauth2/v2.0';
	}

	/**
	 * Start the authorization code flow.
	 *
	 * @return void
	 */
	public function handle_connect(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to connect Microsoft 365.', 'microsoft-365-oauth-mailer' ), 403 );
		}

		check_admin_referer( 'm365om_connect' );

		if ( ! M365OM_Settings::is_configured() ) {
			self::redirect_with_notice( 'error', __( 'Enter the Tenant ID, Application (client) ID and Client Secret before connecting.', 'microsoft-365-oauth-mailer' ) );
		}

		if ( ! M365OM_Crypto::is_available() ) {
			self::redirect_with_notice( 'error', __( 'This server cannot encrypt tokens. Enable the Sodium extension or OpenSSL with AES-256-GCM.', 'microsoft-365-oauth-mailer' ) );
		}

		$state = bin2hex( random_bytes( 32 ) );

		set_transient(
			self::STATE_PREFIX . $state,
			array(
				'user_id'    => get_current_user_id(),
				'created_at' => time(),
			),
			self::STATE_TTL
		);

		$url = add_query_arg(
			array(
				'client_id'     => rawurlencode( (string) M365OM_Settings::get( 'client_id', '' ) ),
				'response_type' => 'code',
				'redirect_uri'  => rawurlencode( self::get_redirect_uri() ),
				'response_mode' => 'query',
				'scope'         => rawurlencode( self::SCOPES ),
				'state'         => rawurlencode( $state ),
				'prompt'        => 'select_account',
			),
			self::authority() . '/authorize'
		);

		M365OM_Logger::log( 'Starting OAuth authorization request.', array( 'user' => get_current_user_id() ) );

		// External host: wp_redirect(), not wp_safe_redirect().
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * Handle the redirect back from Microsoft.
	 *
	 * @return void
	 */
	public function handle_callback(): void {
		if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to complete this connection.', 'microsoft-365-oauth-mailer' ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The OAuth state parameter is the CSRF token here and is validated below.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';

		if ( '' === $state || ! preg_match( '/^[0-9a-f]{64}$/', $state ) ) {
			M365OM_Logger::log( 'OAuth callback rejected: missing or malformed state.' );
			self::redirect_with_notice( 'error', __( 'The Microsoft sign-in response was rejected because the security token was missing or malformed. Please try connecting again.', 'microsoft-365-oauth-mailer' ) );
		}

		$stored = get_transient( self::STATE_PREFIX . $state );

		// One-time use: consume it whatever happens next.
		delete_transient( self::STATE_PREFIX . $state );

		if ( ! is_array( $stored ) || empty( $stored['user_id'] ) ) {
			M365OM_Logger::log( 'OAuth callback rejected: unknown or expired state.' );
			self::redirect_with_notice( 'error', __( 'The Microsoft sign-in request expired or was already used. Please click Connect Microsoft 365 again.', 'microsoft-365-oauth-mailer' ) );
		}

		if ( (int) $stored['user_id'] !== get_current_user_id() ) {
			M365OM_Logger::log( 'OAuth callback rejected: state belongs to a different user.' );
			self::redirect_with_notice( 'error', __( 'The Microsoft sign-in request was started by a different WordPress user. Please start the connection again.', 'microsoft-365-oauth-mailer' ) );
		}

		if ( isset( $stored['created_at'] ) && ( time() - (int) $stored['created_at'] ) > self::STATE_TTL ) {
			M365OM_Logger::log( 'OAuth callback rejected: state expired.' );
			self::redirect_with_notice( 'error', __( 'The Microsoft sign-in request expired. Please connect again.', 'microsoft-365-oauth-mailer' ) );
		}

		if ( isset( $_GET['error'] ) ) {
			$error = sanitize_text_field( wp_unslash( $_GET['error'] ) );
			M365OM_Logger::log( 'OAuth consent failed.', array( 'error' => $error ) );

			if ( 'access_denied' === $error ) {
				self::redirect_with_notice( 'error', __( 'Sign-in was cancelled or consent was denied. Microsoft 365 was not connected.', 'microsoft-365-oauth-mailer' ) );
			}

			self::redirect_with_notice(
				'error',
				sprintf(
					/* translators: %s: Microsoft error code. */
					__( 'Microsoft returned an error during sign-in: %s. Check the readme troubleshooting section for this code.', 'microsoft-365-oauth-mailer' ),
					$error
				)
			);
		}

		$code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( '' === $code ) {
			self::redirect_with_notice( 'error', __( 'Microsoft did not return an authorization code. Please try connecting again.', 'microsoft-365-oauth-mailer' ) );
		}

		$result = $this->exchange_code( $code );

		if ( is_wp_error( $result ) ) {
			self::redirect_with_notice( 'error', $result->get_error_message() );
		}

		self::redirect_with_notice( 'success', __( 'Microsoft 365 connected successfully.', 'microsoft-365-oauth-mailer' ) );
	}

	/**
	 * The WordPress session was lost during the Microsoft round trip.
	 *
	 * Never process the callback anonymously; send the administrator back to
	 * log in and start again.
	 *
	 * @return void
	 */
	public function handle_callback_logged_out(): void {
		M365OM_Logger::log( 'OAuth callback received without a WordPress session.' );

		wp_die(
			esc_html__( 'Your WordPress session expired while you were signing in to Microsoft. Log in to WordPress again and restart the connection from the M365 Mailer menu.', 'microsoft-365-oauth-mailer' ),
			esc_html__( 'Session expired', 'microsoft-365-oauth-mailer' ),
			array( 'response' => 403 )
		);
	}

	/**
	 * Disconnect and delete stored tokens.
	 *
	 * @return void
	 */
	public function handle_disconnect(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to disconnect Microsoft 365.', 'microsoft-365-oauth-mailer' ), 403 );
		}

		check_admin_referer( 'm365om_disconnect' );

		self::disconnect();

		M365OM_Logger::log( 'Microsoft 365 disconnected by administrator.' );
		self::redirect_with_notice( 'success', __( 'Microsoft 365 has been disconnected. WordPress will use its default mail transport until you reconnect.', 'microsoft-365-oauth-mailer' ) );
	}

	/**
	 * Exchange an authorization code for tokens.
	 *
	 * @param string $code Authorization code.
	 * @return true|WP_Error
	 */
	public function exchange_code( string $code ) {
		$response = $this->token_request(
			array(
				'grant_type'   => 'authorization_code',
				'code'         => $code,
				'redirect_uri' => self::get_redirect_uri(),
				'scope'        => self::SCOPES,
			)
		);

		if ( is_wp_error( $response ) ) {
			M365OM_Logger::log( 'Authorization code exchange failed.', array( 'code' => $response->get_error_code() ) );

			return $response;
		}

		$this->store_tokens( $response );
		M365OM_Settings::clear_auth_error();

		$account = $this->account_from_id_token( (string) ( $response['id_token'] ?? '' ) );

		if ( '' === $account['email'] ) {
			// Fall back to Graph only if the id_token did not identify the account.
			$account['email'] = (string) M365OM_Settings::get( 'mailbox', '' );
		}

		M365OM_Settings::set_account(
			array(
				'display_name' => $account['name'],
				'email'        => $account['email'],
				'connected_at' => time(),
			)
		);

		if ( '' === (string) M365OM_Settings::get( 'mailbox', '' ) && '' !== $account['email'] ) {
			M365OM_Settings::update( array( 'mailbox' => $account['email'] ) );
		}

		M365OM_Logger::log( 'OAuth connection established.' );

		return true;
	}

	/**
	 * A valid access token, refreshing when required.
	 *
	 * @return string|WP_Error
	 */
	public function get_access_token() {
		if ( ! M365OM_Settings::is_configured() ) {
			return new WP_Error( 'm365om_not_configured', __( 'Microsoft 365 OAuth Mailer is not configured.', 'microsoft-365-oauth-mailer' ) );
		}

		$auth_error = M365OM_Settings::get_auth_error();

		if ( '' !== $auth_error ) {
			return new WP_Error( 'm365om_auth_error', $auth_error );
		}

		$expires = (int) get_option( M365OM_Settings::OPTION_EXPIRES, 0 );
		$stored  = (string) get_option( M365OM_Settings::OPTION_ACCESS, '' );

		if ( '' !== $stored && $expires > ( time() + 120 ) ) {
			$token = M365OM_Crypto::decrypt( $stored );

			if ( is_string( $token ) && '' !== $token ) {
				return $token;
			}

			M365OM_Logger::log( 'Stored access token could not be decrypted; refreshing.' );
		}

		return $this->refresh_access_token();
	}

	/**
	 * Force a refresh of the access token.
	 *
	 * @return string|WP_Error
	 */
	public function refresh_access_token() {
		$stored_refresh = (string) get_option( M365OM_Settings::OPTION_REFRESH, '' );

		if ( '' === $stored_refresh ) {
			return new WP_Error( 'm365om_not_connected', __( 'Microsoft 365 is not connected.', 'microsoft-365-oauth-mailer' ) );
		}

		$refresh_token = M365OM_Crypto::decrypt( $stored_refresh );

		if ( ! is_string( $refresh_token ) || '' === $refresh_token ) {
			$this->fail_permanently( __( 'The stored Microsoft refresh token could not be decrypted. Reconnect Microsoft 365.', 'microsoft-365-oauth-mailer' ) );

			return new WP_Error( 'm365om_token_unreadable', M365OM_Settings::get_auth_error() );
		}

		$response = $this->token_request(
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $refresh_token,
				'scope'         => self::SCOPES,
			)
		);

		if ( is_wp_error( $response ) ) {
			$code = $response->get_error_code();

			M365OM_Logger::log( 'Token refresh failed.', array( 'code' => $code ) );

			// Permanent failures: stop retrying and require a reconnect.
			$permanent = array(
				'invalid_grant',
				'invalid_client',
				'unauthorized_client',
				'interaction_required',
				'consent_required',
				'invalid_request',
			);

			if ( in_array( $code, $permanent, true ) ) {
				$this->fail_permanently( $response->get_error_message() );
			}

			return $response;
		}

		$this->store_tokens( $response );
		M365OM_Settings::clear_auth_error();

		$token = M365OM_Crypto::decrypt( (string) get_option( M365OM_Settings::OPTION_ACCESS, '' ) );

		if ( ! is_string( $token ) || '' === $token ) {
			return new WP_Error( 'm365om_token_unreadable', __( 'The refreshed access token could not be read back from storage.', 'microsoft-365-oauth-mailer' ) );
		}

		M365OM_Logger::log( 'Access token refreshed successfully.' );

		return $token;
	}

	/**
	 * Whether this request already tried a refresh-and-retry.
	 *
	 * @return bool
	 */
	public static function refresh_attempted(): bool {
		return self::$refresh_attempted;
	}

	/**
	 * Mark that this request has used its single refresh-and-retry.
	 *
	 * @return void
	 */
	public static function mark_refresh_attempted(): void {
		self::$refresh_attempted = true;
	}

	/**
	 * Reset the per-request retry guard.
	 *
	 * @return void
	 */
	public static function reset_refresh_guard(): void {
		self::$refresh_attempted = false;
	}

	/**
	 * Record a permanent authentication failure and drop the dead tokens.
	 *
	 * @param string $message Admin facing message.
	 * @return void
	 */
	private function fail_permanently( string $message ): void {
		delete_option( M365OM_Settings::OPTION_ACCESS );
		delete_option( M365OM_Settings::OPTION_REFRESH );
		delete_option( M365OM_Settings::OPTION_EXPIRES );

		M365OM_Settings::set_auth_error(
			$message . ' ' . __( 'Reconnect Microsoft 365 in the M365 Mailer menu.', 'microsoft-365-oauth-mailer' )
		);
	}

	/**
	 * Remove every stored credential for the connection.
	 *
	 * @return void
	 */
	public static function disconnect(): void {
		delete_option( M365OM_Settings::OPTION_ACCESS );
		delete_option( M365OM_Settings::OPTION_REFRESH );
		delete_option( M365OM_Settings::OPTION_EXPIRES );
		delete_option( M365OM_Settings::OPTION_ACCOUNT );
		M365OM_Settings::clear_auth_error();
		self::purge_state_transients();
	}

	/**
	 * POST to the token endpoint.
	 *
	 * @param array $body Grant specific parameters.
	 * @return array|WP_Error Decoded token response.
	 */
	private function token_request( array $body ) {
		$client_secret = M365OM_Settings::get_client_secret();

		if ( '' === $client_secret ) {
			return new WP_Error( 'invalid_client', __( 'The client secret is missing or could not be decrypted. Re-enter it in the plugin settings.', 'microsoft-365-oauth-mailer' ) );
		}

		$body = array_merge(
			$body,
			array(
				'client_id'     => (string) M365OM_Settings::get( 'client_id', '' ),
				'client_secret' => $client_secret,
			)
		);

		$response = wp_safe_remote_post(
			self::authority() . '/token',
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type' => 'application/x-www-form-urlencoded',
					'Accept'       => 'application/json',
				),
				'body'        => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'http_failure',
				sprintf(
					/* translators: %s: HTTP error message. */
					__( 'Could not reach the Microsoft token endpoint: %s', 'microsoft-365-oauth-mailer' ),
					$response->get_error_message()
				)
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $data ) ) {
			return new WP_Error(
				'invalid_response',
				sprintf(
					/* translators: %d: HTTP status code. */
					__( 'Microsoft returned an unreadable token response (HTTP %d).', 'microsoft-365-oauth-mailer' ),
					$status
				)
			);
		}

		if ( 200 !== $status || empty( $data['access_token'] ) ) {
			$error = isset( $data['error'] ) ? sanitize_key( (string) $data['error'] ) : 'token_error';
			$codes = '';

			if ( ! empty( $data['error_codes'] ) && is_array( $data['error_codes'] ) ) {
				$codes = implode( ',', array_map( 'absint', $data['error_codes'] ) );
			}

			$aadsts = '';

			if ( ! empty( $data['error_description'] ) && preg_match( '/AADSTS\d+/', (string) $data['error_description'], $m ) ) {
				$aadsts = $m[0];
			}

			M365OM_Logger::log(
				'Token endpoint error.',
				array(
					'status' => $status,
					'error'  => $error,
					'aadsts' => $aadsts,
					'codes'  => $codes,
				)
			);

			return new WP_Error( $error, self::describe_oauth_error( $error, $aadsts, $status ) );
		}

		return $data;
	}

	/**
	 * Turn an OAuth error code into a useful admin message.
	 *
	 * Microsoft's raw error_description is deliberately not echoed to the
	 * browser; the AADSTS code alone is enough to look the failure up.
	 *
	 * @param string $error  OAuth error code.
	 * @param string $aadsts AADSTS code, if present.
	 * @param int    $status HTTP status.
	 * @return string
	 */
	private static function describe_oauth_error( string $error, string $aadsts, int $status ): string {
		$messages = array(
			'invalid_client'        => __( 'Microsoft rejected the application credentials (invalid_client). Check the Application (client) ID and make sure you pasted the client secret VALUE, not the Secret ID, and that it has not expired.', 'microsoft-365-oauth-mailer' ),
			'unauthorized_client'   => __( 'This application is not authorised to use this grant type. Check the App Registration platform configuration (it must be a Web platform).', 'microsoft-365-oauth-mailer' ),
			'invalid_grant'         => __( 'Microsoft rejected the authorization or refresh token (invalid_grant). This usually means the grant expired, was revoked, the password changed, or a conditional access policy now blocks it. Reconnect Microsoft 365.', 'microsoft-365-oauth-mailer' ),
			'invalid_request'       => __( 'Microsoft rejected the request (invalid_request). The most common cause is a redirect URI in Entra that does not exactly match the one shown on this page.', 'microsoft-365-oauth-mailer' ),
			'invalid_scope'         => __( 'One of the requested permissions was rejected. Ensure Mail.Send (delegated, Microsoft Graph) is added to the App Registration.', 'microsoft-365-oauth-mailer' ),
			'interaction_required'  => __( 'Microsoft requires an interactive sign-in (for example MFA or a policy prompt). Reconnect Microsoft 365.', 'microsoft-365-oauth-mailer' ),
			'consent_required'      => __( 'Administrator consent is required for the requested permissions. Grant admin consent in the App Registration, then reconnect.', 'microsoft-365-oauth-mailer' ),
			'temporarily_unavailable' => __( 'Microsoft reported that the service is temporarily unavailable. Try again shortly.', 'microsoft-365-oauth-mailer' ),
		);

		$message = $messages[ $error ] ?? sprintf(
			/* translators: 1: OAuth error code, 2: HTTP status code. */
			__( 'Microsoft returned the OAuth error "%1$s" (HTTP %2$d).', 'microsoft-365-oauth-mailer' ),
			$error,
			$status
		);

		if ( '' !== $aadsts ) {
			$message .= ' ' . sprintf(
				/* translators: %s: AADSTS error code. */
				__( 'Microsoft error code: %s.', 'microsoft-365-oauth-mailer' ),
				$aadsts
			);
		}

		return $message;
	}

	/**
	 * Persist the tokens from a token endpoint response.
	 *
	 * @param array $data Token response.
	 * @return void
	 */
	private function store_tokens( array $data ): void {
		$access = M365OM_Crypto::encrypt( (string) ( $data['access_token'] ?? '' ) );

		if ( false !== $access ) {
			update_option( M365OM_Settings::OPTION_ACCESS, $access, false );
		}

		$expires_in = isset( $data['expires_in'] ) ? (int) $data['expires_in'] : 3600;
		update_option( M365OM_Settings::OPTION_EXPIRES, time() + max( 60, $expires_in ), false );

		// Microsoft rotates refresh tokens; always store the newest one.
		if ( ! empty( $data['refresh_token'] ) ) {
			$refresh = M365OM_Crypto::encrypt( (string) $data['refresh_token'] );

			if ( false !== $refresh ) {
				update_option( M365OM_Settings::OPTION_REFRESH, $refresh, false );
			}
		}
	}

	/**
	 * Read the account name/email from the id_token payload.
	 *
	 * The token arrives directly from the Microsoft token endpoint over TLS,
	 * so per the Microsoft identity platform guidance the signature does not
	 * need to be re-validated here. The claims are only used for display.
	 *
	 * @param string $id_token Raw JWT.
	 * @return array{name:string,email:string}
	 */
	private function account_from_id_token( string $id_token ): array {
		$result = array(
			'name'  => '',
			'email' => '',
		);

		$parts = explode( '.', $id_token );

		if ( 3 !== count( $parts ) ) {
			return $result;
		}

		$payload = base64_decode( strtr( $parts[1], '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		if ( false === $payload ) {
			return $result;
		}

		$claims = json_decode( $payload, true );

		if ( ! is_array( $claims ) ) {
			return $result;
		}

		$result['name'] = sanitize_text_field( (string) ( $claims['name'] ?? '' ) );

		foreach ( array( 'preferred_username', 'email', 'upn' ) as $claim ) {
			$candidate = sanitize_email( (string) ( $claims[ $claim ] ?? '' ) );

			if ( '' !== $candidate && is_email( $candidate ) ) {
				$result['email'] = $candidate;
				break;
			}
		}

		return $result;
	}

	/**
	 * Redirect back to the settings screen with a one-shot notice.
	 *
	 * @param string $type    'success' or 'error'.
	 * @param string $message Message text.
	 * @param string $page    Plugin page slug to return to.
	 * @return void
	 */
	public static function redirect_with_notice( string $type, string $message, string $page = '' ): void {
		set_transient(
			'm365om_notice_' . get_current_user_id(),
			array(
				'type'    => ( 'success' === $type ) ? 'success' : 'error',
				'message' => wp_kses_post( $message ),
			),
			60
		);

		$args = ( '' !== $page ) ? array( 'page' => $page ) : array();

		wp_safe_redirect( self::settings_url( $args ) );
		exit;
	}

	/**
	 * Delete any leftover OAuth state transients.
	 *
	 * @return void
	 */
	public static function purge_state_transients(): void {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return;
		}

		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_' . self::STATE_PREFIX ) . '%',
				$wpdb->esc_like( '_transient_timeout_' . self::STATE_PREFIX ) . '%'
			)
		);

		foreach ( (array) $names as $name ) {
			if ( str_starts_with( $name, '_transient_timeout_' ) ) {
				continue;
			}

			delete_transient( substr( $name, strlen( '_transient_' ) ) );
		}
	}
}
