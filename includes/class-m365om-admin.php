<?php
/**
 * Admin pages: the top-level M365 Mailer menu (Settings, Send Test, Logs).
 *
 * @package Microsoft_365_OAuth_Mailer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Top-level M365 Mailer menu with three sub-pages.
 */
class M365OM_Admin {

	/**
	 * Top-level menu slug, also the Settings page.
	 */
	const PAGE_SLUG = 'm365om';

	/**
	 * Sub-page slugs.
	 */
	const PAGE_TEST = 'm365om-test';
	const PAGE_LOGS = 'm365om-logs';
	const PAGE_HELP = 'm365om-help';

	/**
	 * Hook suffixes of the pages this plugin registers.
	 *
	 * @var array
	 */
	private array $hooks = array();

	/**
	 * Pages, in menu order.
	 *
	 * @return array Page slug => label.
	 */
	private function tabs(): array {
		return array(
			self::PAGE_SLUG => __( 'Settings', 'microsoft-365-oauth-mailer' ),
			self::PAGE_TEST => __( 'Send Test', 'microsoft-365-oauth-mailer' ),
			self::PAGE_LOGS => __( 'Logs', 'microsoft-365-oauth-mailer' ),
			self::PAGE_HELP => __( 'Setup Guide', 'microsoft-365-oauth-mailer' ),
		);
	}

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( 'M365OM_Settings', 'register' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( $this, 'render_notices' ) );
		add_action( 'admin_post_m365om_send_test', array( $this, 'handle_send_test' ) );
		add_action( 'admin_post_m365om_clear_log', array( $this, 'handle_clear_log' ) );
		add_filter( 'plugin_action_links_' . M365OM_BASENAME, array( $this, 'action_links' ) );
	}

	/**
	 * Register the top-level menu and its sub-pages.
	 *
	 * Each tab is a real admin page with its own URL, so it can be linked to,
	 * bookmarked and reached straight from the sidebar.
	 *
	 * @return void
	 */
	public function add_menu(): void {
		$this->hooks[] = add_menu_page(
			__( 'Microsoft 365 Mailer', 'microsoft-365-oauth-mailer' ),
			__( 'M365 Mailer', 'microsoft-365-oauth-mailer' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' ),
			'dashicons-email-alt',
			76
		);

		foreach ( $this->tabs() as $slug => $label ) {
			$this->hooks[] = add_submenu_page(
				self::PAGE_SLUG,
				sprintf(
					/* translators: %s: sub-page name. */
					__( 'Microsoft 365 Mailer - %s', 'microsoft-365-oauth-mailer' ),
					$label
				),
				$label,
				'manage_options',
				$slug,
				array( $this, 'render_page' )
			);
		}
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function action_links( $links ): array {
		$links = is_array( $links ) ? $links : array();

		array_unshift(
			$links,
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( M365OM_OAuth::settings_url() ),
				esc_html__( 'Settings', 'microsoft-365-oauth-mailer' )
			)
		);

		return $links;
	}

	/**
	 * Enqueue the admin CSS/JS on this screen only.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_assets( $hook ): void {
		if ( ! in_array( $hook, $this->hooks, true ) ) {
			return;
		}

		wp_enqueue_style( 'm365om-admin', M365OM_URL . 'assets/css/admin.css', array(), M365OM_VERSION );
		wp_enqueue_script( 'm365om-admin', M365OM_URL . 'assets/js/admin.js', array(), M365OM_VERSION, true );
		wp_localize_script(
			'm365om-admin',
			'm365omL10n',
			array(
				'copied'     => __( 'Copied', 'microsoft-365-oauth-mailer' ),
				'copyFailed' => __( 'Press Ctrl+C', 'microsoft-365-oauth-mailer' ),
				'copyLabel'  => __( 'Copy', 'microsoft-365-oauth-mailer' ),
				'disconnect' => __( 'Disconnect Microsoft 365? WordPress will fall back to its default mail transport until you reconnect.', 'microsoft-365-oauth-mailer' ),
				'clearLog'   => __( 'Delete all stored log entries?', 'microsoft-365-oauth-mailer' ),
				'show'       => __( 'Show', 'microsoft-365-oauth-mailer' ),
				'hide'       => __( 'Hide', 'microsoft-365-oauth-mailer' ),
			)
		);
	}

	/**
	 * The page currently being viewed.
	 *
	 * @return string One of the page slugs.
	 */
	private function current_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view switch.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : self::PAGE_SLUG;

		return array_key_exists( $page, $this->tabs() ) ? $page : self::PAGE_SLUG;
	}

	/**
	 * Render one-shot and persistent admin notices.
	 *
	 * @return void
	 */
	public function render_notices(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$key    = 'm365om_notice_' . get_current_user_id();
		$notice = get_transient( $key );

		if ( is_array( $notice ) && ! empty( $notice['message'] ) ) {
			delete_transient( $key );

			printf(
				'<div class="notice notice-%1$s is-dismissible"><p><strong>%2$s</strong> %3$s</p></div>',
				esc_attr( 'success' === $notice['type'] ? 'success' : 'error' ),
				esc_html__( 'Microsoft 365 Mailer:', 'microsoft-365-oauth-mailer' ),
				esc_html( wp_strip_all_tags( (string) $notice['message'] ) )
			);
		}

		$auth_error = M365OM_Settings::get_auth_error();

		if ( '' !== $auth_error ) {
			printf(
				'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s</p><p><a href="%3$s">%4$s</a></p></div>',
				esc_html__( 'Microsoft 365 Mailer is disconnected.', 'microsoft-365-oauth-mailer' ),
				esc_html( $auth_error ),
				esc_url( M365OM_OAuth::settings_url() ),
				esc_html__( 'Open Microsoft 365 Mailer settings', 'microsoft-365-oauth-mailer' )
			);
		}
	}

	/**
	 * Send the test email.
	 *
	 * @return void
	 */
	public function handle_send_test(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to send a test email.', 'microsoft-365-oauth-mailer' ), 403 );
		}

		check_admin_referer( 'm365om_send_test' );

		$recipient = isset( $_POST['m365om_test_recipient'] )
			? sanitize_email( wp_unslash( $_POST['m365om_test_recipient'] ) )
			: '';

		if ( '' === $recipient || ! is_email( $recipient ) ) {
			M365OM_OAuth::redirect_with_notice( 'error', __( 'Enter a valid recipient email address for the test.', 'microsoft-365-oauth-mailer' ), self::PAGE_TEST );
		}

		M365OM_Settings::update( array( 'test_recipient' => $recipient ) );

		if ( ! M365OM_Settings::is_connected() ) {
			M365OM_OAuth::redirect_with_notice( 'error', __( 'Connect Microsoft 365 before sending a test email.', 'microsoft-365-oauth-mailer' ), self::PAGE_TEST );
		}

		$mailer = new M365OM_Mailer();

		$result = $mailer->send(
			array(
				'to'      => $recipient,
				'subject' => __( 'Microsoft 365 OAuth Mailer Test', 'microsoft-365-oauth-mailer' ),
				'message' => $this->test_email_body(),
				'headers' => array( 'Content-Type: text/html; charset=UTF-8' ),
			)
		);

		if ( is_wp_error( $result ) ) {
			M365OM_Logger::log( 'Test email failed.', array( 'code' => $result->get_error_code() ) );

			M365OM_OAuth::redirect_with_notice(
				'error',
				sprintf(
					/* translators: %s: error message. */
					__( 'The test email could not be sent. %s', 'microsoft-365-oauth-mailer' ),
					$result->get_error_message()
				),
				self::PAGE_TEST
			);
		}

		M365OM_OAuth::redirect_with_notice(
			'success',
			sprintf(
				/* translators: %s: recipient email address. */
				__( 'Microsoft Graph accepted the test email for delivery to %s.', 'microsoft-365-oauth-mailer' ),
				$recipient
			),
			self::PAGE_TEST
		);
	}

	/**
	 * Empty the stored debug log.
	 *
	 * @return void
	 */
	public function handle_clear_log(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to clear the log.', 'microsoft-365-oauth-mailer' ), 403 );
		}

		check_admin_referer( 'm365om_clear_log' );

		M365OM_Logger::clear();

		M365OM_OAuth::redirect_with_notice( 'success', __( 'The debug log has been cleared.', 'microsoft-365-oauth-mailer' ), self::PAGE_LOGS );
	}

	/**
	 * HTML body for the test email.
	 *
	 * @return string
	 */
	private function test_email_body(): string {
		$account = M365OM_Settings::get_account();

		$rows = array(
			__( 'Site', 'microsoft-365-oauth-mailer' )            => get_bloginfo( 'name' ) . ' (' . home_url() . ')',
			__( 'Sending account', 'microsoft-365-oauth-mailer' ) => $account['email'],
			__( 'Transport', 'microsoft-365-oauth-mailer' )       => 'Microsoft Graph /me/sendMail',
			__( 'Sent at', 'microsoft-365-oauth-mailer' )         => current_time( 'mysql' ),
		);

		$html  = '<div style="font-family:Segoe UI,Helvetica,Arial,sans-serif;max-width:560px;">';
		$html .= '<div style="background:#0f172a;color:#fff;padding:24px 28px;border-radius:12px 12px 0 0;">';
		$html .= '<h1 style="margin:0;font-size:22px;">' . esc_html__( 'Success', 'microsoft-365-oauth-mailer' ) . '</h1>';
		$html .= '<p style="margin:6px 0 0;opacity:.8;font-size:14px;">' . esc_html__( 'Microsoft 365 OAuth Mailer', 'microsoft-365-oauth-mailer' ) . '</p></div>';
		$html .= '<div style="border:1px solid #e2e8f0;border-top:0;border-radius:0 0 12px 12px;padding:24px 28px;">';
		$html .= '<p style="margin-top:0;font-size:15px;color:#0f172a;">'
			. esc_html__( 'This email was sent successfully through the Microsoft Graph API using OAuth 2.0 modern authentication. No SMTP username or password was used.', 'microsoft-365-oauth-mailer' )
			. '</p><table style="font-size:14px;border-collapse:collapse;width:100%;">';

		foreach ( $rows as $label => $value ) {
			$html .= '<tr><td style="padding:6px 16px 6px 0;color:#64748b;white-space:nowrap;">' . esc_html( $label )
				. '</td><td style="padding:6px 0;color:#0f172a;"><strong>' . esc_html( (string) $value ) . '</strong></td></tr>';
		}

		$html .= '</table></div></div>';

		return $html;
	}

	/**
	 * Render the settings screen.
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'microsoft-365-oauth-mailer' ), 403 );
		}

		$tab       = $this->current_tab();
		$connected = M365OM_Settings::is_connected();
		$account   = M365OM_Settings::get_account();
		?>
		<div class="wrap m365om-wrap">
			<h1 class="screen-reader-text"><?php esc_html_e( 'Microsoft 365 OAuth Mailer', 'microsoft-365-oauth-mailer' ); ?></h1>

			<?php
			/*
			 * This page is not under options-general.php, so validation errors
			 * raised by the settings sanitiser have to be printed here.
			 */
			settings_errors( M365OM_Settings::OPTION_SETTINGS );
			?>

			<div class="m365om-hero">
				<div class="m365om-hero__brand">
					<span class="m365om-hero__mark" aria-hidden="true">
						<svg viewBox="0 0 24 24" width="30" height="30" focusable="false">
							<rect x="1" y="1" width="10" height="10" fill="#f25022"></rect>
							<rect x="13" y="1" width="10" height="10" fill="#7fba00"></rect>
							<rect x="1" y="13" width="10" height="10" fill="#00a4ef"></rect>
							<rect x="13" y="13" width="10" height="10" fill="#ffb900"></rect>
						</svg>
					</span>
					<div>
						<p class="m365om-hero__title"><?php esc_html_e( 'Microsoft 365 OAuth Mailer', 'microsoft-365-oauth-mailer' ); ?></p>
						<p class="m365om-hero__subtitle">
							<?php
							printf(
								/* translators: %s: plugin version. */
								esc_html__( 'Version %s - OAuth 2.0 and Microsoft Graph. No SMTP passwords.', 'microsoft-365-oauth-mailer' ),
								esc_html( M365OM_VERSION )
							);
							?>
						</p>
					</div>
				</div>

				<div class="m365om-hero__connection">
					<span class="m365om-pill <?php echo esc_attr( $connected ? 'is-on' : 'is-off' ); ?>">
						<span class="m365om-pill__dot" aria-hidden="true"></span>
						<?php echo esc_html( $connected ? __( 'Connected', 'microsoft-365-oauth-mailer' ) : __( 'Not connected', 'microsoft-365-oauth-mailer' ) ); ?>
					</span>

					<?php if ( $connected && '' !== $account['email'] ) : ?>
						<span class="m365om-hero__account" title="<?php echo esc_attr( $account['display_name'] ); ?>">
							<?php echo esc_html( $account['email'] ); ?>
						</span>
					<?php endif; ?>

					<?php $this->render_connection_button( $connected ); ?>
				</div>
			</div>

			<?php if ( ! M365OM_Crypto::is_available() ) : ?>
				<div class="m365om-alert is-error">
					<strong><?php esc_html_e( 'Secure storage unavailable.', 'microsoft-365-oauth-mailer' ); ?></strong>
					<?php esc_html_e( 'This server has neither the Sodium extension nor OpenSSL with AES-256-GCM, so credentials cannot be encrypted and the plugin will refuse to connect.', 'microsoft-365-oauth-mailer' ); ?>
				</div>
			<?php endif; ?>

			<nav class="m365om-tabs" aria-label="<?php esc_attr_e( 'Microsoft 365 Mailer sections', 'microsoft-365-oauth-mailer' ); ?>">
				<?php foreach ( $this->tabs() as $slug => $label ) : ?>
					<a
						href="<?php echo esc_url( M365OM_OAuth::settings_url( array( 'page' => $slug ) ) ); ?>"
						class="<?php echo esc_attr( $tab === $slug ? 'm365om-tab is-active' : 'm365om-tab' ); ?>"
						<?php if ( $tab === $slug ) : ?>aria-current="page"<?php endif; ?>
					>
						<?php echo esc_html( $label ); ?>
						<?php if ( self::PAGE_LOGS === $slug ) : ?>
							<?php $count = M365OM_Logger::count_entries(); ?>
							<?php if ( $count > 0 ) : ?>
								<span class="m365om-badge"><?php echo esc_html( (string) $count ); ?></span>
							<?php endif; ?>
						<?php endif; ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<div class="m365om-panel">
				<?php
				switch ( $tab ) {
					case self::PAGE_TEST:
						$this->render_test_tab( $connected );
						break;
					case self::PAGE_LOGS:
						$this->render_logs_tab();
						break;
					case self::PAGE_HELP:
						$this->render_help_tab();
						break;
					default:
						$this->render_settings_tab( $connected, $account );
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Connect / disconnect button for the hero bar.
	 *
	 * @param bool $connected Connection state.
	 * @return void
	 */
	private function render_connection_button( bool $connected ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="m365om-hero__form">
			<?php if ( $connected ) : ?>
				<?php wp_nonce_field( 'm365om_disconnect' ); ?>
				<input type="hidden" name="action" value="m365om_disconnect" />
				<button type="submit" id="m365om-disconnect" class="m365om-btn is-ghost"><?php esc_html_e( 'Disconnect', 'microsoft-365-oauth-mailer' ); ?></button>
			<?php else : ?>
				<?php wp_nonce_field( 'm365om_connect' ); ?>
				<input type="hidden" name="action" value="m365om_connect" />
				<button type="submit" class="m365om-btn is-primary" <?php disabled( ! M365OM_Settings::is_configured() ); ?>>
					<?php esc_html_e( 'Connect Microsoft 365', 'microsoft-365-oauth-mailer' ); ?>
				</button>
			<?php endif; ?>
		</form>
		<?php
	}

	/**
	 * Settings tab.
	 *
	 * @param bool  $connected Connection state.
	 * @param array $account   Connected account details.
	 * @return void
	 */
	private function render_settings_tab( bool $connected, array $account ): void {
		$settings     = M365OM_Settings::all();
		$redirect_uri = M365OM_OAuth::get_redirect_uri();
		$option_name  = M365OM_Settings::OPTION_SETTINGS;
		?>
		<?php if ( $connected ) : ?>
			<div class="m365om-card m365om-card--tight">
				<div class="m365om-facts">
					<div class="m365om-fact">
						<span class="m365om-fact__label"><?php esc_html_e( 'Microsoft account', 'microsoft-365-oauth-mailer' ); ?></span>
						<span class="m365om-fact__value">
							<?php echo esc_html( '' !== $account['display_name'] ? $account['display_name'] : __( 'Name not provided', 'microsoft-365-oauth-mailer' ) ); ?>
						</span>
					</div>
					<div class="m365om-fact">
						<span class="m365om-fact__label"><?php esc_html_e( 'Sends as', 'microsoft-365-oauth-mailer' ); ?></span>
						<span class="m365om-fact__value"><code><?php echo esc_html( $account['email'] ); ?></code></span>
					</div>
					<?php if ( $account['connected_at'] ) : ?>
						<div class="m365om-fact">
							<span class="m365om-fact__label"><?php esc_html_e( 'Connected since', 'microsoft-365-oauth-mailer' ); ?></span>
							<span class="m365om-fact__value">
								<?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $account['connected_at'] ) ); ?>
							</span>
						</div>
					<?php endif; ?>
					<div class="m365om-fact">
						<span class="m365om-fact__label"><?php esc_html_e( 'Endpoint', 'microsoft-365-oauth-mailer' ); ?></span>
						<span class="m365om-fact__value"><code>/me/sendMail</code></span>
					</div>
				</div>
			</div>
		<?php else : ?>
			<div class="m365om-alert is-info">
				<strong><?php esc_html_e( 'WordPress is using its default mail transport.', 'microsoft-365-oauth-mailer' ); ?></strong>
				<?php esc_html_e( 'Save the Microsoft Entra details below, then use Connect Microsoft 365 at the top of this page.', 'microsoft-365-oauth-mailer' ); ?>
			</div>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
			<?php settings_fields( M365OM_Settings::OPTION_GROUP ); ?>

			<div class="m365om-card">
				<div class="m365om-card__head">
					<h2><?php esc_html_e( 'Microsoft Entra Configuration', 'microsoft-365-oauth-mailer' ); ?></h2>
					<p><?php esc_html_e( 'From your App Registration in the Microsoft Entra admin center.', 'microsoft-365-oauth-mailer' ); ?></p>
				</div>

				<div class="m365om-field">
					<label for="m365om_tenant_id"><?php esc_html_e( 'Tenant ID', 'microsoft-365-oauth-mailer' ); ?></label>
					<div class="m365om-field__control">
						<input name="<?php echo esc_attr( $option_name ); ?>[tenant_id]" id="m365om_tenant_id" type="text" class="m365om-input is-code" value="<?php echo esc_attr( $settings['tenant_id'] ); ?>" autocomplete="off" placeholder="00000000-0000-0000-0000-000000000000" />
						<p class="m365om-hint"><?php esc_html_e( 'Directory (tenant) ID from the Overview page. common, organizations, consumers or a verified domain also work.', 'microsoft-365-oauth-mailer' ); ?></p>
					</div>
				</div>

				<div class="m365om-field">
					<label for="m365om_client_id"><?php esc_html_e( 'Client ID', 'microsoft-365-oauth-mailer' ); ?></label>
					<div class="m365om-field__control">
						<input name="<?php echo esc_attr( $option_name ); ?>[client_id]" id="m365om_client_id" type="text" class="m365om-input is-code" value="<?php echo esc_attr( $settings['client_id'] ); ?>" autocomplete="off" placeholder="00000000-0000-0000-0000-000000000000" />
						<p class="m365om-hint"><?php esc_html_e( 'Application (client) ID from the Overview page.', 'microsoft-365-oauth-mailer' ); ?></p>
					</div>
				</div>

				<div class="m365om-field">
					<label for="m365om_client_secret"><?php esc_html_e( 'Client Secret', 'microsoft-365-oauth-mailer' ); ?></label>
					<div class="m365om-field__control">
						<div class="m365om-inputgroup">
							<input name="<?php echo esc_attr( $option_name ); ?>[client_secret]" id="m365om_client_secret" type="password" class="m365om-input" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( M365OM_Settings::has_client_secret() ? __( 'Saved and encrypted - leave blank to keep', 'microsoft-365-oauth-mailer' ) : __( 'Paste the secret Value', 'microsoft-365-oauth-mailer' ) ); ?>" />
							<button type="button" class="m365om-btn is-ghost" id="m365om-toggle-secret" aria-controls="m365om_client_secret"><?php esc_html_e( 'Show', 'microsoft-365-oauth-mailer' ); ?></button>
						</div>
						<p class="m365om-hint">
							<?php if ( M365OM_Settings::has_client_secret() ) : ?>
								<span class="m365om-chip is-ok"><?php esc_html_e( 'Secret stored', 'microsoft-365-oauth-mailer' ); ?></span>
								<?php esc_html_e( 'Leave blank to keep it, or paste a new secret value to replace it.', 'microsoft-365-oauth-mailer' ); ?>
							<?php else : ?>
								<?php esc_html_e( 'Paste the client secret VALUE (not the Secret ID) from Certificates & secrets.', 'microsoft-365-oauth-mailer' ); ?>
							<?php endif; ?>
						</p>
						<?php if ( M365OM_Settings::has_client_secret() ) : ?>
							<label class="m365om-check">
								<input type="checkbox" name="<?php echo esc_attr( $option_name ); ?>[clear_client_secret]" value="1" />
								<?php esc_html_e( 'Delete the stored client secret', 'microsoft-365-oauth-mailer' ); ?>
							</label>
						<?php endif; ?>
					</div>
				</div>

				<div class="m365om-field">
					<label for="m365om-redirect-uri"><?php esc_html_e( 'Redirect URI', 'microsoft-365-oauth-mailer' ); ?></label>
					<div class="m365om-field__control">
						<div class="m365om-inputgroup">
							<input type="text" class="m365om-input is-code is-readonly" id="m365om-redirect-uri" value="<?php echo esc_attr( $redirect_uri ); ?>" readonly onfocus="this.select();" />
							<button type="button" class="m365om-btn is-ghost" id="m365om-copy-redirect"><?php esc_html_e( 'Copy', 'microsoft-365-oauth-mailer' ); ?></button>
						</div>
						<p class="m365om-hint"><?php esc_html_e( 'Add this exact URI as a Web platform redirect URI in your App Registration. It must match character for character.', 'microsoft-365-oauth-mailer' ); ?></p>
					</div>
				</div>
			</div>

			<div class="m365om-card">
				<div class="m365om-card__head">
					<h2><?php esc_html_e( 'Mail Settings', 'microsoft-365-oauth-mailer' ); ?></h2>
					<p><?php esc_html_e( 'How messages are addressed and stored once they reach Microsoft 365.', 'microsoft-365-oauth-mailer' ); ?></p>
				</div>

				<div class="m365om-field">
					<label for="m365om_mailbox"><?php esc_html_e( 'Mailbox', 'microsoft-365-oauth-mailer' ); ?></label>
					<div class="m365om-field__control">
						<input name="<?php echo esc_attr( $option_name ); ?>[mailbox]" id="m365om_mailbox" type="email" class="m365om-input" value="<?php echo esc_attr( $settings['mailbox'] ); ?>" placeholder="sender@yourdomain.com" />
						<p class="m365om-hint">
							<span class="m365om-chip"><?php esc_html_e( 'Informational', 'microsoft-365-oauth-mailer' ); ?></span>
							<?php esc_html_e( 'Microsoft Graph /me/sendMail always sends as the connected account. Shared mailbox and Send As support is planned for a future version.', 'microsoft-365-oauth-mailer' ); ?>
						</p>
					</div>
				</div>

				<div class="m365om-field">
					<label for="m365om_from_name"><?php esc_html_e( 'From Name', 'microsoft-365-oauth-mailer' ); ?></label>
					<div class="m365om-field__control">
						<input name="<?php echo esc_attr( $option_name ); ?>[from_name]" id="m365om_from_name" type="text" class="m365om-input" value="<?php echo esc_attr( $settings['from_name'] ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>" />
						<p class="m365om-hint"><?php esc_html_e( 'Used as the Reply-To display name when a From Email is set below.', 'microsoft-365-oauth-mailer' ); ?></p>
					</div>
				</div>

				<div class="m365om-field">
					<label for="m365om_from_email"><?php esc_html_e( 'From Email', 'microsoft-365-oauth-mailer' ); ?></label>
					<div class="m365om-field__control">
						<input name="<?php echo esc_attr( $option_name ); ?>[from_email]" id="m365om_from_email" type="email" class="m365om-input" value="<?php echo esc_attr( $settings['from_email'] ); ?>" placeholder="replies@yourdomain.com" />
						<p class="m365om-hint"><?php esc_html_e( 'Microsoft will not let this account send as a different address, so this is applied as Reply-To when an email does not already set one.', 'microsoft-365-oauth-mailer' ); ?></p>
					</div>
				</div>

				<div class="m365om-field">
					<span class="m365om-field__label"><?php esc_html_e( 'Options', 'microsoft-365-oauth-mailer' ); ?></span>
					<div class="m365om-field__control">
						<label class="m365om-toggle">
							<input type="checkbox" name="<?php echo esc_attr( $option_name ); ?>[save_to_sent]" value="1" <?php checked( 1, (int) $settings['save_to_sent'] ); ?> />
							<span class="m365om-toggle__track" aria-hidden="true"><span class="m365om-toggle__thumb"></span></span>
							<span class="m365om-toggle__text">
								<strong><?php esc_html_e( 'Save to Sent Items', 'microsoft-365-oauth-mailer' ); ?></strong>
								<em><?php esc_html_e( 'Keep a copy of every sent email in the mailbox Sent Items folder.', 'microsoft-365-oauth-mailer' ); ?></em>
							</span>
						</label>

						<label class="m365om-toggle">
							<input type="checkbox" name="<?php echo esc_attr( $option_name ); ?>[debug_logging]" value="1" <?php checked( 1, (int) $settings['debug_logging'] ); ?> />
							<span class="m365om-toggle__track" aria-hidden="true"><span class="m365om-toggle__thumb"></span></span>
							<span class="m365om-toggle__text">
								<strong><?php esc_html_e( 'Enable Debug Logging', 'microsoft-365-oauth-mailer' ); ?></strong>
								<em><?php esc_html_e( 'Records OAuth, token and Graph events on the Logs tab and in the PHP error log. Secrets and tokens are never logged.', 'microsoft-365-oauth-mailer' ); ?></em>
							</span>
						</label>
					</div>
				</div>
			</div>

			<div class="m365om-actions">
				<button type="submit" class="m365om-btn is-primary"><?php esc_html_e( 'Save Settings', 'microsoft-365-oauth-mailer' ); ?></button>
			</div>
		</form>

		<div class="m365om-card">
			<div class="m365om-card__head">
				<h2><?php esc_html_e( 'Do not know where these values come from?', 'microsoft-365-oauth-mailer' ); ?></h2>
				<p><?php esc_html_e( 'The Setup Guide page walks through the Microsoft Entra admin center screen by screen and shows exactly where each key lives.', 'microsoft-365-oauth-mailer' ); ?></p>
			</div>

			<p>
				<a class="m365om-btn is-primary" href="<?php echo esc_url( M365OM_OAuth::settings_url( array( 'page' => self::PAGE_HELP ) ) ); ?>">
					<?php esc_html_e( 'Open the Setup Guide', 'microsoft-365-oauth-mailer' ); ?>
				</a>
			</p>

			<p class="m365om-note">
				<?php esc_html_e( 'This plugin uses OAuth 2.0 and Microsoft Graph, so Security Defaults can stay enabled and no SMTP password is needed. Tenant policies, conditional access, licensing and Exchange Online mailbox configuration can still affect whether an account is allowed to send.', 'microsoft-365-oauth-mailer' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Setup Guide tab: where every key comes from, plus plugin details.
	 *
	 * @return void
	 */
	private function render_help_tab(): void {
		$redirect_uri = M365OM_OAuth::get_redirect_uri();
		$settings     = M365OM_Settings::all();

		$keys = array(
			array(
				'name'  => __( 'Tenant ID', 'microsoft-365-oauth-mailer' ),
				'looks' => '11111111-2222-3333-4444-555555555555',
				'path'  => __( 'Entra admin center > Identity > Applications > App registrations > your app > Overview', 'microsoft-365-oauth-mailer' ),
				'label' => __( 'Labelled "Directory (tenant) ID" on that page.', 'microsoft-365-oauth-mailer' ),
				'note'  => __( 'A verified domain such as contoso.onmicrosoft.com works too, as do common, organizations and consumers.', 'microsoft-365-oauth-mailer' ),
				'set'   => '' !== $settings['tenant_id'],
			),
			array(
				'name'  => __( 'Client ID', 'microsoft-365-oauth-mailer' ),
				'looks' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
				'path'  => __( 'Entra admin center > Identity > Applications > App registrations > your app > Overview', 'microsoft-365-oauth-mailer' ),
				'label' => __( 'Labelled "Application (client) ID", directly above the tenant ID.', 'microsoft-365-oauth-mailer' ),
				'note'  => __( 'This is not the Object ID, which sits just below it and will not work.', 'microsoft-365-oauth-mailer' ),
				'set'   => '' !== $settings['client_id'],
			),
			array(
				'name'  => __( 'Client Secret', 'microsoft-365-oauth-mailer' ),
				'looks' => 'Xy8Q~aBcDeFgHiJkLmNoPqRsTuVwXyZ012345678',
				'path'  => __( 'Entra admin center > your app > Certificates & secrets > Client secrets > New client secret', 'microsoft-365-oauth-mailer' ),
				'label' => __( 'Copy the VALUE column, not the Secret ID column.', 'microsoft-365-oauth-mailer' ),
				'note'  => __( 'The Value is shown only once, immediately after you click Add. Leave that page and it is gone for good and you must create another secret. Note the expiry date: when the secret expires, sending stops until you create and paste a new one.', 'microsoft-365-oauth-mailer' ),
				'set'   => M365OM_Settings::has_client_secret(),
			),
		);
		?>
		<div class="m365om-card">
			<div class="m365om-card__head">
				<h2><?php esc_html_e( 'Where to find each key', 'microsoft-365-oauth-mailer' ); ?></h2>
				<p><?php esc_html_e( 'Three values are copied out of Microsoft Entra, and one is copied from here into Microsoft.', 'microsoft-365-oauth-mailer' ); ?></p>
			</div>

			<?php foreach ( $keys as $key ) : ?>
				<div class="m365om-keycard">
					<div class="m365om-keycard__head">
						<h3><?php echo esc_html( $key['name'] ); ?></h3>
						<span class="m365om-chip <?php echo esc_attr( $key['set'] ? 'is-ok' : 'is-muted' ); ?>">
							<?php echo esc_html( $key['set'] ? __( 'Saved', 'microsoft-365-oauth-mailer' ) : __( 'Not set', 'microsoft-365-oauth-mailer' ) ); ?>
						</span>
					</div>
					<p class="m365om-path"><?php echo esc_html( $key['path'] ); ?></p>
					<p><strong><?php echo esc_html( $key['label'] ); ?></strong></p>
					<p class="m365om-hint">
						<?php esc_html_e( 'Looks like:', 'microsoft-365-oauth-mailer' ); ?>
						<code><?php echo esc_html( $key['looks'] ); ?></code>
					</p>
					<p class="m365om-hint"><?php echo esc_html( $key['note'] ); ?></p>
				</div>
			<?php endforeach; ?>

			<div class="m365om-keycard">
				<div class="m365om-keycard__head">
					<h3><?php esc_html_e( 'Redirect URI', 'microsoft-365-oauth-mailer' ); ?></h3>
					<span class="m365om-chip"><?php esc_html_e( 'Copy this into Microsoft', 'microsoft-365-oauth-mailer' ); ?></span>
				</div>
				<p class="m365om-path"><?php esc_html_e( 'Entra admin center > your app > Authentication > Add a platform > Web > Redirect URIs', 'microsoft-365-oauth-mailer' ); ?></p>
				<div class="m365om-inputgroup">
					<input type="text" class="m365om-input is-code is-readonly" id="m365om-redirect-uri" value="<?php echo esc_attr( $redirect_uri ); ?>" readonly onfocus="this.select();" />
					<button type="button" class="m365om-btn is-ghost" id="m365om-copy-redirect"><?php esc_html_e( 'Copy', 'microsoft-365-oauth-mailer' ); ?></button>
				</div>
				<p class="m365om-hint">
					<?php esc_html_e( 'This is generated from your WordPress address, so it is already correct for this site. It must be registered as a Web platform URI and must match character for character: http vs https, www vs no www, and any subdirectory all matter. Change your site address later and you must update it here too.', 'microsoft-365-oauth-mailer' ); ?>
				</p>
			</div>
		</div>

		<div class="m365om-card">
			<div class="m365om-card__head">
				<h2><?php esc_html_e( 'Create the app registration, step by step', 'microsoft-365-oauth-mailer' ); ?></h2>
				<p><?php esc_html_e( 'You need an account that is allowed to register applications in your Microsoft 365 tenant.', 'microsoft-365-oauth-mailer' ); ?></p>
			</div>

			<ol class="m365om-steps">
				<li><?php esc_html_e( 'Sign in at entra.microsoft.com and open Identity > Applications > App registrations.', 'microsoft-365-oauth-mailer' ); ?></li>
				<li><?php esc_html_e( 'Click New registration and give it a name you will recognise later, for example WordPress Mailer plus your domain.', 'microsoft-365-oauth-mailer' ); ?></li>
				<li><?php esc_html_e( 'For Supported account types choose Accounts in this organizational directory only (Single tenant) unless you know you need otherwise.', 'microsoft-365-oauth-mailer' ); ?></li>
				<li><?php esc_html_e( 'Under Redirect URI choose the platform Web and paste the Redirect URI shown above, then click Register.', 'microsoft-365-oauth-mailer' ); ?></li>
				<li><?php esc_html_e( 'On the Overview page copy the Directory (tenant) ID and the Application (client) ID.', 'microsoft-365-oauth-mailer' ); ?></li>
				<li><?php esc_html_e( 'Open Certificates & secrets, click New client secret, pick an expiry, click Add, then copy the Value immediately.', 'microsoft-365-oauth-mailer' ); ?></li>
				<li><?php esc_html_e( 'Open API permissions > Add a permission > Microsoft Graph > Delegated permissions, search for Mail.Send, tick it and click Add permissions.', 'microsoft-365-oauth-mailer' ); ?></li>
				<li><?php esc_html_e( 'If your tenant blocks user consent, click Grant admin consent for your tenant on that same page.', 'microsoft-365-oauth-mailer' ); ?></li>
				<li><?php esc_html_e( 'Paste the three values into the Settings page here, save, then click Connect Microsoft 365 and sign in with the mailbox that should send email.', 'microsoft-365-oauth-mailer' ); ?></li>
			</ol>

			<p class="m365om-note">
				<?php esc_html_e( 'Choose Delegated permissions, not Application permissions. Application permissions would let this app send as any mailbox in the tenant, which this plugin neither needs nor uses.', 'microsoft-365-oauth-mailer' ); ?>
			</p>
		</div>

		<div class="m365om-card">
			<div class="m365om-card__head">
				<h2><?php esc_html_e( 'How this plugin sends email', 'microsoft-365-oauth-mailer' ); ?></h2>
				<p><?php esc_html_e( 'Every email from WordPress, whatever created it, follows the same path.', 'microsoft-365-oauth-mailer' ); ?></p>
			</div>

			<ol class="m365om-flow">
				<li><code>wp_mail()</code> <span><?php esc_html_e( 'is called by WordPress, a form plugin, WooCommerce or your own code.', 'microsoft-365-oauth-mailer' ); ?></span></li>
				<li><code>pre_wp_mail</code> <span><?php esc_html_e( 'lets this plugin take over, but only while Microsoft 365 is connected.', 'microsoft-365-oauth-mailer' ); ?></span></li>
				<li><?php esc_html_e( 'OAuth access token', 'microsoft-365-oauth-mailer' ); ?> <span><?php esc_html_e( 'is reused, or refreshed automatically when it is close to expiry.', 'microsoft-365-oauth-mailer' ); ?></span></li>
				<li><code>POST /v1.0/me/sendMail</code> <span><?php esc_html_e( 'delivers the message to Microsoft Graph.', 'microsoft-365-oauth-mailer' ); ?></span></li>
				<li><?php esc_html_e( 'HTTP 202 Accepted', 'microsoft-365-oauth-mailer' ); ?> <span><?php esc_html_e( 'means Microsoft 365 has taken responsibility for delivery.', 'microsoft-365-oauth-mailer' ); ?></span></li>
			</ol>

			<p class="m365om-note">
				<?php esc_html_e( 'If Microsoft 365 is not connected, this plugin stands aside completely and WordPress sends email exactly as it did before. Installing it can never stop an unconfigured site from sending.', 'microsoft-365-oauth-mailer' ); ?>
			</p>
		</div>

		<div class="m365om-card">
			<div class="m365om-card__head">
				<h2><?php esc_html_e( 'Plugin details', 'microsoft-365-oauth-mailer' ); ?></h2>
				<p><?php esc_html_e( 'Useful when asking for support. Nothing here is secret.', 'microsoft-365-oauth-mailer' ); ?></p>
			</div>

			<?php
			$account = M365OM_Settings::get_account();
			$details = array(
				__( 'Plugin version', 'microsoft-365-oauth-mailer' )      => M365OM_VERSION,
				__( 'Author', 'microsoft-365-oauth-mailer' )              => 'Manpreet Singh',
				__( 'WordPress', 'microsoft-365-oauth-mailer' )           => get_bloginfo( 'version' ),
				__( 'PHP', 'microsoft-365-oauth-mailer' )                 => PHP_VERSION,
				__( 'Token encryption', 'microsoft-365-oauth-mailer' )    => M365OM_Crypto::backend(),
				__( 'Connection', 'microsoft-365-oauth-mailer' )          => M365OM_Settings::is_connected()
					? sprintf(
						/* translators: %s: connected account email. */
						__( 'Connected as %s', 'microsoft-365-oauth-mailer' ),
						'' !== $account['email'] ? $account['email'] : __( 'unknown account', 'microsoft-365-oauth-mailer' )
					)
					: __( 'Not connected', 'microsoft-365-oauth-mailer' ),
				__( 'Debug logging', 'microsoft-365-oauth-mailer' )       => M365OM_Logger::is_enabled()
					? __( 'On', 'microsoft-365-oauth-mailer' )
					: __( 'Off', 'microsoft-365-oauth-mailer' ),
				__( 'Authorization endpoint', 'microsoft-365-oauth-mailer' ) => 'https://login.microsoftonline.com/{tenant}/oauth2/v2.0/authorize',
				__( 'Token endpoint', 'microsoft-365-oauth-mailer' )      => 'https://login.microsoftonline.com/{tenant}/oauth2/v2.0/token',
				__( 'Graph endpoint', 'microsoft-365-oauth-mailer' )      => 'https://graph.microsoft.com/v1.0/me/sendMail',
				__( 'Scopes requested', 'microsoft-365-oauth-mailer' )    => M365OM_OAuth::SCOPES,
				__( 'Attachment limit', 'microsoft-365-oauth-mailer' )    => sprintf(
					/* translators: %s: formatted size. */
					__( '%s per file and per message', 'microsoft-365-oauth-mailer' ),
					size_format( M365OM_Mailer::MAX_ATTACHMENT_BYTES )
				),
				__( 'Log entries kept', 'microsoft-365-oauth-mailer' )    => (string) M365OM_Logger::MAX_ENTRIES,
			);
			?>

			<table class="m365om-table">
				<tbody>
				<?php foreach ( $details as $label => $value ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( $label ); ?></th>
						<td><?php echo esc_html( (string) $value ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<p class="m365om-note">
				<?php esc_html_e( 'Stored in the WordPress options table: m365om_settings, m365om_access_token, m365om_refresh_token, m365om_token_expires, m365om_account, m365om_auth_error and m365om_log. The client secret and both tokens are encrypted with a key derived from this site\'s WordPress salts, and every one of these options is deleted when the plugin is deleted.', 'microsoft-365-oauth-mailer' ); ?>
			</p>
		</div>

		<div class="m365om-card">
			<div class="m365om-card__head">
				<h2><?php esc_html_e( 'Common problems', 'microsoft-365-oauth-mailer' ); ?></h2>
				<p><?php esc_html_e( 'Turn on debug logging first, reproduce the problem, then read the Logs page.', 'microsoft-365-oauth-mailer' ); ?></p>
			</div>

			<?php
			$problems = array(
				array(
					__( 'invalid_client, AADSTS7000215', 'microsoft-365-oauth-mailer' ),
					__( 'The Secret ID was pasted instead of the secret Value. Create a new client secret and copy the Value column.', 'microsoft-365-oauth-mailer' ),
				),
				array(
					__( 'AADSTS7000222', 'microsoft-365-oauth-mailer' ),
					__( 'The client secret has expired. Create a new one and save it here.', 'microsoft-365-oauth-mailer' ),
				),
				array(
					__( 'AADSTS50011, redirect_uri_mismatch', 'microsoft-365-oauth-mailer' ),
					__( 'The URI registered in Entra is not identical to the Redirect URI above. Copy it again with the Copy button.', 'microsoft-365-oauth-mailer' ),
				),
				array(
					__( 'AADSTS65001, consent required', 'microsoft-365-oauth-mailer' ),
					__( 'Nobody has consented to Mail.Send. Ask an administrator to click Grant admin consent under API permissions.', 'microsoft-365-oauth-mailer' ),
				),
				array(
					__( 'HTTP 401 after it was working', 'microsoft-365-oauth-mailer' ),
					__( 'The refresh token was revoked, usually by a password change, a revoked session or withdrawn consent. Reconnect Microsoft 365.', 'microsoft-365-oauth-mailer' ),
				),
				array(
					__( 'HTTP 403, ErrorAccessDenied', 'microsoft-365-oauth-mailer' ),
					__( 'Mail.Send is missing or unconsented, or a tenant policy or Exchange Online restriction blocks this mailbox from sending.', 'microsoft-365-oauth-mailer' ),
				),
				array(
					__( 'HTTP 404, MailboxNotEnabledForRESTAPI', 'microsoft-365-oauth-mailer' ),
					__( 'The signed-in account has no Exchange Online mailbox or no licence that includes one. Connect an account that has a mailbox.', 'microsoft-365-oauth-mailer' ),
				),
				array(
					__( 'HTTP 429', 'microsoft-365-oauth-mailer' ),
					__( 'Microsoft is throttling this mailbox. The plugin waits once and retries; sustained volume needs to be slowed down at the source.', 'microsoft-365-oauth-mailer' ),
				),
				array(
					__( 'Sign-in request expired or already used', 'microsoft-365-oauth-mailer' ),
					__( 'The security token for a connection attempt lasts ten minutes and works once. Start again from Connect Microsoft 365.', 'microsoft-365-oauth-mailer' ),
				),
			);
			?>

			<table class="m365om-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'What you see', 'microsoft-365-oauth-mailer' ); ?></th>
						<th scope="col"><?php esc_html_e( 'What it means', 'microsoft-365-oauth-mailer' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $problems as $problem ) : ?>
					<tr>
						<th scope="row"><code><?php echo esc_html( $problem[0] ); ?></code></th>
						<td><?php echo esc_html( $problem[1] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>

		<div class="m365om-card">
			<div class="m365om-card__head">
				<h2><?php esc_html_e( 'Good to know', 'microsoft-365-oauth-mailer' ); ?></h2>
			</div>

			<ul class="m365om-list">
				<li><?php esc_html_e( 'Security Defaults can stay switched on. This plugin uses modern authentication, so it does not need SMTP AUTH and never sees a mailbox password.', 'microsoft-365-oauth-mailer' ); ?></li>
				<li><?php esc_html_e( 'OAuth does not override tenant policy. Conditional access, authentication policies, licensing and mail-flow rules can still block sending.', 'microsoft-365-oauth-mailer' ); ?></li>
				<li><?php esc_html_e( 'Email is always sent as the connected account. Microsoft does not allow /me/sendMail to forge a different From address, so a From Email you configure is applied as Reply-To instead.', 'microsoft-365-oauth-mailer' ); ?></li>
				<li><?php esc_html_e( 'Attachments are sent inline, so each file and each message must stay under three megabytes. Larger files need an upload session, which is planned for a future version.', 'microsoft-365-oauth-mailer' ); ?></li>
				<li><?php esc_html_e( 'Rotating your WordPress salts invalidates the stored tokens on purpose. Reconnect Microsoft 365 afterwards.', 'microsoft-365-oauth-mailer' ); ?></li>
			</ul>
		</div>
		<?php
	}

	/**
	 * Send Test tab.
	 *
	 * @param bool $connected Connection state.
	 * @return void
	 */
	private function render_test_tab( bool $connected ): void {
		$settings  = M365OM_Settings::all();
		$recipient = '' !== $settings['test_recipient'] ? $settings['test_recipient'] : (string) get_option( 'admin_email' );
		$account   = M365OM_Settings::get_account();
		?>
		<div class="m365om-card">
			<div class="m365om-card__head">
				<h2><?php esc_html_e( 'Send a test email', 'microsoft-365-oauth-mailer' ); ?></h2>
				<p><?php esc_html_e( 'Delivered immediately through Microsoft Graph, using exactly the same path as every wp_mail() call on this site.', 'microsoft-365-oauth-mailer' ); ?></p>
			</div>

			<?php if ( ! $connected ) : ?>
				<div class="m365om-alert is-warn">
					<strong><?php esc_html_e( 'Not connected.', 'microsoft-365-oauth-mailer' ); ?></strong>
					<?php esc_html_e( 'Connect Microsoft 365 at the top of this page before sending a test.', 'microsoft-365-oauth-mailer' ); ?>
				</div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'm365om_send_test' ); ?>
				<input type="hidden" name="action" value="m365om_send_test" />

				<div class="m365om-field">
					<label for="m365om_test_recipient"><?php esc_html_e( 'Test Recipient', 'microsoft-365-oauth-mailer' ); ?></label>
					<div class="m365om-field__control">
						<div class="m365om-inputgroup">
							<input name="m365om_test_recipient" id="m365om_test_recipient" type="email" class="m365om-input" value="<?php echo esc_attr( $recipient ); ?>" required <?php disabled( ! $connected ); ?> />
							<button type="submit" class="m365om-btn is-primary" <?php disabled( ! $connected ); ?>>
								<?php esc_html_e( 'Send Test Email', 'microsoft-365-oauth-mailer' ); ?>
							</button>
						</div>
						<p class="m365om-hint"><?php esc_html_e( 'A success message means Microsoft Graph accepted the message with HTTP 202.', 'microsoft-365-oauth-mailer' ); ?></p>
					</div>
				</div>
			</form>

			<div class="m365om-preview">
				<span class="m365om-preview__label"><?php esc_html_e( 'What will be sent', 'microsoft-365-oauth-mailer' ); ?></span>
				<dl>
					<dt><?php esc_html_e( 'From', 'microsoft-365-oauth-mailer' ); ?></dt>
					<dd><?php echo esc_html( '' !== $account['email'] ? $account['email'] : __( 'the connected Microsoft account', 'microsoft-365-oauth-mailer' ) ); ?></dd>
					<dt><?php esc_html_e( 'Subject', 'microsoft-365-oauth-mailer' ); ?></dt>
					<dd><?php esc_html_e( 'Microsoft 365 OAuth Mailer Test', 'microsoft-365-oauth-mailer' ); ?></dd>
					<dt><?php esc_html_e( 'Format', 'microsoft-365-oauth-mailer' ); ?></dt>
					<dd><?php esc_html_e( 'HTML', 'microsoft-365-oauth-mailer' ); ?></dd>
					<dt><?php esc_html_e( 'Reply-To', 'microsoft-365-oauth-mailer' ); ?></dt>
					<dd><?php echo esc_html( '' !== $settings['from_email'] ? $settings['from_email'] : __( 'not set', 'microsoft-365-oauth-mailer' ) ); ?></dd>
				</dl>
			</div>
		</div>
		<?php
	}

	/**
	 * Logs tab.
	 *
	 * @return void
	 */
	private function render_logs_tab(): void {
		$enabled = M365OM_Logger::is_enabled();
		$entries = M365OM_Logger::get_entries();
		$format  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		?>
		<div class="m365om-card">
			<div class="m365om-card__head m365om-card__head--row">
				<div>
					<h2><?php esc_html_e( 'Debug Log', 'microsoft-365-oauth-mailer' ); ?></h2>
					<p>
						<?php
						printf(
							/* translators: %d: number of stored entries. */
							esc_html__( 'The most recent %d events are kept. Client secrets, tokens and authorization codes are never recorded.', 'microsoft-365-oauth-mailer' ),
							(int) M365OM_Logger::MAX_ENTRIES
						);
						?>
					</p>
				</div>
				<div class="m365om-card__tools">
					<span class="m365om-chip <?php echo esc_attr( $enabled ? 'is-ok' : 'is-muted' ); ?>">
						<?php echo esc_html( $enabled ? __( 'Logging on', 'microsoft-365-oauth-mailer' ) : __( 'Logging off', 'microsoft-365-oauth-mailer' ) ); ?>
					</span>
					<?php if ( ! empty( $entries ) ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php wp_nonce_field( 'm365om_clear_log' ); ?>
							<input type="hidden" name="action" value="m365om_clear_log" />
							<button type="submit" id="m365om-clear-log" class="m365om-btn is-ghost"><?php esc_html_e( 'Clear log', 'microsoft-365-oauth-mailer' ); ?></button>
						</form>
					<?php endif; ?>
				</div>
			</div>

			<?php if ( ! $enabled ) : ?>
				<div class="m365om-alert is-info">
					<strong><?php esc_html_e( 'Debug logging is disabled.', 'microsoft-365-oauth-mailer' ); ?></strong>
					<?php esc_html_e( 'Turn on Enable Debug Logging on the Settings tab to start recording events.', 'microsoft-365-oauth-mailer' ); ?>
				</div>
			<?php endif; ?>

			<?php if ( empty( $entries ) ) : ?>
				<div class="m365om-empty">
					<span class="m365om-empty__mark" aria-hidden="true"></span>
					<p><strong><?php esc_html_e( 'Nothing logged yet', 'microsoft-365-oauth-mailer' ); ?></strong></p>
					<p><?php esc_html_e( 'Connection attempts, token refreshes and Microsoft Graph responses will appear here.', 'microsoft-365-oauth-mailer' ); ?></p>
				</div>
			<?php else : ?>
				<div class="m365om-log" role="region" aria-label="<?php esc_attr_e( 'Debug log entries', 'microsoft-365-oauth-mailer' ); ?>" tabindex="0">
					<?php foreach ( $entries as $entry ) : ?>
						<?php $level = $this->log_level( $entry['message'] ); ?>
						<div class="m365om-log__row is-<?php echo esc_attr( $level ); ?>">
							<time datetime="<?php echo esc_attr( $entry['time'] ? gmdate( 'c', $entry['time'] ) : '' ); ?>">
								<?php echo esc_html( $entry['time'] ? wp_date( $format, $entry['time'] ) : '-' ); ?>
							</time>
							<span class="m365om-log__msg"><?php echo esc_html( $entry['message'] ); ?></span>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Rough severity for a log line, used only for colour coding.
	 *
	 * @param string $message Log message.
	 * @return string One of ok, warn, error, info.
	 */
	private function log_level( string $message ): string {
		$lower = strtolower( $message );

		if ( str_contains( $lower, 'failed' ) || str_contains( $lower, 'rejected' ) || str_contains( $lower, 'error' ) ) {
			return 'error';
		}

		if ( str_contains( $lower, 'retry' ) || str_contains( $lower, 'skipping' ) || str_contains( $lower, 'unavailable' ) ) {
			return 'warn';
		}

		if ( str_contains( $lower, 'success' ) || str_contains( $lower, 'accepted' ) || str_contains( $lower, 'established' ) ) {
			return 'ok';
		}

		return 'info';
	}
}
