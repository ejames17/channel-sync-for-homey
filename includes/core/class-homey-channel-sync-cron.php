<?php
/**
 * Cron Manager Class.
 *
 * Coordinates scheduled daily pricing updates from external channel managers.
 * Integrates WP-Cron with custom execution routines and exposes the manual AJAX
 * trigger endpoints.
 *
 * @package HomeyChannelSync
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Cron Manager Class.
 *
 * Coordinates scheduled daily pricing updates from external channel managers.
 * Integrates WP-Cron with custom execution routines and exposes the manual AJAX
 * trigger endpoints.
 *
 * @package HomeyChannelSync
 */
class Homey_Channel_Sync_Cron {

	/**
	 * Options array cache.
	 *
	 * @var array<string, mixed>
	 */
	private array $options;

	/**
	 * Constructor.
	 *
	 * Registers action hooks, filters, and Ajax listeners.
	 */
	public function __construct() {
		$this->options = get_option( 'ejames_channel_sync_options', array() );

		// Hook WP-Cron schedules and actions.
		add_filter( 'cron_schedules', array( $this, 'filter_cron_schedules' ) );
		add_action( 'ejames_channel_sync_cron_hook', array( $this, 'run_synchronization' ) );

		// Register Manual AJAX execution endpoint.
		add_action( 'wp_ajax_ejames_channel_sync_run_now', array( $this, 'ajax_run_now' ) );
	}

	/**
	 * Filter scheduled hooks to append custom intervals.
	 *
	 * Registers 'monthly' interval if missing.
	 *
	 * @param array $schedules Standard WordPress Cron schedules.
	 * @return array Modified cron intervals.
	 */
	public function filter_cron_schedules( array $schedules ): array {
		if ( ! isset( $schedules['monthly'] ) ) {
			$schedules['monthly'] = array(
				'interval' => 30 * DAY_IN_SECONDS,
				'display'  => esc_html__( 'Once Monthly', 'ejames-channel-sync-homey' ),
			);
		}
		return $schedules;
	}

