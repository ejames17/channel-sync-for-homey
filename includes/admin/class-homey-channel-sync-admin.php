<?php
/**
 * Admin Settings Class.
 *
 * Renders and handles options for the ejames Channel Sync settings screen,
 * containing credentials, tabbed interfaces, listing mappings, feature toggles,
 * and background WP-Cron intervals.
 *
 * @package HomeyChannelSync
 */

declare(strict_types=1);

// phpcs:disable

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class Homey_Channel_Sync_Admin {

	/**
	 * Options array cache.
	 *
	 * @var array<string, mixed>
	 */
	private array $options;

	/**
	 * Constructor.
	 *
	 * Hooks up menus, options, styles, and AJAX handlers.
	 */
	public function __construct() {
		// Initialize options
		$this->options = get_option( 'ejames_channel_sync_options', $this->get_defaults() );

		// Hook WordPress Admin actions
		add_action( 'admin_menu', array( $this, 'add_settings_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings_and_save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );

		// AJAX endpoints
		add_action( 'wp_ajax_ejames_channel_sync_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_ejames_channel_sync_exchange_code', array( $this, 'ajax_exchange_code' ) );
		add_action( 'wp_ajax_ejames_channel_sync_connect_longlife', array( $this, 'ajax_connect_longlife' ) );
		add_action( 'wp_ajax_ejames_channel_sync_disconnect', array( $this, 'ajax_disconnect' ) );
		add_action( 'wp_ajax_ejames_channel_sync_fetch_pms_inventory', array( $this, 'ajax_fetch_pms_inventory' ) );
		add_action( 'wp_ajax_ejames_channel_sync_clear_logs', array( $this, 'ajax_clear_logs' ) );
	}

	/**
	 * Fetch default plugin options.
	 *
	 * @return array<string, mixed> Default settings.
	 */
	public function get_defaults(): array {
		return array_merge(
			array(
				'active_channel'                 => 'beds24',
				'beds24_auth_method'             => 'exchange', // 'exchange' or 'longlife'
				'beds24_invite_code'             => '',
				'beds24_access_token'            => '',
				'beds24_access_token_expires_at' => 0,
				'beds24_refresh_token'           => '',
				'feature_price_sync'             => '0',
				'feature_booking_ingestion'      => '0',
				'push_pending_requests'          => '0',
				'webhook_secret'                 => '',
				'cron_schedule'                  => 'twicedaily',
				'enable_debug_log'               => '0',
			),
			Homey_Channel_Sync_Rate_Adjuster::get_default_options()
		);
	}

	/**
	 * Sanitize options array fields before saving.
	 *
	 * @param array<string, mixed>|mixed $input Option fields input array.
	 * @return array<string, mixed> Sanitized fields.
	 */
	public function sanitize_options_array( $input ): array {
		$defaults  = $this->get_defaults();
		$sanitized = array();

		if ( ! is_array( $input ) ) {
			return $defaults;
		}

		$sanitized['active_channel']                 = sanitize_text_field( $input['active_channel'] ?? $defaults['active_channel'] );
		$sanitized['beds24_auth_method']             = sanitize_text_field( $input['beds24_auth_method'] ?? $defaults['beds24_auth_method'] );
		$sanitized['beds24_invite_code']             = sanitize_text_field( $input['beds24_invite_code'] ?? $defaults['beds24_invite_code'] );
		$sanitized['beds24_access_token']            = sanitize_text_field( $input['beds24_access_token'] ?? $defaults['beds24_access_token'] );
		$sanitized['beds24_access_token_expires_at'] = (int) ( $input['beds24_access_token_expires_at'] ?? $defaults['beds24_access_token_expires_at'] );
		$sanitized['beds24_refresh_token']           = sanitize_text_field( $input['beds24_refresh_token'] ?? $defaults['beds24_refresh_token'] );
		$sanitized['feature_price_sync']             = isset( $input['feature_price_sync'] ) && '1' === (string) $input['feature_price_sync'] ? '1' : '0';
		$sanitized['feature_booking_ingestion']      = isset( $input['feature_booking_ingestion'] ) && '1' === (string) $input['feature_booking_ingestion'] ? '1' : '0';
		$sanitized['push_pending_requests']          = isset( $input['push_pending_requests'] ) && '1' === (string) $input['push_pending_requests'] ? '1' : '0';
		$sanitized['webhook_secret']                 = sanitize_text_field( (string) ( $input['webhook_secret'] ?? $defaults['webhook_secret'] ) );
		$sanitized['cron_schedule']                  = sanitize_text_field( $input['cron_schedule'] ?? $defaults['cron_schedule'] );
		$sanitized['enable_debug_log']               = isset( $input['enable_debug_log'] ) && '1' === (string) $input['enable_debug_log'] ? '1' : '0';

		$rate_sanitized = Homey_Channel_Sync_Rate_Adjuster::sanitize_options( $input );

		return array_merge( $sanitized, $rate_sanitized );
	}

	/**
	 * Register submenu page under listings menu.
	 *
	 * Falls back to a main top-level menu page if listing post-type is absent.
	 */
	public function add_settings_menu(): void {
		// Attach to Homey listings custom top-level admin menu page
		$parent_slug = 'homey-listings';

		if ( ! post_type_exists( 'listing' ) ) {
			// Fallback to top-level menu if Homey theme listings are not defined
			add_menu_page(
				esc_html__( 'ejames Channel Sync', 'ejames-channel-sync-homey' ),
				esc_html__( 'ejames Channel Sync', 'ejames-channel-sync-homey' ),
				'manage_options',
				'ejames-channel-sync-homey',
				array( $this, 'render_settings_page' ),
				'dashicons-update',
				30
			);
		} else {
			add_submenu_page(
				$parent_slug,
				esc_html__( 'Channel Sync Settings', 'ejames-channel-sync-homey' ),
				esc_html__( 'Channel Sync', 'ejames-channel-sync-homey' ),
				'manage_options',
				'ejames-channel-sync-homey',
				array( $this, 'render_settings_page' )
			);
		}
	}

	/**
	 * Register assets like Javascript or CSS on Settings Page only.
	 *
	 * @param string $hook_suffix Page hook context.
	 */
	public function enqueue_admin_assets( string $hook_suffix ): void {
		if ( ! str_contains( $hook_suffix, 'ejames-channel-sync-homey' ) ) {
			return;
		}

		$beds24_connected = ! empty( $this->options['beds24_access_token'] );
		$active_tab       = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : 'channels';

		// Pre-fetch Beds24 live inventory in PHP to inject as a local JS object (minimizes roundtrips)
		$pms_inventory = array();
		if ( $beds24_connected && $active_tab === 'mappings' ) {
			$adapter      = new Homey_Channel_Sync_Beds24_Adapter();
			$access_token = $adapter->get_valid_access_token( $this->options );
			if ( ! empty( $access_token ) ) {
				$pms_inventory = $adapter->get_properties_and_rooms(
					array(
						'beds24_access_token' => $access_token,
					)
				);
				if ( ! is_array( $pms_inventory ) ) {
					$pms_inventory = array();
				}
			}
		}

		// Pre-fetch Homey location taxonomy terms and mapped listing counts on settings tab.
		$taxonomy_data = array(
			'listing_city' => array(),
			'listing_area' => array(),
		);
		if ( $active_tab === 'settings' ) {
			$taxonomy_data = Homey_Channel_Sync_Rate_Adjuster::get_location_taxonomy_terms();
		}

		$rate_i18n = array(
			'selectTerm'       => __( '-- Select Term --', 'ejames-channel-sync-homey' ),
			'noTermsAvailable' => __( 'No terms available', 'ejames-channel-sync-homey' ),
			'areaCityLabel'    => __( 'Area / City (listing_city)', 'ejames-channel-sync-homey' ),
			'subareaLabel'     => __( 'Subarea (listing_area)', 'ejames-channel-sync-homey' ),
			'modePercentage'   => __( 'Percentage (%)', 'ejames-channel-sync-homey' ),
			'modeFixed'        => __( 'Fixed ($/night)', 'ejames-channel-sync-homey' ),
			'modeExclude'      => __( 'Exclude (Keep Raw PMS Rate)', 'ejames-channel-sync-homey' ),
			'floorPlaceholder' => __( 'Global default', 'ejames-channel-sync-homey' ),
			'rawRateLabel'     => __( 'Raw ($100.00)', 'ejames-channel-sync-homey' ),
			'clampedSuffix'    => __( '(floor clamped)', 'ejames-channel-sync-homey' ),
			'nonPosSuffix'     => __( '(min positive guard)', 'ejames-channel-sync-homey' ),
			'examplePrefix'    => __( 'Example:', 'ejames-channel-sync-homey' ),
			'pmsRateLabel'     => __( 'PMS rate', 'ejames-channel-sync-homey' ),
			'webRateLabel'     => __( 'Website nightly rate', 'ejames-channel-sync-homey' ),
			'matchedSingular'  => __( '1 mapped listing', 'ejames-channel-sync-homey' ),
			'matchedPlural'    => __( '%d mapped listings', 'ejames-channel-sync-homey' ),
			'moveUp'           => __( 'Move Up', 'ejames-channel-sync-homey' ),
			'moveDown'         => __( 'Move Down', 'ejames-channel-sync-homey' ),
			'remove'           => __( 'Remove', 'ejames-channel-sync-homey' ),
		);

		// Inline custom CSS for a highly polished, modern Admin UI experience
		$custom_css = "
			.homey-sync-wrap { margin-top: 20px; max-width: 1100px; font-family: -apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Oxygen-Sans,Ubuntu,Cantarell,sans-serif; }
			.homey-sync-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 25px; background: #fff; padding: 15px 25px; border-radius: 4px; box-shadow: 0 1px 3px rgba(0,0,0,0.05); border-left: 4px solid #f15a24; }
			.homey-sync-header h1 { margin: 0; font-size: 23px; font-weight: 600; color: #1d2327; }
			.homey-sync-logo-text { font-weight: 300; color: #72777c; }
			.homey-sync-card { background: #fff; border: 1px solid #c3c4c7; border-radius: 4px; box-shadow: 0 1px 1px rgba(0,0,0,0.04); padding: 25px; margin-bottom: 20px; }
			.homey-sync-card-title { font-size: 18px; margin: 0 0 20px 0; padding-bottom: 10px; border-bottom: 1px solid #f0f0f1; font-weight: 600; color: #2c3338; }
			.nav-tab-wrapper { margin-bottom: 25px; border-bottom: 1px solid #c3c4c7; }
			.nav-tab { font-weight: 600; font-size: 14px; padding: 8px 16px; margin-bottom: -1px; }
			.nav-tab-active { border-bottom: 1px solid #f1f1f1; background: #f1f1f1; }
			.coming-soon-badge { background-color: #8c8f94; color: #fff; font-size: 9px; font-weight: 700; text-transform: uppercase; padding: 2px 6px; border-radius: 3px; margin-left: 8px; vertical-align: middle; display: inline-block; }
			.coming-soon-card { opacity: 0.65; cursor: not-allowed; }
			.coming-soon-card * { pointer-events: none; }
			.homey-sync-status-box { padding: 15px; border-radius: 4px; margin-bottom: 20px; font-weight: 500; display: flex; align-items: center; justify-content: space-between; }
			.homey-sync-status-success { background: #edfaef; border-left: 4px solid #46b450; color: #255d28; }
			.homey-sync-status-error { background: #fcf0f1; border-left: 4px solid #d63638; color: #7a1d20; }
			.homey-sync-status-info { background: #f0f6fc; border-left: 4px solid #0a4b78; color: #0a4b78; }
			.form-table th { font-weight: 600; color: #2c3338; width: 220px; }
			.homey-sync-btn-primary { background-color: #f15a24 !important; border-color: #f15a24 !important; color: #fff !important; }
			.homey-sync-btn-primary:hover { background-color: #d44c1b !important; border-color: #d44c1b !important; }
			.homey-sync-badge { background: #e0f2fe; color: #0369a1; padding: 3px 8px; border-radius: 12px; font-size: 11px; font-weight: 600; display: inline-block; }
			.mapping-thumb { width: 50px; height: 50px; border-radius: 4px; object-fit: cover; border: 1px solid #ccd0d4; background: #f0f0f1; }
			.channel-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 15px; margin-bottom: 25px; }
			.channel-option { border: 2px solid #ccd0d4; border-radius: 6px; padding: 15px; text-align: center; cursor: pointer; transition: all 0.2s ease; position: relative; }
			.channel-option.selected { border-color: #f15a24; background: #fffcf9; }
			.channel-option input[type=radio] { position: absolute; top: 10px; right: 10px; }
			.channel-option-logo { font-size: 32px; margin-bottom: 10px; color: #50575e; }
			.channel-option-name { font-weight: 600; font-size: 14px; color: #2c3338; }
			.test-connection-loader { display: none; margin-left: 10px; vertical-align: middle; }
			.sync-progress-console { background: #1e1e1e; color: #39ff14; font-family: monospace; padding: 15px; border-radius: 4px; max-height: 200px; overflow-y: auto; margin-top: 15px; font-size: 12px; display: none; }
			.auth-details-table { width: 100%; border-collapse: collapse; margin-top: 15px; background: #fcfcfc; border: 1px solid #e5e5e5; }
			.auth-details-table th, .auth-details-table td { padding: 10px 15px; text-align: left; border-bottom: 1px solid #e5e5e5; }
			.auth-details-table th { font-weight: 600; background: #f6f6f6; width: 200px; }

			/* Dynamic Mapping Layout Classes */
			.homey-sync-actions-row { display: flex; align-items: center; justify-content: space-between; margin-bottom: 15px; flex-wrap: wrap; gap: 10px; }
			.homey-sync-actions-left { display: flex; align-items: center; gap: 10px; }
			.homey-sync-actions-right { display: flex; align-items: center; gap: 15px; }
			.manual-mode-active .homey-pms-dropdown-wrap { display: none !important; }
			.manual-mode-active .homey-pms-manual-wrap { display: block !important; }
			.homey-pms-dropdown-wrap { display: flex; flex-direction: column; gap: 8px; }
			.homey-pms-dropdown-wrap select { width: 100% !important; max-width: 250px; }
			.homey-pms-manual-wrap { display: none; }
			.mapping-match-high { background-color: #edfaef !important; transition: background-color 0.5s ease; }
			.mapping-match-badge { display: inline-block; padding: 2px 6px; border-radius: 3px; font-size: 10px; font-weight: 700; margin-left: 5px; }
			.mapping-match-badge.high { background: #46b450; color: #fff; }
			.mapping-match-badge.none { display: none; }

			/* Web Rate Adjustment Admin Styles */
			.homey-rate-preview-box { background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 6px; padding: 14px 16px; margin-top: 12px; display: flex; flex-wrap: wrap; align-items: center; gap: 12px; }
			.homey-rate-preview-result { font-size: 14px; font-weight: 600; color: #0f172a; }
			.homey-rate-preview-arrow { color: #f15a24; font-weight: 700; margin: 0 6px; }
			.homey-rate-preview-clamp { display: inline-block; background: #fef3c7; color: #92400e; font-size: 11px; font-weight: 600; padding: 2px 7px; border-radius: 10px; margin-left: 6px; }
			.homey-rate-badge { display: inline-block; padding: 3px 8px; border-radius: 12px; font-size: 11px; font-weight: 600; line-height: 1.3; margin-bottom: 6px; }
			.homey-rate-badge-global { background: #e0f2fe; color: #0369a1; }
			.homey-rate-badge-listing_city { background: #ede9fe; color: #6d28d9; }
			.homey-rate-badge-listing_area { background: #fce7f3; color: #be185d; }
			.homey-rate-badge-listing { background: #dcfce7; color: #15803d; }
			.homey-rate-badge-excluded { background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; }
			.homey-rate-badge-disabled { background: #f3f4f6; color: #6b7280; }
			.homey-listing-override-wrap { display: flex; flex-direction: column; gap: 6px; }
			.homey-listing-override-fields { display: flex; flex-wrap: wrap; gap: 5px; align-items: center; }
			.homey-listing-override-fields select, .homey-listing-override-fields input { font-size: 12px; height: 28px; min-height: 28px; padding: 2px 6px; }
			.homey-area-rules-table th, .homey-area-rules-table td { vertical-align: middle !important; padding: 8px 6px !important; }
			.homey-area-rules-table input[type=number], .homey-area-rules-table select { max-width: 100%; }
			.homey-priority-pill { display: inline-block; min-width: 24px; text-align: center; background: #f1f5f9; color: #334155; font-weight: 700; font-size: 11px; padding: 2px 6px; border-radius: 10px; }
			.homey-rule-actions { display: flex; gap: 4px; align-items: center; }
		";
		wp_register_style( 'homey-sync-admin-css', false );
		wp_enqueue_style( 'homey-sync-admin-css' );
		wp_add_inline_style( 'homey-sync-admin-css', $custom_css );

		// Inline Javascript for AJAX requests
		$custom_js = "
			jQuery(document).ready(function($) {
				// Handle Tab Auth Method Toggle
				$('#beds24_auth_method').on('change', function() {
					var method = $(this).val();
					if (method === 'exchange') {
						$('#exchange-method-container').show();
						$('#longlife-method-container').hide();
					} else {
						$('#exchange-method-container').hide();
						$('#longlife-method-container').show();
					}
				});

				// Handle Screenshot Guide Toggle
				$('#homey-toggle-screenshot').on('click', function(e) {
					e.preventDefault();
					$('#homey-screenshot-guide').slideToggle();
				});

				// Exchange Invite Code & Connect
				$('#homey-sync-exchange-btn').on('click', function(e) {
					e.preventDefault();
					var button = $(this);
					var inviteInput = $('#beds24_invite_code');
					var statusBox = $('#connection-status-msg');
					var loader = $('.test-connection-loader');

					if (!inviteInput.val().trim()) {
						statusBox.addClass('homey-sync-status-error').html('Please enter an Invite Code.').fadeIn();
						return;
					}

					button.prop('disabled', true);
					loader.show();
					statusBox.hide().removeClass('homey-sync-status-success homey-sync-status-error');

					var data = {
						action: 'ejames_channel_sync_exchange_code',
						security: '" . wp_create_nonce( 'ejames_channel_sync_auth_nonce' ) . "',
						invite_code: inviteInput.val()
					};

					$.post(ajaxurl, data, function(response) {
						loader.hide();
						if (response.success) {
							statusBox.addClass('homey-sync-status-success').html(response.data.message).fadeIn();
							setTimeout(function() {
								location.reload();
							}, 1500);
						} else {
							button.prop('disabled', false);
							statusBox.addClass('homey-sync-status-error').html('Error: ' + response.data.message).fadeIn();
						}
					}).fail(function() {
						loader.hide();
						button.prop('disabled', false);
						statusBox.addClass('homey-sync-status-error').html('An unexpected server error occurred during authentication exchange.').fadeIn();
					});
				});

				// Connect via Long-Life Token
				$('#homey-sync-longlife-btn').on('click', function(e) {
					e.preventDefault();
					var button = $(this);
					var tokenInput = $('#beds24_longlife_token');
					var statusBox = $('#connection-status-msg');
					var loader = $('.test-connection-loader');

					if (!tokenInput.val().trim()) {
						statusBox.addClass('homey-sync-status-error').html('Please enter a Long-Life Token.').fadeIn();
						return;
					}

					button.prop('disabled', true);
					loader.show();
					statusBox.hide().removeClass('homey-sync-status-success homey-sync-status-error');

					var data = {
						action: 'ejames_channel_sync_connect_longlife',
						security: '" . wp_create_nonce( 'ejames_channel_sync_auth_nonce' ) . "',
						longlife_token: tokenInput.val()
					};

					$.post(ajaxurl, data, function(response) {
						loader.hide();
						if (response.success) {
							statusBox.addClass('homey-sync-status-success').html(response.data.message).fadeIn();
							setTimeout(function() {
								location.reload();
							}, 1500);
						} else {
							button.prop('disabled', false);
							statusBox.addClass('homey-sync-status-error').html('Error: ' + response.data.message).fadeIn();
						}
					}).fail(function() {
						loader.hide();
						button.prop('disabled', false);
						statusBox.addClass('homey-sync-status-error').html('An unexpected server error occurred during token verification.').fadeIn();
					});
				});

				// Disconnect Action
				$('.homey-sync-disconnect-btn').on('click', function(e) {
					e.preventDefault();
					if (!confirm('Are you sure you want to disconnect from Beds24 and clear your API credentials?')) {
						return;
					}
					var button = $(this);
					var statusBox = $('#connection-status-msg');
					var loader = $('.test-connection-loader');

					button.prop('disabled', true);
					loader.show();

					var data = {
						action: 'ejames_channel_sync_disconnect',
						security: '" . wp_create_nonce( 'ejames_channel_sync_auth_nonce' ) . "'
					};

					$.post(ajaxurl, data, function(response) {
						loader.hide();
						if (response.success) {
							statusBox.addClass('homey-sync-status-success').html(response.data.message).fadeIn();
							setTimeout(function() {
								location.reload();
							}, 1000);
						} else {
							button.prop('disabled', false);
							statusBox.addClass('homey-sync-status-error').html('Error: ' + response.data.message).fadeIn();
						}
					});
				});

				// Handle Listing Status Filter Change
				$('input[name=\"listing_status_filter\"]').on('change', function() {
					var status = $(this).val();
					var url = new URL(window.location.href);
					url.searchParams.set('status_filter', status);
					window.location.href = url.toString();
				});

				// Handle dynamic pricing feature checkbox change to enable/disable Manual Sync button
				$('input[name=\"feature_price_sync\"]').on('change', function() {
					var isChecked = $(this).is(':checked');
					var beds24Connected = " . ( $beds24_connected ? 'true' : 'false' ) . ";
					var triggerBtn = $('#homey-sync-trigger');
					var featureWarning = $('#homey-sync-feature-warning');

					if (beds24Connected) {
						if (isChecked) {
							triggerBtn.prop('disabled', false);
							featureWarning.fadeOut();
						} else {
							triggerBtn.prop('disabled', true);
							featureWarning.fadeIn();
						}
					}
				});

				// Active Tab Selection Helper
				$('.channel-option').on('click', function() {
					if (!$(this).hasClass('coming-soon-card')) {
						$('.channel-option').removeClass('selected');
						$(this).addClass('selected');
						$(this).find('input[type=radio]').prop('checked', true);
					}
				});

				// Active Stored Connection Test
				$('#homey-sync-test-conn').on('click', function(e) {
					e.preventDefault();
					var button = $(this);
					var statusBox = $('#connection-status-msg');
					var loader = $('.test-connection-loader');

					button.prop('disabled', true);
					loader.show();
					statusBox.hide().removeClass('homey-sync-status-success homey-sync-status-error');

					var data = {
						action: 'ejames_channel_sync_test_connection',
						security: '" . wp_create_nonce( 'ejames_channel_sync_test_connection_nonce' ) . "'
					};

					$.post(ajaxurl, data, function(response) {
						loader.hide();
						button.prop('disabled', false);
						statusBox.addClass(response.success ? 'homey-sync-status-success' : 'homey-sync-status-error').html(response.data.message).fadeIn();
					});
				});

				// Handle Sync Now Click
				$('#homey-sync-trigger').on('click', function(e) {
					e.preventDefault();
					var button = $(this);
					var progressBox = $('#sync-progress-box');
					var consoleBox = $('#sync-console');

					button.prop('disabled', true);
					progressBox.show().removeClass('homey-sync-status-success homey-sync-status-error').addClass('homey-sync-status-info').html('Initializing background rates synchronization...');
					consoleBox.show().html('>> [INFO] Connecting to Beds24 API v2\\n>> [INFO] Spawning asynchronous sync job...');

					var data = {
						action: 'ejames_channel_sync_run_now',
						security: '" . wp_create_nonce( 'ejames_channel_sync_run_now_nonce' ) . "'
					};

					var appendConsole = function(text) {
						consoleBox.append('\\n' + text);
						consoleBox.scrollTop(consoleBox[0].scrollHeight);
					};

					setTimeout(function() {
						appendConsole('>> [INFO] Loaded ' + $('#listing-count-val').val() + ' active listing mappings.');
						appendConsole('>> [INFO] Requesting daily rate matrices from Beds24 Server...');
					}, 800);

					$.post(ajaxurl, data, function(response) {
						button.prop('disabled', false);
						progressBox.removeClass('homey-sync-status-info');

						if (response.success) {
							progressBox.addClass('homey-sync-status-success').html(response.data.message);
							appendConsole('>> [SUCCESS] ' + response.data.details);
							appendConsole('>> [SUCCESS] Rates mapped & database transient caches refreshed!');
						} else {
							progressBox.addClass('homey-sync-status-error').html(response.data.message);
							appendConsole('>> [ERROR] Synchronization routine halted.');
							appendConsole('>> [ERROR] ' + response.data.error);
						}
					}).fail(function() {
						button.prop('disabled', false);
						progressBox.removeClass('homey-sync-status-info').addClass('homey-sync-status-error').html('An unexpected critical server error occurred during mapping compilation.');
						appendConsole('>> [ERROR] Request failed with status 500.');
					});
				});

				// ==========================================
				// DYNAMIC INVENTORY & DROPDOWNS CODE
				// ==========================================
				var inventory = window.homeyPmsInventory || [];

				function populateDropdowns() {
					var activeInventory = window.homeyPmsInventory || inventory || [];
					if (!activeInventory || activeInventory.length === 0) {
						return;
					}

					$('.homey-pms-row').each(function() {
						var row = $(this);
						var propSelect = row.find('.homey-pms-property-select');
						var roomSelect = row.find('.homey-pms-room-select');
						var propInput  = row.find('.homey-pms-property-input');
						var roomInput  = row.find('.homey-pms-room-input');

						var savedPropId = propInput.val();
						var savedRoomId = roomInput.val();

						// Populate Property Select Options
						propSelect.empty().append('<option value=\"\">-- Select Property --</option>');
						$.each(activeInventory, function(i, prop) {
							var selected = (String(prop.property_id) === String(savedPropId)) ? 'selected' : '';
							propSelect.append('<option value=\"' + prop.property_id + '\" ' + selected + '>' + prop.property_name + ' (ID: ' + prop.property_id + ')</option>');
						});

						// Populate nested room selects based on chosen property
						function updateRooms(propId, currentRoomId) {
							roomSelect.empty().append('<option value=\"\">-- Select Room --</option>');
							if (!propId) {
								return;
							}
							var matchedProp = activeInventory.find(function(p) { return String(p.property_id) === String(propId); });
							if (matchedProp && matchedProp.rooms) {
								$.each(matchedProp.rooms, function(j, r) {
									var selected = (String(r.room_id) === String(currentRoomId)) ? 'selected' : '';
									roomSelect.append('<option value=\"' + r.room_id + '\" ' + selected + '>' + r.room_name + ' (ID: ' + r.room_id + ')</option>');
								});
							}
						}

						// Set initial state
						if (savedPropId) {
							updateRooms(savedPropId, savedRoomId);
						}

						// Change handlers to synchronize hidden manual inputs in real-time
						propSelect.on('change', function() {
							var pId = $(this).val();
							propInput.val(pId);
							updateRooms(pId, '');
							roomInput.val('');
						});

						roomSelect.on('change', function() {
							var rId = $(this).val();
							roomInput.val(rId);
						});
					});
				}

				populateDropdowns();

				// Handle Manual Input Toggle Switch
				$('#homey-pms-manual-toggle').on('change', function() {
					var isChecked = $(this).is(':checked');
					if (isChecked) {
						$('#homey-mapping-table-wrap').addClass('manual-mode-active');
					} else {
						$('#homey-mapping-table-wrap').removeClass('manual-mode-active');
					}
				});

				// Trigger initial check on load
				if ($('#homey-pms-manual-toggle').is(':checked')) {
					$('#homey-mapping-table-wrap').addClass('manual-mode-active');
				}

				// Live Inventory Purge & Refresh Action
				$('#homey-sync-refresh-inv-btn').on('click', function(e) {
					e.preventDefault();
					var button = $(this);
					var loader = $('.test-connection-loader');
					var statusMsg = $('#automatch-status-msg');

					button.prop('disabled', true);
					loader.show();
					statusMsg.hide().removeClass('homey-sync-status-success homey-sync-status-error');

					var data = {
						action: 'ejames_channel_sync_fetch_pms_inventory',
						security: '" . wp_create_nonce( 'ejames_channel_sync_inventory_nonce' ) . "',
						force_refresh: '1'
					};

					$.post(ajaxurl, data, function(response) {
						loader.hide();
						button.prop('disabled', false);

						if (response.success) {
							inventory = response.data.inventory;
							window.homeyPmsInventory = inventory;
							populateDropdowns();
							statusMsg.addClass('homey-sync-status-success').html('Beds24 Live Inventory refreshed successfully and transient cache updated!').fadeIn();
						} else {
							statusMsg.addClass('homey-sync-status-error').html('Error: ' + response.data.message).fadeIn();
						}
					}).fail(function() {
						loader.hide();
						button.prop('disabled', false);
						statusMsg.addClass('homey-sync-status-error').html('An unexpected server error occurred during inventory refresh.').fadeIn();
					});
				});

				// ==========================================
				// FUZZY STRING SIMILARITY ENGINE (Levenshtein)
				// ==========================================
				function stringSimilarity(s1, s2) {
					var longer = s1.toLowerCase();
					var shorter = s2.toLowerCase();
					if (s1.length < s2.length) {
						longer = s2.toLowerCase();
						shorter = s1.toLowerCase();
					}
					var longerLength = longer.length;
					if (longerLength === 0) {
						return 1.0;
					}
					return (longerLength - editDistance(longer, shorter)) / parseFloat(longerLength);
				}

				function editDistance(s1, s2) {
					var costs = [];
					for (var i = 0; i <= s1.length; i++) {
						var lastValue = i;
						for (var j = 0; j <= s2.length; j++) {
							if (i == 0) {
								costs[j] = j;
							} else {
								if (j > 0) {
									var newValue = costs[j - 1];
									if (s1.charAt(i - 1) != s2.charAt(j - 1)) {
										newValue = Math.min(Math.min(newValue, lastValue), costs[j]) + 1;
									}
									costs[j - 1] = lastValue;
									lastValue = newValue;
								}
							}
						}
						if (i > 0) costs[s2.length] = lastValue;
					}
					return costs[s2.length];
				}

				// Auto Match Listings fuzzy trigger
				$('#homey-sync-automatch-btn').on('click', function(e) {
					e.preventDefault();
					var activeInventory = window.homeyPmsInventory || inventory || [];
					if (!activeInventory || activeInventory.length === 0) {
						alert('Beds24 Inventory is empty or connection is inactive. Cannot perform auto-matching.');
						return;
					}

					var matchedCount = 0;
					var statusMsg = $('#automatch-status-msg');
					statusMsg.hide().removeClass('homey-sync-status-success homey-sync-status-error').addClass('homey-sync-status-info').html('Executing fuzzy auto-matching algorithm...').fadeIn();

					$('.homey-pms-row').each(function() {
						var row = $(this);
						var title = row.find('.homey-listing-title').text().trim();
						var propSelect = row.find('.homey-pms-property-select');
						var roomSelect = row.find('.homey-pms-room-select');
						var propInput  = row.find('.homey-pms-property-input');
						var roomInput  = row.find('.homey-pms-room-input');
						var matchBadge = row.find('.mapping-match-badge');

						var bestMatch = null;
						var highestScore = 0;

						// Loop through properties and nested rooms to find highest similarity
						$.each(activeInventory, function(i, prop) {
							$.each(prop.rooms, function(j, room) {
								var scoreRoom = stringSimilarity(title, room.room_name);
								var combinedName = prop.property_name + ' ' + room.room_name;
								var scoreCombined = stringSimilarity(title, combinedName);
								
								var score = Math.max(scoreRoom, scoreCombined);
								if (score > highestScore) {
									highestScore = score;
									bestMatch = {
										property_id: prop.property_id,
										room_id: room.room_id
									};
								}
							});
						});

						// Confidence threshold > 70%
						if (bestMatch && highestScore >= 0.70) {
							propInput.val(bestMatch.property_id);
							roomInput.val(bestMatch.room_id);
							propSelect.val(bestMatch.property_id).trigger('change');
							roomSelect.val(bestMatch.room_id).trigger('change');

							row.addClass('mapping-match-high');
							matchBadge.removeClass('none').addClass('high').html('✔️ Auto-Matched (' + Math.round(highestScore * 100) + '%)');
							matchedCount++;
						}
					});

					statusMsg.removeClass('homey-sync-status-info').addClass('homey-sync-status-success').html('Fuzzy auto-matching completed successfully! Auto-matched ' + matchedCount + ' listings with confidence > 70%. Please click \"Save Settings\" below to persist changes.').fadeIn();
				});

				// ==========================================
				// DEBUG LOGS TAB AJAX HANDLERS
				// ==========================================
				$('#homey-sync-clear-logs-btn').on('click', function(e) {
					e.preventDefault();
					if (!confirm('Are you sure you want to empty the active monthly log file?')) {
						return;
					}
					var button = $(this);
					var statusBox = $('#automatch-status-msg');
					var loader = $('.test-connection-loader');
					var logConsole = $('#homey-sync-log-viewer-console');

					button.prop('disabled', true);
					loader.show();
					statusBox.hide().removeClass('homey-sync-status-success homey-sync-status-error');

					var data = {
						action: 'ejames_channel_sync_clear_logs',
						security: '" . wp_create_nonce( 'ejames_channel_sync_clear_logs_nonce' ) . "'
					};

					$.post(ajaxurl, data, function(response) {
						loader.hide();
						button.prop('disabled', false);

						if (response.success) {
							statusBox.addClass('homey-sync-status-success').html(response.data.message).fadeIn();
							logConsole.html('No logs recorded yet for this month.');
						} else {
							statusBox.addClass('homey-sync-status-error').html('Error: ' + response.data.message).fadeIn();
						}
					});
				});

				// ==========================================
				// WEB RATE ADJUSTMENT LIVE CALCULATOR & RULES
				// ==========================================
				var taxData = window.homeySyncTaxonomyData || { listing_city: [], listing_area: [] };
				var rateI18n = window.homeySyncRateI18n || {};

				function computeAdjustedRatePreview(rawRate, mode, value, rounding, minFloor) {
					if (mode === 'exclude') {
						return { rate: rawRate, clamped: false, reason: '' };
					}
					var numVal = parseFloat(value);
					if (isNaN(numVal)) numVal = 0;

					var computed = (mode === 'fixed')
						? (rawRate + numVal)
						: (rawRate * (1 + (numVal / 100)));

					computed = Math.round(computed * 1000000) / 1000000;

					var adjusted;
					if (rounding === 'floor') {
						adjusted = Math.floor(computed);
					} else if (rounding === 'ceil') {
						adjusted = Math.ceil(computed);
					} else if (rounding === 'exact') {
						adjusted = Math.round(computed * 100) / 100;
					} else {
						adjusted = Math.round(computed);
					}

					var clamped = false;
					var reason = '';
					var floorNum = parseFloat(minFloor);
					if (!isNaN(floorNum) && floorNum > 0 && adjusted < floorNum) {
						adjusted = floorNum;
						clamped = true;
						reason = 'floor';
					}
					if (adjusted <= 0) {
						adjusted = (rounding === 'exact') ? 0.01 : 1.0;
						clamped = true;
						reason = 'non_positive';
					}

					return { rate: adjusted, clamped: clamped, reason: reason };
				}

				function updatePromoStackingNotice() {
					var notice = $('#homey-promo-stacking-notice');
					if (notice.length === 0) return;

					var enabled = $('#rate_adjustment_enabled').is(':checked');
					var globalVal = parseFloat($('#rate_adjustment_value').val());
					var hasNegative = (!isNaN(globalVal) && globalVal < 0);

					if (!hasNegative) {
						$('#homey-area-rules-tbody tr.homey-area-rule-row').each(function() {
							var rMode = $(this).find('.homey-rule-mode').val();
							var rVal = parseFloat($(this).find('.homey-rule-value').val());
							if (rMode !== 'exclude' && !isNaN(rVal) && rVal < 0) {
								hasNegative = true;
								return false;
							}
						});
					}

					if (enabled && hasNegative) {
						notice.slideDown(150);
					} else {
						notice.slideUp(150);
					}
				}

				function updateGlobalRatePreview() {
					var previewOut = $('#homey-global-rate-preview-output');
					if (previewOut.length === 0) return;

					var sampleRaw = parseFloat($('#homey-rate-preview-sample').val());
					if (isNaN(sampleRaw) || sampleRaw <= 0) sampleRaw = 100;

					var mode = $('#rate_adjustment_mode').val() || 'percentage';
					var value = $('#rate_adjustment_value').val() || '0';
					var rounding = $('#rate_adjustment_rounding').val() || 'nearest';
					var minFloor = $('#rate_adjustment_min_floor').val() || '';

					var res = computeAdjustedRatePreview(sampleRaw, mode, value, rounding, minFloor);
					var clampHtml = '';
					if (res.clamped) {
						var badgeTxt = (res.reason === 'non_positive')
							? (rateI18n.nonPosSuffix || '(min positive guard)')
							: (rateI18n.clampedSuffix || '(floor clamped)');
						clampHtml = ' <span class=\"homey-rate-preview-clamp\">' + badgeTxt + '</span>';
					}

					previewOut.html(
						(rateI18n.examplePrefix || 'Example:') + ' $' + sampleRaw.toFixed(2) + ' ' +
						(rateI18n.pmsRateLabel || 'PMS rate') +
						'<span class=\"homey-rate-preview-arrow\">&rarr;</span>$' +
						res.rate.toFixed(2) + ' ' + (rateI18n.webRateLabel || 'Website nightly rate') + clampHtml
					);

					updateAllAreaRulePreviews();
					updatePromoStackingNotice();
				}

				function getTermObj(taxonomy, termId) {
					var list = taxData[taxonomy] || [];
					for (var i = 0; i < list.length; i++) {
						if (String(list[i].term_id) === String(termId)) {
							return list[i];
						}
					}
					return null;
				}

				function populateRuleTermOptions(row, selectedTermId) {
					var tax = row.find('.homey-rule-taxonomy').val() || 'listing_city';
					var termSelect = row.find('.homey-rule-term');
					var terms = taxData[tax] || [];

					termSelect.empty();
					if (terms.length === 0) {
						termSelect.append('<option value=\"\">' + (rateI18n.noTermsAvailable || 'No terms available') + '</option>');
					} else {
						termSelect.append('<option value=\"\">' + (rateI18n.selectTerm || '-- Select Term --') + '</option>');
						$.each(terms, function(idx, t) {
							var sel = (String(t.term_id) === String(selectedTermId)) ? 'selected' : '';
							termSelect.append($('<option>').val(t.term_id).text(t.name).prop('selected', !!sel));
						});
					}
					updateAreaRuleRowUI(row);
				}

				function updateAreaRuleRowUI(row) {
					var tax = row.find('.homey-rule-taxonomy').val() || 'listing_city';
					var termId = row.find('.homey-rule-term').val() || '';
					var mode = row.find('.homey-rule-mode').val() || 'percentage';
					var valInput = row.find('.homey-rule-value');
					var floorInput = row.find('.homey-rule-floor');
					var countCell = row.find('.homey-rule-matched-count');
					var previewCell = row.find('.homey-rule-preview');

					var termObj = getTermObj(tax, termId);
					var count = termObj ? (termObj.mapped_count || 0) : 0;
					if (termId) {
						var countText = (count === 1)
							? (rateI18n.matchedSingular || '1 mapped listing')
							: (rateI18n.matchedPlural || '%d mapped listings').replace('%d', count);
						countCell.html('<span class=\"homey-sync-badge\">' + countText + '</span>');
					} else {
						countCell.html('<span class=\"description\">—</span>');
					}

					if (mode === 'exclude') {
						valInput.prop('disabled', true);
						floorInput.prop('disabled', true);
						previewCell.html('<span class=\"description\">' + (rateI18n.rawRateLabel || 'Raw ($100.00)') + '</span>');
					} else {
						valInput.prop('disabled', false);
						floorInput.prop('disabled', false);

						var globalRounding = $('#rate_adjustment_rounding').val() || 'nearest';
						var globalFloor = $('#rate_adjustment_min_floor').val() || '';
						var effectiveFloor = floorInput.val() !== '' ? floorInput.val() : globalFloor;
						var res = computeAdjustedRatePreview(100, mode, valInput.val(), globalRounding, effectiveFloor);
						var clampTag = res.clamped ? ' <span class=\"homey-rate-preview-clamp\">' + (rateI18n.clampedSuffix || '(floor clamped)') + '</span>' : '';
						previewCell.html('$100.00 &rarr; <strong>$' + res.rate.toFixed(2) + '</strong>' + clampTag);
					}
				}

				function updateAllAreaRulePreviews() {
					$('#homey-area-rules-tbody tr.homey-area-rule-row').each(function() {
						updateAreaRuleRowUI($(this));
					});
				}

				function reindexAreaRuleRows() {
					$('#homey-area-rules-tbody tr.homey-area-rule-row').each(function(idx) {
						var row = $(this);
						row.find('.homey-priority-pill').text('#' + (idx + 1));
						row.find('.homey-rule-taxonomy').attr('name', 'rate_adjustment_area_rules[' + idx + '][taxonomy]');
						row.find('.homey-rule-term').attr('name', 'rate_adjustment_area_rules[' + idx + '][term_id]');
						row.find('.homey-rule-mode').attr('name', 'rate_adjustment_area_rules[' + idx + '][mode]');
						row.find('.homey-rule-value').attr('name', 'rate_adjustment_area_rules[' + idx + '][value]');
						row.find('.homey-rule-floor').attr('name', 'rate_adjustment_area_rules[' + idx + '][min_floor]');
					});
				}

				function appendNewAreaRuleRow(defaultTax) {
					var tbody = $('#homey-area-rules-tbody');
					tbody.find('.homey-area-rules-empty').remove();

					var tax = defaultTax || ((taxData.listing_city && taxData.listing_city.length > 0) ? 'listing_city' : 'listing_area');
					var idx = tbody.find('tr.homey-area-rule-row').length;

					var rowHtml =
						'<tr class=\"homey-area-rule-row\">' +
							'<td><span class=\"homey-priority-pill\">#' + (idx + 1) + '</span></td>' +
							'<td>' +
								'<select class=\"homey-rule-taxonomy\" name=\"rate_adjustment_area_rules[' + idx + '][taxonomy]\">' +
									'<option value=\"listing_city\" ' + (tax === 'listing_city' ? 'selected' : '') + '>' + (rateI18n.areaCityLabel || 'Area / City (listing_city)') + '</option>' +
									'<option value=\"listing_area\" ' + (tax === 'listing_area' ? 'selected' : '') + '>' + (rateI18n.subareaLabel || 'Subarea (listing_area)') + '</option>' +
								'</select>' +
							'</td>' +
							'<td><select class=\"homey-rule-term\" name=\"rate_adjustment_area_rules[' + idx + '][term_id]\"></select></td>' +
							'<td>' +
								'<select class=\"homey-rule-mode\" name=\"rate_adjustment_area_rules[' + idx + '][mode]\">' +
									'<option value=\"percentage\">' + (rateI18n.modePercentage || 'Percentage (%)') + '</option>' +
									'<option value=\"fixed\">' + (rateI18n.modeFixed || 'Fixed ($/night)') + '</option>' +
									'<option value=\"exclude\">' + (rateI18n.modeExclude || 'Exclude (Keep Raw PMS Rate)') + '</option>' +
								'</select>' +
							'</td>' +
							'<td><input type=\"number\" step=\"0.01\" class=\"small-text homey-rule-value\" name=\"rate_adjustment_area_rules[' + idx + '][value]\" value=\"-10\" style=\"width:80px;\" /></td>' +
							'<td><input type=\"number\" step=\"0.01\" min=\"0\" class=\"small-text homey-rule-floor\" name=\"rate_adjustment_area_rules[' + idx + '][min_floor]\" value=\"\" placeholder=\"' + (rateI18n.floorPlaceholder || 'Global default') + '\" style=\"width:95px;\" /></td>' +
							'<td class=\"homey-rule-matched-count\"><span class=\"description\">—</span></td>' +
							'<td class=\"homey-rule-preview\"></td>' +
							'<td>' +
								'<div class=\"homey-rule-actions\">' +
									'<button type=\"button\" class=\"button button-small homey-rule-move-up\" title=\"' + (rateI18n.moveUp || 'Move Up') + '\">↑</button>' +
									'<button type=\"button\" class=\"button button-small homey-rule-move-down\" title=\"' + (rateI18n.moveDown || 'Move Down') + '\">↓</button>' +
									'<button type=\"button\" class=\"button button-small homey-rule-remove\" title=\"' + (rateI18n.remove || 'Remove') + '\" style=\"color:#d63638;\">✕</button>' +
								'</div>' +
							'</td>' +
						'</tr>';

					var row = $(rowHtml);
					tbody.append(row);
					populateRuleTermOptions(row, '');
					reindexAreaRuleRows();
					updatePromoStackingNotice();
				}

				$('#rate_adjustment_enabled, #rate_adjustment_mode, #rate_adjustment_value, #rate_adjustment_rounding, #rate_adjustment_min_floor, #homey-rate-preview-sample').on('input change', function() {
					updateGlobalRatePreview();
				});

				$('#homey-add-area-rule-btn').on('click', function(e) {
					e.preventDefault();
					appendNewAreaRuleRow();
				});

				$(document).on('change', '.homey-rule-taxonomy', function() {
					populateRuleTermOptions($(this).closest('tr.homey-area-rule-row'), '');
				});

				$(document).on('input change', '.homey-rule-term, .homey-rule-mode, .homey-rule-value, .homey-rule-floor', function() {
					updateAreaRuleRowUI($(this).closest('tr.homey-area-rule-row'));
					updatePromoStackingNotice();
				});

				$(document).on('click', '.homey-rule-remove', function(e) {
					e.preventDefault();
					$(this).closest('tr.homey-area-rule-row').remove();
					reindexAreaRuleRows();
					updatePromoStackingNotice();
				});

				$(document).on('click', '.homey-rule-move-up', function(e) {
					e.preventDefault();
					var row = $(this).closest('tr.homey-area-rule-row');
					var prev = row.prev('tr.homey-area-rule-row');
					if (prev.length > 0) {
						row.insertBefore(prev);
						reindexAreaRuleRows();
					}
				});

				$(document).on('click', '.homey-rule-move-down', function(e) {
					e.preventDefault();
					var row = $(this).closest('tr.homey-area-rule-row');
					var next = row.next('tr.homey-area-rule-row');
					if (next.length > 0) {
						row.insertAfter(next);
						reindexAreaRuleRows();
					}
				});

				// Per-listing override scope toggle on Tab 2 Mappings
				$(document).on('change', '.homey-listing-override-scope', function() {
					var scope = $(this).val();
					var fieldsWrap = $(this).closest('.homey-listing-override-wrap').find('.homey-listing-override-fields');
					if (scope === 'override') {
						fieldsWrap.show();
					} else {
						fieldsWrap.hide();
					}
				});

				// Initialize previews on load
				updateGlobalRatePreview();

				// ==========================================
				// BIDIRECTIONAL RESERVATION SYNC HANDLERS
				// ==========================================
				$('#homey-sync-pull-bookings-btn').on('click', function(e) {
					e.preventDefault();
					var button = $(this);
					var statusBox = $('#homey-reservations-sync-status');
					var spinner = $('#homey-reservations-sync-spinner');

					button.prop('disabled', true);
					spinner.show();
					statusBox.hide().removeClass('homey-sync-status-success homey-sync-status-error homey-sync-status-info');
					statusBox.addClass('homey-sync-status-info').html('Pulling upcoming bookings from Beds24 API v2...').fadeIn();

					$.post(ajaxurl, {
						action: 'ejames_channel_sync_pull_bookings',
						security: '" . wp_create_nonce( 'ejames_channel_sync_reservations_nonce' ) . "'
					}, function(response) {
						spinner.hide();
						button.prop('disabled', false);
						statusBox.removeClass('homey-sync-status-info');
						if (response.success) {
							statusBox.addClass('homey-sync-status-success').html(response.data.message).fadeIn();
						} else {
							statusBox.addClass('homey-sync-status-error').html('Error: ' + (response.data && response.data.message ? response.data.message : 'Failed to pull bookings.')).fadeIn();
						}
					}).fail(function() {
						spinner.hide();
						button.prop('disabled', false);
						statusBox.removeClass('homey-sync-status-info').addClass('homey-sync-status-error').html('An unexpected server error occurred while pulling Beds24 bookings.').fadeIn();
					});
				});

				$('#homey-sync-retry-pushes-btn').on('click', function(e) {
					e.preventDefault();
					var button = $(this);
					var statusBox = $('#homey-reservations-sync-status');
					var spinner = $('#homey-reservations-sync-spinner');

					button.prop('disabled', true);
					spinner.show();
					statusBox.hide().removeClass('homey-sync-status-success homey-sync-status-error homey-sync-status-info');

					$.post(ajaxurl, {
						action: 'ejames_channel_sync_retry_failed_pushes',
						security: '" . wp_create_nonce( 'ejames_channel_sync_reservations_nonce' ) . "'
					}, function(response) {
						spinner.hide();
						button.prop('disabled', false);
						if (response.success) {
							statusBox.addClass('homey-sync-status-success').html(response.data.message).fadeIn();
						} else {
							statusBox.addClass('homey-sync-status-error').html('Error: ' + (response.data && response.data.message ? response.data.message : 'Failed retrying pushes.')).fadeIn();
						}
					}).fail(function() {
						spinner.hide();
						button.prop('disabled', false);
						statusBox.addClass('homey-sync-status-error').html('An unexpected server error occurred while retrying failed pushes.').fadeIn();
					});
				});

				$('#homey-sync-regen-secret-btn').on('click', function(e) {
					e.preventDefault();
					if (!confirm('Regenerating the webhook secret will immediately invalidate the old Webhook URL. Remember to paste the new URL into Beds24. Continue?')) {
						return;
					}
					var button = $(this);
					var statusBox = $('#homey-reservations-sync-status');
					button.prop('disabled', true);

					$.post(ajaxurl, {
						action: 'ejames_channel_sync_regenerate_webhook_secret',
						security: '" . wp_create_nonce( 'ejames_channel_sync_reservations_nonce' ) . "'
					}, function(response) {
						button.prop('disabled', false);
						if (response.success) {
							$('#beds24_webhook_url').val(response.data.webhook_url);
							statusBox.removeClass('homey-sync-status-error').addClass('homey-sync-status-success').html(response.data.message).fadeIn();
						} else {
							statusBox.removeClass('homey-sync-status-success').addClass('homey-sync-status-error').html('Error: ' + (response.data && response.data.message ? response.data.message : 'Could not regenerate secret.')).fadeIn();
						}
					}).fail(function() {
						button.prop('disabled', false);
						statusBox.removeClass('homey-sync-status-success').addClass('homey-sync-status-error').html('Server error regenerating webhook secret.').fadeIn();
					});
				});

				// ==========================================
				// BEDS24 LEGACY HOMEY iCAL IMPORT MANAGER
				// ==========================================
				function formatUtcToLocal(utcStr) {
					if (!utcStr) return '';
					var iso = String(utcStr).trim().replace(' UTC', 'Z').replace(' ', 'T');
					if (!/[Zz]|[+-]\d{2}:?\d{2}$/.test(iso)) iso += 'Z';
					var dt = new Date(iso);
					if (isNaN(dt.getTime())) return utcStr;
					try {
						return dt.toLocaleString(undefined, { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', timeZoneName: 'short' });
					} catch (e) {
						return utcStr;
					}
				}

				function updateIcalBackupBadge(count, updatedAt) {
					var restoreBtn = $('#homey-sync-restore-beds24-ical-btn');
					var badge = $('#homey-beds24-ical-backup-meta');
					count = parseInt(count || 0, 10);
					if (count > 0) {
						restoreBtn.prop('disabled', false);
						var text = 'Backup saved: ' + count + ' Homey iCal slot(s)';
						if (updatedAt) {
							text += ' (' + formatUtcToLocal(updatedAt) + ')';
						}
						badge.text(text).show();
					} else {
						restoreBtn.prop('disabled', true);
						badge.text('No disabled Homey iCal backup currently stored.').show();
					}
				}

				// Convert initial server-rendered UTC timestamps in Admin Tab 3 to browser local time
				$('.homey-cs-admin-local-dt[data-utc]').each(function() {
					var \$el = $(this);
					var localStr = formatUtcToLocal(\$el.attr('data-utc'));
					if (localStr) {
						\$el.text(localStr);
					}
				});

				function renderIcalScanResults(data) {
					var wrap = $('#homey-beds24-ical-scan-results');
					var activeSlots = data.homey_active_slots || [];
					var disabledSlots = data.homey_disabled_slots || [];
					var allSlots = activeSlots.concat(disabledSlots);

					if (allSlots.length === 0) {
						wrap.html('<p class=\"description\" style=\"margin:8px 0 0 0;\">No Homey iCal URLs were detected on mapped Beds24 rooms.</p>').show();
						return;
					}

					var html = '<table class=\"widefat striped\" style=\"margin-top:10px; font-size:12px;\">';
					html += '<thead><tr><th>Listing</th><th>Prop / Room</th><th>Slot</th><th>Current Mode</th><th>Feed URL</th></tr></thead><tbody>';
					$.each(allSlots, function(i, s) {
						var isDisabled = String(s.import || '').toLowerCase() === 'disable';
						var modeColor = isDisabled ? '#64748b' : '#b45309';
						var modeText = isDisabled ? 'Disabled' : ('Active (' + $('<div>').text(s.import).html() + ')');
						html += '<tr>' +
							'<td>' + $('<div>').text(s.listing_title + ' (#' + s.listing_id + ')').html() + '</td>' +
							'<td><code>' + $('<div>').text(s.property_id + ' / ' + s.room_id).html() + '</code></td>' +
							'<td>Slot ' + parseInt(s.slot, 10) + '</td>' +
							'<td style=\"font-weight:600; color:' + modeColor + ';\">' + modeText + '</td>' +
							'<td style=\"word-break:break-all; max-width:260px;\"><code>' + $('<div>').text(s.iCalUri).html() + '</code></td>' +
						'</tr>';
					});
					html += '</tbody></table>';
					wrap.html(html).show();
				}

				$('#homey-sync-scan-beds24-ical-btn').on('click', function(e) {
					e.preventDefault();
					var button = $(this);
					var statusBox = $('#homey-beds24-ical-status');
					var spinner = $('#homey-beds24-ical-spinner');

					button.prop('disabled', true);
					spinner.show();
					statusBox.hide().removeClass('homey-sync-status-success homey-sync-status-error homey-sync-status-info');
					statusBox.addClass('homey-sync-status-info').text('Scanning Beds24 iCal Import settings across mapped properties...').fadeIn();

					$.post(ajaxurl, {
						action: 'ejames_channel_sync_scan_beds24_ical',
						security: '" . wp_create_nonce( 'ejames_channel_sync_reservations_nonce' ) . "'
					}, function(response) {
						spinner.hide();
						button.prop('disabled', false);
						statusBox.removeClass('homey-sync-status-info');
						if (response.success) {
							statusBox.addClass('homey-sync-status-success').text(response.data.message).fadeIn();
							renderIcalScanResults(response.data);
							updateIcalBackupBadge(response.data.backup_count, response.data.backup_updated_at);
						} else {
							statusBox.addClass('homey-sync-status-error').text('Error: ' + (response.data && response.data.message ? response.data.message : 'Scan failed.')).fadeIn();
						}
					}).fail(function() {
						spinner.hide();
						button.prop('disabled', false);
						statusBox.removeClass('homey-sync-status-info').addClass('homey-sync-status-error').text('Server error while scanning Beds24 iCal settings.').fadeIn();
					});
				});

				$('#homey-sync-disable-beds24-ical-btn').on('click', function(e) {
					e.preventDefault();
					if (!confirm('This will back up and disable all active Homey iCal import slots inside Beds24 for mapped rooms (third-party feeds like Whimstay/OTAs remain untouched). Continue?')) {
						return;
					}
					var button = $(this);
					var statusBox = $('#homey-beds24-ical-status');
					var spinner = $('#homey-beds24-ical-spinner');

					button.prop('disabled', true);
					spinner.show();
					statusBox.hide().removeClass('homey-sync-status-success homey-sync-status-error homey-sync-status-info');
					statusBox.addClass('homey-sync-status-info').text('Backing up and disabling legacy Homey iCal imports in Beds24...').fadeIn();

					$.post(ajaxurl, {
						action: 'ejames_channel_sync_disable_beds24_ical',
						security: '" . wp_create_nonce( 'ejames_channel_sync_reservations_nonce' ) . "'
					}, function(response) {
						spinner.hide();
						button.prop('disabled', false);
						statusBox.removeClass('homey-sync-status-info');
						if (response.success) {
							statusBox.addClass('homey-sync-status-success').text(response.data.message).fadeIn();
							updateIcalBackupBadge(response.data.backup_count, response.data.backup_updated_at);
							$('#homey-beds24-ical-scan-results').hide();
						} else {
							statusBox.addClass('homey-sync-status-error').text('Error: ' + (response.data && response.data.message ? response.data.message : 'Disable failed.')).fadeIn();
						}
					}).fail(function() {
						spinner.hide();
						button.prop('disabled', false);
						statusBox.removeClass('homey-sync-status-info').addClass('homey-sync-status-error').text('Server error while disabling Beds24 Homey iCal imports.').fadeIn();
					});
				});

				$('#homey-sync-restore-beds24-ical-btn').on('click', function(e) {
					e.preventDefault();
					if (!confirm('Restore all previously disabled Homey iCal import slots in Beds24 back to their original settings?')) {
						return;
					}
					var button = $(this);
					var statusBox = $('#homey-beds24-ical-status');
					var spinner = $('#homey-beds24-ical-spinner');

					button.prop('disabled', true);
					spinner.show();
					statusBox.hide().removeClass('homey-sync-status-success homey-sync-status-error homey-sync-status-info');
					statusBox.addClass('homey-sync-status-info').text('Restoring backed-up Homey iCal imports in Beds24...').fadeIn();

					$.post(ajaxurl, {
						action: 'ejames_channel_sync_restore_beds24_ical',
						security: '" . wp_create_nonce( 'ejames_channel_sync_reservations_nonce' ) . "'
					}, function(response) {
						spinner.hide();
						statusBox.removeClass('homey-sync-status-info');
						if (response.success) {
							statusBox.addClass('homey-sync-status-success').text(response.data.message).fadeIn();
							updateIcalBackupBadge(response.data.backup_count, response.data.backup_updated_at);
							$('#homey-beds24-ical-scan-results').hide();
						} else {
							button.prop('disabled', false);
							statusBox.addClass('homey-sync-status-error').text('Error: ' + (response.data && response.data.message ? response.data.message : 'Restore failed.')).fadeIn();
						}
					}).fail(function() {
						spinner.hide();
						button.prop('disabled', false);
						statusBox.removeClass('homey-sync-status-info').addClass('homey-sync-status-error').text('Server error while restoring Beds24 Homey iCal imports.').fadeIn();
					});
				});
			});
		";
		wp_register_script( 'homey-sync-admin-js', false, array( 'jquery' ), false, true );
		wp_enqueue_script( 'homey-sync-admin-js' );
		wp_add_inline_script(
			'homey-sync-admin-js',
			'window.homeyPmsInventory = ' . wp_json_encode( $pms_inventory ) . ';' .
			'window.homeySyncTaxonomyData = ' . wp_json_encode( $taxonomy_data ) . ';' .
			'window.homeySyncRateI18n = ' . wp_json_encode( $rate_i18n ) . ';',
			'before'
		);
		wp_add_inline_script( 'homey-sync-admin-js', $custom_js );
	}

	/**
	 * Register option settings and check form submission.
	 */
	public function register_settings_and_save(): void {
		register_setting(
			'ejames_channel_sync_group',
			'ejames_channel_sync_options',
			array(
				'sanitize_callback' => array( $this, 'sanitize_options_array' ),
			)
		);

		$settings_url = admin_url( 'admin.php?page=ejames-channel-sync-homey' );

		// Process Log Download Request on admin_init (defensive security checks)
		if ( isset( $_GET['action_download_logs'] ) && '1' === $_GET['action_download_logs'] ) {
			if ( ! isset( $_GET['security'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['security'] ) ), 'ejames_channel_sync_download_logs_nonce' ) ) {
				wp_die( esc_html__( 'Nonce verification failed.', 'ejames-channel-sync-homey' ) );
			}

			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'Unauthorized access.', 'ejames-channel-sync-homey' ) );
			}

			$logger   = Homey_Sync_Logger::get_instance();
			$log_file = $logger->get_log_directory() . 'sync-' . current_time( 'Y-m' ) . '.log';

			if ( file_exists( $log_file ) ) {
				header( 'Content-Description: File Transfer' );
				header( 'Content-Type: text/plain' );
				header( 'Content-Disposition: attachment; filename="' . basename( $log_file ) . '"' );
				header( 'Expires: 0' );
				header( 'Cache-Control: must-revalidate' );
				header( 'Pragma: public' );
				header( 'Content-Length: ' . filesize( $log_file ) );
				readfile( $log_file );
				exit;
			} else {
				wp_die( esc_html__( 'Active monthly log file is empty or does not exist.', 'ejames-channel-sync-homey' ) );
			}
		}

		// Process manual setting form submission
		if ( ! isset( $_POST['ejames_channel_sync_nonce_field'] ) || ! isset( $_POST['action_save_settings'] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized access.', 'ejames-channel-sync-homey' ) );
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ejames_channel_sync_nonce_field'] ) ), 'ejames_channel_sync_save_action' ) ) {
			wp_die( esc_html__( 'Nonce verification failed.', 'ejames-channel-sync-homey' ) );
		}

		$current_tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : 'channels';

		if ( $current_tab === 'channels' ) {
			$this->options['active_channel'] = sanitize_text_field( wp_unslash( $_POST['active_channel'] ?? 'beds24' ) );
			$this->options                   = $this->sanitize_options_array( $this->options );
			update_option( 'ejames_channel_sync_options', $this->options );

			add_settings_error( 'ejames_channel_sync_messages', 'ejames_channel_sync_updated', esc_html__( 'Active channel updated successfully.', 'ejames-channel-sync-homey' ), 'updated' );
		}

		if ( $current_tab === 'mappings' ) {
			$mappings = $_POST['homey_sync_mappings'] ?? array();
			if ( is_array( $mappings ) ) {
				// Temporarily unhook homey-core's recursive post-meta save action to prevent severe memory exhaustion/recursion leaks during bulk update
				$has_action_added   = has_action( 'added_post_meta', array( 'Homey_Listing_Post_Type', 'save_guests_meta' ) );
				$has_action_updated = has_action( 'updated_post_meta', array( 'Homey_Listing_Post_Type', 'save_guests_meta' ) );

				if ( false !== $has_action_added ) {
					remove_action( 'added_post_meta', array( 'Homey_Listing_Post_Type', 'save_guests_meta' ), 10 );
				}
				if ( false !== $has_action_updated ) {
					remove_action( 'updated_post_meta', array( 'Homey_Listing_Post_Type', 'save_guests_meta' ), 10 );
				}

				foreach ( $mappings as $listing_id => $mapping_data ) {
					$listing_id = (int) $listing_id;
					if ( $listing_id <= 0 ) {
						continue;
					}

					$property_id = sanitize_text_field( wp_unslash( $mapping_data['property_id'] ?? '' ) );
					$room_id     = sanitize_text_field( wp_unslash( $mapping_data['room_id'] ?? '' ) );

					update_post_meta( $listing_id, '_homey_sync_cm_property_id', $property_id );
					update_post_meta( $listing_id, '_homey_sync_cm_room_id', $room_id );

					// Persist optional per-listing Web Rate Adjustment override.
					if ( isset( $mapping_data['rate_override_scope'] ) ) {
						$override = Homey_Channel_Sync_Rate_Adjuster::sanitize_listing_override(
							array(
								'scope'     => wp_unslash( $mapping_data['rate_override_scope'] ?? 'inherit' ),
								'mode'      => wp_unslash( $mapping_data['rate_override_mode'] ?? 'percentage' ),
								'value'     => wp_unslash( $mapping_data['rate_override_value'] ?? 0 ),
								'min_floor' => wp_unslash( $mapping_data['rate_override_floor'] ?? '' ),
							)
						);

						if ( 'inherit' === $override['scope'] ) {
							delete_post_meta( $listing_id, Homey_Channel_Sync_Rate_Adjuster::META_LISTING_OVERRIDE );
						} else {
							update_post_meta( $listing_id, Homey_Channel_Sync_Rate_Adjuster::META_LISTING_OVERRIDE, $override );
						}
					}
				}

				// Re-hook the actions to preserve system state
				if ( false !== $has_action_added ) {
					add_action( 'added_post_meta', array( 'Homey_Listing_Post_Type', 'save_guests_meta' ), 10, 4 );
				}
				if ( false !== $has_action_updated ) {
					add_action( 'updated_post_meta', array( 'Homey_Listing_Post_Type', 'save_guests_meta' ), 10, 4 );
				}
			}
			add_settings_error( 'ejames_channel_sync_messages', 'ejames_channel_sync_updated', esc_html__( 'Listing and Room mappings updated successfully.', 'ejames-channel-sync-homey' ), 'updated' );
		}

		if ( $current_tab === 'settings' ) {
			$was_price_sync_enabled   = '1' === (string) ( $this->options['feature_price_sync'] ?? '0' );
			$was_booking_sync_enabled = '1' === (string) ( $this->options['feature_booking_ingestion'] ?? '0' );
			$was_rate_adj_enabled     = '1' === (string) ( $this->options['rate_adjustment_enabled'] ?? '0' );

			$this->options['feature_price_sync']        = isset( $_POST['feature_price_sync'] ) ? '1' : '0';
			$this->options['feature_booking_ingestion'] = isset( $_POST['feature_booking_ingestion'] ) ? '1' : '0';
			$this->options['push_pending_requests']     = isset( $_POST['push_pending_requests'] ) ? '1' : '0';

			// Ensure a cryptographic webhook secret exists whenever reservation sync is enabled.
			if ( '1' === $this->options['feature_booking_ingestion'] && empty( $this->options['webhook_secret'] ) ) {
				$this->options['webhook_secret'] = wp_generate_password( 32, false, false );
			}

			// Direct Booking Web Rate Adjustment settings.
			$this->options['rate_adjustment_enabled']            = isset( $_POST['rate_adjustment_enabled'] ) ? '1' : '0';
			$this->options['rate_adjustment_mode']               = sanitize_text_field( wp_unslash( $_POST['rate_adjustment_mode'] ?? 'percentage' ) );
			$this->options['rate_adjustment_value']              = wp_unslash( $_POST['rate_adjustment_value'] ?? '0' );
			$this->options['rate_adjustment_rounding']           = sanitize_text_field( wp_unslash( $_POST['rate_adjustment_rounding'] ?? 'nearest' ) );
			$this->options['rate_adjustment_min_floor']          = sanitize_text_field( wp_unslash( $_POST['rate_adjustment_min_floor'] ?? '' ) );
			$this->options['rate_adjustment_show_strikethrough'] = isset( $_POST['rate_adjustment_show_strikethrough'] ) ? '1' : '0';
			$raw_area_rules                                      = isset( $_POST['rate_adjustment_area_rules'] ) && is_array( $_POST['rate_adjustment_area_rules'] )
				? wp_unslash( $_POST['rate_adjustment_area_rules'] )
				: array();
			$this->options['rate_adjustment_area_rules']         = $raw_area_rules;

			$old_schedule                   = $this->options['cron_schedule'] ?? 'twicedaily';
			$new_schedule                   = sanitize_text_field( wp_unslash( $_POST['cron_schedule'] ?? 'twicedaily' ) );
			$this->options['cron_schedule'] = $new_schedule;

			$this->options = $this->sanitize_options_array( $this->options );
			update_option( 'ejames_channel_sync_options', $this->options );

			// Re-schedule cron job on transition, or if currently unscheduled
			if ( $old_schedule !== $new_schedule || ! wp_next_scheduled( 'ejames_channel_sync_cron_hook' ) ) {
				wp_clear_scheduled_hook( 'ejames_channel_sync_cron_hook' );
				wp_schedule_event( time() + 60, $new_schedule, 'ejames_channel_sync_cron_hook' );
			}

			// Immediately clear Homey native iCal cron if bidirectional reservation sync is enabled,
			// OR restore legacy Homey iCal cron & backed-up Beds24 Homey iCal imports when toggled OFF.
			if ( '1' === $this->options['feature_booking_ingestion'] && wp_next_scheduled( 'homey_ical_sync' ) ) {
				wp_clear_scheduled_hook( 'homey_ical_sync' );
				Homey_Sync_Logger::log( 'info', 'Cleared Homey theme native homey_ical_sync cron schedule on settings save.' );
			} elseif ( $was_booking_sync_enabled && '0' === $this->options['feature_booking_ingestion'] ) {
				$res_mgr      = new Homey_Channel_Sync_Reservations();
				$restore_info = $res_mgr->restore_all_legacy_ical_settings();

				$notice_parts = array();
				if ( ! empty( $restore_info['cron_restored'] ) ) {
					$notice_parts[] = esc_html__( 'Homey native iCal sync cron has been re-scheduled.', 'ejames-channel-sync-homey' );
				}
				if ( ! empty( $restore_info['beds24_had_backup'] ) ) {
					$notice_parts[] = $restore_info['beds24_message'];
				}
				if ( ! empty( $notice_parts ) ) {
					add_settings_error(
						'ejames_channel_sync_messages',
						'ejames_ical_restored_notice',
						implode( ' ', $notice_parts ),
						! empty( $restore_info['beds24_success'] ) ? 'info' : 'error'
					);
				}
			}

			// Only roll back dynamic pricing fields when Dynamic Price Sync transitions from ON -> OFF.
			if ( $was_price_sync_enabled && '0' === $this->options['feature_price_sync'] ) {
				$this->revert_to_default_pricing();
			}

			add_settings_error( 'ejames_channel_sync_messages', 'ejames_channel_sync_updated', esc_html__( 'Sync Schedules and Feature toggles updated.', 'ejames-channel-sync-homey' ), 'updated' );

			if ( $was_rate_adj_enabled && '0' === $this->options['rate_adjustment_enabled'] && '1' === $this->options['feature_price_sync'] ) {
				add_settings_error(
					'ejames_channel_sync_messages',
					'ejames_rate_adjustment_disabled_notice',
					esc_html__( 'Web Rate Adjustment has been disabled. Click "Sync Now (Force Update)" or wait for the next scheduled sync to revert listings cleanly to unadjusted raw PMS rates.', 'ejames-channel-sync-homey' ),
					'info'
				);
			}
		}

		if ( $current_tab === 'logs' ) {
			$this->options['enable_debug_log'] = isset( $_POST['enable_debug_log'] ) ? '1' : '0';
			$this->options                     = $this->sanitize_options_array( $this->options );
			update_option( 'ejames_channel_sync_options', $this->options );
			add_settings_error( 'ejames_channel_sync_messages', 'ejames_channel_sync_updated', esc_html__( 'Logging configuration saved successfully.', 'ejames-channel-sync-homey' ), 'updated' );
		}
	}

	/**
	 * Clean up and revert all listings' pricing fields back to their pre-plugin defaults.
	 */
	private function revert_to_default_pricing(): void {
		$listings = get_posts(
			array(
				'post_type'      => 'listing',
				'posts_per_page' => -1,
				'post_status'    => 'any',
			)
		);

		if ( empty( $listings ) ) {
			return;
		}

		// Temporarily unhook homey-core's recursive post-meta save action during rollback
		$has_action_added   = has_action( 'added_post_meta', array( 'Homey_Listing_Post_Type', 'save_guests_meta' ) );
		$has_action_updated = has_action( 'updated_post_meta', array( 'Homey_Listing_Post_Type', 'save_guests_meta' ) );

		if ( false !== $has_action_added ) {
			remove_action( 'added_post_meta', array( 'Homey_Listing_Post_Type', 'save_guests_meta' ), 10 );
		}
		if ( false !== $has_action_updated ) {
			remove_action( 'updated_post_meta', array( 'Homey_Listing_Post_Type', 'save_guests_meta' ), 10 );
		}

		foreach ( $listings as $listing ) {
			$listing_id = $listing->ID;

			// Restore standard nightly price from backup
			$original_night_price = get_post_meta( $listing_id, '_homey_sync_original_night_price', true );
			if ( ! empty( $original_night_price ) ) {
				update_post_meta( $listing_id, 'homey_night_price', $original_night_price );
				update_post_meta( $listing_id, 'homey_nightly_price', $original_night_price );
			}

			// Restore day date price from backup
			$original_day_date_price = get_post_meta( $listing_id, '_homey_sync_original_day_date_price', true );
			if ( ! empty( $original_day_date_price ) ) {
				update_post_meta( $listing_id, 'homey_day_date_price', $original_day_date_price );
			}

			// Delete synced pricing metadata while strictly preserving Property/Room ID mappings
			// (`_homey_sync_cm_property_id`, `_homey_sync_cm_room_id`) shared with Reservation Sync and companion plugins.
			delete_post_meta( $listing_id, '_homey_sync_daily_rates' );
			delete_post_meta( $listing_id, '_homey_sync_raw_daily_rates' );
			delete_post_meta( $listing_id, '_homey_sync_applied_rate_rule' );
			delete_post_meta( $listing_id, '_homey_sync_base_price_override' );
			delete_post_meta( $listing_id, '_homey_sync_last_synced_at' );
			delete_post_meta( $listing_id, '_homey_sync_original_night_price' );
			delete_post_meta( $listing_id, '_homey_sync_original_day_date_price' );
			delete_post_meta( $listing_id, 'homey_custom_period' ); // Removes custom periods calendar entirely
		}

		// Re-hook the actions
		if ( false !== $has_action_added ) {
			add_action( 'added_post_meta', array( 'Homey_Listing_Post_Type', 'save_guests_meta' ), 10, 4 );
		}
		if ( false !== $has_action_updated ) {
			add_action( 'updated_post_meta', array( 'Homey_Listing_Post_Type', 'save_guests_meta' ), 10, 4 );
		}
	}

	/**
	 * AJAX Action callback to exchange invite code and connect.
	 */
	public function ajax_exchange_code(): void {
		check_ajax_referer( 'ejames_channel_sync_auth_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Unauthorized access privileges.', 'ejames-channel-sync-homey' ) ) );
		}

		$invite_code = sanitize_text_field( wp_unslash( $_POST['invite_code'] ?? '' ) );

		if ( empty( $invite_code ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invite code cannot be empty.', 'ejames-channel-sync-homey' ) ) );
		}

		$adapter = new Homey_Channel_Sync_Beds24_Adapter();
		$tokens  = $adapter->exchange_invite_code( $invite_code );

		if ( false === $tokens ) {
			wp_send_json_error( array( 'message' => $adapter->get_last_error() ) );
		}

		// Now let's test the connection using the exchanged access token!
		$test_credentials = array(
			'beds24_access_token' => $tokens['token'],
		);
		$connection_ok    = $adapter->test_connection( $test_credentials );

		if ( ! $connection_ok ) {
			wp_send_json_error( array( 'message' => sprintf( esc_html__( 'Tokens exchanged, but properties endpoint test failed: %s', 'ejames-channel-sync-homey' ), $adapter->get_last_error() ) ) );
		}

		// Save tokens on successful test
		$this->options['beds24_auth_method']             = 'exchange';
		$this->options['beds24_invite_code']             = $invite_code;
		$this->options['beds24_access_token']            = $tokens['token'];
		$this->options['beds24_access_token_expires_at'] = time() + $tokens['expiresIn'];
		$this->options['beds24_refresh_token']           = $tokens['refreshToken'];

		$this->options = $this->sanitize_options_array( $this->options );
		update_option( 'ejames_channel_sync_options', $this->options );

		wp_send_json_success(
			array(
				'message' => esc_html__( 'Connection established successfully! Exchanged invite code for valid API credentials.', 'ejames-channel-sync-homey' ),
			)
		);
	}

	/**
	 * AJAX Action callback to connect using long life token.
	 */
	public function ajax_connect_longlife(): void {
		check_ajax_referer( 'ejames_channel_sync_auth_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Unauthorized access privileges.', 'ejames-channel-sync-homey' ) ) );
		}

		$longlife_token = sanitize_text_field( wp_unslash( $_POST['longlife_token'] ?? '' ) );

		if ( empty( $longlife_token ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Long-life token cannot be empty.', 'ejames-channel-sync-homey' ) ) );
		}

		$adapter          = new Homey_Channel_Sync_Beds24_Adapter();
		$test_credentials = array(
			'beds24_access_token' => $longlife_token,
		);
		$connection_ok    = $adapter->test_connection( $test_credentials );

		if ( ! $connection_ok ) {
			wp_send_json_error( array( 'message' => sprintf( esc_html__( 'Properties endpoint check failed: %s', 'ejames-channel-sync-homey' ), $adapter->get_last_error() ) ) );
		}

		// Save on success
		$this->options['beds24_auth_method']             = 'longlife';
		$this->options['beds24_invite_code']             = '';
		$this->options['beds24_access_token']            = $longlife_token;
		$this->options['beds24_access_token_expires_at'] = 0; // Permanent
		$this->options['beds24_refresh_token']           = '';

		$this->options = $this->sanitize_options_array( $this->options );
		update_option( 'ejames_channel_sync_options', $this->options );

		wp_send_json_success(
			array(
				'message' => esc_html__( 'Connection established successfully using your Long-Life Token!', 'ejames-channel-sync-homey' ),
			)
		);
	}

	/**
	 * AJAX Action callback to disconnect from Beds24.
	 */
	public function ajax_disconnect(): void {
		check_ajax_referer( 'ejames_channel_sync_auth_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Unauthorized access privileges.', 'ejames-channel-sync-homey' ) ) );
		}

		$this->options['beds24_invite_code']             = '';
		$this->options['beds24_access_token']            = '';
		$this->options['beds24_access_token_expires_at'] = 0;
		$this->options['beds24_refresh_token']           = '';

		$this->options = $this->sanitize_options_array( $this->options );
		update_option( 'ejames_channel_sync_options', $this->options );

		wp_send_json_success(
			array(
				'message' => esc_html__( 'Successfully disconnected and cleared API credentials.', 'ejames-channel-sync-homey' ),
			)
		);
	}

	/**
	 * AJAX Action callback for testing active stored credentials.
	 */
	public function ajax_test_connection(): void {
		check_ajax_referer( 'ejames_channel_sync_test_connection_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Unauthorized access privileges.', 'ejames-channel-sync-homey' ) ) );
		}

		$adapter      = new Homey_Channel_Sync_Beds24_Adapter();
		$access_token = $adapter->get_valid_access_token( $this->options );

		if ( empty( $access_token ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'No valid access token available. Please reconnect.', 'ejames-channel-sync-homey' ) ) );
		}

		$success = $adapter->test_connection(
			array(
				'beds24_access_token' => $access_token,
			)
		);

		if ( $success ) {
			$msg     = esc_html__( 'Connection successfully verified with Beds24 properties!', 'ejames-channel-sync-homey' );
			$details = $adapter->get_token_details( $this->options );
			if ( ! empty( $details['valid'] ) && ! empty( $details['scopes'] ) ) {
				$scopes = $details['scopes'];
				$msg   .= ' ' . sprintf(
					/* translators: %s: comma-separated scopes */
					esc_html__( 'Token scopes: %s.', 'ejames-channel-sync-homey' ),
					esc_html( implode( ', ', $scopes ) )
				);

				$has_booking_write = in_array( 'all:bookings', $scopes, true ) || in_array( 'write:bookings', $scopes, true );
				if ( ! $has_booking_write ) {
					$msg .= ' ' . esc_html__( 'Note: Missing write:bookings/all:bookings scope required for outbound reservation push.', 'ejames-channel-sync-homey' );
				}
			}
			wp_send_json_success( array( 'message' => $msg ) );
		} else {
			wp_send_json_error( array( 'message' => sprintf( esc_html__( 'Failed to connect: %s', 'ejames-channel-sync-homey' ), $adapter->get_last_error() ) ) );
		}
	}

	/**
	 * AJAX Action callback to fetch active PMS inventory.
	 */
	public function ajax_fetch_pms_inventory(): void {
		check_ajax_referer( 'ejames_channel_sync_inventory_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Unauthorized access privileges.', 'ejames-channel-sync-homey' ) ) );
		}

		$force_refresh = isset( $_POST['force_refresh'] ) && '1' === $_POST['force_refresh'];

		$adapter      = new Homey_Channel_Sync_Beds24_Adapter();
		$access_token = $adapter->get_valid_access_token( $this->options );

		if ( empty( $access_token ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Beds24 API connection is inactive. Please connect on Tab 1.', 'ejames-channel-sync-homey' ) ) );
		}

		$inventory = $adapter->get_properties_and_rooms(
			array(
				'beds24_access_token' => $access_token,
			),
			$force_refresh
		);

		if ( false === $inventory ) {
			wp_send_json_error( array( 'message' => sprintf( esc_html__( 'Failed to retrieve inventory: %s', 'ejames-channel-sync-homey' ), $adapter->get_last_error() ) ) );
		}

		wp_send_json_success(
			array(
				'inventory' => $inventory,
				'message'   => esc_html__( 'Inventory fetched successfully.', 'ejames-channel-sync-homey' ),
			)
		);
	}

	/**
	 * AJAX Action callback to clear/empty the active monthly log file.
	 */
	public function ajax_clear_logs(): void {
		check_ajax_referer( 'ejames_channel_sync_clear_logs_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Unauthorized access privileges.', 'ejames-channel-sync-homey' ) ) );
		}

		$logger  = Homey_Sync_Logger::get_instance();
		$success = $logger->clear_current_log();

		if ( $success ) {
			wp_send_json_success( array( 'message' => esc_html__( 'Active monthly log file emptied successfully!', 'ejames-channel-sync-homey' ) ) );
		} else {
			wp_send_json_error( array( 'message' => esc_html__( 'Failed to empty log file. Please check folder permissions.', 'ejames-channel-sync-homey' ) ) );
		}
	}

	/**
	 * Renders the primary Tabbed Settings interface.
	 */
	public function render_settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'ejames-channel-sync-homey' ) );
		}

		$active_tab   = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : 'channels';
		$settings_url = admin_url( 'admin.php?page=ejames-channel-sync-homey' );

		$beds24_connected = ! empty( $this->options['beds24_access_token'] );
		$auth_method      = $this->options['beds24_auth_method'] ?? 'exchange';

		// Query total active listing records globally
		$listings_count = count(
			get_posts(
				array(
					'post_type'      => 'listing',
					'posts_per_page' => -1,
					'post_status'    => 'publish',
				)
			)
		);
		?>
		<div class="wrap homey-sync-wrap">
			<div class="homey-sync-header">
				<h1>ejames Channel Sync for Homey <span class="homey-sync-logo-text">| PMS Adapter Dashboard</span></h1>
				<span class="homey-sync-badge"><?php echo esc_html__( 'Phase 1 Active', 'ejames-channel-sync-homey' ); ?></span>
			</div>

			<?php settings_errors( 'ejames_channel_sync_messages' ); ?>

			<!-- Community Voting Banner -->
			<div class="homey-sync-voting-banner" style="background:#fff; border-left:4px solid #f15a24; padding:15px 20px; margin: 15px 0 20px 0; box-shadow:0 1px 3px rgba(0,0,0,0.1); display:flex; align-items:center; justify-content:space-between; border-radius:3px;">
				<div style="flex-grow:1; padding-right:20px;">
					<h3 style="margin:0 0 5px 0; color:#1e1e1c; font-size:15px; font-weight:600;"><?php echo esc_html__( 'Help Shape ejames Channel Sync for Homey Premium!', 'ejames-channel-sync-homey' ); ?></h3>
					<p style="margin:0; font-size:13px; color:#50575e; line-height:1.4;">
						<?php echo esc_html__( 'We are actively planning support for other major Property Management Systems (PMS) and additional vacation booking WordPress themes as premium paid solutions. Your vote decides our roadmap!', 'ejames-channel-sync-homey' ); ?>
					</p>
				</div>
				<div style="display:flex; gap:10px; flex-shrink:0;">
					<a href="https://github.com/ejames17/channel-sync-for-homey/discussions/1" target="_blank" class="button button-primary" style="background:#f15a24; border-color:#f15a24; font-weight:500; text-shadow:none; box-shadow:none; color: #fff;">
						<?php echo esc_html__( 'Vote on Next PMS', 'ejames-channel-sync-homey' ); ?> 🗳️
					</a>
					<a href="https://github.com/ejames17/channel-sync-for-homey/discussions/2" target="_blank" class="button button-secondary" style="border-color:#f15a24; color:#f15a24; font-weight:500;">
						<?php echo esc_html__( 'Vote on Next Theme', 'ejames-channel-sync-homey' ); ?> 🗳️
					</a>
				</div>
			</div>

			<h2 class="nav-tab-wrapper">
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'channels', $settings_url ) ); ?>" class="nav-tab <?php echo $active_tab === 'channels' ? 'nav-tab-active' : ''; ?>">
					<?php echo esc_html__( '1. Channel & API Credentials', 'ejames-channel-sync-homey' ); ?>
				</a>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'mappings', $settings_url ) ); ?>" class="nav-tab <?php echo $active_tab === 'mappings' ? 'nav-tab-active' : ''; ?>">
					<?php echo esc_html__( '2. Listing Room Mappings', 'ejames-channel-sync-homey' ); ?>
				</a>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'settings', $settings_url ) ); ?>" class="nav-tab <?php echo $active_tab === 'settings' ? 'nav-tab-active' : ''; ?>">
					<?php echo esc_html__( '3. Sync Configuration', 'ejames-channel-sync-homey' ); ?>
				</a>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'logs', $settings_url ) ); ?>" class="nav-tab <?php echo $active_tab === 'logs' ? 'nav-tab-active' : ''; ?>">
					<?php echo esc_html__( '4. Debug Logs', 'ejames-channel-sync-homey' ); ?>
				</a>
			</h2>

			<form method="post" action="">
				<?php wp_nonce_field( 'ejames_channel_sync_save_action', 'ejames_channel_sync_nonce_field' ); ?>
				<input type="hidden" name="action_save_settings" value="1" />
				<input type="hidden" id="listing-count-val" value="<?php echo esc_attr( (string) $listings_count ); ?>"/>

				<!-- TAB 1: Channels and Credentials -->
				<?php if ( $active_tab === 'channels' ) : ?>
					<div class="homey-sync-card">
						<h3 class="homey-sync-card-title"><?php echo esc_html__( 'Choose Active Channel Manager', 'ejames-channel-sync-homey' ); ?></h3>

						<div class="channel-grid">
							<div class="channel-option selected">
								<input type="radio" name="active_channel" value="beds24" checked />
								<div class="channel-option-logo">🛏️</div>
								<div class="channel-option-name">Beds24</div>
								<span class="coming-soon-badge badge-active"><?php echo esc_html__( 'Active', 'ejames-channel-sync-homey' ); ?></span>
							</div>

							<div class="channel-option coming-soon-card">
								<input type="radio" name="active_channel" value="guesty" disabled />
								<div class="channel-option-logo">🏠</div>
								<div class="channel-option-name">Guesty</div>
								<span class="coming-soon-badge"><?php echo esc_html__( 'Soon', 'ejames-channel-sync-homey' ); ?></span>
							</div>

							<div class="channel-option coming-soon-card">
								<input type="radio" name="active_channel" value="ownerrez" disabled />
								<div class="channel-option-logo">🔑</div>
								<div class="channel-option-name">OwnerRez</div>
								<span class="coming-soon-badge"><?php echo esc_html__( 'Soon', 'ejames-channel-sync-homey' ); ?></span>
							</div>

							<div class="channel-option coming-soon-card">
								<input type="radio" name="active_channel" value="cloudbeds" disabled />
								<div class="channel-option-logo">☁️</div>
								<div class="channel-option-name">Cloudbeds</div>
								<span class="coming-soon-badge"><?php echo esc_html__( 'Soon', 'ejames-channel-sync-homey' ); ?></span>
							</div>
						</div>

						<h3 class="homey-sync-card-title"><?php echo esc_html__( 'Beds24 Authentication Settings', 'ejames-channel-sync-homey' ); ?></h3>
						
						<?php if ( $beds24_connected ) : ?>
							<div class="homey-sync-status-box homey-sync-status-success">
								<span>
									<strong>✔️ <?php echo esc_html__( 'CONNECTED', 'ejames-channel-sync-homey' ); ?></strong> — 
									<?php
									if ( 'longlife' === $auth_method ) {
										echo esc_html__( 'Active via read-only Long-Life Token', 'ejames-channel-sync-homey' );
									} else {
										echo esc_html__( 'Active via dynamic OAuth Invite Code Exchange', 'ejames-channel-sync-homey' );
									}
									?>
								</span>
								<button type="button" class="button button-secondary homey-sync-disconnect-btn">
									<?php echo esc_html__( 'Disconnect Channel', 'ejames-channel-sync-homey' ); ?>
								</button>
							</div>

							<table class="auth-details-table">
								<tr>
									<th><?php echo esc_html__( 'Auth Method', 'ejames-channel-sync-homey' ); ?></th>
									<td><code><?php echo esc_html( strtoupper( $auth_method ) ); ?></code></td>
								</tr>
								<tr>
									<th><?php echo esc_html__( 'Access Token', 'ejames-channel-sync-homey' ); ?></th>
									<td>
										<code>
											<?php
											$tok = $this->options['beds24_access_token'] ?? '';
											echo esc_html( substr( $tok, 0, 10 ) . '...' . substr( $tok, -10 ) );
											?>
										</code>
									</td>
								</tr>
								<?php if ( 'exchange' === $auth_method ) : ?>
									<tr>
										<th><?php echo esc_html__( 'Token Expires At', 'ejames-channel-sync-homey' ); ?></th>
										<td>
											<code>
												<?php
												$exp = (int) ( $this->options['beds24_access_token_expires_at'] ?? 0 );
												echo esc_html( wp_date( 'Y-m-d H:i:s', $exp ) );
												?>
											</code>
											<?php if ( time() > $exp ) : ?>
												<span style="color:#d63638; font-weight:600; margin-left: 10px;"><?php echo esc_html__( '(Expired - Auto refreshing on next run)', 'ejames-channel-sync-homey' ); ?></span>
											<?php else : ?>
												<span style="color:#46b450; font-weight:600; margin-left: 10px;"><?php echo esc_html__( '(Active)', 'ejames-channel-sync-homey' ); ?></span>
											<?php endif; ?>
										</td>
									</tr>
									<tr>
										<th><?php echo esc_html__( 'Refresh Token', 'ejames-channel-sync-homey' ); ?></th>
										<td>
											<code>
												<?php
												$ref = $this->options['beds24_refresh_token'] ?? '';
												echo esc_html( substr( $ref, 0, 8 ) . '...' . substr( $ref, -8 ) );
												?>
											</code>
										</td>
									</tr>
								<?php endif; ?>
							</table>

							<div style="margin-top:20px;">
								<button type="button" id="homey-sync-test-conn" class="button button-secondary">
									<?php echo esc_html__( 'Verify Connection Status', 'ejames-channel-sync-homey' ); ?>
								</button>
								<span class="spinner test-connection-loader"></span>
							</div>
						<?php else : ?>
							<p class="description">
								<?php echo esc_html__( 'Select your preferred connection method and supply your credentials to hook up Beds24 V2.', 'ejames-channel-sync-homey' ); ?>
							</p>

							<table class="form-table">
								<tr>
									<th scope="row">
										<label for="beds24_auth_method"><?php echo esc_html__( 'Authentication Method', 'ejames-channel-sync-homey' ); ?></label>
									</th>
									<td>
										<select id="beds24_auth_method" name="beds24_auth_method">
											<option value="exchange" <?php selected( $auth_method, 'exchange' ); ?>><?php echo esc_html__( 'Invite Code Exchange (Recommended)', 'ejames-channel-sync-homey' ); ?></option>
											<option value="longlife" <?php selected( $auth_method, 'longlife' ); ?>><?php echo esc_html__( 'Long-Life Token (Read-Only)', 'ejames-channel-sync-homey' ); ?></option>
										</select>
									</td>
								</tr>
							</table>

							<!-- Method A: Invite Code Exchange -->
							<div id="exchange-method-container" style="margin-top:20px; <?php echo 'exchange' === $auth_method ? '' : 'display:none;'; ?>">
								<div class="homey-sync-status-box homey-sync-status-info" style="margin-bottom:15px; font-size:12px;">
									<div>
										<strong>How to get an Invite Code:</strong> Log in to Beds24, navigate to <em>Settings > Marketplace > API</em>, click <strong>Generate Invite Code</strong>, select your desired scopes, and paste the code below. It will be immediately exchanged for standard API access and refresh tokens.
										<p style="margin: 8px 0 0 0;">
											<a href="#" id="homey-toggle-screenshot" style="color: #f15a24; font-weight: 700; text-decoration: none; display: inline-flex; align-items: center; gap: 5px;">
												🔍 <?php echo esc_html__( 'Show Screenshot Walkthrough Guide', 'ejames-channel-sync-homey' ); ?>
											</a>
										</p>
										<div id="homey-screenshot-guide" style="display:none; margin-top: 15px; border: 1px solid #c3c4c7; border-radius: 4px; padding: 10px; background: #fff; max-width: 100%;">
											<img src="<?php echo esc_url( plugins_url( 'screenshots/beds24_invite_code_masked.png', dirname( __DIR__, 2 ) . '/ejames-channel-sync-homey.php' ) ); ?>" style="max-width: 100%; height: auto; border: 1px solid #ccd0d4; border-radius: 3px;" alt="Beds24 Invite Code Location" />
										</div>
									</div>
								</div>
								<table class="form-table" style="margin-top:0;">
									<tr>
										<th scope="row"><label for="beds24_invite_code"><?php echo esc_html__( 'Beds24 Invite Code', 'ejames-channel-sync-homey' ); ?></label></th>
										<td>
											<input type="text" id="beds24_invite_code" class="regular-text" placeholder="Paste your generated Invite Code" style="width: 80%;" />
											<p class="description"><?php echo esc_html__( 'Invite codes are single-use only.', 'ejames-channel-sync-homey' ); ?></p>
										</td>
									</tr>
								</table>
								<div style="margin-top:15px;">
									<button type="button" id="homey-sync-exchange-btn" class="button homey-sync-btn-primary">
										🗝️ <?php echo esc_html__( 'Exchange Code & Connect', 'ejames-channel-sync-homey' ); ?>
									</button>
									<span class="spinner test-connection-loader"></span>
								</div>
							</div>

							<!-- Method B: Long Life Token -->
							<div id="longlife-method-container" style="margin-top:20px; <?php echo 'longlife' === $auth_method ? '' : 'display:none;'; ?>">
								<div class="homey-sync-status-box homey-sync-status-info" style="margin-bottom:15px; font-size:12px;">
									<div>
										<strong>How to get a Long-Life Token:</strong> Log in to Beds24, navigate to <em>Settings > Marketplace > API</em>, and generate a <strong>Long-Life Token</strong>. Since they do not expire, they are simpler to maintain for read-only dynamic pricing operations.
									</div>
								</div>
								<table class="form-table" style="margin-top:0;">
									<tr>
										<th scope="row"><label for="beds24_longlife_token"><?php echo esc_html__( 'Long-Life Access Token', 'ejames-channel-sync-homey' ); ?></label></th>
										<td>
											<input type="password" id="beds24_longlife_token" class="regular-text" placeholder="Enter your Long-Life Token" style="width: 80%;" />
										</td>
									</tr>
								</table>
								<div style="margin-top:15px;">
									<button type="button" id="homey-sync-longlife-btn" class="button homey-sync-btn-primary">
										🔗 <?php echo esc_html__( 'Connect with Token', 'ejames-channel-sync-homey' ); ?>
									</button>
									<span class="spinner test-connection-loader"></span>
								</div>
							</div>
						<?php endif; ?>

						<div id="connection-status-msg" class="homey-sync-status-box" style="display:none; margin-top: 15px;"></div>
					</div>
				<?php endif; ?>

				<!-- TAB 2: Room Mapping -->
				<?php
				if ( $active_tab === 'mappings' ) :
					$status_filter = isset( $_GET['status_filter'] ) ? sanitize_text_field( wp_unslash( $_GET['status_filter'] ) ) : 'publish';
					if ( ! in_array( $status_filter, array( 'publish', 'all' ), true ) ) {
						$status_filter = 'publish';
					}

					$post_status = ( 'all' === $status_filter ) ? array( 'publish', 'draft', 'pending', 'private', 'future' ) : 'publish';
					?>
					<div class="homey-sync-card">
						<h3 class="homey-sync-card-title"><?php echo esc_html__( 'Listing & Room Mappings', 'ejames-channel-sync-homey' ); ?></h3>
						<p class="description">
							<?php echo esc_html__( 'Map each Homey Listing to its corresponding Property ID and Room ID configured in the Beds24 PMS Dashboard.', 'ejames-channel-sync-homey' ); ?>
						</p>

						<!-- Listing Status Radio Filter & Smart Actions Header -->
						<div class="homey-sync-actions-row">
							<div class="homey-sync-actions-left">
								<!-- Listing Status Radio Filter -->
								<div class="homey-sync-filter-wrap" style="background: #f6f7f7; padding: 10px 15px; border-radius: 4px; border: 1px solid #ccd0d4; display: flex; align-items: center; gap: 15px; margin:0;">
									<strong style="color: #2c3338;"><?php echo esc_html__( 'Filter Status:', 'ejames-channel-sync-homey' ); ?></strong>
									<label style="font-weight: 600; color: #1d2327; cursor: pointer; display: inline-flex; align-items: center; gap: 4px;">
										<input type="radio" name="listing_status_filter" value="publish" <?php checked( $status_filter, 'publish' ); ?> style="margin: 0;" />
										<?php echo esc_html__( 'Only Published', 'ejames-channel-sync-homey' ); ?>
									</label>
									<label style="font-weight: 600; color: #1d2327; cursor: pointer; display: inline-flex; align-items: center; gap: 4px;">
										<input type="radio" name="listing_status_filter" value="all" <?php checked( $status_filter, 'all' ); ?> style="margin: 0;" />
										<?php echo esc_html__( 'All Statuses', 'ejames-channel-sync-homey' ); ?>
									</label>
								</div>
							</div>

							<div class="homey-sync-actions-right">
								<?php if ( $beds24_connected ) : ?>
									<button type="button" id="homey-sync-automatch-btn" class="button button-secondary">
										✨ <?php echo esc_html__( 'Auto-Match Listings', 'ejames-channel-sync-homey' ); ?>
									</button>
									<button type="button" id="homey-sync-refresh-inv-btn" class="button button-secondary">
										🔄 <?php echo esc_html__( 'Refresh PMS Inventory', 'ejames-channel-sync-homey' ); ?>
									</button>
									<span class="spinner test-connection-loader" style="margin:0;"></span>
								<?php endif; ?>

								<label style="font-weight:600; color:#2c3338; cursor:pointer; display:inline-flex; align-items:center; gap:5px;">
									<input type="checkbox" id="homey-pms-manual-toggle" value="1" />
									<?php echo esc_html__( 'Manual Input Mode', 'ejames-channel-sync-homey' ); ?>
								</label>
							</div>
						</div>

						<div id="automatch-status-msg" class="homey-sync-status-box" style="display:none; margin: 15px 0;"></div>

						<div id="homey-mapping-table-wrap">
							<table class="widefat fixed striped" style="margin-top:20px;">
								<thead>
									<tr>
										<th style="width: 65px;"><?php echo esc_html__( 'Thumbnail', 'ejames-channel-sync-homey' ); ?></th>
										<th style="width: 24%;"><?php echo esc_html__( 'Listing Details', 'ejames-channel-sync-homey' ); ?></th>
										<th><?php echo esc_html__( 'Channel Property ID', 'ejames-channel-sync-homey' ); ?></th>
										<th><?php echo esc_html__( 'Channel Room ID', 'ejames-channel-sync-homey' ); ?></th>
										<th style="width: 23%;"><?php echo esc_html__( 'Web Rate Adjustment', 'ejames-channel-sync-homey' ); ?></th>
										<th style="width: 110px;"><?php echo esc_html__( 'Last Sync Status', 'ejames-channel-sync-homey' ); ?></th>
									</tr>
								</thead>
								<tbody>
									<?php
									$listings = get_posts(
										array(
											'post_type'   => 'listing',
											'posts_per_page' => 100,
											'post_status' => $post_status,
										)
									);

									if ( empty( $listings ) ) :
										?>
										<tr>
											<td colspan="6" style="text-align:center; padding: 25px;">
												<strong>
													<?php
													if ( 'all' === $status_filter ) {
														echo esc_html__( 'No Homey Listings of any status found in the database.', 'ejames-channel-sync-homey' );
													} else {
														echo esc_html__( 'No published Homey Listings found in the database. Please create a listing or select "All Statuses" above.', 'ejames-channel-sync-homey' );
													}
													?>
												</strong>
											</td>
										</tr>
										<?php
									else :
										foreach ( $listings as $listing ) :
											$listing_id  = $listing->ID;
											$property_id = get_post_meta( $listing_id, '_homey_sync_cm_property_id', true );
											$room_id     = get_post_meta( $listing_id, '_homey_sync_cm_room_id', true );
											$last_sync   = get_post_meta( $listing_id, '_homey_sync_last_synced_at', true );

											$raw_override = get_post_meta( $listing_id, Homey_Channel_Sync_Rate_Adjuster::META_LISTING_OVERRIDE, true );
											$override     = Homey_Channel_Sync_Rate_Adjuster::sanitize_listing_override( $raw_override );
											$resolved     = Homey_Channel_Sync_Rate_Adjuster::resolve_rule( $listing_id, $this->options );
											$badge_class  = 'homey-rate-badge homey-rate-badge-' . sanitize_html_class( (string) ( $resolved['source'] ?? 'disabled' ) );

											$location_bits = array();
											foreach ( array( 'listing_city', 'listing_area' ) as $loc_tax ) {
												if ( taxonomy_exists( $loc_tax ) ) {
													$loc_terms = wp_get_post_terms( $listing_id, $loc_tax, array( 'fields' => 'names' ) );
													if ( ! is_wp_error( $loc_terms ) && ! empty( $loc_terms ) ) {
														$location_bits[] = implode( ', ', $loc_terms );
													}
												}
											}

											$thumb = get_the_post_thumbnail( $listing_id, array( 50, 50 ), array( 'class' => 'mapping-thumb' ) );
											if ( empty( $thumb ) ) {
												$thumb = '<div class="mapping-thumb" style="display:flex;align-items:center;justify-content:center;font-size:20px;">🏠</div>';
											}
											?>
											<tr class="homey-pms-row" data-listing-id="<?php echo esc_attr( (string) $listing_id ); ?>">
												<td><?php echo wp_kses_post( $thumb ); ?></td>
												<td>
													<a href="<?php echo esc_url( get_permalink( $listing_id ) ); ?>" target="_blank" rel="noopener" style="text-decoration:none; color:#1d2327;" onmouseover="this.style.color='#f15a24';" onmouseout="this.style.color='#1d2327';">
														<strong class="homey-listing-title"><?php echo esc_html( $listing->post_title ); ?> 🔗</strong>
													</a>
													<span class="mapping-match-badge none"></span>
													<br/>
													<span class="description">ID: <?php echo esc_html( (string) $listing_id ); ?> | <?php echo esc_html__( 'Status:', 'ejames-channel-sync-homey' ); ?> <code><?php echo esc_html( get_post_status( $listing_id ) ); ?></code></span>
													<?php if ( ! empty( $location_bits ) ) : ?>
														<br/>
														<span class="description" style="font-size:11px;">📍 <?php echo esc_html( implode( ' · ', $location_bits ) ); ?></span>
													<?php endif; ?>
												</td>
												<td>
													<!-- Dynamic Property Selector -->
													<div class="homey-pms-dropdown-wrap">
														<select class="homey-pms-property-select">
															<option value=""><?php echo $beds24_connected ? esc_html__( '-- Select Property --', 'ejames-channel-sync-homey' ) : esc_html__( 'Connect API first', 'ejames-channel-sync-homey' ); ?></option>
														</select>
													</div>
													<!-- Fallback Manual Input -->
													<div class="homey-pms-manual-wrap">
														<input type="text" name="homey_sync_mappings[<?php echo esc_attr( (string) $listing_id ); ?>][property_id]" value="<?php echo esc_attr( (string) $property_id ); ?>" class="regular-text homey-pms-property-input" style="width: 90%;" placeholder="e.g. 210452" />
													</div>
												</td>
												<td>
													<!-- Dynamic Room Selector -->
													<div class="homey-pms-dropdown-wrap">
														<select class="homey-pms-room-select">
															<option value=""><?php echo $beds24_connected ? esc_html__( '-- Select Room --', 'ejames-channel-sync-homey' ) : esc_html__( 'Connect API first', 'ejames-channel-sync-homey' ); ?></option>
														</select>
													</div>
													<!-- Fallback Manual Input -->
													<div class="homey-pms-manual-wrap">
														<input type="text" name="homey_sync_mappings[<?php echo esc_attr( (string) $listing_id ); ?>][room_id]" value="<?php echo esc_attr( (string) $room_id ); ?>" class="regular-text homey-pms-room-input" style="width: 90%;" placeholder="e.g. 562134" />
													</div>
												</td>
												<td>
													<div class="homey-listing-override-wrap">
														<div>
															<span class="<?php echo esc_attr( $badge_class ); ?>" title="<?php echo esc_attr__( 'Effective resolved Web Rate Adjustment rule', 'ejames-channel-sync-homey' ); ?>">
																<?php echo esc_html( (string) ( $resolved['label'] ?? '' ) ); ?>
															</span>
														</div>
														<select class="homey-listing-override-scope" name="homey_sync_mappings[<?php echo esc_attr( (string) $listing_id ); ?>][rate_override_scope]" style="width:100%; max-width:210px; font-size:12px;">
															<option value="inherit" <?php selected( $override['scope'], 'inherit' ); ?>><?php echo esc_html__( 'Inherit (Area / Global)', 'ejames-channel-sync-homey' ); ?></option>
															<option value="override" <?php selected( $override['scope'], 'override' ); ?>><?php echo esc_html__( 'Custom Override', 'ejames-channel-sync-homey' ); ?></option>
															<option value="exclude" <?php selected( $override['scope'], 'exclude' ); ?>><?php echo esc_html__( 'Exclude (Raw PMS Rate)', 'ejames-channel-sync-homey' ); ?></option>
														</select>
														<div class="homey-listing-override-fields" style="<?php echo 'override' === $override['scope'] ? '' : 'display:none;'; ?>">
															<select name="homey_sync_mappings[<?php echo esc_attr( (string) $listing_id ); ?>][rate_override_mode]" style="width:74px;">
																<option value="percentage" <?php selected( $override['mode'] ?? 'percentage', 'percentage' ); ?>><?php echo esc_html__( '%', 'ejames-channel-sync-homey' ); ?></option>
																<option value="fixed" <?php selected( $override['mode'] ?? 'percentage', 'fixed' ); ?>><?php echo esc_html__( '$', 'ejames-channel-sync-homey' ); ?></option>
															</select>
															<input type="number" step="0.01" name="homey_sync_mappings[<?php echo esc_attr( (string) $listing_id ); ?>][rate_override_value]" value="<?php echo esc_attr( (string) ( $override['value'] ?? '0' ) ); ?>" placeholder="<?php echo esc_attr__( '-10', 'ejames-channel-sync-homey' ); ?>" style="width:65px;" title="<?php echo esc_attr__( 'Signed adjustment value (negative = discount, positive = markup)', 'ejames-channel-sync-homey' ); ?>" />
															<input type="number" step="0.01" min="0" name="homey_sync_mappings[<?php echo esc_attr( (string) $listing_id ); ?>][rate_override_floor]" value="<?php echo esc_attr( (string) ( $override['min_floor'] ?? '' ) ); ?>" placeholder="<?php echo esc_attr__( 'Floor $', 'ejames-channel-sync-homey' ); ?>" style="width:68px;" title="<?php echo esc_attr__( 'Optional minimum nightly rate floor ($)', 'ejames-channel-sync-homey' ); ?>" />
														</div>
													</div>
												</td>
												<td>
													<?php if ( ! empty( $last_sync ) ) : ?>
														<span style="color:#46b450; font-weight:600;">✔️ <?php echo esc_html__( 'Synced', 'ejames-channel-sync-homey' ); ?></span><br/>
														<span class="description" style="font-size:10px;"><?php echo esc_html( (string) $last_sync ); ?></span>
													<?php else : ?>
														<span style="color:#72777c;">— <?php echo esc_html__( 'Pending Sync', 'ejames-channel-sync-homey' ); ?></span>
													<?php endif; ?>
												</td>
											</tr>
											<?php
										endforeach;
									endif;
									?>
								</tbody>
							</table>
						</div>
					</div>
				<?php endif; ?>

				<!-- TAB 3: Advanced Settings and Schedules -->
				<?php if ( $active_tab === 'settings' ) : ?>
					<div class="homey-sync-card">
						<h3 class="homey-sync-card-title"><?php echo esc_html__( 'Modular Sync Toggles', 'ejames-channel-sync-homey' ); ?></h3>
						<p class="description"><?php echo esc_html__( 'Deconstruct synchronization processes. Turn modular aspects of the plugin on or off.', 'ejames-channel-sync-homey' ); ?></p>

						<table class="form-table" style="margin-top:15px;">
							<tr>
								<th scope="row"><?php echo esc_html__( 'Dynamic Price Overrides', 'ejames-channel-sync-homey' ); ?></th>
								<td>
									<fieldset>
										<label>
											<input type="checkbox" name="feature_price_sync" value="1" <?php checked( $this->options['feature_price_sync'] ?? '0', '1' ); ?> />
											<strong><?php echo esc_html__( 'Enable Dynamic Daily Pricing Sync (Active)', 'ejames-channel-sync-homey' ); ?></strong>
										</label>
										<p class="description"><?php echo esc_html__( 'Pull Beds24 daily prices and apply prices to Homey nightly or daily rates.', 'ejames-channel-sync-homey' ); ?></p>
									</fieldset>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php echo esc_html__( 'Reservation Sync', 'ejames-channel-sync-homey' ); ?></th>
								<td>
									<?php
									$booking_sync_active = '1' === (string) ( $this->options['feature_booking_ingestion'] ?? '0' );
									$webhook_url         = Homey_Channel_Sync_Reservations::get_webhook_url();
									$failed_pushes_count = count(
										get_posts(
											array(
												'post_type'      => 'homey_reservation',
												'post_status'    => 'any',
												'posts_per_page' => 25,
												'fields'         => 'ids',
												'meta_query'     => array(
													array(
														'key'     => '_beds24_sync_status',
														'value'   => 'failed',
														'compare' => '=',
													),
												),
											)
										)
									);
									?>
									<fieldset>
										<label>
											<input type="checkbox" name="feature_booking_ingestion" id="feature_booking_ingestion" value="1" <?php checked( $booking_sync_active, true ); ?> />
											<strong><?php echo esc_html__( 'Enable Real-time Bidirectional Reservation Sync (Active)', 'ejames-channel-sync-homey' ); ?></strong>
										</label>
										<p class="description"><?php echo esc_html__( 'Pushes confirmed direct website bookings (guest details, dates, itemized daily rates, fees, discounts, and payments) immediately to Beds24 API v2, while ingesting external channel reservations and cancellations in real time via Beds24 Booking Webhooks.', 'ejames-channel-sync-homey' ); ?></p>

										<label style="display:block; margin-top:10px;">
											<input type="checkbox" name="push_pending_requests" id="push_pending_requests" value="1" <?php checked( $this->options['push_pending_requests'] ?? '0', '1' ); ?> />
											<?php echo esc_html__( 'Also push pending ("Under Review") booking requests to Beds24 as "request" status', 'ejames-channel-sync-homey' ); ?>
										</label>
										<p class="description"><?php echo esc_html__( 'Leave unchecked to only push confirmed ("Booked") reservations. Enable if you want unapproved applications to immediately hold inventory across OTAs in Beds24 while awaiting host review. Note: Beds24 blocks inventory for "request" bookings and lists them under Bookings > List, but hides "request" bars on the Beds24 Calendar grid until confirmed (or until "Show Request Bookings" is enabled in Beds24 Calendar view settings).', 'ejames-channel-sync-homey' ); ?></p>

										<div class="notice notice-warning inline" style="margin: 12px 0; padding: 10px 14px; background: #fffbeb; border-left: 4px solid #f59e0b; border-radius: 4px;">
											<p style="margin:0; font-size:13px; color:#92400e;">
												⚠️ <strong><?php echo esc_html__( 'Theme iCal Notice:', 'ejames-channel-sync-homey' ); ?></strong>
												<?php echo esc_html__( 'Enabling this feature replaces and disables Homey theme\'s native scheduled iCal synchronization and manual iCal UI triggers. Existing historical reservations and past iCal dates are preserved (forward-looking sync only).', 'ejames-channel-sync-homey' ); ?>
											</p>
										</div>

										<div id="beds24-webhook-info" style="margin-top: 15px; padding: 14px; background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 6px;">
											<label for="beds24_webhook_url" style="font-weight: 600; display: block; margin-bottom: 6px; color: #1e293b;">
												🔗 <?php echo esc_html__( 'Beds24 Booking Webhook URL (Authenticated):', 'ejames-channel-sync-homey' ); ?>
											</label>
											<div style="display: flex; gap: 8px; align-items: center; max-width: 720px; flex-wrap: wrap;">
												<input type="text" id="beds24_webhook_url" readonly value="<?php echo esc_url( $webhook_url ); ?>" class="large-text code" style="background:#fff; cursor:text; flex:1; min-width:280px;" />
												<button type="button" class="button button-secondary" onclick="navigator.clipboard.writeText(document.getElementById('beds24_webhook_url').value); this.innerText='<?php echo esc_js( __( 'Copied!', 'ejames-channel-sync-homey' ) ); ?>'; setTimeout(() => this.innerText='<?php echo esc_js( __( 'Copy URL', 'ejames-channel-sync-homey' ) ); ?>', 2000);">
													<?php echo esc_html__( 'Copy URL', 'ejames-channel-sync-homey' ); ?>
												</button>
												<button type="button" id="homey-sync-regen-secret-btn" class="button button-secondary">
													🔑 <?php echo esc_html__( 'Regenerate Secret', 'ejames-channel-sync-homey' ); ?>
												</button>
											</div>
											<p class="description" style="margin-top: 8px;">
												<?php echo esc_html__( 'Paste this URL in Beds24 under: Settings > Properties > Access > Booking Webhook. Select Webhook Version 2 (with JSON payload & personal data). Alternatively, pass the secret in a Custom Header named X-Channel-Sync-Secret.', 'ejames-channel-sync-homey' ); ?>
											</p>

											<div style="margin-top: 14px; padding-top: 12px; border-top: 1px solid #e2e8f0; display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
												<button type="button" id="homey-sync-pull-bookings-btn" class="button button-secondary" <?php echo ( $beds24_connected && $booking_sync_active ) ? '' : 'disabled'; ?>>
													⬇️ <?php echo esc_html__( 'Pull Upcoming Bookings from Beds24 Now', 'ejames-channel-sync-homey' ); ?>
												</button>
												<button type="button" id="homey-sync-retry-pushes-btn" class="button button-secondary" <?php echo ( $beds24_connected && $booking_sync_active ) ? '' : 'disabled'; ?>>
													🔁 <?php echo esc_html__( 'Retry Failed Website Pushes', 'ejames-channel-sync-homey' ); ?><?php echo $failed_pushes_count > 0 ? ' (' . esc_html( (string) $failed_pushes_count ) . ')' : ''; ?>
												</button>
												<span id="homey-reservations-sync-spinner" class="spinner" style="float:none; margin:0; display:none;"></span>
											</div>
											<p class="description" style="margin-top: 6px;">
												<?php echo esc_html__( 'Use "Pull Upcoming Bookings" once after enabling bidirectional sync to backfill existing future Beds24 bookings into Homey, or anytime to reconcile missed webhooks.', 'ejames-channel-sync-homey' ); ?>
											</p>
											<div id="homey-reservations-sync-status" class="homey-sync-status-box" style="display:none; margin-top: 10px; margin-bottom: 0;"></div>

											<?php
											$ical_backup       = Homey_Channel_Sync_Reservations::get_beds24_ical_backup();
											$ical_backup_count = count( $ical_backup['slots'] );
											$ical_backup_time  = (string) $ical_backup['updated_at'];
											?>
											<div id="beds24-legacy-ical-manager" style="margin-top: 16px; padding-top: 14px; border-top: 1px solid #cbd5e1;">
												<strong style="display:block; margin-bottom:6px; color:#1e293b;">
													🧹 <?php echo esc_html__( 'Beds24 Legacy Homey iCal Import Manager (Disable & 1-Click Restore):', 'ejames-channel-sync-homey' ); ?>
												</strong>
												<p class="description" style="margin-top:0; margin-bottom:10px;">
													<?php echo esc_html__( 'Safely disable old Homey iCal import feeds configured inside Beds24 (Channels > iCal Import) so Beds24 does not duplicate real-time API pushes. Only slots matching your Homey site are modified — third-party feeds (e.g. Whimstay, Airbnb, VRBO) are strictly preserved, and an exact backup snapshot is stored for 1-click restoration. Disabling Bidirectional Reservation Sync or deactivating this plugin automatically restores both Homey\'s native iCal cron and any backed-up Beds24 Homey iCal slots.', 'ejames-channel-sync-homey' ); ?>
												</p>
												<div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
													<button type="button" id="homey-sync-scan-beds24-ical-btn" class="button button-secondary" <?php echo $beds24_connected ? '' : 'disabled'; ?>>
														🔍 <?php echo esc_html__( 'Scan Beds24 Homey iCal Feeds', 'ejames-channel-sync-homey' ); ?>
													</button>
													<button type="button" id="homey-sync-disable-beds24-ical-btn" class="button button-secondary" style="border-color:#d97706; color:#92400e;" <?php echo $beds24_connected ? '' : 'disabled'; ?>>
														⏸️ <?php echo esc_html__( 'Disable Homey iCal Imports in Beds24', 'ejames-channel-sync-homey' ); ?>
													</button>
													<button type="button" id="homey-sync-restore-beds24-ical-btn" class="button button-secondary" <?php echo ( $beds24_connected && $ical_backup_count > 0 ) ? '' : 'disabled'; ?>>
														♻️ <?php echo esc_html__( 'Restore Homey iCal Imports in Beds24', 'ejames-channel-sync-homey' ); ?>
													</button>
													<span id="homey-beds24-ical-spinner" class="spinner" style="float:none; margin:0; display:none;"></span>
												</div>
												<p id="homey-beds24-ical-backup-meta" class="description" style="margin-top: 6px; font-weight: 500; color: #334155;">
													<?php
													if ( $ical_backup_count > 0 ) {
														echo esc_html(
															sprintf(
																/* translators: %d: slot count */
																__( 'Backup saved: %d Homey iCal slot(s)', 'ejames-channel-sync-homey' ),
																$ical_backup_count
															)
														);
														echo ' (<span class="homey-cs-admin-local-dt" data-utc="' . esc_attr( $ical_backup_time ) . '">' . esc_html( $ical_backup_time ) . '</span>)';
													} else {
														echo esc_html__( 'No disabled Homey iCal backup currently stored.', 'ejames-channel-sync-homey' );
													}
													?>
												</p>
												<div id="homey-beds24-ical-status" class="homey-sync-status-box" style="display:none; margin-top: 10px; margin-bottom: 0;"></div>
												<div id="homey-beds24-ical-scan-results" style="display:none;"></div>
											</div>
										</div>
									</fieldset>
								</td>
							</tr>
						</table>

						<?php
						$rate_adj_enabled     = (string) ( $this->options['rate_adjustment_enabled'] ?? '0' );
						$rate_adj_mode        = (string) ( $this->options['rate_adjustment_mode'] ?? 'percentage' );
						$rate_adj_value       = (string) ( $this->options['rate_adjustment_value'] ?? '0' );
						$rate_adj_rounding    = (string) ( $this->options['rate_adjustment_rounding'] ?? 'nearest' );
						$rate_adj_floor       = (string) ( $this->options['rate_adjustment_min_floor'] ?? '' );
						$rate_adj_strike      = (string) ( $this->options['rate_adjustment_show_strikethrough'] ?? '0' );
						$area_rules           = Homey_Channel_Sync_Rate_Adjuster::sanitize_area_rules( $this->options['rate_adjustment_area_rules'] ?? array() );
						$location_terms       = Homey_Channel_Sync_Rate_Adjuster::get_location_taxonomy_terms();
						$has_location_terms   = ! empty( $location_terms['listing_city'] ) || ! empty( $location_terms['listing_area'] );
						$show_promo_notice    = Homey_Channel_Sync_Rate_Adjuster::has_negative_adjustment( $this->options );
						?>

						<h3 class="homey-sync-card-title" style="margin-top:30px;"><?php echo esc_html__( 'Direct Rate Adjustment (Web Rate Overrides)', 'ejames-channel-sync-homey' ); ?></h3>
						<p class="description">
							<?php echo esc_html__( 'Apply a direct-booking discount or markup to synchronized Beds24 nightly rates before writing to Homey. Raw PMS rates are always preserved in post meta for safe rollback.', 'ejames-channel-sync-homey' ); ?>
						</p>

						<div id="homey-promo-stacking-notice" class="notice notice-warning inline" style="margin: 15px 0; padding: 12px 15px; background: #fffbeb; border-left: 4px solid #f59e0b; border-radius: 4px; <?php echo $show_promo_notice ? '' : 'display:none;'; ?>">
							<p style="margin:0; font-size:13px; color:#92400e;">
								⚠️ <strong><?php echo esc_html__( 'Promo Code Stacking Reminder:', 'ejames-channel-sync-homey' ); ?></strong>
								<?php echo esc_html__( 'External promo code or coupon plugins apply on top of the adjusted Homey nightly rate. For example, a -20% web rate adjustment combined with a 20% promo code compounds to a 36% total discount off the raw PMS rate.', 'ejames-channel-sync-homey' ); ?>
							</p>
						</div>

						<table class="form-table" style="margin-top:10px;">
							<tr>
								<th scope="row"><?php echo esc_html__( 'Enable Web Rate Adjustment', 'ejames-channel-sync-homey' ); ?></th>
								<td>
									<fieldset>
										<label>
											<input type="checkbox" name="rate_adjustment_enabled" id="rate_adjustment_enabled" value="1" <?php checked( $rate_adj_enabled, '1' ); ?> />
											<strong><?php echo esc_html__( 'Enable Direct Booking Web Rate Adjustments', 'ejames-channel-sync-homey' ); ?></strong>
										</label>
										<p class="description"><?php echo esc_html__( 'Disabled by default for full backward compatibility. Disabling and re-syncing cleanly reverts listings to unadjusted raw PMS rates.', 'ejames-channel-sync-homey' ); ?></p>
									</fieldset>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="rate_adjustment_mode"><?php echo esc_html__( 'Global Adjustment Mode', 'ejames-channel-sync-homey' ); ?></label></th>
								<td>
									<select name="rate_adjustment_mode" id="rate_adjustment_mode">
										<option value="percentage" <?php selected( $rate_adj_mode, 'percentage' ); ?>><?php echo esc_html__( 'Percentage (%)', 'ejames-channel-sync-homey' ); ?></option>
										<option value="fixed" <?php selected( $rate_adj_mode, 'fixed' ); ?>><?php echo esc_html__( 'Fixed Amount ($ per night)', 'ejames-channel-sync-homey' ); ?></option>
									</select>
									<p class="description"><?php echo esc_html__( 'Choose whether the global adjustment is applied as a percentage (e.g., -15%, +10%) or fixed dollar amount per night (e.g., -$15, +$10).', 'ejames-channel-sync-homey' ); ?></p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="rate_adjustment_value"><?php echo esc_html__( 'Global Adjustment Value', 'ejames-channel-sync-homey' ); ?></label></th>
								<td>
									<input type="number" step="0.01" name="rate_adjustment_value" id="rate_adjustment_value" value="<?php echo esc_attr( $rate_adj_value ); ?>" class="small-text" style="width: 110px;" />
									<p class="description"><?php echo esc_html__( 'Signed numeric value: use a negative number for a direct-booking discount (e.g. -15) or a positive number for a markup (e.g. 10). Set to 0 to only adjust specific areas or listings.', 'ejames-channel-sync-homey' ); ?></p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="rate_adjustment_rounding"><?php echo esc_html__( 'Rounding Rule', 'ejames-channel-sync-homey' ); ?></label></th>
								<td>
									<select name="rate_adjustment_rounding" id="rate_adjustment_rounding">
										<option value="nearest" <?php selected( $rate_adj_rounding, 'nearest' ); ?>><?php echo esc_html__( 'Nearest Whole Dollar (Default)', 'ejames-channel-sync-homey' ); ?></option>
										<option value="floor" <?php selected( $rate_adj_rounding, 'floor' ); ?>><?php echo esc_html__( 'Round Down (Floor)', 'ejames-channel-sync-homey' ); ?></option>
										<option value="ceil" <?php selected( $rate_adj_rounding, 'ceil' ); ?>><?php echo esc_html__( 'Round Up (Ceil)', 'ejames-channel-sync-homey' ); ?></option>
										<option value="exact" <?php selected( $rate_adj_rounding, 'exact' ); ?>><?php echo esc_html__( 'Exact (2 Decimal Places)', 'ejames-channel-sync-homey' ); ?></option>
									</select>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="rate_adjustment_min_floor"><?php echo esc_html__( 'Minimum Nightly Rate Floor', 'ejames-channel-sync-homey' ); ?></label></th>
								<td>
									<input type="number" step="0.01" min="0" name="rate_adjustment_min_floor" id="rate_adjustment_min_floor" value="<?php echo esc_attr( $rate_adj_floor ); ?>" class="small-text" placeholder="e.g. 50.00" style="width: 110px;" />
									<p class="description"><?php echo esc_html__( 'Optional global safety guardrail ($). Adjusted nightly rates will never drop below this floor (or <= $0). Overridable per Area/Subarea or Listing.', 'ejames-channel-sync-homey' ); ?></p>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php echo esc_html__( 'Live Rate Preview', 'ejames-channel-sync-homey' ); ?></th>
								<td>
									<div id="homey-global-rate-preview" class="homey-rate-preview-box">
										<label for="homey-rate-preview-sample" style="font-weight:600; font-size:12px; color:#475569;">
											<?php echo esc_html__( 'Sample PMS Rate ($):', 'ejames-channel-sync-homey' ); ?>
										</label>
										<input type="number" id="homey-rate-preview-sample" value="100.00" step="1" min="1" class="small-text" style="width:90px;" />
										<div id="homey-global-rate-preview-output" class="homey-rate-preview-result"></div>
									</div>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php echo esc_html__( 'Frontend Anchor / Strikethrough Display', 'ejames-channel-sync-homey' ); ?></th>
								<td>
									<fieldset>
										<label>
											<input type="checkbox" name="rate_adjustment_show_strikethrough" id="rate_adjustment_show_strikethrough" value="1" <?php checked( $rate_adj_strike, '1' ); ?> />
											<strong><?php echo esc_html__( 'Display struck-through raw PMS rate alongside discounted direct nightly rate', 'ejames-channel-sync-homey' ); ?></strong>
										</label>
										<p class="description"><?php echo esc_html__( 'Shows the original PMS rate struck through next to the lower direct nightly rate (e.g., $118 → $94 / night) in listing price headers and daily checkout breakdowns while keeping calendar cells clean.', 'ejames-channel-sync-homey' ); ?></p>
									</fieldset>
								</td>
							</tr>
						</table>

						<div id="homey-area-rate-rules-section" style="margin-top: 25px; padding-top: 20px; border-top: 1px solid #f0f0f1;">
							<div style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; margin-bottom:10px;">
								<div>
									<h4 style="margin:0 0 4px 0; font-size:15px; font-weight:600; color:#1d2327;">
										<?php echo esc_html__( 'Area & Subarea Taxonomy Rate Rules', 'ejames-channel-sync-homey' ); ?>
									</h4>
									<p class="description" style="margin:0;">
										<?php echo esc_html__( 'Target distinct discounts, markups, or exclusions by Area / City (listing_city) or Subarea (listing_area). Precedence: Per-Listing Override > Subarea (listing_area) > Area / City (listing_city) > Global. If a listing matches multiple terms in the same taxonomy, the highest-priority row (#1) wins.', 'ejames-channel-sync-homey' ); ?>
									</p>
								</div>
								<button type="button" id="homey-add-area-rule-btn" class="button button-secondary" <?php echo $has_location_terms ? '' : 'disabled'; ?>>
									+ <?php echo esc_html__( 'Add Area / Subarea Rule', 'ejames-channel-sync-homey' ); ?>
								</button>
							</div>

							<?php if ( ! $has_location_terms ) : ?>
								<div class="homey-sync-status-box homey-sync-status-info" style="margin-top:12px;">
									<span><?php echo esc_html__( 'No Homey Area/City (listing_city) or Subarea (listing_area) taxonomy terms were found on this site yet. Add location terms in WordPress to configure market-specific rate rules.', 'ejames-channel-sync-homey' ); ?></span>
								</div>
							<?php endif; ?>

							<table class="widefat striped homey-area-rules-table" style="margin-top:12px;">
								<thead>
									<tr>
										<th style="width:55px;"><?php echo esc_html__( 'Priority', 'ejames-channel-sync-homey' ); ?></th>
										<th style="width:185px;"><?php echo esc_html__( 'Location Taxonomy', 'ejames-channel-sync-homey' ); ?></th>
										<th style="width:170px;"><?php echo esc_html__( 'Term', 'ejames-channel-sync-homey' ); ?></th>
										<th style="width:155px;"><?php echo esc_html__( 'Mode', 'ejames-channel-sync-homey' ); ?></th>
										<th style="width:90px;"><?php echo esc_html__( 'Value', 'ejames-channel-sync-homey' ); ?></th>
										<th style="width:105px;"><?php echo esc_html__( 'Min Floor ($)', 'ejames-channel-sync-homey' ); ?></th>
										<th style="width:130px;"><?php echo esc_html__( 'Matched Listings', 'ejames-channel-sync-homey' ); ?></th>
										<th style="width:155px;"><?php echo esc_html__( 'Preview ($100 PMS)', 'ejames-channel-sync-homey' ); ?></th>
										<th style="width:95px;"><?php echo esc_html__( 'Actions', 'ejames-channel-sync-homey' ); ?></th>
									</tr>
								</thead>
								<tbody id="homey-area-rules-tbody">
									<?php if ( empty( $area_rules ) ) : ?>
										<tr class="homey-area-rules-empty">
											<td colspan="9" style="text-align:center; padding:18px; color:#64748b;">
												<?php echo esc_html__( 'No area or subarea rate rules configured. All listings without a per-listing override will inherit the Global adjustment above.', 'ejames-channel-sync-homey' ); ?>
											</td>
										</tr>
									<?php else : ?>
										<?php foreach ( $area_rules as $idx => $rule ) : ?>
											<?php
											$rule_tax   = (string) $rule['taxonomy'];
											$rule_tid   = (int) $rule['term_id'];
											$rule_mode  = (string) $rule['mode'];
											$rule_val   = (string) $rule['value'];
											$rule_floor = (string) $rule['min_floor'];
											$tax_terms  = $location_terms[ $rule_tax ] ?? array();
											?>
											<tr class="homey-area-rule-row">
												<td><span class="homey-priority-pill">#<?php echo esc_html( (string) ( $idx + 1 ) ); ?></span></td>
												<td>
													<select class="homey-rule-taxonomy" name="rate_adjustment_area_rules[<?php echo esc_attr( (string) $idx ); ?>][taxonomy]">
														<option value="listing_city" <?php selected( $rule_tax, 'listing_city' ); ?>><?php echo esc_html__( 'Area / City (listing_city)', 'ejames-channel-sync-homey' ); ?></option>
														<option value="listing_area" <?php selected( $rule_tax, 'listing_area' ); ?>><?php echo esc_html__( 'Subarea (listing_area)', 'ejames-channel-sync-homey' ); ?></option>
													</select>
												</td>
												<td>
													<select class="homey-rule-term" name="rate_adjustment_area_rules[<?php echo esc_attr( (string) $idx ); ?>][term_id]">
														<option value=""><?php echo esc_html__( '-- Select Term --', 'ejames-channel-sync-homey' ); ?></option>
														<?php foreach ( $tax_terms as $term_item ) : ?>
															<option value="<?php echo esc_attr( (string) $term_item['term_id'] ); ?>" <?php selected( $rule_tid, (int) $term_item['term_id'] ); ?>>
																<?php echo esc_html( $term_item['name'] ); ?>
															</option>
														<?php endforeach; ?>
													</select>
												</td>
												<td>
													<select class="homey-rule-mode" name="rate_adjustment_area_rules[<?php echo esc_attr( (string) $idx ); ?>][mode]">
														<option value="percentage" <?php selected( $rule_mode, 'percentage' ); ?>><?php echo esc_html__( 'Percentage (%)', 'ejames-channel-sync-homey' ); ?></option>
														<option value="fixed" <?php selected( $rule_mode, 'fixed' ); ?>><?php echo esc_html__( 'Fixed ($/night)', 'ejames-channel-sync-homey' ); ?></option>
														<option value="exclude" <?php selected( $rule_mode, 'exclude' ); ?>><?php echo esc_html__( 'Exclude (Keep Raw PMS Rate)', 'ejames-channel-sync-homey' ); ?></option>
													</select>
												</td>
												<td>
													<input type="number" step="0.01" class="small-text homey-rule-value" name="rate_adjustment_area_rules[<?php echo esc_attr( (string) $idx ); ?>][value]" value="<?php echo esc_attr( $rule_val ); ?>" style="width:80px;" <?php disabled( $rule_mode, 'exclude' ); ?> />
												</td>
												<td>
													<input type="number" step="0.01" min="0" class="small-text homey-rule-floor" name="rate_adjustment_area_rules[<?php echo esc_attr( (string) $idx ); ?>][min_floor]" value="<?php echo esc_attr( $rule_floor ); ?>" placeholder="<?php echo esc_attr__( 'Global default', 'ejames-channel-sync-homey' ); ?>" style="width:95px;" <?php disabled( $rule_mode, 'exclude' ); ?> />
												</td>
												<td class="homey-rule-matched-count"><span class="description">—</span></td>
												<td class="homey-rule-preview"></td>
												<td>
													<div class="homey-rule-actions">
														<button type="button" class="button button-small homey-rule-move-up" title="<?php echo esc_attr__( 'Move Up', 'ejames-channel-sync-homey' ); ?>">↑</button>
														<button type="button" class="button button-small homey-rule-move-down" title="<?php echo esc_attr__( 'Move Down', 'ejames-channel-sync-homey' ); ?>">↓</button>
														<button type="button" class="button button-small homey-rule-remove" title="<?php echo esc_attr__( 'Remove', 'ejames-channel-sync-homey' ); ?>" style="color:#d63638;">✕</button>
													</div>
												</td>
											</tr>
										<?php endforeach; ?>
									<?php endif; ?>
								</tbody>
							</table>
						</div>

						<h3 class="homey-sync-card-title" style="margin-top:30px;"><?php echo esc_html__( 'WP-Cron background schedule', 'ejames-channel-sync-homey' ); ?></h3>
						<p class="description"><?php echo esc_html__( 'Configure the background frequency at which dynamic rates are updated from the Beds24 server.', 'ejames-channel-sync-homey' ); ?></p>

						<table class="form-table">
							<tr>
								<th scope="row"><label for="cron_schedule"><?php echo esc_html__( 'Automated Sync Interval', 'ejames-channel-sync-homey' ); ?></label></th>
								<td>
									<select name="cron_schedule" id="cron_schedule">
										<option value="twicedaily" <?php selected( $this->options['cron_schedule'] ?? 'twicedaily', 'twicedaily' ); ?>><?php echo esc_html__( 'Every 12 Hours (Twice Daily)', 'ejames-channel-sync-homey' ); ?></option>
										<option value="daily" <?php selected( $this->options['cron_schedule'] ?? 'twicedaily', 'daily' ); ?>><?php echo esc_html__( 'Every 24 Hours (Once Daily)', 'ejames-channel-sync-homey' ); ?></option>
										<option value="weekly" <?php selected( $this->options['cron_schedule'] ?? 'twicedaily', 'weekly' ); ?>><?php echo esc_html__( 'Every 7 Days (Once Weekly)', 'ejames-channel-sync-homey' ); ?></option>
										<option value="monthly" <?php selected( $this->options['cron_schedule'] ?? 'twicedaily', 'monthly' ); ?>><?php echo esc_html__( 'Every 30 Days (Once Monthly)', 'ejames-channel-sync-homey' ); ?></option>
									</select>

									<?php
									$next_run = wp_next_scheduled( 'ejames_channel_sync_cron_hook' );
									if ( $next_run ) :
										?>
										<p class="description" style="margin-top:10px; color:#0a4b78; font-weight:600;">
											⏰ <?php echo esc_html__( 'Next Automated Run:', 'ejames-channel-sync-homey' ); ?> 
											<code><?php echo esc_html( wp_date( 'l F j \a\t g:ia', $next_run ) ); ?></code>
										</p>
									<?php else : ?>
										<p class="description" style="margin-top:10px; color:#d63638; font-weight:600;">
											⚠️ <?php echo esc_html__( 'Background sync task is currently unscheduled. Connect your API and save settings to schedule.', 'ejames-channel-sync-homey' ); ?>
										</p>
									<?php endif; ?>
								</td>
							</tr>
						</table>

						<h3 class="homey-sync-card-title" style="margin-top:30px;"><?php echo esc_html__( 'Manual Sync Trigger', 'ejames-channel-sync-homey' ); ?></h3>
						<p class="description"><?php echo esc_html__( 'Execute the full Beds24 daily pricing synchronization instantly bypassing the next automated background task run.', 'ejames-channel-sync-homey' ); ?></p>

						<?php
						$features_active   = ( '1' === ( $this->options['feature_price_sync'] ?? '0' ) );
						$sync_btn_disabled = ( ! $beds24_connected || ! $features_active ) ? 'disabled' : '';
						?>
						<div style="margin-top:20px;">
							<button type="button" id="homey-sync-trigger" class="button button-large homey-sync-btn-primary" <?php echo $sync_btn_disabled; ?>>
								🔄 <?php echo esc_html__( 'Sync Now (Force Update)', 'ejames-channel-sync-homey' ); ?>
							</button>
							
							<p id="homey-sync-conn-warning" class="description" style="color:#d63638; margin-top: 5px; <?php echo ! $beds24_connected ? '' : 'display:none;'; ?>">
								<?php echo esc_html__( 'Please establish API connection first to enable synchronization.', 'ejames-channel-sync-homey' ); ?>
							</p>

							<p id="homey-sync-feature-warning" class="description" style="color:#d63638; margin-top: 5px; <?php echo ( $beds24_connected && ! $features_active ) ? '' : 'display:none;'; ?>">
								<?php echo esc_html__( 'Please enable at least one active synchronization feature (e.g. Dynamic Price Overrides) above to enable manual triggering.', 'ejames-channel-sync-homey' ); ?>
							</p>
						</div>

						<div id="sync-progress-box" class="homey-sync-status-box" style="display:none; margin-top:20px;"></div>
						<pre id="sync-console" class="sync-progress-console"></pre>
					</div>
				<?php endif; ?>

				<!-- TAB 4: Debug Logs -->
				<?php
				if ( $active_tab === 'logs' ) :
					$logger       = Homey_Sync_Logger::get_instance();
					$log_content  = $logger->read_current_log();
					$download_url = add_query_arg(
						array(
							'action_download_logs' => '1',
							'security'             => wp_create_nonce( 'ejames_channel_sync_download_logs_nonce' ),
						),
						$settings_url
					);
					?>
					<div class="homey-sync-card">
						<h3 class="homey-sync-card-title"><?php echo esc_html__( 'API & Sync Debug Logging', 'ejames-channel-sync-homey' ); ?></h3>
						<p class="description">
							<?php echo esc_html__( 'Track API requests, payload responses, transient states, and cron telemetry for Beds24 PMS integration.', 'ejames-channel-sync-homey' ); ?>
						</p>

						<table class="form-table" style="margin-top:15px; margin-bottom: 25px;">
							<tr>
								<th scope="row"><?php echo esc_html__( 'Logging Toggle', 'ejames-channel-sync-homey' ); ?></th>
								<td>
									<fieldset>
										<label>
											<input type="checkbox" name="enable_debug_log" value="1" <?php checked( $this->options['enable_debug_log'] ?? '0', '1' ); ?> />
											<strong><?php echo esc_html__( 'Enable API & Sync Debug Logging', 'ejames-channel-sync-homey' ); ?></strong>
										</label>
										<p class="description"><?php echo esc_html__( 'Only writes non-error synchronization events and detailed API telemetries to disk when checked.', 'ejames-channel-sync-homey' ); ?></p>
									</fieldset>
								</td>
							</tr>
						</table>

						<div class="homey-sync-actions-row" style="margin-bottom: 10px;">
							<div class="homey-sync-actions-left">
								<h4 style="margin: 0; font-size: 14px; font-weight: 600; color: #2c3338;"><?php echo esc_html__( 'Active Monthly Log File Content:', 'ejames-channel-sync-homey' ); ?></h4>
							</div>
							<div class="homey-sync-actions-right">
								<a href="<?php echo esc_url( $download_url ); ?>" class="button button-secondary">
									📥 <?php echo esc_html__( 'Download Log File', 'ejames-channel-sync-homey' ); ?>
								</a>
								<button type="button" id="homey-sync-clear-logs-btn" class="button button-secondary" style="color: #d63638; border-color: #d63638;">
									🗑️ <?php echo esc_html__( 'Clear Log File', 'ejames-channel-sync-homey' ); ?>
								</button>
								<span class="spinner test-connection-loader" style="margin:0;"></span>
							</div>
						</div>

						<div id="automatch-status-msg" class="homey-sync-status-box" style="display:none; margin: 15px 0;"></div>

						<pre id="homey-sync-log-viewer-console" style="background: #1e1e1e; color: #f1f1f1; font-family: monospace; padding: 18px; border-radius: 4px; max-height: 400px; overflow-y: auto; font-size: 12px; line-height: 1.5; border: 1px solid #333; margin-top: 10px;"><?php echo esc_html( $log_content ); ?></pre>
					</div>
				<?php endif; ?>

				<!-- Form Actions Footer -->
				<div style="margin-top:20px;">
					<input type="submit" name="submit_save" class="button button-primary button-large" value="<?php echo esc_attr__( 'Save Settings', 'ejames-channel-sync-homey' ); ?>" />
				</div>
			</form>
		</div>
		<?php
	}
}
