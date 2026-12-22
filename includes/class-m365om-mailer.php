<?php
/**
 * wp_mail() interception and translation into a Microsoft Graph message.
 *
 * @package Microsoft_365_OAuth_Mailer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Converts wp_mail() arguments into a Graph message and sends it.
 */
class M365OM_Mailer {

	/**
	 * Maximum size of a single attachment handled inline by sendMail.
	 *
	 * Graph accepts inline file attachments below 3 MB; anything larger needs
	 * an upload session, which is planned for V2.
	 */
	const MAX_ATTACHMENT_BYTES = 3145728;

	/**
	 * Maximum combined size of all attachments in one message.
	 *
	 * Base64 inflates the payload by roughly a third and the whole Graph
	 * request must stay below 4 MB.
	 */
	const MAX_TOTAL_BYTES = 3145728;

	/**
	 * Register the interception filter.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'pre_wp_mail', array( $this, 'pre_wp_mail' ), 10, 2 );
	}

	/**
	 * Short-circuit wp_mail() when Microsoft 365 is connected.
	 *
	 * Returning null leaves WordPress' own mail process untouched, so a site
	 * with the plugin installed but not configured keeps working normally.
	 *
	 * @param null|bool $short_circuit Existing short-circuit value.
	 * @param array     $atts          wp_mail() arguments.
	 * @return null|bool
	 */
	public function pre_wp_mail( $short_circuit, $atts ) {
		// Another plugin already claimed this email.
		if ( null !== $short_circuit ) {
			return $short_circuit;
		}

		if ( ! M365OM_Settings::is_connected() ) {
			return null;
		}

		/**
		 * Filters whether this email should be sent through Microsoft Graph.
		 *
		 * Return false to let WordPress handle a specific email normally.
		 *
		 * @since 1.0.0
		 *
		 * @param bool  $enabled Whether to route the email through Graph.
		 * @param array $atts    wp_mail() arguments.
		 */
		if ( ! apply_filters( 'm365om_should_send', true, $atts ) ) {
			return null;
		}

		$result = $this->send( is_array( $atts ) ? $atts : array() );

		if ( is_wp_error( $result ) ) {
			$this->fire_failure( $result, $atts );

			return false;
		}

		return true;
	}

	/**
	 * Build and send an email through Microsoft Graph.
	 *
	 * @param array $atts wp_mail() style arguments.
	 * @return true|WP_Error
	 */
	public function send( array $atts ) {
		M365OM_OAuth::reset_refresh_guard();

		$message = $this->build_message( $atts );

		if ( is_wp_error( $message ) ) {
			M365OM_Logger::log( 'Message could not be built.', array( 'code' => $message->get_error_code() ) );

			return $message;
		}

		$graph  = new M365OM_Graph();
		$result = $graph->send_mail( $message, (bool) M365OM_Settings::get( 'save_to_sent', 1 ) );

		if ( is_wp_error( $result ) ) {
			M365OM_Logger::log( 'Email send failed.', array( 'code' => $result->get_error_code() ) );

			return $result;
		}

		M365OM_Logger::log(
			'Email accepted by Microsoft Graph.',
			array( 'recipients' => count( $message['toRecipients'] ?? array() ) )
		);

		return true;
	}