	/**
	 * Master execution sequence for rate synchronizations.
	 *
	 * Iterates over mapped listings, retrieves the latest pricing via the active
	 * adapter, and persists data to database structures.
	 *
	 * @return array{success: bool, updated: int, message: string} Status summary.
	 */
	public function run_synchronization(): array {
		$start_time    = microtime( true );
		$this->options = get_option( 'ejames_channel_sync_options', array() );

		// Stop execution if price override toggle is turned off.
		$price_sync_enabled = $this->options['feature_price_sync'] ?? '0';
		if ( '1' !== $price_sync_enabled ) {
			return array(
				'success' => false,
				'updated' => 0,
				'message' => esc_html__( 'Dynamic Price Sync feature is disabled in configuration.', 'ejames-channel-sync-homey' ),
			);
		}

		// Retrieve list of all listing records to map.
		$listings = get_posts(
			array(
				'post_type'      => 'listing',
				'posts_per_page' => -1,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
			)
		);

		if ( empty( $listings ) ) {
			return array(
				'success' => true,
				'updated' => 0,
				'message' => esc_html__( 'No Homey listings found to map.', 'ejames-channel-sync-homey' ),
			);
		}

		$mappings    = array();
		$listing_map = array();

		// Extract mapped property/room IDs.
		foreach ( $listings as $listing ) {
			$listing_id  = $listing->ID;
			$property_id = get_post_meta( $listing_id, '_homey_sync_cm_property_id', true );
			$room_id     = get_post_meta( $listing_id, '_homey_sync_cm_room_id', true );

			if ( ! empty( $property_id ) && ! empty( $room_id ) ) {
				$mappings[ $listing_id ]    = array(
					'property_id' => $property_id,
					'room_id'     => $room_id,
				);
				$listing_map[ $listing_id ] = $listing->post_title;
			}
		}

		if ( empty( $mappings ) ) {
			return array(
				'success' => false,
				'updated' => 0,
				'message' => esc_html__( 'No mappings have been configured for listing records.', 'ejames-channel-sync-homey' ),
			);
		}

		// Instantiate Adapter based on config.
		$active_channel = $this->options['active_channel'] ?? 'beds24';
		$adapter        = null;

		if ( 'beds24' === $active_channel ) {
			$adapter = new Homey_Channel_Sync_Beds24_Adapter();

			// Dynamically retrieve and auto-refresh the access token.
			$token = $adapter->get_valid_access_token( $this->options );
			if ( empty( $token ) ) {
				return array(
					'success' => false,
					'updated' => 0,
					'message' => esc_html__( 'Synchronization aborted: No valid Beds24 access token. Please authenticate in plugin settings.', 'ejames-channel-sync-homey' ),
				);
			}
		}

		if ( ! $adapter ) {
			return array(
				'success' => false,
				'updated' => 0,
				'message' => esc_html__( 'Selected Channel Manager is currently unavailable.', 'ejames-channel-sync-homey' ),
			);
		}

		// Fetch rates from the channel manager adapter.
		$retrieved_rates = $adapter->get_rates( $mappings );
		$updated_count   = 0;

		// Temporarily unhook homey-core's recursive post-meta save action to prevent severe memory exhaustion/recursion leaks during bulk sync.
		$has_action_added   = has_action( 'added_post_meta', array( 'Homey_Listing_Post_Type', 'save_guests_meta' ) );
		$has_action_updated = has_action( 'updated_post_meta', array( 'Homey_Listing_Post_Type', 'save_guests_meta' ) );

		if ( false !== $has_action_added ) {
			remove_action( 'added_post_meta', array( 'Homey_Listing_Post_Type', 'save_guests_meta' ), 10 );
		}
		if ( false !== $has_action_updated ) {
			remove_action( 'updated_post_meta', array( 'Homey_Listing_Post_Type', 'save_guests_meta' ), 10 );
		}

		foreach ( $retrieved_rates as $listing_id_str => $daily_rates ) {
			$listing_id = (int) $listing_id_str;
			if ( empty( $daily_rates ) || ! is_array( $daily_rates ) ) {
				continue;
			}

			// Verify if the listing is configured for nightly/daily bookings (skip hourly, weekly, monthly, etc.).
			$booking_type = get_post_meta( $listing_id, 'homey_booking_type', true );
			if ( ! empty( $booking_type ) && 'per_day' !== $booking_type && 'per_day_date' !== $booking_type ) {
				continue;
			}

			$this->sync_listing_rates( $listing_id, $daily_rates, $this->options, (string) $booking_type );

			$updated_count++;
		}

		// Re-hook the actions to preserve system state.
		if ( false !== $has_action_added ) {
			add_action( 'added_post_meta', array( 'Homey_Listing_Post_Type', 'save_guests_meta' ), 10, 4 );
		}
		if ( false !== $has_action_updated ) {
			add_action( 'updated_post_meta', array( 'Homey_Listing_Post_Type', 'save_guests_meta' ), 10, 4 );
		}

		$time_elapsed = round( microtime( true ) - $start_time, 2 );
		$log_entry    = array(
			'timestamp' => current_time( 'mysql' ),
			'updated'   => $updated_count,
			'elapsed'   => $time_elapsed,
			'status'    => 'success',
		);

		// Persist execution log history.
		$sync_logs = get_option( 'ejames_sync_execution_logs', array() );
		array_unshift( $sync_logs, $log_entry );
		$sync_logs = array_slice( $sync_logs, 0, 10 ); // Maintain only latest 10 runs.
		update_option( 'ejames_sync_execution_logs', $sync_logs );

		return array(
			'success' => true,
			'updated' => $updated_count,
			'message' => sprintf(
				/* translators: 1: Count of records, 2: Elapsed seconds */
				esc_html__( 'Rates synchronized successfully! Updated %1$d listings in %2$s seconds.', 'ejames-channel-sync-homey' ),
				$updated_count,
				(string) $time_elapsed
			),
		);
	}

