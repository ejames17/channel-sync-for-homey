<?php
/**
 * Plugin Name:       ejames Channel Sync for Homey
 * Plugin URI:        https://github.com/ejames17/channel-sync-for-homey
 * Description:       Synchronize Beds24 channels and availability for the Homey theme.
 * Version: 1.1.3
 * Author:            ejames17
 * License:           GPLv2 or later
 * Text Domain:       ejames-channel-sync-homey
 * Requires PHP:      8.0
 * Requires at least: 6.0
 * Tested up to:      7.1
 *
 * @package           HomeyChannelSync
 */

declare(strict_types=1);

// phpcs:disable

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Main Plugin Class.
 *
 * Implements the singleton pattern to bootstrap and manage core plugin
 * modules, activation/deactivation processes, i18n text domain loads,
 * and class autoloading.
 *
 * @package HomeyChannelSync
 */
final class Homey_Channel_Sync {

	/**
	 * Plugin version.
	 *
	 * @var string
	 */
	public const VERSION = '1.1.3';

	/**
	 * Unique singleton instance.
	 *
	 * @var Homey_Channel_Sync|null
	 */
	private static ?Homey_Channel_Sync $instance = null;

	/**
	 * Cached instance of the Admin Settings Panel class.
	 *
	 * @var Homey_Channel_Sync_Admin|null
	 */
	public ?Homey_Channel_Sync_Admin $admin = null;

	/**
	 * Cached instance of the Cron Manager class.
	 *
	 * @var Homey_Channel_Sync_Cron|null
	 */
	public ?Homey_Channel_Sync_Cron $cron = null;

	/**
	 * Cached instance of the Reservations Manager class.
	 *
	 * @var Homey_Channel_Sync_Reservations|null
	 */
	public ?Homey_Channel_Sync_Reservations $reservations = null;

	/**
	 * Retrieve the single class instance.
	 *
	 * @return Homey_Channel_Sync Active singleton.
	 */
	public static function get_instance(): Homey_Channel_Sync {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 *
	 * Sets up autoloading, triggers core setups, and registers hooks.
	 */
	private function __construct() {
		$this->register_autoloader();

		// Load pluggable theme core hotpatches
		require_once plugin_dir_path( __FILE__ ) . 'includes/core/theme-hotpatches.php';

		// Hook plugin load actions
		add_action( 'plugins_loaded', array( $this, 'init_plugin' ) );

		// Register lifecycle hooks
		register_activation_hook( __FILE__, array( $this, 'activate' ) );
		register_deactivation_hook( __FILE__, array( $this, 'deactivate' ) );

		// Front-end calendar and pricing display overrides hooks
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_front_end_assets' ) );
	}

	/**
	 * PSR-4 aligned lightweight Autoloader.
	 *
	 * Maps plugin classes to their respective directory folders dynamically
	 * to isolate load processes.
	 */
	private function register_autoloader(): void {
		spl_autoload_register(
			function ( string $class_name ) {
				// Only load classes belonging to our namespace prefix
				if ( ! str_starts_with( $class_name, 'Homey_' ) ) {
					  return;
				}

				$class_path = '';

				if ( 'Homey_Sync_Adapter_Interface' === $class_name ) {
					$class_path = 'includes/interfaces/interface-channel-adapter.php';
				} elseif ( 'Homey_Channel_Sync_Beds24_Adapter' === $class_name ) {
					$class_path = 'includes/adapters/class-homey-channel-sync-beds24-adapter.php';
				} elseif ( 'Homey_Channel_Sync_Admin' === $class_name ) {
					$class_path = 'includes/admin/class-homey-channel-sync-admin.php';
				} elseif ( 'Homey_Channel_Sync_Cron' === $class_name ) {
					$class_path = 'includes/core/class-homey-channel-sync-cron.php';
				} elseif ( 'Homey_Sync_Logger' === $class_name ) {
					$class_path = 'includes/core/class-homey-sync-logger.php';
				} elseif ( 'Homey_Channel_Sync_Rate_Adjuster' === $class_name ) {
					$class_path = 'includes/core/class-homey-channel-sync-rate-adjuster.php';
				} elseif ( 'Homey_Channel_Sync_Reservations' === $class_name ) {
					$class_path = 'includes/core/class-homey-channel-sync-reservations.php';
				}

				if ( ! empty( $class_path ) ) {
					$full_path = plugin_dir_path( __FILE__ ) . $class_path;
					if ( file_exists( $full_path ) ) {
						require_once $full_path;
					}
				}
			}
		);
	}

	/**
	 * Initialize core modules after all plugins are loaded.
	 */
	public function init_plugin(): void {
		// Run PHP version requirement check
		if ( PHP_VERSION_ID < 80000 ) {
			add_action( 'admin_notices', array( $this, 'display_php_version_warning' ) );
			return;
		}

		// Instantiate Singleton/Core Modules
		if ( is_admin() ) {
			$this->admin = new Homey_Channel_Sync_Admin();
		}
		$this->cron         = new Homey_Channel_Sync_Cron();
		$this->reservations = new Homey_Channel_Sync_Reservations();
	}

	/**
	 * Execution on plugin activation.
	 *
	 * Creates base options and registers scheduled event hooks.
	 */
	public function activate(): void {
		// Check PHP Version compatibility
		if ( PHP_VERSION_ID < 80000 ) {
			deactivate_plugins( plugin_basename( __FILE__ ) );
			wp_die( esc_html__( 'ejames Channel Sync for Homey requires PHP version 8.0 or higher. Installation aborted.', 'ejames-channel-sync-homey' ) );
		}

		// Load default settings if not already defined
		$existing_options = get_option( 'ejames_channel_sync_options' );
		if ( false === $existing_options ) {
			$default_settings = array_merge(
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
					'webhook_secret'                 => wp_generate_password( 32, false, false ),
					'cron_schedule'                  => 'twicedaily',
					'enable_debug_log'               => '0',
				),
				Homey_Channel_Sync_Rate_Adjuster::get_default_options()
			);
			update_option( 'ejames_channel_sync_options', $default_settings );
		}

		// Configure background scheduled cron event
		$options  = get_option( 'ejames_channel_sync_options', array() );
		$schedule = $options['cron_schedule'] ?? 'twicedaily';

		if ( ! wp_next_scheduled( 'ejames_channel_sync_cron_hook' ) ) {
			wp_schedule_event( time() + 60, $schedule, 'ejames_channel_sync_cron_hook' );
		}
	}

