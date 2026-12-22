<?php
/**
 * Standalone self-check for the pure logic: crypto round-trip, address and
 * header parsing, Graph message building, attachment limits and the
 * write-only client secret rule.
 *
 * Run with:  php tests/test-m365om.php
 *
 * WordPress is not loaded; the handful of core functions the classes touch are
 * stubbed below. Anything that needs HTTP (OAuth, Graph) is out of scope here.
 *
 * @package Microsoft_365_OAuth_Mailer
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

// ---------------------------------------------------------------------------
// Minimal WordPress stubs.
// ---------------------------------------------------------------------------

$GLOBALS['m365om_test_options'] = array();

class WP_Error {
	private string $code;
	private string $message;
	private $data;

	public function __construct( string $code = '', string $message = '', $data = null ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_message(): string {
		return $this->message;
	}

	public function get_error_data() {
		return $this->data;
	}
}

function is_wp_error( $thing ): bool {
	return $thing instanceof WP_Error;
}

function wp_salt( $scheme = 'auth' ): string {
	return 'test-salt-' . $scheme . '-0123456789abcdef';
}

function get_option( $name, $fallback = false ) {
	return $GLOBALS['m365om_test_options'][ $name ] ?? $fallback;
}

function update_option( $name, $value, $autoload = null ): bool {
	$GLOBALS['m365om_test_options'][ $name ] = $value;

	return true;
}

function delete_option( $name ): bool {
	unset( $GLOBALS['m365om_test_options'][ $name ] );

	return true;
}

function sanitize_text_field( $value ): string {
	return trim( (string) preg_replace( '/[\r\n\t\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $value ) );
}

function sanitize_email( $value ): string {
	$value = trim( (string) $value );

	return (string) filter_var( $value, FILTER_SANITIZE_EMAIL );
}

function is_email( $value ) {
	return filter_var( (string) $value, FILTER_VALIDATE_EMAIL ) ? $value : false;
}

function sanitize_key( $value ): string {
	return strtolower( (string) preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $value ) );
}

function apply_filters( $hook, $value ) {
	return $value;
}

function do_action( $hook, ...$args ) {}

function add_filter( ...$args ) {}

function add_settings_error( ...$args ) {
	$GLOBALS['m365om_test_settings_errors'][] = $args[1] ?? '';
}

function __( $text, $domain = '' ) {
	return $text;
}

function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}

function size_format( $bytes ) {
	return round( $bytes / 1048576, 1 ) . ' MB';
}

function wp_check_filetype( $filename ) {
	$map = array(
		'pdf' => 'application/pdf',
		'txt' => 'text/plain',
		'png' => 'image/png',
		'csv' => 'text/csv',
	);

	$ext = strtolower( (string) pathinfo( $filename, PATHINFO_EXTENSION ) );

	return array(
		'ext'  => isset( $map[ $ext ] ) ? $ext : false,
		'type' => $map[ $ext ] ?? false,
	);
}

require_once ABSPATH . 'includes/class-m365om-crypto.php';
require_once ABSPATH . 'includes/class-m365om-logger.php';
require_once ABSPATH . 'includes/class-m365om-settings.php';
require_once ABSPATH . 'includes/class-m365om-mailer.php';

// ---------------------------------------------------------------------------
// Tiny assertion helper.
// ---------------------------------------------------------------------------

$m365om_checks = 0;

/**
 * Assert a condition.
 *
 * @param bool   $condition Result.
 * @param string $label     What was checked.
 * @return void
 */
function m365om_check( bool $condition, string $label ): void {
	global $m365om_checks;

	++$m365om_checks;

	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$label}\n" );
		exit( 1 );
	}

	echo "ok   {$label}\n";
}

// ---------------------------------------------------------------------------
// Crypto.
// ---------------------------------------------------------------------------

m365om_check( M365OM_Crypto::is_available(), 'a cipher is available' );
m365om_check( 'None available' !== M365OM_Crypto::backend(), 'a named cipher backend is reported' );

$secret    = 'super-secret-value-!@#$%^&*()_+' . str_repeat( 'x', 200 );
$encrypted = M365OM_Crypto::encrypt( $secret );

m365om_check( is_string( $encrypted ) && $encrypted !== $secret, 'encrypt returns ciphertext' );
m365om_check( false === strpos( $encrypted, $secret ), 'ciphertext does not contain the plaintext' );
m365om_check( M365OM_Crypto::decrypt( $encrypted ) === $secret, 'decrypt round-trips' );
m365om_check( '' === M365OM_Crypto::encrypt( '' ), 'empty string encrypts to empty' );
m365om_check( false === M365OM_Crypto::decrypt( 'not-our-format' ), 'unknown ciphertext format is rejected' );

