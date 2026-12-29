<?php
/**
 * Unit & Integration Tests for Direct Booking Web Rate Adjustments (Issue #12).
 *
 * Exercises the real Homey_Channel_Sync_Rate_Adjuster and Homey_Channel_Sync_Cron
 * classes using lightweight in-memory WordPress function stubs so tests run
 * fast and deterministically in both local CLI and GitHub Actions CI.
 *
 * @package HomeyChannelSync
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/../../' );
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

// ============================================================================
// In-Memory WordPress Test Harness Stubs
// ============================================================================
$GLOBALS['__wp_options']    = array();
$GLOBALS['__wp_post_meta']  = array();
$GLOBALS['__wp_post_terms'] = array();
$GLOBALS['__wp_taxonomies'] = array( 'listing_city' => true, 'listing_area' => true );
$GLOBALS['__wp_filters']    = array();
$GLOBALS['__wp_logs']       = array();

function __( string $text, string $domain = '' ): string {
	return $text;
}
function esc_html__( string $text, string $domain = '' ): string {
	return $text;
}
function sanitize_text_field( $str ): string {
	return trim( strip_tags( (string) $str ) );
}
function wp_strip_all_tags( string $str ): string {
	return strip_tags( $str );
}
function is_wp_error( $thing ): bool {
	return false;
}
function add_action( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): void {}
function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['__wp_filters'][ $hook ][] = $callback;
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
function update_option( string $key, $value ): bool {
	$GLOBALS['__wp_options'][ $key ] = $value;
	return true;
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
function taxonomy_exists( string $taxonomy ): bool {
	return ! empty( $GLOBALS['__wp_taxonomies'][ $taxonomy ] );
}
function wp_get_post_terms( int $post_id, string $taxonomy, array $args = array() ) {
	$terms = $GLOBALS['__wp_post_terms'][ $post_id ][ $taxonomy ] ?? array();
	if ( ( $args['fields'] ?? '' ) === 'ids' ) {
		return array_map( static fn( $t ) => (int) $t->term_id, $terms );
	}
	return $terms;
}
function current_time( string $type ): string {
	return 'Y-m' === $type ? '2026-12' : '2026-12-29 12:00:00';
}

// Lightweight mock logger to capture and inspect log entries.
final class Homey_Sync_Logger {
	public static function log( string $level, string $message ): void {
		$GLOBALS['__wp_logs'][] = array(
			'level'   => strtolower( $level ),
			'message' => $message,
		);
	}
}

require_once __DIR__ . '/../../includes/core/class-homey-channel-sync-rate-adjuster.php';
require_once __DIR__ . '/../../includes/core/class-homey-channel-sync-cron.php';

// ============================================================================
// Assertion Helpers
// ============================================================================
$passed = 0;
$failed = 0;

function reset_wp_state(): void {
	$GLOBALS['__wp_options']    = array();
	$GLOBALS['__wp_post_meta']  = array();
	$GLOBALS['__wp_post_terms'] = array();
	$GLOBALS['__wp_taxonomies'] = array( 'listing_city' => true, 'listing_area' => true );
	$GLOBALS['__wp_filters']    = array();
	$GLOBALS['__wp_logs']       = array();
}

function make_term( int $id, string $name ): stdClass {
	$t          = new stdClass();
	$t->term_id = $id;
	$t->name    = $name;
	$t->slug    = strtolower( str_replace( ' ', '-', $name ) );
	return $t;
}

function assert_eq( $expected, $actual, string $label ): void {
	global $passed, $failed;
	if ( $expected === $actual ) {
		echo "✔ [PASS] {$label}\n";
		$passed++;
	} else {
		echo "❌ [FAIL] {$label}\n   Expected: " . var_export( $expected, true ) . "\n   Actual:   " . var_export( $actual, true ) . "\n";
		$failed++;
	}
}

function assert_true( bool $condition, string $label ): void {
	assert_eq( true, $condition, $label );
}

// ============================================================================
// 1. Calculation Modes: Percentage Discount/Markup & Fixed Discount/Markup
// ============================================================================
reset_wp_state();
$base_rule = array(
	'active'    => true,
	'source'    => 'global',
	'mode'      => 'percentage',
	'value'     => -20.0,
	'rounding'  => 'nearest',
	'min_floor' => '',
);

$res = Homey_Channel_Sync_Rate_Adjuster::calculate_rate( 100.0, $base_rule );
assert_eq( 80.0, $res['rate'], 'Percentage discount: $100 with -20% => $80' );

$res = Homey_Channel_Sync_Rate_Adjuster::calculate_rate( 118.0, $base_rule );
assert_eq( 94.0, $res['rate'], 'Percentage discount: $118 with -20% (94.4) rounded nearest => $94' );

$res = Homey_Channel_Sync_Rate_Adjuster::calculate_rate( 110.0, array_merge( $base_rule, array( 'value' => 10.0, 'rounding' => 'ceil' ) ) );
assert_eq( 121.0, $res['rate'], 'Percentage markup: $110 with +10% ceil => $121 (IEEE-754 precision safe)' );

$res = Homey_Channel_Sync_Rate_Adjuster::calculate_rate( 100.0, array_merge( $base_rule, array( 'mode' => 'fixed', 'value' => -15.0 ) ) );
assert_eq( 85.0, $res['rate'], 'Fixed discount: $100 with -$15 => $85' );

$res = Homey_Channel_Sync_Rate_Adjuster::calculate_rate( 100.0, array_merge( $base_rule, array( 'mode' => 'fixed', 'value' => 10.0 ) ) );
assert_eq( 110.0, $res['rate'], 'Fixed markup: $100 with +$10 => $110' );

// ============================================================================
// 2. Rounding Rules: nearest, floor, ceil, exact
// ============================================================================
// $117 * 0.80 = 93.6
assert_eq( 94.0, Homey_Channel_Sync_Rate_Adjuster::calculate_rate( 117.0, array_merge( $base_rule, array( 'rounding' => 'nearest' ) ) )['rate'], 'Rounding nearest: 93.6 => 94' );
assert_eq( 93.0, Homey_Channel_Sync_Rate_Adjuster::calculate_rate( 117.0, array_merge( $base_rule, array( 'rounding' => 'floor' ) ) )['rate'], 'Rounding floor: 93.6 => 93' );
assert_eq( 94.0, Homey_Channel_Sync_Rate_Adjuster::calculate_rate( 117.0, array_merge( $base_rule, array( 'rounding' => 'ceil' ) ) )['rate'], 'Rounding ceil: 93.6 => 94' );
assert_eq( 93.6, Homey_Channel_Sync_Rate_Adjuster::calculate_rate( 117.0, array_merge( $base_rule, array( 'rounding' => 'exact' ) ) )['rate'], 'Rounding exact: 93.6 => 93.6' );

// $118 * 0.80 = 94.4
assert_eq( 94.0, Homey_Channel_Sync_Rate_Adjuster::calculate_rate( 118.0, array_merge( $base_rule, array( 'rounding' => 'nearest' ) ) )['rate'], 'Rounding nearest: 94.4 => 94' );
assert_eq( 94.0, Homey_Channel_Sync_Rate_Adjuster::calculate_rate( 118.0, array_merge( $base_rule, array( 'rounding' => 'floor' ) ) )['rate'], 'Rounding floor: 94.4 => 94' );
assert_eq( 95.0, Homey_Channel_Sync_Rate_Adjuster::calculate_rate( 118.0, array_merge( $base_rule, array( 'rounding' => 'ceil' ) ) )['rate'], 'Rounding ceil: 94.4 => 95' );
assert_eq( 94.4, Homey_Channel_Sync_Rate_Adjuster::calculate_rate( 118.0, array_merge( $base_rule, array( 'rounding' => 'exact' ) ) )['rate'], 'Rounding exact: 94.4 => 94.4' );

// ============================================================================
// 3. Minimum Nightly Rate Floor Clamping (Global, Area, Listing) & Non-Positive Guard
// ============================================================================
reset_wp_state();
$res_floor = Homey_Channel_Sync_Rate_Adjuster::calculate_rate(
	60.0,
	array_merge( $base_rule, array( 'value' => -30.0, 'min_floor' => '50' ) )
);
assert_eq( 50.0, $res_floor['rate'], 'Global floor clamp: $60 - 30% ($42) clamped to $50' );
assert_true( $res_floor['clamped'], 'Floor clamp flag is true' );
assert_eq( 'floor', $res_floor['clamped_reason'], 'Floor clamp reason is floor' );

$res_nonpos_whole = Homey_Channel_Sync_Rate_Adjuster::calculate_rate(
	100.0,
	array_merge( $base_rule, array( 'value' => -150.0, 'rounding' => 'nearest', 'min_floor' => '' ) )
);
assert_eq( 1.0, $res_nonpos_whole['rate'], 'Non-positive protection (whole dollar): -150% clamped to $1.00' );
assert_eq( 'non_positive', $res_nonpos_whole['clamped_reason'], 'Non-positive clamp reason recorded' );

$res_nonpos_exact = Homey_Channel_Sync_Rate_Adjuster::calculate_rate(
	50.0,
	array_merge( $base_rule, array( 'mode' => 'fixed', 'value' => -50.0, 'rounding' => 'exact', 'min_floor' => '' ) )
);
assert_eq( 0.01, $res_nonpos_exact['rate'], 'Non-positive protection (exact): $50 - $50 ($0) clamped to $0.01' );
assert_eq( 'non_positive', $res_nonpos_exact['clamped_reason'], 'Non-positive exact clamp reason recorded' );

// Test area floor and listing floor overrides
$options_floors = array(
	'rate_adjustment_enabled'    => '1',
	'rate_adjustment_mode'       => 'percentage',
	'rate_adjustment_value'      => -30.0,
	'rate_adjustment_rounding'   => 'nearest',
	'rate_adjustment_min_floor'  => '50',
	'rate_adjustment_area_rules' => array(
		array(
			'taxonomy'  => 'listing_city',
			'term_id'   => 20,
			'mode'      => 'percentage',
			'value'     => -30.0,
			'min_floor' => '65',
		),
	),
);
$GLOBALS['__wp_post_terms'][101]['listing_city'] = array( make_term( 20, 'Brooklyn' ) );
$rule_area_floor                                 = Homey_Channel_Sync_Rate_Adjuster::resolve_rule( 101, $options_floors );
assert_eq( '65', $rule_area_floor['min_floor'], 'Area rule floor ($65) overrides global floor ($50)' );
assert_eq( 65.0, Homey_Channel_Sync_Rate_Adjuster::calculate_rate( 80.0, $rule_area_floor )['rate'], 'Area floor clamps $80 - 30% ($56) to $65' );

update_post_meta(
	102,
	Homey_Channel_Sync_Rate_Adjuster::META_LISTING_OVERRIDE,
	array(
		'scope'     => 'override',
		'mode'      => 'percentage',
		'value'     => -30.0,
		'min_floor' => '75',
	)
);
$rule_listing_floor = Homey_Channel_Sync_Rate_Adjuster::resolve_rule( 102, $options_floors );
assert_eq( '75', $rule_listing_floor['min_floor'], 'Listing override floor ($75) overrides global floor ($50)' );
assert_eq( 75.0, Homey_Channel_Sync_Rate_Adjuster::calculate_rate( 90.0, $rule_listing_floor )['rate'], 'Listing floor clamps $90 - 30% ($63) to $75' );

update_post_meta(
	103,
	Homey_Channel_Sync_Rate_Adjuster::META_LISTING_OVERRIDE,
	array(
		'scope'     => 'override',
		'mode'      => 'percentage',
		'value'     => -30.0,
		'min_floor' => '',
	)
);
$rule_listing_inherit_floor = Homey_Channel_Sync_Rate_Adjuster::resolve_rule( 103, $options_floors );
assert_eq( '50', $rule_listing_inherit_floor['min_floor'], 'Listing override with blank floor inherits global default floor ($50)' );

// ============================================================================
// 4. Rule Precedence: Per-Listing > Subarea (listing_area) > Area/City (listing_city) > Global
// ============================================================================
reset_wp_state();
$precedence_options = array(
	'rate_adjustment_enabled'    => '1',
	'rate_adjustment_mode'       => 'percentage',
	'rate_adjustment_value'      => -15.0,
	'rate_adjustment_rounding'   => 'nearest',
	'rate_adjustment_min_floor'  => '',
	'rate_adjustment_area_rules' => array(
		array(
			'taxonomy'  => 'listing_city',
			'term_id'   => 10,
			'mode'      => 'percentage',
			'value'     => -10.0,
			'min_floor' => '',
		),
		array(
			'taxonomy'  => 'listing_city',
			'term_id'   => 20,
			'mode'      => 'percentage',
			'value'     => -20.0,
			'min_floor' => '',
		),
		array(
			'taxonomy'  => 'listing_area',
			'term_id'   => 30,
			'mode'      => 'fixed',
			'value'     => -25.0,
			'min_floor' => '',
		),
	),
);

// Listing 201: No terms, no override -> Global (-15%)
$r201 = Homey_Channel_Sync_Rate_Adjuster::resolve_rule( 201, $precedence_options );
assert_eq( 'global', $r201['source'], 'Precedence: Listing with no matching terms resolves to global' );
assert_eq( -15.0, $r201['value'], 'Precedence: Global value is -15%' );
assert_eq( 'Global (-15%)', $r201['label'], 'Precedence: Global label formatted correctly' );

// Listing 202: Manhattan (listing_city) -> -10%
$GLOBALS['__wp_post_terms'][202]['listing_city'] = array( make_term( 10, 'Manhattan' ) );
$r202                                            = Homey_Channel_Sync_Rate_Adjuster::resolve_rule( 202, $precedence_options );
assert_eq( 'listing_city', $r202['source'], 'Precedence: Manhattan listing resolves to listing_city' );
assert_eq( -10.0, $r202['value'], 'Precedence: Manhattan value is -10%' );
assert_eq( 'Area: Manhattan (-10%)', $r202['label'], 'Precedence: Area badge label shows Manhattan (-10%)' );

// Listing 203: Brooklyn (listing_city) -> -20%
$GLOBALS['__wp_post_terms'][203]['listing_city'] = array( make_term( 20, 'Brooklyn' ) );
$r203                                            = Homey_Channel_Sync_Rate_Adjuster::resolve_rule( 203, $precedence_options );
assert_eq( 'listing_city', $r203['source'], 'Precedence: Brooklyn listing resolves to listing_city' );
assert_eq( -20.0, $r203['value'], 'Precedence: Brooklyn value is -20%' );
assert_eq( 'Area: Brooklyn (-20%)', $r203['label'], 'Precedence: Area badge label shows Brooklyn (-20%)' );

// Listing 204: Brooklyn (listing_city) + Williamsburg (listing_area) -> Subarea beats Area/City
$GLOBALS['__wp_post_terms'][204]['listing_city'] = array( make_term( 20, 'Brooklyn' ) );
$GLOBALS['__wp_post_terms'][204]['listing_area'] = array( make_term( 30, 'Williamsburg' ) );
$r204                                            = Homey_Channel_Sync_Rate_Adjuster::resolve_rule( 204, $precedence_options );
assert_eq( 'listing_area', $r204['source'], 'Precedence: Subarea (listing_area) beats Area/City (listing_city)' );
assert_eq( 'fixed', $r204['mode'], 'Precedence: Subarea fixed mode applied' );
assert_eq( -25.0, $r204['value'], 'Precedence: Subarea value is -$25' );
assert_eq( 'Subarea: Williamsburg (-$25)', $r204['label'], 'Precedence: Subarea badge label formatted correctly' );

// Listing 205: Brooklyn + Williamsburg + Per-Listing Override -> Per-Listing beats Subarea & Area & Global
$GLOBALS['__wp_post_terms'][205]['listing_city'] = array( make_term( 20, 'Brooklyn' ) );
$GLOBALS['__wp_post_terms'][205]['listing_area'] = array( make_term( 30, 'Williamsburg' ) );
update_post_meta(
	205,
	Homey_Channel_Sync_Rate_Adjuster::META_LISTING_OVERRIDE,
	array(
		'scope'     => 'override',
		'mode'      => 'percentage',
		'value'     => -5.0,
		'min_floor' => '',
	)
);
$r205 = Homey_Channel_Sync_Rate_Adjuster::resolve_rule( 205, $precedence_options );
assert_eq( 'listing', $r205['source'], 'Precedence: Per-Listing Override beats Subarea, Area/City, and Global' );
assert_eq( -5.0, $r205['value'], 'Precedence: Per-Listing Override value is -5%' );
assert_eq( 'Listing Override (-5%)', $r205['label'], 'Precedence: Listing Override label formatted correctly' );

// ============================================================================
// 5. Explicit Opt-Out / Exclusion at Both Area and Per-Listing Levels
// ============================================================================
reset_wp_state();
$exclusion_options = array(
	'rate_adjustment_enabled'    => '1',
	'rate_adjustment_mode'       => 'percentage',
	'rate_adjustment_value'      => -20.0,
	'rate_adjustment_rounding'   => 'nearest',
	'rate_adjustment_min_floor'  => '50',
	'rate_adjustment_area_rules' => array(
		array(
			'taxonomy'  => 'listing_city',
			'term_id'   => 10,
			'mode'      => 'exclude',
			'value'     => 0.0,
			'min_floor' => '',
		),
	),
);

// Area exclusion
$GLOBALS['__wp_post_terms'][301]['listing_city'] = array( make_term( 10, 'Manhattan' ) );
$r301                                            = Homey_Channel_Sync_Rate_Adjuster::resolve_rule( 301, $exclusion_options );
assert_eq( 'excluded', $r301['source'], 'Area exclusion resolves to source=excluded' );
assert_eq( 'listing_city', $r301['excluded_by'], 'Area exclusion records excluded_by=listing_city' );
assert_eq( 118.0, Homey_Channel_Sync_Rate_Adjuster::calculate_rate( 118.0, $r301 )['rate'], 'Area exclusion preserves raw PMS rate untouched' );

// Per-listing exclusion beats global -20%
update_post_meta(
	302,
	Homey_Channel_Sync_Rate_Adjuster::META_LISTING_OVERRIDE,
	array( 'scope' => 'exclude' )
);
$r302 = Homey_Channel_Sync_Rate_Adjuster::resolve_rule( 302, $exclusion_options );
assert_eq( 'excluded', $r302['source'], 'Per-listing exclusion resolves to source=excluded' );
assert_eq( 'listing', $r302['excluded_by'], 'Per-listing exclusion records excluded_by=listing' );
assert_eq( 118.0, Homey_Channel_Sync_Rate_Adjuster::calculate_rate( 118.0, $r302 )['rate'], 'Per-listing exclusion preserves raw PMS rate untouched' );

// ============================================================================
// 6. Deterministic Multi-Term Tie-Breaking
// ============================================================================
reset_wp_state();
$GLOBALS['__wp_post_terms'][401]['listing_city'] = array(
	make_term( 10, 'Manhattan' ),
	make_term( 20, 'Brooklyn' ),
);

// Order A: Brooklyn first, Manhattan second -> Brooklyn wins
$tie_opts_a = array(
	'rate_adjustment_enabled'    => '1',
	'rate_adjustment_mode'       => 'percentage',
	'rate_adjustment_value'      => -5.0,
	'rate_adjustment_rounding'   => 'nearest',
	'rate_adjustment_area_rules' => array(
		array( 'taxonomy' => 'listing_city', 'term_id' => 20, 'mode' => 'percentage', 'value' => -20.0, 'min_floor' => '' ),
		array( 'taxonomy' => 'listing_city', 'term_id' => 10, 'mode' => 'percentage', 'value' => -10.0, 'min_floor' => '' ),
	),
);
$r401_a = Homey_Channel_Sync_Rate_Adjuster::resolve_rule( 401, $tie_opts_a );
assert_eq( 20, $r401_a['term_id'], 'Tie-break Order A: Brooklyn (#1 priority) wins over Manhattan (#2)' );
assert_eq( -20.0, $r401_a['value'], 'Tie-break Order A: winning value is -20%' );
assert_eq( 2, count( $r401_a['tie_break'] ), 'Tie-break Order A records both matched terms for logging' );

// Order B: Manhattan first, Brooklyn second -> Manhattan wins
$tie_opts_b                               = $tie_opts_a;
$tie_opts_b['rate_adjustment_area_rules'] = array_reverse( $tie_opts_a['rate_adjustment_area_rules'] );
$r401_b                                   = Homey_Channel_Sync_Rate_Adjuster::resolve_rule( 401, $tie_opts_b );
assert_eq( 10, $r401_b['term_id'], 'Tie-break Order B: Manhattan (#1 priority) wins over Brooklyn (#2)' );
assert_eq( -10.0, $r401_b['value'], 'Tie-break Order B: winning value is -10%' );
assert_eq( 2, count( $r401_b['tie_break'] ), 'Tie-break Order B records both matched terms for logging' );

// ============================================================================
// 7. Filter Hook Extensibility (homey_channel_sync_adjusted_rate)
// ============================================================================
reset_wp_state();
$captured_args = null;
add_filter(
	'homey_channel_sync_adjusted_rate',
	static function ( $adjusted_rate, $raw_rate, $listing_id, $date_str, $adjustment_config ) use ( &$captured_args ) {
		$captured_args = array(
			'adjusted_rate' => $adjusted_rate,
			'raw_rate'      => $raw_rate,
			'listing_id'    => $listing_id,
			'date_str'      => $date_str,
			'source'        => $adjustment_config['source'] ?? '',
		);
		return $adjusted_rate + 3.5;
	},
	10,
	5
);

$filter_rule = array(
	'active'    => true,
	'source'    => 'global',
	'mode'      => 'percentage',
	'value'     => -20.0,
	'rounding'  => 'nearest',
	'min_floor' => '',
);
$res_filtered = Homey_Channel_Sync_Rate_Adjuster::calculate_rate( 100.0, $filter_rule, 501, '2026-12-30' );
assert_eq( 83.5, $res_filtered['rate'], 'Filter hook homey_channel_sync_adjusted_rate overrides calculated rate ($80 + $3.50 => $83.50)' );
assert_eq( 80.0, $captured_args['adjusted_rate'], 'Filter hook receives computed adjusted rate' );
assert_eq( 100.0, $captured_args['raw_rate'], 'Filter hook receives original raw PMS rate' );
assert_eq( 501, $captured_args['listing_id'], 'Filter hook receives listing ID' );
assert_eq( '2026-12-30', $captured_args['date_str'], 'Filter hook receives date string' );
assert_eq( 'global', $captured_args['source'], 'Filter hook receives resolved rule config' );
remove_all_filters( 'homey_channel_sync_adjusted_rate' );

// ============================================================================
// 8. Full Sync Pipeline Persistence, Logging & Safe Rollback on Disable
// ============================================================================
reset_wp_state();
$sync_options = array(
	'feature_price_sync'         => '1',
	'rate_adjustment_enabled'    => '1',
	'rate_adjustment_mode'       => 'percentage',
	'rate_adjustment_value'      => -20.0,
	'rate_adjustment_rounding'   => 'nearest',
	'rate_adjustment_min_floor'  => '70',
	'rate_adjustment_area_rules' => array(
		array( 'taxonomy' => 'listing_city', 'term_id' => 20, 'mode' => 'percentage', 'value' => -20.0, 'min_floor' => '70' ),
		array( 'taxonomy' => 'listing_city', 'term_id' => 10, 'mode' => 'percentage', 'value' => -10.0, 'min_floor' => '' ),
	),
);
update_option( 'ejames_channel_sync_options', $sync_options );

// Listing 601 has both Brooklyn and Manhattan (triggers tie-break log + floor clamp on $80 -> $64 -> $70!)
$GLOBALS['__wp_post_terms'][601]['listing_city'] = array(
	make_term( 10, 'Manhattan' ),
	make_term( 20, 'Brooklyn' ),
);
update_post_meta( 601, 'homey_booking_type', 'per_day' );
update_post_meta( 601, 'homey_night_price', '150' );

$raw_rates = array(
	'2026-12-30' => 118.0, // -20% = 94.4 -> nearest 94.0
	'2026-12-31' => 80.0,  // -20% = 64.0 -> floor clamped to 70.0
);

$cron = new Homey_Channel_Sync_Cron();
$cron->sync_listing_rates( 601, $raw_rates, $sync_options );

$saved_raw = get_post_meta( 601, '_homey_sync_raw_daily_rates', true );
$saved_adj = get_post_meta( 601, '_homey_sync_daily_rates', true );
$saved_cp  = get_post_meta( 601, 'homey_custom_period', true );
$ts1       = ( new DateTime( '2026-12-30' ) )->getTimestamp();
$ts2       = ( new DateTime( '2026-12-31' ) )->getTimestamp();
$applied   = get_post_meta( 601, '_homey_sync_applied_rate_rule', true );

assert_eq( 118.0, $saved_raw['2026-12-30'], 'Sync preserves raw PMS rate in _homey_sync_raw_daily_rates (day 1)' );
assert_eq( 80.0, $saved_raw['2026-12-31'], 'Sync preserves raw PMS rate in _homey_sync_raw_daily_rates (day 2)' );
assert_eq( 94.0, $saved_adj['2026-12-30'], 'Sync writes adjusted rate to _homey_sync_daily_rates (day 1: $118 -> $94)' );
assert_eq( 70.0, $saved_adj['2026-12-31'], 'Sync writes floor-clamped rate to _homey_sync_daily_rates (day 2: $80 -> $70)' );
assert_eq( 94.0, $saved_cp[ $ts1 ]['night_price'], 'Sync writes adjusted rate to homey_custom_period night_price' );
assert_eq( 70.0, $saved_cp[ $ts2 ]['night_price'], 'Sync writes floor-clamped rate to homey_custom_period night_price' );
assert_eq( '94', get_post_meta( 601, 'homey_night_price', true ), 'Sync updates homey_night_price with adjusted first-day rate' );
assert_eq( '94', get_post_meta( 601, 'homey_nightly_price', true ), 'Sync updates homey_nightly_price with adjusted first-day rate' );
assert_eq( '94', get_post_meta( 601, '_homey_sync_base_price_override', true ), 'Sync updates _homey_sync_base_price_override' );
assert_eq( 'listing_city', $applied['source'], 'Sync stores applied rule metadata source=listing_city' );
assert_eq( 1, $applied['clamped_count'], 'Sync stores clamped_count=1 in applied rule metadata' );

// Verify Homey_Sync_Logger recorded rule resolution, tie-break, and floor clamp warning
$log_messages = array_map( static fn( $l ) => $l['level'] . ':' . $l['message'], $GLOBALS['__wp_logs'] );
$all_logs_str = implode( "\n", $log_messages );
assert_true( str_contains( $all_logs_str, 'Rule Source: listing_city' ), 'Logger records resolved rule source' );
assert_true( str_contains( $all_logs_str, '$118.00 -> $94.00' ), 'Logger records sample raw -> adjusted transformation' );
assert_true( str_contains( $all_logs_str, 'Multi-Term Tie-Break' ), 'Logger records multi-term tie-break' );
assert_true( str_contains( $all_logs_str, 'warning:Rate Adjustment Floor Clamp' ), 'Logger records warning on floor clamp' );

// Now disable Web Rate Adjustment and re-sync -> must cleanly restore raw PMS rates!
$disabled_options                            = $sync_options;
$disabled_options['rate_adjustment_enabled'] = '0';
update_option( 'ejames_channel_sync_options', $disabled_options );

$cron->sync_listing_rates( 601, $raw_rates, $disabled_options );

$reverted_adj = get_post_meta( 601, '_homey_sync_daily_rates', true );
$reverted_cp  = get_post_meta( 601, 'homey_custom_period', true );
$reverted_app = get_post_meta( 601, '_homey_sync_applied_rate_rule', true );

assert_eq( 118.0, $reverted_adj['2026-12-30'], 'Rollback: disabling adjustment restores raw PMS rate (day 1 = $118)' );
assert_eq( 80.0, $reverted_adj['2026-12-31'], 'Rollback: disabling adjustment restores raw PMS rate (day 2 = $80)' );
assert_eq( 118.0, $reverted_cp[ $ts1 ]['night_price'], 'Rollback: homey_custom_period restored to raw $118' );
assert_eq( 80.0, $reverted_cp[ $ts2 ]['night_price'], 'Rollback: homey_custom_period restored to raw $80' );
assert_eq( '118', get_post_meta( 601, 'homey_night_price', true ), 'Rollback: homey_night_price restored to raw $118' );
assert_eq( 'disabled', $reverted_app['source'], 'Rollback: applied rule metadata reflects disabled state' );

// ============================================================================
// 9. Promo Code Stacking Notice Helper & Missing Taxonomy Gracefulness
// ============================================================================
assert_true( Homey_Channel_Sync_Rate_Adjuster::has_negative_adjustment( $sync_options ), 'has_negative_adjustment returns true for enabled negative discount' );
assert_eq( false, Homey_Channel_Sync_Rate_Adjuster::has_negative_adjustment( $disabled_options ), 'has_negative_adjustment returns false when disabled' );
assert_eq(
	false,
	Homey_Channel_Sync_Rate_Adjuster::has_negative_adjustment(
		array(
			'rate_adjustment_enabled'    => '1',
			'rate_adjustment_value'      => 10.0,
			'rate_adjustment_area_rules' => array(),
		)
	),
	'has_negative_adjustment returns false for positive markup only'
);

// Graceful handling when taxonomies do not exist on an installation
$GLOBALS['__wp_taxonomies'] = array();
$r_missing_tax              = Homey_Channel_Sync_Rate_Adjuster::resolve_rule( 601, $sync_options );
assert_eq( 'global', $r_missing_tax['source'], 'Gracefully falls back to global when location taxonomies are absent' );

// ============================================================================
// 10. per_day_date Meta Field & Options Sanitization Edge Cases
// ============================================================================
reset_wp_state();
update_post_meta( 701, 'homey_booking_type', 'per_day_date' );
update_post_meta( 701, 'homey_day_date_price', '120' );
$day_date_opts = array(
	'rate_adjustment_enabled'  => '1',
	'rate_adjustment_mode'     => 'fixed',
	'rate_adjustment_value'    => -10.0,
	'rate_adjustment_rounding' => 'nearest',
);
$cron->sync_listing_rates( 701, array( '2026-12-30' => 100.0 ), $day_date_opts );
assert_eq( '90', get_post_meta( 701, 'homey_day_date_price', true ), 'Sync updates homey_day_date_price for per_day_date listings' );
assert_eq( '90', get_post_meta( 701, '_homey_sync_base_price_override', true ), 'Sync updates _homey_sync_base_price_override for per_day_date listings' );

$sanitized_opts = Homey_Channel_Sync_Rate_Adjuster::sanitize_options(
	array(
		'rate_adjustment_enabled'            => '1',
		'rate_adjustment_mode'               => 'invalid_mode',
		'rate_adjustment_value'              => '-12.5',
		'rate_adjustment_rounding'           => 'invalid_round',
		'rate_adjustment_min_floor'          => '-25',
		'rate_adjustment_show_strikethrough' => '1',
		'rate_adjustment_area_rules'         => array(
			array( 'taxonomy' => 'invalid_tax', 'term_id' => 5, 'mode' => 'percentage', 'value' => -10 ),
			array( 'taxonomy' => 'listing_city', 'term_id' => 0, 'mode' => 'percentage', 'value' => -10 ),
			array( 'taxonomy' => 'listing_city', 'term_id' => 20, 'mode' => 'exclude', 'value' => -15, 'min_floor' => '50' ),
			array( 'taxonomy' => 'listing_area', 'term_id' => 30, 'mode' => 'fixed', 'value' => -12.5, 'min_floor' => '45.5' ),
		),
	)
);
assert_eq( 'percentage', $sanitized_opts['rate_adjustment_mode'], 'Sanitizer falls back invalid mode to percentage' );
assert_eq( 'nearest', $sanitized_opts['rate_adjustment_rounding'], 'Sanitizer falls back invalid rounding to nearest' );
assert_eq( '', $sanitized_opts['rate_adjustment_min_floor'], 'Sanitizer rejects negative floor' );
assert_eq( 2, count( $sanitized_opts['rate_adjustment_area_rules'] ), 'Sanitizer drops invalid taxonomy/term area rules' );
assert_eq( 0.0, $sanitized_opts['rate_adjustment_area_rules'][0]['value'], 'Sanitizer zeroes value for exclude rules' );
assert_eq( '', $sanitized_opts['rate_adjustment_area_rules'][0]['min_floor'], 'Sanitizer clears floor for exclude rules' );
assert_eq( '45.5', $sanitized_opts['rate_adjustment_area_rules'][1]['min_floor'], 'Sanitizer preserves valid positive area floor' );

echo "\n=== Rate Adjuster PHP Unit & Integration Tests: {$passed} passed, {$failed} failed ===\n";
exit( $failed > 0 ? 1 : 0 );
