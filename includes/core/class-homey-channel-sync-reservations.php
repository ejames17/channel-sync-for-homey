<?php
/**
 * Reservation Synchronization Manager Class.
 *
 * Coordinates real-time bidirectional booking synchronization between the Homey Theme
 * and Beds24 PMS (API v2) via REST Webhook receiver, forward-looking pull sync,
 * and direct website booking push engine.
 *
 * @package HomeyChannelSync
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Reservation Synchronization Manager Class.
 */
class Homey_Channel_Sync_Reservations {

	/**
	 * Option key for plugin settings.
	 */
	public const OPTIONS_KEY = 'ejames_channel_sync_options';

	/**
	 * Option key storing backup snapshots of disabled Beds24 Homey iCal import slots for 1-click restore.
	 */
	public const BEDS24_ICAL_BACKUP_OPTION = 'ejames_channel_sync_beds24_ical_backup';

	/**
	 * Circular echo disregard window in seconds after an outbound website push.
	 */
	public const CIRCULAR_ECHO_WINDOW_SECONDS = 120;

	/**
	 * Meta keys whose updates should queue an outbound booking sync evaluation.
	 *
	 * @var array<int, string>
	 */
	private const WATCHED_META_KEYS = array(
		'reservation_status',
		'reservation_checkin_date',
		'reservation_checkout_date',
		'reservation_total',
		'reservation_upfront',
		'reservation_balance',
		'reservation_guests',
		'reservation_adult_guest',
		'reservation_child_guest',
		'reservation_meta',
		'homey_reservation_extra_expenses',
		'homey_reservation_discount',
		'_booking_refund_amount',
	);

	/**
	 * In-memory per-reservation push lock to prevent circular/recursive outbound pushes.
	 *
	 * @var array<int, bool>
	 */
	private static array $push_lock = array();

	/**
	 * Global flag indicating an inbound webhook/pull write is currently executing.
	 *
	 * @var bool
	 */
	private static bool $inbound_sync_in_progress = false;

	/**
	 * Queued reservation IDs to flush once at PHP shutdown so all post meta writes settle first.
	 *
	 * @var array<int, bool>
	 */
	private static array $queued_pushes = array();

	/**
	 * Whether the shutdown flush callback has been registered in the current request.
	 *
	 * @var bool
	 */
	private static bool $shutdown_registered = false;

	/**
	 * Constructor.
	 *
	 * Sets up REST routes, AJAX actions, iCal disabling, UI overrides, and lifecycle hooks.
	 */
	public function __construct() {
		// Always register REST API webhook endpoint (checks active toggle at request time).
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		// Admin AJAX actions for manual pull sync, push retry, webhook secret rotation, force single-booking re-sync, and Beds24 iCal import disable/restore.
		add_action( 'wp_ajax_ejames_channel_sync_pull_bookings', array( $this, 'ajax_pull_bookings' ) );
		add_action( 'wp_ajax_ejames_channel_sync_retry_failed_pushes', array( $this, 'ajax_retry_failed_pushes' ) );
		add_action( 'wp_ajax_ejames_channel_sync_force_push_reservation', array( $this, 'ajax_force_push_reservation' ) );
		add_action( 'wp_ajax_ejames_channel_sync_regenerate_webhook_secret', array( $this, 'ajax_regenerate_webhook_secret' ) );
		add_action( 'wp_ajax_ejames_channel_sync_scan_beds24_ical', array( $this, 'ajax_scan_beds24_ical' ) );
		add_action( 'wp_ajax_ejames_channel_sync_disable_beds24_ical', array( $this, 'ajax_disable_beds24_ical' ) );
		add_action( 'wp_ajax_ejames_channel_sync_restore_beds24_ical', array( $this, 'ajax_restore_beds24_ical' ) );

		// Hook on init (priority 99) so homey-core and theme hooks are already registered before we inspect/disable them.
		add_action( 'init', array( $this, 'bootstrap_active_hooks' ), 99 );
	}

	/**
	 * Check whether real-time bidirectional reservation sync is enabled.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		$options = get_option( self::OPTIONS_KEY, array() );
		return is_array( $options ) && ! empty( $options['feature_booking_ingestion'] ) && '1' === (string) $options['feature_booking_ingestion'];
	}

	/**
	 * Retrieve or lazily generate the configured Beds24 webhook secret token.
	 *
	 * @param bool $create_if_missing Whether to generate and persist a secret if none exists yet.
	 * @return string
	 */
	public static function get_webhook_secret( bool $create_if_missing = false ): string {
		$options = get_option( self::OPTIONS_KEY, array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}

		$secret = isset( $options['webhook_secret'] ) ? trim( (string) $options['webhook_secret'] ) : '';
		if ( '' === $secret && $create_if_missing ) {
			$secret                    = wp_generate_password( 32, false, false );
			$options['webhook_secret'] = $secret;
			update_option( self::OPTIONS_KEY, $options );
		}

		return $secret;
	}

	/**
	 * Build the full copyable Beds24 Booking Webhook URL including the secret query token.
	 *
	 * @return string
	 */
	public static function get_webhook_url(): string {
		$base_url = rest_url( 'channel-sync-homey/v1/beds24-webhook' );
		$secret   = self::get_webhook_secret( true );
		if ( '' !== $secret ) {
			return add_query_arg( 'secret', $secret, $base_url );
		}
		return $base_url;
	}

	/**
	 * Register active synchronization hooks after plugins and theme have initialized.
	 */
	public function bootstrap_active_hooks(): void {
		if ( ! self::is_active() ) {
			return;
		}

		// 1. Disable Homey theme's native scheduled iCal cron and manual/visit AJAX iCal imports.
		$this->disable_theme_ical_cron();

		// 2. Visually grey out and disable native Homey iCal UI controls with explanatory tooltip,
		// and enhance Homey Reservations dashboard with Channel/Beds24 badges, guest info, local timestamps,
		// and read-only action protection for externally imported Beds24 bookings.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_ical_disable_assets' ), 30 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_ical_disable_assets' ), 30 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_dashboard_reservation_badges' ), 35 );

		// 2b. Server-side guard preventing local cancel/refund/modify/delete AJAX actions on Beds24-imported bookings.
		foreach ( self::get_guarded_external_ajax_actions() as $ajax_action ) {
			add_action( 'wp_ajax_' . $ajax_action, array( $this, 'guard_imported_beds24_reservation_ajax' ), 1 );
		}

		// 3. Hook standard WordPress / Homey reservation & invoice events (coalesced onto shutdown).
		add_action( 'save_post_homey_reservation', array( $this, 'on_reservation_saved' ), 20, 3 );
		add_action( 'added_post_meta', array( $this, 'on_reservation_meta_changed' ), 20, 4 );
		add_action( 'updated_post_meta', array( $this, 'on_reservation_meta_changed' ), 20, 4 );
		add_action( 'save_post_homey_invoice', array( $this, 'on_invoice_saved' ), 20, 3 );
		add_action( 'wp_trash_post', array( $this, 'on_reservation_trashed' ), 20, 1 );

		// 4. Hook Reservation Resources / Homey Child / RR Agentic Commerce lifecycle actions.
		add_action( 'rr_reservation_created', array( $this, 'on_lifecycle_reservation_event' ), 20, 2 );
		add_action( 'rr_reservation_confirmed', array( $this, 'on_lifecycle_reservation_event' ), 20, 2 );
		add_action( 'rr_reservation_declined', array( $this, 'on_lifecycle_reservation_event' ), 20, 2 );
		add_action( 'rr_agentic_reservation_created', array( $this, 'on_agentic_reservation_created' ), 20, 3 );
		add_action( 'homey_after_reservation_refund', array( $this, 'on_reservation_refunded' ), 20, 2 );

		// 5. Automatically retry any failed outbound booking pushes during scheduled cron runs.
		add_action( 'ejames_channel_sync_cron_hook', array( $this, 'retry_failed_pushes' ), 20 );
	}

	/**
	 * Disable Homey Theme's native scheduled iCal cron jobs and AJAX iCal polling to prevent host conflicts.
	 *
	 * Preserves all historical iCal calendar data and `homey_ical_feeds_meta` (forward-looking only).
	 */
	public function disable_theme_ical_cron(): void {
		if ( wp_next_scheduled( 'homey_ical_sync' ) ) {
			wp_clear_scheduled_hook( 'homey_ical_sync' );
			Homey_Sync_Logger::log( 'info', 'Cleared Homey theme native homey_ical_sync cron schedule.' );
		}

		// Unhook homey-core's cron callback (now guaranteed to run after homey-core registers it).
		remove_action( 'homey_ical_sync', 'homey_ical_sync_callback', 10 );

		// Intercept Homey's native AJAX iCal import endpoints so stale feeds cannot overwrite live webhook dates.
		remove_action( 'wp_ajax_homey_add_ical_feeds', 'homey_add_ical_feeds', 10 );
		add_action( 'wp_ajax_homey_add_ical_feeds', array( $this, 'ajax_block_native_ical_import' ), 1 );

		remove_action( 'wp_ajax_homey_run_ical_ajaxly_when_visit_listing', 'homey_run_ical_ajaxly_when_visit_listing', 10 );
		remove_action( 'wp_ajax_nopriv_homey_run_ical_ajaxly_when_visit_listing', 'homey_run_ical_ajaxly_when_visit_listing', 10 );
		add_action( 'wp_ajax_homey_run_ical_ajaxly_when_visit_listing', array( $this, 'ajax_noop_visit_ical_sync' ), 1 );
		add_action( 'wp_ajax_nopriv_homey_run_ical_ajaxly_when_visit_listing', array( $this, 'ajax_noop_visit_ical_sync' ), 1 );
	}

	/**
	 * Re-enable Homey theme's native `homey_ical_sync` WP-Cron schedule when reverting to iCal sync.
	 *
	 * Uses Homey Core's `hourlyfour` interval when registered, falling back to `twicedaily`.
	 * Because `homey_ical_feeds_meta` and `homey_ical_id` are never deleted, native iCal sync
	 * resumes seamlessly on the next cron tick.
	 *
	 * @return bool True if cron is now scheduled (either already scheduled or freshly restored).
	 */
	public function restore_theme_ical_cron(): bool {
		if ( ! function_exists( 'homey_ical_sync_callback' ) && ! post_type_exists( 'listing' ) ) {
			return false;
		}

		if ( ! has_action( 'homey_ical_sync', 'homey_ical_sync_callback' ) && function_exists( 'homey_ical_sync_callback' ) ) {
			add_action( 'homey_ical_sync', 'homey_ical_sync_callback', 10 );
		}

		if ( wp_next_scheduled( 'homey_ical_sync' ) ) {
			return true;
		}

		$schedules = function_exists( 'wp_get_schedules' ) ? wp_get_schedules() : array();
		$interval  = isset( $schedules['hourlyfour'] ) ? 'hourlyfour' : 'twicedaily';

		$scheduled = wp_schedule_event( time() + 60, $interval, 'homey_ical_sync' );
		if ( false !== $scheduled ) {
			Homey_Sync_Logger::log( 'info', sprintf( 'Restored Homey theme native homey_ical_sync cron schedule (%s).', $interval ) );
			return true;
		}

		Homey_Sync_Logger::log( 'warning', 'Attempted to restore Homey theme native homey_ical_sync cron schedule, but wp_schedule_event returned false.' );
		return false;
	}

	/**
	 * Restore all legacy iCal settings across BOTH Homey (native cron) and Beds24 (any backed-up disabled slots).
	 *
	 * Invoked automatically on plugin deactivation and when Bidirectional Reservation Sync is turned OFF.
	 *
	 * @return array{cron_restored: bool, beds24_had_backup: bool, beds24_restored_count: int, beds24_success: bool, beds24_message: string}
	 */
	public function restore_all_legacy_ical_settings(): array {
		$cron_restored = $this->restore_theme_ical_cron();
		$backup        = self::get_beds24_ical_backup();
		$has_backup    = ! empty( $backup['slots'] );

		$beds24_restored_count = 0;
		$beds24_success        = true;
		$beds24_message        = '';

		if ( $has_backup ) {
			$res                   = $this->restore_beds24_homey_ical_imports();
			$beds24_restored_count = (int) ( $res['restored_count'] ?? 0 );
			$beds24_success        = ! empty( $res['success'] );
			$beds24_message        = (string) ( $res['message'] ?? '' );
		}

		return array(
			'cron_restored'         => $cron_restored,
			'beds24_had_backup'     => $has_backup,
			'beds24_restored_count' => $beds24_restored_count,
			'beds24_success'        => $beds24_success,
			'beds24_message'        => $beds24_message,
		);
	}

	/**
	 * AJAX guard blocking manual Homey iCal feed imports while bidirectional sync is active.
	 */
	public function ajax_block_native_ical_import(): void {
		wp_send_json(
			array(
				'success' => false,
				'message' => esc_html__( 'iCal synchronization is managed by Channel Sync for Homey. Direct manual feeds are disabled.', 'ejames-channel-sync-homey' ),
			)
		);
	}

	/**
	 * Silent AJAX no-op for Homey's listing-visit background iCal poll while bidirectional sync is active.
	 */
	public function ajax_noop_visit_ical_sync(): void {
		wp_send_json(
			array(
				'success' => true,
				'message' => esc_html__( 'Calendar managed in real time by Channel Sync for Homey.', 'ejames-channel-sync-homey' ),
			)
		);
	}