	/**
	 * Persist raw PMS rates and computed adjusted direct web rates for a single listing.
	 *
	 * Preserves unmodified upstream PMS rates in `_homey_sync_raw_daily_rates`,
	 * resolves the effective Web Rate Adjustment rule, applies rounding/floors/filters,
	 * writes adjusted rates to Homey meta fields, stores `_homey_sync_applied_rate_rule`,
	 * and logs rule resolution, tie-breaks, and clamp warnings via Homey_Sync_Logger.
	 *
	 * @param int                       $listing_id      Homey listing post ID.
	 * @param array<string, float|int>  $raw_daily_rates Date => raw PMS rate map.
	 * @param array<string, mixed>|null $options         Optional plugin options override.
	 * @param string|null               $booking_type    Optional pre-fetched booking type meta.
	 * @return array<string, mixed> Adjustment summary returned by Homey_Channel_Sync_Rate_Adjuster.
	 */
	public function sync_listing_rates(
		int $listing_id,
		array $raw_daily_rates,
		?array $options = null,
		?string $booking_type = null
	): array {
		if ( null === $options ) {
			$options = get_option( 'ejames_channel_sync_options', array() );
		}
		if ( null === $booking_type ) {
			$booking_type = (string) get_post_meta( $listing_id, 'homey_booking_type', true );
		}

		// Preserve raw upstream channel manager rates before any web rate adjustment.
		update_post_meta( $listing_id, Homey_Channel_Sync_Rate_Adjuster::META_RAW_DAILY_RATES, $raw_daily_rates );

		// Compute adjusted daily rates using resolved precedence rule (Per-Listing > Subarea > Area/City > Global).
		$adjustment_result = Homey_Channel_Sync_Rate_Adjuster::adjust_daily_rates( $listing_id, $raw_daily_rates, $options );
		$adjusted_rates    = $adjustment_result['adjusted_rates'];
		$rule              = $adjustment_result['rule'];

		// Store adjusted dynamic rates array as meta.
		update_post_meta( $listing_id, '_homey_sync_daily_rates', $adjusted_rates );

		// Merge adjusted daily rates into Homey theme's native custom periods array.
		$custom_period = get_post_meta( $listing_id, 'homey_custom_period', true );
		if ( ! is_array( $custom_period ) ) {
			$custom_period = array();
		}

		foreach ( $adjusted_rates as $date_str => $rate ) {
			try {
				$date_obj  = new DateTime( (string) $date_str );
				$timestamp = $date_obj->getTimestamp();

				$custom_period[ $timestamp ] = array(
					'night_price'   => $rate,
					'weekend_price' => $rate,
					'guest_price'   => 0.0,
				);
			} catch ( Exception $e ) {
				continue;
			}
		}

		// Update the native Homey theme custom period meta field.
		update_post_meta( $listing_id, 'homey_custom_period', $custom_period );

		// Extract first day adjusted rate as listing's standard nightly base price override.
		reset( $adjusted_rates );
		$first_day_rate = current( $adjusted_rates );

		if ( false !== $first_day_rate ) {
			// Backup original base price before first override.
			$original_price  = get_post_meta( $listing_id, 'homey_night_price', true );
			$existing_backup = get_post_meta( $listing_id, '_homey_sync_original_night_price', true );

			if ( empty( $existing_backup ) && ! empty( $original_price ) ) {
				update_post_meta( $listing_id, '_homey_sync_original_night_price', (string) $original_price );
			}

			// Homey Theme custom field fields.
			if ( 'per_day_date' === $booking_type ) {
				$original_date_price  = get_post_meta( $listing_id, 'homey_day_date_price', true );
				$existing_date_backup = get_post_meta( $listing_id, '_homey_sync_original_day_date_price', true );
				if ( empty( $existing_date_backup ) && ! empty( $original_date_price ) ) {
					update_post_meta( $listing_id, '_homey_sync_original_day_date_price', (string) $original_date_price );
				}

				update_post_meta( $listing_id, 'homey_day_date_price', (string) $first_day_rate );
			} else {
				update_post_meta( $listing_id, 'homey_night_price', (string) $first_day_rate );
				update_post_meta( $listing_id, 'homey_nightly_price', (string) $first_day_rate ); // Keep backup.
			}
			// Also update a backup sync field.
			update_post_meta( $listing_id, '_homey_sync_base_price_override', (string) $first_day_rate );
		}

		// Store resolved adjustment metadata per listing for admin visibility and debugging.
		$now_string    = current_time( 'mysql' );
		$first_sample  = $adjustment_result['samples'][0] ?? null;
		$applied_meta  = array(
			'source'        => $rule['source'] ?? 'disabled',
			'excluded_by'   => $rule['excluded_by'] ?? '',
			'mode'          => $rule['mode'] ?? 'none',
			'value'         => $rule['value'] ?? 0.0,
			'rounding'      => $rule['rounding'] ?? 'nearest',
			'min_floor'     => $rule['min_floor'] ?? '',
			'taxonomy'      => $rule['taxonomy'] ?? '',
			'term_id'       => $rule['term_id'] ?? 0,
			'term_name'     => $rule['term_name'] ?? '',
			'label'         => $rule['label'] ?? '',
			'applied_at'    => $now_string,
			'clamped_count' => (int) $adjustment_result['clamped_count'],
			'sample_raw'    => is_array( $first_sample ) ? (float) $first_sample['raw'] : null,
			'sample_adj'    => is_array( $first_sample ) ? (float) $first_sample['adjusted'] : null,
		);
		update_post_meta( $listing_id, Homey_Channel_Sync_Rate_Adjuster::META_APPLIED_RULE, $applied_meta );

		// Log rule resolution, sample transformations, tie-breaks, and floor clamps.
		$this->log_rate_adjustment_summary( $listing_id, $adjustment_result );

		// Update timestamp marker.
		update_post_meta( $listing_id, '_homey_sync_last_synced_at', $now_string );

		return $adjustment_result;
	}

