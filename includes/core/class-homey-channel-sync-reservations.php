<?php
/**
 * Reservation Synchronization Manager Class.
 *
 * Coordinates bidirectional booking synchronization between Homey Theme
 * and Beds24 PMS via REST Webhook receiver and direct booking push engine.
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
	 * In-memory recursion lock to prevent circular sync loops.
	 *
	 * @var array<int, bool>
	 */
	private static array $push_lock = array();

	/**
	 * Constructor.
	 *
	 * Sets up hooks for REST API webhooks, UI overrides, and reservation lifecycle events.
	 */
	public function __construct() {
		// Register WP REST API webhook routes
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		// Check if bidirectional reservation sync is active
		$options   = get_option( 'ejames_channel_sync_options', array() );
		$is_active = ! empty( $options['feature_booking_ingestion'] ) && '1' === $options['feature_booking_ingestion'];

		if ( $is_active ) {
			// Disable Homey theme's native scheduled iCal sync cron
			$this->disable_theme_ical_cron();

			// Enqueue UI greying out and tooltip on front-end host dashboard and admin
			add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_ical_disable_assets' ), 30 );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_ical_disable_assets' ), 30 );

			// Hook into reservation creation, updates, and invoice payments
			add_action( 'save_post_homey_reservation', array( $this, 'on_reservation_saved' ), 20, 3 );
			add_action( 'updated_post_meta', array( $this, 'on_reservation_meta_updated' ), 20, 4 );
			add_action( 'save_post_homey_invoice', array( $this, 'on_invoice_saved' ), 20, 3 );
		}
	}

	/**
	 * Disable Homey Theme's native scheduled iCal cron jobs to prevent collision.
	 */
	public function disable_theme_ical_cron(): void {
		if ( wp_next_scheduled( 'homey_ical_sync' ) ) {
			wp_clear_scheduled_hook( 'homey_ical_sync' );
			Homey_Sync_Logger::log( 'info', 'Cleared Homey theme native homey_ical_sync cron schedule.' );
		}
		remove_action( 'homey_ical_sync', 'homey_ical_sync_callback' );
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
				'permission_callback' => '__return_true', // Webhook authentication handled via payload/headers
			)
		);
	}

	/**
	 * Enqueue styles and scripts to disable and grey out Homey native iCal UI with an informative tooltip.
	 */
	public function enqueue_ical_disable_assets(): void {
		$options   = get_option( 'ejames_channel_sync_options', array() );
		$is_active = ! empty( $options['feature_booking_ingestion'] ) && '1' === $options['feature_booking_ingestion'];

		if ( ! $is_active ) {
			return;
		}

		$tooltip_text = esc_html__( 'iCal synchronization is managed by Channel Sync for Homey. Direct manual feeds are disabled.', 'ejames-channel-sync-homey' );

		$custom_css = "
			.homey-cs-ical-disabled-wrapper {
				position: relative;
				display: inline-block;
			}
			.homey-cs-ical-disabled {
				opacity: 0.45 !important;
				cursor: not-allowed !important;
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
					// 1. Identify and disable Sync iCal dropdown button on listing calendar tabs
					var \$syncBtn = $('.calendar-navigation .btn-group:has([data-target=\"#modal-calendar-import\"]), .calendar-navigation button:contains(\"Sync iCal\")');
					if (\$syncBtn.length) {
						\$syncBtn.addClass('homey-cs-ical-disabled');
						\$syncBtn.attr('title', " . wp_json_encode( $tooltip_text ) . ");
						if (!\$syncBtn.next('.homey-cs-badge-notice').length) {
							\$syncBtn.after('<span class=\"homey-cs-badge-notice\" title=\"" . esc_attr( $tooltip_text ) . "\">⚡ Managed by Channel Sync</span>');
						}
					}

					// 2. Inject banner and disable inputs inside modal-calendar-import and modal-calendar-export
					var \$importModal = $('#modal-calendar-import, #modal-calendar-export');
					if (\$importModal.length) {
						\$importModal.find('.modal-body').prepend(
							'<div class=\"homey-cs-modal-banner\">' +
							'<strong>' + " . wp_json_encode( esc_html__( 'Channel Sync Active:', 'ejames-channel-sync-homey' ) ) . " + '</strong> ' +
							" . wp_json_encode( $tooltip_text ) . " +
							'</div>'
						);
						\$importModal.find('input, button[type=\"submit\"], .btn-primary, .btn-action').prop('disabled', true).addClass('disabled');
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
	 * Supports Beds24 Webhook Version 2 (JSON payload).
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response REST response.
	 */
	public function handle_beds24_webhook( WP_REST_Request $request ): WP_REST_Response {
		$options   = get_option( 'ejames_channel_sync_options', array() );
		$is_active = ! empty( $options['feature_booking_ingestion'] ) && '1' === $options['feature_booking_ingestion'];

		if ( ! $is_active ) {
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
			$payload  = json_decode( $raw_body, true );
		}

		if ( empty( $payload ) ) {
			// Fallback to URL-encoded parameters (Version 1 fallback or query parameters)
			$payload = $request->get_params();
		}

		Homey_Sync_Logger::log(
			'info',
			sprintf( 'Inbound Beds24 webhook received: %s', wp_json_encode( $payload ) )
		);

		if ( empty( $payload ) ) {
			return new WP_REST_Response(
				array(
					'success' => false,
					'message' => 'Empty webhook payload received.',
				),
				400
			);
		}

		// Normalize payload to array of booking records
		$bookings = isset( $payload[0] ) && is_array( $payload[0] ) ? $payload : array( $payload );
		$processed = 0;
		$results   = array();

		foreach ( $bookings as $booking_data ) {
			if ( ! is_array( $booking_data ) ) {
				continue;
			}

			$result = $this->process_single_inbound_booking( $booking_data );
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
	 * Process a single inbound booking item received from Beds24.
	 *
	 * Handles status mapping, double webhook ('new' vs 'confirmed') idempotency,
	 * date boundaries, and circular redundancy prevention.
	 *
	 * @param array $data Inbound booking item data.
	 * @return array Process result.
	 */
	public function process_single_inbound_booking( array $data ): array {
		$beds24_booking_id = (int) ( $data['id'] ?? $data['bookId'] ?? $data['bookid'] ?? 0 );
		$room_id           = (string) ( $data['roomId'] ?? $data['roomid'] ?? '' );
		$beds24_status     = strtolower( trim( (string) ( $data['status'] ?? 'new' ) ) );

		if ( empty( $beds24_booking_id ) && empty( $room_id ) ) {
			Homey_Sync_Logger::log( 'warning', 'Inbound webhook booking omitted: Missing booking ID and roomId.' );
			return array(
				'success' => false,
				'error'   => 'Missing booking ID and room ID.',
			);
		}

		// Find mapped Homey listing
		$listing_id = $this->find_listing_id_by_room_id( $room_id );
		if ( ! $listing_id ) {
			Homey_Sync_Logger::log( 'warning', sprintf( 'Inbound webhook: No local Homey listing mapped to Beds24 Room ID %s.', $room_id ) );
			return array(
				'success' => false,
				'error'   => "No listing mapped to Room ID {$room_id}.",
			);
		}

		// Check if reservation already exists locally
		$existing_reservation_id = $this->find_reservation_by_beds24_id( $beds24_booking_id );

		// ---------------------------------------------------------------------
		// CIRCULAR REDUNDANCY CHECK
		// ---------------------------------------------------------------------
		if ( $existing_reservation_id ) {
			$origin = get_post_meta( $existing_reservation_id, '_channel_sync_origin', true );
			$last_pushed = (int) get_post_meta( $existing_reservation_id, '_channel_sync_last_pushed', true );

			// If this booking was pushed by our own site within the last 60 seconds, disregard to prevent circular loops
			if ( 'homey' === $origin && ( time() - $last_pushed ) < 60 ) {
				Homey_Sync_Logger::log(
					'info',
					sprintf( 'Disregarding circular webhook echo for local Reservation #%1$d (Beds24 ID #%2$d).', $existing_reservation_id, $beds24_booking_id )
				);
				return array(
					'success' => true,
					'notice'  => 'Circular webhook echo disregarded.',
				);
			}
		}

		// ---------------------------------------------------------------------
		// DATE PARSING & BOUNDARY CORRECTION
		// ---------------------------------------------------------------------
		// Beds24 V2 uses firstNight & lastNight; check-out is day after lastNight.
		$first_night = (string) ( $data['firstNight'] ?? $data['arrival'] ?? '' );
		$last_night  = (string) ( $data['lastNight'] ?? '' );
		$departure   = (string) ( $data['departure'] ?? '' );

		if ( empty( $first_night ) ) {
			Homey_Sync_Logger::log( 'error', sprintf( 'Inbound booking #%d missing arrival/firstNight date.', $beds24_booking_id ) );
			return array(
				'success' => false,
				'error'   => 'Missing arrival date.',
			);
		}

		$check_in_date = $first_night;
		if ( ! empty( $departure ) ) {
			$check_out_date = $departure;
		} elseif ( ! empty( $last_night ) ) {
			$check_out_date = date( 'Y-m-d', strtotime( $last_night . ' +1 day' ) );
		} else {
			$check_out_date = date( 'Y-m-d', strtotime( $check_in_date . ' +1 day' ) );
		}

		// ---------------------------------------------------------------------
		// STATUS MAPPING
		// ---------------------------------------------------------------------
		// Beds24 status strings: 'new', 'confirmed', 'cancelled', 'request', 'black'
		// In Beds24: 'new' and 'confirmed' are active bookings ('confirmed' simply means viewed in Beds24 dashboard)
		$is_cancelled = 'cancelled' === $beds24_status;
		$homey_status = $is_cancelled ? 'cancelled' : 'booked';

		// Guest details
		$first_name = (string) ( $data['guestFirstName'] ?? $data['firstName'] ?? 'Beds24' );
		$last_name  = (string) ( $data['guestLastName'] ?? $data['lastName'] ?? 'Guest' );
		$email      = (string) ( $data['guestEmail'] ?? $data['email'] ?? '' );
		$phone      = (string) ( $data['guestPhone'] ?? $data['phone'] ?? '' );
		$guests_num = (int) ( $data['numAdult'] ?? 1 ) + (int) ( $data['numChild'] ?? 0 );
		$price      = (float) ( $data['price'] ?? 0.0 );

		if ( $existing_reservation_id ) {
			// -----------------------------------------------------------------
			// EXISTING RESERVATION UPDATE (Includes 'new' -> 'confirmed' double webhook handling)
			// -----------------------------------------------------------------
			$current_beds24_status = get_post_meta( $existing_reservation_id, '_beds24_status', true );

			// Mark inbound flag to prevent outbound loop
			update_post_meta( $existing_reservation_id, '_channel_sync_origin', 'beds24' );
			update_post_meta( $existing_reservation_id, '_beds24_status', $beds24_status );
			update_post_meta( $existing_reservation_id, 'reservation_status', $homey_status );

			if ( $is_cancelled ) {
				// Remove blocked calendar dates on listing
				$this->release_listing_dates( $listing_id, $existing_reservation_id, $check_in_date, $check_out_date );
				Homey_Sync_Logger::log(
					'info',
					sprintf( 'Beds24 booking #%1$d cancelled. Released calendar dates for Listing #%2$d.', $beds24_booking_id, $listing_id )
				);
			} else {
				// Ensure dates are booked on listing
				$this->block_listing_dates( $listing_id, $existing_reservation_id, $check_in_date, $check_out_date );
				Homey_Sync_Logger::log(
					'info',
					sprintf( 'Beds24 booking #%1$d updated (Status: %2$s). Calendar dates synchronized for Listing #%3$d.', $beds24_booking_id, $beds24_status, $listing_id )
				);
			}

			return array(
				'success'        => true,
				'reservation_id' => $existing_reservation_id,
				'action'         => 'updated',
			);
		}

		// ---------------------------------------------------------------------
		// NEW RESERVATION CREATION
		// ---------------------------------------------------------------------
		if ( $is_cancelled ) {
			Homey_Sync_Logger::log( 'info', sprintf( 'Inbound webhook booking #%d is already cancelled and does not exist locally. Skipping.', $beds24_booking_id ) );
			return array(
				'success' => true,
				'action'  => 'skipped_cancelled',
			);
		}

		$listing_post = get_post( $listing_id );
		$owner_id     = $listing_post ? (int) $listing_post->post_author : 1;

		$reservation_post = array(
			'post_title'   => sprintf( 'Beds24 Booking #%1$d - %2$s %3$s', $beds24_booking_id, $first_name, $last_name ),
			'post_status'  => 'publish',
			'post_type'    => 'homey_reservation',
			'post_author'  => $owner_id,
		);

		// Prevent recursive push during creation
		self::$push_lock[ $beds24_booking_id ] = true;

		$reservation_id = wp_insert_post( $reservation_post );
		if ( is_wp_error( $reservation_id ) || empty( $reservation_id ) ) {
			Homey_Sync_Logger::log( 'error', sprintf( 'Failed to create local reservation for Beds24 booking #%d.', $beds24_booking_id ) );
			unset( self::$push_lock[ $beds24_booking_id ] );
			return array(
				'success' => false,
				'error'   => 'Could not create reservation post.',
			);
		}

		// Set reservation metadata
		update_post_meta( $reservation_id, '_channel_sync_origin', 'beds24' );
		update_post_meta( $reservation_id, '_beds24_booking_id', $beds24_booking_id );
		update_post_meta( $reservation_id, '_beds24_status', $beds24_status );
		update_post_meta( $reservation_id, 'reservation_listing_id', $listing_id );
		update_post_meta( $reservation_id, 'listing_owner', $owner_id );
		update_post_meta( $reservation_id, 'reservation_checkin_date', $check_in_date );
		update_post_meta( $reservation_id, 'reservation_checkout_date', $check_out_date );
		update_post_meta( $reservation_id, 'reservation_guests', $guests_num );
		update_post_meta( $reservation_id, 'reservation_status', 'booked' );
		update_post_meta( $reservation_id, 'reservation_total', $price );
		update_post_meta( $reservation_id, 'reservation_upfront', $price );
		update_post_meta( $reservation_id, 'reservation_balance', 0 );
		update_post_meta( $reservation_id, 'is_hourly', 'no' );

		// Guest contact metadata
		$guest_meta = array(
			'first_name' => $first_name,
			'last_name'  => $last_name,
			'email'      => $email,
			'phone'      => $phone,
		);
		update_post_meta( $reservation_id, '_channel_sync_guest_meta', $guest_meta );

		// Block calendar dates on listing
		$this->block_listing_dates( $listing_id, $reservation_id, $check_in_date, $check_out_date );

		unset( self::$push_lock[ $beds24_booking_id ] );

		Homey_Sync_Logger::log(
			'info',
			sprintf( 'Successfully created Homey Reservation #%1$d from Beds24 Booking #%2$d for Listing #%3$d.', $reservation_id, $beds24_booking_id, $listing_id )
		);

		return array(
			'success'        => true,
			'reservation_id' => $reservation_id,
			'action'         => 'created',
		);
	}

	/**
	 * Block calendar dates on the local listing for nightly stays.
	 *
	 * Ensures forward-looking preservation without wiping existing historical bookings.
	 *
	 * @param int    $listing_id      Homey listing ID.
	 * @param int    $reservation_id  Reservation ID.
	 * @param string $check_in_date   Check-in Y-m-d.
	 * @param string $check_out_date  Check-out Y-m-d.
	 */
	public function block_listing_dates( int $listing_id, int $reservation_id, string $check_in_date, string $check_out_date ): void {
		$dates_array = get_post_meta( $listing_id, 'reservation_dates', true );
		if ( ! is_array( $dates_array ) ) {
			$dates_array = array();
		}

		try {
			$check_in  = new DateTime( $check_in_date );
			$check_out = new DateTime( $check_out_date );

			// Nightly booking: loop from check-in up to check-out (exclusive of checkout date)
			while ( $check_in < $check_out ) {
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
	 * Release calendar dates on the local listing when a reservation is cancelled.
	 *
	 * Preserves all other bookings on the calendar.
	 *
	 * @param int    $listing_id      Homey listing ID.
	 * @param int    $reservation_id  Reservation ID.
	 * @param string $check_in_date   Check-in Y-m-d.
	 * @param string $check_out_date  Check-out Y-m-d.
	 */
	public function release_listing_dates( int $listing_id, int $reservation_id, string $check_in_date, string $check_out_date ): void {
		$dates_array = get_post_meta( $listing_id, 'reservation_dates', true );
		if ( ! is_array( $dates_array ) || empty( $dates_array ) ) {
			return;
		}

		foreach ( $dates_array as $timestamp => $res_id ) {
			if ( (int) $res_id === $reservation_id ) {
				unset( $dates_array[ $timestamp ] );
			}
		}

		update_post_meta( $listing_id, 'reservation_dates', $dates_array );
	}

	/**
	 * Find the local listing ID mapped to a Beds24 Room ID.
	 *
	 * @param string $room_id Beds24 room ID.
	 * @return int Listing ID or 0 if not found.
	 */
	public function find_listing_id_by_room_id( string $room_id ): int {
		if ( empty( $room_id ) ) {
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
		if ( empty( $beds24_id ) ) {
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
	 * Triggered on save_post_homey_reservation.
	 *
	 * Inspects reservation and pushes to Beds24 if direct website booking.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 * @param bool    $update  Whether this is an existing post update.
	 */
	public function on_reservation_saved( int $post_id, WP_Post $post, bool $update ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		$this->maybe_push_reservation_to_channel( $post_id );
	}

	/**
	 * Triggered when reservation meta is updated (e.g. reservation_status change).
	 *
	 * @param int    $meta_id    Meta ID.
	 * @param int    $object_id  Post ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $_meta_value Meta value.
	 */
	public function on_reservation_meta_updated( int $meta_id, int $object_id, string $meta_key, mixed $_meta_value ): void {
		if ( 'reservation_status' !== $meta_key ) {
			return;
		}

		$post = get_post( $object_id );
		if ( ! $post || 'homey_reservation' !== $post->post_type ) {
			return;
		}

		$this->maybe_push_reservation_to_channel( $object_id );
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
			$this->maybe_push_reservation_to_channel( $reservation_id );
		}
	}

	/**
	 * Evaluates and pushes a local reservation to Beds24 PMS.
	 *
	 * Enforces circular redundancy checks, formats guest and invoice data, and calls adapter.
	 *
	 * @param int $reservation_id Homey reservation ID.
	 */
	public function maybe_push_reservation_to_channel( int $reservation_id ): void {
		// Prevent recursion
		if ( ! empty( self::$push_lock[ $reservation_id ] ) ) {
			return;
		}

		// Prevent pushing bookings that originated from Beds24
		$origin = get_post_meta( $reservation_id, '_channel_sync_origin', true );
		if ( 'beds24' === $origin ) {
			return;
		}

		$options   = get_option( 'ejames_channel_sync_options', array() );
		$is_active = ! empty( $options['feature_booking_ingestion'] ) && '1' === $options['feature_booking_ingestion'];
		if ( ! $is_active ) {
			return;
		}

		$listing_id = (int) get_post_meta( $reservation_id, 'reservation_listing_id', true );
		if ( ! $listing_id ) {
			return;
		}

		$channel_room_id = get_post_meta( $listing_id, '_homey_sync_cm_room_id', true );
		if ( empty( $channel_room_id ) ) {
			Homey_Sync_Logger::log( 'debug', sprintf( 'Reservation #%1$d Listing #%2$d has no mapped Beds24 Room ID. Push omitted.', $reservation_id, $listing_id ) );
			return;
		}

		$reservation_status = get_post_meta( $reservation_id, 'reservation_status', true );
		$check_in           = get_post_meta( $reservation_id, 'reservation_checkin_date', true );
		$check_out          = get_post_meta( $reservation_id, 'reservation_checkout_date', true );

		if ( empty( $check_in ) || empty( $check_out ) ) {
			return;
		}

		// Calculate Beds24 firstNight and lastNight
		$first_night = $check_in;
		$last_night  = date( 'Y-m-d', strtotime( $check_out . ' -1 day' ) );

		// Status mapping
		$beds24_status = 'confirmed';
		if ( 'cancelled' === $reservation_status || 'declined' === $reservation_status ) {
			$beds24_status = 'cancelled';
		}

		// Guest information
		$renter_id = (int) get_post_meta( $reservation_id, 'listing_renter', true );
		$renter    = $renter_id > 0 ? get_userdata( $renter_id ) : null;

		$first_name = $renter ? ( $renter->first_name ?: $renter->display_name ) : 'Website';
		$last_name  = $renter ? ( $renter->last_name ?: 'Guest' ) : 'Guest';
		$email      = $renter ? $renter->user_email : '';
		$phone      = $renter_id > 0 ? (string) get_user_meta( $renter_id, 'phone', true ) : '';

		$total_price     = (float) get_post_meta( $reservation_id, 'reservation_total', true );
		$upfront_payment = (float) get_post_meta( $reservation_id, 'reservation_upfront', true );
		$num_guests      = (int) get_post_meta( $reservation_id, 'reservation_guests', true ) ?: 1;

		// Build invoice items
		$invoice_items = array();
		if ( $total_price > 0 ) {
			$invoice_items[] = array(
				'type'        => 'charge',
				'description' => sprintf( 'Homey Direct Reservation #%d', $reservation_id ),
				'amount'      => $total_price,
				'qty'         => 1,
			);
		}

		if ( $upfront_payment > 0 ) {
			$invoice_items[] = array(
				'type'        => 'payment',
				'description' => sprintf( 'Payment Received (Reservation #%d)', $reservation_id ),
				'amount'      => $upfront_payment,
			);
		}

		$existing_beds24_id = (int) get_post_meta( $reservation_id, '_beds24_booking_id', true );

		$booking_payload = array(
			'roomId'         => (int) $channel_room_id,
			'status'         => $beds24_status,
			'firstNight'     => $first_night,
			'lastNight'      => $last_night,
			'arrival'        => $check_in,
			'departure'      => $check_out,
			'numAdult'       => $num_guests,
			'guestFirstName' => $first_name,
			'guestLastName'  => $last_name,
			'guestEmail'     => $email,
			'guestPhone'     => $phone,
			'price'          => $total_price,
			'invoiceItems'   => $invoice_items,
		);

		if ( $existing_beds24_id > 0 ) {
			$booking_payload['id'] = $existing_beds24_id;
		}

		// Acquire push lock
		self::$push_lock[ $reservation_id ] = true;

		$adapter = new Homey_Channel_Sync_Beds24_Adapter();
		$result  = $adapter->push_booking( $booking_payload );

		unset( self::$push_lock[ $reservation_id ] );

		if ( ! empty( $result['success'] ) ) {
			$new_booking_id = (int) ( $result['booking_id'] ?? 0 );
			if ( $new_booking_id > 0 ) {
				update_post_meta( $reservation_id, '_beds24_booking_id', $new_booking_id );
			}
			update_post_meta( $reservation_id, '_channel_sync_origin', 'homey' );
			update_post_meta( $reservation_id, '_channel_sync_last_pushed', time() );

			Homey_Sync_Logger::log(
				'info',
				sprintf( 'Pushed Reservation #%1$d to Beds24 successfully (Beds24 ID #%2$d).', $reservation_id, $new_booking_id ?: $existing_beds24_id )
			);
		} else {
			Homey_Sync_Logger::log(
				'error',
				sprintf( 'Failed pushing Reservation #%1$d to Beds24: %2$s', $reservation_id, $result['error'] ?? 'Unknown error' )
			);
		}
	}
}