	/**
	 * Register the REST API route for incoming Beds24 webhooks.
	 *
	 * Endpoint: POST /wp-json/channel-sync-homey/v1/beds24-webhook
	 */
	public function register_rest_routes(): void {
		register_rest_route(
			'channel-sync-homey/v1',
			'/beds24-webhook',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_beds24_webhook' ),
				'permission_callback' => array( $this, 'verify_webhook_permission' ),
			)
		);
	}

	/**
	 * Authenticate incoming Beds24 webhook requests via configured secret query param or custom header.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return bool|WP_Error True if authorized, WP_Error(401) if secret mismatch.
	 */
	public function verify_webhook_permission( WP_REST_Request $request ): bool|WP_Error {
		$expected_secret = self::get_webhook_secret( false );

		// If no secret has been configured yet (e.g., fresh legacy install), allow and log notice.
		if ( '' === $expected_secret ) {
			return true;
		}

		$provided_secret = trim( (string) ( $request->get_param( 'secret' ) ?? $request->get_param( 'token' ) ?? '' ) );
		if ( '' === $provided_secret ) {
			$provided_secret = trim(
				(string) (
					$request->get_header( 'x-channel-sync-secret' )
					?: $request->get_header( 'x-beds24-webhook-secret' )
					?: ''
				)
			);
		}

		if ( '' === $provided_secret || ! hash_equals( $expected_secret, $provided_secret ) ) {
			Homey_Sync_Logger::log( 'warning', 'Rejected inbound Beds24 webhook: Invalid or missing webhook secret.' );
			return new WP_Error(
				'ejames_channel_sync_unauthorized_webhook',
				esc_html__( 'Invalid or missing webhook secret.', 'ejames-channel-sync-homey' ),
				array( 'status' => 401 )
			);
		}

		return true;
	}

	/**
	 * Enqueue styles and scripts to visually disable and grey out Homey native iCal UI with an informative tooltip.
	 */
	public function enqueue_ical_disable_assets(): void {
		if ( ! self::is_active() ) {
			return;
		}

		$tooltip_text = __( 'iCal synchronization is managed by Channel Sync for Homey. Direct manual feeds are disabled.', 'ejames-channel-sync-homey' );
		$badge_label  = __( 'Managed by Channel Sync', 'ejames-channel-sync-homey' );
		$banner_title = __( 'Channel Sync Active:', 'ejames-channel-sync-homey' );

		$custom_css = "
			.homey-cs-ical-disabled-wrapper {
				position: relative;
				display: inline-flex;
				align-items: center;
				cursor: not-allowed !important;
			}
			.homey-cs-ical-disabled {
				opacity: 0.45 !important;
				pointer-events: none !important;
				filter: grayscale(100%);
			}
			.homey-cs-badge-notice {
				display: inline-flex;
				align-items: center;
				background: #0f172a;
				color: #f8fafc;
				padding: 3px 8px;
				border-radius: 4px;
				font-size: 11px;
				font-weight: 600;
				margin-left: 6px;
				vertical-align: middle;
				cursor: help;
			}
			.homey-cs-modal-banner {
				background-color: #eff6ff;
				border-left: 4px solid #3b82f6;
				color: #1e3a8a;
				padding: 12px 16px;
				margin-bottom: 15px;
				font-size: 13px;
				line-height: 1.5;
				border-radius: 2px;
			}
		";
		wp_register_style( 'homey-cs-ical-disable-style', false );
		wp_enqueue_style( 'homey-cs-ical-disable-style' );
		wp_add_inline_style( 'homey-cs-ical-disable-style', $custom_css );

		$custom_js = "
			(function($) {
				$(document).ready(function() {
					var tooltipText = " . wp_json_encode( $tooltip_text ) . ";
					var badgeLabel  = " . wp_json_encode( $badge_label ) . ";
					var bannerTitle = " . wp_json_encode( $banner_title ) . ";

					// 1. Identify and disable Sync iCal dropdown button on listing calendar tabs.
					// Wrap in a hoverable container so the browser displays the title tooltip even while the inner control has pointer-events:none.
					var \$syncBtn = $('.calendar-navigation .btn-group:has([data-target=\"#modal-calendar-import\"]), .calendar-navigation .btn-group:has([data-target=\"#modal-calendar-export\"]), .calendar-navigation button:contains(\"Sync iCal\")');
					if (\$syncBtn.length) {
						\$syncBtn.each(function() {
							var \$el = $(this);
							if (!\$el.parent().hasClass('homey-cs-ical-disabled-wrapper')) {
								\$el.wrap($('<span class=\"homey-cs-ical-disabled-wrapper\"></span>').attr('title', tooltipText));
							}
							\$el.addClass('homey-cs-ical-disabled').attr('aria-disabled', 'true');
							\$el.find('button, a').prop('disabled', true).attr('tabindex', '-1');
							var \$wrapper = \$el.parent('.homey-cs-ical-disabled-wrapper');
							if (!\$wrapper.next('.homey-cs-badge-notice').length) {
								\$wrapper.after($('<span class=\"homey-cs-badge-notice\"></span>').attr('title', tooltipText).text('⚡ ' + badgeLabel));
							}
						});
					}

					// 2. Inject banner and disable inputs inside modal-calendar-import and modal-calendar-export.
					var \$importModal = $('#modal-calendar-import, #modal-calendar-export');
					if (\$importModal.length) {
						\$importModal.each(function() {
							var \$modal = $(this);
							if (!\$modal.find('.homey-cs-modal-banner').length) {
								var \$banner = $('<div class=\"homey-cs-modal-banner\"></div>');
								\$banner.append($('<strong></strong>').text(bannerTitle + ' '));
								\$banner.append(document.createTextNode(tooltipText));
								\$modal.find('.modal-body').prepend(\$banner);
							}
							\$modal.find('input, select, textarea, button[type=\"submit\"], .btn-primary, .btn-action').prop('disabled', true).addClass('disabled');
						});
					}
				});
			})(jQuery);
		";
		wp_register_script( 'homey-cs-ical-disable-script', '', array( 'jquery' ), false, true );
		wp_enqueue_script( 'homey-cs-ical-disable-script' );
		wp_add_inline_script( 'homey-cs-ical-disable-script', $custom_js );
	}

	/**
	 * Handle incoming Beds24 Webhook POST requests.
	 *
	 * Supports Beds24 Webhook Version 2 JSON envelopes (`{ timeStamp, booking, invoiceItems, infoItems }`),
	 * batch arrays, flat booking payloads, and Version 1 query/form fallback.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response REST response.
	 */
	public function handle_beds24_webhook( WP_REST_Request $request ): WP_REST_Response {
		if ( ! self::is_active() ) {
			Homey_Sync_Logger::log( 'warning', 'Beds24 webhook received but feature_booking_ingestion is disabled in settings.' );
			return new WP_REST_Response(
				array(
					'success' => false,
					'message' => 'Bidirectional booking synchronization is currently disabled.',
				),
				200
			);
		}

		$payload = $request->get_json_params();
		if ( empty( $payload ) ) {
			$raw_body = $request->get_body();
			$decoded  = json_decode( $raw_body, true );
			if ( is_array( $decoded ) ) {
				$payload = $decoded;
			}
		}

		if ( empty( $payload ) ) {
			// Fallback to URL-encoded parameters (Version 1 fallback or query parameters).
			$params = $request->get_params();
			unset( $params['secret'], $params['token'] );
			$payload = $params;
		}

		Homey_Sync_Logger::log(
			'info',
			sprintf( 'Inbound Beds24 webhook received: %s', wp_json_encode( $payload ) )
		);

		if ( empty( $payload ) || ! is_array( $payload ) ) {
			return new WP_REST_Response(
				array(
					'success' => false,
					'message' => 'Empty webhook payload received.',
				),
				400
			);
		}

		$bookings  = self::extract_webhook_bookings( $payload );
		$processed = 0;
		$results   = array();

		foreach ( $bookings as $booking_data ) {
			$result    = $this->process_single_inbound_booking( $booking_data );
			$results[] = $result;
			if ( ! empty( $result['success'] ) ) {
				$processed++;
			}
		}

		return new WP_REST_Response(
			array(
				'success'   => true,
				'processed' => $processed,
				'details'   => $results,
			),
			200
		);
	}

	/**
	 * Normalize any Beds24 webhook or GET /bookings JSON structure into a flat list of booking records.
	 *
	 * Handles:
	 * - Official Beds24 Webhook v2 envelope: `{ timeStamp, booking: { ... }, invoiceItems: [...], infoItems: [...] }`
	 * - Batch array of envelopes: `[ { booking: { ... } }, ... ]`
	 * - Flat booking object: `{ id, roomId, arrival, departure, ... }`
	 * - Array of flat booking objects: `[ { id, roomId, ... }, ... ]`
	 *
	 * @param array<string|int, mixed> $payload Decoded webhook JSON payload.
	 * @return array<int, array<string, mixed>> Normalized booking items.
	 */
	public static function extract_webhook_bookings( array $payload ): array {
		$items = ( isset( $payload[0] ) && is_array( $payload[0] ) ) ? $payload : array( $payload );
		$out   = array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			// Official Beds24 Webhook v2 envelope wraps booking details under the `booking` key.
			if ( isset( $item['booking'] ) && is_array( $item['booking'] ) ) {
				$booking = $item['booking'];

				if ( ! isset( $booking['invoiceItems'] ) && isset( $item['invoiceItems'] ) && is_array( $item['invoiceItems'] ) ) {
					$booking['invoiceItems'] = $item['invoiceItems'];
				}
				if ( ! isset( $booking['infoItems'] ) && isset( $item['infoItems'] ) && is_array( $item['infoItems'] ) ) {
					$booking['infoItems'] = $item['infoItems'];
				}
				if ( ! isset( $booking['messages'] ) && isset( $item['messages'] ) && is_array( $item['messages'] ) ) {
					$booking['messages'] = $item['messages'];
				}
				if ( ! isset( $booking['_webhookTimeStamp'] ) && isset( $item['timeStamp'] ) ) {
					$booking['_webhookTimeStamp'] = (string) $item['timeStamp'];
				}

				$out[] = $booking;
			} else {
				$out[] = $item;
			}
		}

		return $out;
	}

	/**
	 * Process a single inbound booking item received from Beds24 (webhook or pull sync).
	 *
	 * Handles status mapping, double webhook ('new' -> 'confirmed') idempotency,
	 * date boundaries, date modifications, room transfers, forward-looking guardrails,
	 * and circular redundancy prevention.
	 *
	 * @param array<string, mixed> $data Normalized inbound booking data.
	 * @return array<string, mixed> Process result.
	 */
	public function process_single_inbound_booking( array $data ): array {
		$beds24_booking_id = (int) ( $data['id'] ?? $data['bookId'] ?? $data['bookid'] ?? 0 );
		$room_id           = trim( (string) ( $data['roomId'] ?? $data['roomid'] ?? '' ) );
		$property_id       = trim( (string) ( $data['propertyId'] ?? $data['propId'] ?? '' ) );
		$beds24_status     = strtolower( trim( (string) ( $data['status'] ?? 'new' ) ) );
		$api_reference     = trim( (string) ( $data['apiReference'] ?? '' ) );

		if ( $beds24_booking_id <= 0 && '' === $room_id ) {
			Homey_Sync_Logger::log( 'warning', 'Inbound booking omitted: Missing booking ID and roomId.' );
			return array(
				'success' => false,
				'error'   => 'Missing booking ID and room ID.',
			);
		}

		// Find mapped Homey listing.
		$listing_id = $this->find_listing_id_by_room_id( $room_id );
		if ( ! $listing_id ) {
			Homey_Sync_Logger::log( 'warning', sprintf( 'Inbound booking #%1$d: No local Homey listing mapped to Beds24 Room ID %2$s.', $beds24_booking_id, $room_id ) );
			return array(
				'success' => false,
				'error'   => "No listing mapped to Room ID {$room_id}.",
			);
		}

		// Locate existing local reservation by Beds24 ID, or recover linkage via `apiReference` (`HOMEY-{id}`),
		// `infoItems` (`HOMEY_RES_ID`), or `notes` (`Homey Reservation #{id}`) since Beds24 treats `apiReference` as read-only on direct API pushes.
		$existing_reservation_id = $this->find_reservation_by_beds24_id( $beds24_booking_id );
		if ( ! $existing_reservation_id ) {
			$candidate_id = 0;
			if ( preg_match( '/^HOMEY-(\d+)$/i', $api_reference, $ref_match ) ) {
				$candidate_id = (int) $ref_match[1];
			}
			if ( $candidate_id <= 0 && ! empty( $data['infoItems'] ) && is_array( $data['infoItems'] ) ) {
				foreach ( $data['infoItems'] as $info_item ) {
					if ( is_array( $info_item ) && 'HOMEY_RES_ID' === strtoupper( trim( (string) ( $info_item['code'] ?? '' ) ) ) ) {
						$candidate_id = (int) trim( (string) ( $info_item['text'] ?? '' ) );
						if ( $candidate_id > 0 ) {
							break;
						}
					}
				}
			}
			if ( $candidate_id <= 0 && ! empty( $data['notes'] ) && preg_match( '/Homey Reservation #(\d+)/i', (string) $data['notes'], $note_match ) ) {
				$candidate_id = (int) $note_match[1];
			}
			$candidate_post = $candidate_id > 0 ? get_post( $candidate_id ) : null;
			if ( $candidate_post && 'homey_reservation' === $candidate_post->post_type ) {
				$existing_reservation_id = $candidate_id;
				if ( $beds24_booking_id > 0 ) {
					update_post_meta( $existing_reservation_id, '_beds24_booking_id', $beds24_booking_id );
				}
			}
		}

		// ---------------------------------------------------------------------
		// DATE PARSING & OFF-BY-ONE BOUNDARY NORMALIZATION
		// ---------------------------------------------------------------------
		// Beds24 API v2 uses `arrival` (check-in) and `departure` (check-out, exclusive of nights).
		// Fall back cleanly to v1 `firstNight` / `lastNight` (+1 day) if present.
		$arrival_raw    = trim( (string) ( $data['arrival'] ?? $data['firstNight'] ?? '' ) );
		$departure_raw  = trim( (string) ( $data['departure'] ?? '' ) );
		$last_night_raw = trim( (string) ( $data['lastNight'] ?? '' ) );

		$check_in_date = self::normalize_iso_date( $arrival_raw );
		if ( '' === $check_in_date ) {
			Homey_Sync_Logger::log( 'error', sprintf( 'Inbound booking #%d missing valid arrival/firstNight date.', $beds24_booking_id ) );
			return array(
				'success' => false,
				'error'   => 'Missing arrival date.',
			);
		}

		$beds24_departure = self::normalize_iso_date( $departure_raw );
		if ( '' === $beds24_departure && '' !== $last_night_raw ) {
			$last_night_norm = self::normalize_iso_date( $last_night_raw );
			if ( '' !== $last_night_norm ) {
				$dt_last          = new DateTimeImmutable( $last_night_norm . ' 00:00:00', new DateTimeZone( 'UTC' ) );
				$beds24_departure = $dt_last->modify( '+1 day' )->format( 'Y-m-d' );
			}
		}
		if ( '' === $beds24_departure || $beds24_departure <= $check_in_date ) {
			$dt_in            = new DateTimeImmutable( $check_in_date . ' 00:00:00', new DateTimeZone( 'UTC' ) );
			$beds24_departure = $dt_in->modify( '+1 day' )->format( 'Y-m-d' );
		}

		$booking_type   = (string) get_post_meta( $listing_id, 'homey_booking_type', true );
		$check_out_date = $beds24_departure;
		if ( 'per_day_date' === $booking_type ) {
			// Homey's `per_day_date` treats checkout as inclusive; convert Beds24 exclusive departure to inclusive last day.
			$dt_dep         = new DateTimeImmutable( $beds24_departure . ' 00:00:00', new DateTimeZone( 'UTC' ) );
			$inclusive_end  = $dt_dep->modify( '-1 day' )->format( 'Y-m-d' );
			$check_out_date = $inclusive_end >= $check_in_date ? $inclusive_end : $check_in_date;
		}

		$nights_count = self::calculate_nights( $check_in_date, $beds24_departure );

		// ---------------------------------------------------------------------
		// STATUS MAPPING (computed prior to circular-echo check so genuine Beds24
		// cancellations or modifications made shortly after a local push are NEVER ignored)
		// ---------------------------------------------------------------------
		// Beds24 statuses: 'new', 'confirmed', 'request', 'black', 'cancelled', 'inquiry'
		// - 'new' and 'confirmed' both represent active booked stays ('confirmed' often follows 'new' once viewed).
		// - 'request' and 'black' (owner blackout) also block calendar availability in Beds24.
		// - 'inquiry' does NOT block room availability in Beds24.
		// - 'cancelled' releases calendar availability.
		$is_cancelled = 'cancelled' === $beds24_status || 'canceled' === $beds24_status;
		$is_inquiry   = 'inquiry' === $beds24_status || 'enquiry' === $beds24_status;
		$is_blackout  = 'black' === $beds24_status;
		$homey_status = $is_cancelled ? 'cancelled' : 'booked';

		// ---------------------------------------------------------------------
		// SMART STATE-AWARE CIRCULAR REDUNDANCY CHECK
		// ---------------------------------------------------------------------
		if ( $existing_reservation_id ) {
			$origin      = (string) get_post_meta( $existing_reservation_id, '_channel_sync_origin', true );
			$last_pushed = (int) get_post_meta( $existing_reservation_id, '_channel_sync_last_pushed', true );

			if ( 'homey' === $origin && $last_pushed > 0 && ( time() - $last_pushed ) < self::CIRCULAR_ECHO_WINDOW_SECONDS ) {
				$local_status     = strtolower( trim( (string) get_post_meta( $existing_reservation_id, 'reservation_status', true ) ) );
				$local_listing_id = (int) get_post_meta( $existing_reservation_id, 'reservation_listing_id', true );
				$local_check_in   = self::normalize_iso_date( (string) get_post_meta( $existing_reservation_id, 'reservation_checkin_date', true ) );
				$local_check_out  = self::normalize_iso_date( (string) get_post_meta( $existing_reservation_id, 'reservation_checkout_date', true ) );

				$status_matches = (
					( $is_cancelled && ( 'cancelled' === $local_status || 'declined' === $local_status ) )
					|| ( ! $is_cancelled && ! $is_inquiry && ( 'booked' === $local_status || 'under_review' === $local_status || '' === $local_status ) )
				);
				$listing_matches = ( 0 === $local_listing_id || $local_listing_id === $listing_id );
				$dates_match     = ( '' === $local_check_in || $local_check_in === $check_in_date )
					&& ( '' === $local_check_out || $local_check_out === $check_out_date );

				if ( $status_matches && $listing_matches && $dates_match ) {
					Homey_Sync_Logger::log(
						'info',
						sprintf( 'Disregarding circular webhook echo for local Reservation #%1$d (Beds24 ID #%2$d).', $existing_reservation_id, $beds24_booking_id )
					);
					return array(
						'success'        => true,
						'reservation_id' => $existing_reservation_id,
						'action'         => 'ignored_echo',
						'notice'         => 'Circular webhook echo disregarded.',
					);
				}

				Homey_Sync_Logger::log(
					'info',
					sprintf( 'Processing legitimate Beds24 state change (%1$s -> %2$s) for local Reservation #%3$d within echo window.', $local_status, $beds24_status, $existing_reservation_id )
				);
			}
		}

		// Guest details (Beds24 API v2 uses firstName, lastName, email, phone, mobile; keep legacy fallbacks).
		$first_name = trim( (string) ( $data['firstName'] ?? $data['guestFirstName'] ?? '' ) );
		$last_name  = trim( (string) ( $data['lastName'] ?? $data['guestLastName'] ?? '' ) );
		if ( '' === $first_name && '' === $last_name ) {
			$first_name = $is_blackout ? 'Beds24' : 'Beds24';
			$last_name  = $is_blackout ? 'Blackout' : 'Guest';
		}
		$email      = sanitize_email( (string) ( $data['email'] ?? $data['guestEmail'] ?? '' ) );
		$mobile     = trim( (string) ( $data['mobile'] ?? '' ) );
		$phone      = trim( (string) ( $data['phone'] ?? $data['guestPhone'] ?? $mobile ) );
		$num_adult  = max( 1, (int) ( $data['numAdult'] ?? 1 ) );
		$num_child  = max( 0, (int) ( $data['numChild'] ?? 0 ) );
		$guests_num = $num_adult + $num_child;

		$price     = round( (float) ( $data['price'] ?? 0.0 ), 2 );
		$tax       = round( (float) ( $data['tax'] ?? 0.0 ), 2 );
		$deposit   = round( (float) ( $data['deposit'] ?? 0.0 ), 2 );
		$channel   = trim( (string) ( $data['channel'] ?? '' ) );
		$referer   = trim( (string) ( $data['referer'] ?? $data['refererEditable'] ?? $data['apiSource'] ?? $channel ) );
		$paid_sum  = self::sum_inbound_payments( $data['invoiceItems'] ?? array() );
		$upfront   = $paid_sum > 0 ? $paid_sum : $price;
		$balance   = max( 0.0, round( $price - $upfront, 2 ) );
		$per_night = $nights_count > 0 ? round( $price / $nights_count, 2 ) : $price;

		$booking_time_raw = trim( (string) ( $data['bookingTime'] ?? $data['_webhookTimeStamp'] ?? '' ) );
		$parsed_book_time = self::parse_beds24_utc_datetime( $booking_time_raw );

		$guest_meta = array(
			'first_name' => $first_name,
			'last_name'  => $last_name,
			'email'      => $email,
			'phone'      => '' !== $mobile ? $mobile : $phone,
			'channel'    => $channel,
			'referer'    => $referer,
		);

		$res_listing_type = ( '' === $booking_type || 'per_day' === $booking_type ) ? 'per_night' : $booking_type;

		$reservation_meta = array(
			'reservation_listing_type'      => $res_listing_type,
			'price_per_night'               => $per_night,
			'nights_total_price'            => $price,
			'no_of_days'                    => $nights_count,
			'check_in_date'                 => $check_in_date,
			'check_out_date'                => $check_out_date,
			'guests'                        => $guests_num,
			'adult_guest'                   => $num_adult,
			'child_guest'                   => $num_child,
			'listing_id'                    => $listing_id,
			'upfront'                       => $upfront,
			'balance'                       => $balance,
			'total'                         => $price,
			'cleaning_fee'                  => 0.0,
			'city_fee'                      => 0.0,
			'services_fee'                  => 0.0,
			'taxes'                         => $tax,
			'taxes_percent'                 => 0.0,
			'security_deposit'              => $deposit,
			'additional_guests'             => 0,
			'additional_guests_price'       => 0.0,
			'additional_guests_total_price' => 0.0,
			'beds24_booking_id'             => $beds24_booking_id,
			'beds24_channel'                => $channel,
			'beds24_referer'                => $referer,
		);

		// Guard ALL inbound writes so no outbound push hooks ever fire recursively.
		$previous_inbound_state         = self::$inbound_sync_in_progress;
		self::$inbound_sync_in_progress = true;

		try {
			if ( $existing_reservation_id ) {
				// -------------------------------------------------------------
				// EXISTING RESERVATION UPDATE (Includes 'new' -> 'confirmed' double webhook,
				// date modifications, room transfers, and cancellations).
				// -------------------------------------------------------------
				$old_listing_id = (int) get_post_meta( $existing_reservation_id, 'reservation_listing_id', true );
				$origin         = (string) get_post_meta( $existing_reservation_id, '_channel_sync_origin', true );

				// Preserve original origin if it was created on Homey; otherwise mark as beds24.
				if ( '' === $origin ) {
					update_post_meta( $existing_reservation_id, '_channel_sync_origin', 'beds24' );
				}

				update_post_meta( $existing_reservation_id, '_beds24_booking_id', $beds24_booking_id );
				update_post_meta( $existing_reservation_id, '_beds24_status', $beds24_status );
				update_post_meta( $existing_reservation_id, '_beds24_channel', $channel );
				update_post_meta( $existing_reservation_id, '_beds24_referer', $referer );
				if ( '' !== $property_id ) {
					update_post_meta( $existing_reservation_id, '_beds24_property_id', $property_id );
				}
				if ( '' !== $room_id ) {
					update_post_meta( $existing_reservation_id, '_beds24_room_id', $room_id );
				}

				if ( $is_inquiry ) {
					// Inquiries do not block availability; release any previously blocked dates.
					if ( $old_listing_id > 0 ) {
						$this->release_listing_dates( $old_listing_id, $existing_reservation_id );
					}
					$this->release_listing_dates( $listing_id, $existing_reservation_id );
					update_post_meta( $existing_reservation_id, 'reservation_status', 'cancelled' );

					Homey_Sync_Logger::log(
						'info',
						sprintf( 'Beds24 booking #%1$d moved to inquiry status. Released dates for Reservation #%2$d.', $beds24_booking_id, $existing_reservation_id )
					);

					return array(
						'success'        => true,
						'reservation_id' => $existing_reservation_id,
						'action'         => 'updated_inquiry',
					);
				}

				// Update reservation dates, listing, guests, and financials cleanly.
				update_post_meta( $existing_reservation_id, 'reservation_listing_id', $listing_id );
				update_post_meta( $existing_reservation_id, 'reservation_checkin_date', $check_in_date );
				update_post_meta( $existing_reservation_id, 'reservation_checkout_date', $check_out_date );
				update_post_meta( $existing_reservation_id, 'reservation_guests', $guests_num );
				update_post_meta( $existing_reservation_id, 'reservation_adult_guest', $num_adult );
				update_post_meta( $existing_reservation_id, 'reservation_child_guest', $num_child );
				update_post_meta( $existing_reservation_id, 'reservation_status', $homey_status );

				// Only overwrite local financial breakdown for Beds24-originated bookings; keep Homey's rich meta for Homey-originated ones.
				if ( 'homey' !== $origin ) {
					update_post_meta( $existing_reservation_id, 'reservation_total', $price );
					update_post_meta( $existing_reservation_id, 'reservation_upfront', $upfront );
					update_post_meta( $existing_reservation_id, 'reservation_balance', $balance );
					update_post_meta( $existing_reservation_id, 'reservation_meta', $reservation_meta );
					update_post_meta( $existing_reservation_id, '_channel_sync_guest_meta', $guest_meta );

					// Backfill real Beds24 bookingTime onto post_date/post_date_gmt so dashboard displays true booking time in local timezone.
					if ( null !== $parsed_book_time ) {
						$prev_bt = (string) get_post_meta( $existing_reservation_id, '_beds24_booking_time_utc', true );
						if ( $prev_bt !== $parsed_book_time['iso_utc'] ) {
							wp_update_post(
								array(
									'ID'            => $existing_reservation_id,
									'post_date'     => $parsed_book_time['local_mysql'],
									'post_date_gmt' => $parsed_book_time['gmt_mysql'],
									'edit_date'     => true,
								)
							);
							update_post_meta( $existing_reservation_id, '_beds24_booking_time_utc', $parsed_book_time['iso_utc'] );
						}
					}
				} else {
					// Sync updated dates into existing Homey reservation_meta while keeping fees/discounts intact.
					$existing_meta = get_post_meta( $existing_reservation_id, 'reservation_meta', true );
					if ( is_array( $existing_meta ) ) {
						$existing_meta['check_in_date']  = $check_in_date;
						$existing_meta['check_out_date'] = $check_out_date;
						$existing_meta['no_of_days']     = $nights_count;
						$existing_meta['listing_id']     = $listing_id;
						update_post_meta( $existing_reservation_id, 'reservation_meta', $existing_meta );
					}
				}

				if ( $is_blackout ) {
					update_post_meta( $existing_reservation_id, '_rr_review_do_not_invite', 'yes' );
				}

				// Always release this reservation's prior dates first (handles date changes & room transfers safely
				// without touching any other reservation or historical iCal calendar dates).
				if ( $old_listing_id > 0 && $old_listing_id !== $listing_id ) {
					$this->release_listing_dates( $old_listing_id, $existing_reservation_id );
				}
				$this->release_listing_dates( $listing_id, $existing_reservation_id );

				if ( $is_cancelled ) {
					Homey_Sync_Logger::log(
						'info',
						sprintf( 'Beds24 booking #%1$d cancelled. Released calendar dates for Listing #%2$d (Reservation #%3$d).', $beds24_booking_id, $listing_id, $existing_reservation_id )
					);
				} else {
					$this->block_listing_dates( $listing_id, $existing_reservation_id, $check_in_date, $beds24_departure );
					Homey_Sync_Logger::log(
						'info',
						sprintf( 'Beds24 booking #%1$d updated (Status: %2$s, %3$s to %4$s). Calendar dates synchronized for Listing #%5$d.', $beds24_booking_id, $beds24_status, $check_in_date, $beds24_departure, $listing_id )
					);
				}

				return array(
					'success'        => true,
					'reservation_id' => $existing_reservation_id,
					'action'         => 'updated',
				);
			}

			// -----------------------------------------------------------------
			// NEW RESERVATION CREATION (Forward-looking only)
			// -----------------------------------------------------------------
			if ( $is_cancelled ) {
				Homey_Sync_Logger::log( 'info', sprintf( 'Inbound booking #%d is cancelled and does not exist locally. Skipping.', $beds24_booking_id ) );
				return array(
					'success' => true,
					'action'  => 'skipped_cancelled',
				);
			}

			if ( $is_inquiry ) {
				Homey_Sync_Logger::log( 'info', sprintf( 'Inbound booking #%d is an inquiry (non-blocking). Skipping.', $beds24_booking_id ) );
				return array(
					'success' => true,
					'action'  => 'skipped_inquiry',
				);
			}

			// Forward-looking rule: do not create local reservation records for purely historical past stays.
			$today_utc = gmdate( 'Y-m-d' );
			if ( $beds24_departure < $today_utc ) {
				Homey_Sync_Logger::log( 'info', sprintf( 'Inbound booking #%1$d departed in the past (%2$s). Skipping per forward-looking sync policy.', $beds24_booking_id, $beds24_departure ) );
				return array(
					'success' => true,
					'action'  => 'skipped_historical',
				);
			}

			$listing_post = get_post( $listing_id );
			$owner_id     = $listing_post ? (int) $listing_post->post_author : 1;
			$source_label = '' !== $referer ? $referer : 'Beds24';

			$reservation_post = array(
				'post_title'  => trim( sprintf( '%1$s Booking #%2$d - %3$s %4$s', $source_label, $beds24_booking_id, $first_name, $last_name ) ),
				'post_status' => 'publish',
				'post_type'   => 'homey_reservation',
				// Keep post_author = 0 so external OTA bookings are never misattributed to the host user in rr-live-chat or rr-review-invites.
				'post_author' => 0,
			);

			if ( null !== $parsed_book_time ) {
				$reservation_post['post_date']     = $parsed_book_time['local_mysql'];
				$reservation_post['post_date_gmt'] = $parsed_book_time['gmt_mysql'];
			}

			$reservation_id = wp_insert_post( $reservation_post, true );
			if ( is_wp_error( $reservation_id ) || empty( $reservation_id ) ) {
				$err_msg = is_wp_error( $reservation_id ) ? $reservation_id->get_error_message() : 'Could not create reservation post.';
				Homey_Sync_Logger::log( 'error', sprintf( 'Failed to create local reservation for Beds24 booking #%1$d: %2$s', $beds24_booking_id, $err_msg ) );
				return array(
					'success' => false,
					'error'   => $err_msg,
				);
			}

			$reservation_id = (int) $reservation_id;

			// Persist complete Homey + Channel Sync metadata (compatible with Homey dashboard, beds24-redirect, rr-review-invites, rr-agentic-commerce).
			update_post_meta( $reservation_id, '_channel_sync_origin', 'beds24' );
			update_post_meta( $reservation_id, '_beds24_booking_id', $beds24_booking_id );
			update_post_meta( $reservation_id, '_beds24_status', $beds24_status );
			update_post_meta( $reservation_id, '_beds24_channel', $channel );
			update_post_meta( $reservation_id, '_beds24_referer', $referer );
			if ( '' !== $property_id ) {
				update_post_meta( $reservation_id, '_beds24_property_id', $property_id );
			}
			if ( '' !== $room_id ) {
				update_post_meta( $reservation_id, '_beds24_room_id', $room_id );
			}

			update_post_meta( $reservation_id, 'reservation_listing_id', $listing_id );
			update_post_meta( $reservation_id, 'listing_owner', $owner_id );
			update_post_meta( $reservation_id, 'listing_renter', 0 );
			update_post_meta( $reservation_id, 'reservation_checkin_date', $check_in_date );
			update_post_meta( $reservation_id, 'reservation_checkout_date', $check_out_date );
			update_post_meta( $reservation_id, 'reservation_guests', $guests_num );
			update_post_meta( $reservation_id, 'reservation_adult_guest', $num_adult );
			update_post_meta( $reservation_id, 'reservation_child_guest', $num_child );
			update_post_meta( $reservation_id, 'reservation_status', 'booked' );
			update_post_meta( $reservation_id, 'reservation_total', $price );
			update_post_meta( $reservation_id, 'reservation_upfront', $upfront );
			update_post_meta( $reservation_id, 'reservation_balance', $balance );
			update_post_meta( $reservation_id, 'reservation_meta', $reservation_meta );
			update_post_meta( $reservation_id, 'is_hourly', 'no' );
			update_post_meta( $reservation_id, '_channel_sync_guest_meta', $guest_meta );
			if ( null !== $parsed_book_time ) {
				update_post_meta( $reservation_id, '_beds24_booking_time_utc', $parsed_book_time['iso_utc'] );
			}

			if ( $is_blackout ) {
				update_post_meta( $reservation_id, '_rr_review_do_not_invite', 'yes' );
			}

			// Block calendar dates on listing using UTC midnight timestamps matching Homey.
			$this->block_listing_dates( $listing_id, $reservation_id, $check_in_date, $beds24_departure );

			Homey_Sync_Logger::log(
				'info',
				sprintf( 'Created Homey Reservation #%1$d from Beds24 Booking #%2$d (%3$s to %4$s) for Listing #%5$d.', $reservation_id, $beds24_booking_id, $check_in_date, $beds24_departure, $listing_id )
			);

			return array(
				'success'        => true,
				'reservation_id' => $reservation_id,
				'action'         => 'created',
			);
		} finally {
			self::$inbound_sync_in_progress = $previous_inbound_state;
		}
	}

	/**
	 * Block calendar dates on the local listing for [check_in, departure) in UTC midnight timestamps.
	 *
	 * Ensures forward-looking preservation without wiping existing historical bookings or iCal entries.
	 *
	 * @param int    $listing_id     Homey listing ID.
	 * @param int    $reservation_id Reservation ID.
	 * @param string $check_in_date  Check-in YYYY-MM-DD (inclusive).
	 * @param string $departure_date Departure YYYY-MM-DD (exclusive of leaving day).
	 */
	public function block_listing_dates( int $listing_id, int $reservation_id, string $check_in_date, string $departure_date ): void {
		$dates_array = get_post_meta( $listing_id, 'reservation_dates', true );
		if ( ! is_array( $dates_array ) ) {
			$dates_array = array();
		}

		try {
			$utc       = new DateTimeZone( 'UTC' );
			$check_in  = new DateTime( $check_in_date . ' 00:00:00', $utc );
			$departure = new DateTime( $departure_date . ' 00:00:00', $utc );

			// Loop from arrival up to departure (exclusive of leaving day so same-day turnover remains bookable).
			while ( $check_in < $departure ) {
				$timestamp                 = $check_in->getTimestamp();
				$dates_array[ $timestamp ] = $reservation_id;
				$check_in->modify( '+1 day' );
			}

			update_post_meta( $listing_id, 'reservation_dates', $dates_array );
		} catch ( Exception $e ) {
			Homey_Sync_Logger::log( 'error', sprintf( 'Date error blocking dates for Listing #%1$d: %2$s', $listing_id, $e->getMessage() ) );
		}
	}

	/**
	 * Release calendar dates owned by a specific reservation on a listing.
	 *
	 * Strictly preserves all other bookings and historical iCal entries on the calendar.
	 *
	 * @param int    $listing_id     Homey listing ID.
	 * @param int    $reservation_id Reservation ID whose dates should be released.
	 * @param string $check_in_date  Optional unused legacy parameter for signature backwards compatibility.
	 * @param string $check_out_date Optional unused legacy parameter for signature backwards compatibility.
	 */
	public function release_listing_dates( int $listing_id, int $reservation_id, string $check_in_date = '', string $check_out_date = '' ): void {
		foreach ( array( 'reservation_dates', 'reservation_pending_dates' ) as $meta_key ) {
			$dates_array = get_post_meta( $listing_id, $meta_key, true );
			if ( ! is_array( $dates_array ) || empty( $dates_array ) ) {
				continue;
			}

			$changed = false;
			foreach ( $dates_array as $timestamp => $res_id ) {
				if ( is_numeric( $res_id ) && (int) $res_id === $reservation_id ) {
					unset( $dates_array[ $timestamp ] );
					$changed = true;
				}
			}

			if ( $changed ) {
				update_post_meta( $listing_id, $meta_key, $dates_array );
			}
		}
	}

	/**
	 * Find the local listing ID mapped to a Beds24 Room ID.
	 *
	 * @param string $room_id Beds24 room ID.
	 * @return int Listing ID or 0 if not found.
	 */
	public function find_listing_id_by_room_id( string $room_id ): int {
		if ( '' === $room_id ) {
			return 0;
		}

		$query = new WP_Query(
			array(
				'post_type'      => 'listing',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'     => '_homey_sync_cm_room_id',
						'value'   => $room_id,
						'compare' => '=',
					),
				),
			)
		);

		return ! empty( $query->posts[0] ) ? (int) $query->posts[0] : 0;
	}

	/**
	 * Find a local reservation ID by its Beds24 booking ID.
	 *
	 * @param int $beds24_id Beds24 booking ID.
	 * @return int Reservation ID or 0 if not found.
	 */
	public function find_reservation_by_beds24_id( int $beds24_id ): int {
		if ( $beds24_id <= 0 ) {
			return 0;
		}

		$query = new WP_Query(
			array(
				'post_type'      => 'homey_reservation',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'     => '_beds24_booking_id',
						'value'   => (string) $beds24_id,
						'compare' => '=',
					),
				),
			)
		);

		return ! empty( $query->posts[0] ) ? (int) $query->posts[0] : 0;
	}

	/**
	 * Queue a reservation for coalesced outbound push at PHP shutdown.
	 *
	 * Coalescing ensures all post meta writes (totals, discounts, Stripe IDs, reservation_meta)
	 * finish before building the Beds24 API v2 payload, and prevents duplicate API calls per request.
	 *
	 * @param int $reservation_id Homey reservation post ID.
	 */
	public function queue_reservation_push( int $reservation_id ): void {
		if ( $reservation_id <= 0 || self::$inbound_sync_in_progress || ! empty( self::$push_lock[ $reservation_id ] ) ) {
			return;
		}

		self::$queued_pushes[ $reservation_id ] = true;

		if ( ! self::$shutdown_registered ) {
			self::$shutdown_registered = true;
			add_action( 'shutdown', array( $this, 'flush_push_queue' ), 20 );
		}
	}

	/**
	 * Flush all queued reservation pushes once at request shutdown.
	 */
	public function flush_push_queue(): void {
		if ( empty( self::$queued_pushes ) ) {
			return;
		}

		$ids                 = array_keys( self::$queued_pushes );
		self::$queued_pushes = array();

		foreach ( $ids as $reservation_id ) {
			$this->maybe_push_reservation_to_channel( (int) $reservation_id );
		}
	}

	/**
	 * Triggered on save_post_homey_reservation.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 * @param bool    $update  Whether this is an existing post update.
	 */
	public function on_reservation_saved( int $post_id, WP_Post $post, bool $update ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}

		$this->queue_reservation_push( $post_id );
	}

	/**
	 * Triggered when reservation post meta is added or updated.
	 *
	 * @param int    $meta_id     Meta ID.
	 * @param int    $object_id   Post ID.
	 * @param string $meta_key    Meta key.
	 * @param mixed  $_meta_value Meta value.
	 */
	public function on_reservation_meta_changed( int $meta_id, int $object_id, string $meta_key, mixed $_meta_value ): void {
		if ( ! in_array( $meta_key, self::WATCHED_META_KEYS, true ) ) {
			return;
		}

		$post = get_post( $object_id );
		if ( ! $post || 'homey_reservation' !== $post->post_type ) {
			return;
		}

		$this->queue_reservation_push( $object_id );
	}

	/**
	 * Triggered when a Homey invoice is saved/paid.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 * @param bool    $update  Whether this is an existing post update.
	 */
	public function on_invoice_saved( int $post_id, WP_Post $post, bool $update ): void {
		$reservation_id = (int) get_post_meta( $post_id, 'homey_invoice_item_id', true );
		if ( $reservation_id > 0 ) {
			$this->queue_reservation_push( $reservation_id );
		}
	}

	/**
	 * Triggered when a previously pushed Homey reservation is trashed.
	 *
	 * @param int $post_id Post ID being trashed.
	 */
	public function on_reservation_trashed( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post || 'homey_reservation' !== $post->post_type ) {
			return;
		}

		$existing_beds24_id = (int) get_post_meta( $post_id, '_beds24_booking_id', true );
		if ( $existing_beds24_id > 0 ) {
			$this->queue_reservation_push( $post_id );
		}
	}

	/**
	 * Triggered by Reservation Resources / Homey Child lifecycle actions
	 * (`rr_reservation_created`, `rr_reservation_confirmed`, `rr_reservation_declined`).
	 *
	 * @param int   $reservation_id Reservation post ID.
	 * @param mixed $context        Optional event context array or reason string.
	 */
	public function on_lifecycle_reservation_event( int $reservation_id, mixed $context = array() ): void {
		$this->queue_reservation_push( $reservation_id );
	}

	/**
	 * Triggered by `rr-agentic-commerce` when an AI agent (Google UCP / ChatGPT ACP / Stripe MPP) creates a booking.
	 *
	 * @param int   $reservation_id Reservation post ID.
	 * @param array $session        Agentic checkout session.
	 * @param array $stripe_result  Stripe settlement result.
	 */
	public function on_agentic_reservation_created( int $reservation_id, array $session = array(), array $stripe_result = array() ): void {
		$this->queue_reservation_push( $reservation_id );
	}

	/**
	 * Triggered by `homey_after_reservation_refund` (standard cancel, policy cancel, or stay-shortening modification).
	 *
	 * @param int   $reservation_id Reservation post ID.
	 * @param float $refund_amount  Refund amount in USD.
	 */
	public function on_reservation_refunded( int $reservation_id, mixed $refund_amount = 0.0 ): void {
		$amount = round( (float) $refund_amount, 2 );
		if ( $reservation_id > 0 && $amount > 0 ) {
			$current_refunded = round( (float) get_post_meta( $reservation_id, '_channel_sync_refunded_total', true ), 2 );
			$new_total        = round( $current_refunded + $amount, 2 );

			// Cap against total paid so double-hook invocations cannot exceed reservation total.
			$res_total = round( (float) get_post_meta( $reservation_id, 'reservation_total', true ), 2 );
			if ( $res_total > 0 && $new_total > $res_total ) {
				$new_total = $res_total;
			}

			$prev_lock                            = self::$push_lock[ $reservation_id ] ?? false;
			self::$push_lock[ $reservation_id ] = true;
			update_post_meta( $reservation_id, '_channel_sync_refunded_total', $new_total );
			if ( ! $prev_lock ) {
				unset( self::$push_lock[ $reservation_id ] );
			}
		}

		$this->queue_reservation_push( $reservation_id );
	}

	/**
	 * Build a complete Beds24 API v2 `POST /bookings` payload for a local Homey reservation.
	 *
	 * Includes exact Beds24 v2 guest fields (`firstName`, `lastName`, `email`, `phone`, `mobile`, address, `lang`),
	 * dates (`arrival`, `departure`), occupancy (`numAdult`, `numChild`), attribution (`apiReference`, `refererEditable`, `voucher`),
	 * night-by-night daily rate breakdown (`rateDescription` + itemized `invoiceItems`), fees, taxes, discounts,
	 * captured payments, refunds, and structured `infoItems`.
	 *
	 * @param int  $reservation_id           Homey reservation ID.
	 * @param bool $force_reconcile_invoices When true, forces full charge/payment reconciliation against live Beds24 invoiceItem IDs.
	 * @return array<string, mixed>|null Payload bundle or null if ineligible.
	 */
	public function build_outbound_booking_payload( int $reservation_id, bool $force_reconcile_invoices = false ): ?array {
		$listing_id = (int) get_post_meta( $reservation_id, 'reservation_listing_id', true );
		if ( $listing_id <= 0 ) {
			return null;
		}

		$channel_room_id = trim( (string) get_post_meta( $listing_id, '_homey_sync_cm_room_id', true ) );
		if ( '' === $channel_room_id ) {
			return null;
		}

		$check_in_raw  = (string) get_post_meta( $reservation_id, 'reservation_checkin_date', true );
		$check_out_raw = (string) get_post_meta( $reservation_id, 'reservation_checkout_date', true );
		$check_in      = self::normalize_iso_date( $check_in_raw );
		$check_out     = self::normalize_iso_date( $check_out_raw );

		if ( '' === $check_in || '' === $check_out ) {
			return null;
		}

		$booking_type = (string) get_post_meta( $listing_id, 'homey_booking_type', true );
		$departure    = $check_out;
		if ( 'per_day_date' === $booking_type ) {
			// Homey per_day_date checkout is inclusive; Beds24 departure is exclusive leaving day.
			$dt_out    = new DateTimeImmutable( $check_out . ' 00:00:00', new DateTimeZone( 'UTC' ) );
			$departure = $dt_out->modify( '+1 day' )->format( 'Y-m-d' );
		}
		if ( $departure <= $check_in ) {
			$dt_in     = new DateTimeImmutable( $check_in . ' 00:00:00', new DateTimeZone( 'UTC' ) );
			$departure = $dt_in->modify( '+1 day' )->format( 'Y-m-d' );
		}

		$post               = get_post( $reservation_id );
		$reservation_status = strtolower( trim( (string) get_post_meta( $reservation_id, 'reservation_status', true ) ) );
		$is_trashed         = $post && 'trash' === $post->post_status;
		$existing_beds24_id = (int) get_post_meta( $reservation_id, '_beds24_booking_id', true );
		$options            = get_option( self::OPTIONS_KEY, array() );
		$push_pending       = ! empty( $options['push_pending_requests'] ) && '1' === (string) $options['push_pending_requests'];

		// Map Homey status -> Beds24 API v2 status enum (`confirmed`, `cancelled`, `request`).
		if ( $is_trashed || 'cancelled' === $reservation_status || 'declined' === $reservation_status ) {
			if ( $existing_beds24_id <= 0 ) {
				// Never create a brand new cancelled booking in Beds24 if it was never pushed.
				return null;
			}
			$beds24_status = 'cancelled';
		} elseif ( 'booked' === $reservation_status ) {
			$beds24_status = 'confirmed';
		} elseif ( 'under_review' === $reservation_status && ( $push_pending || $existing_beds24_id > 0 ) ) {
			$beds24_status = 'request';
		} else {
			// Unconfirmed (`under_review` with toggle off, `available`, draft, etc.) -> wait until confirmed.
			return null;
		}

		$res_meta = get_post_meta( $reservation_id, 'reservation_meta', true );
		if ( ! is_array( $res_meta ) ) {
			$res_meta = array();
		}

		// Resolve guest details (Agentic snapshot -> WordPress user -> stored guest meta).
		$guest = $this->resolve_guest_details( $reservation_id );

		// Occupancy counts.
		$total_guests = max( 1, (int) ( get_post_meta( $reservation_id, 'reservation_guests', true ) ?: ( $res_meta['guests'] ?? 1 ) ) );
		$adult_raw    = get_post_meta( $reservation_id, 'reservation_adult_guest', true );
		$child_raw    = get_post_meta( $reservation_id, 'reservation_child_guest', true );
		$num_child    = max( 0, (int) ( '' !== (string) $child_raw ? $child_raw : ( $res_meta['child_guest'] ?? 0 ) ) );
		$num_adult    = ( '' !== (string) $adult_raw && (int) $adult_raw > 0 )
			? (int) $adult_raw
			: ( ! empty( $res_meta['adult_guest'] ) ? (int) $res_meta['adult_guest'] : max( 1, $total_guests - $num_child ) );

		// Run financial calculations under USD lock if `rr-currency` is active.
		$compute_financials = function () use ( $reservation_id, $listing_id, $check_in, $departure, $booking_type, $res_meta, $reservation_status, $total_guests ): array {
			return $this->build_financial_breakdown( $reservation_id, $listing_id, $check_in, $departure, $booking_type, $res_meta, $reservation_status, $total_guests );
		};

		if ( function_exists( 'rr_currency_with_usd_lock' ) ) {
			$financials = rr_currency_with_usd_lock( $compute_financials );
		} else {
			$financials = $compute_financials();
		}

		// Channel attribution (`refererEditable` & `voucher`).
		$agentic_channel = trim( (string) get_post_meta( $reservation_id, '_rr_agentic_channel', true ) );
		$referer_label   = $this->resolve_referer_label( $agentic_channel );
		$discount_code   = trim( (string) ( get_post_meta( $reservation_id, 'discount_code', true ) ?: ( $res_meta['discount_code'] ?? '' ) ) );
		$policy_name     = trim( (string) ( get_post_meta( $reservation_id, '_booking_cancellation_policy_name', true ) ?: ( $res_meta['cancellation_policy_name'] ?? '' ) ) );
		$stripe_id       = trim( (string) ( get_post_meta( $reservation_id, 'reservation_stripe_charge_id', true ) ?: get_post_meta( $reservation_id, 'stripe_charge_id', true ) ) );
		$confirmation_id = trim( (string) get_post_meta( $reservation_id, 'reservation_confirmation_id', true ) );
		$guest_message   = trim( (string) ( $res_meta['renter_msg'] ?? '' ) );

		// Build informative internal notes for Beds24 staff.
		$notes_parts = array(
			sprintf( 'Homey Reservation #%d', $reservation_id ),
			sprintf( 'Listing: %s (#%d)', get_the_title( $listing_id ), $listing_id ),
			sprintf( 'Booking Type: %s', $res_meta['reservation_listing_type'] ?? ( '' !== $booking_type ? $booking_type : 'per_night' ) ),
		);
		if ( '' !== $policy_name ) {
			$notes_parts[] = 'Cancellation Policy: ' . $policy_name;
		}
		if ( '' !== $discount_code ) {
			$notes_parts[] = 'Promo Code: ' . $discount_code;
		}
		if ( '' !== $stripe_id ) {
			$notes_parts[] = 'Stripe Ref: ' . $stripe_id;
		}
		if ( '' !== $confirmation_id ) {
			$notes_parts[] = 'Confirmation ID: ' . $confirmation_id;
		}
		if ( $financials['refund_amount'] > 0 ) {
			$notes_parts[] = sprintf( 'Refunded: $%0.2f USD', $financials['refund_amount'] );
		}

		// Construct official Beds24 API v2 `newBooking` payload.
		$payload = array(
			'roomId'          => (int) $channel_room_id,
			'status'          => $beds24_status,
			'arrival'         => $check_in,
			'departure'       => $departure,
			'numAdult'        => $num_adult,
			'numChild'        => $num_child,
			'firstName'       => self::truncate_str( $guest['first_name'], 100 ),
			'lastName'        => self::truncate_str( $guest['last_name'], 100 ),
			'apiReference'    => self::truncate_str( 'HOMEY-' . $reservation_id, 100 ),
			'refererEditable' => self::truncate_str( $referer_label, 100 ),
			'price'           => $financials['total_price'],
			'rateDescription' => self::truncate_str( $financials['rate_description'], 1000 ),
			'notes'           => self::truncate_str( implode( ' | ', $notes_parts ), 2000 ),
		);

		if ( '' !== $guest['email'] && is_email( $guest['email'] ) ) {
			$payload['email'] = self::truncate_str( $guest['email'], 100 );
		}
		if ( '' !== $guest['phone'] ) {
			$payload['phone']  = self::truncate_str( $guest['phone'], 100 );
			$payload['mobile'] = self::truncate_str( $guest['phone'], 100 );
		}
		if ( '' !== $guest['address'] ) {
			$payload['address'] = self::truncate_str( $guest['address'], 250 );
		}
		if ( '' !== $guest['city'] ) {
			$payload['city'] = self::truncate_str( $guest['city'], 100 );
		}
		if ( '' !== $guest['state'] ) {
			$payload['state'] = self::truncate_str( $guest['state'], 100 );
		}
		if ( '' !== $guest['postcode'] ) {
			$payload['postcode'] = self::truncate_str( $guest['postcode'], 100 );
		}
		if ( '' !== $guest['country'] ) {
			$payload['country'] = self::truncate_str( $guest['country'], 100 );
		}
		if ( 2 === strlen( $guest['lang'] ) ) {
			$payload['lang'] = strtolower( $guest['lang'] );
		}
		if ( '' !== $discount_code ) {
			$payload['voucher'] = self::truncate_str( $discount_code, 100 );
		}
		if ( '' !== $guest_message ) {
			$payload['comments'] = self::truncate_str( $guest_message, 1000 );
		}
		if ( $financials['taxes'] > 0 ) {
			$payload['tax'] = $financials['taxes'];
		}
		if ( $financials['security_deposit'] > 0 ) {
			$payload['deposit'] = $financials['security_deposit'];
		}

		// Compute granular charge/payment hashes so updates NEVER duplicate invoice items in Beds24.
		// Beds24 API v2 `actions.deleteInvoice` does NOT delete unassigned invoiceItems; instead, Beds24 v2 deletes
		// specific items via `{"id": <itemId>}` entries inside `invoiceItems`.
		$charge_items  = $financials['charge_items'];
		$payment_items = $financials['payment_items'];
		$invoice_items = $financials['invoice_items'];
		$charges_hash  = hash( 'sha256', (string) wp_json_encode( $charge_items ) );
		$payments_hash = hash( 'sha256', (string) wp_json_encode( $payment_items ) );
		$invoice_hash  = hash( 'sha256', (string) wp_json_encode( $invoice_items ) );
		$full_hash     = hash( 'sha256', (string) wp_json_encode( array( 'booking' => $payload, 'invoiceItems' => $invoice_items ) ) );

		$actions = array(
			'allowWebhooks' => false, // Prevent Beds24 from echoing our own push back as an inbound webhook.
		);

		$charges_sent  = false;
		$payments_sent = false;

		if ( $existing_beds24_id > 0 ) {
			$payload['id']      = $existing_beds24_id;
			$prev_charges_hash  = (string) get_post_meta( $reservation_id, '_beds24_last_charges_hash', true );
			$prev_payments_hash = (string) get_post_meta( $reservation_id, '_beds24_last_payments_hash', true );
			$prev_invoice_hash  = (string) get_post_meta( $reservation_id, '_beds24_last_invoice_hash', true );

			$tracked_charge_ids  = get_post_meta( $reservation_id, '_beds24_charge_item_ids', true );
			$tracked_charge_ids  = is_array( $tracked_charge_ids ) ? array_values( array_filter( array_map( 'intval', $tracked_charge_ids ) ) ) : array();
			$tracked_payment_ids = get_post_meta( $reservation_id, '_beds24_payment_item_ids', true );
			$tracked_payment_ids = is_array( $tracked_payment_ids ) ? array_values( array_filter( array_map( 'intval', $tracked_payment_ids ) ) ) : array();

			$charges_changed  = $force_reconcile_invoices
				? ! empty( $charge_items )
				: ( '' === $prev_charges_hash
					? ( $invoice_hash !== $prev_invoice_hash && ! empty( $charge_items ) )
					: ( $charges_hash !== $prev_charges_hash ) );
			$payments_changed = $force_reconcile_invoices
				? ! empty( $payment_items )
				: ( '' === $prev_payments_hash
					? ! empty( $payment_items )
					: ( $payments_hash !== $prev_payments_hash ) );

			// Fetch live Beds24 invoiceItem IDs when forcing reconciliation OR when updating a booking
			// pushed before item-ID tracking existed so stale/duplicate items are cleanly deleted.
			if ( $force_reconcile_invoices || ( $charges_changed && empty( $tracked_charge_ids ) ) || ( $payments_changed && empty( $tracked_payment_ids ) && '' !== $prev_invoice_hash ) ) {
				$live_ids = $this->fetch_live_beds24_invoice_item_ids( $existing_beds24_id );
				if ( $charges_changed && ! empty( $live_ids['charges'] ) ) {
					$tracked_charge_ids = $live_ids['charges'];
				}
				if ( $payments_changed && ! empty( $live_ids['payments'] ) ) {
					$tracked_payment_ids = $live_ids['payments'];
				}
			}

			$update_invoice_items = array();

			if ( $charges_changed ) {
				foreach ( $tracked_charge_ids as $old_cid ) {
					$update_invoice_items[] = array( 'id' => $old_cid );
				}
				foreach ( $charge_items as $ci ) {
					$update_invoice_items[] = $ci;
				}
				$charges_sent = true;
			}

			if ( $payments_changed ) {
				foreach ( $tracked_payment_ids as $old_pid ) {
					$update_invoice_items[] = array( 'id' => $old_pid );
				}
				foreach ( $payment_items as $pi ) {
					$update_invoice_items[] = $pi;
				}
				$payments_sent = true;
			}

			if ( ! empty( $update_invoice_items ) ) {
				$payload['invoiceItems'] = $update_invoice_items;
			}
		} else {
			// Assign first free unit automatically on new bookings (important for multi-unit room types).
			$actions['assignBooking'] = true;

			if ( ! empty( $invoice_items ) ) {
				$payload['invoiceItems'] = $invoice_items;
				$charges_sent            = ! empty( $charge_items );
				$payments_sent           = ! empty( $payment_items );
			}

			// Structured infoItems added on creation (not resent on update so Beds24 doesn't append duplicates).
			$info_items = array(
				array(
					'code' => 'HOMEY_RES_ID',
					'text' => (string) $reservation_id,
				),
			);
			if ( '' !== $stripe_id ) {
				$info_items[] = array(
					'code' => 'STRIPE_REF',
					'text' => $stripe_id,
				);
			}
			if ( '' !== $policy_name ) {
				$info_items[] = array(
					'code' => 'CANCEL_POLICY',
					'text' => $policy_name,
				);
			}
			if ( '' !== $discount_code ) {
				$info_items[] = array(
					'code' => 'PROMO_CODE',
					'text' => $discount_code,
				);
			}
			$payload['infoItems'] = $info_items;
		}

		$payload['actions'] = $actions;

		/**
		 * Filter the final Beds24 API v2 outbound booking payload before transmission.
		 *
		 * @param array<string, mixed> $payload        Beds24 v2 booking object.
		 * @param int                  $reservation_id Homey reservation post ID.
		 * @param array<string, mixed> $financials     Computed financial breakdown.
		 */
		$payload = (array) apply_filters( 'homey_channel_sync_outbound_booking_payload', $payload, $reservation_id, $financials );

		return array(
			'payload'       => $payload,
			'invoice_hash'  => $invoice_hash,
			'charges_hash'  => $charges_hash,
			'payments_hash' => $payments_hash,
			'charges_sent'  => $charges_sent,
			'payments_sent' => $payments_sent,
			'payload_hash'  => $full_hash,
		);
	}

	/**
	 * Evaluate and push a local website reservation to Beds24 PMS.
	 *
	 * Enforces recursion guards, origin checks, mock-Stripe safety guardrails,
	 * idempotent payload hashing, and full error/success telemetry logging.
	 *
	 * @param int  $reservation_id Homey reservation ID.
	 * @param bool $force          When true, bypasses unchanged-payload deduplication.
	 * @return array<string, mixed> Execution summary.
	 */
	public function maybe_push_reservation_to_channel( int $reservation_id, bool $force = false ): array {
		if ( $reservation_id <= 0 ) {
			return array( 'success' => false, 'skipped' => true, 'reason' => 'invalid_id' );
		}

		if ( self::$inbound_sync_in_progress || ! empty( self::$push_lock[ $reservation_id ] ) ) {
			return array( 'success' => false, 'skipped' => true, 'reason' => 'locked' );
		}

		if ( ! self::is_active() ) {
			return array( 'success' => false, 'skipped' => true, 'reason' => 'feature_disabled' );
		}

		// Prevent pushing bookings that originated from Beds24.
		$origin = (string) get_post_meta( $reservation_id, '_channel_sync_origin', true );
		if ( 'beds24' === $origin ) {
			return array( 'success' => false, 'skipped' => true, 'reason' => 'beds24_origin' );
		}

		// Protect live Beds24 accounts from automated test reservations using `pi_mock_*` Stripe intents.
		$stripe_id      = trim( (string) ( get_post_meta( $reservation_id, 'reservation_stripe_charge_id', true ) ?: get_post_meta( $reservation_id, 'stripe_charge_id', true ) ) );
		$is_mock_stripe = '' !== $stripe_id && str_starts_with( $stripe_id, 'pi_mock_' );

		$should_push = apply_filters( 'homey_channel_sync_should_push_reservation', ! $is_mock_stripe, $reservation_id );
		if ( ! $should_push ) {
			Homey_Sync_Logger::log( 'debug', sprintf( 'Skipping outbound Beds24 push for mock/filtered Reservation #%d.', $reservation_id ) );
			return array( 'success' => false, 'skipped' => true, 'reason' => 'mock_or_filtered' );
		}

		$existing_beds24_id = (int) get_post_meta( $reservation_id, '_beds24_booking_id', true );
		$bundle             = $this->build_outbound_booking_payload( $reservation_id, $force && $existing_beds24_id > 0 );
		if ( null === $bundle ) {
			return array( 'success' => false, 'skipped' => true, 'reason' => 'ineligible_or_unmapped' );
		}

		$last_payload_hash  = (string) get_post_meta( $reservation_id, '_beds24_last_payload_hash', true );
		$last_sync_status   = (string) get_post_meta( $reservation_id, '_beds24_sync_status', true );

		// Deduplicate identical pushes so repeat hooks never waste Beds24 API credits.
		if ( ! $force && $existing_beds24_id > 0 && 'synced' === $last_sync_status && $last_payload_hash === $bundle['payload_hash'] ) {
			return array(
				'success'    => true,
				'skipped'    => true,
				'reason'     => 'unchanged',
				'booking_id' => $existing_beds24_id,
			);
		}

		self::$push_lock[ $reservation_id ] = true;

		try {
			$adapter = new Homey_Channel_Sync_Beds24_Adapter();
			$result  = $adapter->push_booking( $bundle['payload'] );

			// Even on partial sub-item failure, preserve a newly created Beds24 booking ID so retries update instead of duplicating.
			$returned_booking_id = (int) ( $result['booking_id'] ?? 0 );
			if ( $returned_booking_id > 0 ) {
				update_post_meta( $reservation_id, '_beds24_booking_id', $returned_booking_id );
			}

			if ( ! empty( $result['success'] ) ) {
				update_post_meta( $reservation_id, '_channel_sync_origin', 'homey' );
				update_post_meta( $reservation_id, '_channel_sync_last_pushed', time() );
				update_post_meta( $reservation_id, '_beds24_sync_status', 'synced' );
				update_post_meta( $reservation_id, '_beds24_last_payload_hash', $bundle['payload_hash'] );
				update_post_meta( $reservation_id, '_beds24_last_invoice_hash', $bundle['invoice_hash'] );
				update_post_meta( $reservation_id, '_beds24_last_charges_hash', $bundle['charges_hash'] );
				update_post_meta( $reservation_id, '_beds24_last_payments_hash', $bundle['payments_hash'] );
				delete_post_meta( $reservation_id, '_beds24_last_error' );

				// Persist returned Beds24 invoiceItem IDs by type so future updates cleanly delete/replace without duplicating.
				$returned_items = $this->extract_created_invoice_item_ids( $result['raw_response'] ?? array() );
				if ( ! empty( $bundle['charges_sent'] ) ) {
					update_post_meta( $reservation_id, '_beds24_charge_item_ids', $returned_items['charges'] );
				}
				if ( ! empty( $bundle['payments_sent'] ) ) {
					update_post_meta( $reservation_id, '_beds24_payment_item_ids', $returned_items['payments'] );
				}

				$final_b24_id = $returned_booking_id > 0 ? $returned_booking_id : $existing_beds24_id;

				Homey_Sync_Logger::log(
					'info',
					sprintf( 'Pushed Reservation #%1$d to Beds24 successfully (Beds24 ID #%2$d).', $reservation_id, $final_b24_id )
				);

				return array(
					'success'    => true,
					'booking_id' => $final_b24_id,
					'payload'    => $bundle['payload'],
				);
			}

			$error_msg = (string) ( $result['error'] ?? 'Unknown error' );
			update_post_meta( $reservation_id, '_beds24_sync_status', 'failed' );
			update_post_meta( $reservation_id, '_beds24_last_error', $error_msg );

			Homey_Sync_Logger::log(
				'error',
				sprintf( 'Failed pushing Reservation #%1$d to Beds24: %2$s', $reservation_id, $error_msg )
			);

			return array(
				'success'    => false,
				'booking_id' => $returned_booking_id > 0 ? $returned_booking_id : $existing_beds24_id,
				'error'      => $error_msg,
			);
		} finally {
			unset( self::$push_lock[ $reservation_id ] );
		}
	}

	/**
	 * Pull all upcoming bookings from Beds24 forward-looking (departure >= today) and sync idempotently into Homey.
	 *
	 * Ideal for initial deployment backfill after replacing iCal and for periodic reconciliation.
	 *
	 * @param string|null $departure_from Optional YYYY-MM-DD lower bound (defaults to today UTC).
	 * @return array{success: bool, fetched: int, created: int, updated: int, skipped: int, failed: int, message: string, error?: string}
	 */
	public function pull_upcoming_bookings( ?string $departure_from = null ): array {
		if ( ! self::is_active() ) {
			return array(
				'success' => false,
				'fetched' => 0,
				'created' => 0,
				'updated' => 0,
				'skipped' => 0,
				'failed'  => 0,
				'message' => esc_html__( 'Bidirectional Reservation Sync must be enabled before pulling bookings.', 'ejames-channel-sync-homey' ),
				'error'   => 'feature_disabled',
			);
		}

		// Collect all mapped Beds24 Room IDs so we only fetch bookings for mapped listings.
		$mapped_listings = get_posts(
			array(
				'post_type'      => 'listing',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'     => '_homey_sync_cm_room_id',
						'value'   => '',
						'compare' => '!=',
					),
				),
			)
		);

		$room_ids = array();
		foreach ( $mapped_listings as $lid ) {
			$rid = trim( (string) get_post_meta( (int) $lid, '_homey_sync_cm_room_id', true ) );
			if ( '' !== $rid ) {
				$room_ids[] = $rid;
			}
		}
		$room_ids = array_values( array_unique( $room_ids ) );

		if ( empty( $room_ids ) ) {
			return array(
				'success' => false,
				'fetched' => 0,
				'created' => 0,
				'updated' => 0,
				'skipped' => 0,
				'failed'  => 0,
				'message' => esc_html__( 'No Homey listings are mapped to Beds24 Room IDs yet.', 'ejames-channel-sync-homey' ),
				'error'   => 'no_mapped_rooms',
			);
		}

		$from_date = null !== $departure_from && '' !== $departure_from ? $departure_from : gmdate( 'Y-m-d' );
		$adapter   = new Homey_Channel_Sync_Beds24_Adapter();
		$response  = $adapter->get_bookings(
			array(
				'departureFrom'       => $from_date,
				'roomId'              => $room_ids,
				'status'              => array( 'confirmed', 'new', 'request', 'black', 'cancelled' ),
				'includeInvoiceItems' => 'true',
				'includeInfoItems'    => 'true',
			)
		);

		if ( empty( $response['success'] ) ) {
			return array(
				'success' => false,
				'fetched' => 0,
				'created' => 0,
				'updated' => 0,
				'skipped' => 0,
				'failed'  => 0,
				'message' => sprintf(
					/* translators: %s: error message */
					esc_html__( 'Failed to pull bookings from Beds24: %s', 'ejames-channel-sync-homey' ),
					(string) ( $response['error'] ?? 'Unknown error' )
				),
				'error'   => (string) ( $response['error'] ?? 'Unknown error' ),
			);
		}

		$created = 0;
		$updated = 0;
		$skipped = 0;
		$failed  = 0;

		foreach ( $response['bookings'] as $booking ) {
			$res = $this->process_single_inbound_booking( $booking );
			if ( empty( $res['success'] ) ) {
				$failed++;
			} else {
				$action = (string) ( $res['action'] ?? '' );
				if ( 'created' === $action ) {
					$created++;
				} elseif ( 'updated' === $action || 'updated_inquiry' === $action ) {
					$updated++;
				} else {
					$skipped++;
				}
			}
		}

		$fetched = count( $response['bookings'] );
		$summary = sprintf(
			/* translators: 1: fetched, 2: created, 3: updated, 4: skipped, 5: failed */
			esc_html__( 'Pulled %1$d upcoming Beds24 booking(s): %2$d created, %3$d updated, %4$d skipped, %5$d failed.', 'ejames-channel-sync-homey' ),
			$fetched,
			$created,
			$updated,
			$skipped,
			$failed
		);

		Homey_Sync_Logger::log( 'info', $summary );

		return array(
			'success' => true,
			'fetched' => $fetched,
			'created' => $created,
			'updated' => $updated,
			'skipped' => $skipped,
			'failed'  => $failed,
			'message' => $summary,
		);
	}

	/**
	 * Retry any local direct reservations whose previous Beds24 push failed.
	 *
	 * @return array{attempted: int, succeeded: int, failed: int}
	 */
	public function retry_failed_pushes(): array {
		if ( ! self::is_active() ) {
			return array( 'attempted' => 0, 'succeeded' => 0, 'failed' => 0 );
		}

		$failed_ids = get_posts(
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
		);

		$attempted = 0;
		$succeeded = 0;
		$failed    = 0;

		foreach ( $failed_ids as $res_id ) {
			$attempted++;
			$res = $this->maybe_push_reservation_to_channel( (int) $res_id, true );
			if ( ! empty( $res['success'] ) ) {
				$succeeded++;
			} else {
				$failed++;
			}
		}

		return array(
			'attempted' => $attempted,
			'succeeded' => $succeeded,
			'failed'    => $failed,
		);
	}

	/**
	 * AJAX handler: Pull upcoming bookings from Beds24 now.
	 */
	public function ajax_pull_bookings(): void {
		check_ajax_referer( 'ejames_channel_sync_reservations_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Unauthorized permissions context.', 'ejames-channel-sync-homey' ) ) );
		}

		$result = $this->pull_upcoming_bookings();
		if ( ! empty( $result['success'] ) ) {
			wp_send_json_success( $result );
		}

		wp_send_json_error( $result );
	}

	/**
	 * AJAX handler: Retry any failed outbound booking pushes.
	 */
	public function ajax_retry_failed_pushes(): void {
		check_ajax_referer( 'ejames_channel_sync_reservations_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Unauthorized permissions context.', 'ejames-channel-sync-homey' ) ) );
		}

		$summary = $this->retry_failed_pushes();
		wp_send_json_success(
			array(
				'summary' => $summary,
				'message' => sprintf(
					/* translators: 1: attempted, 2: succeeded, 3: failed */
					esc_html__( 'Retried %1$d failed push(es): %2$d succeeded, %3$d still failing.', 'ejames-channel-sync-homey' ),
					$summary['attempted'],
					$summary['succeeded'],
					$summary['failed']
				),
			)
		);
	}

	/**
	 * AJAX handler: Rotate the webhook secret token and return the new URL.
	 */
	public function ajax_regenerate_webhook_secret(): void {
		check_ajax_referer( 'ejames_channel_sync_reservations_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Unauthorized permissions context.', 'ejames-channel-sync-homey' ) ) );
		}

		$options = get_option( self::OPTIONS_KEY, array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}

		$new_secret                = wp_generate_password( 32, false, false );
		$options['webhook_secret'] = $new_secret;
		update_option( self::OPTIONS_KEY, $options );

		Homey_Sync_Logger::log( 'info', 'Regenerated Beds24 Booking Webhook secret token.' );

		wp_send_json_success(
			array(
				'secret'      => $new_secret,
				'webhook_url' => self::get_webhook_url(),
				'message'     => esc_html__( 'Webhook secret regenerated! Be sure to update the Booking Webhook URL in Beds24.', 'ejames-channel-sync-homey' ),
			)
		);
	}

	// =========================================================================
	// BEDS24 LEGACY HOMEY iCAL IMPORT MANAGER (SCAN, DISABLE & 1-CLICK RESTORE)
	// =========================================================================

	/**
	 * Retrieve the stored backup snapshot of disabled Beds24 Homey iCal import slots.
	 *
	 * @return array{updated_at: string, slots: array<string, array<string, mixed>>}
	 */
	public static function get_beds24_ical_backup(): array {
		$raw = get_option( self::BEDS24_ICAL_BACKUP_OPTION, array() );
		if ( ! is_array( $raw ) ) {
			return array( 'updated_at' => '', 'slots' => array() );
		}

		$slots = isset( $raw['slots'] ) && is_array( $raw['slots'] ) ? $raw['slots'] : array();
		return array(
			'updated_at' => (string) ( $raw['updated_at'] ?? '' ),
			'slots'      => $slots,
		);
	}

	/**
	 * Determine whether a Beds24 iCal Import URI points to a Homey calendar feed from this site.
	 *
	 * Strictly distinguishes Homey iCal export URLs (`?iCal=<homey_ical_id>`, `/ical/?iCal=...`,
	 * `/listings-calendars/listing-{id}.ics` on this site's domain) from third-party OTA feeds
	 * (such as Whimstay, Airbnb, or VRBO) so third-party feeds are NEVER modified.
	 *
	 * @param string $uri           The Beds24 `iCalUri{1|2|3}` string.
	 * @param int    $listing_id    Optional mapped Homey listing ID.
	 * @param string $homey_ical_id Optional `homey_ical_id` post meta token for the listing.
	 * @return bool True only if the URI belongs to Homey's iCal export for this site/listing.
	 */
	public static function is_homey_ical_uri( string $uri, int $listing_id = 0, string $homey_ical_id = '' ): bool {
		$uri = trim( $uri );
		if ( '' === $uri ) {
			return false;
		}

		$lower_uri = strtolower( $uri );

		// 1. Highest-precision match: exact `homey_ical_id` query token (works identically on .test, staging, and prod).
		$homey_ical_id = trim( $homey_ical_id );
		if ( '' !== $homey_ical_id && str_contains( $lower_uri, 'ical=' . strtolower( $homey_ical_id ) ) ) {
			return true;
		}

		// 2. Exact Homey static `.ics` filename for this listing ID.
		if ( $listing_id > 0 && str_contains( $lower_uri, '/listings-calendars/listing-' . $listing_id . '.ics' ) ) {
			return true;
		}

		// 3. Domain + Homey iCal path signature check (prevents ever touching Whimstay/Airbnb/VRBO).
		$uri_host  = strtolower( (string) wp_parse_url( $uri, PHP_URL_HOST ) );
		$site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$uri_host  = preg_replace( '/^www\./', '', $uri_host );
		$site_host = preg_replace( '/^www\./', '', $site_host );

		// Compare base label if local dev uses `.test` / `.local` against production `.com` (only when path is Homey-specific).
		$uri_base  = explode( '.', (string) $uri_host )[0] ?? '';
		$site_base = explode( '.', (string) $site_host )[0] ?? '';

		$is_homey_path = (
			str_contains( $lower_uri, '?ical=' )
			|| str_contains( $lower_uri, '&ical=' )
			|| str_contains( $lower_uri, '/uploads/listings-calendars/listing-' )
		);

		if ( $is_homey_path && '' !== $uri_host && '' !== $site_host ) {
			if ( $uri_host === $site_host ) {
				return true;
			}
			// Match local `.test` / `.local` environments against the same brand domain (e.g., reservationresources.test <-> reservationresources.com).
			if ( '' !== $site_base && strlen( $site_base ) >= 4 && $uri_base === $site_base ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Collect all mapped listings grouped by Beds24 Property ID and indexed by Room ID.
	 *
	 * @return array{by_property: array<int, array<int, int>>, by_room: array<int, array{listing_id: int, listing_title: string, property_id: int, room_id: int, homey_ical_id: string}>}
	 */
	private function collect_mapped_property_rooms(): array {
		$listings = get_posts(
			array(
				'post_type'      => 'listing',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => -1,
			)
		);

		$by_property = array();
		$by_room     = array();

		foreach ( $listings as $listing ) {
			$lid = is_object( $listing ) ? (int) $listing->ID : (int) $listing;
			$pid = (int) trim( (string) get_post_meta( $lid, '_homey_sync_cm_property_id', true ) );
			$rid = (int) trim( (string) get_post_meta( $lid, '_homey_sync_cm_room_id', true ) );

			if ( $pid <= 0 || $rid <= 0 ) {
				continue;
			}

			$by_property[ $pid ][ $rid ] = $rid;
			$by_room[ $rid ]             = array(
				'listing_id'    => $lid,
				'listing_title' => is_object( $listing ) ? (string) $listing->post_title : get_the_title( $lid ),
				'property_id'   => $pid,
				'room_id'       => $rid,
				'homey_ical_id' => trim( (string) get_post_meta( $lid, 'homey_ical_id', true ) ),
			);
		}

		return array(
			'by_property' => $by_property,
			'by_room'     => $by_room,
		);
	}

	/**
	 * Read-only scan of Beds24 `iCalImport` channel settings across all mapped properties/rooms.
	 *
	 * Identifies every active or disabled Homey iCal feed slot while listing preserved third-party feeds.
	 *
	 * @return array<string, mixed> Scan report including matched slots, counts, and backup metadata.
	 */
	public function scan_beds24_homey_ical_imports(): array {
		$mapped = $this->collect_mapped_property_rooms();
		$backup = self::get_beds24_ical_backup();

		if ( empty( $mapped['by_property'] ) ) {
			return array(
				'success'              => false,
				'message'              => esc_html__( 'No Homey listings are mapped to Beds24 Property/Room IDs yet.', 'ejames-channel-sync-homey' ),
				'homey_active_slots'   => array(),
				'homey_disabled_slots' => array(),
				'third_party_count'    => 0,
				'backup_count'         => count( $backup['slots'] ),
				'backup_updated_at'    => $backup['updated_at'],
				'errors'               => array(),
			);
		}

		$adapter              = new Homey_Channel_Sync_Beds24_Adapter();
		$homey_active_slots   = array();
		$homey_disabled_slots = array();
		$third_party_count    = 0;
		$errors               = array();

		foreach ( $mapped['by_property'] as $property_id => $room_id_map ) {
			$room_ids = array_values( $room_id_map );
			$res      = $adapter->get_ical_import_settings( (int) $property_id, $room_ids );

			if ( empty( $res['success'] ) ) {
				$errors[] = sprintf( 'Property #%1$d: %2$s', $property_id, (string) ( $res['error'] ?? 'Unknown error' ) );
				continue;
			}

			foreach ( $res['properties'] as $prop_data ) {
				$prop_id    = (int) ( $prop_data['id'] ?? $property_id );
				$room_types = isset( $prop_data['roomTypes'] ) && is_array( $prop_data['roomTypes'] ) ? $prop_data['roomTypes'] : array();

				foreach ( $room_types as $rt ) {
					if ( ! is_array( $rt ) ) {
						continue;
					}
					$room_id = (int) ( $rt['id'] ?? 0 );
					if ( $room_id <= 0 || ! isset( $mapped['by_room'][ $room_id ] ) ) {
						continue;
					}

					$room_meta = $mapped['by_room'][ $room_id ];

					for ( $slot = 1; $slot <= 3; $slot++ ) {
						$uri    = trim( (string) ( $rt[ 'iCalUri' . $slot ] ?? '' ) );
						$mode   = trim( (string) ( $rt[ 'import' . $slot ] ?? 'disable' ) );
						$ignore = (string) ( $rt[ 'ignoreContaining' . $slot ] ?? '' );

						if ( '' === $uri ) {
							continue;
						}

						if ( self::is_homey_ical_uri( $uri, $room_meta['listing_id'], $room_meta['homey_ical_id'] ) ) {
							$slot_key = $prop_id . ':' . $room_id . ':' . $slot;
							$entry    = array(
								'slot_key'         => $slot_key,
								'property_id'      => $prop_id,
								'room_id'          => $room_id,
								'listing_id'       => $room_meta['listing_id'],
								'listing_title'    => $room_meta['listing_title'],
								'slot'             => $slot,
								'iCalUri'          => $uri,
								'import'           => '' !== $mode ? $mode : 'disable',
								'ignoreContaining' => $ignore,
								'has_backup'       => isset( $backup['slots'][ $slot_key ] ),
							);

							if ( 'disable' === strtolower( $entry['import'] ) ) {
								$homey_disabled_slots[] = $entry;
							} else {
								$homey_active_slots[] = $entry;
							}
						} elseif ( 'disable' !== strtolower( $mode ) ) {
							$third_party_count++;
						}
					}
				}
			}
		}

		$active_count   = count( $homey_active_slots );
		$disabled_count = count( $homey_disabled_slots );
		$message        = sprintf(
			/* translators: 1: active Homey slots, 2: already-disabled Homey slots, 3: preserved third-party slots */
			esc_html__( 'Scan complete: found %1$d active Homey iCal import slot(s), %2$d already-disabled Homey slot(s), and %3$d active third-party iCal feed(s) (e.g. Whimstay/OTAs) that will remain untouched.', 'ejames-channel-sync-homey' ),
			$active_count,
			$disabled_count,
			$third_party_count
		);

		return array(
			'success'              => empty( $errors ) || $active_count > 0 || $disabled_count > 0,
			'message'              => $message,
			'homey_active_slots'   => $homey_active_slots,
			'homey_disabled_slots' => $homey_disabled_slots,
			'third_party_count'    => $third_party_count,
			'backup_count'         => count( $backup['slots'] ),
			'backup_updated_at'    => $backup['updated_at'],
			'errors'               => $errors,
		);
	}

	/**
	 * Safely disable all active legacy Homey iCal imports inside Beds24 while storing a full backup snapshot for 1-click restore.
	 *
	 * Preserves every non-Homey iCal slot (e.g. Whimstay, Airbnb, VRBO) untouched and keeps each Homey URL intact
	 * inside Beds24 (`import{N} => "disable"`) while recording its exact original mode in WordPress options.
	 *
	 * @return array<string, mixed> Execution summary.
	 */
	public function disable_beds24_homey_ical_imports(): array {
		$scan = $this->scan_beds24_homey_ical_imports();
		if ( empty( $scan['success'] ) && ! empty( $scan['errors'] ) ) {
			return array(
				'success'           => false,
				'disabled_count'    => 0,
				'third_party_count' => (int) ( $scan['third_party_count'] ?? 0 ),
				'backup_count'      => (int) ( $scan['backup_count'] ?? 0 ),
				'backup_updated_at' => (string) ( $scan['backup_updated_at'] ?? '' ),
				'errors'            => $scan['errors'],
				'message'           => implode( ' ', $scan['errors'] ),
			);
		}

		$active_slots = $scan['homey_active_slots'] ?? array();
		$backup       = self::get_beds24_ical_backup();

		if ( empty( $active_slots ) ) {
			return array(
				'success'           => true,
				'disabled_count'    => 0,
				'third_party_count' => (int) ( $scan['third_party_count'] ?? 0 ),
				'backup_count'      => count( $backup['slots'] ),
				'backup_updated_at' => $backup['updated_at'],
				'errors'            => $scan['errors'] ?? array(),
				'message'           => esc_html__( 'All matched Homey iCal import slots in Beds24 are already disabled (no changes needed).', 'ejames-channel-sync-homey' ),
			);
		}

		// Group matched active Homey slots by propertyId -> roomId -> slot fields ONLY.
		$grouped = array();
		foreach ( $active_slots as $entry ) {
			$pid  = (int) $entry['property_id'];
			$rid  = (int) $entry['room_id'];
			$slot = (int) $entry['slot'];

			if ( ! isset( $grouped[ $pid ] ) ) {
				$grouped[ $pid ] = array();
			}
			if ( ! isset( $grouped[ $pid ][ $rid ] ) ) {
				$grouped[ $pid ][ $rid ] = array( 'id' => $rid );
			}
			// Only set `import{N} => "disable"` for the matched Homey slot; leave other slots (e.g. Whimstay) completely absent/untouched.
			$grouped[ $pid ][ $rid ][ 'import' . $slot ] = 'disable';
		}

		// Persist backup snapshot BEFORE mutating Beds24 (never overwriting an existing non-disable backup mode).
		$now_utc = gmdate( 'Y-m-d H:i:s' ) . ' UTC';
		foreach ( $active_slots as $entry ) {
			$key = (string) $entry['slot_key'];
			if ( ! isset( $backup['slots'][ $key ] ) || 'disable' === strtolower( (string) ( $backup['slots'][ $key ]['original_import'] ?? '' ) ) ) {
				$backup['slots'][ $key ] = array(
					'property_id'               => (int) $entry['property_id'],
					'room_id'                   => (int) $entry['room_id'],
					'listing_id'                => (int) $entry['listing_id'],
					'listing_title'             => (string) $entry['listing_title'],
					'slot'                      => (int) $entry['slot'],
					'iCalUri'                   => (string) $entry['iCalUri'],
					'original_import'           => (string) $entry['import'],
					'original_ignoreContaining' => (string) $entry['ignoreContaining'],
					'disabled_at'               => $now_utc,
				);
			}
		}
		$backup['updated_at'] = $now_utc;
		update_option( self::BEDS24_ICAL_BACKUP_OPTION, $backup, false );

		// Build Beds24 API v2 `iCalImportSettingsPost` payload per property.
		$adapter        = new Homey_Channel_Sync_Beds24_Adapter();
		$disabled_count = 0;
		$errors         = $scan['errors'] ?? array();

		foreach ( $grouped as $pid => $rooms_map ) {
			$post_payload = array(
				array(
					'channel'    => 'iCalImport',
					'properties' => array(
						array(
							'id'        => (int) $pid,
							'roomTypes' => array_values( $rooms_map ),
						),
					),
				),
			);

			$update_res = $adapter->update_ical_import_settings( $post_payload );
			if ( ! empty( $update_res['success'] ) ) {
				foreach ( $rooms_map as $room_obj ) {
					// Count how many importN keys were sent for this room.
					$disabled_count += max( 0, count( $room_obj ) - 1 );
				}
			} else {
				$errors[] = sprintf( 'Property #%1$d: %2$s', $pid, (string) ( $update_res['error'] ?? 'Unknown error' ) );
			}
		}

		$third_party = (int) ( $scan['third_party_count'] ?? 0 );
		$message     = empty( $errors )
			? sprintf(
				/* translators: 1: disabled Homey slots, 2: preserved third-party slots */
				esc_html__( 'Disabled %1$d legacy Homey iCal import slot(s) in Beds24 and saved backup snapshot for 1-click restore. %2$d third-party iCal feed(s) remained untouched.', 'ejames-channel-sync-homey' ),
				$disabled_count,
				$third_party
			)
			: sprintf(
				/* translators: 1: disabled slots, 2: error summary */
				esc_html__( 'Disabled %1$d slot(s) with errors: %2$s', 'ejames-channel-sync-homey' ),
				$disabled_count,
				implode( ' | ', $errors )
			);

		Homey_Sync_Logger::log( empty( $errors ) ? 'info' : 'error', $message );

		return array(
			'success'           => empty( $errors ),
			'disabled_count'    => $disabled_count,
			'third_party_count' => $third_party,
			'backup_count'      => count( $backup['slots'] ),
			'backup_updated_at' => $backup['updated_at'],
			'errors'            => $errors,
			'message'           => $message,
		);
	}

	/**
	 * Restore previously backed-up Homey iCal import slots inside Beds24 back to their exact original modes and URIs.
	 *
	 * Only removes slots from the active backup after Beds24 confirms `success: true`, so failed properties remain
	 * safely retryable.
	 *
	 * @return array<string, mixed> Restore summary.
	 */
	public function restore_beds24_homey_ical_imports(): array {
		$backup = self::get_beds24_ical_backup();
		if ( empty( $backup['slots'] ) ) {
			return array(
				'success'           => false,
				'restored_count'    => 0,
				'backup_count'      => 0,
				'backup_updated_at' => '',
				'errors'            => array(),
				'message'           => esc_html__( 'No backed-up Homey iCal import slots found to restore.', 'ejames-channel-sync-homey' ),
			);
		}

		// Group backup entries by propertyId -> roomId -> slot fields.
		$grouped_payload  = array();
		$grouped_slotkeys = array();

		foreach ( $backup['slots'] as $slot_key => $entry ) {
			$pid    = (int) ( $entry['property_id'] ?? 0 );
			$rid    = (int) ( $entry['room_id'] ?? 0 );
			$slot   = (int) ( $entry['slot'] ?? 0 );
			$uri    = (string) ( $entry['iCalUri'] ?? '' );
			$mode   = (string) ( $entry['original_import'] ?? '' );
			$ignore = (string) ( $entry['original_ignoreContaining'] ?? '' );

			if ( $pid <= 0 || $rid <= 0 || $slot < 1 || $slot > 3 || '' === $mode || 'disable' === strtolower( $mode ) ) {
				continue;
			}

			if ( ! isset( $grouped_payload[ $pid ][ $rid ] ) ) {
				$grouped_payload[ $pid ][ $rid ] = array( 'id' => $rid );
			}

			$grouped_payload[ $pid ][ $rid ][ 'iCalUri' . $slot ]          = $uri;
			$grouped_payload[ $pid ][ $rid ][ 'ignoreContaining' . $slot ] = $ignore;
			$grouped_payload[ $pid ][ $rid ][ 'import' . $slot ]           = $mode;
			$grouped_slotkeys[ $pid ][]                                    = $slot_key;
		}

		if ( empty( $grouped_payload ) ) {
			return array(
				'success'           => false,
				'restored_count'    => 0,
				'backup_count'      => count( $backup['slots'] ),
				'backup_updated_at' => $backup['updated_at'],
				'errors'            => array(),
				'message'           => esc_html__( 'Backup snapshot did not contain any valid restorable iCal slots.', 'ejames-channel-sync-homey' ),
			);
		}

		$adapter        = new Homey_Channel_Sync_Beds24_Adapter();
		$restored_count = 0;
		$errors         = array();

		foreach ( $grouped_payload as $pid => $rooms_map ) {
			$post_payload = array(
				array(
					'channel'    => 'iCalImport',
					'properties' => array(
						array(
							'id'        => (int) $pid,
							'roomTypes' => array_values( $rooms_map ),
						),
					),
				),
			);

			$update_res = $adapter->update_ical_import_settings( $post_payload );
			if ( ! empty( $update_res['success'] ) ) {
				foreach ( $grouped_slotkeys[ $pid ] ?? array() as $restored_key ) {
					unset( $backup['slots'][ $restored_key ] );
					$restored_count++;
				}
			} else {
				$errors[] = sprintf( 'Property #%1$d: %2$s', $pid, (string) ( $update_res['error'] ?? 'Unknown error' ) );
			}
		}

		if ( empty( $backup['slots'] ) ) {
			delete_option( self::BEDS24_ICAL_BACKUP_OPTION );
			$backup['updated_at'] = '';
		} else {
			$backup['updated_at'] = gmdate( 'Y-m-d H:i:s' ) . ' UTC';
			update_option( self::BEDS24_ICAL_BACKUP_OPTION, $backup, false );
		}

		$message = empty( $errors )
			? sprintf(
				/* translators: %d: restored Homey iCal slots count */
				esc_html__( 'Successfully restored %d Homey iCal import slot(s) in Beds24 to their original settings.', 'ejames-channel-sync-homey' ),
				$restored_count
			)
			: sprintf(
				/* translators: 1: restored count, 2: error summary */
				esc_html__( 'Restored %1$d slot(s), but encountered errors on remaining properties: %2$s', 'ejames-channel-sync-homey' ),
				$restored_count,
				implode( ' | ', $errors )
			);

		Homey_Sync_Logger::log( empty( $errors ) ? 'info' : 'error', $message );

		return array(
			'success'           => empty( $errors ),
			'restored_count'    => $restored_count,
			'backup_count'      => count( $backup['slots'] ),
			'backup_updated_at' => $backup['updated_at'],
			'errors'            => $errors,
			'message'           => $message,
		);
	}

	/**
	 * AJAX handler: Read-only scan of Beds24 legacy Homey iCal import slots.
	 */
	public function ajax_scan_beds24_ical(): void {
		check_ajax_referer( 'ejames_channel_sync_reservations_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Unauthorized permissions context.', 'ejames-channel-sync-homey' ) ) );
		}

		$result = $this->scan_beds24_homey_ical_imports();
		if ( ! empty( $result['success'] ) ) {
			wp_send_json_success( $result );
		}

		wp_send_json_error( $result );
	}

	/**
	 * AJAX handler: Back up and disable legacy Homey iCal import slots inside Beds24.
	 */
	public function ajax_disable_beds24_ical(): void {
		check_ajax_referer( 'ejames_channel_sync_reservations_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Unauthorized permissions context.', 'ejames-channel-sync-homey' ) ) );
		}

		$result = $this->disable_beds24_homey_ical_imports();
		if ( ! empty( $result['success'] ) ) {
			wp_send_json_success( $result );
		}

		wp_send_json_error( $result );
	}

	/**
	 * AJAX handler: Restore backed-up Homey iCal import slots inside Beds24.
	 */
	public function ajax_restore_beds24_ical(): void {
		check_ajax_referer( 'ejames_channel_sync_reservations_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Unauthorized permissions context.', 'ejames-channel-sync-homey' ) ) );
		}

		$result = $this->restore_beds24_homey_ical_imports();
		if ( ! empty( $result['success'] ) ) {
			wp_send_json_success( $result );
		}

		wp_send_json_error( $result );
	}

	/**
	 * Resolve guest identity & contact information from Agentic metadata, WP user profile, or stored meta.
	 *
	 * @param int $reservation_id Homey reservation ID.
	 * @return array{first_name: string, last_name: string, email: string, phone: string, address: string, city: string, state: string, postcode: string, country: string, lang: string}
	 */
	private function resolve_guest_details( int $reservation_id ): array {
		$details = array(
			'first_name' => '',
			'last_name'  => '',
			'email'      => '',
			'phone'      => '',
			'address'    => '',
			'city'       => '',
			'state'      => '',
			'postcode'   => '',
			'country'    => '',
			'lang'       => '',
		);

		// 1. Check Agentic Commerce guest snapshot first if present.
		$agentic_guest = get_post_meta( $reservation_id, '_rr_agentic_guest_details', true );
		if ( is_array( $agentic_guest ) ) {
			$details['first_name'] = trim( (string) ( $agentic_guest['first_name'] ?? '' ) );
			$details['last_name']  = trim( (string) ( $agentic_guest['last_name'] ?? '' ) );
			$details['email']      = sanitize_email( (string) ( $agentic_guest['email'] ?? '' ) );
			$details['phone']      = trim( (string) ( $agentic_guest['phone'] ?? '' ) );
		}

		// 2. Resolve WordPress renter user profile.
		$owner_id  = (int) get_post_meta( $reservation_id, 'listing_owner', true );
		$renter_id = (int) get_post_meta( $reservation_id, 'listing_renter', true );
		if ( $renter_id <= 0 ) {
			$post = get_post( $reservation_id );
			if ( $post && (int) $post->post_author > 0 && (int) $post->post_author !== $owner_id ) {
				$renter_id = (int) $post->post_author;
			}
		}

		if ( $renter_id > 0 ) {
			$renter = get_userdata( $renter_id );
			if ( $renter ) {
				if ( '' === $details['first_name'] ) {
					$details['first_name'] = trim( (string) get_user_meta( $renter_id, 'first_name', true ) );
				}
				if ( '' === $details['last_name'] ) {
					$details['last_name'] = trim( (string) get_user_meta( $renter_id, 'last_name', true ) );
				}
				if ( '' === $details['first_name'] && '' === $details['last_name'] && ! empty( $renter->display_name ) ) {
					$parts                 = preg_split( '/\s+/', trim( (string) $renter->display_name ), 2 );
					$details['first_name'] = (string) ( $parts[0] ?? '' );
					$details['last_name']  = (string) ( $parts[1] ?? '' );
				}
				if ( '' === $details['email'] ) {
					$details['email'] = sanitize_email( (string) $renter->user_email );
				}
				if ( '' === $details['phone'] ) {
					foreach ( array( 'phone', 'homey_phone', 'billing_phone', 'mobile_number', 'user_phone' ) as $pk ) {
						$pv = trim( (string) get_user_meta( $renter_id, $pk, true ) );
						if ( '' !== $pv ) {
							$details['phone'] = $pv;
							break;
						}
					}
				}

				$details['address']  = trim( (string) ( get_user_meta( $renter_id, 'billing_address_1', true ) ?: get_user_meta( $renter_id, 'street_address', true ) ) );
				$details['city']     = trim( (string) ( get_user_meta( $renter_id, 'billing_city', true ) ?: get_user_meta( $renter_id, 'city', true ) ) );
				$details['state']    = trim( (string) ( get_user_meta( $renter_id, 'billing_state', true ) ?: get_user_meta( $renter_id, 'state', true ) ) );
				$details['postcode'] = trim( (string) ( get_user_meta( $renter_id, 'billing_postcode', true ) ?: get_user_meta( $renter_id, 'zipcode', true ) ) );
				$details['country']  = trim( (string) ( get_user_meta( $renter_id, 'billing_country', true ) ?: get_user_meta( $renter_id, 'country', true ) ) );

				$raw_lang = trim( (string) ( get_user_meta( $renter_id, '_rr_translator_browser_lang', true ) ?: get_user_meta( $renter_id, 'site_lang_pref', true ) ) );
				if ( '' !== $raw_lang ) {
					$lang_prefix = strtolower( substr( preg_replace( '/[^a-zA-Z]/', '', explode( '-', str_replace( '_', '-', $raw_lang ) )[0] ), 0, 2 ) );
					if ( 2 === strlen( $lang_prefix ) ) {
						$details['lang'] = $lang_prefix;
					}
				}
			}
		}

		// 3. Fallback to stored channel sync guest meta if present.
		$stored_guest = get_post_meta( $reservation_id, '_channel_sync_guest_meta', true );
		if ( is_array( $stored_guest ) ) {
			foreach ( array( 'first_name', 'last_name', 'email', 'phone' ) as $gk ) {
				if ( '' === $details[ $gk ] && ! empty( $stored_guest[ $gk ] ) ) {
					$details[ $gk ] = trim( (string) $stored_guest[ $gk ] );
				}
			}
		}

		if ( '' === $details['first_name'] ) {
			$details['first_name'] = 'Website';
		}
		if ( '' === $details['last_name'] ) {
			$details['last_name'] = 'Guest';
		}

		return $details;
	}

	/**
	 * Build itemized daily prices, fees, taxes, discounts, adjustments, payments, and refunds for Beds24 API v2.
	 *
	 * @param int                  $reservation_id     Reservation ID.
	 * @param int                  $listing_id         Listing ID.
	 * @param string               $check_in           Check-in YYYY-MM-DD.
	 * @param string               $departure          Exclusive departure YYYY-MM-DD.
	 * @param string               $booking_type       Homey listing booking type.
	 * @param array<string, mixed> $res_meta           Reservation meta array.
	 * @param string               $reservation_status Homey reservation status.
	 * @param int                  $total_guests       Total guest count.
	 * @return array{total_price: float, taxes: float, security_deposit: float, paid_amount: float, refund_amount: float, invoice_items: array<int, array<string, mixed>>, rate_description: string}
	 */
	private function build_financial_breakdown(
		int $reservation_id,
		int $listing_id,
		string $check_in,
		string $departure,
		string $booking_type,
		array $res_meta,
		string $reservation_status,
		int $total_guests
	): array {
		$nights_count = self::calculate_nights( $check_in, $departure );
		$res_type     = (string) ( $res_meta['reservation_listing_type'] ?? ( '' !== $booking_type ? $booking_type : 'per_night' ) );

		// Determine authoritative final total in USD.
		$total_price = round( (float) get_post_meta( $reservation_id, 'reservation_total', true ), 2 );
		if ( $total_price <= 0 && isset( $res_meta['total'] ) ) {
			$total_price = round( (float) $res_meta['total'], 2 );
		}

		$upfront_payment = round( (float) get_post_meta( $reservation_id, 'reservation_upfront', true ), 2 );
		if ( $upfront_payment <= 0 && isset( $res_meta['upfront'] ) ) {
			$upfront_payment = round( (float) $res_meta['upfront'], 2 );
		}

		// Component fees & discounts stored in Homey reservation_meta.
		$cleaning_fee           = round( (float) ( $res_meta['cleaning_fee'] ?? 0.0 ), 2 );
		$city_fee               = round( (float) ( $res_meta['city_fee'] ?? 0.0 ), 2 );
		$services_fee           = round( (float) ( $res_meta['services_fee'] ?? 0.0 ), 2 );
		$taxes                  = round( (float) ( $res_meta['taxes'] ?? 0.0 ), 2 );
		$taxes_percent          = round( (float) ( $res_meta['taxes_percent'] ?? 0.0 ), 2 );
		$security_deposit       = round( (float) ( $res_meta['security_deposit'] ?? 0.0 ), 2 );
		$additional_guests_fee  = round( (float) ( $res_meta['additional_guests_total_price'] ?? 0.0 ), 2 );
		$discount_code          = trim( (string) ( get_post_meta( $reservation_id, 'discount_code', true ) ?: ( $res_meta['discount_code'] ?? '' ) ) );
		$promo_discount_amount  = round( (float) ( get_post_meta( $reservation_id, 'discount_amount', true ) ?: ( $res_meta['discount_amount'] ?? 0.0 ) ), 2 );
		$cancel_policy_name     = trim( (string) ( get_post_meta( $reservation_id, '_booking_cancellation_policy_name', true ) ?: ( $res_meta['cancellation_policy_name'] ?? '' ) ) );
		$cancel_discount_amount = round( (float) ( get_post_meta( $reservation_id, '_booking_cancellation_discount_amount', true ) ?: ( $res_meta['cancellation_discount_amount'] ?? 0.0 ) ), 2 );

		// Accommodation subtotal from reservation_meta according to booking type.
		$accommodation_subtotal = 0.0;
		if ( 'per_week' === $res_type && isset( $res_meta['weeks_total_price'] ) ) {
			$accommodation_subtotal = round( (float) $res_meta['weeks_total_price'], 2 );
		} elseif ( 'per_month' === $res_type && isset( $res_meta['months_total_price'] ) ) {
			$accommodation_subtotal = round( (float) $res_meta['months_total_price'], 2 );
		} elseif ( 'per_day_date' === $res_type && isset( $res_meta['days_total_price'] ) ) {
			$accommodation_subtotal = round( (float) $res_meta['days_total_price'], 2 );
		} elseif ( isset( $res_meta['nights_total_price'] ) ) {
			$accommodation_subtotal = round( (float) $res_meta['nights_total_price'], 2 );
		}

		// Parse extra services (`Name|Price|Type`).
		$extra_items       = array();
		$extra_options_raw = get_post_meta( $reservation_id, 'extra_options', true );
		if ( is_array( $extra_options_raw ) ) {
			foreach ( $extra_options_raw as $opt ) {
				if ( ! is_string( $opt ) || '' === trim( $opt ) ) {
					continue;
				}
				$parts = explode( '|', $opt );
				if ( count( $parts ) < 3 ) {
					continue;
				}
				$ex_name  = trim( $parts[0] );
				$ex_price = (float) $parts[1];
				$ex_type  = trim( $parts[2] );
				if ( 'per_night' === $ex_type ) {
					$ex_price *= $nights_count;
				} elseif ( 'per_guest' === $ex_type ) {
					$ex_price *= $total_guests;
				} elseif ( 'per_night_per_guest' === $ex_type ) {
					$ex_price *= $nights_count * $total_guests;
				}
				$ex_price = round( $ex_price, 2 );
				if ( $ex_price > 0 ) {
					$extra_items[] = array(
						'name'   => $ex_name,
						'amount' => $ex_price,
					);
				}
			}
		}

		// Build night-by-night daily rate breakdown for nightly/daily stays.
		$daily_rates    = $this->resolve_daily_rates_for_stay( $listing_id, $check_in, $departure, $res_meta );
		$daily_sum      = round( array_sum( $daily_rates ), 2 );
		$invoice_items  = array();
		$charges_sum    = 0.0;
		$is_nightly_res = in_array( $res_type, array( 'per_night', 'per_day', 'per_day_date', '' ), true );

		// 1. Accommodation / Daily Rate Charges.
		if ( $is_nightly_res && ! empty( $daily_rates ) && count( $daily_rates ) <= 31 && ( $accommodation_subtotal <= 0 || abs( $daily_sum - $accommodation_subtotal ) <= 0.05 ) ) {
			// Emit individual daily price line items!
			$dates_keys = array_keys( $daily_rates );
			$last_key   = end( $dates_keys );
			$running    = 0.0;

			foreach ( $daily_rates as $date_str => $night_rate ) {
				$amt = round( (float) $night_rate, 2 );
				// Absorb any <= $0.05 rounding variance on the last night so sum matches accommodation_subtotal exactly.
				if ( $date_str === $last_key && $accommodation_subtotal > 0 ) {
					$diff = round( $accommodation_subtotal - ( $running + $amt ), 2 );
					if ( abs( $diff ) <= 0.05 ) {
						$amt = round( $amt + $diff, 2 );
					}
				}
				$running += $amt;

				$dow             = ( new DateTimeImmutable( $date_str . ' 00:00:00', new DateTimeZone( 'UTC' ) ) )->format( 'D' );
				$invoice_items[] = array(
					'type'        => 'charge',
					'description' => sprintf( 'Nightly Rate - %s (%s)', $date_str, $dow ),
					'qty'         => 1,
					'amount'      => $amt,
				);
				$charges_sum += $amt;
			}
		} elseif ( $accommodation_subtotal > 0 ) {
			$unit_label      = sprintf( 'Accommodation (%s to %s, %d night%s)', $check_in, $departure, $nights_count, 1 === $nights_count ? '' : 's' );
			$invoice_items[] = array(
				'type'        => 'charge',
				'description' => $unit_label,
				'qty'         => 1,
				'amount'      => $accommodation_subtotal,
			);
			$charges_sum += $accommodation_subtotal;
		} elseif ( $total_price > 0 ) {
			$invoice_items[] = array(
				'type'        => 'charge',
				'description' => sprintf( 'Homey Direct Reservation #%d (%s to %s)', $reservation_id, $check_in, $departure ),
				'qty'         => 1,
				'amount'      => $total_price,
			);
			$charges_sum += $total_price;
		}

		// 2. Itemized Fees, Extras & Taxes.
		if ( $additional_guests_fee > 0 ) {
			$invoice_items[] = array(
				'type'        => 'charge',
				'description' => 'Additional Guests Fee',
				'qty'         => 1,
				'amount'      => $additional_guests_fee,
			);
			$charges_sum += $additional_guests_fee;
		}
		if ( $cleaning_fee > 0 ) {
			$invoice_items[] = array(
				'type'        => 'charge',
				'description' => 'Cleaning Fee',
				'qty'         => 1,
				'amount'      => $cleaning_fee,
			);
			$charges_sum += $cleaning_fee;
		}
		if ( $city_fee > 0 ) {
			$invoice_items[] = array(
				'type'        => 'charge',
				'description' => 'City Fee',
				'qty'         => 1,
				'amount'      => $city_fee,
			);
			$charges_sum += $city_fee;
		}
		if ( $services_fee > 0 ) {
			$invoice_items[] = array(
				'type'        => 'charge',
				'description' => 'Service Fee',
				'qty'         => 1,
				'amount'      => $services_fee,
			);
			$charges_sum += $services_fee;
		}
		foreach ( $extra_items as $ex ) {
			$invoice_items[] = array(
				'type'        => 'charge',
				'description' => 'Extra Service: ' . $ex['name'],
				'qty'         => 1,
				'amount'      => $ex['amount'],
			);
			$charges_sum += $ex['amount'];
		}
		if ( $security_deposit > 0 ) {
			$invoice_items[] = array(
				'type'        => 'charge',
				'description' => 'Security Deposit',
				'qty'         => 1,
				'amount'      => $security_deposit,
			);
			$charges_sum += $security_deposit;
		}
		if ( $taxes > 0 ) {
			$tax_label       = $taxes_percent > 0 ? sprintf( 'Taxes (%s%%)', $taxes_percent ) : 'Taxes';
			$invoice_items[] = array(
				'type'        => 'charge',
				'description' => $tax_label,
				'qty'         => 1,
				'amount'      => $taxes,
			);
			$charges_sum += $taxes;
		}

		// 3. Discounts (negative charge items so Beds24 total matches exact net price).
		if ( $promo_discount_amount > 0 ) {
			$promo_label     = '' !== $discount_code ? sprintf( 'Promo Discount (%s)', $discount_code ) : 'Promo Discount';
			$invoice_items[] = array(
				'type'        => 'charge',
				'description' => $promo_label,
				'qty'         => 1,
				'amount'      => -abs( $promo_discount_amount ),
			);
			$charges_sum -= abs( $promo_discount_amount );
		}
		if ( $cancel_discount_amount > 0 ) {
			$pol_label       = '' !== $cancel_policy_name ? sprintf( 'Cancellation Policy Discount (%s)', $cancel_policy_name ) : 'Cancellation Policy Discount';
			$invoice_items[] = array(
				'type'        => 'charge',
				'description' => $pol_label,
				'qty'         => 1,
				'amount'      => -abs( $cancel_discount_amount ),
			);
			$charges_sum -= abs( $cancel_discount_amount );
		}

		// 4. Reconcile any modification adjustments or rounding deltas so sum(charges) == $total_price exactly.
		$charges_sum = round( $charges_sum, 2 );
		if ( $total_price > 0 ) {
			$delta = round( $total_price - $charges_sum, 2 );
			if ( abs( $delta ) >= 0.01 ) {
				$invoice_items[] = array(
					'type'        => 'charge',
					'description' => $delta > 0 ? 'Stay Adjustment / Additional Charge' : 'Stay Adjustment / Discount',
					'qty'         => 1,
					'amount'      => $delta,
				);
				$charges_sum = $total_price;
			}
		} else {
			$total_price = max( 0.0, $charges_sum );
		}

		// 5. Recorded Payments (ONLY when actually booked/captured or invoice marked paid — never for uncaptured `under_review`).
		$paid_amount  = 0.0;
		$invoice_id   = (int) get_post_meta( $reservation_id, 'reservation_invoice', true );
		$invoice_paid = $invoice_id > 0 && '1' === (string) get_post_meta( $invoice_id, 'invoice_payment_status', true );
		$stripe_id    = trim( (string) ( get_post_meta( $reservation_id, 'reservation_stripe_charge_id', true ) ?: get_post_meta( $reservation_id, 'stripe_charge_id', true ) ) );

		if ( 'booked' === $reservation_status || $invoice_paid || ( 'cancelled' === $reservation_status && ( $upfront_payment > 0 || '' !== $stripe_id ) ) ) {
			$paid_amount = $upfront_payment > 0 ? $upfront_payment : $total_price;
			if ( $paid_amount > 0 ) {
				$pay_desc        = sprintf( 'Website Payment (Reservation #%d%s)', $reservation_id, '' !== $stripe_id ? ', ' . $stripe_id : '' );
				$invoice_items[] = array(
					'type'        => 'payment',
					'description' => self::truncate_str( $pay_desc, 250 ),
					'amount'      => round( $paid_amount, 2 ),
				);
			}
		}

		// 6. Recorded Refunds (negative payment item in Beds24 API v2 offsets original payment).
		$refund_amount = max(
			round( (float) get_post_meta( $reservation_id, '_booking_refund_amount', true ), 2 ),
			round( (float) get_post_meta( $reservation_id, '_channel_sync_refunded_total', true ), 2 ),
			round( (float) get_post_meta( $reservation_id, '_ga4_refunded_total', true ), 2 )
		);
		if ( $refund_amount > 0 && $paid_amount > 0 ) {
			$effective_refund = min( $refund_amount, $paid_amount );
			$invoice_items[]  = array(
				'type'        => 'payment',
				'description' => sprintf( 'Refund Issued (Reservation #%d)', $reservation_id ),
				'amount'      => -round( $effective_refund, 2 ),
			);
			$refund_amount = $effective_refund;
		} else {
			$refund_amount = 0.0;
		}

		// Build human-readable rateDescription summary including daily prices.
		$rate_parts = array( sprintf( '%s (%d night%s)', $res_type, $nights_count, 1 === $nights_count ? '' : 's' ) );
		if ( ! empty( $daily_rates ) ) {
			$day_strs = array();
			foreach ( array_slice( $daily_rates, 0, 31, true ) as $d_key => $d_val ) {
				$day_strs[] = sprintf( '%s: $%0.2f', $d_key, $d_val );
			}
			if ( count( $daily_rates ) > 31 ) {
				$day_strs[] = sprintf( '... +%d more nights', count( $daily_rates ) - 31 );
			}
			$rate_parts[] = implode( ', ', $day_strs );
		}
		if ( '' !== $cancel_policy_name ) {
			$rate_parts[] = 'Policy: ' . $cancel_policy_name;
		}
		if ( '' !== $discount_code ) {
			$rate_parts[] = 'Promo: ' . $discount_code;
		}

		$charge_items  = array_values( array_filter( $invoice_items, static fn( $item ) => 'charge' === ( $item['type'] ?? '' ) ) );
		$payment_items = array_values( array_filter( $invoice_items, static fn( $item ) => 'payment' === ( $item['type'] ?? '' ) ) );

		return array(
			'total_price'      => round( $total_price, 2 ),
			'taxes'            => $taxes,
			'security_deposit' => $security_deposit,
			'paid_amount'      => round( $paid_amount, 2 ),
			'refund_amount'    => round( $refund_amount, 2 ),
			'charge_items'     => $charge_items,
			'payment_items'    => $payment_items,
			'invoice_items'    => $invoice_items,
			'rate_description' => implode( ' | ', $rate_parts ),
		);
	}

	/**
	 * Extract newly created charge and payment invoiceItem IDs from a Beds24 POST /bookings response.
	 *
	 * @param array<int|string, mixed> $raw_response Decoded Beds24 multiplePostResponse JSON array.
	 * @return array{charges: int[], payments: int[]}
	 */
	private function extract_created_invoice_item_ids( array $raw_response ): array {
		$first   = ( isset( $raw_response[0] ) && is_array( $raw_response[0] ) ) ? $raw_response[0] : $raw_response;
		$items   = isset( $first['new']['invoiceItems'] ) && is_array( $first['new']['invoiceItems'] ) ? $first['new']['invoiceItems'] : array();
		$charges = array();
		$payments = array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || empty( $item['id'] ) ) {
				continue;
			}
			$id   = (int) $item['id'];
			$type = strtolower( (string) ( $item['type'] ?? '' ) );
			if ( 'payment' === $type ) {
				$payments[] = $id;
			} else {
				$charges[] = $id;
			}
		}

		return array(
			'charges'  => $charges,
			'payments' => $payments,
		);
	}

	/**
	 * Fetch live Beds24 invoiceItem IDs grouped by type for an existing booking (used when reconciling
	 * bookings that were pushed before item-ID tracking existed or during forced admin re-sync).
	 *
	 * @param int $beds24_booking_id Beds24 booking ID.
	 * @return array{charges: int[], payments: int[]}
	 */
	private function fetch_live_beds24_invoice_item_ids( int $beds24_booking_id ): array {
		$out = array(
			'charges'  => array(),
			'payments' => array(),
		);
		if ( $beds24_booking_id <= 0 ) {
			return $out;
		}

		$adapter = new Homey_Channel_Sync_Beds24_Adapter();
		$res     = $adapter->get_bookings(
			array(
				'id'                  => $beds24_booking_id,
				'includeInvoiceItems' => 'true',
				'includeInfoItems'    => 'false',
			)
		);
		if ( empty( $res['success'] ) || empty( $res['bookings'][0]['invoiceItems'] ) || ! is_array( $res['bookings'][0]['invoiceItems'] ) ) {
			return $out;
		}

		foreach ( $res['bookings'][0]['invoiceItems'] as $item ) {
			if ( ! is_array( $item ) || empty( $item['id'] ) ) {
				continue;
			}
			// Skip items locked inside an issued invoice (`invoiceId` non-null) since Beds24 refuses deleting locked invoice items.
			if ( isset( $item['invoiceId'] ) && null !== $item['invoiceId'] && '' !== (string) $item['invoiceId'] ) {
				continue;
			}
			$id   = (int) $item['id'];
			$type = strtolower( (string) ( $item['type'] ?? '' ) );
			if ( 'payment' === $type ) {
				$out['payments'][] = $id;
			} else {
				$out['charges'][] = $id;
			}
		}

		return $out;
	}

	/**
	 * AJAX handler: Force-resync a single local Homey direct reservation to Beds24 (status, notes, dates, and deduplicated invoiceItems).
	 */
	public function ajax_force_push_reservation(): void {
		check_ajax_referer( 'ejames_channel_sync_reservations_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Unauthorized permissions context.', 'ejames-channel-sync-homey' ) ) );
		}

		$reservation_id = isset( $_POST['reservation_id'] ) ? absint( wp_unslash( $_POST['reservation_id'] ) ) : 0;
		if ( $reservation_id <= 0 || self::is_external_beds24_reservation( $reservation_id ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Only direct website reservations can be pushed to Beds24.', 'ejames-channel-sync-homey' ) ) );
		}

		$result = $this->maybe_push_reservation_to_channel( $reservation_id, true );
		if ( ! empty( $result['success'] ) ) {
			wp_send_json_success(
				array(
					'booking_id' => (int) ( $result['booking_id'] ?? 0 ),
					'message'    => sprintf(
						/* translators: 1: Homey reservation ID, 2: Beds24 booking ID */
						esc_html__( 'Reservation #%1$d synced cleanly to Beds24 (#%2$d).', 'ejames-channel-sync-homey' ),
						$reservation_id,
						(int) ( $result['booking_id'] ?? 0 )
					),
				)
			);
		}

		wp_send_json_error(
			array(
				'message' => (string) ( $result['error'] ?? $result['reason'] ?? esc_html__( 'Failed to sync reservation to Beds24.', 'ejames-channel-sync-homey' ) ),
			)
		);
	}

	/**
	 * Resolve the night-by-night rate map (`YYYY-MM-DD => float`) for a listing stay window.
	 *
	 * Reads synced `homey_custom_period` first, falling back to `_homey_sync_daily_rates`,
	 * weekend price rules, and base listing `homey_night_price` / `reservation_meta['price_per_night']`.
	 *
	 * @param int                  $listing_id Listing ID.
	 * @param string               $check_in   Check-in YYYY-MM-DD.
	 * @param string               $departure  Exclusive departure YYYY-MM-DD.
	 * @param array<string, mixed> $res_meta   Reservation meta array.
	 * @return array<string, float> Map of `YYYY-MM-DD => nightly_rate`.
	 */
	private function resolve_daily_rates_for_stay( int $listing_id, string $check_in, string $departure, array $res_meta ): array {
		$rates          = array();
		$custom_period  = get_post_meta( $listing_id, 'homey_custom_period', true );
		$synced_daily   = get_post_meta( $listing_id, '_homey_sync_daily_rates', true );
		$base_night     = (float) ( get_post_meta( $listing_id, 'homey_night_price', true ) ?: ( $res_meta['price_per_night'] ?? 0.0 ) );
		$weekend_price  = (float) get_post_meta( $listing_id, 'homey_weekends_price', true );
		$weekend_days   = (string) get_post_meta( $listing_id, 'homey_weekends_days', true );

		try {
			$utc    = new DateTimeZone( 'UTC' );
			$cursor = new DateTime( $check_in . ' 00:00:00', $utc );
			$end    = new DateTime( $departure . ' 00:00:00', $utc );

			while ( $cursor < $end ) {
				$date_str = $cursor->format( 'Y-m-d' );
				$ts       = $cursor->getTimestamp();
				$price    = 0.0;

				if ( is_array( $custom_period ) && isset( $custom_period[ $ts ]['night_price'] ) && (float) $custom_period[ $ts ]['night_price'] > 0 ) {
					$price = (float) $custom_period[ $ts ]['night_price'];
				} elseif ( is_array( $synced_daily ) && isset( $synced_daily[ $date_str ] ) && (float) $synced_daily[ $date_str ] > 0 ) {
					$price = (float) $synced_daily[ $date_str ];
				} else {
					$price = $base_night;
					if ( $weekend_price > 0 && '' !== $weekend_days ) {
						$dow = (int) $cursor->format( 'N' ); // 1=Mon .. 7=Sun
						if (
							( 'sat_sun' === $weekend_days && ( 6 === $dow || 7 === $dow ) )
							|| ( 'fri_sat' === $weekend_days && ( 5 === $dow || 6 === $dow ) )
							|| ( 'fri_sat_sun' === $weekend_days && $dow >= 5 )
						) {
							$price = $weekend_price;
						}
					}
				}

				if ( $price > 0 ) {
					$rates[ $date_str ] = round( $price, 2 );
				}

				$cursor->modify( '+1 day' );
			}
		} catch ( Exception $e ) {
			return array();
		}

		return $rates;
	}

	/**
	 * Resolve a clean Beds24 `refererEditable` source label (website domain or Agentic channel).
	 *
	 * @param string $agentic_channel Optional `_rr_agentic_channel` meta value.
	 * @return string
	 */
	private function resolve_referer_label( string $agentic_channel ): string {
		if ( 'google_ucp' === $agentic_channel ) {
			return 'Google UCP';
		}
		if ( 'chatgpt_acp' === $agentic_channel ) {
			return 'ChatGPT ACP';
		}
		if ( 'mcp_mpp' === $agentic_channel ) {
			return 'MCP / Stripe MPP';
		}
		if ( '' !== $agentic_channel ) {
			return $agentic_channel;
		}

		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		return is_string( $host ) && '' !== $host ? $host : 'Direct Website';
	}

	/**
	 * Sum payment amounts from inbound Beds24 invoiceItems array.
	 *
	 * @param mixed $invoice_items Raw invoiceItems array.
	 * @return float Total net payments received.
	 */
	private static function sum_inbound_payments( mixed $invoice_items ): float {
		if ( ! is_array( $invoice_items ) ) {
			return 0.0;
		}

		$paid = 0.0;
		foreach ( $invoice_items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			if ( 'payment' === strtolower( (string) ( $item['type'] ?? '' ) ) ) {
				$amt   = (float) ( $item['amount'] ?? 0.0 );
				$paid += $amt;
			}
		}

		return max( 0.0, round( $paid, 2 ) );
	}

	/**
	 * Normalize a date string into strict `YYYY-MM-DD` format or empty string if invalid.
	 *
	 * @param string $raw Raw date string.
	 * @return string
	 */
	private static function normalize_iso_date( string $raw ): string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '';
		}
		if ( preg_match( '/^(\d{4}-\d{2}-\d{2})/', $raw, $m ) ) {
			return $m[1];
		}

		try {
			$dt = new DateTimeImmutable( $raw, new DateTimeZone( 'UTC' ) );
			return $dt->format( 'Y-m-d' );
		} catch ( Exception $e ) {
			return '';
		}
	}

	/**
	 * Calculate nights between two YYYY-MM-DD dates in UTC.
	 *
	 * @param string $start_date Start date YYYY-MM-DD.
	 * @param string $end_date   End date YYYY-MM-DD (exclusive).
	 * @return int Number of nights (minimum 1).
	 */
	private static function calculate_nights( string $start_date, string $end_date ): int {
		try {
			$utc   = new DateTimeZone( 'UTC' );
			$start = new DateTimeImmutable( $start_date . ' 00:00:00', $utc );
			$end   = new DateTimeImmutable( $end_date . ' 00:00:00', $utc );
			$days  = (int) $start->diff( $end )->format( '%r%a' );
			return max( 1, $days );
		} catch ( Exception $e ) {
			return 1;
		}
	}

	/**
	 * Safely truncate a UTF-8 string to Beds24 API field maxLength constraints.
	 *
	 * @param string $str        Input string.
	 * @param int    $max_length Max character length.
	 * @return string
	 */
	private static function truncate_str( string $str, int $max_length ): string {
		$str = trim( $str );
		if ( strlen( $str ) <= $max_length ) {
			return $str;
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $str, 0, $max_length ) : substr( $str, 0, $max_length );
	}

	/**
	 * Parse a Beds24 ISO-8601 UTC timestamp (e.g. `2026-10-25T20:37:41Z`) into WordPress post_date and post_date_gmt strings.
	 *
	 * @param string $raw Raw Beds24 timestamp string.
	 * @return array{iso_utc: string, gmt_mysql: string, local_mysql: string}|null
	 */
	public static function parse_beds24_utc_datetime( string $raw ): ?array {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return null;
		}

		try {
			$utc       = new DateTimeZone( 'UTC' );
			$dt        = new DateTimeImmutable( $raw, $utc );
			$dt_utc    = $dt->setTimezone( $utc );
			$gmt_mysql = $dt_utc->format( 'Y-m-d H:i:s' );
			$local     = function_exists( 'get_date_from_gmt' ) ? get_date_from_gmt( $gmt_mysql, 'Y-m-d H:i:s' ) : $gmt_mysql;

			return array(
				'iso_utc'     => $dt_utc->format( 'Y-m-d\TH:i:s\Z' ),
				'gmt_mysql'   => $gmt_mysql,
				'local_mysql' => $local,
			);
		} catch ( Exception $e ) {
			return null;
		}
	}

	/**
	 * Format a clean display label for a synced reservation's channel source.
	 *
	 * @param string $origin  Origin (`beds24` or `homey`).
	 * @param string $referer Beds24 referer label (e.g. `Expedia`, `Booking.com`, `Airbnb`).
	 * @param string $channel Beds24 channel slug (e.g. `expedia`, `booking`, `airbnb`).
	 * @return string
	 */
	public static function format_channel_label( string $origin, string $referer = '', string $channel = '' ): string {
		if ( 'homey' === $origin ) {
			return __( 'Direct → Beds24', 'ejames-channel-sync-homey' );
		}

		$referer = trim( $referer );
		if ( '' !== $referer ) {
			return $referer;
		}

		$channel_map = array(
			'airbnb'             => 'Airbnb',
			'booking'            => 'Booking.com',
			'expedia'            => 'Expedia',
			'vrbo'               => 'Vrbo',
			'agoda'              => 'Agoda',
			'tripadvisorrentals' => 'TripAdvisor',
			'trivagocom'         => 'Trivago',
			'googleads'          => 'Google Hotels',
			'direct'             => 'Beds24 Direct',
		);

		$lower = strtolower( trim( $channel ) );
		if ( isset( $channel_map[ $lower ] ) ) {
			return $channel_map[ $lower ];
		}

		return '' !== $channel ? ucfirst( $channel ) : 'Beds24';
	}

	/**
	 * Enqueue frontend Host/Admin Dashboard UI overlays displaying Channel & Beds24 Booking ID badges,
	 * imported guest contact details, and local browser timestamps on Homey's Reservations list & detail pages.
	 *
	 * Strictly gated to authenticated administrators and listing owners with zero theme file edits.
	 */
	public function enqueue_dashboard_reservation_badges(): void {
		if ( is_admin() || ! is_user_logged_in() ) {
			return;
		}

		$is_reservations_page = (
			is_page_template( 'template/dashboard-reservations.php' )
			|| is_page_template( 'template/dashboard-reservations2.php' )
			|| is_page_template( 'template/dashboard.php' )
			|| isset( $_GET['reservation_detail'] )
		);

		if ( ! $is_reservations_page ) {
			return;
		}

		$current_user_id = get_current_user_id();
		$is_admin_user   = current_user_can( 'manage_options' );
		$detail_res_id   = isset( $_GET['reservation_detail'] ) ? absint( wp_unslash( $_GET['reservation_detail'] ) ) : 0;

		$reservation_map = array();

		if ( $detail_res_id > 0 ) {
			$entry = $this->build_dashboard_badge_record( $detail_res_id, $current_user_id, $is_admin_user, true );
			if ( null !== $entry ) {
				$reservation_map[ (string) $detail_res_id ] = $entry;
			}
		} else {
			// Load recent synced reservations visible to this admin or host (capped cleanly for fast rendering).
			$query_args = array(
				'post_type'              => 'homey_reservation',
				'post_status'            => 'any',
				'posts_per_page'         => 500,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'meta_query'             => array(
					array(
						'key'     => '_beds24_booking_id',
						'value'   => '',
						'compare' => '!=',
					),
				),
			);

			if ( ! $is_admin_user ) {
				$query_args['meta_query'][] = array(
					'key'     => 'listing_owner',
					'value'   => $current_user_id,
					'compare' => '=',
				);
			}

			$synced_ids = get_posts( $query_args );
			foreach ( $synced_ids as $rid ) {
				$entry = $this->build_dashboard_badge_record( (int) $rid, $current_user_id, $is_admin_user, false );
				if ( null !== $entry ) {
					$reservation_map[ (string) $rid ] = $entry;
				}
			}
		}

		if ( empty( $reservation_map ) ) {
			return;
		}

		$css = "
			.homey-cs-res-badge-wrap {
				display: flex;
				flex-direction: column;
				gap: 3px;
				margin-top: 4px;
			}
			.homey-cs-channel-badge {
				display: inline-flex;
				align-items: center;
				gap: 4px;
				width: fit-content;
				max-width: 175px;
				padding: 2px 7px;
				border-radius: 4px;
				font-size: 10px;
				font-weight: 700;
				line-height: 1.35;
				letter-spacing: 0.01em;
				background: #eff6ff;
				color: #1d4ed8;
				border: 1px solid #bfdbfe;
				white-space: nowrap;
				overflow: hidden;
				text-overflow: ellipsis;
			}
			.homey-cs-channel-badge.homey-cs-ch-airbnb { background: #fff1f2; color: #be123c; border-color: #fecdd3; }
			.homey-cs-channel-badge.homey-cs-ch-booking { background: #eff6ff; color: #1e40af; border-color: #bfdbfe; }
			.homey-cs-channel-badge.homey-cs-ch-expedia { background: #fefce8; color: #a16207; border-color: #fde68a; }
			.homey-cs-channel-badge.homey-cs-ch-vrbo { background: #f0f9ff; color: #0369a1; border-color: #bae6fd; }
			.homey-cs-channel-badge.homey-cs-ch-homey { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
			.homey-cs-channel-badge.homey-cs-ch-black { background: #f1f5f9; color: #334155; border-color: #cbd5e1; }
			.homey-cs-res-guest-sub {
				font-size: 11px;
				color: #475569;
				font-weight: 500;
				line-height: 1.25;
			}
			.homey-cs-detail-channel-pill {
				display: inline-flex;
				align-items: center;
				gap: 6px;
				margin-left: 8px;
				padding: 3px 10px;
				border-radius: 999px;
				font-size: 12px;
				font-weight: 600;
				vertical-align: middle;
			}
			.homey-cs-detail-meta-bar {
				margin-top: 8px;
				padding: 10px 14px;
				background: #f8fafc;
				border: 1px solid #e2e8f0;
				border-left: 3px solid #2563eb;
				border-radius: 4px;
				font-size: 12px;
				color: #334155;
				display: flex;
				flex-wrap: wrap;
				gap: 14px;
			}
			.homey-cs-external-notice {
				margin-top: 8px;
				padding: 9px 14px;
				background: #fffbeb;
				border: 1px solid #fde68a;
				border-left: 3px solid #d97706;
				border-radius: 4px;
				font-size: 12px;
				color: #92400e;
			}
			.homey-cs-btn-disabled,
			.homey-cs-btn-disabled:hover,
			.homey-cs-btn-disabled:focus {
				opacity: 0.45 !important;
				cursor: not-allowed !important;
				filter: grayscale(40%);
				box-shadow: none !important;
				text-decoration: none !important;
			}
		";
		wp_register_style( 'homey-cs-dashboard-badges-style', false );
		wp_enqueue_style( 'homey-cs-dashboard-badges-style' );
		wp_add_inline_style( 'homey-cs-dashboard-badges-style', $css );

		$i18n = array(
			'beds24Id'        => __( 'Beds24 ID', 'ejames-channel-sync-homey' ),
			'source'          => __( 'Source', 'ejames-channel-sync-homey' ),
			'bookedLocal'     => __( 'Booked', 'ejames-channel-sync-homey' ),
			'notProvided'     => __( 'Not provided by channel', 'ejames-channel-sync-homey' ),
			'externalTooltip' => __( 'Managed in Beds24 — edit, modify, cancel, or refund this booking directly in Beds24.', 'ejames-channel-sync-homey' ),
			'externalNotice'  => __( 'External Beds24 reservation: cancellations, refunds, date modifications, and direct-booking edits are disabled here and must be managed in Beds24 or the originating channel.', 'ejames-channel-sync-homey' ),
			'resyncBtn'       => __( 'Re-sync to Beds24', 'ejames-channel-sync-homey' ),
			'resyncing'       => __( 'Syncing…', 'ejames-channel-sync-homey' ),
			'ajaxUrl'         => $is_admin_user ? admin_url( 'admin-ajax.php' ) : '',
			'resyncNonce'     => $is_admin_user ? wp_create_nonce( 'ejames_channel_sync_reservations_nonce' ) : '',
			'isAdmin'         => $is_admin_user,
		);

		$js = "
			(function($) {
				var syncMap = window.homeyChannelSyncReservations || {};
				var i18n = window.homeyChannelSyncResI18n || {};

				function formatLocalDate(isoUtc) {
					if (!isoUtc) return null;
					var dt = new Date(isoUtc);
					if (isNaN(dt.getTime())) return null;
					try {
						var dateStr = dt.toLocaleDateString(undefined, { year: 'numeric', month: '2-digit', day: '2-digit' });
						var isoYmd = dt.getFullYear() + '-' + String(dt.getMonth() + 1).padStart(2, '0') + '-' + String(dt.getDate()).padStart(2, '0');
						var timeStr = dt.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' });
						var fullStr = dt.toLocaleString(undefined, { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', timeZoneName: 'short' });
						return { date: isoYmd, localeDate: dateStr, time: timeStr, full: fullStr };
					} catch (e) {
						return null;
					}
				}

				function badgeClass(item) {
					if (item.origin === 'homey') return 'homey-cs-ch-homey';
					if (item.beds24_status === 'black') return 'homey-cs-ch-black';
					var ch = String(item.channel || item.label || '').toLowerCase();
					if (ch.indexOf('airbnb') !== -1) return 'homey-cs-ch-airbnb';
					if (ch.indexOf('booking') !== -1) return 'homey-cs-ch-booking';
					if (ch.indexOf('expedia') !== -1) return 'homey-cs-ch-expedia';
					if (ch.indexOf('vrbo') !== -1) return 'homey-cs-ch-vrbo';
					return '';
				}

				$(document).ready(function() {
					// 1. Enhance Reservations List table rows
					$('.dashboard-reservation-table tbody tr').each(function() {
						var \$row = $(this);
						var \$idCell = \$row.find('td').eq(1);
						if (!\$idCell.length) return;

						var idMatch = \$idCell.text().match(/#(\d+)/);
						if (!idMatch) return;
						var resId = idMatch[1];
						var info = syncMap[resId];
						if (!info) return;

						if (!\$idCell.find('.homey-cs-res-badge-wrap').length) {
							var \$wrap = $('<div class=\"homey-cs-res-badge-wrap\"></div>');
							var badgeText = info.label + ' · #' + info.beds24_id;
							var \$badge = $('<span class=\"homey-cs-channel-badge\"></span>')
								.addClass(badgeClass(info))
								.attr('title', badgeText)
								.text(badgeText);
							\$wrap.append(\$badge);

							if (info.guest_name) {
								\$wrap.append($('<span class=\"homey-cs-res-guest-sub\"></span>').text(info.guest_name));
							}
							\$idCell.append(\$wrap);
						}

						// Ensure row booking Date cell renders in viewer's browser local timezone
						if (info.booking_time_utc) {
							var \$dateCell = \$row.find('td').eq(3);
							var \$dtBlock = \$dateCell.find('.rr-local-datetime-block');
							var fmt = formatLocalDate(info.booking_time_utc);
							if (fmt) {
								if (\$dtBlock.length) {
									\$dtBlock.attr('data-rr-utc', info.booking_time_utc).attr('title', fmt.full).attr('data-rr-localized', '1');
									\$dtBlock.find('.rr-msg-local-date').text(fmt.date);
									\$dtBlock.find('.rr-msg-local-time').text(fmt.time);
								} else if (\$dateCell.length) {
									\$dateCell.attr('title', fmt.full).html(
										$('<span></span>').text(fmt.date).prop('outerHTML') + '<br>' +
										$('<span></span>').text(fmt.time).prop('outerHTML')
									);
								}
							}
						}
					});

					// 2. Enhance Reservation Details page
					var detailId = $('#resrv_id').val();
					if (detailId && syncMap[String(detailId)]) {
						var d = syncMap[String(detailId)];
						var \$title = $('.block-head .block-left h2.title').first();
						if (\$title.length && !\$title.find('.homey-cs-detail-channel-pill').length) {
							var pillText = d.label + ' · ' + (i18n.beds24Id || 'Beds24 ID') + ' #' + d.beds24_id;
							var \$pill = $('<span class=\"homey-cs-channel-badge homey-cs-detail-channel-pill\"></span>')
								.addClass(badgeClass(d))
								.text(pillText);
							\$title.append(\$pill);
						}

						// Format detail booking timestamp in local timezone
						var fmtDetail = formatLocalDate(d.booking_time_utc);
						if (fmtDetail) {
							var \$detailDt = $('.block-section .rr-local-datetime-block').first();
							if (\$detailDt.length) {
								\$detailDt.attr('data-rr-utc', d.booking_time_utc).attr('title', fmtDetail.full).attr('data-rr-localized', '1');
								\$detailDt.find('.rr-msg-local-date').text(fmtDetail.date);
								\$detailDt.find('.rr-msg-local-time').text(fmtDetail.time);
							}
						}

						// Inject summary metadata bar under block-head
						if (!$('.homey-cs-detail-meta-bar').length && $('.block-head').length) {
							var \$bar = $('<div class=\"homey-cs-detail-meta-bar\"></div>');
							\$bar.append($('<span></span>').html('<strong>' + $('<div>').text(i18n.source || 'Source').html() + ':</strong> ' + $('<div>').text(d.label).html()));
							\$bar.append($('<span></span>').html('<strong>' + $('<div>').text(i18n.beds24Id || 'Beds24 ID').html() + ':</strong> #' + $('<div>').text(String(d.beds24_id)).html()));
							if (fmtDetail) {
								\$bar.append($('<span></span>').html('<strong>' + $('<div>').text(i18n.bookedLocal || 'Booked').html() + ':</strong> ' + $('<div>').text(fmtDetail.full).html()));
							}
							if (d.origin === 'homey' && i18n.isAdmin && i18n.ajaxUrl && i18n.resyncNonce) {
								var \$syncBtn = $('<button type=\"button\" class=\"button\" style=\"margin-left:auto; padding:2px 10px; font-size:11px; border:1px solid #93c5fd; background:#eff6ff; color:#1d4ed8; border-radius:4px; cursor:pointer; font-weight:600;\"></button>')
									.text('🔄 ' + (i18n.resyncBtn || 'Re-sync to Beds24'));
								\$syncBtn.on('click', function() {
									var \$b = $(this);
									\$b.prop('disabled', true).text(i18n.resyncing || 'Syncing…');
									$.post(i18n.ajaxUrl, {
										action: 'ejames_channel_sync_force_push_reservation',
										security: i18n.resyncNonce,
										reservation_id: detailId
									}, function(resp) {
										\$b.prop('disabled', false);
										if (resp && resp.success) {
											\$b.text('✔ ' + (resp.data && resp.data.message ? resp.data.message : 'Synced!'));
										} else {
											\$b.text('⚠ ' + (resp && resp.data && resp.data.message ? resp.data.message : 'Sync failed'));
										}
									}).fail(function() {
										\$b.prop('disabled', false).text('⚠ Sync error');
									});
								});
								\$bar.append(\$syncBtn);
							}
							$('.block-head').first().after(\$bar);
						}

						// For Beds24-originated bookings (where Homey listing_renter=0), fill blank From / Renter Detail / GUEST INFO fields
						// and disable direct-booking-only action buttons (cancel, refund, modify dates, delete, etc.).
						if (d.origin === 'beds24') {
							var externalTip = i18n.externalTooltip || 'Managed in Beds24 — edit, modify, cancel, or refund this booking directly in Beds24.';

							if (!$('.homey-cs-external-notice').length && $('.homey-cs-detail-meta-bar').length) {
								$('.homey-cs-detail-meta-bar').first().after(
									$('<div class=\"homey-cs-external-notice\"></div>').text('🔒 ' + (i18n.externalNotice || externalTip))
								);
							}

							function disableExternalControl(\$el) {
								if (!\$el.length || \$el.data('homeyCsLocked')) return;
								\$el.data('homeyCsLocked', true);
								\$el.addClass('homey-cs-btn-disabled')
									.attr('aria-disabled', 'true')
									.attr('title', externalTip)
									.attr('data-original-title', externalTip)
									.removeAttr('data-target')
									.removeAttr('data-id')
									.removeClass('mark-as-paid reservation-delete homey-impact-check-in-btn homey-btn-modify-dates cancel-reservation-btn confirm-reservation confirm-offsite-reservation decline-reservation');

								if (\$el.attr('data-toggle') === 'collapse' || \$el.attr('data-toggle') === 'modal') {
									\$el.removeAttr('data-toggle');
								}
								if (\$el.is('button, input, select, textarea')) {
									\$el.prop('disabled', true);
								}
								if (\$el.is('a')) {
									\$el.attr('href', 'javascript:void(0)').removeAttr('target');
								}
								if (\$el.attr('id') === 'cancel-policy-refund-btn' || \$el.attr('id') === 'cancel-reservation-btn') {
									\$el.attr('data-disabled-id', \$el.attr('id')).removeAttr('id');
								}
								\$el.off('click').on('click', function(ev) {
									ev.preventDefault();
									ev.stopImmediatePropagation();
									return false;
								});
							}

							function lockExternalDetailActions() {
								// Top toolbar: keep only Print and Back to List active; disable all mutation/guest actions.
								$('.block-head .custom-actions').find('button, a').each(function() {
									var \$ctrl = $(this);
									var isPrint = (\$ctrl.attr('onclick') && \$ctrl.attr('onclick').indexOf('print') !== -1) || \$ctrl.find('.homey-icon-print-text').length > 0;
									var isBack = \$ctrl.find('.homey-icon-move-back-interface-essential').length > 0;
									if (isPrint || isBack) {
										return;
									}
									disableExternalControl(\$ctrl);
								});

								// Bottom action bar & right sidebar: disable Cancel/Refund, Policy Refund, Modify Reservation, Decline, Confirm, etc.
								$('.payment-buttons, .dashboard-sidebar').find('button, a.btn, input[type=\"submit\"], input[type=\"button\"]').each(function() {
									disableExternalControl($(this));
								});

								// Keep mutation collapse forms closed and their controls disabled.
								$('#cancel-reservation, #decline-reservation, [id^=\"modify-dates-form-\"], #add-extra-expenses, #add-discount, #review-form').each(function() {
									var \$formWrap = $(this);
									\$formWrap.removeClass('in show').hide();
									\$formWrap.find('button, input, select, textarea').prop('disabled', true);
								});
							}

							lockExternalDetailActions();
							setTimeout(lockExternalDetailActions, 150);

							if (d.guest) {
								var fullName = d.guest_name || '';
								var gEmail = d.guest.email || '';
								var gPhone = d.guest.phone || '';

								// Unwrap broken /author/ avatar link when listing_renter=0 caused Homey to fall back to default admin user
								$('.block-section .block-right > a').each(function() {
									var href = $(this).attr('href') || '';
									if (/\/author\/?$/.test(href)) {
										$(this).replaceWith($(this).contents());
									}
								});

								// Always overwrite From & Renter Detail with real Beds24 guest details (Homey falls back to admin when listing_renter=0)
								$('.block-section .block-right .detail-list li').each(function() {
									var \$li = $(this);
									var strongText = \$li.find('strong').first().text().trim().toLowerCase();

									if (strongText.indexOf('from') === 0 && fullName) {
										\$li.empty().append($('<strong></strong>').text('From: '));
										\$li.append($('<span></span>').text(fullName + ' (' + d.label + ')'));
									} else if (strongText.indexOf('renter detail') === 0 && fullName) {
										\$li.empty().append($('<strong></strong>').text('Renter Detail: '));
										\$li.append(document.createTextNode(fullName));
										if (gPhone) {
											\$li.append(document.createTextNode(' '));
											\$li.append($('<a></a>').attr('href', 'tel:' + gPhone).text(gPhone));
										}
									}
								});

								// Always overwrite GUEST INFO (Name, Email, Phone Number) with real Beds24 guest details
								$('.detail-list-2-cols li').each(function() {
									var \$li = $(this);
									var rawLabel = \$li.clone().children().remove().end().text().trim().toLowerCase();
									var \$val = \$li.find('strong').first();
									if (!\$val.length) return;

									if (rawLabel.indexOf('name') === 0 && fullName) {
										\$val.text(fullName);
									} else if (rawLabel.indexOf('email') === 0) {
										if (gEmail) {
											\$val.empty().append($('<a></a>').attr('href', 'mailto:' + gEmail).text(gEmail));
										} else {
											\$val.text(i18n.notProvided || 'Not provided by channel');
										}
									} else if (rawLabel.indexOf('phone') === 0) {
										if (gPhone) {
											\$val.empty().append($('<a></a>').attr('href', 'tel:' + gPhone).text(gPhone));
										} else {
											\$val.text(i18n.notProvided || 'Not provided by channel');
										}
									}
								});
							}
						}
					}
				});
			})(jQuery);
		";

		wp_register_script( 'homey-cs-dashboard-badges-script', '', array( 'jquery' ), false, true );
		wp_enqueue_script( 'homey-cs-dashboard-badges-script' );
		wp_add_inline_script(
			'homey-cs-dashboard-badges-script',
			'window.homeyChannelSyncReservations = ' . wp_json_encode( $reservation_map ) . ';' .
			'window.homeyChannelSyncResI18n = ' . wp_json_encode( $i18n ) . ';',
			'before'
		);
		wp_add_inline_script( 'homey-cs-dashboard-badges-script', $js );
	}

	/**
	 * Build a safe, authorized badge & guest-info payload for a single synced reservation.
	 *
	 * @param int  $reservation_id  Homey reservation post ID.
	 * @param int  $current_user_id Logged-in user ID.
	 * @param bool $is_admin_user   Whether user has manage_options.
	 * @param bool $include_pii     Whether to include guest email/phone (Detail view only).
	 * @return array<string, mixed>|null
	 */
	private function build_dashboard_badge_record( int $reservation_id, int $current_user_id, bool $is_admin_user, bool $include_pii ): ?array {
		$beds24_id = (int) get_post_meta( $reservation_id, '_beds24_booking_id', true );
		if ( $beds24_id <= 0 ) {
			return null;
		}

		$owner_id = (int) get_post_meta( $reservation_id, 'listing_owner', true );
		if ( ! $is_admin_user && $owner_id !== $current_user_id ) {
			return null;
		}

		$origin        = (string) get_post_meta( $reservation_id, '_channel_sync_origin', true );
		$channel       = (string) get_post_meta( $reservation_id, '_beds24_channel', true );
		$referer       = (string) get_post_meta( $reservation_id, '_beds24_referer', true );
		$beds24_status = (string) get_post_meta( $reservation_id, '_beds24_status', true );
		$guest_meta    = get_post_meta( $reservation_id, '_channel_sync_guest_meta', true );
		$guest_meta    = is_array( $guest_meta ) ? $guest_meta : array();

		$guest_name = trim( (string) ( $guest_meta['first_name'] ?? '' ) . ' ' . (string) ( $guest_meta['last_name'] ?? '' ) );
		if ( '' === $guest_name && 'homey' === $origin ) {
			$g          = $this->resolve_guest_details( $reservation_id );
			$guest_name = trim( $g['first_name'] . ' ' . $g['last_name'] );
		}

		$booking_time_utc = (string) get_post_meta( $reservation_id, '_beds24_booking_time_utc', true );
		if ( '' === $booking_time_utc ) {
			$post = get_post( $reservation_id );
			if ( $post && ! empty( $post->post_date_gmt ) && '0000-00-00 00:00:00' !== $post->post_date_gmt ) {
				$parsed           = self::parse_beds24_utc_datetime( $post->post_date_gmt );
				$booking_time_utc = $parsed ? $parsed['iso_utc'] : '';
			}
		}

		$record = array(
			'id'               => $reservation_id,
			'origin'           => '' !== $origin ? $origin : 'beds24',
			'beds24_id'        => $beds24_id,
			'channel'          => $channel,
			'referer'          => $referer,
			'label'            => self::format_channel_label( '' !== $origin ? $origin : 'beds24', $referer, $channel ),
			'beds24_status'    => $beds24_status,
			'guest_name'       => $guest_name,
			'booking_time_utc' => $booking_time_utc,
		);

		if ( $include_pii ) {
			$record['guest'] = array(
				'first_name' => (string) ( $guest_meta['first_name'] ?? '' ),
				'last_name'  => (string) ( $guest_meta['last_name'] ?? '' ),
				'email'      => (string) ( $guest_meta['email'] ?? '' ),
				'phone'      => (string) ( $guest_meta['phone'] ?? '' ),
			);
		}

		return $record;
	}

	/**
	 * List of Homey / child-theme / extension AJAX actions that mutate direct website reservations
	 * and must be blocked for externally imported Beds24 bookings.
	 *
	 * @return string[]
	 */
	public static function get_guarded_external_ajax_actions(): array {
		return array(
			'homey_cancelled_reservation',
			'homey_cancelled_reservation_policy',
			'homey_cancelled_hourly_reservation',
			'homey_decline_reservation',
			'homey_confirm_reservation',
			'homey_confirm_offsite_reservation',
			'homey_reservation_del',
			'homey_reservation_mark_paid',
			'homey_save_extra_expenses',
			'homey_remove_extra_expense',
			'homey_save_discounts',
			'homey_remove_discount',
			'homey_check_date_conflict',
			'homey_process_date_modification',
			'homey_impact_check_in_ajax',
		);
	}

	/**
	 * Determine whether a local reservation post was imported from Beds24 (external OTA/channel booking)
	 * rather than created directly on the Homey website.
	 *
	 * @param int $reservation_id Homey reservation post ID.
	 * @return bool
	 */
	public static function is_external_beds24_reservation( int $reservation_id ): bool {
		if ( $reservation_id <= 0 ) {
			return false;
		}

		$origin    = (string) get_post_meta( $reservation_id, '_channel_sync_origin', true );
		$beds24_id = (int) get_post_meta( $reservation_id, '_beds24_booking_id', true );

		return 'beds24' === $origin && $beds24_id > 0;
	}

	/**
	 * Extract a reservation ID from a Homey/extension AJAX POST payload across known parameter conventions.
	 *
	 * @param array<string, mixed> $request_data Raw request array (e.g. $_POST).
	 * @return int
	 */
	public static function extract_reservation_id_from_request( array $request_data ): int {
		foreach ( array( 'reservation_id', 'reservationID', 'resrv_id', 'reservation_no', 'id' ) as $key ) {
			if ( isset( $request_data[ $key ] ) && is_numeric( $request_data[ $key ] ) && (int) $request_data[ $key ] > 0 ) {
				return (int) $request_data[ $key ];
			}
		}
		return 0;
	}

	/**
	 * Server-side AJAX guard blocking direct-booking mutations (cancel, refund, modify dates, delete, etc.)
	 * when the target reservation is an externally imported Beds24 booking.
	 */
	public function guard_imported_beds24_reservation_ajax(): void {
		$reservation_id = self::extract_reservation_id_from_request( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only origin check before target action executes.
		if ( ! self::is_external_beds24_reservation( $reservation_id ) ) {
			return;
		}

		$beds24_id = (int) get_post_meta( $reservation_id, '_beds24_booking_id', true );
		$action    = isset( $_REQUEST['action'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['action'] ) ) : 'unknown'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$message   = sprintf(
			/* translators: %d: Beds24 booking ID */
			__( 'This reservation was imported from Beds24 (#%d) and cannot be modified, cancelled, refunded, or deleted here. Please manage it directly in Beds24 or the originating channel.', 'ejames-channel-sync-homey' ),
			$beds24_id
		);

		Homey_Sync_Logger::log(
			'warning',
			sprintf( 'Blocked local AJAX action "%1$s" on externally imported Beds24 Reservation #%2$d (Beds24 ID #%3$d).', $action, $reservation_id, $beds24_id )
		);

		// Emit JSON structure compatible with both Homey (`response.message`/`response.reason`) and WP (`response.data.message`).
		wp_send_json(
			array(
				'success' => false,
				'message' => $message,
				'reason'  => $message,
				'data'    => array( 'message' => $message ),
			)
		);
	}
}