	/**
	 * Execution on plugin deactivation.
	 *
	 * Cleans up background tasks and automatically restores legacy Homey native iCal cron
	 * plus any backed-up disabled Homey iCal import slots in Beds24.
	 */
	public function deactivate(): void {
		wp_clear_scheduled_hook( 'ejames_channel_sync_cron_hook' );

		$options            = get_option( 'ejames_channel_sync_options', array() );
		$booking_sync_on    = is_array( $options ) && '1' === (string) ( $options['feature_booking_ingestion'] ?? '0' );
		$beds24_ical_backup = Homey_Channel_Sync_Reservations::get_beds24_ical_backup();

		if ( $booking_sync_on || ! empty( $beds24_ical_backup['slots'] ) ) {
			$reservations = $this->reservations ?? new Homey_Channel_Sync_Reservations();
			$reservations->restore_all_legacy_ical_settings();
		}
	}

	/**
	 * Enqueue front-end styles and scripts using standard WordPress Hooks.
	 */
	public function enqueue_front_end_assets(): void {
		if ( is_admin() ) {
			return;
		}

		$post_id = get_the_ID();
		if ( ! $post_id ) {
			return;
		}

		$options            = get_option( 'ejames_channel_sync_options', array() );
		$feature_price_sync = ! empty( $options['feature_price_sync'] ) && '1' === $options['feature_price_sync'];
		$show_strikethrough = $feature_price_sync
			&& '1' === (string) ( $options['rate_adjustment_enabled'] ?? '0' )
			&& '1' === (string) ( $options['rate_adjustment_show_strikethrough'] ?? '0' );

		// Helper to convert YYYY-MM-DD raw PMS rates meta into timestamp-keyed map matching homey_custom_period.
		$convert_raw_rates_to_timestamps = static function ( $raw_rates ): array {
			$map = array();
			if ( ! is_array( $raw_rates ) ) {
				return $map;
			}
			foreach ( $raw_rates as $date_str => $raw_price ) {
				try {
					$dt                = new DateTime( (string) $date_str );
					$ts                = $dt->getTimestamp();
					$map[ $ts ]        = (float) $raw_price;
				} catch ( Exception $e ) {
					continue;
				}
			}
			return $map;
		};

		// Fetch the synchronized daily custom periods array
		$custom_periods = get_post_meta( $post_id, 'homey_custom_period', true );

		// If on booking/checkout pages, we might need custom periods of the listing currently being booked.
		// We pull custom periods for all mapped listings, nested securely by Listing ID, to prevent timestamp key collisions
		$pooled_periods     = array();
		$pooled_raw_periods = array();
		$booking_types      = array();

		if ( is_singular( 'listing' ) ) {
			$booking_type = get_post_meta( $post_id, 'homey_booking_type', true );
			if ( ! empty( $booking_type ) && 'per_day' !== $booking_type && 'per_day_date' !== $booking_type ) {
				return; // Disable plugin overlays entirely on non-daily/nightly listing pages
			}
			if ( is_array( $custom_periods ) ) {
				$pooled_periods[ $post_id ] = $custom_periods;
			}
			if ( $show_strikethrough ) {
				$raw_meta = get_post_meta( $post_id, Homey_Channel_Sync_Rate_Adjuster::META_RAW_DAILY_RATES, true );
				$raw_map  = $convert_raw_rates_to_timestamps( $raw_meta );
				if ( ! empty( $raw_map ) ) {
					$pooled_raw_periods[ $post_id ] = $raw_map;
				}
			}
			$booking_types[ $post_id ] = $booking_type;
		} else {
			// Pull custom periods for all mapped listings to support checkout sidebars
			$mapped_listings = get_posts(
				array(
					'post_type'      => 'listing',
					'posts_per_page' => 100,
					'meta_query'     => array(
						array(
							'key'     => '_homey_sync_cm_room_id',
							'compare' => 'EXISTS',
						),
					),
				)
			);

			foreach ( $mapped_listings as $lst ) {
				$lst_booking_type = get_post_meta( $lst->ID, 'homey_booking_type', true );
				$booking_types[ $lst->ID ] = $lst_booking_type;

				if ( empty( $lst_booking_type ) || 'per_day' === $lst_booking_type || 'per_day_date' === $lst_booking_type ) {
					$list_periods = get_post_meta( $lst->ID, 'homey_custom_period', true );
					if ( is_array( $list_periods ) ) {
						$pooled_periods[ $lst->ID ] = $list_periods;
					}
					if ( $show_strikethrough ) {
						$raw_meta = get_post_meta( $lst->ID, Homey_Channel_Sync_Rate_Adjuster::META_RAW_DAILY_RATES, true );
						$raw_map  = $convert_raw_rates_to_timestamps( $raw_meta );
						if ( ! empty( $raw_map ) ) {
							$pooled_raw_periods[ $lst->ID ] = $raw_map;
						}
					}
				}
			}
		}

		// CSS Overlays
		$css_code = "
			#custom-price-section,
			a[href='#custom-price-section'],
			li a[href='#custom-price-section'] {
				display: none !important;
			}
			.single-listing-calendar-wrap li {
				position: relative;
				padding-bottom: 12px !important;
			}
			.homey-pms-calendar-price {
				position: absolute;
				bottom: 2px;
				left: 0;
				right: 0;
				font-size: 9px !important;
				color: #15803d !important;
				font-weight: 700 !important;
				text-align: center;
				line-height: 1 !important;
				display: block;
				pointer-events: none;
			}
			.single-listing-calendar-wrap li.day-booked .homey-pms-calendar-price,
			.single-listing-calendar-wrap li.day-status-booked .homey-pms-calendar-price,
			.single-listing-calendar-wrap li.day-pending .homey-pms-calendar-price,
			.single-listing-calendar-wrap li.day-status-pending .homey-pms-calendar-price {
				display: none !important;
			}
			/* Visual Override: Force yellowish Pending days to display as fully Booked (soft red background) */
			.single-listing-calendar-wrap li.day-pending,
			.single-listing-calendar-wrap li.day-status-pending {
				background-color: #fca5a5 !important; /* Soft red background to match booked */
				color: #991b1b !important;
				text-decoration: line-through !important;
				pointer-events: none !important; /* Prevent clicks/selection */
			}
			.homey-pms-daily-breakdown-box {
				margin: 12px 0 8px 0;
				padding: 12px 15px;
				background: #f8fafc;
				border: 1px solid #e2e8f0;
				border-radius: 6px;
				font-family: inherit;
			}
			.homey-pms-daily-breakdown-box strong {
				color: #1e293b;
				display: block;
				margin-bottom: 8px;
				font-size: 12px;
				font-weight: 700;
				border-bottom: 1px solid #cbd5e1;
				padding-bottom: 4px;
			}
			.homey-pms-daily-breakdown-box ul {
				list-style: none !important;
				margin: 0 !important;
				padding: 0 !important;
			}
			.homey-pms-daily-breakdown-box li {
				display: flex;
				justify-content: space-between;
				margin-bottom: 6px;
				font-size: 11px;
				color: #475569;
			}
			.homey-pms-daily-breakdown-box li:last-child {
				margin-bottom: 0;
				border-bottom: 0;
				padding-bottom: 0;
			}
			.homey-pms-daily-breakdown-box li span {
				font-weight: 500;
			}
			.homey-pms-daily-breakdown-box li strong {
				font-size: 11px;
				color: #1e293b;
				border-bottom: 0;
				padding-bottom: 0;
				margin-bottom: 0;
				display: inline;
			}
			.homey-pms-anchor-price {
				color: #94a3b8;
				font-size: 0.82em;
				font-weight: 400;
				margin-right: 4px;
				text-decoration: line-through;
			}
			.overlay-booking-price .homey-pms-anchor-price {
				font-size: 0.78em;
				margin-right: 3px;
			}
		";

		// Register and enqueue dummy frontend style handle, then attach inline CSS
		wp_register_style( 'homey-sync-frontend-styles', false );
		wp_enqueue_style( 'homey-sync-frontend-styles' );
		wp_add_inline_style( 'homey-sync-frontend-styles', $css_code );

		$frontend_i18n = array(
			'dailyPricingDetails' => __( 'Daily Pricing Details:', 'ejames-channel-sync-homey' ),
			'fromPrefix'          => __( 'From', 'ejames-channel-sync-homey' ),
			'nightlySuffix'       => __( '/Nightly', 'ejames-channel-sync-homey' ),
		);

		// Javascript Overlays Code
		$js_code = "
			window.homeyCustomPeriodPrice = " . wp_json_encode( $pooled_periods ) . ";
			window.homeyRawPeriodPrice = " . wp_json_encode( $pooled_raw_periods ) . ";
			window.homeyListingBookingTypes = " . wp_json_encode( $booking_types ) . ";
			window.homeyPriceSyncEnabled = " . ( $feature_price_sync ? 'true' : 'false' ) . ";
			window.homeyShowStrikethroughPrice = " . ( $show_strikethrough ? 'true' : 'false' ) . ";
			window.homeyFrontendI18n = " . wp_json_encode( $frontend_i18n ) . ";

			jQuery(document).ready(function($) {
				var rawPeriods = window.homeyCustomPeriodPrice || {};
				var rawPmsPeriodsAll = window.homeyRawPeriodPrice || {};
				var bookingTypes = window.homeyListingBookingTypes || {};
				var showStrikethrough = !!window.homeyShowStrikethroughPrice;
				var feI18n = window.homeyFrontendI18n || {};
				var listingId = $('.homey-pms-row').first().data('listing-id') || $('#listing_id').val() || new URLSearchParams(window.location.search).get('listing_id') || new URLSearchParams(window.location.search).get('p') || '';

				// Extract bookingType and check if it's nightly or daily
				var activeBookingType = '';
				if (listingId && bookingTypes[listingId]) {
					activeBookingType = bookingTypes[listingId];
				} else {
					var firstKey = Object.keys(bookingTypes)[0];
					if (firstKey) {
						activeBookingType = bookingTypes[firstKey];
					}
				}

				// If booking type is defined and is not daily or nightly (e.g. per_week, per_month, per_hour), completely abort any JS-based modifications
				if (activeBookingType && activeBookingType !== 'per_day' && activeBookingType !== 'per_day_date') {
					console.log('>> [Homey Channel Sync] Aborting frontend overlays: active booking type is', activeBookingType);
					return;
				}

				// Extract customPeriod specifically for the active listingId, or fallback to first available
				var customPeriod = {};
				var rawPmsPeriod = {};
				if (listingId && rawPeriods[listingId]) {
					customPeriod = rawPeriods[listingId];
					rawPmsPeriod = rawPmsPeriodsAll[listingId] || {};
				} else {
					var firstKeyPeriod = Object.keys(rawPeriods)[0];
					if (firstKeyPeriod && typeof rawPeriods[firstKeyPeriod] === 'object' && !Array.isArray(rawPeriods[firstKeyPeriod])) {
						customPeriod = rawPeriods[firstKeyPeriod];
						rawPmsPeriod = rawPmsPeriodsAll[firstKeyPeriod] || {};
					} else {
						customPeriod = rawPeriods;
					}
				}
				console.log('>> [Homey Channel Sync] Core Front-End overlay engine initialized for Listing:', listingId);

				// 1. Inject prices into Calendar Month date cells
				function injectCalendarPrices() {
					try {
						if ($.isEmptyObject(customPeriod)) {
							return;
						}

						$('.single-listing-calendar-wrap li[data-timestamp]').each(function() {
							var li = $(this);
							var timestamp = li.attr('data-timestamp');
							
							// Skip pricing overlays on unavailable, booked, or pending days
							if (li.hasClass('day-booked') || li.hasClass('day-status-booked') || li.hasClass('day-pending') || li.hasClass('day-status-pending')) {
								return;
							}
							
							if (li.find('.homey-pms-calendar-price').length === 0 && customPeriod[timestamp]) {
								var price = customPeriod[timestamp]['night_price'];
								var formattedPrice = '$' + Math.round(price);
								li.append('<span class=\"homey-pms-calendar-price\">' + formattedPrice + '</span>');
							}
						});
					} catch (e) {
						console.log('>> [Homey Channel Sync] Calendar price injection error:', e);
					}
				}

				// Trigger calendar render check initially
				setTimeout(injectCalendarPrices, 500);

				// Re-trigger calendar render check when months navigate or mobile booking overlay opens
				$(document).on('click', '.next-month, .prev-month, #trigger-overlay-booking-form', function() {
					setTimeout(injectCalendarPrices, 500);
					setTimeout(updateHeaderPrice, 500);
				});

				// Helper: read active check-in / check-out date across desktop sidebar, mobile overlay, and Page 2 URL params
				function getActiveDateValue(selectors, urlParamKeys) {
					var visibleVal = '';
					var fallbackVal = '';
					$(selectors).each(function() {
						var v = ($(this).val() || '').trim();
						if (!v) {
							return;
						}
						if (!fallbackVal) {
							fallbackVal = v;
						}
						if ($(this).is(':visible') && !visibleVal) {
							visibleVal = v;
						}
					});
					if (visibleVal || fallbackVal) {
						return visibleVal || fallbackVal;
					}
					if (urlParamKeys && urlParamKeys.length) {
						var params = new URLSearchParams(window.location.search);
						for (var i = 0; i < urlParamKeys.length; i++) {
							var pv = (params.get(urlParamKeys[i]) || '').trim();
							if (pv) {
								return pv;
							}
						}
					}
					return '';
				}

				// Helper: parse YYYY-MM-DD or DD-MM-YYYY date strings to UTC Date
				function parseUtcDateStr(dateStr) {
					if (!dateStr) return null;
					var parts = String(dateStr).trim().split(/[-/]/);
					if (parts.length !== 3) return null;
					var y, m, d;
					if (parts[0].length === 4) {
						y = parseInt(parts[0], 10);
						m = parseInt(parts[1], 10) - 1;
						d = parseInt(parts[2], 10);
					} else {
						y = parseInt(parts[2], 10);
						m = parseInt(parts[1], 10) - 1;
						d = parseInt(parts[0], 10);
					}
					var dt = new Date(Date.UTC(y, m, d));
					return isNaN(dt.getTime()) ? null : dt;
				}

				// Public JS helper for downstream plugins (e.g. promo/checkout widgets) to query direct web rate savings
				window.homeyChannelSyncGetDirectSavings = function(targetListingId, arriveStr, departStr) {
					var lid = targetListingId || listingId;
					var periods = (lid && rawPeriods[lid]) ? rawPeriods[lid] : customPeriod;
					var rawMap = (lid && rawPmsPeriodsAll[lid]) ? rawPmsPeriodsAll[lid] : rawPmsPeriod;
					if (!periods || !rawMap || $.isEmptyObject(periods) || $.isEmptyObject(rawMap)) {
						return null;
					}
					var startDt = parseUtcDateStr(arriveStr);
					var endDt = parseUtcDateStr(departStr);
					if (!startDt || !endDt || startDt >= endDt) {
						return null;
					}
					var cur = new Date(startDt.getTime());
					var nights = 0;
					var matched = 0;
					var sumAdj = 0;
					var sumRaw = 0;
					while (cur < endDt) {
						var ts = Date.UTC(cur.getUTCFullYear(), cur.getUTCMonth(), cur.getUTCDate()) / 1000;
						if (periods[ts] && periods[ts]['night_price'] !== undefined) {
							var adjVal = parseFloat(periods[ts]['night_price']);
							if (!isNaN(adjVal)) {
								sumAdj += adjVal;
								nights++;
								if (rawMap[ts] !== undefined) {
									var rawVal = parseFloat(rawMap[ts]);
									if (!isNaN(rawVal)) {
										sumRaw += rawVal;
										matched++;
									}
								}
							}
						}
						cur.setUTCDate(cur.getUTCDate() + 1);
					}
					if (nights === 0 || matched !== nights) {
						return null;
					}
					var diff = sumRaw > sumAdj ? (sumRaw - sumAdj) : 0;
					return {
						nightCount: nights,
						rawMatched: matched,
						totalRaw: Math.round(sumRaw * 100) / 100,
						totalAdjusted: Math.round(sumAdj * 100) / 100,
						savings: Math.round(diff * 100) / 100
					};
				};

				// Helper: parse currency symbol and numeric amount from a formatted price string
				function parseCurrencyAndAmount(text) {
					var str = (text || '').trim();
					var symbol = '$';
					var symMatch = str.match(/^[-+\\s]*([^0-9.,\\s]+)/) || str.match(/([^0-9.,\\s\\-+]+)\\s*[0-9]/);
					if (symMatch && symMatch[1]) {
						symbol = symMatch[1].trim();
					}
					var numMatch = str.match(/([0-9][0-9,]*(?:\\.[0-9]+)?)/);
					var amount = numMatch ? parseFloat(numMatch[1].replace(/,/g, '')) : NaN;
					return { symbol: symbol, amount: amount };
				}

				// Helper function to format date strings to human-friendly layout (e.g. Friday, August 21)
				function formatFriendlyDate(dateStr) {
					var parts = dateStr.split(/[-/]/);
					if (parts.length !== 3) {
						return dateStr;
					}
					
					var y, m, d;
					if (parts[0].length === 4) {
						y = parseInt(parts[0], 10);
						m = parseInt(parts[1], 10) - 1;
						d = parseInt(parts[2], 10);
					} else {
						y = parseInt(parts[2], 10);
						m = parseInt(parts[1], 10) - 1;
						d = parseInt(parts[0], 10);
					}

					var date = new Date(Date.UTC(y, m, d));
					if (isNaN(date.getTime())) {
						return dateStr;
					}
					var days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
					var months = ['Jan', 'Feb', 'March', 'Apr', 'May', 'June', 'July', 'Aug', 'Sept', 'Oct', 'Nov', 'Dec'];
					
					return days[date.getUTCDay()] + ', ' + months[date.getUTCMonth()] + ' ' + date.getUTCDate();
				}

				// 2. Inject transparent Daily Pricing Breakdown inside checkout / reservation details dropdown
				function injectDailyBreakdown() {
					try {
						if ($.isEmptyObject(customPeriod)) {
							return;
						}

						// Fetch start and end date boundaries defensively (supports desktop sidebar, mobile overlay, and Page 2 URL params)
						var arriveVal = getActiveDateValue('.check_in_date, input[name=\"arrive\"], #check_in_date, #arrive', ['check_in', 'arrive']);
						var departVal = getActiveDateValue('.check_out_date, input[name=\"depart\"], #check_out_date, #depart', ['check_out', 'depart']);

						if (!arriveVal || !departVal) {
							return;
						}

						var partsArrive = arriveVal.split(/[-/]/);
						var partsDepart = departVal.split(/[-/]/);

						if (partsArrive.length !== 3 || partsDepart.length !== 3) {
							return;
						}

						var yArrive, mArrive, dArrive;
						if (partsArrive[0].length === 4) {
							yArrive = parseInt(partsArrive[0], 10);
							mArrive = parseInt(partsArrive[1], 10) - 1;
							dArrive = parseInt(partsArrive[2], 10);
						} else {
							yArrive = parseInt(partsArrive[2], 10);
							mArrive = parseInt(partsArrive[1], 10) - 1;
							dArrive = parseInt(partsArrive[0], 10);
						}

						var yDepart, mDepart, dDepart;
						if (partsDepart[0].length === 4) {
							yDepart = parseInt(partsDepart[0], 10);
							mDepart = parseInt(partsDepart[1], 10) - 1;
							dDepart = parseInt(partsDepart[2], 10);
						} else {
							yDepart = parseInt(partsDepart[2], 10);
							mDepart = parseInt(partsDepart[1], 10) - 1;
							dDepart = parseInt(partsDepart[0], 10);
						}

						var arriveDate = new Date(Date.UTC(yArrive, mArrive, dArrive));
						var departDate = new Date(Date.UTC(yDepart, mDepart, dDepart));

						if (isNaN(arriveDate.getTime()) || isNaN(departDate.getTime())) {
							return;
						}

						var listContainer = $('#collapseExample ul, .payment-list-price-detail-note, .payment-list-price-detail, .payment-list');
						if (listContainer.length === 0) {
							return;
						}

						// Guard against duplicates
						$('.homey-pms-daily-breakdown-box').remove();

						var breakdownHtml = '<div class=\"homey-pms-daily-breakdown-box\" style=\"display:none;\">';
						breakdownHtml += '<strong>' + (feI18n.dailyPricingDetails || 'Daily Pricing Details:') + '</strong>';
						breakdownHtml += '<ul>';

						var current = new Date(arriveDate.getTime());
						var nightCount = 0;
						var totalAdjNights = 0;
						var totalRawNights = 0;
						var rawNightsMatched = 0;

						while (current < departDate) {
							var y = current.getUTCFullYear();
							var m = current.getUTCMonth();
							var d = current.getUTCDate();
							var dateUtc = Date.UTC(y, m, d) / 1000;

							var price = null;
							if (customPeriod[dateUtc]) {
								price = parseFloat(customPeriod[dateUtc]['night_price']);
							}
							var rawPrice = (showStrikethrough && rawPmsPeriod && rawPmsPeriod[dateUtc] !== undefined)
								? parseFloat(rawPmsPeriod[dateUtc])
								: null;

							var mString = (m + 1 < 10) ? '0' + (m + 1) : (m + 1);
							var dString = (d < 10) ? '0' + d : d;
							var dateString = y + '-' + mString + '-' + dString;
							var friendlyDate = formatFriendlyDate(dateString);

							if (price !== null && !isNaN(price)) {
								totalAdjNights += price;
								if (rawPrice !== null && !isNaN(rawPrice)) {
									totalRawNights += rawPrice;
									rawNightsMatched++;
								}
								var anchorHtml = (rawPrice !== null && !isNaN(rawPrice) && rawPrice > price)
									? '<del class=\"homey-pms-anchor-price\">$' + rawPrice.toFixed(2) + '</del> '
									: '';
								breakdownHtml += '<li><span>' + friendlyDate + '</span> <span>' + anchorHtml + '<strong>$' + price.toFixed(2) + '</strong></span></li>';
								nightCount++;
							}

							current.setUTCDate(current.getUTCDate() + 1);
						}

						breakdownHtml += '</ul>';
						breakdownHtml += '</div>';

						var rawWebSavingsUsd = (showStrikethrough && nightCount > 0 && rawNightsMatched === nightCount && totalRawNights > totalAdjNights)
							? (totalRawNights - totalAdjNights)
							: 0;

						if (nightCount > 0) {
							// Embed breakdown directly inside #collapseExample details dropdown (Listing details page & Page 2 Instant Booking)
							var firstPriceItem = $('#collapseExample ul li.homey_price_first, .collapseExample ul li.homey_price_first, .payment-list-price-detail-note .homey_price_first, li.homey_price_first, .payment-list li.homey_price_first');
							if (firstPriceItem.length > 0) {
								// Format and insert individual breakdown boxes for each matched item
								firstPriceItem.each(function() {
									var item = $(this);

									// Preserve original span text & clean label once for idempotent re-renders
									if (!item.data('pms-orig-price-html')) {
										var origSpan = item.children('span').last();
										item.data('pms-orig-price-html', origSpan.length ? origSpan.html() : '');
										item.data('pms-orig-price-text', origSpan.length ? origSpan.text().trim() : '');
										var rawText = item.clone().children('span').remove().end().text();
										var cleanLbl = rawText.replace(/\\(with custom[^\\)]+\\)/g, '').replace(/\\$[0-9.,]+/g, '').trim();
										item.data('pms-orig-label', cleanLbl);
									}

									var origPriceText = item.data('pms-orig-price-text') || '';
									var origPriceHtml = item.data('pms-orig-price-html') || origPriceText;
									var cleanLabel = item.data('pms-orig-label') || '';

									var parsedDisplayed = parseCurrencyAndAmount(origPriceText);
									var activeCurrency = parsedDisplayed.symbol || '$';
									var fxRatio = 1.0;
									if (!isNaN(parsedDisplayed.amount) && parsedDisplayed.amount > 0 && totalAdjNights > 0) {
										var candidateRatio = parsedDisplayed.amount / totalAdjNights;
										if (Math.abs(candidateRatio - 1.0) >= 0.01) {
											fxRatio = candidateRatio;
										}
									}

									var displayRawNights = totalRawNights * fxRatio;
									var displayWebSavings = rawWebSavingsUsd * fxRatio;

									// Build right-aligned nights price span (with struck-through raw PMS subtotal when discounted)
									var nightsPriceInner = origPriceHtml;
									if (showStrikethrough && displayWebSavings > 0.005) {
										nightsPriceInner = '<del class=\"homey-pms-anchor-price\">' + activeCurrency + displayRawNights.toFixed(2) + '</del> ' + origPriceHtml;
									}

									// Clean up any existing breakdown box specifically for this item
									item.next('.homey-pms-daily-breakdown-box').remove();
									$(breakdownHtml).insertAfter(item);

									item.addClass('pms-formatted');
									var arrowChar = item.next('.homey-pms-daily-breakdown-box').is(':visible') ? '▲' : '▼';
									item.html(
										cleanLabel +
										' <span class=\"homey-pms-toggle-arrow\" style=\"color:#f15a24; font-size:10px; margin-left:4px; float:none;\">' + arrowChar + '</span>' +
										'<span class=\"homey-pms-nights-price-wrap\">' + nightsPriceInner + '</span>'
									);
									item.css({ 'cursor': 'pointer', 'user-select': 'none' });

									// Add direct click listener to bypass any propagation block from other scripts
									item.off('click').on('click', function(e) {
										e.stopPropagation();
										e.preventDefault();

										var arrow = item.find('.homey-pms-toggle-arrow');
										var breakdown = item.next('.homey-pms-daily-breakdown-box');

										if (breakdown.length > 0) {
											breakdown.slideToggle(200, function() {
												if (breakdown.is(':visible')) {
													arrow.text('▲');
												} else {
													arrow.text('▼');
												}
											});
										}
									});
								});
							} else {
								// Backup append inside the multi-step checkout sidebar widget details
								var checkoutSidebar = $('.payment-list-price-detail');
								if (checkoutSidebar.length > 0) {
									$(breakdownHtml).insertAfter(checkoutSidebar.first());
								}
							}
						}
					} catch (e) {
						console.log('>> [Homey Channel Sync] Daily breakdown injection error:', e);
					}
				}

				// 3. Dynamic Widget Header Price Update
				function updateHeaderPrice() {
					try {
						if (!window.homeyPriceSyncEnabled) {
							return;
						}

						// Target main listing's price elements across desktop sidebar, headers, and mobile sticky booking bar
						// Strictly isolated from similar listings and archive grids to prevent price leaks.
						var priceHeader = $('#homey_booking_cost .item-price, .sidebar-booking-module .item-price, .booking-sidebar .item-price, .single-list-header .item-price, .listing-header-block .item-price, .listing-price-wrap .item-price, .overlay-booking-btn .overlay-booking-price');
						if (priceHeader.length === 0) {
							return;
						}

						// Save original text and HTML locally on each element to prevent global window state leaks
						priceHeader.each(function() {
							var el = $(this);
							if (!el.data('original-text')) {
								el.data('original-text', el.text());
								el.data('original-html', el.html());
							}
						});

						var firstHeader = priceHeader.first();
						var originalText = firstHeader.data('original-text') || firstHeader.text();
						var match = originalText.match(/\\$?([0-9.,]+)/);
						var baseFallbackPrice = match ? parseFloat(match[1].replace(/,/g, '')) : 0;

						var currencySymbol = '$';
						var symbolMatch = originalText.match(/^([^0-9.,\\s]+)/) || originalText.match(/([^0-9.,\\s]+)[0-9]/);
						if (symbolMatch) {
							currencySymbol = symbolMatch[1].trim();
						}

						// Check check-in and check-out dates (works across desktop sidebar, mobile overlay, and Page 2 URL params)
						var arriveVal = getActiveDateValue('.check_in_date, input[name=\"arrive\"], #check_in_date, #arrive', ['check_in', 'arrive']);
						var departVal = getActiveDateValue('.check_out_date, input[name=\"depart\"], #check_out_date, #depart', ['check_out', 'depart']);

						if (arriveVal && departVal) {
							var partsArrive = arriveVal.split(/[-/]/);
							var partsDepart = departVal.split(/[-/]/);

							if (partsArrive.length === 3 && partsDepart.length === 3) {
								var yArrive, mArrive, dArrive;
								if (partsArrive[0].length === 4) {
									yArrive = parseInt(partsArrive[0], 10);
									mArrive = parseInt(partsArrive[1], 10) - 1;
									dArrive = parseInt(partsArrive[2], 10);
								} else {
									yArrive = parseInt(partsArrive[2], 10);
									mArrive = parseInt(partsArrive[1], 10) - 1;
									dArrive = parseInt(partsArrive[0], 10);
								}

								var yDepart, mDepart, dDepart;
								if (partsDepart[0].length === 4) {
									yDepart = parseInt(partsDepart[0], 10);
									mDepart = parseInt(partsDepart[1], 10) - 1;
									dDepart = parseInt(partsDepart[2], 10);
								} else {
									yDepart = parseInt(partsDepart[2], 10);
									mDepart = parseInt(partsDepart[1], 10) - 1;
									dDepart = parseInt(partsDepart[0], 10);
								}

								var arriveDate = new Date(Date.UTC(yArrive, mArrive, dArrive));
								var departDate = new Date(Date.UTC(yDepart, mDepart, dDepart));

								if (!isNaN(arriveDate.getTime()) && !isNaN(departDate.getTime()) && arriveDate < departDate) {
									var current = new Date(arriveDate.getTime());
									var totalPrice = 0;
									var totalRawPrice = 0;
									var rawNightCount = 0;
									var nightCount = 0;

									while (current < departDate) {
										var y = current.getUTCFullYear();
										var m = current.getUTCMonth();
										var d = current.getUTCDate();
										var dateUtc = Date.UTC(y, m, d) / 1000;

										var price = baseFallbackPrice;
										if (customPeriod && customPeriod[dateUtc]) {
											price = parseFloat(customPeriod[dateUtc]['night_price']);
										}
										if (showStrikethrough && rawPmsPeriod && rawPmsPeriod[dateUtc] !== undefined) {
											totalRawPrice += parseFloat(rawPmsPeriod[dateUtc]);
											rawNightCount++;
										}
										totalPrice += price;
										nightCount++;

										current.setUTCDate(current.getUTCDate() + 1);
									}

									if (nightCount > 0) {
										var average = totalPrice / nightCount;
										var anchorRangeHtml = '';
										if (showStrikethrough && rawNightCount === nightCount) {
											var rawAverage = totalRawPrice / rawNightCount;
											if (rawAverage > average) {
												anchorRangeHtml = '<del class=\"homey-pms-anchor-price\">' + currencySymbol + rawAverage.toFixed(2) + '</del> ';
											}
										}
										var dynamicPriceString = anchorRangeHtml + currencySymbol + average.toFixed(2) + (feI18n.nightlySuffix || '/Nightly');
										priceHeader.each(function() {
											$(this).html(dynamicPriceString);
										});
										return;
									}
								}
							}
						}

						// Default State (No dates selected): Prepend \"From \" before the lowest available future nightly rate
						var nowDate = new Date();
						var todayUtcSec = Date.UTC(nowDate.getUTCFullYear(), nowDate.getUTCMonth(), nowDate.getUTCDate()) / 1000;
						var minPrice = null;
						var minPriceTs = null;
						var fallbackMinPrice = null;
						var fallbackMinPriceTs = null;
						if (customPeriod && !$.isEmptyObject(customPeriod)) {
							for (var ts in customPeriod) {
								if (customPeriod.hasOwnProperty(ts)) {
									var tsNum = parseInt(ts, 10);
									var dayPrice = parseFloat(customPeriod[ts]['night_price']);
									if (!dayPrice) {
										continue;
									}
									if (fallbackMinPrice === null || dayPrice < fallbackMinPrice) {
										fallbackMinPrice = dayPrice;
										fallbackMinPriceTs = ts;
									}
									if (!isNaN(tsNum) && tsNum >= todayUtcSec) {
										if (minPrice === null || dayPrice < minPrice) {
											minPrice = dayPrice;
											minPriceTs = ts;
										}
									}
								}
							}
						}

						if (minPrice === null) {
							minPrice = fallbackMinPrice;
							minPriceTs = fallbackMinPriceTs;
						}

						var displayPrice = minPrice !== null ? minPrice : baseFallbackPrice;
						if (displayPrice > 0) {
							var defaultAnchorHtml = '';
							if (showStrikethrough && minPriceTs !== null && rawPmsPeriod && rawPmsPeriod[minPriceTs] !== undefined) {
								var rawMinPrice = parseFloat(rawPmsPeriod[minPriceTs]);
								if (!isNaN(rawMinPrice) && rawMinPrice > displayPrice) {
									defaultAnchorHtml = '<del class=\"homey-pms-anchor-price\">' + currencySymbol + rawMinPrice.toFixed(2) + '</del> ';
								}
							}
							var fromLabel = (feI18n.fromPrefix || 'From') + ' ';
							var nightlyLabel = feI18n.nightlySuffix || '/Nightly';
							priceHeader.each(function() {
								$(this).html(fromLabel + defaultAnchorHtml + currencySymbol + displayPrice.toFixed(2) + nightlyLabel);
							});

							// Also reflect struck-through raw PMS anchor price inside #price-section Nightly row (visible on mobile & desktop)
							if (defaultAnchorHtml) {
								$('#price-section .detail-list li').first().each(function() {
									var liEl = $(this);
									if (liEl.find('.homey-pms-anchor-price').length === 0 && liEl.find('strong').length > 0) {
										var strongEl = liEl.find('strong').first();
										var listedMatch = strongEl.text().match(/([0-9.,]+)/);
										var listedVal = listedMatch ? parseFloat(listedMatch[1].replace(/,/g, '')) : 0;
										var todayRaw = (rawPmsPeriod && rawPmsPeriod[todayUtcSec] !== undefined)
											? parseFloat(rawPmsPeriod[todayUtcSec])
											: parseFloat(rawPmsPeriod[minPriceTs]);
										if (listedVal > 0 && !isNaN(todayRaw) && todayRaw > listedVal) {
											strongEl.before('<del class=\"homey-pms-anchor-price\">' + currencySymbol + todayRaw.toFixed(2) + '</del> ');
										}
									}
								});
							}
						} else {
							priceHeader.each(function() {
								var el = $(this);
								var originalHtml = el.data('original-html');
								if (originalHtml) {
									el.html(originalHtml);
								}
							});
						}

					} catch (e) {
						console.log('>> [Homey Channel Sync] Header price update error:', e);
					}
				}

				// Global click delegation to toggle the breakdown box when clicking the first price item row
				$(document).off('click', '.homey_price_first').on('click', '.homey_price_first', function(e) {
					var item = $(this);
					var arrow = item.find('.homey-pms-toggle-arrow');
					var breakdown = item.next('.homey-pms-daily-breakdown-box');

					if (breakdown.length > 0) {
						breakdown.slideToggle(200, function() {
							if (breakdown.is(':visible')) {
								arrow.text('▲');
							} else {
								arrow.text('▼');
							}
						});
					}
				});

				// Hook input date changes to update widget header price
				$(document).on('change', '.check_in_date, .check_out_date, input[name=\"arrive\"], input[name=\"depart\"]', function() {
					setTimeout(updateHeaderPrice, 100);
				});

				// Hook to ajaxSuccess to re-run on booking calculation updates
				$(document).ajaxSuccess(function(event, xhr, settings) {
					var url = settings.url || '';
					var data = settings.data || '';

					// Defensively convert data object to string parameter format
					if (typeof data === 'object') {
						data = $.param(data);
					} else if (typeof data !== 'string') {
						data = '';
					}

					var isBookingCalc =
						url.indexOf('homey_calculate_booking_cost') !== -1 ||
						data.indexOf('action=homey_calculate_booking_cost') !== -1;

					if (isBookingCalc) {
						setTimeout(injectDailyBreakdown, 150);
						setTimeout(injectDailyBreakdown, 500);
						setTimeout(injectDailyBreakdown, 1000);
						setTimeout(updateHeaderPrice, 150);
						setTimeout(updateHeaderPrice, 500);
						setTimeout(updateHeaderPrice, 1000);
					}
				});

				// Backup hover-based triggers on payment list area to cover laggy async loads
				$(document).on('mouseenter', '.payment-list, #homey_booking_cost, .payment-list-price-detail', function() {
					injectDailyBreakdown();
					updateHeaderPrice();
				});

				// Trigger breakdown initial scan on page load
				setTimeout(injectDailyBreakdown, 600);
				setTimeout(updateHeaderPrice, 600);
			});
		";

		// Register and enqueue dummy frontend script handle, then attach inline JS
		wp_register_script( 'homey-sync-frontend', false, array( 'jquery' ), false, true );
		wp_enqueue_script( 'homey-sync-frontend' );
		wp_add_inline_script( 'homey-sync-frontend', $js_code );
	}

	/**
	 * Admin notice warning on PHP version incompatibility.
	 */
	public function display_php_version_warning(): void {
		?>
		<div class="notice notice-error">
			<p>
				<?php
				echo sprintf(
					/* translators: 1: Current PHP version */
					esc_html__( 'ejames Channel Sync for Homey deactivated. This plugin requires PHP version 8.0+; you are currently running version %s.', 'ejames-channel-sync-homey' ),
					esc_html( PHP_VERSION )
				);
				?>
			</p>
		</div>
		<?php
	}
}

// Bootstrap the plugin
Homey_Channel_Sync::get_instance();