	/**
	 * Translate wp_mail() arguments into a Graph message resource.
	 *
	 * @param array $atts wp_mail() arguments.
	 * @return array|WP_Error
	 */
	public function build_message( array $atts ) {
		$to          = $atts['to'] ?? array();
		$subject     = (string) ( $atts['subject'] ?? '' );
		$body        = (string) ( $atts['message'] ?? '' );
		$headers     = $atts['headers'] ?? array();
		$attachments = $atts['attachments'] ?? array();
		$embeds      = $atts['embeds'] ?? array();

		$parsed = $this->parse_headers( $headers );

		$to_recipients = $this->parse_addresses( $to );

		if ( empty( $to_recipients ) ) {
			return new WP_Error(
				'm365om_no_recipients',
				__( 'No valid recipient email address was supplied.', 'microsoft-365-oauth-mailer' )
			);
		}

		$content_type = $parsed['content_type'];

		if ( '' === $content_type ) {
			/** This filter is documented in wp-includes/pluggable.php */
			$content_type = (string) apply_filters( 'wp_mail_content_type', 'text/plain' );
		}

		$is_html = ( false !== stripos( $content_type, 'text/html' ) );

		$message = array(
			'subject'      => $this->clean_subject( $subject ),
			'body'         => array(
				'contentType' => $is_html ? 'HTML' : 'Text',
				'content'     => $body,
			),
			'toRecipients' => $this->to_graph_recipients( $to_recipients ),
		);

		if ( ! empty( $parsed['cc'] ) ) {
			$message['ccRecipients'] = $this->to_graph_recipients( $this->parse_addresses( $parsed['cc'] ) );
		}

		if ( ! empty( $parsed['bcc'] ) ) {
			$message['bccRecipients'] = $this->to_graph_recipients( $this->parse_addresses( $parsed['bcc'] ) );
		}

		/*
		 * With /me/sendMail the sender is always the connected account, so the
		 * address the caller wanted to send as is preserved as Reply-To.
		 * Precedence: an explicit Reply-To header, then a From header, then the
		 * From Email configured in the plugin settings.
		 */
		$reply_to      = $this->parse_addresses( $parsed['reply_to'] );
		$account_email = M365OM_Settings::get_account()['email'];

		if ( empty( $reply_to ) && '' !== $parsed['from_email'] ) {
			$reply_to = $this->parse_addresses(
				'' !== $parsed['from_name']
					? $parsed['from_name'] . ' <' . $parsed['from_email'] . '>'
					: $parsed['from_email']
			);
		}

		if ( empty( $reply_to ) ) {
			$configured_from = (string) M365OM_Settings::get( 'from_email', '' );

			if ( '' !== $configured_from ) {
				$reply_to = array(
					array(
						'name'  => $this->clean_header_value( (string) M365OM_Settings::get( 'from_name', '' ) ),
						'email' => $configured_from,
					),
				);
			}
		}

		// Replying to the sending mailbox itself is the Graph default; drop it.
		if ( 1 === count( $reply_to ) && '' !== $account_email
			&& strtolower( $reply_to[0]['email'] ) === strtolower( $account_email ) ) {
			$reply_to = array();
		}

		if ( ! empty( $reply_to ) ) {
			$message['replyTo'] = $this->to_graph_recipients( $reply_to );
		}

		$graph_attachments = $this->build_attachments( $attachments, $embeds );

		if ( is_wp_error( $graph_attachments ) ) {
			return $graph_attachments;
		}

		if ( ! empty( $graph_attachments ) ) {
			$message['attachments'] = $graph_attachments;
		}

		if ( ! empty( $parsed['custom'] ) ) {
			$message['internetMessageHeaders'] = $parsed['custom'];
		}

		/**
		 * Filters the Microsoft Graph message resource before it is sent.
		 *
		 * @since 1.0.0
		 *
		 * @param array $message Graph message resource.
		 * @param array $atts    Original wp_mail() arguments.
		 */
		return (array) apply_filters( 'm365om_graph_message', $message, $atts );
	}

	/**
	 * Parse wp_mail() headers.
	 *
	 * Mirrors the parsing in wp_mail() so behaviour is identical for callers.
	 *
	 * @param string|array $headers Raw headers.
	 * @return array
	 */
	private function parse_headers( $headers ): array {
		$parsed = array(
			'content_type' => '',
			'charset'      => '',
			'cc'           => array(),
			'bcc'          => array(),
			'reply_to'     => array(),
			'from_name'    => '',
			'from_email'   => '',
			'custom'       => array(),
		);

		if ( empty( $headers ) ) {
			return $parsed;
		}

		$lines = is_array( $headers )
			? $headers
			: explode( "\n", str_replace( "\r\n", "\n", (string) $headers ) );

		$custom_count = 0;

		foreach ( (array) $lines as $header ) {
			$header = (string) $header;

			if ( ! str_contains( $header, ':' ) ) {
				continue;
			}

			list( $name, $content ) = explode( ':', trim( $header ), 2 );

			$name    = trim( $name );
			$content = trim( $content );

			switch ( strtolower( $name ) ) {
				case 'from':
					$bracket_pos = strpos( $content, '<' );

					if ( false !== $bracket_pos ) {
						if ( $bracket_pos > 0 ) {
							$parsed['from_name'] = trim( str_replace( '"', '', substr( $content, 0, $bracket_pos ) ) );
						}

						$parsed['from_email'] = trim( str_replace( '>', '', substr( $content, $bracket_pos + 1 ) ) );
					} elseif ( '' !== $content ) {
						$parsed['from_email'] = $content;
					}
					break;

				case 'content-type':
					if ( str_contains( $content, ';' ) ) {
						list( $type, $extra ) = explode( ';', $content, 2 );

						$parsed['content_type'] = trim( $type );

						if ( false !== stripos( $extra, 'charset=' ) ) {
							$parsed['charset'] = trim( str_replace( array( 'charset=', '"' ), '', $extra ) );
						}
					} elseif ( '' !== $content ) {
						$parsed['content_type'] = $content;
					}
					break;

				case 'cc':
					$parsed['cc'][] = $content;
					break;

				case 'bcc':
					$parsed['bcc'][] = $content;
					break;

				case 'reply-to':
					$parsed['reply_to'][] = $content;
					break;

				default:
					/*
					 * Microsoft Graph only accepts custom internet message headers
					 * whose name starts with "x-", and at most five of them.
					 */
					if ( $custom_count < 5 && '' !== $content && 0 === stripos( $name, 'x-' ) ) {
						$parsed['custom'][] = array(
							'name'  => $this->clean_header_value( $name ),
							'value' => $this->clean_header_value( $content ),
						);
						++$custom_count;
					}
					break;
			}
		}

		return $parsed;
	}