	/**
	 * Record Web Rate Adjustment telemetry to Homey_Sync_Logger.
	 *
	 * @param int                  $listing_id        Homey listing post ID.
	 * @param array<string, mixed> $adjustment_result Output from adjust_daily_rates().
	 */
	private function log_rate_adjustment_summary( int $listing_id, array $adjustment_result ): void {
		if ( ! class_exists( 'Homey_Sync_Logger' ) ) {
			return;
		}

		$rule    = $adjustment_result['rule'] ?? array();
		$source  = (string) ( $rule['source'] ?? 'disabled' );
		$label   = (string) ( $rule['label'] ?? $source );
		$samples = $adjustment_result['samples'] ?? array();

		$sample_parts = array();
		foreach ( $samples as $s ) {
			$sample_parts[] = sprintf(
				'%s: $%0.2f -> $%0.2f',
				(string) $s['date'],
				(float) $s['raw'],
				(float) $s['adjusted']
			);
		}
		$sample_str = ! empty( $sample_parts ) ? implode( ', ', $sample_parts ) : 'none';

		Homey_Sync_Logger::log(
			'info',
			sprintf(
				'Rate Sync Listing #%d | Rule Source: %s (%s) | Samples: %s',
				$listing_id,
				$source,
				$label,
				$sample_str
			)
		);

		// Log deterministic multi-term tie-break if multiple taxonomy terms matched.
		$tie_break = $rule['tie_break'] ?? array();
		if ( is_array( $tie_break ) && count( $tie_break ) > 1 ) {
			$matched_labels = array();
			foreach ( $tie_break as $tb ) {
				$matched_labels[] = sprintf( '%s (ID:%d, #%d)', (string) $tb['term_name'], (int) $tb['term_id'], (int) $tb['priority_index'] + 1 );
			}
			Homey_Sync_Logger::log(
				'info',
				sprintf(
					'Rate Adjustment Multi-Term Tie-Break Listing #%d (%s): matched [%s]; selected highest-priority rule %s (ID:%d).',
					$listing_id,
					(string) ( $rule['taxonomy'] ?? '' ),
					implode( ', ', $matched_labels ),
					(string) ( $rule['term_name'] ?? '' ),
					(int) ( $rule['term_id'] ?? 0 )
				)
			);
		}

		// Log floor / non-positive clamp warnings.
		$clamped_count = (int) ( $adjustment_result['clamped_count'] ?? 0 );
		if ( $clamped_count > 0 ) {
			$clamp_samples = $adjustment_result['clamped_samples'] ?? array();
			$clamp_parts   = array();
			foreach ( $clamp_samples as $cs ) {
				$clamp_parts[] = sprintf(
					'%s (raw $%0.2f -> clamped $%0.2f [%s])',
					(string) $cs['date'],
					(float) $cs['raw'],
					(float) $cs['rate'],
					(string) $cs['reason']
				);
			}
			Homey_Sync_Logger::log(
				'warning',
				sprintf(
					'Rate Adjustment Floor Clamp Listing #%d: %d night(s) clamped to minimum guardrail. Samples: %s',
					$listing_id,
					$clamped_count,
					implode( '; ', $clamp_parts )
				)
			);
		}
	}

	/**
	 * Callback handler for manual force-sync request via AJAX.
	 */
	public function ajax_run_now(): void {
		check_ajax_referer( 'ejames_channel_sync_run_now_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Unauthorized permissions context.', 'ejames-channel-sync-homey' ) ) );
		}

		$result = $this->run_synchronization();

		if ( $result['success'] ) {
			wp_send_json_success(
				array(
					'message' => $result['message'],
					'details' => sprintf(
						/* translators: 1: Record count */
						esc_html__( 'Database write sequence completed for %d entities.', 'ejames-channel-sync-homey' ),
						$result['updated']
					),
				)
			);
		} else {
			wp_send_json_error(
				array(
					'message' => esc_html__( 'Rate synchronization failed.', 'ejames-channel-sync-homey' ),
					'error'   => $result['message'],
				)
			);
		}
	}
}