$tampered = substr( $encrypted, 0, -4 ) . 'AAAA';
m365om_check( false === M365OM_Crypto::decrypt( $tampered ), 'tampered ciphertext is rejected' );

// ---------------------------------------------------------------------------
// Settings: write-only client secret.
// ---------------------------------------------------------------------------

$GLOBALS['m365om_test_options'] = array();
M365OM_Settings::flush_cache();

$saved = M365OM_Settings::sanitize(
	array(
		'tenant_id'     => '11111111-2222-3333-4444-555555555555',
		'client_id'     => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
		'client_secret' => 'the-secret',
		'from_email'    => 'reply@example.com',
		'mailbox'       => 'sender@example.com',
	)
);

update_option( M365OM_Settings::OPTION_SETTINGS, $saved );
M365OM_Settings::flush_cache();

m365om_check( '11111111-2222-3333-4444-555555555555' === $saved['tenant_id'], 'tenant GUID accepted' );
m365om_check( 'the-secret' !== $saved['client_secret'], 'client secret is stored encrypted' );
m365om_check( 'the-secret' === M365OM_Settings::get_client_secret(), 'client secret decrypts back' );

$resaved = M365OM_Settings::sanitize(
	array(
		'tenant_id'     => '11111111-2222-3333-4444-555555555555',
		'client_id'     => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
		'client_secret' => '', // Empty submission must keep the stored secret.
		'mailbox'       => 'sender@example.com',
	)
);

m365om_check( $resaved['client_secret'] === $saved['client_secret'], 'empty secret submission keeps the stored secret' );

$cleared = M365OM_Settings::sanitize(
	array(
		'tenant_id'           => '11111111-2222-3333-4444-555555555555',
		'client_id'           => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
		'clear_client_secret' => '1',
	)
);

m365om_check( '' === $cleared['client_secret'], 'explicit clear removes the secret' );

m365om_check( '' === M365OM_Settings::sanitize_tenant( 'not a tenant!' ), 'invalid tenant rejected' );
m365om_check( 'common' === M365OM_Settings::sanitize_tenant( 'COMMON' ), 'common tenant accepted' );
m365om_check( 'contoso.onmicrosoft.com' === M365OM_Settings::sanitize_tenant( 'contoso.onmicrosoft.com' ), 'domain tenant accepted' );
m365om_check( '' === M365OM_Settings::sanitize_guid( '1234' ), 'invalid GUID rejected' );

// Keep a usable secret in place for the remaining tests.
update_option( M365OM_Settings::OPTION_SETTINGS, $saved );
M365OM_Settings::flush_cache();

// ---------------------------------------------------------------------------
// Logger ring buffer (backs the Logs tab).
// ---------------------------------------------------------------------------

M365OM_Logger::clear();
M365OM_Logger::log( 'Should not be recorded while logging is off.' );
m365om_check( 0 === M365OM_Logger::count_entries(), 'nothing is stored while debug logging is off' );

M365OM_Settings::update( array( 'debug_logging' => 1 ) );

M365OM_Logger::log( 'Graph response received.', array( 'status' => 202 ) );
$entries = M365OM_Logger::get_entries();

m365om_check( 1 === count( $entries ), 'entry stored when logging is on' );
m365om_check( false !== strpos( $entries[0]['message'], 'status=202' ), 'context appended to the message' );
m365om_check( $entries[0]['time'] > 0, 'entry carries a timestamp' );

M365OM_Logger::log( 'Bearer abcdef123456 should not survive. access_token=secret123 client_secret=hunter2' );
$entries = M365OM_Logger::get_entries();

m365om_check( false === strpos( $entries[0]['message'], 'abcdef123456' ), 'bearer token redacted' );
m365om_check( false === strpos( $entries[0]['message'], 'secret123' ), 'access token redacted' );
m365om_check( false === strpos( $entries[0]['message'], 'hunter2' ), 'client secret redacted' );

M365OM_Logger::log( 'Token refresh failed.', array( 'code' => 'invalid_grant' ) );
$entries = M365OM_Logger::get_entries();

m365om_check( false !== strpos( $entries[0]['message'], 'code=invalid_grant]' ), 'OAuth error codes survive redaction' );

M365OM_Logger::log( 'Sanity.', array( 'client_secret' => 'shhh-real-secret' ) );
$entries = M365OM_Logger::get_entries();

m365om_check( false === strpos( $entries[0]['message'], 'shhh-real-secret' ), 'client_secret context value still redacted' );
m365om_check( false !== strpos( $entries[0]['message'], ']' ), 'redaction keeps the closing bracket' );

