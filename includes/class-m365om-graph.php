<?php
/**
 * Microsoft Graph API client (only what sendMail needs).
 *
 * @package Microsoft_365_OAuth_Mailer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper over the WordPress HTTP API for Microsoft Graph v1.0.
 */
class M365OM_Graph {

	const BASE = 'https://graph.microsoft.com/v1.0';

	/**
	 * OAuth handler.
	 *
	 * @var M365OM_OAuth
	 */
	private M365OM_OAuth $oauth;

	/**
	 * Constructor.
	 *
	 * @param M365OM_OAuth|null $oauth Optional OAuth handler.
	 */
	public function __construct( ?M365OM_OAuth $oauth = null ) {
		$this->oauth = $oauth ?? new M365OM_OAuth();
	}

	/**
	 * Send a message through the signed-in mailbox.
	 *
	 * V1 always uses /me/sendMail, so the authenticated account is the sender.
	 * The endpoint is resolved through a filterable method so V2 can add
	 * /users/{id}/sendMail for shared mailboxes and Send As.
	 *
	 * @param array $message       Graph message resource.
	 * @param bool  $save_to_sent  Whether to keep a copy in Sent Items.
	 * @return true|WP_Error
	 */
	public function send_mail( array $message, bool $save_to_sent = true ) {
		$payload = array(
			'message'         => $message,
			'saveToSentItems' => $save_to_sent,
		);

		$response = $this->request( 'POST', $this->send_mail_endpoint(), $payload );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		// Graph returns 202 Accepted for a successfully queued message.
		if ( 202 === $response['status'] || 200 === $response['status'] ) {
			return true;
		}

		return new WP_Error(
			'm365om_graph_unexpected_status',
			sprintf(
				/* translators: %d: HTTP status code. */
				__( 'Microsoft Graph returned an unexpected status code (%d) when sending the message.', 'microsoft-365-oauth-mailer' ),
				$response['status']
			)
		);
	}

	/**
	 * The sendMail endpoint to use.
	 *
	 * @return string
	 */
	public function send_mail_endpoint(): string {
		/**
		 * Filters the Microsoft Graph sendMail endpoint.
		 *
		 * V1 only supports the delegated /me/sendMail endpoint. A future
		 * version will offer /users/{id|userPrincipalName}/sendMail for shared
		 * mailbox and Send As scenarios, which also require the Mail.Send.Shared
		 * delegated permission and mailbox delegation in Exchange Online.
		 *
		 * @since 1.0.0
		 *
		 * @param string $endpoint Absolute Graph URL.
		 */
		return (string) apply_filters( 'm365om_send_mail_endpoint', self::BASE . '/me/sendMail' );
	}

	/**
	 * Perform an authenticated Graph request.
	 *
	 * Handles exactly one token refresh + retry on 401, and one bounded retry
	 * for 429/5xx. There is no retry loop beyond that.
	 *
	 * @param string     $method  HTTP method.
	 * @param string     $url     Absolute Graph URL.
	 * @param array|null $body    Optional JSON body.
	 * @param int        $attempt Internal attempt counter.
	 * @return array|WP_Error Array with 'status' and 'body' keys.
	 */
	public function request( string $method, string $url, ?array $body = null, int $attempt = 1 ) {
		$token = $this->oauth->get_access_token();

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$args = array(
			'method'      => $method,
			'timeout'     => 30,
			'redirection' => 0,
			'headers'     => array(
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/json',
			),
		);

		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json; charset=utf-8';
			$args['body']                    = wp_json_encode( $body );

			if ( false === $args['body'] ) {
				return new WP_Error( 'm365om_json_encode_failed', __( 'The email could not be encoded as JSON for Microsoft Graph.', 'microsoft-365-oauth-mailer' ) );
			}
		}

		$response = ( 'GET' === $method )
			? wp_safe_remote_get( $url, $args )
			: wp_safe_remote_post( $url, $args );

		if ( is_wp_error( $response ) ) {
			M365OM_Logger::log( 'Graph HTTP transport failure.', array( 'error' => $response->get_error_code() ) );

			return new WP_Error(
				'm365om_http_failure',
				sprintf(
					/* translators: %s: HTTP error message. */
					__( 'Could not reach Microsoft Graph: %s', 'microsoft-365-oauth-mailer' ),
					$response->get_error_message()
				)
			);
		}

		$status   = (int) wp_remote_retrieve_response_code( $response );
		$raw_body = (string) wp_remote_retrieve_body( $response );

		M365OM_Logger::log( 'Graph response received.', array( 'status' => $status, 'attempt' => $attempt ) );

		if ( $status >= 200 && $status < 300 ) {
			return array(
				'status' => $status,
				'body'   => json_decode( $raw_body, true ),
			);
		}

		$graph_error = $this->extract_error( $raw_body );

		M365OM_Logger::log(
			'Graph API error.',
			array(
				'status'      => $status,
				'graph_code'  => $graph_error['code'],
				'request_id'  => $graph_error['request_id'],
			)
		);

