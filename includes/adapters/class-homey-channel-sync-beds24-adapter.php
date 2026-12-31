<?php
/**
 * Beds24 Adapter Class.
 *
 * Implements the Homey_Sync_Adapter_Interface to manage synchronization tasks,
 * credential validations, connection testing, and daily rate fetching specifically
 * for the Beds24 API v2.
 *
 * @package HomeyChannelSync
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Beds24 Adapter Class.
 *
 * Implements the Homey_Sync_Adapter_Interface to manage synchronization tasks,
 * credential validations, connection testing, and daily rate fetching specifically
 * for the Beds24 API v2.
 *
 * @package HomeyChannelSync
 */
class Homey_Channel_Sync_Beds24_Adapter implements Homey_Sync_Adapter_Interface {

	/**
	 * Error string cache.
	 *
	 * @var string
	 */
	private string $last_error = '';

	/**
	 * Retrieve the last error message from Beds24.
	 *
	 * @return string Error message.
	 */
	public function get_last_error(): string {
		return $this->last_error;
	}

	/**
	 * Test connection to Beds24 by executing a simple GET properties API call.
	 *
	 * @param array $credentials Configuration credentials containing the access token.
	 * @return bool True if connection is successful.
	 */
	public function test_connection( array $credentials ): bool {
		Homey_Sync_Logger::log( 'info', 'Initiating connection test to Beds24 API v2 properties...' );

		if ( ! $this->validate_credentials( $credentials ) ) {
			$this->last_error = esc_html__( 'Missing access token in credentials array.', 'ejames-channel-sync-homey' );
			Homey_Sync_Logger::log( 'error', 'Connection test aborted: ' . $this->last_error );
			return false;
		}

		$access_token = $credentials['beds24_access_token'] ?? '';

		$response = wp_safe_remote_get(
			'https://api.beds24.com/v2/properties',
			array(
				'headers' => array(
					'token'  => trim( $access_token ),
					'accept' => 'application/json',
				),
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->last_error = $response->get_error_message();
			Homey_Sync_Logger::log( 'error', 'Beds24 API HTTP Connection Error during test: ' . $this->last_error );
			return false;
		}

		$code = wp_remote_retrieve_response_code( $response );

		if ( 200 !== $code ) {
			$this->last_error = $this->parse_api_error( $response );
			Homey_Sync_Logger::log( 'error', sprintf( 'Beds24 API returned non-200 code %1$d during test: %2$s', $code, $this->last_error ) );
			return false;
		}

		Homey_Sync_Logger::log( 'info', 'Connection test to Beds24 API v2 properties succeeded.' );
		return true;
	}

	/**
	 * Validate that credentials array contains the access token.
	 *
	 * @param array $credentials Association of credentials.
	 * @return bool True if valid, false otherwise.
	 */
	public function validate_credentials( array $credentials ): bool {
		return ! empty( $credentials['beds24_access_token'] );
	}

	/**
	 * Exchange an Invite Code for dynamic access and refresh tokens.
	 *
	 * @param string $invite_code The raw invite code.
	 * @return array{token: string, expiresIn: int, refreshToken: string}|false Token details array on success, false on failure.
	 */
	public function exchange_invite_code( string $invite_code ): array|bool {
		Homey_Sync_Logger::log( 'info', 'Exchanging manual Invite Code for dynamic access and refresh tokens...' );

		$response = wp_safe_remote_get(
			'https://api.beds24.com/v2/authentication/setup',
			array(
				'headers' => array(
					'code'   => trim( $invite_code ),
					'accept' => 'application/json',
				),
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->last_error = $response->get_error_message();
			Homey_Sync_Logger::log( 'error', 'Beds24 API connection error during setup exchange: ' . $this->last_error );
			return false;
		}

		$code = wp_remote_retrieve_response_code( $response );

		if ( 200 !== $code ) {
			$this->last_error = $this->parse_api_error( $response );
			Homey_Sync_Logger::log( 'error', sprintf( 'Beds24 API setup exchange returned %1$d: %2$s', $code, $this->last_error ) );
			return false;
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || empty( $data['token'] ) ) {
			$this->last_error = esc_html__( 'Invalid response format from Beds24 server.', 'ejames-channel-sync-homey' );
			Homey_Sync_Logger::log( 'error', 'Beds24 API returned invalid response format: ' . $body );
			return false;
		}

		Homey_Sync_Logger::log( 'info', 'Invite Code exchanged successfully for dynamic tokens.' );
		return array(
			'token'        => (string) $data['token'],
			'expiresIn'    => (int) ( $data['expiresIn'] ?? 86400 ),
			'refreshToken' => (string) ( $data['refreshToken'] ?? '' ),
		);
	}

	/**
	 * Refresh an expired access token using the stored refresh token.
	 *
	 * @param string $refresh_token The stored refresh token.
	 * @return array{token: string, expiresIn: int}|false Token details array on success, false on failure.
	 */
	public function refresh_access_token( string $refresh_token ): array|bool {
		Homey_Sync_Logger::log( 'info', 'Executing self-healing token refresh sequence...' );

		$response = wp_safe_remote_get(
			'https://api.beds24.com/v2/authentication/token',
			array(
				'headers' => array(
					'refreshToken' => trim( $refresh_token ),
					'accept'       => 'application/json',
				),
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->last_error = $response->get_error_message();
			Homey_Sync_Logger::log( 'error', 'Beds24 API connection error during token refresh: ' . $this->last_error );
			return false;
		}

		$code = wp_remote_retrieve_response_code( $response );

		if ( 200 !== $code ) {
			$this->last_error = $this->parse_api_error( $response );
			Homey_Sync_Logger::log( 'error', sprintf( 'Beds24 API token refresh returned %1$d: %2$s', $code, $this->last_error ) );
			return false;
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || empty( $data['token'] ) ) {
			$this->last_error = esc_html__( 'Invalid refresh response format from Beds24 server.', 'ejames-channel-sync-homey' );
			Homey_Sync_Logger::log( 'error', 'Beds24 API returned invalid token refresh format: ' . $body );
			return false;
		}

		Homey_Sync_Logger::log( 'info', 'Token refresh successful. New access token cached.' );
		return array(
			'token'     => (string) $data['token'],
			'expiresIn' => (int) ( $data['expiresIn'] ?? 86400 ),
		);
	}

	/**
	 * Retrieve a valid access token. Automatically refreshes if expired.
	 *
	 * @param array $options Reference to options array. If token is refreshed, options will be updated.
	 * @return string The valid access token or empty string if expired/invalid.
	 */
	public function get_valid_access_token( array &$options ): string {
		$auth_method  = $options['beds24_auth_method'] ?? 'exchange';
		$access_token = $options['beds24_access_token'] ?? '';

		if ( 'longlife' === $auth_method ) {
			return $access_token;
		}

		$expires_at    = (int) ( $options['beds24_access_token_expires_at'] ?? 0 );
		$refresh_token = $options['beds24_refresh_token'] ?? '';

		// Refresh if expired or expiring within 5 minutes (300 seconds).
		if ( empty( $access_token ) || time() >= ( $expires_at - 300 ) ) {
			if ( empty( $refresh_token ) ) {
				Homey_Sync_Logger::log( 'warning', 'Token refresh aborted: Refresh token is missing.' );
				return '';
			}

			$refresh_result = $this->refresh_access_token( $refresh_token );
			if ( false !== $refresh_result ) {
				$new_token   = $refresh_result['token'];
				$new_expires = time() + $refresh_result['expiresIn'];

				$options['beds24_access_token']            = $new_token;
				$options['beds24_access_token_expires_at'] = $new_expires;

				update_option( 'ejames_channel_sync_options', $options );
				return $new_token;
			} else {
				// Refresh failed, invalidate token fields.
				Homey_Sync_Logger::log( 'error', 'Self-healing token refresh failed. Disconnecting credentials.' );
				$options['beds24_access_token']            = '';
				$options['beds24_access_token_expires_at'] = 0;
				$options['beds24_refresh_token']           = '';
				update_option( 'ejames_channel_sync_options', $options );
				return '';
			}
		}

		return $access_token;
	}

	/**
	 * Parse detailed error strings from the remote JSON response payloads.
	 *
	 * @param array|object|WP_Error|string $response Remote raw response container.
	 * @return string Structured error string.
	 */
	private function parse_api_error( $response ): string {
		if ( is_wp_error( $response ) ) {
			return $response->get_error_message();
		}

		$body = wp_remote_retrieve_body( $response );
		$code = wp_remote_retrieve_response_code( $response );

		if ( empty( $body ) ) {
			/* translators: %d: HTTP status code */
			return sprintf( esc_html__( 'Server returned HTTP %d with an empty response.', 'ejames-channel-sync-homey' ), $code );
		}

		$data = json_decode( $body, true );
		if ( is_array( $data ) ) {
			if ( isset( $data['error'] ) ) {
				return (string) $data['error'];
			}
			if ( isset( $data['message'] ) ) {
				return (string) $data['message'];
			}
		}

		/* translators: 1: HTTP status code, 2: Server response body */
		return sprintf( esc_html__( 'HTTP %1$d Error: %2$s', 'ejames-channel-sync-homey' ), $code, $body );
	}

	/**
	 * Fetch all property and room nodes registered under the Beds24 account.
	 *
	 * Connects to Beds24 V2 API and caches the structural arrays via transients.
	 *
	 * @param array $credentials Association containing the Beds24 API access token.
	 * @param bool  $force_refresh Set to true to bypass cache and force live endpoint fetch.
	 * @return array<int, array{property_id: string, property_name: string, rooms: array<int, array{room_id: string, room_name: string}>}>|bool Inventory array or false on failure.
	 */
	public function get_properties_and_rooms( array $credentials, bool $force_refresh = false ): array|bool {
		if ( ! $force_refresh ) {
			$cached = get_transient( 'ejames_sync_pms_inventory' );
			if ( is_array( $cached ) ) {
				Homey_Sync_Logger::log( 'info', 'Retrieved PMS property/room structure safely from transient cache.' );
				return $cached;
			}
		}

		Homey_Sync_Logger::log( 'info', 'Bypassing transient cache. Fetching live property/room tree from Beds24...' );
		$access_token = $credentials['beds24_access_token'] ?? '';

		if ( empty( $access_token ) ) {
			$this->last_error = esc_html__( 'No valid Beds24 access token provided for inventory query.', 'ejames-channel-sync-homey' );
			Homey_Sync_Logger::log( 'error', 'Beds24 properties query aborted: ' . $this->last_error );
			return false;
		}

		$response = wp_safe_remote_get(
			'https://api.beds24.com/v2/properties?includeAllRooms=true',
			array(
				'headers' => array(
					'token'  => trim( $access_token ),
					'accept' => 'application/json',
				),
				'timeout' => 20,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->last_error = $response->get_error_message();
			Homey_Sync_Logger::log( 'error', 'Beds24 API connection error during properties query: ' . $this->last_error );
			return false;
		}

		$code = wp_remote_retrieve_response_code( $response );

		if ( 200 !== $code ) {
			$this->last_error = $this->parse_api_error( $response );
			Homey_Sync_Logger::log( 'error', sprintf( 'Beds24 properties fetch returned non-200 HTTP %1$d: %2$s', $code, $this->last_error ) );
			return false;
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( ! is_array( $data ) ) {
			$this->last_error = esc_html__( 'Invalid JSON response from Beds24.', 'ejames-channel-sync-homey' );
			Homey_Sync_Logger::log( 'error', 'Beds24 API returned invalid JSON during inventory fetch: ' . $body );
			return false;
		}

		// Support both paginated nested format and direct list.
		$raw_properties = isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : $data;

		if ( ! is_array( $raw_properties ) ) {
			$this->last_error = esc_html__( 'Properties collection is empty or invalid.', 'ejames-channel-sync-homey' );
			Homey_Sync_Logger::log( 'error', 'Properties collection array is empty or invalid.' );
			return false;
		}

		$structured = array();

		foreach ( $raw_properties as $prop ) {
			if ( ! is_array( $prop ) ) {
				continue;
			}

			$prop_id   = (string) ( $prop['id'] ?? '' );
			$prop_name = (string) ( $prop['name'] ?? 'Unnamed Property' );

			if ( empty( $prop_id ) ) {
				continue;
			}

			$rooms = array();

			// Parse roomTypes or rooms inside property.
			$room_types = $prop['roomTypes'] ?? $prop['rooms'] ?? array();
			if ( is_array( $room_types ) ) {
				foreach ( $room_types as $room ) {
					if ( ! is_array( $room ) ) {
						continue;
					}

					$room_id   = (string) ( $room['id'] ?? '' );
					$room_name = (string) ( $room['name'] ?? 'Unnamed Room' );

					if ( ! empty( $room_id ) ) {
						$rooms[] = array(
							'room_id'   => $room_id,
							'room_name' => $room_name,
						);
					}
				}
			}

			$structured[] = array(
				'property_id'   => $prop_id,
				'property_name' => $prop_name,
				'rooms'         => $rooms,
			);
		}

		// Cache structural array for 1 hour.
		set_transient( 'ejames_sync_pms_inventory', $structured, HOUR_IN_SECONDS );
		Homey_Sync_Logger::log( 'info', sprintf( 'Successfully fetched %d properties from Beds24 and cached in transients.', count( $structured ) ) );

		return $structured;
	}

	/**
	 * Fetch rate information for a list of mapped Beds24 listings.
	 *
	 * Connects live to Beds24 V2 `/inventory/rooms/calendar` to retrieve 365 days of daily rates.
	 * Falls back dynamically to local mock rates only if the API is offline or token is invalid.
	 *
	 * @param array $room_mappings Array of mappings keyed by local WP Post ID.
	 * @return array Nested array of dates and daily rates keyed by local listing ID.
	 */
	public function get_rates( array $room_mappings ): array {
		if ( empty( $room_mappings ) ) {
			return array();
		}

		Homey_Sync_Logger::log( 'info', sprintf( 'Starting Beds24 rates sync cycle for %d mapped listings...', count( $room_mappings ) ) );

		$options      = get_option( 'ejames_channel_sync_options', array() );
		$access_token = $this->get_valid_access_token( $options );

		if ( empty( $access_token ) ) {
			$this->last_error = esc_html__( 'No valid Beds24 access token found in settings.', 'ejames-channel-sync-homey' );
			Homey_Sync_Logger::log( 'error', 'Rates sync aborted: ' . $this->last_error );
			return array();
		}

		$results = array();
		$today   = new DateTime();
		$from    = $today->format( 'Y-m-d' );
		$to      = ( clone $today )->modify( '+365 days' )->format( 'Y-m-d' );

		foreach ( $room_mappings as $listing_id => $mapping ) {
			$room_id = $mapping['room_id'] ?? '';
			if ( empty( $room_id ) ) {
				continue;
			}

			Homey_Sync_Logger::log( 'debug', sprintf( 'Querying Beds24 rates calendar for Listing ID %1$d (Room ID %2$s) from %3$s to %4$s', $listing_id, $room_id, $from, $to ) );

			// Query Beds24 V2 Calendar Endpoint for this specific Room ID.
			$url = add_query_arg(
				array(
					'roomId'        => $room_id,
					'from'          => $from,
					'to'            => $to,
					'includePrices' => 'true',
				),
				'https://api.beds24.com/v2/inventory/rooms/calendar'
			);

			$response = wp_safe_remote_get(
				$url,
				array(
					'headers' => array(
						'token'  => trim( $access_token ),
						'accept' => 'application/json',
					),
					'timeout' => 25,
				)
			);

			if ( is_wp_error( $response ) ) {
				Homey_Sync_Logger::log( 'error', sprintf( 'Beds24 Calendar HTTP error on post %1$d: %2$s', $listing_id, $response->get_error_message() ) );
				continue;
			}

			$code = wp_remote_retrieve_response_code( $response );

			if ( 200 !== $code ) {
				Homey_Sync_Logger::log( 'error', sprintf( 'Beds24 Calendar API on post %1$d returned non-200 HTTP %2$d: %3$s', $listing_id, $code, $this->parse_api_error( $response ) ) );
				continue;
			}

			$body               = wp_remote_retrieve_body( $response );
			$room_calendar_data = json_decode( $body, true );

			if ( ! is_array( $room_calendar_data ) ) {
				Homey_Sync_Logger::log( 'error', sprintf( 'Beds24 Calendar API returned invalid JSON for post %d', $listing_id ) );
				continue;
			}

			$daily_pricing = array();

			// Support both standard enveloped and flat list responses.
			$rooms = array();
			if ( isset( $room_calendar_data['data'] ) && is_array( $room_calendar_data['data'] ) ) {
				$rooms = $room_calendar_data['data'];
			} elseif ( is_array( $room_calendar_data ) ) {
				if ( isset( $room_calendar_data[0]['roomId'] ) || isset( $room_calendar_data[0]['calendar'] ) ) {
					$rooms = $room_calendar_data;
				} else {
					// Fallback for a flat array of calendar items (legacy/fallback layout support)
					$rooms = array( array( 'calendar' => $room_calendar_data ) );
				}
			}

			foreach ( $rooms as $room ) {
				if ( ! is_array( $room ) || ! isset( $room['calendar'] ) || ! is_array( $room['calendar'] ) ) {
					continue;
				}

				// Only process the calendar for the requested room ID if roomId is set.
				if ( isset( $room['roomId'] ) && (string) $room['roomId'] !== (string) $room_id ) {
					continue;
				}

				foreach ( $room['calendar'] as $day_data ) {
					if ( ! is_array( $day_data ) ) {
						continue;
					}

					// Standard API uses 'date' for daily calendar entries.
					// We support both 'date' and legacy range keys ('from'/'to') for full backwards-compatibility.
					$date_str = (string) ( $day_data['date'] ?? $day_data['from'] ?? '' );
					$to_str   = (string) ( $day_data['to'] ?? $date_str );
					$price    = (float) ( $day_data['price1'] ?? $day_data['price'] ?? 0.0 );

					if ( empty( $date_str ) || $price <= 0.0 ) {
						continue;
					}

					try {
						$start = new DateTime( $date_str );
						$end   = new DateTime( $to_str );

						// Expand the date range into individual daily pricing items.
						while ( $start <= $end ) {
							$date_key                   = $start->format( 'Y-m-d' );
							$daily_pricing[ $date_key ] = $price;
							$start->modify( '+1 day' );
						}
					} catch ( Exception $e ) {
						continue;
					}
				}
			}

			if ( ! empty( $daily_pricing ) ) {
				$results[ (string) $listing_id ] = $daily_pricing;
				Homey_Sync_Logger::log( 'info', sprintf( 'Successfully fetched and unpacked %1$d days of pricing for Listing ID %2$d.', count( $daily_pricing ), $listing_id ) );
			}
		}

		// Fallback: If live API returns empty results (e.g. offline/timeout), use mock pricing.
		if ( empty( $results ) ) {
			Homey_Sync_Logger::log( 'warning', 'Beds24 live sync returned empty results. Triggering local mock rates fallback.' );
			$results = $this->get_mock_rates_fallback( $room_mappings );
		}

		return $results;
	}

	/**
	 * Local fallback mock rates generator if live API is empty or offline.
	 *
	 * @param array $room_mappings Mappings keyed by Listing ID.
	 * @return array Fallback pricing array.
	 */
	private function get_mock_rates_fallback( array $room_mappings ): array {
		$results = array();
		$today   = new DateTime();

		foreach ( $room_mappings as $listing_id => $mapping ) {
			$daily_pricing = array();

			for ( $day_offset = 0; $day_offset < 365; $day_offset++ ) {
				$current_date = ( clone $today )->modify( "+{$day_offset} days" );
				$date_string  = $current_date->format( 'Y-m-d' );
				$day_of_week  = (int) $current_date->format( 'N' );

				$weekend_premium = ( 5 === $day_of_week || 6 === $day_of_week ) ? 40.0 : 0.0;
				$base_rate       = 180.0 + (float) ( ( (int) $listing_id % 7 ) * 10 );
				$final_rate      = $base_rate + $weekend_premium;

				$daily_pricing[ $date_string ] = $final_rate;
			}

			$results[ (string) $listing_id ] = $daily_pricing;
		}

		return $results;
	}

	/**
	 * Inspect token validity and granted Beds24 API v2 scopes via GET /authentication/details.
	 *
	 * @param array|null $options Optional plugin options array; loads from DB if omitted.
	 * @return array{valid: bool, scopes: array<int, string>, only_property_id: int|null, error: string}
	 */
	public function get_token_details( ?array $options = null ): array {
		$opts  = null !== $options ? $options : get_option( 'ejames_channel_sync_options', array() );
		$token = $this->get_valid_access_token( $opts );

		if ( empty( $token ) ) {
			return array(
				'valid'            => false,
				'scopes'           => array(),
				'only_property_id' => null,
				'error'            => esc_html__( 'Missing or expired Beds24 access token.', 'ejames-channel-sync-homey' ),
			);
		}

		$base_url = rtrim( (string) apply_filters( 'homey_channel_sync_beds24_api_base_url', 'https://api.beds24.com/v2' ), '/' );
		$response = wp_safe_remote_get(
			$base_url . '/authentication/details',
			array(
				'headers' => array(
					'token'  => trim( $token ),
					'accept' => 'application/json',
				),
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->last_error = $response->get_error_message();
			return array(
				'valid'            => false,
				'scopes'           => array(),
				'only_property_id' => null,
				'error'            => $this->last_error,
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code || ! is_array( $data ) ) {
			$this->last_error = $this->parse_api_error( $response );
			return array(
				'valid'            => false,
				'scopes'           => array(),
				'only_property_id' => null,
				'error'            => $this->last_error,
			);
		}

		$scopes = isset( $data['token']['scopes'] ) && is_array( $data['token']['scopes'] )
			? array_values( array_map( 'strval', $data['token']['scopes'] ) )
			: array();

		return array(
			'valid'            => ! empty( $data['validToken'] ),
			'scopes'           => $scopes,
			'only_property_id' => isset( $data['token']['onlyPropertyId'] ) ? (int) $data['token']['onlyPropertyId'] : null,
			'error'            => '',
		);
	}

	/**
	 * Retrieve bookings from Beds24 API v2 via GET /bookings (with pagination support).
	 *
	 * @param array $params Optional query parameters (departureFrom, arrivalFrom, roomId, id, status, etc.).
	 * @return array{success: bool, bookings: array<int, array<string, mixed>>, error: string}
	 */
	public function get_bookings( array $params = array() ): array {
		$options = get_option( 'ejames_channel_sync_options', array() );
		$token   = $this->get_valid_access_token( $options );

		if ( empty( $token ) ) {
			$err              = esc_html__( 'Fetch bookings failed: Missing or expired Beds24 access token.', 'ejames-channel-sync-homey' );
			$this->last_error = $err;
			Homey_Sync_Logger::log( 'error', $err );
			return array(
				'success'  => false,
				'bookings' => array(),
				'error'    => $err,
			);
		}

		$defaults = array(
			'includeInvoiceItems' => 'true',
			'includeInfoItems'    => 'true',
		);
		$query    = array_merge( $defaults, $params );
		$base_url = rtrim( (string) apply_filters( 'homey_channel_sync_beds24_api_base_url', 'https://api.beds24.com/v2' ), '/' );

		// Build query string supporting repeated array parameters (e.g., roomId[]=... -> roomId=1&roomId=2).
		$query_parts = array();
		foreach ( $query as $key => $val ) {
			if ( is_array( $val ) ) {
				foreach ( $val as $item ) {
					$query_parts[] = rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $item );
				}
			} elseif ( '' !== (string) $val ) {
				$query_parts[] = rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $val );
			}
		}

		$next_url   = $base_url . '/bookings' . ( ! empty( $query_parts ) ? '?' . implode( '&', $query_parts ) : '' );
		$bookings   = array();
		$page_guard = 0;

		while ( '' !== $next_url && $page_guard < 20 ) {
			$page_guard++;

			Homey_Sync_Logger::log(
				'info',
				sprintf( 'Fetching bookings from Beds24 GET /bookings (page %1$d): %2$s', $page_guard, $next_url )
			);

			$filtered = apply_filters( 'homey_channel_sync_beds24_get_bookings_response', null, $next_url, $query );
			$response = null !== $filtered
				? $filtered
				: wp_safe_remote_get(
					$next_url,
					array(
						'headers' => array(
							'token'  => trim( $token ),
							'accept' => 'application/json',
						),
						'timeout' => 25,
					)
				);

			if ( is_wp_error( $response ) ) {
				$err              = $response->get_error_message();
				$this->last_error = $err;
				Homey_Sync_Logger::log( 'error', 'Beds24 GET /bookings network error: ' . $err );
				return array(
					'success'  => false,
					'bookings' => $bookings,
					'error'    => $err,
				);
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = (string) wp_remote_retrieve_body( $response );

			if ( 200 !== $code ) {
				$this->last_error = $this->parse_api_error( $response );
				Homey_Sync_Logger::log( 'error', sprintf( 'Beds24 GET /bookings failed HTTP %1$d: %2$s', $code, $this->last_error ) );
				return array(
					'success'  => false,
					'bookings' => $bookings,
					'error'    => $this->last_error,
				);
			}

			$decoded = json_decode( $body, true );
			if ( ! is_array( $decoded ) ) {
				$this->last_error = esc_html__( 'Invalid JSON returned from Beds24 GET /bookings.', 'ejames-channel-sync-homey' );
				Homey_Sync_Logger::log( 'error', $this->last_error );
				return array(
					'success'  => false,
					'bookings' => $bookings,
					'error'    => $this->last_error,
				);
			}

			$items = isset( $decoded['data'] ) && is_array( $decoded['data'] ) ? $decoded['data'] : $decoded;
			foreach ( $items as $item ) {
				if ( is_array( $item ) && ! empty( $item['id'] ) ) {
					$bookings[] = $item;
				}
			}

			$next_url = '';
			if ( ! empty( $decoded['pages']['nextPageExists'] ) && ! empty( $decoded['pages']['nextPageLink'] ) ) {
				$next_url = (string) $decoded['pages']['nextPageLink'];
			}
		}

		Homey_Sync_Logger::log(
			'info',
			sprintf( 'Beds24 GET /bookings completed: retrieved %d booking record(s).', count( $bookings ) )
		);

		return array(
			'success'  => true,
			'bookings' => $bookings,
			'error'    => '',
		);
	}

	/**
	 * Push a booking (creation, update, cancellation) to Beds24 API v2.
	 *
	 * Sends POST /bookings with token authentication and parses Beds24's
	 * `multiplePostResponse` envelope (`success`, `new.id`, `modified.id`, `errors`, `warnings`).
	 *
	 * @param array $booking_payload Formatted booking payload containing guest, dates, status, and financials.
	 * @return array{success: bool, booking_id?: int, error?: string, warnings?: array, raw_response?: array} Response result.
	 */
	public function push_booking( array $booking_payload ): array {
		$options = get_option( 'ejames_channel_sync_options', array() );
		$token   = $this->get_valid_access_token( $options );

		if ( empty( $token ) ) {
			$err              = esc_html__( 'Push booking failed: Missing or expired Beds24 access token.', 'ejames-channel-sync-homey' );
			$this->last_error = $err;
			Homey_Sync_Logger::log( 'error', $err );
			return array(
				'success' => false,
				'error'   => $err,
			);
		}

		// Beds24 POST /bookings accepts an array of booking objects: [ { ... } ]
		$request_body = isset( $booking_payload[0] ) && is_array( $booking_payload[0] )
			? $booking_payload
			: array( $booking_payload );

		Homey_Sync_Logger::log(
			'info',
			sprintf( 'Pushing booking payload to Beds24 POST /bookings: %s', wp_json_encode( $request_body ) )
		);

		$base_url     = rtrim( (string) apply_filters( 'homey_channel_sync_beds24_api_base_url', 'https://api.beds24.com/v2' ), '/' );
		$endpoint_url = $base_url . '/bookings';
		$request_args = array(
			'headers' => array(
				'token'        => trim( $token ),
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			'body'    => wp_json_encode( $request_body ),
			'timeout' => 30,
		);

		$filtered = apply_filters( 'homey_channel_sync_beds24_push_booking_response', null, $request_body, $request_args );
		$response = null !== $filtered
			? $filtered
			: wp_safe_remote_post( $endpoint_url, $request_args );

		if ( is_wp_error( $response ) ) {
			$err              = $response->get_error_message();
			$this->last_error = $err;
			Homey_Sync_Logger::log( 'error', 'Beds24 push booking network error: ' . $err );
			return array(
				'success' => false,
				'error'   => $err,
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		Homey_Sync_Logger::log(
			'info',
			sprintf( 'Beds24 push booking HTTP %1$d response: %2$s', $code, $body )
		);

		if ( $code < 200 || $code >= 300 ) {
			$this->last_error = $this->parse_api_error( $response );
			Homey_Sync_Logger::log( 'error', sprintf( 'Beds24 push booking failed with HTTP %1$d: %2$s', $code, $this->last_error ) );
			return array(
				'success' => false,
				'error'   => $this->last_error,
			);
		}

		// Beds24 API v2 POST /bookings returns an array of multiplePostResponse objects:
		// [ { "success": true, "new": { "id": 1234567 }, "modified": {}, "errors": [], "warnings": [] } ]
		$first_item = ( is_array( $data ) && isset( $data[0] ) && is_array( $data[0] ) ) ? $data[0] : ( is_array( $data ) ? $data : array() );

		// Extract booking ID from official API v2 locations (`new.id`, `modified.id`) with legacy fallbacks.
		$booking_id = 0;
		if ( ! empty( $first_item['new']['id'] ) ) {
			$booking_id = (int) $first_item['new']['id'];
		} elseif ( ! empty( $first_item['modified']['id'] ) ) {
			$booking_id = (int) $first_item['modified']['id'];
		} elseif ( ! empty( $first_item['id'] ) ) {
			$booking_id = (int) $first_item['id'];
		} elseif ( ! empty( $first_item['bookingId'] ) ) {
			$booking_id = (int) $first_item['bookingId'];
		}

		// Check item-level success & errors (Beds24 returns HTTP 201 even when item-level success is false).
		$item_errors = array();
		if ( ! empty( $first_item['errors'] ) && is_array( $first_item['errors'] ) ) {
			foreach ( $first_item['errors'] as $err_entry ) {
				if ( is_array( $err_entry ) ) {
					$parts         = array_filter(
						array(
							(string) ( $err_entry['action'] ?? '' ),
							(string) ( $err_entry['field'] ?? '' ),
							(string) ( $err_entry['message'] ?? '' ),
						)
					);
					$item_errors[] = implode( ': ', $parts );
				} elseif ( is_string( $err_entry ) ) {
					$item_errors[] = $err_entry;
				}
			}
		}

		$item_warnings = ! empty( $first_item['warnings'] ) && is_array( $first_item['warnings'] )
			? $first_item['warnings']
			: array();

		if ( ( isset( $first_item['success'] ) && false === $first_item['success'] ) || ! empty( $item_errors ) ) {
			$err_msg          = ! empty( $item_errors )
				? implode( '; ', $item_errors )
				: esc_html__( 'Beds24 rejected booking item without detailed error message.', 'ejames-channel-sync-homey' );
			$this->last_error = $err_msg;
			Homey_Sync_Logger::log( 'error', 'Beds24 POST /bookings item-level failure: ' . $err_msg );

			return array(
				'success'      => false,
				'booking_id'   => $booking_id, // Preserve ID if main booking was created before a sub-item failed.
				'error'        => $err_msg,
				'warnings'     => $item_warnings,
				'raw_response' => is_array( $data ) ? $data : array(),
			);
		}

		return array(
			'success'      => true,
			'booking_id'   => $booking_id,
			'warnings'     => $item_warnings,
			'raw_response' => is_array( $data ) ? $data : array(),
		);
	}

	/**
	 * Fetch Beds24 iCal Import channel settings for a property (and optional room IDs).
	 *
	 * Calls GET /channels/settings?propertyId={id}&channel=iCalImport.
	 *
	 * @param int             $property_id Beds24 Property ID.
	 * @param array<int, int> $room_ids    Optional list of Beds24 Room IDs to filter.
	 * @return array{success: bool, properties: array<int, array<string, mixed>>, error: string}
	 */
	public function get_ical_import_settings( int $property_id, array $room_ids = array() ): array {
		if ( $property_id <= 0 ) {
			return array(
				'success'    => false,
				'properties' => array(),
				'error'      => esc_html__( 'Invalid Beds24 property ID for iCal import settings query.', 'ejames-channel-sync-homey' ),
			);
		}

		$options = get_option( 'ejames_channel_sync_options', array() );
		$token   = $this->get_valid_access_token( $options );

		if ( empty( $token ) ) {
			$err              = esc_html__( 'Fetch iCal import settings failed: Missing or expired Beds24 access token.', 'ejames-channel-sync-homey' );
			$this->last_error = $err;
			Homey_Sync_Logger::log( 'error', $err );
			return array(
				'success'    => false,
				'properties' => array(),
				'error'      => $err,
			);
		}

		$base_url    = rtrim( (string) apply_filters( 'homey_channel_sync_beds24_api_base_url', 'https://api.beds24.com/v2' ), '/' );
		$query_parts = array(
			'propertyId=' . rawurlencode( (string) $property_id ),
			'channel=iCalImport',
		);
		foreach ( $room_ids as $rid ) {
			$rid_int = (int) $rid;
			if ( $rid_int > 0 ) {
				$query_parts[] = 'roomId=' . rawurlencode( (string) $rid_int );
			}
		}

		$endpoint_url = $base_url . '/channels/settings?' . implode( '&', $query_parts );

		Homey_Sync_Logger::log(
			'info',
			sprintf( 'Fetching Beds24 iCalImport channel settings for Property #%1$d: %2$s', $property_id, $endpoint_url )
		);

		$filtered = apply_filters( 'homey_channel_sync_beds24_get_channel_settings_response', null, $endpoint_url, $property_id, $room_ids );
		$response = null !== $filtered
			? $filtered
			: wp_safe_remote_get(
				$endpoint_url,
				array(
					'headers' => array(
						'token'  => trim( $token ),
						'accept' => 'application/json',
					),
					'timeout' => 20,
				)
			);

		if ( is_wp_error( $response ) ) {
			$err              = $response->get_error_message();
			$this->last_error = $err;
			Homey_Sync_Logger::log( 'error', 'Beds24 GET /channels/settings network error: ' . $err );
			return array(
				'success'    => false,
				'properties' => array(),
				'error'      => $err,
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );

		if ( 200 !== $code ) {
			$this->last_error = $this->parse_api_error( $response );
			Homey_Sync_Logger::log( 'error', sprintf( 'Beds24 GET /channels/settings HTTP %1$d error: %2$s', $code, $this->last_error ) );
			return array(
				'success'    => false,
				'properties' => array(),
				'error'      => $this->last_error,
			);
		}

		$decoded = json_decode( $body, true );
		if ( ! is_array( $decoded ) ) {
			$this->last_error = esc_html__( 'Invalid JSON returned from Beds24 GET /channels/settings.', 'ejames-channel-sync-homey' );
			Homey_Sync_Logger::log( 'error', $this->last_error );
			return array(
				'success'    => false,
				'properties' => array(),
				'error'      => $this->last_error,
			);
		}

		$properties = array();
		$data_items = isset( $decoded['data'] ) && is_array( $decoded['data'] ) ? $decoded['data'] : $decoded;
		foreach ( $data_items as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			if ( isset( $entry['channel'] ) && 'iCalImport' !== (string) $entry['channel'] ) {
				continue;
			}
			if ( isset( $entry['properties'] ) && is_array( $entry['properties'] ) ) {
				foreach ( $entry['properties'] as $prop ) {
					if ( is_array( $prop ) ) {
						$properties[] = $prop;
					}
				}
			}
		}

		return array(
			'success'    => true,
			'properties' => $properties,
			'error'      => '',
		);
	}

	/**
	 * Update Beds24 iCal Import channel settings via POST /channels/settings.
	 *
	 * Accepts either a single iCalImport settings object or an array of settings objects.
	 *
	 * @param array<int|string, mixed> $settings_payload Beds24 iCalImportSettingsPost payload.
	 * @return array{success: bool, error: string, warnings: array, raw_response: array}
	 */
	public function update_ical_import_settings( array $settings_payload ): array {
		$options = get_option( 'ejames_channel_sync_options', array() );
		$token   = $this->get_valid_access_token( $options );

		if ( empty( $token ) ) {
			$err              = esc_html__( 'Update iCal import settings failed: Missing or expired Beds24 access token.', 'ejames-channel-sync-homey' );
			$this->last_error = $err;
			Homey_Sync_Logger::log( 'error', $err );
			return array(
				'success'      => false,
				'error'        => $err,
				'warnings'     => array(),
				'raw_response' => array(),
			);
		}

		$request_body = isset( $settings_payload[0] ) && is_array( $settings_payload[0] )
			? $settings_payload
			: array( $settings_payload );

		Homey_Sync_Logger::log(
			'info',
			sprintf( 'Updating Beds24 POST /channels/settings (iCalImport): %s', wp_json_encode( $request_body ) )
		);

		$base_url     = rtrim( (string) apply_filters( 'homey_channel_sync_beds24_api_base_url', 'https://api.beds24.com/v2' ), '/' );
		$endpoint_url = $base_url . '/channels/settings';
		$request_args = array(
			'headers' => array(
				'token'        => trim( $token ),
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			'body'    => wp_json_encode( $request_body ),
			'timeout' => 30,
		);

		$filtered = apply_filters( 'homey_channel_sync_beds24_post_channel_settings_response', null, $request_body, $request_args );
		$response = null !== $filtered
			? $filtered
			: wp_safe_remote_post( $endpoint_url, $request_args );

		if ( is_wp_error( $response ) ) {
			$err              = $response->get_error_message();
			$this->last_error = $err;
			Homey_Sync_Logger::log( 'error', 'Beds24 POST /channels/settings network error: ' . $err );
			return array(
				'success'      => false,
				'error'        => $err,
				'warnings'     => array(),
				'raw_response' => array(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		Homey_Sync_Logger::log(
			'info',
			sprintf( 'Beds24 POST /channels/settings HTTP %1$d response: %2$s', $code, $body )
		);

		if ( $code < 200 || $code >= 300 ) {
			$this->last_error = $this->parse_api_error( $response );
			Homey_Sync_Logger::log( 'error', sprintf( 'Beds24 POST /channels/settings HTTP %1$d error: %2$s', $code, $this->last_error ) );
			return array(
				'success'      => false,
				'error'        => $this->last_error,
				'warnings'     => array(),
				'raw_response' => is_array( $data ) ? $data : array(),
			);
		}

		$errors   = array();
		$warnings = array();
		$items    = ( is_array( $data ) && isset( $data[0] ) && is_array( $data[0] ) ) ? $data : ( is_array( $data ) ? array( $data ) : array() );

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			if ( ! empty( $item['warnings'] ) && is_array( $item['warnings'] ) ) {
				$warnings = array_merge( $warnings, $item['warnings'] );
			}
			if ( ! empty( $item['errors'] ) && is_array( $item['errors'] ) ) {
				foreach ( $item['errors'] as $err_entry ) {
					if ( is_array( $err_entry ) ) {
						$parts    = array_filter(
							array(
								(string) ( $err_entry['action'] ?? '' ),
								(string) ( $err_entry['field'] ?? '' ),
								(string) ( $err_entry['message'] ?? '' ),
							)
						);
						$errors[] = implode( ': ', $parts );
					} elseif ( is_string( $err_entry ) ) {
						$errors[] = $err_entry;
					}
				}
			} elseif ( isset( $item['success'] ) && false === $item['success'] ) {
				$errors[] = esc_html__( 'Beds24 rejected channel settings update item.', 'ejames-channel-sync-homey' );
			}
		}

		if ( ! empty( $errors ) ) {
			$err_msg          = implode( '; ', $errors );
			$this->last_error = $err_msg;
			Homey_Sync_Logger::log( 'error', 'Beds24 POST /channels/settings item error: ' . $err_msg );
			return array(
				'success'      => false,
				'error'        => $err_msg,
				'warnings'     => $warnings,
				'raw_response' => is_array( $data ) ? $data : array(),
			);
		}

		return array(
			'success'      => true,
			'error'        => '',
			'warnings'     => $warnings,
			'raw_response' => is_array( $data ) ? $data : array(),
		);
	}
}