for ( $i = 0; $i < M365OM_Logger::MAX_ENTRIES + 25; $i++ ) {
	M365OM_Logger::log( 'filler ' . $i );
}

m365om_check( M365OM_Logger::MAX_ENTRIES === M365OM_Logger::count_entries(), 'log is capped at MAX_ENTRIES' );

$entries = M365OM_Logger::get_entries();
m365om_check( false !== strpos( $entries[0]['message'], 'filler ' . ( M365OM_Logger::MAX_ENTRIES + 24 ) ), 'newest entry first' );

M365OM_Logger::clear();
m365om_check( 0 === M365OM_Logger::count_entries(), 'clear empties the log' );

M365OM_Settings::update( array( 'debug_logging' => 0 ) );

// ---------------------------------------------------------------------------
// Address parsing.
// ---------------------------------------------------------------------------

$mailer = new M365OM_Mailer();

$addresses = $mailer->parse_addresses( 'one@example.com' );
m365om_check( 1 === count( $addresses ) && 'one@example.com' === $addresses[0]['email'], 'single string recipient' );

$addresses = $mailer->parse_addresses( 'one@example.com, Two Person <two@example.com>' );
m365om_check( 2 === count( $addresses ), 'comma separated recipients' );
m365om_check( 'Two Person' === $addresses[1]['name'] && 'two@example.com' === $addresses[1]['email'], 'name and angle bracket form' );

$addresses = $mailer->parse_addresses( array( 'a@example.com', '"Quoted, Name" <b@example.com>', 'garbage', '' ) );
m365om_check( 2 === count( $addresses ), 'array input drops invalid addresses' );
m365om_check( 'Quoted, Name' === $addresses[1]['name'] && 'b@example.com' === $addresses[1]['email'], 'quoted recipient keeps comma' );

$addresses = $mailer->parse_addresses( array( 'dup@example.com', 'DUP@example.com' ) );
m365om_check( 1 === count( $addresses ), 'duplicate recipients collapse' );

// ---------------------------------------------------------------------------
// Message building.
// ---------------------------------------------------------------------------

$message = $mailer->build_message(
	array(
		'to'      => 'to@example.com',
		'subject' => "Hello\r\nInjected: header",
		'message' => '<h1>Hi</h1>',
		'headers' => array(
			'Content-Type: text/html; charset=UTF-8',
			'Cc: cc1@example.com, "Team, Cc" <cc2@example.com>',
			'Bcc: "Team, Bcc" <bcc@example.com>',
			'Reply-To: "Team, Reply-To" <reply@example.com>',
			'X-Custom-Tag: order-123',
			'X-Mailer: something',
		),
	)
);

m365om_check( is_array( $message ), 'HTML message builds' );
m365om_check( 'Team, Reply-To' === $message['replyTo'][0]['emailAddress']['name'], 'Reply-To preserves quoted comma' );
m365om_check( 'Team, Bcc' === $message['bccRecipients'][0]['emailAddress']['name'], 'Bcc preserves quoted comma' );
m365om_check( 'Team, Cc' === $message['ccRecipients'][1]['emailAddress']['name'], 'Cc preserves quoted comma' );
m365om_check( 'HTML' === $message['body']['contentType'], 'text/html header selects HTML body' );
m365om_check( false === strpos( $message['subject'], "\n" ), 'subject newlines stripped' );
m365om_check( 2 === count( $message['ccRecipients'] ), 'CC recipients parsed' );
m365om_check( 'bcc@example.com' === $message['bccRecipients'][0]['emailAddress']['address'], 'BCC recipient parsed' );
m365om_check( 'reply@example.com' === $message['replyTo'][0]['emailAddress']['address'], 'explicit Reply-To wins' );
m365om_check( 2 === count( $message['internetMessageHeaders'] ), 'X- headers forwarded' );
m365om_check( ! isset( $message['attachments'] ), 'no attachments key when there are none' );

$plain = $mailer->build_message(
	array(
		'to'      => array( 'a@example.com', 'b@example.com' ),
		'subject' => 'Plain',
		'message' => 'Just text',
	)
);

m365om_check( 'Text' === $plain['body']['contentType'], 'default content type is Text' );
m365om_check( 2 === count( $plain['toRecipients'] ), 'array recipients kept' );
m365om_check( 'reply@example.com' === $plain['replyTo'][0]['emailAddress']['address'], 'configured From Email becomes Reply-To fallback' );

$from_header = $mailer->build_message(
	array(
		'to'      => 'to@example.com',
		'subject' => 'From header',
		'message' => 'body',
		'headers' => array( 'From: Site Name <forms@example.com>' ),
	)
);