		// 401: refresh once, then retry once.
		if ( 401 === $status && 1 === $attempt && ! M365OM_OAuth::refresh_attempted() ) {
			M365OM_OAuth::mark_refresh_attempted();

			$refreshed = $this->oauth->refresh_access_token();

			if ( is_wp_error( $refreshed ) ) {
				return $refreshed;
			}

			M365OM_Logger::log( 'Retrying Graph request once after token refresh.' );

			return $this->request( $method, $url, $body, 2 );
		}

		// 429 / 503: honour Retry-After once, within a sane bound.
		if ( in_array( $status, array( 429, 500, 502, 503, 504 ), true ) && 1 === $attempt ) {
			$retry_after = (int) wp_remote_retrieve_header( $response, 'retry-after' );

			if ( $retry_after > 0 && $retry_after <= 10 ) {
				sleep( $retry_after );

				return $this->request( $method, $url, $body, 2 );
			}

			if ( 0 === $retry_after && $status >= 500 ) {
				sleep( 2 );

				return $this->request( $method, $url, $body, 2 );
			}
		}

		return new WP_Error(
			'm365om_graph_' . $status,
			$this->describe_status( $status, $graph_error, $response )
		);
	}

	/**
	 * Pull the error code and request id out of a Graph error body.
	 *
	 * @param string $raw_body Response body.
	 * @return array{code:string,message:string,request_id:string}
	 */
	private function extract_error( string $raw_body ): array {
		$result = array(
			'code'       => '',
			'message'    => '',
			'request_id' => '',
		);

		$decoded = json_decode( $raw_body, true );

		if ( ! is_array( $decoded ) || empty( $decoded['error'] ) || ! is_array( $decoded['error'] ) ) {
			return $result;
		}

		$result['code']    = sanitize_text_field( (string) ( $decoded['error']['code'] ?? '' ) );
		$result['message'] = sanitize_text_field( (string) ( $decoded['error']['message'] ?? '' ) );

		if ( ! empty( $decoded['error']['innerError'] ) && is_array( $decoded['error']['innerError'] ) ) {
			$inner               = $decoded['error']['innerError'];
			$result['request_id'] = sanitize_text_field( (string) ( $inner['request-id'] ?? $inner['requestId'] ?? '' ) );
		}

		return $result;
	}

	/**
	 * Human readable message for a Graph failure.
	 *
	 * The raw Microsoft message is written to the debug log, never to the
	 * browser; only the stable error code and request id are surfaced.
	 *
	 * @param int   $status      HTTP status.
	 * @param array $graph_error Parsed error details.
	 * @param array $response    Raw HTTP response.
	 * @return string
	 */
	private function describe_status( int $status, array $graph_error, array $response ): string {
		switch ( $status ) {
			case 400:
				$message = __( 'Microsoft Graph rejected the message as malformed (400). Check the recipient addresses and attachments.', 'microsoft-365-oauth-mailer' );
				break;
			case 401:
				$message = __( 'Microsoft Graph rejected the access token (401). Reconnect Microsoft 365 in the plugin settings.', 'microsoft-365-oauth-mailer' );
				break;
			case 403:
				$message = __( 'Microsoft Graph denied the request (403). The Mail.Send delegated permission may be missing or unconsented, or a tenant policy such as an authentication policy, conditional access rule, or an Exchange Online mail-flow restriction is blocking this mailbox from sending.', 'microsoft-365-oauth-mailer' );
				break;
			case 404:
				$message = __( 'Microsoft Graph could not find the mailbox (404). The signed-in account may not have an Exchange Online mailbox or a licence that includes one.', 'microsoft-365-oauth-mailer' );
				break;
			case 413:
				$message = __( 'The message was rejected because it is too large (413). Reduce the attachment size.', 'microsoft-365-oauth-mailer' );
				break;
			case 429:
				$retry_after = (int) wp_remote_retrieve_header( $response, 'retry-after' );
				$message     = $retry_after > 0
					? sprintf(
						/* translators: %d: seconds to wait. */
						__( 'Microsoft Graph is throttling this mailbox (429). Microsoft asked to retry in %d seconds.', 'microsoft-365-oauth-mailer' ),
						$retry_after
					)
					: __( 'Microsoft Graph is throttling this mailbox (429). Try again shortly.', 'microsoft-365-oauth-mailer' );
				break;
			case 500:
			case 502:
			case 503:
			case 504:
				$message = sprintf(
					/* translators: %d: HTTP status code. */
					__( 'Microsoft Graph reported a service error (%d). This is a Microsoft side problem; try again shortly.', 'microsoft-365-oauth-mailer' ),
					$status
				);
				break;
			default:
				$message = sprintf(
					/* translators: %d: HTTP status code. */
					__( 'Microsoft Graph returned HTTP %d.', 'microsoft-365-oauth-mailer' ),
					$status
				);
		}

		if ( '' !== $graph_error['code'] ) {
			$message .= ' ' . sprintf(
				/* translators: %s: Microsoft Graph error code. */
				__( 'Graph error code: %s.', 'microsoft-365-oauth-mailer' ),
				$graph_error['code']
			);
		}

		if ( '' !== $graph_error['request_id'] ) {
			$message .= ' ' . sprintf(
				/* translators: %s: Microsoft Graph request id. */
				__( 'Request ID: %s.', 'microsoft-365-oauth-mailer' ),
				$graph_error['request_id']
			);
		}

		return $message;
	}
}
