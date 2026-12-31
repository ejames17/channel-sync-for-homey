<?php
/**
 * Unit & Integration Tests for Real-Time Bidirectional Reservation Sync & Beds24 API v2.
 *
 * Exercises the real Homey_Channel_Sync_Reservations and Homey_Channel_Sync_Beds24_Adapter
 * classes with in-memory WordPress stubs so all outbound payload schemas, invoice items,
 * Beds24 v2 multiplePostResponse parsing, Webhook v2 envelope handling, double-webhook
 * idempotency, circular echo guards, date boundaries, and cross-plugin safety guarantees
 * run fast and deterministically in CLI and CI.
 *
 * @package HomeyChannelSync
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/../../' );
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

// ============================================================================
// In-Memory WordPress Test Harness Stubs
// ============================================================================
$GLOBALS['__wp_options']     = array();
$GLOBALS['__wp_posts']       = array();
$GLOBALS['__wp_post_meta']   = array();
$GLOBALS['__wp_users']       = array();
$GLOBALS['__wp_user_meta']   = array();
$GLOBALS['__wp_filters']     = array();
$GLOBALS['__wp_actions']     = array();
$GLOBALS['__wp_crons']       = array();
$GLOBALS['__wp_logs']        = array();
$GLOBALS['__wp_next_post_id'] = 5000;

class WP_Error {
	public string $code;
	public string $message;
	public array $data;
	public function __construct( string $code = '', string $message = '', array $data = array() ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_message(): string {
		return $this->message;
	}
	public function get_error_data(): array {
		return $this->data;
	}
}

class WP_Post {
	public int $ID;
	public string $post_title;
	public string $post_type;
	public string $post_status;
	public int $post_author;
	public string $post_date;
	public string $post_date_gmt;
	public function __construct( array $args ) {
		$this->ID            = (int) ( $args['ID'] ?? 0 );
		$this->post_title    = (string) ( $args['post_title'] ?? '' );
		$this->post_type     = (string) ( $args['post_type'] ?? 'post' );
		$this->post_status   = (string) ( $args['post_status'] ?? 'publish' );
		$this->post_author   = (int) ( $args['post_author'] ?? 0 );
		$this->post_date     = (string) ( $args['post_date'] ?? gmdate( 'Y-m-d H:i:s' ) );
		$this->post_date_gmt = (string) ( $args['post_date_gmt'] ?? $this->post_date );
	}
}

class WP_REST_Server {
	public const CREATABLE = 'POST';
}

class WP_REST_Request {
	private array $json_params;
	private array $params;
	private array $headers;
	private string $body;
	public function __construct( array $json = array(), array $params = array(), array $headers = array(), string $body = '' ) {
		$this->json_params = $json;
		$this->params      = $params;
		$this->headers     = array_change_key_case( $headers, CASE_LOWER );
		$this->body        = $body;
	}
	public function get_json_params(): array {
		return $this->json_params;
	}
	public function get_params(): array {
		return $this->params;
	}
	public function get_param( string $key ) {
		return $this->params[ $key ] ?? null;
	}
	public function get_header( string $key ): string {
		return (string) ( $this->headers[ strtolower( $key ) ] ?? '' );
	}
	public function get_body(): string {
		return $this->body;
	}
}

class WP_REST_Response {
	public mixed $data;
	public int $status;
	public function __construct( mixed $data = null, int $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}
	public function get_data(): mixed {
		return $this->data;
	}
	public function get_status(): int {
		return $this->status;
	}
}

class WP_Query {
	public array $posts = array();
	public function __construct( array $args = array() ) {
		$post_type = $args['post_type'] ?? 'post';
		$statuses  = $args['post_status'] ?? 'publish';
		$meta_q    = $args['meta_query'] ?? array();
		$fields    = $args['fields'] ?? '';

		foreach ( $GLOBALS['__wp_posts'] as $post ) {
			if ( $post->post_type !== $post_type ) {
				continue;
			}
			if ( 'any' !== $statuses ) {
				$allowed = is_array( $statuses ) ? $statuses : array( $statuses );
				if ( ! in_array( $post->post_status, $allowed, true ) ) {
					continue;
				}
			}

			$match = true;
			foreach ( $meta_q as $clause ) {
				if ( ! is_array( $clause ) || empty( $clause['key'] ) ) {
					continue;
				}
				$k   = $clause['key'];
				$cmp = $clause['compare'] ?? '=';
				$val = (string) ( $GLOBALS['__wp_post_meta'][ $post->ID ][ $k ] ?? '' );
				$exp = (string) ( $clause['value'] ?? '' );
				if ( '=' === $cmp && $val !== $exp ) {
					$match = false;
					break;
				}
				if ( '!=' === $cmp && $val === $exp ) {
					$match = false;
					break;
				}
			}

			if ( $match ) {
				$this->posts[] = ( 'ids' === $fields ) ? $post->ID : $post;
			}
		}

		if ( isset( $args['posts_per_page'] ) && (int) $args['posts_per_page'] > 0 ) {
			$this->posts = array_slice( $this->posts, 0, (int) $args['posts_per_page'] );
		}
	}
}

function __( string $text, string $domain = '' ): string { return $text; }
function esc_html__( string $text, string $domain = '' ): string { return $text; }
function esc_attr( string $text ): string { return $text; }
function sanitize_text_field( $str ): string { return trim( strip_tags( (string) $str ) ); }
function sanitize_email( string $email ): string { return trim( $email ); }
function is_email( string $email ): bool { return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ); }
function wp_strip_all_tags( string $str ): string { return strip_tags( $str ); }
function wp_json_encode( $data ): string { return (string) json_encode( $data ); }
function wp_parse_url( string $url, int $component = -1 ) { return parse_url( $url, $component ); }
function home_url( string $path = '' ): string { return 'https://reservationresources.com' . $path; }
function rest_url( string $path = '' ): string { return 'https://reservationresources.com/wp-json/' . ltrim( $path, '/' ); }
function add_query_arg( $key, $val = null, $url = '' ): string {
	if ( is_array( $key ) ) {
		$url = (string) $val;
		$sep = str_contains( $url, '?' ) ? '&' : '?';
		return $url . $sep . http_build_query( $key );
	}
	$sep = str_contains( (string) $url, '?' ) ? '&' : '?';
	return $url . $sep . rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $val );
}
function wp_generate_password( int $len = 32, bool $special = false, bool $extra = false ): string {
	return substr( str_repeat( 'AbCdEf1234567890XyZwVu9876543210', 2 ), 0, $len );
}
function is_wp_error( $thing ): bool { return $thing instanceof WP_Error; }
function add_action( string $hook, $cb, int $prio = 10, int $args = 1 ): void {
	$GLOBALS['__wp_actions'][ $hook ][ $prio ][] = $cb;
}
function remove_action( string $hook, $cb, int $prio = 10 ): bool {
	if ( empty( $GLOBALS['__wp_actions'][ $hook ][ $prio ] ) ) {
		return false;
	}
	$removed = false;
	foreach ( $GLOBALS['__wp_actions'][ $hook ][ $prio ] as $i => $existing ) {
		if ( $existing === $cb ) {
			unset( $GLOBALS['__wp_actions'][ $hook ][ $prio ][ $i ] );
			$removed = true;
		}
	}
	return $removed;
}
function add_filter( string $hook, $cb, int $prio = 10, int $args = 1 ): void {
	$GLOBALS['__wp_filters'][ $hook ][] = $cb;
}
function remove_all_filters( string $hook ): void {
	unset( $GLOBALS['__wp_filters'][ $hook ] );
}
function apply_filters( string $hook, $value, ...$args ) {
	if ( empty( $GLOBALS['__wp_filters'][ $hook ] ) ) {
		return $value;
	}
	foreach ( $GLOBALS['__wp_filters'][ $hook ] as $cb ) {
		$value = $cb( $value, ...$args );
	}
	return $value;
}
function get_option( string $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['__wp_options'] ) ? $GLOBALS['__wp_options'][ $key ] : $default;
}
function update_option( string $key, $value, $autoload = null ): bool {
	$GLOBALS['__wp_options'][ $key ] = $value;
	return true;
}
function delete_option( string $key ): bool {
	unset( $GLOBALS['__wp_options'][ $key ] );
	return true;
}
function get_post( int $id ): ?WP_Post {
	return $GLOBALS['__wp_posts'][ $id ] ?? null;
}
function get_the_title( int $id ): string {
	return $GLOBALS['__wp_posts'][ $id ]->post_title ?? '';
}
function wp_is_post_revision( int $id ): bool { return false; }
function wp_insert_post( array $args, bool $wp_error = false ): int {
	$id = $GLOBALS['__wp_next_post_id']++;
	$args['ID'] = $id;
	$GLOBALS['__wp_posts'][ $id ] = new WP_Post( $args );
	return $id;
}
function wp_update_post( array $args, bool $wp_error = false ): int {
	$id = (int) ( $args['ID'] ?? 0 );
	if ( $id > 0 && isset( $GLOBALS['__wp_posts'][ $id ] ) ) {
		$post = $GLOBALS['__wp_posts'][ $id ];
		foreach ( array( 'post_title', 'post_status', 'post_date', 'post_date_gmt' ) as $field ) {
			if ( isset( $args[ $field ] ) ) {
				$post->$field = (string) $args[ $field ];
			}
		}
	}
	return $id;
}
function get_date_from_gmt( string $date, string $format = 'Y-m-d H:i:s' ): string {
	$dt = new DateTimeImmutable( $date, new DateTimeZone( 'UTC' ) );
	return $dt->format( $format );
}
function get_posts( array $args = array() ): array {
	return ( new WP_Query( $args ) )->posts;
}
function get_post_meta( int $post_id, string $key = '', bool $single = false ) {
	$val = $GLOBALS['__wp_post_meta'][ $post_id ][ $key ] ?? '';
	return $single ? $val : array( $val );
}
function update_post_meta( int $post_id, string $key, $value ): bool {
	$GLOBALS['__wp_post_meta'][ $post_id ][ $key ] = $value;
	return true;
}
function delete_post_meta( int $post_id, string $key ): bool {
	unset( $GLOBALS['__wp_post_meta'][ $post_id ][ $key ] );
	return true;
}
function get_userdata( int $user_id ) {
	return $GLOBALS['__wp_users'][ $user_id ] ?? false;
}
function get_user_meta( int $user_id, string $key = '', bool $single = false ) {
	$val = $GLOBALS['__wp_user_meta'][ $user_id ][ $key ] ?? '';
	return $single ? $val : array( $val );
}
function wp_next_scheduled( string $hook ) {
	return $GLOBALS['__wp_crons'][ $hook ] ?? false;
}
function wp_clear_scheduled_hook( string $hook ): void {
	unset( $GLOBALS['__wp_crons'][ $hook ] );
}
function wp_schedule_event( int $timestamp, string $recurrence, string $hook ): bool {
	$GLOBALS['__wp_crons'][ $hook ] = array(
		'timestamp'  => $timestamp,
		'recurrence' => $recurrence,
	);
	return true;
}
function wp_get_schedules(): array {
	return array(
		'hourlyfour' => array( 'interval' => 14400, 'display' => 'Every 4 Hours' ),
		'twicedaily' => array( 'interval' => 43200, 'display' => 'Twice Daily' ),
	);
}
function post_type_exists( string $post_type ): bool {
	return 'listing' === $post_type;
}
function has_action( string $hook, $cb = false ): bool {
	if ( empty( $GLOBALS['__wp_actions'][ $hook ] ) ) {
		return false;
	}
	if ( false === $cb ) {
		return true;
	}
	foreach ( $GLOBALS['__wp_actions'][ $hook ] as $callbacks ) {
		if ( in_array( $cb, $callbacks, true ) ) {
			return true;
		}
	}
	return false;
}
function homey_ical_sync_callback(): void {}
function register_rest_route( string $ns, string $route, array $args ): void {}
function wp_remote_retrieve_response_code( $resp ): int { return (int) ( $resp['response']['code'] ?? 0 ); }
function wp_remote_retrieve_body( $resp ): string { return (string) ( $resp['body'] ?? '' ); }
function wp_safe_remote_post( string $url, array $args = array() ) {
	return new WP_Error( 'http_disabled', 'Live HTTP disabled in unit test.' );
}
function wp_safe_remote_get( string $url, array $args = array() ) {
	return new WP_Error( 'http_disabled', 'Live HTTP disabled in unit test.' );
}
function get_transient( string $k ) { return false; }
function set_transient( string $k, $v, int $e ): bool { return true; }

class Homey_Sync_Logger {
	public static function log( string $level, string $message ): void {
		$GLOBALS['__wp_logs'][] = array( 'level' => $level, 'message' => $message );
	}
}

require_once __DIR__ . '/../../includes/interfaces/interface-channel-adapter.php';
require_once __DIR__ . '/../../includes/adapters/class-homey-channel-sync-beds24-adapter.php';
require_once __DIR__ . '/../../includes/core/class-homey-channel-sync-reservations.php';

// ============================================================================
// Minimal Assertion Runner
// ============================================================================
$__passed = 0;
$__failed = 0;

function t_assert( bool $cond, string $label ): void {
	global $__passed, $__failed;
	if ( $cond ) {
		$__passed++;
		echo "  ✔ $label\n";
	} else {
		$__failed++;
		echo "  ❌ FAIL: $label\n";
	}
}

function reset_env(): void {
	$GLOBALS['__wp_options']      = array(
		'ejames_channel_sync_options' => array(
			'active_channel'                 => 'beds24',
			'beds24_auth_method'             => 'longlife',
			'beds24_access_token'            => 'test_token_valid_xyz',
			'feature_price_sync'             => '1',
			'feature_booking_ingestion'      => '1',
			'push_pending_requests'          => '0',
			'webhook_secret'                 => 'super_secret_webhook_token_12345',
		),
	);
	$GLOBALS['__wp_posts']        = array();
	$GLOBALS['__wp_post_meta']    = array();
	$GLOBALS['__wp_users']        = array();
	$GLOBALS['__wp_user_meta']    = array();
	$GLOBALS['__wp_filters']      = array();
	$GLOBALS['__wp_actions']      = array();
	$GLOBALS['__wp_crons']        = array();
	$GLOBALS['__wp_logs']         = array();
	$GLOBALS['__wp_next_post_id'] = 5000;
}

function seed_mapped_listing( int $listing_id = 100, string $room_id = '170328', string $booking_type = 'per_day' ): void {
	$GLOBALS['__wp_posts'][ $listing_id ] = new WP_Post( array(
		'ID'          => $listing_id,
		'post_title'  => 'Midtown Studio #4',
		'post_type'   => 'listing',
		'post_status' => 'publish',
		'post_author' => 9,
	) );
	update_post_meta( $listing_id, '_homey_sync_cm_property_id', '74130' );
	update_post_meta( $listing_id, '_homey_sync_cm_room_id', $room_id );
	update_post_meta( $listing_id, 'homey_booking_type', $booking_type );
	update_post_meta( $listing_id, 'homey_night_price', '150' );

	// Seed 3-night daily rates in homey_custom_period (UTC midnight timestamps).
	$d1 = ( new DateTimeImmutable( '2027-03-10 00:00:00', new DateTimeZone( 'UTC' ) ) )->getTimestamp();
	$d2 = ( new DateTimeImmutable( '2027-03-11 00:00:00', new DateTimeZone( 'UTC' ) ) )->getTimestamp();
	$d3 = ( new DateTimeImmutable( '2027-03-12 00:00:00', new DateTimeZone( 'UTC' ) ) )->getTimestamp();
	update_post_meta( $listing_id, 'homey_custom_period', array(
		$d1 => array( 'night_price' => 140.0, 'weekend_price' => 140.0, 'guest_price' => 0.0 ),
		$d2 => array( 'night_price' => 160.0, 'weekend_price' => 160.0, 'guest_price' => 0.0 ),
		$d3 => array( 'night_price' => 180.0, 'weekend_price' => 180.0, 'guest_price' => 0.0 ),
	) );
}

function seed_renter( int $user_id = 42 ): void {
	$GLOBALS['__wp_users'][ $user_id ] = (object) array(
		'ID'           => $user_id,
		'user_email'   => 'jane.doe@example.com',
		'display_name' => 'Jane Doe',
	);
	$GLOBALS['__wp_user_meta'][ $user_id ] = array(
		'first_name'                 => 'Jane',
		'last_name'                  => 'Doe',
		'phone'                      => '+1-555-0199',
		'billing_address_1'          => '123 Broadway',
		'billing_city'               => 'New York',
		'billing_state'              => 'NY',
		'billing_postcode'           => '10001',
		'billing_country'            => 'US',
		'_rr_translator_browser_lang'=> 'de-DE',
	);
}

// ============================================================================
// TEST 1: Outbound Payload Exact Beds24 API v2 Schema, Daily Prices & Invoice Items
// ============================================================================
echo "Test 1: Outbound Beds24 API v2 Schema, Daily Prices & Itemized Invoice Items\n";
reset_env();
seed_mapped_listing();
seed_renter();

$res_id = 2001;
$GLOBALS['__wp_posts'][ $res_id ] = new WP_Post( array(
	'ID'          => $res_id,
	'post_title'  => 'Reservation 2001',
	'post_type'   => 'homey_reservation',
	'post_status' => 'publish',
	'post_author' => 42,
) );
update_post_meta( $res_id, 'reservation_listing_id', 100 );
update_post_meta( $res_id, 'listing_owner', 9 );
update_post_meta( $res_id, 'listing_renter', 42 );
update_post_meta( $res_id, 'reservation_checkin_date', '2027-03-10' );
update_post_meta( $res_id, 'reservation_checkout_date', '2027-03-13' );
update_post_meta( $res_id, 'reservation_guests', 3 );
update_post_meta( $res_id, 'reservation_adult_guest', 2 );
update_post_meta( $res_id, 'reservation_child_guest', 1 );
update_post_meta( $res_id, 'reservation_status', 'booked' );
update_post_meta( $res_id, 'reservation_stripe_charge_id', 'pi_live_abc123456' );
update_post_meta( $res_id, 'discount_code', 'SPRING10' );
update_post_meta( $res_id, 'discount_amount', 48.0 );
update_post_meta( $res_id, '_booking_cancellation_policy_name', 'Strict (5% Off)' );
update_post_meta( $res_id, '_booking_cancellation_discount_amount', 24.0 );
update_post_meta( $res_id, 'extra_options', array( 'Airport Pickup|45|single_fee' ) );
// Net total: 140+160+180 (480) + cleaning 75 + city 15 + service 20 + extra 45 + addl_guest 30 + deposit 100 + tax 52.50 - promo 48 - cancel_policy 24 = 745.50
update_post_meta( $res_id, 'reservation_total', 745.50 );
update_post_meta( $res_id, 'reservation_upfront', 745.50 );
update_post_meta( $res_id, 'reservation_meta', array(
	'reservation_listing_type'      => 'per_night',
	'nights_total_price'            => 480.0,
	'cleaning_fee'                  => 75.0,
	'city_fee'                      => 15.0,
	'services_fee'                  => 20.0,
	'taxes'                         => 52.50,
	'taxes_percent'                 => 8.875,
	'security_deposit'              => 100.0,
	'additional_guests_total_price' => 30.0,
	'renter_msg'                    => 'Arriving around 4 PM',
) );

$mgr    = new Homey_Channel_Sync_Reservations();
$bundle = $mgr->build_outbound_booking_payload( $res_id );
t_assert( null !== $bundle, 'Outbound bundle built for confirmed booked reservation' );
$p = $bundle['payload'];

t_assert( 170328 === $p['roomId'], 'roomId is integer 170328' );
t_assert( 'confirmed' === $p['status'], 'status is confirmed' );
t_assert( '2027-03-10' === $p['arrival'], 'arrival is 2027-03-10' );
t_assert( '2027-03-13' === $p['departure'], 'departure is 2027-03-13' );
t_assert( ! isset( $p['firstNight'] ) && ! isset( $p['lastNight'] ), 'Legacy v1 fields firstNight/lastNight are omitted' );
t_assert( 2 === $p['numAdult'] && 1 === $p['numChild'], 'numAdult=2 and numChild=1 mapped properly' );
t_assert( 'Jane' === $p['firstName'] && 'Doe' === $p['lastName'], 'Official API v2 firstName/lastName used' );
t_assert( 'jane.doe@example.com' === $p['email'], 'Official API v2 email used' );
t_assert( '+1-555-0199' === $p['phone'] && '+1-555-0199' === $p['mobile'], 'Official API v2 phone & mobile used' );
t_assert( ! isset( $p['guestFirstName'] ) && ! isset( $p['guestEmail'] ), 'Invalid guestFirstName/guestEmail fields are NOT sent' );
t_assert( '123 Broadway' === $p['address'] && 'New York' === $p['city'] && 'US' === $p['country'], 'Guest address fields mapped' );
t_assert( 'de' === $p['lang'], '2-letter ISO lang mapped from user locale' );
t_assert( 'HOMEY-2001' === $p['apiReference'], 'apiReference set to HOMEY-2001' );
t_assert( 'reservationresources.com' === $p['refererEditable'], 'refererEditable set to site host' );
t_assert( 'SPRING10' === $p['voucher'], 'voucher set to promo code SPRING10' );
t_assert( 745.50 === $p['price'] && 52.50 === $p['tax'] && 100.0 === $p['deposit'], 'price, tax, deposit set accurately' );
t_assert( str_contains( $p['rateDescription'], '2027-03-10: $140.00' ) && str_contains( $p['rateDescription'], '2027-03-12: $180.00' ), 'rateDescription includes daily price breakdown' );
t_assert( false === ( $p['actions']['allowWebhooks'] ?? true ), 'actions.allowWebhooks is false to prevent echo loops' );

// Verify invoiceItems: 3 daily charges + fees + extras + deposit + tax + 2 negative discounts + 1 payment.
$charges = array_values( array_filter( $p['invoiceItems'], static fn( $i ) => 'charge' === $i['type'] ) );
$payments = array_values( array_filter( $p['invoiceItems'], static fn( $i ) => 'payment' === $i['type'] ) );
$charges_sum = round( array_sum( array_map( static fn( $i ) => (float) $i['amount'], $charges ) ), 2 );

t_assert( 745.50 === $charges_sum, "Sum of charge invoiceItems ($charges_sum) equals exact net reservation total (745.50)" );
t_assert( str_contains( $charges[0]['description'], '2027-03-10' ) && 140.0 === $charges[0]['amount'], 'Night 1 daily rate itemized ($140.00)' );
t_assert( str_contains( $charges[1]['description'], '2027-03-11' ) && 160.0 === $charges[1]['amount'], 'Night 2 daily rate itemized ($160.00)' );
t_assert( str_contains( $charges[2]['description'], '2027-03-12' ) && 180.0 === $charges[2]['amount'], 'Night 3 daily rate itemized ($180.00)' );
t_assert( 1 === count( $payments ), 'Exactly 1 captured payment line item emitted' );
t_assert( 745.50 === $payments[0]['amount'] && ! isset( $payments[0]['qty'] ), 'Beds24 v2 payment uses positive amount with omitted qty' );
t_assert( ! empty( $p['infoItems'] ), 'infoItems populated on creation' );

// ============================================================================
// TEST 2: Beds24 API v2 multiplePostResponse Parsing, Deduplication & Duplicate-Invoice Prevention
// ============================================================================
echo "\nTest 2: Beds24 POST /bookings multiplePostResponse Parsing & Update Lifecycle\n";
$captured_requests = array();
add_filter(
	'homey_channel_sync_beds24_push_booking_response',
	static function ( $val, $req_body ) use ( &$captured_requests ) {
		$captured_requests[] = $req_body;
		$is_update           = ! empty( $req_body[0]['id'] );
		$returned_items      = array();
		$next_item_id        = $is_update ? 200100 : 100100;
		foreach ( ( $req_body[0]['invoiceItems'] ?? array() ) as $it ) {
			if ( isset( $it['type'] ) ) {
				$returned_items[] = array(
					'id'     => $next_item_id++,
					'type'   => $it['type'],
					'amount' => $it['amount'] ?? 0,
				);
			}
		}
		return array(
			'response' => array( 'code' => 201 ),
			'body'     => json_encode( array(
				array(
					'success'  => true,
					'new'      => $is_update
						? array( 'invoiceItems' => $returned_items )
						: array( 'id' => 88123456, 'invoiceItems' => $returned_items ),
					'modified' => $is_update ? array( 'id' => $req_body[0]['id'] ) : new stdClass(),
					'errors'   => array(),
					'warnings' => array(),
				),
			) ),
		);
	},
	10,
	2
);

$push1 = $mgr->maybe_push_reservation_to_channel( $res_id );
t_assert( ! empty( $push1['success'] ), 'Initial push succeeded' );
t_assert( 88123456 === (int) $push1['booking_id'], 'Extracted booking ID 88123456 from official Beds24 v2 new.id' );
t_assert( 88123456 === (int) get_post_meta( $res_id, '_beds24_booking_id', true ), 'Persisted _beds24_booking_id meta' );
t_assert( 'synced' === get_post_meta( $res_id, '_beds24_sync_status', true ), 'Marked _beds24_sync_status = synced' );
t_assert( true === ( $captured_requests[0][0]['actions']['assignBooking'] ?? false ), 'New booking sets actions.assignBooking=true' );
$saved_charge_ids  = get_post_meta( $res_id, '_beds24_charge_item_ids', true );
$saved_payment_ids = get_post_meta( $res_id, '_beds24_payment_item_ids', true );
t_assert( is_array( $saved_charge_ids ) && count( $saved_charge_ids ) >= 9 && is_array( $saved_payment_ids ) && 1 === count( $saved_payment_ids ), 'Persisted Beds24 returned charge & payment invoiceItem IDs' );

// Repeat push with no changes -> deduplicated, 0 new HTTP requests!
$push2 = $mgr->maybe_push_reservation_to_channel( $res_id );
t_assert( ! empty( $push2['skipped'] ) && 'unchanged' === $push2['reason'], 'Identical repeat push skipped cleanly' );
t_assert( 1 === count( $captured_requests ), 'No duplicate HTTP request made for unchanged booking' );

// Modify stay dates & refund $180 -> triggers update deleting exact old Beds24 item IDs via {"id": ...} (NO broken deleteInvoice flag)!
update_post_meta( $res_id, 'reservation_checkout_date', '2027-03-12' );
update_post_meta( $res_id, 'reservation_total', 565.50 );
update_post_meta( $res_id, '_booking_refund_amount', 180.00 );
$push3 = $mgr->maybe_push_reservation_to_channel( $res_id );
t_assert( ! empty( $push3['success'] ) && 2 === count( $captured_requests ), 'Modification pushed update to Beds24' );
$upd_payload = $captured_requests[1][0];
t_assert( 88123456 === $upd_payload['id'], 'Update sends existing Beds24 id' );
t_assert( ! isset( $upd_payload['actions']['deleteInvoice'] ), 'Update omits ineffective actions.deleteInvoice flag' );
$delete_stubs = array_values( array_filter( $upd_payload['invoiceItems'], static fn( $i ) => isset( $i['id'] ) && ! isset( $i['type'] ) ) );
t_assert( count( $delete_stubs ) === ( count( $saved_charge_ids ) + count( $saved_payment_ids ) ), 'Update explicitly deletes every tracked old Beds24 invoiceItem ID via {"id": ...}' );
t_assert( ! isset( $upd_payload['infoItems'] ), 'Update omits infoItems so Beds24 does not duplicate them' );
$upd_payments = array_values( array_filter( $upd_payload['invoiceItems'], static fn( $i ) => 'payment' === ( $i['type'] ?? '' ) ) );
t_assert( 2 === count( $upd_payments ) && -180.0 === $upd_payments[1]['amount'], 'Refund represented as negative payment amount (-180.00)' );

// Pending request -> confirmed transition (charges UNCHANGED, payment newly added) MUST NOT re-send or duplicate charges!
$req_res = 2010;
$GLOBALS['__wp_posts'][ $req_res ] = new WP_Post( array(
	'ID'          => $req_res,
	'post_title'  => 'Pending Then Confirmed',
	'post_type'   => 'homey_reservation',
	'post_status' => 'publish',
	'post_author' => 42,
) );
update_post_meta( $req_res, 'reservation_listing_id', 100 );
update_post_meta( $req_res, 'listing_renter', 42 );
update_post_meta( $req_res, 'reservation_checkin_date', '2027-03-10' );
update_post_meta( $req_res, 'reservation_checkout_date', '2027-03-12' );
update_post_meta( $req_res, 'reservation_guests', 1 );
update_post_meta( $req_res, 'reservation_status', 'under_review' );
update_post_meta( $req_res, 'reservation_total', 300.00 );
update_post_meta( $req_res, 'reservation_upfront', 300.00 );
$opts_req                          = get_option( 'ejames_channel_sync_options' );
$opts_req['push_pending_requests'] = '1';
update_option( 'ejames_channel_sync_options', $opts_req );

$req_push1 = $mgr->maybe_push_reservation_to_channel( $req_res );
t_assert( ! empty( $req_push1['success'] ), 'Pending request pushed initially as request with charges only' );
update_post_meta( $req_res, 'reservation_status', 'booked' );
update_post_meta( $req_res, 'reservation_stripe_charge_id', 'pi_live_confirm_777' );
$req_push2 = $mgr->maybe_push_reservation_to_channel( $req_res );
t_assert( ! empty( $req_push2['success'] ), 'Confirmed transition pushed update to Beds24' );
$confirm_payload  = $captured_requests[ count( $captured_requests ) - 1 ][0];
$confirm_charges  = array_values( array_filter( $confirm_payload['invoiceItems'] ?? array(), static fn( $i ) => 'charge' === ( $i['type'] ?? '' ) ) );
$confirm_payments = array_values( array_filter( $confirm_payload['invoiceItems'] ?? array(), static fn( $i ) => 'payment' === ( $i['type'] ?? '' ) ) );
t_assert( 'confirmed' === $confirm_payload['status'], 'Confirmed transition updates Beds24 status to confirmed' );
t_assert( 0 === count( $confirm_charges ) && 1 === count( $confirm_payments ) && 300.0 === $confirm_payments[0]['amount'], 'Confirmed transition with unchanged charges appends ONLY the payment item (zero duplicate charges)' );
$opts_req['push_pending_requests'] = '0';
update_option( 'ejames_channel_sync_options', $opts_req );

// Item-level failure even on HTTP 201 must return success=false AND preserve booking_id!
remove_all_filters( 'homey_channel_sync_beds24_push_booking_response' );
add_filter(
	'homey_channel_sync_beds24_push_booking_response',
	static function () {
		return array(
			'response' => array( 'code' => 201 ),
			'body'     => json_encode( array(
				array(
					'success' => false,
					'new'     => array( 'id' => 99001122 ),
					'errors'  => array(
						array( 'action' => 'create', 'field' => 'invoiceItems', 'message' => 'Invoice locked' ),
					),
				),
			) ),
		);
	}
);
$adapter = new Homey_Channel_Sync_Beds24_Adapter();
$err_res = $adapter->push_booking( array( 'roomId' => 170328, 'arrival' => '2027-04-01', 'departure' => '2027-04-03' ) );
t_assert( false === $err_res['success'], 'HTTP 201 with item-level success=false properly treated as failure' );
t_assert( 99001122 === (int) $err_res['booking_id'], 'Preserves newly created booking_id even when sub-item fails' );
t_assert( str_contains( $err_res['error'], 'Invoice locked' ), 'Surfaces Beds24 item-level error message' );

// ============================================================================
// TEST 3: Mock Stripe Guardrail, Under-Review Toggle & Agentic Attribution
// ============================================================================
echo "\nTest 3: Mock Stripe Guardrail, Pending Request Toggle & Agentic Commerce Attribution\n";
remove_all_filters( 'homey_channel_sync_beds24_push_booking_response' );
$mock_res = 2002;
$GLOBALS['__wp_posts'][ $mock_res ] = new WP_Post( array(
	'ID'          => $mock_res,
	'post_title'  => 'Mock Test Booking',
	'post_type'   => 'homey_reservation',
	'post_status' => 'publish',
	'post_author' => 42,
) );
update_post_meta( $mock_res, 'reservation_listing_id', 100 );
update_post_meta( $mock_res, 'reservation_checkin_date', '2027-05-01' );
update_post_meta( $mock_res, 'reservation_checkout_date', '2027-05-03' );
update_post_meta( $mock_res, 'reservation_status', 'booked' );
update_post_meta( $mock_res, 'reservation_stripe_charge_id', 'pi_mock_test_999' );
$mock_out = $mgr->maybe_push_reservation_to_channel( $mock_res );
t_assert( ! empty( $mock_out['skipped'] ) && 'mock_or_filtered' === $mock_out['reason'], 'pi_mock_* reservations are safely skipped from live Beds24 pushes' );

// Under-review booking skipped by default; pushed as 'request' (no payment) when toggle is ON.
$pend_res = 2003;
$GLOBALS['__wp_posts'][ $pend_res ] = new WP_Post( array(
	'ID'          => $pend_res,
	'post_title'  => 'Pending Request',
	'post_type'   => 'homey_reservation',
	'post_status' => 'publish',
	'post_author' => 42,
) );
update_post_meta( $pend_res, 'reservation_listing_id', 100 );
update_post_meta( $pend_res, 'reservation_checkin_date', '2027-06-01' );
update_post_meta( $pend_res, 'reservation_checkout_date', '2027-06-03' );
update_post_meta( $pend_res, 'reservation_status', 'under_review' );
update_post_meta( $pend_res, 'reservation_total', 300.0 );
update_post_meta( $pend_res, 'reservation_upfront', 300.0 );
t_assert( null === $mgr->build_outbound_booking_payload( $pend_res ), 'under_review reservation NOT pushed when push_pending_requests=0' );

$opts                          = get_option( 'ejames_channel_sync_options' );
$opts['push_pending_requests'] = '1';
update_option( 'ejames_channel_sync_options', $opts );
$pend_bundle = $mgr->build_outbound_booking_payload( $pend_res );
t_assert( null !== $pend_bundle && 'request' === $pend_bundle['payload']['status'], 'under_review maps to Beds24 request status when toggle enabled' );
$pend_payments = array_filter( $pend_bundle['payload']['invoiceItems'], static fn( $i ) => 'payment' === $i['type'] );
t_assert( empty( $pend_payments ), 'Uncaptured under_review request emits NO payment invoiceItem' );

// Agentic Commerce attribution check.
update_post_meta( $pend_res, 'reservation_status', 'booked' );
update_post_meta( $pend_res, '_rr_agentic_channel', 'google_ucp' );
update_post_meta( $pend_res, '_rr_agentic_guest_details', array(
	'first_name' => 'Ada',
	'last_name'  => 'Lovelace',
	'email'      => 'ada@example.org',
	'phone'      => '+44-20-7946-0958',
) );
$agentic_bundle = $mgr->build_outbound_booking_payload( $pend_res );
t_assert( 'Google UCP' === $agentic_bundle['payload']['refererEditable'], 'Agentic booking sets refererEditable=Google UCP' );
t_assert( 'Ada' === $agentic_bundle['payload']['firstName'] && 'ada@example.org' === $agentic_bundle['payload']['email'], 'Agentic guest snapshot mapped to firstName/email' );

// ============================================================================
// TEST 4: Webhook Authentication & Official Beds24 Webhook v2 Envelope Handling
// ============================================================================
echo "\nTest 4: Webhook Secret Auth, Beds24 Webhook v2 Envelope, Double Webhook & Calendar Sync\n";
reset_env();
seed_mapped_listing();

// Seed an existing historical iCal block on listing 100 to verify forward-looking preservation.
$hist_ts = ( new DateTimeImmutable( '2026-01-15 00:00:00', new DateTimeZone( 'UTC' ) ) )->getTimestamp();
update_post_meta( 100, 'reservation_dates', array( $hist_ts => 'Legacy AirBnB iCal' ) );

$mgr = new Homey_Channel_Sync_Reservations();

// Auth rejection without secret.
$bad_req = new WP_REST_Request( array(), array(), array() );
$perm1   = $mgr->verify_webhook_permission( $bad_req );
t_assert( is_wp_error( $perm1 ) && 401 === ( $perm1->get_error_data()['status'] ?? 0 ), 'Webhook rejects missing secret with 401' );

// Auth acceptance via query secret and via X-Channel-Sync-Secret header.
$good_query = new WP_REST_Request( array(), array( 'secret' => 'super_secret_webhook_token_12345' ) );
$good_hdr   = new WP_REST_Request( array(), array(), array( 'X-Channel-Sync-Secret' => 'super_secret_webhook_token_12345' ) );
t_assert( true === $mgr->verify_webhook_permission( $good_query ), 'Webhook authenticates valid ?secret= query token' );
t_assert( true === $mgr->verify_webhook_permission( $good_hdr ), 'Webhook authenticates valid X-Channel-Sync-Secret header' );

// Official Beds24 Webhook v2 nested envelope (`{ timeStamp, booking: { ... }, invoiceItems: [...] }`).
$webhook_v2_new = array(
	'timeStamp'    => '2027-07-01T10:00:00Z',
	'booking'      => array(
		'id'         => 77665544,
		'propertyId' => 74130,
		'roomId'     => 170328,
		'status'     => 'new',
		'arrival'    => '2027-07-10',
		'departure'  => '2027-07-13',
		'numAdult'   => 2,
		'numChild'   => 0,
		'firstName'  => 'Carlos',
		'lastName'   => 'Ruiz',
		'email'      => 'carlos@example.es',
		'mobile'     => '+34600112233',
		'price'      => 510.00,
		'channel'    => 'airbnb',
		'referer'    => 'Airbnb',
	),
	'invoiceItems' => array(
		array( 'type' => 'charge', 'qty' => 1, 'amount' => 510.00 ),
		array( 'type' => 'payment', 'amount' => 510.00 ),
	),
	'retries'      => 0,
);

$resp1 = $mgr->handle_beds24_webhook( new WP_REST_Request( $webhook_v2_new, array( 'secret' => 'super_secret_webhook_token_12345' ) ) );
$body1 = $resp1->get_data();
t_assert( 200 === $resp1->get_status() && 1 === $body1['processed'], 'Webhook v2 envelope parsed and processed successfully' );
t_assert( 'created' === $body1['details'][0]['action'], 'Created new local Homey reservation for Airbnb booking' );

$local_id = (int) $body1['details'][0]['reservation_id'];
t_assert( 0 === $GLOBALS['__wp_posts'][ $local_id ]->post_author, 'Inbound reservation has post_author=0 (safe for rr-live-chat & rr-review-invites)' );
t_assert( 0 === (int) get_post_meta( $local_id, 'listing_renter', true ), 'Inbound reservation has listing_renter=0' );
t_assert( 9 === (int) get_post_meta( $local_id, 'listing_owner', true ), 'Inbound reservation sets listing_owner to listing author' );
t_assert( 'booked' === get_post_meta( $local_id, 'reservation_status', true ), 'Beds24 status new mapped to Homey booked' );
t_assert( is_array( get_post_meta( $local_id, 'reservation_meta', true ) ), 'Complete Homey reservation_meta array populated' );
t_assert( '' === (string) get_post_meta( $local_id, 'discount_code', true ), 'Inbound booking never writes discount_code (safe for promo-codes plugin)' );

// Verify exact 3 blocked nights (Jul 10, 11, 12) + preserved historical iCal date (checkout Jul 13 NOT blocked).
$dates_after_new = get_post_meta( 100, 'reservation_dates', true );
$jul10 = ( new DateTimeImmutable( '2027-07-10 00:00:00', new DateTimeZone( 'UTC' ) ) )->getTimestamp();
$jul11 = ( new DateTimeImmutable( '2027-07-11 00:00:00', new DateTimeZone( 'UTC' ) ) )->getTimestamp();
$jul12 = ( new DateTimeImmutable( '2027-07-12 00:00:00', new DateTimeZone( 'UTC' ) ) )->getTimestamp();
$jul13 = ( new DateTimeImmutable( '2027-07-13 00:00:00', new DateTimeZone( 'UTC' ) ) )->getTimestamp();

t_assert( ( $dates_after_new[ $jul10 ] ?? 0 ) === $local_id && ( $dates_after_new[ $jul12 ] ?? 0 ) === $local_id, 'Nights Jul 10-12 blocked in UTC timestamps' );
t_assert( ! isset( $dates_after_new[ $jul13 ] ), 'Checkout day Jul 13 left unblocked (no off-by-one error)' );
t_assert( 'Legacy AirBnB iCal' === ( $dates_after_new[ $hist_ts ] ?? '' ), 'Historical iCal entry preserved intact' );

// Rapid second webhook ('confirmed') -> idempotent update, zero duplicates!
$webhook_v2_confirmed                      = $webhook_v2_new;
$webhook_v2_confirmed['booking']['status'] = 'confirmed';
$resp2                                     = $mgr->handle_beds24_webhook( new WP_REST_Request( $webhook_v2_confirmed ) );
$body2                                     = $resp2->get_data();
t_assert( 'updated' === $body2['details'][0]['action'] && $local_id === (int) $body2['details'][0]['reservation_id'], 'Double webhook (new -> confirmed) updates same reservation idempotently' );

// Date modification webhook (moved to Jul 20-22) -> old Jul 10-12 MUST be released, Jul 20-21 blocked!
$webhook_v2_moved                         = $webhook_v2_confirmed;
$webhook_v2_moved['booking']['arrival']   = '2027-07-20';
$webhook_v2_moved['booking']['departure'] = '2027-07-22';
$mgr->handle_beds24_webhook( new WP_REST_Request( $webhook_v2_moved ) );
$dates_after_move = get_post_meta( 100, 'reservation_dates', true );
$jul20            = ( new DateTimeImmutable( '2027-07-20 00:00:00', new DateTimeZone( 'UTC' ) ) )->getTimestamp();
$jul21            = ( new DateTimeImmutable( '2027-07-21 00:00:00', new DateTimeZone( 'UTC' ) ) )->getTimestamp();
t_assert( ! isset( $dates_after_move[ $jul10 ] ) && ! isset( $dates_after_move[ $jul11 ] ), 'Old dates Jul 10-12 released on date modification' );
t_assert( ( $dates_after_move[ $jul20 ] ?? 0 ) === $local_id && ( $dates_after_move[ $jul21 ] ?? 0 ) === $local_id, 'New dates Jul 20-21 blocked after modification' );
t_assert( '2027-07-20' === get_post_meta( $local_id, 'reservation_checkin_date', true ), 'Reservation check-in meta updated' );
t_assert( 'Legacy AirBnB iCal' === ( $dates_after_move[ $hist_ts ] ?? '' ), 'Historical iCal preserved after date modification' );

// Cancellation webhook -> releases Jul 20-21 while preserving historical iCal!
$webhook_v2_cancel                      = $webhook_v2_moved;
$webhook_v2_cancel['booking']['status'] = 'cancelled';
$mgr->handle_beds24_webhook( new WP_REST_Request( $webhook_v2_cancel ) );
$dates_after_cancel = get_post_meta( 100, 'reservation_dates', true );
t_assert( 'cancelled' === get_post_meta( $local_id, 'reservation_status', true ), 'Cancellation sets reservation_status=cancelled' );
t_assert( ! isset( $dates_after_cancel[ $jul20 ] ) && ! isset( $dates_after_cancel[ $jul21 ] ), 'Cancelled booking dates released' );
t_assert( 'Legacy AirBnB iCal' === ( $dates_after_cancel[ $hist_ts ] ?? '' ), 'Historical iCal still preserved after cancellation' );

// Inquiry & Historical past bookings skipped; Blackout marked do_not_invite!
$inq_res = $mgr->process_single_inbound_booking( array(
	'id'        => 5550001,
	'roomId'    => 170328,
	'status'    => 'inquiry',
	'arrival'   => '2027-08-01',
	'departure' => '2027-08-04',
) );
t_assert( 'skipped_inquiry' === ( $inq_res['action'] ?? '' ), 'Non-blocking Beds24 inquiry skipped cleanly' );

$past_res = $mgr->process_single_inbound_booking( array(
	'id'        => 5550002,
	'roomId'    => 170328,
	'status'    => 'confirmed',
	'arrival'   => '2024-01-01',
	'departure' => '2024-01-05',
) );
t_assert( 'skipped_historical' === ( $past_res['action'] ?? '' ), 'Historical past booking skipped per forward-looking rule' );

$black_res = $mgr->process_single_inbound_booking( array(
	'id'        => 5550003,
	'roomId'    => 170328,
	'status'    => 'black',
	'arrival'   => '2027-09-01',
	'departure' => '2027-09-03',
) );
t_assert( 'created' === ( $black_res['action'] ?? '' ), 'Beds24 owner blackout blocks dates locally' );
t_assert( 'yes' === get_post_meta( (int) $black_res['reservation_id'], '_rr_review_do_not_invite', true ), 'Beds24 blackout sets _rr_review_do_not_invite=yes for rr-review-invites safety' );

// ============================================================================
// TEST 5: Circular Redundancy, apiReference Recovery, iCal Disabling & Pull Sync
// ============================================================================
echo "\nTest 5: Circular Echo Guard, apiReference Linkage, iCal Cron Disable & Pull Backfill\n";
$homey_res = 2050;
$GLOBALS['__wp_posts'][ $homey_res ] = new WP_Post( array(
	'ID'          => $homey_res,
	'post_title'  => 'Direct Website Booking',
	'post_type'   => 'homey_reservation',
	'post_status' => 'publish',
	'post_author' => 42,
) );
update_post_meta( $homey_res, '_channel_sync_origin', 'homey' );
update_post_meta( $homey_res, '_channel_sync_last_pushed', time() - 10 );

// Webhook arrives referencing HOMEY-2050 via infoItems (when Beds24 leaves apiReference empty) -> links & ignores echo!
update_post_meta( $homey_res, 'reservation_listing_id', 100 );
update_post_meta( $homey_res, 'reservation_checkin_date', '2027-10-01' );
update_post_meta( $homey_res, 'reservation_checkout_date', '2027-10-04' );
update_post_meta( $homey_res, 'reservation_status', 'booked' );
$echo_res = $mgr->process_single_inbound_booking( array(
	'id'        => 99887766,
	'roomId'    => 170328,
	'status'    => 'confirmed',
	'arrival'   => '2027-10-01',
	'departure' => '2027-10-04',
	'infoItems' => array(
		array( 'code' => 'HOMEY_RES_ID', 'text' => '2050' ),
	),
) );
t_assert( 'ignored_echo' === ( $echo_res['action'] ?? '' ), 'Circular webhook echo disregarded via infoItems HOMEY_RES_ID linkage' );
t_assert( 99887766 === (int) get_post_meta( $homey_res, '_beds24_booking_id', true ), 'Recovered _beds24_booking_id via infoItems HOMEY_RES_ID' );

// Legitimate cancellation in Beds24 within the 120s echo window MUST NOT be ignored!
$mgr->block_listing_dates( 100, $homey_res, '2027-10-01', '2027-10-04' );
$cancel_within_window = $mgr->process_single_inbound_booking( array(
	'id'        => 99887766,
	'roomId'    => 170328,
	'status'    => 'cancelled',
	'arrival'   => '2027-10-01',
	'departure' => '2027-10-04',
) );
t_assert( 'updated' === ( $cancel_within_window['action'] ?? '' ), 'Genuine Beds24 cancellation within 120s echo window is processed (not ignored as echo)' );
t_assert( 'cancelled' === get_post_meta( $homey_res, 'reservation_status', true ), 'Local reservation status updated to cancelled immediately' );
$oct1 = ( new DateTimeImmutable( '2027-10-01 00:00:00', new DateTimeZone( 'UTC' ) ) )->getTimestamp();
$dates_after_immediate_cancel = get_post_meta( 100, 'reservation_dates', true );
t_assert( ! isset( $dates_after_immediate_cancel[ $oct1 ] ), 'Listing dates released immediately on Beds24 cancellation within echo window' );

// Disable Homey native iCal cron test.
$GLOBALS['__wp_crons']['homey_ical_sync'] = time() + 3600;
add_action( 'homey_ical_sync', 'homey_ical_sync_callback', 10 );
$mgr->disable_theme_ical_cron();
t_assert( false === wp_next_scheduled( 'homey_ical_sync' ), 'Homey native homey_ical_sync cron cleared' );
t_assert( empty( $GLOBALS['__wp_actions']['homey_ical_sync'][10] ), 'homey_ical_sync_callback unhooked' );

// Forward-looking pull_upcoming_bookings() backfill test.
add_filter(
	'homey_channel_sync_beds24_get_bookings_response',
	static function () {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array(
				'success' => true,
				'data'    => array(
					array(
						'id'        => 44332211,
						'roomId'    => 170328,
						'status'    => 'confirmed',
						'arrival'   => '2027-11-10',
						'departure' => '2027-11-12',
						'firstName' => 'Elena',
						'lastName'  => 'Vance',
						'email'     => 'elena@example.com',
						'price'     => 320.00,
						'referer'   => 'Booking.com',
					),
				),
				'pages'   => array( 'nextPageExists' => false ),
			) ),
		);
	}
);
$pull_res = $mgr->pull_upcoming_bookings( '2027-01-01' );
t_assert( ! empty( $pull_res['success'] ) && 1 === $pull_res['fetched'] && 1 === $pull_res['created'], 'pull_upcoming_bookings backfilled 1 upcoming Beds24 booking' );

// Running pull a second time must be 100% idempotent (0 created, 1 updated).
$pull_res2 = $mgr->pull_upcoming_bookings( '2027-01-01' );
t_assert( 0 === $pull_res2['created'] && 1 === $pull_res2['updated'], 'Second pull_upcoming_bookings is strictly idempotent' );

// ============================================================================
// TEST 6: Beds24 Legacy Homey iCal Import Scan, Disable (Preserving Whimstay) & 1-Click Restore
// ============================================================================
echo "\nTest 6: Beds24 Legacy Homey iCal Import Scan, Safe Disable & 1-Click Restore\n";
reset_env();
seed_mapped_listing( 100, '170328', 'per_day' );
update_post_meta( 100, 'homey_ical_id', '1e9212dcc647116a4516f1f1ccf9d7a4' );

// Precision URL matching checks
t_assert(
	Homey_Channel_Sync_Reservations::is_homey_ical_uri(
		'https://reservationresources.com/ical/?iCal=1e9212dcc647116a4516f1f1ccf9d7a4',
		100,
		'1e9212dcc647116a4516f1f1ccf9d7a4'
	),
	'Exact Homey homey_ical_id URI matches cleanly'
);
t_assert(
	Homey_Channel_Sync_Reservations::is_homey_ical_uri(
		'https://reservationresources.com/app/uploads/listings-calendars/listing-100.ics',
		100,
		''
	),
	'Homey static listing-100.ics export URI matches cleanly'
);
t_assert(
	! Homey_Channel_Sync_Reservations::is_homey_ical_uri(
		'https://whimstay-production-assets.s3.amazonaws.com/calendar/abc/listing-xyz.ics',
		100,
		'1e9212dcc647116a4516f1f1ccf9d7a4'
	),
	'Whimstay third-party iCal URI is strictly NOT matched as Homey'
);
t_assert(
	! Homey_Channel_Sync_Reservations::is_homey_ical_uri(
		'https://www.airbnb.com/calendar/ical/999999.ics?s=secret',
		100,
		'1e9212dcc647116a4516f1f1ccf9d7a4'
	),
	'Airbnb third-party iCal URI is strictly NOT matched as Homey'
);

$mgr                  = new Homey_Channel_Sync_Reservations();
$mock_beds24_room     = array(
	'id'                => 170328,
	'iCalUri1'          => 'https://reservationresources.com/ical/?iCal=1e9212dcc647116a4516f1f1ccf9d7a4',
	'iCalUri2'          => 'https://whimstay-production-assets.s3.amazonaws.com/calendar/abc/listing-whimstay.ics',
	'iCalUri3'          => '',
	'ignoreContaining1' => 'TEST_IGNORE',
	'ignoreContaining2' => '',
	'ignoreContaining3' => '',
	'import1'           => 'endDateCheckout',
	'import2'           => 'endDateCheckout',
	'import3'           => 'disable',
);
$posted_ical_payloads = array();

add_filter(
	'homey_channel_sync_beds24_get_channel_settings_response',
	static function () use ( &$mock_beds24_room ) {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array(
				'success' => true,
				'type'    => 'channelsSetting',
				'data'    => array(
					array(
						'channel'    => 'iCalImport',
						'properties' => array(
							array(
								'id'        => 74130,
								'roomTypes' => array( $mock_beds24_room ),
							),
						),
					),
				),
			) ),
		);
	}
);

add_filter(
	'homey_channel_sync_beds24_post_channel_settings_response',
	static function ( $val, $req_body ) use ( &$posted_ical_payloads, &$mock_beds24_room ) {
		$posted_ical_payloads[] = $req_body;
		// Apply simulated Beds24 mutation in-memory so subsequent scan sees updated state.
		$rt_patch = $req_body[0]['properties'][0]['roomTypes'][0] ?? array();
		foreach ( $rt_patch as $k => $v ) {
			if ( 'id' !== $k ) {
				$mock_beds24_room[ $k ] = $v;
			}
		}
		return array(
			'response' => array( 'code' => 201 ),
			'body'     => json_encode( array(
				array( 'success' => true, 'modified' => array( 'id' => 74130 ), 'errors' => array(), 'warnings' => array() ),
			) ),
		);
	},
	10,
	2
);

// 1. Scan before disable
$scan1 = $mgr->scan_beds24_homey_ical_imports();
t_assert( ! empty( $scan1['success'] ) && 1 === count( $scan1['homey_active_slots'] ), 'Scan detected exactly 1 active Homey iCal slot' );
t_assert( 1 === (int) $scan1['third_party_count'], 'Scan detected 1 active third-party feed (Whimstay) to preserve' );
t_assert( 0 === (int) $scan1['backup_count'], 'No backup exists prior to disable' );

// 2. Disable matched Homey iCal slot -> backs up original mode & leaves Whimstay untouched!
$disable1 = $mgr->disable_beds24_homey_ical_imports();
t_assert( ! empty( $disable1['success'] ) && 1 === (int) $disable1['disabled_count'], 'Disabled 1 Homey iCal slot in Beds24' );
t_assert( 1 === (int) $disable1['backup_count'], 'Saved 1 slot in persistent backup snapshot' );

$disable_patch = $posted_ical_payloads[0][0]['properties'][0]['roomTypes'][0] ?? array();
t_assert( 'disable' === ( $disable_patch['import1'] ?? '' ), 'Sent import1=disable for matched Homey slot' );
t_assert( ! array_key_exists( 'import2', $disable_patch ) && ! array_key_exists( 'iCalUri2', $disable_patch ), 'Slot 2 (Whimstay) was completely omitted from POST payload' );
t_assert( 'endDateCheckout' === $mock_beds24_room['import2'], 'Whimstay Slot 2 remains endDateCheckout in Beds24' );

$backup_state = Homey_Channel_Sync_Reservations::get_beds24_ical_backup();
t_assert( 'endDateCheckout' === ( $backup_state['slots']['74130:170328:1']['original_import'] ?? '' ), 'Backup preserved original import1 mode (endDateCheckout)' );
t_assert( 'TEST_IGNORE' === ( $backup_state['slots']['74130:170328:1']['original_ignoreContaining'] ?? '' ), 'Backup preserved original ignoreContaining1 string' );

// 3. Re-running disable is a safe idempotent no-op and never overwrites backup mode!
$disable2 = $mgr->disable_beds24_homey_ical_imports();
t_assert( ! empty( $disable2['success'] ) && 0 === (int) $disable2['disabled_count'] && 1 === count( $posted_ical_payloads ), 'Repeat disable is a clean no-op with 0 extra POST calls' );
$backup_after_repeat = Homey_Channel_Sync_Reservations::get_beds24_ical_backup();
t_assert( 'endDateCheckout' === ( $backup_after_repeat['slots']['74130:170328:1']['original_import'] ?? '' ), 'Backup original_import never overwritten by disable' );

// 4. Restore 1-click -> restores exact iCalUri1, ignoreContaining1, and import1=endDateCheckout!
$restore1 = $mgr->restore_beds24_homey_ical_imports();
t_assert( ! empty( $restore1['success'] ) && 1 === (int) $restore1['restored_count'] && 0 === (int) $restore1['backup_count'], 'Restored 1 Homey iCal slot and cleared backup snapshot' );
$restore_patch = $posted_ical_payloads[1][0]['properties'][0]['roomTypes'][0] ?? array();
t_assert( 'endDateCheckout' === ( $restore_patch['import1'] ?? '' ), 'Restore sent original import1=endDateCheckout' );
t_assert( 'https://reservationresources.com/ical/?iCal=1e9212dcc647116a4516f1f1ccf9d7a4' === ( $restore_patch['iCalUri1'] ?? '' ), 'Restore sent exact original iCalUri1' );
t_assert( 'TEST_IGNORE' === ( $restore_patch['ignoreContaining1'] ?? '' ), 'Restore sent exact original ignoreContaining1' );
t_assert( ! array_key_exists( 'import2', $restore_patch ), 'Restore did not touch Whimstay Slot 2' );
t_assert( 'endDateCheckout' === $mock_beds24_room['import1'] && 'endDateCheckout' === $mock_beds24_room['import2'], 'Both Homey Slot 1 and Whimstay Slot 2 are active after restore' );

// 5. Partial restore failure keeps failed slot in backup so user can safely retry!
$mgr->disable_beds24_homey_ical_imports();
remove_all_filters( 'homey_channel_sync_beds24_post_channel_settings_response' );
add_filter(
	'homey_channel_sync_beds24_post_channel_settings_response',
	static function () {
		return array(
			'response' => array( 'code' => 201 ),
			'body'     => json_encode( array(
				array(
					'success' => false,
					'errors'  => array( array( 'field' => 'import1', 'message' => 'Temporary Beds24 error' ) ),
				),
			) ),
		);
	}
);
$restore_fail = $mgr->restore_beds24_homey_ical_imports();
t_assert( false === $restore_fail['success'] && 1 === (int) $restore_fail['backup_count'], 'Failed restore preserves backup snapshot safely for retry' );

// ============================================================================
// TEST 7: Automatic Full iCal Restoration on Plugin Deactivation / Feature Toggle OFF
// ============================================================================
echo "\nTest 7: Automatic Full iCal Restoration (Homey Cron + Beds24 Backup) on Deactivation / Toggle OFF\n";
reset_env();
seed_mapped_listing( 100, '170328', 'per_day' );
update_post_meta( 100, 'homey_ical_id', '1e9212dcc647116a4516f1f1ccf9d7a4' );

$mock_deact_room = array(
	'id'                => 170328,
	'iCalUri1'          => 'https://reservationresources.com/ical/?iCal=1e9212dcc647116a4516f1f1ccf9d7a4',
	'iCalUri2'          => 'https://whimstay-production-assets.s3.amazonaws.com/calendar/whimstay.ics',
	'iCalUri3'          => '',
	'ignoreContaining1' => '',
	'ignoreContaining2' => '',
	'ignoreContaining3' => '',
	'import1'           => 'endDateCheckout',
	'import2'           => 'endDateCheckout',
	'import3'           => 'disable',
);

add_filter(
	'homey_channel_sync_beds24_get_channel_settings_response',
	static function () use ( &$mock_deact_room ) {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array(
				'success' => true,
				'data'    => array(
					array(
						'channel'    => 'iCalImport',
						'properties' => array(
							array( 'id' => 74130, 'roomTypes' => array( $mock_deact_room ) ),
						),
					),
				),
			) ),
		);
	}
);
add_filter(
	'homey_channel_sync_beds24_post_channel_settings_response',
	static function ( $val, $req_body ) use ( &$mock_deact_room ) {
		$rt_patch = $req_body[0]['properties'][0]['roomTypes'][0] ?? array();
		foreach ( $rt_patch as $k => $v ) {
			if ( 'id' !== $k ) {
				$mock_deact_room[ $k ] = $v;
			}
		}
		return array(
			'response' => array( 'code' => 201 ),
			'body'     => json_encode( array( array( 'success' => true, 'errors' => array(), 'warnings' => array() ) ) ),
		);
	},
	10,
	2
);

$mgr = new Homey_Channel_Sync_Reservations();

// Simulate active bidirectional sync state: native cron cleared & Beds24 Homey slot disabled.
$GLOBALS['__wp_crons']['homey_ical_sync'] = array( 'timestamp' => time() + 60, 'recurrence' => 'hourlyfour' );
add_action( 'homey_ical_sync', 'homey_ical_sync_callback', 10 );
$mgr->disable_theme_ical_cron();
$mgr->disable_beds24_homey_ical_imports();

t_assert( false === wp_next_scheduled( 'homey_ical_sync' ), 'Pre-restore: Homey native iCal cron is cleared' );
t_assert( 'disable' === $mock_deact_room['import1'], 'Pre-restore: Beds24 Homey Slot 1 is disabled' );
t_assert( 'endDateCheckout' === $mock_deact_room['import2'], 'Pre-restore: Beds24 Whimstay Slot 2 remains active' );

// Now trigger full restoration (invoked by plugin deactivate() and Settings toggle OFF).
$full_restore = $mgr->restore_all_legacy_ical_settings();
t_assert( true === $full_restore['cron_restored'], 'restore_all_legacy_ical_settings re-scheduled Homey native iCal cron' );
$sched_entry = wp_next_scheduled( 'homey_ical_sync' );
t_assert( is_array( $sched_entry ) && 'hourlyfour' === $sched_entry['recurrence'], 'Homey native iCal cron re-scheduled with Homey Core hourlyfour interval' );
t_assert( has_action( 'homey_ical_sync', 'homey_ical_sync_callback' ), 'homey_ical_sync_callback re-hooked' );
t_assert( true === $full_restore['beds24_had_backup'] && 1 === $full_restore['beds24_restored_count'] && true === $full_restore['beds24_success'], 'restore_all_legacy_ical_settings restored 1 Beds24 Homey iCal slot' );
t_assert( 'endDateCheckout' === $mock_deact_room['import1'], 'Beds24 Homey Slot 1 restored to endDateCheckout' );
t_assert( 'endDateCheckout' === $mock_deact_room['import2'], 'Beds24 Whimstay Slot 2 stayed untouched' );
t_assert( empty( Homey_Channel_Sync_Reservations::get_beds24_ical_backup()['slots'] ), 'Backup cleared cleanly after full restoration' );

// Verify main plugin file deactivate() wires restore_all_legacy_ical_settings().
$main_plugin_src = (string) file_get_contents( __DIR__ . '/../../ejames-channel-sync-homey.php' );
t_assert( str_contains( $main_plugin_src, 'restore_all_legacy_ical_settings()' ), 'Plugin deactivate() automatically calls restore_all_legacy_ical_settings()' );

// ============================================================================
// TEST 8: Beds24 bookingTime UTC Parsing, Backfill on Update & Channel Labels
// ============================================================================
echo "\nTest 8: Beds24 bookingTime UTC Persistence, Backfill & Channel Labels\n";
reset_env();
seed_mapped_listing( 100, '170328', 'per_day' );

$parsed_dt = Homey_Channel_Sync_Reservations::parse_beds24_utc_datetime( '2026-10-25T20:37:41Z' );
t_assert( null !== $parsed_dt && '2026-10-25T20:37:41Z' === $parsed_dt['iso_utc'], 'parse_beds24_utc_datetime returns normalized ISO-8601 UTC string' );
t_assert( '2026-10-25 20:37:41' === $parsed_dt['gmt_mysql'], 'parse_beds24_utc_datetime returns MySQL GMT datetime' );
t_assert( null === Homey_Channel_Sync_Reservations::parse_beds24_utc_datetime( '' ), 'Empty bookingTime returns null cleanly' );

t_assert( 'Direct → Beds24' === Homey_Channel_Sync_Reservations::format_channel_label( 'homey', 'reservationresources.com', '' ), 'Homey origin formats as Direct → Beds24' );
t_assert( 'Expedia' === Homey_Channel_Sync_Reservations::format_channel_label( 'beds24', 'Expedia', 'expedia' ), 'Referer Expedia takes precedence cleanly' );
t_assert( 'Booking.com' === Homey_Channel_Sync_Reservations::format_channel_label( 'beds24', '', 'booking' ), 'Channel slug booking maps to Booking.com' );
t_assert( 'Airbnb' === Homey_Channel_Sync_Reservations::format_channel_label( 'beds24', '', 'airbnb' ), 'Channel slug airbnb maps to Airbnb' );
t_assert( 'Beds24' === Homey_Channel_Sync_Reservations::format_channel_label( 'beds24', '', '' ), 'Blank referer/channel falls back to Beds24' );

$mgr = new Homey_Channel_Sync_Reservations();

// New inbound booking with bookingTime stores exact post_date_gmt & _beds24_booking_time_utc.
$bt_create = $mgr->process_single_inbound_booking( array(
	'id'          => 95228244,
	'roomId'      => 170328,
	'status'      => 'confirmed',
	'arrival'     => '2027-08-15',
	'departure'   => '2027-08-18',
	'firstName'   => 'Marcus',
	'lastName'    => 'Cole',
	'email'       => 'marcus@example.com',
	'phone'       => '+1-555-8800',
	'price'       => 450.00,
	'channel'     => 'expedia',
	'referer'     => 'Expedia',
	'bookingTime' => '2026-10-25T20:37:41Z',
) );
t_assert( 'created' === ( $bt_create['action'] ?? '' ), 'Inbound booking with bookingTime created cleanly' );
$bt_res_id = (int) $bt_create['reservation_id'];
t_assert( '2026-10-25 20:37:41' === $GLOBALS['__wp_posts'][ $bt_res_id ]->post_date_gmt, 'Created reservation post_date_gmt equals Beds24 bookingTime' );
t_assert( '2026-10-25T20:37:41Z' === get_post_meta( $bt_res_id, '_beds24_booking_time_utc', true ), 'Created reservation stores _beds24_booking_time_utc meta' );

// Simulate pre-existing Beds24 import that had pull-time post_date and missing _beds24_booking_time_utc -> re-sync backfills real bookingTime!
$GLOBALS['__wp_posts'][ $bt_res_id ]->post_date     = '2026-12-31 10:26:00';
$GLOBALS['__wp_posts'][ $bt_res_id ]->post_date_gmt = '2026-12-31 10:26:00';
delete_post_meta( $bt_res_id, '_beds24_booking_time_utc' );

$bt_update = $mgr->process_single_inbound_booking( array(
	'id'          => 95228244,
	'roomId'      => 170328,
	'status'      => 'confirmed',
	'arrival'     => '2027-08-15',
	'departure'   => '2027-08-18',
	'firstName'   => 'Marcus',
	'lastName'    => 'Cole',
	'price'       => 450.00,
	'channel'     => 'expedia',
	'referer'     => 'Expedia',
	'bookingTime' => '2026-10-25T20:37:41Z',
) );
t_assert( 'updated' === ( $bt_update['action'] ?? '' ), 'Existing Beds24 booking updated cleanly' );
t_assert( '2026-10-25 20:37:41' === $GLOBALS['__wp_posts'][ $bt_res_id ]->post_date_gmt, 'Backfill updated post_date_gmt to true Beds24 bookingTime' );
t_assert( '2026-10-25T20:37:41Z' === get_post_meta( $bt_res_id, '_beds24_booking_time_utc', true ), 'Backfill persisted _beds24_booking_time_utc meta' );

// Homey-originated booking must NOT have its local post_date overwritten by inbound webhook updates.
$homey_orig_id = 2099;
$GLOBALS['__wp_posts'][ $homey_orig_id ] = new WP_Post( array(
	'ID'            => $homey_orig_id,
	'post_title'    => 'Direct Booking #2099',
	'post_type'     => 'homey_reservation',
	'post_status'   => 'publish',
	'post_author'   => 42,
	'post_date'     => '2026-12-20 14:00:00',
	'post_date_gmt' => '2026-12-20 14:00:00',
) );
update_post_meta( $homey_orig_id, '_channel_sync_origin', 'homey' );
update_post_meta( $homey_orig_id, '_beds24_booking_id', 95229999 );
update_post_meta( $homey_orig_id, '_channel_sync_last_pushed', time() - 600 ); // Outside circular echo window.

$mgr->process_single_inbound_booking( array(
	'id'          => 95229999,
	'roomId'      => 170328,
	'status'      => 'confirmed',
	'arrival'     => '2027-09-10',
	'departure'   => '2027-09-12',
	'bookingTime' => '2026-12-20T14:05:00Z',
) );
t_assert( '2026-12-20 14:00:00' === $GLOBALS['__wp_posts'][ $homey_orig_id ]->post_date_gmt, 'Homey-originated booking keeps original local post_date_gmt' );

// External Beds24 booking guard helpers (UI & server-side AJAX protection).
t_assert( true === Homey_Channel_Sync_Reservations::is_external_beds24_reservation( $bt_res_id ), 'Imported Beds24 booking flagged as external (actions disabled)' );
t_assert( false === Homey_Channel_Sync_Reservations::is_external_beds24_reservation( $homey_orig_id ), 'Direct Homey website booking NOT flagged as external (actions remain enabled)' );
t_assert( false === Homey_Channel_Sync_Reservations::is_external_beds24_reservation( 0 ), 'Invalid reservation ID 0 returns false' );
t_assert( 14525 === Homey_Channel_Sync_Reservations::extract_reservation_id_from_request( array( 'reservation_id' => '14525' ) ), 'Extracts reservation_id from AJAX request' );
t_assert( 14525 === Homey_Channel_Sync_Reservations::extract_reservation_id_from_request( array( 'reservationID' => 14525 ) ), 'Extracts reservationID from AJAX request' );
t_assert( 14525 === Homey_Channel_Sync_Reservations::extract_reservation_id_from_request( array( 'id' => '14525' ) ), 'Extracts id from AJAX request' );
$guarded_actions = Homey_Channel_Sync_Reservations::get_guarded_external_ajax_actions();
t_assert(
	in_array( 'homey_cancelled_reservation', $guarded_actions, true )
	&& in_array( 'homey_cancelled_reservation_policy', $guarded_actions, true )
	&& in_array( 'homey_process_date_modification', $guarded_actions, true )
	&& in_array( 'homey_reservation_del', $guarded_actions, true ),
	'Guarded AJAX list covers cancel, policy refund, date modification, and delete actions'
);

echo "\n=== Bidirectional Reservation Sync PHP Tests: {$__passed} passed, {$__failed} failed ===\n";
exit( $__failed > 0 ? 1 : 0 );