m365om_check( 'forms@example.com' === $from_header['replyTo'][0]['emailAddress']['address'], 'From header becomes Reply-To when none is set' );
m365om_check( 'Site Name' === $from_header['replyTo'][0]['emailAddress']['name'], 'From header display name kept' );

$GLOBALS['m365om_test_options'][ M365OM_Settings::OPTION_ACCOUNT ] = array( 'email' => 'reply@example.com' );

$self_reply = $mailer->build_message(
	array(
		'to'      => 'to@example.com',
		'subject' => 'x',
		'message' => 'y',
	)
);

m365om_check( ! isset( $self_reply['replyTo'] ), 'Reply-To equal to the sending mailbox is dropped' );

unset( $GLOBALS['m365om_test_options'][ M365OM_Settings::OPTION_ACCOUNT ] );

$no_recipients = $mailer->build_message(
	array(
		'to'      => 'not-an-email',
		'subject' => 'x',
		'message' => 'y',
	)
);

m365om_check( is_wp_error( $no_recipients ) && 'm365om_no_recipients' === $no_recipients->get_error_code(), 'no valid recipients is an error' );

// ---------------------------------------------------------------------------
// Attachments.
// ---------------------------------------------------------------------------

$dir  = sys_get_temp_dir() . '/m365om-tests';
@mkdir( $dir, 0777, true );

$small = $dir . '/invoice.pdf';
file_put_contents( $small, 'PDF-CONTENT' );

$with_attachment = $mailer->build_message(
	array(
		'to'          => 'to@example.com',
		'subject'     => 'Invoice',
		'message'     => 'See attached',
		'attachments' => array( $small ),
	)
);

m365om_check( 1 === count( $with_attachment['attachments'] ), 'attachment added' );
m365om_check( 'invoice.pdf' === $with_attachment['attachments'][0]['name'], 'attachment name from path' );
m365om_check( 'application/pdf' === $with_attachment['attachments'][0]['contentType'], 'attachment MIME detected' );
m365om_check( 'PDF-CONTENT' === base64_decode( $with_attachment['attachments'][0]['contentBytes'] ), 'attachment base64 encoded' );
m365om_check( '#microsoft.graph.fileAttachment' === $with_attachment['attachments'][0]['@odata.type'], 'attachment odata type set' );

$named = $mailer->build_message(
	array(
		'to'          => 'to@example.com',
		'subject'     => 'Invoice',
		'message'     => 'See attached',
		'attachments' => array( 'Renamed Invoice.pdf' => $small ),
	)
);

m365om_check( 'Renamed Invoice.pdf' === $named['attachments'][0]['name'], 'keyed attachment filename honoured' );

$missing = $mailer->build_message(
	array(
		'to'          => 'to@example.com',
		'subject'     => 'x',
		'message'     => 'y',
		'attachments' => array( $dir . '/does-not-exist.pdf' ),
	)
);

m365om_check( is_wp_error( $missing ) && 'm365om_attachment_missing' === $missing->get_error_code(), 'missing attachment is an error' );

$big = $dir . '/big.txt';
file_put_contents( $big, str_repeat( 'A', M365OM_Mailer::MAX_ATTACHMENT_BYTES + 1 ) );

$too_big = $mailer->build_message(
	array(
		'to'          => 'to@example.com',
		'subject'     => 'x',
		'message'     => 'y',
		'attachments' => array( $big ),
	)
);

m365om_check( is_wp_error( $too_big ) && 'm365om_attachment_too_large' === $too_big->get_error_code(), 'oversized attachment is an error' );

$half = $dir . '/half.txt';
file_put_contents( $half, str_repeat( 'B', (int) ( M365OM_Mailer::MAX_TOTAL_BYTES * 0.6 ) ) );

$too_big_total = $mailer->build_message(
	array(
		'to'          => 'to@example.com',
		'subject'     => 'x',
		'message'     => 'y',
		'attachments' => array( $half, $half ),
	)
);

m365om_check( is_wp_error( $too_big_total ) && 'm365om_attachments_too_large' === $too_big_total->get_error_code(), 'combined attachment size is capped' );

$embedded = $mailer->build_message(
	array(
		'to'      => 'to@example.com',
		'subject' => 'x',
		'message' => '<img src="cid:logo" />',
		'headers' => array( 'Content-Type: text/html' ),
		'embeds'  => array( 'logo' => $small ),
	)
);

m365om_check( true === $embedded['attachments'][0]['isInline'], 'embed marked inline' );
m365om_check( 'logo' === $embedded['attachments'][0]['contentId'], 'embed content id from array key' );

array_map( 'unlink', glob( $dir . '/*' ) );
@rmdir( $dir );

echo "\nAll {$m365om_checks} checks passed.\n";