	/**
	 * Normalise an address list into name/email pairs.
	 *
	 * Accepts a string, a comma separated string, an array, and the
	 * "Name <email@example.com>" form.
	 *
	 * @param string|array $input Addresses.
	 * @return array List of array{name:string,email:string}.
	 */
	public function parse_addresses( $input ): array {
		if ( empty( $input ) ) {
			return array();
		}

		$candidates = array();

		foreach ( (array) $input as $entry ) {
			if ( ! is_string( $entry ) ) {
				continue;
			}

			// Skip quoted display names so only commas between addresses split the list.
			$parts = preg_split( '/"(?:[^"\\\\]++|\\\\.)*+"(*SKIP)(*F)|,/', $entry );
			if ( false === $parts ) {
				continue;
			}

			foreach ( $parts as $part ) {
				$part = trim( $part );

				if ( '' !== $part ) {
					$candidates[] = $part;
				}
			}
		}

		$addresses = array();
		$seen      = array();

		foreach ( $candidates as $candidate ) {
			$name  = '';
			$email = $candidate;

			if ( preg_match( '/^(.*)<([^<>]+)>$/', $candidate, $matches ) ) {
				$name  = trim( str_replace( '"', '', $matches[1] ) );
				$email = trim( $matches[2] );
			}

			$email = sanitize_email( $email );

			if ( '' === $email || ! is_email( $email ) ) {
				M365OM_Logger::log( 'Skipping invalid recipient address.' );
				continue;
			}

			$key = strtolower( $email );

			if ( isset( $seen[ $key ] ) ) {
				continue;
			}

			$seen[ $key ] = true;

			$addresses[] = array(
				'name'  => $this->clean_header_value( $name ),
				'email' => $email,
			);
		}

		return $addresses;
	}

	/**
	 * Convert name/email pairs into Graph recipient objects.
	 *
	 * @param array $addresses Parsed addresses.
	 * @return array
	 */
	private function to_graph_recipients( array $addresses ): array {
		$recipients = array();

		foreach ( $addresses as $address ) {
			$entry = array( 'address' => $address['email'] );

			if ( '' !== $address['name'] ) {
				$entry['name'] = $address['name'];
			}

			$recipients[] = array( 'emailAddress' => $entry );
		}

		return $recipients;
	}

	/**
	 * Build Graph file attachments from wp_mail() attachment paths.
	 *
	 * @param string|array $attachments Attachment paths.
	 * @param string|array $embeds      Inline (cid) attachment paths.
	 * @return array|WP_Error
	 */
	private function build_attachments( $attachments, $embeds = array() ) {
		$items = array();
		$total = 0;

		$lists = array(
			'attachment' => $this->normalize_paths( $attachments ),
			'inline'     => $this->normalize_paths( $embeds ),
		);

		foreach ( $lists as $mode => $list ) {
			foreach ( $list as $key => $path ) {
				$built = $this->build_attachment( $key, $path, 'inline' === $mode, $total );

				if ( is_wp_error( $built ) ) {
					return $built;
				}

				$items[] = $built;
			}
		}

		return $items;
	}

	/**
	 * Normalise an attachment argument into an array of paths.
	 *
	 * @param string|array $attachments Raw value.
	 * @return array
	 */
	private function normalize_paths( $attachments ): array {
		if ( empty( $attachments ) ) {
			return array();
		}

		if ( ! is_array( $attachments ) ) {
			$attachments = explode( "\n", str_replace( "\r\n", "\n", (string) $attachments ) );
		}

		$paths = array();

		foreach ( $attachments as $key => $path ) {
			if ( ! is_string( $path ) ) {
				continue;
			}

			$path = trim( $path );

			if ( '' !== $path ) {
				$paths[ $key ] = $path;
			}
		}

		return $paths;
	}

	/**
	 * Build a single Graph fileAttachment.
	 *
	 * @param string|int $key       Array key (used as the filename or Content-ID).
	 * @param string     $path      Absolute file path.
	 * @param bool       $is_inline Whether this is an embedded (cid) file.
	 * @param int        $total     Running total of raw bytes, updated by reference.
	 * @return array|WP_Error
	 */
	private function build_attachment( $key, string $path, bool $is_inline, int &$total ) {
		$real = realpath( $path );

		if ( false === $real || ! is_file( $real ) ) {
			return new WP_Error(
				'm365om_attachment_missing',
				sprintf(
					/* translators: %s: file name. */
					__( 'The attachment "%s" could not be found.', 'microsoft-365-oauth-mailer' ),
					esc_html( basename( $path ) )
				)
			);
		}

		if ( ! is_readable( $real ) ) {
			return new WP_Error(
				'm365om_attachment_unreadable',
				sprintf(
					/* translators: %s: file name. */
					__( 'The attachment "%s" is not readable by the web server.', 'microsoft-365-oauth-mailer' ),
					esc_html( basename( $real ) )
				)
			);
		}

		$size = (int) filesize( $real );

		if ( $size > self::MAX_ATTACHMENT_BYTES ) {
			return new WP_Error(
				'm365om_attachment_too_large',
				sprintf(
					/* translators: 1: file name, 2: maximum size. */
					__( 'The attachment "%1$s" is larger than the %2$s limit for a single message. Large file support requires a Microsoft Graph upload session, which is not available in this version.', 'microsoft-365-oauth-mailer' ),
					esc_html( basename( $real ) ),
					size_format( self::MAX_ATTACHMENT_BYTES )
				)
			);
		}

		$total += $size;

		if ( $total > self::MAX_TOTAL_BYTES ) {
			return new WP_Error(
				'm365om_attachments_too_large',
				sprintf(
					/* translators: %s: maximum size. */
					__( 'The combined attachments exceed the %s limit for a single Microsoft Graph message.', 'microsoft-365-oauth-mailer' ),
					size_format( self::MAX_TOTAL_BYTES )
				)
			);
		}

		$contents = file_get_contents( $real ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( false === $contents ) {
			return new WP_Error(
				'm365om_attachment_unreadable',
				sprintf(
					/* translators: %s: file name. */
					__( 'The attachment "%s" could not be read.', 'microsoft-365-oauth-mailer' ),
					esc_html( basename( $real ) )
				)
			);
		}

		$name = is_string( $key ) ? $key : basename( $real );
		$name = $this->clean_header_value( $name );

		if ( '' === $name ) {
			$name = basename( $real );
		}

		$attachment = array(
			'@odata.type'  => '#microsoft.graph.fileAttachment',
			'name'         => $name,
			'contentType'  => $this->detect_mime_type( $real, $name ),
			'contentBytes' => base64_encode( $contents ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		);

		if ( $is_inline ) {
			$attachment['isInline']  = true;
			$attachment['contentId'] = is_string( $key ) ? $this->clean_header_value( $key ) : basename( $real );
		}

		return $attachment;
	}

	/**
	 * Determine an attachment's MIME type.
	 *
	 * @param string $path File path.
	 * @param string $name Display file name.
	 * @return string
	 */
	private function detect_mime_type( string $path, string $name ): string {
		$checked = wp_check_filetype( $name );

		if ( ! empty( $checked['type'] ) ) {
			return (string) $checked['type'];
		}

		$checked = wp_check_filetype( basename( $path ) );

		if ( ! empty( $checked['type'] ) ) {
			return (string) $checked['type'];
		}

		if ( function_exists( 'finfo_open' ) ) {
			$finfo = finfo_open( FILEINFO_MIME_TYPE );

			if ( false !== $finfo ) {
				$type = finfo_file( $finfo, $path );
				finfo_close( $finfo );

				if ( is_string( $type ) && '' !== $type ) {
					return $type;
				}
			}
		}

		return 'application/octet-stream';
	}

	/**
	 * Strip CR/LF from a subject line.
	 *
	 * @param string $subject Raw subject.
	 * @return string
	 */
	private function clean_subject( string $subject ): string {
		return trim( str_replace( array( "\r", "\n", "\t" ), ' ', $subject ) );
	}

	/**
	 * Strip control characters from a header-ish value.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private function clean_header_value( string $value ): string {
		return trim( (string) preg_replace( '/[\x00-\x1F\x7F]/u', '', $value ) );
	}

	/**
	 * Fire the core wp_mail_failed action so callers can react as usual.
	 *
	 * @param WP_Error $error Failure.
	 * @param array    $atts  wp_mail() arguments.
	 * @return void
	 */
	private function fire_failure( WP_Error $error, $atts ): void {
		$atts = is_array( $atts ) ? $atts : array();

		$data = array(
			'to'          => $atts['to'] ?? array(),
			'subject'     => $atts['subject'] ?? '',
			'message'     => $atts['message'] ?? '',
			'headers'     => $atts['headers'] ?? array(),
			'attachments' => $atts['attachments'] ?? array(),
		);

		$failure = new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );

		/** This action is documented in wp-includes/pluggable.php */
		do_action( 'wp_mail_failed', $failure );
	}
}
