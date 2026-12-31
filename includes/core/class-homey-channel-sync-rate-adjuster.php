<?php
/**
 * Direct Booking Web Rate Adjuster Class.
 *
 * Resolves hierarchical rate adjustment rules (Per-Listing Override >
 * Subarea taxonomy > Area/City taxonomy > Global default), computes adjusted
 * nightly rates with rounding and floor guardrails, and exposes extensibility hooks.
 *
 * @package HomeyChannelSync
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Rate Adjuster Engine.
 *
 * @package HomeyChannelSync
 */
class Homey_Channel_Sync_Rate_Adjuster {

	/**
	 * Post meta key storing unmodified raw PMS daily rates.
	 */
	public const META_RAW_DAILY_RATES = '_homey_sync_raw_daily_rates';

	/**
	 * Post meta key storing per-listing rate adjustment overrides.
	 */
	public const META_LISTING_OVERRIDE = '_homey_sync_rate_adjustment_override';

	/**
	 * Post meta key storing the last resolved/applied rate adjustment rule metadata.
	 */
	public const META_APPLIED_RULE = '_homey_sync_applied_rate_rule';

	/**
	 * Supported Homey location taxonomies in strict precedence order (most specific first).
	 *
	 * @var array<int, string>
	 */
	public const TAXONOMY_PRECEDENCE = array( 'listing_area', 'listing_city' );

	/**
	 * Allowed global/listing adjustment modes.
	 *
	 * @var array<int, string>
	 */
	public const VALID_MODES = array( 'percentage', 'fixed' );

	/**
	 * Allowed area/taxonomy rule modes.
	 *
	 * @var array<int, string>
	 */
	public const VALID_AREA_MODES = array( 'percentage', 'fixed', 'exclude' );

	/**
	 * Allowed rounding modes.
	 *
	 * @var array<int, string>
	 */
	public const VALID_ROUNDING = array( 'nearest', 'floor', 'ceil', 'exact' );

	/**
	 * Allowed per-listing override scopes.
	 *
	 * @var array<int, string>
	 */
	public const VALID_OVERRIDE_SCOPES = array( 'inherit', 'override', 'exclude' );

	/**
	 * Return default Web Rate Adjustment option keys and values.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_default_options(): array {
		return array(
			'rate_adjustment_enabled'            => '0',
			'rate_adjustment_mode'               => 'percentage',
			'rate_adjustment_value'              => 0.0,
			'rate_adjustment_rounding'           => 'nearest',
			'rate_adjustment_min_floor'          => '',
			'rate_adjustment_area_rules'         => array(),
			'rate_adjustment_show_strikethrough' => '0',
		);
	}

	/**
	 * Sanitize all Web Rate Adjustment option keys.
	 *
	 * @param array<string, mixed> $input Raw options input.
	 * @return array<string, mixed> Sanitized adjustment options.
	 */
	public static function sanitize_options( array $input ): array {
		$defaults  = self::get_default_options();
		$sanitized = array();

		$sanitized['rate_adjustment_enabled']            = isset( $input['rate_adjustment_enabled'] ) && '1' === (string) $input['rate_adjustment_enabled'] ? '1' : '0';
		$sanitized['rate_adjustment_show_strikethrough'] = isset( $input['rate_adjustment_show_strikethrough'] ) && '1' === (string) $input['rate_adjustment_show_strikethrough'] ? '1' : '0';

		$raw_mode                          = isset( $input['rate_adjustment_mode'] ) ? sanitize_text_field( (string) $input['rate_adjustment_mode'] ) : $defaults['rate_adjustment_mode'];
		$sanitized['rate_adjustment_mode'] = in_array( $raw_mode, self::VALID_MODES, true ) ? $raw_mode : $defaults['rate_adjustment_mode'];

		$raw_value                          = $input['rate_adjustment_value'] ?? $defaults['rate_adjustment_value'];
		$sanitized['rate_adjustment_value'] = is_numeric( $raw_value ) ? round( (float) $raw_value, 4 ) : 0.0;

		$raw_rounding                          = isset( $input['rate_adjustment_rounding'] ) ? sanitize_text_field( (string) $input['rate_adjustment_rounding'] ) : $defaults['rate_adjustment_rounding'];
		$sanitized['rate_adjustment_rounding'] = in_array( $raw_rounding, self::VALID_ROUNDING, true ) ? $raw_rounding : $defaults['rate_adjustment_rounding'];

		$sanitized['rate_adjustment_min_floor']  = self::sanitize_floor_value( $input['rate_adjustment_min_floor'] ?? '' );
		$sanitized['rate_adjustment_area_rules'] = self::sanitize_area_rules( $input['rate_adjustment_area_rules'] ?? array() );

		return $sanitized;
	}

	/**
	 * Sanitize an optional minimum nightly rate floor value.
	 *
	 * @param mixed $raw_floor Raw input value.
	 * @return string Empty string when unset/non-positive, otherwise formatted positive numeric string.
	 */
	public static function sanitize_floor_value( $raw_floor ): string {
		if ( '' === $raw_floor || null === $raw_floor ) {
			return '';
		}
		if ( ! is_numeric( $raw_floor ) ) {
			return '';
		}
		$float_val = round( (float) $raw_floor, 2 );
		if ( $float_val <= 0 ) {
			return '';
		}
		return (string) $float_val;
	}

	/**
	 * Sanitize ordered Area / Subarea taxonomy rules array.
	 *
	 * Preserves configured priority ordering for deterministic multi-term tie-breaking.
	 *
	 * @param mixed $raw_rules Raw rules array.
	 * @return array<int, array<string, mixed>> Sanitized ordered rules list.
	 */
	public static function sanitize_area_rules( $raw_rules ): array {
		if ( ! is_array( $raw_rules ) ) {
			return array();
		}

		$sanitized = array();

		foreach ( $raw_rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}

			$taxonomy = isset( $rule['taxonomy'] ) ? sanitize_text_field( (string) $rule['taxonomy'] ) : '';
			if ( ! in_array( $taxonomy, self::TAXONOMY_PRECEDENCE, true ) ) {
				continue;
			}

			$term_id = isset( $rule['term_id'] ) ? (int) $rule['term_id'] : 0;
			if ( $term_id <= 0 ) {
				continue;
			}

			$mode = isset( $rule['mode'] ) ? sanitize_text_field( (string) $rule['mode'] ) : 'percentage';
			if ( ! in_array( $mode, self::VALID_AREA_MODES, true ) ) {
				$mode = 'percentage';
			}

			$value     = 0.0;
			$min_floor = '';

			if ( 'exclude' !== $mode ) {
				$raw_val   = $rule['value'] ?? 0;
				$value     = is_numeric( $raw_val ) ? round( (float) $raw_val, 4 ) : 0.0;
				$min_floor = self::sanitize_floor_value( $rule['min_floor'] ?? '' );
			}

			$sanitized[] = array(
				'taxonomy'  => $taxonomy,
				'term_id'   => $term_id,
				'mode'      => $mode,
				'value'     => $value,
				'min_floor' => $min_floor,
			);
		}

		return $sanitized;
	}

	/**
	 * Sanitize a per-listing rate adjustment override structure.
	 *
	 * @param mixed $input Raw override input.
	 * @return array<string, mixed> Normalized override array.
	 */
	public static function sanitize_listing_override( $input ): array {
		if ( ! is_array( $input ) ) {
			return array( 'scope' => 'inherit' );
		}

		$scope = isset( $input['scope'] ) ? sanitize_text_field( (string) $input['scope'] ) : 'inherit';
		if ( ! in_array( $scope, self::VALID_OVERRIDE_SCOPES, true ) ) {
			$scope = 'inherit';
		}

		if ( 'inherit' === $scope ) {
			return array( 'scope' => 'inherit' );
		}

		if ( 'exclude' === $scope ) {
			return array( 'scope' => 'exclude' );
		}

		$mode = isset( $input['mode'] ) ? sanitize_text_field( (string) $input['mode'] ) : 'percentage';
		if ( ! in_array( $mode, self::VALID_MODES, true ) ) {
			$mode = 'percentage';
		}

		$raw_value = $input['value'] ?? 0;
		$value     = is_numeric( $raw_value ) ? round( (float) $raw_value, 4 ) : 0.0;
		$min_floor = self::sanitize_floor_value( $input['min_floor'] ?? '' );

		return array(
			'scope'     => 'override',
			'mode'      => $mode,
			'value'     => $value,
			'min_floor' => $min_floor,
		);
	}

	/**
	 * Determine whether any active negative rate adjustment (discount) is configured.
	 *
	 * Used to display the promo code stacking awareness notice in WP-Admin.
	 *
	 * @param array<string, mixed> $options Plugin options.
	 * @return bool True if web rate adjustment is enabled and at least one negative rule exists.
	 */
	public static function has_negative_adjustment( array $options ): bool {
		if ( '1' !== (string) ( $options['rate_adjustment_enabled'] ?? '0' ) ) {
			return false;
		}

		$global_val = (float) ( $options['rate_adjustment_value'] ?? 0.0 );
		if ( $global_val < 0 ) {
			return true;
		}

		$area_rules = $options['rate_adjustment_area_rules'] ?? array();
		if ( is_array( $area_rules ) ) {
			foreach ( $area_rules as $rule ) {
				if ( is_array( $rule ) && 'exclude' !== ( $rule['mode'] ?? '' ) && (float) ( $rule['value'] ?? 0.0 ) < 0 ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Format a signed adjustment delta string for human-readable labels and badges.
	 *
	 * Examples: '-15%', '+10%', '-$15', '+$10.50', '0%'.
	 *
	 * @param string $mode  'percentage' or 'fixed'.
	 * @param float  $value Signed numeric value.
	 * @return string Formatted delta string.
	 */
	public static function format_adjustment_delta( string $mode, float $value ): string {
		$sign      = $value > 0 ? '+' : ( $value < 0 ? '-' : '' );
		$abs_value = abs( $value );
		$formatted = ( floor( $abs_value ) === $abs_value )
			? number_format( $abs_value, 0, '.', '' )
			: rtrim( rtrim( number_format( $abs_value, 2, '.', '' ), '0' ), '.' );

		if ( 'fixed' === $mode ) {
			return $sign . '$' . $formatted;
		}

		return $sign . $formatted . '%';
	}

	/**
	 * Resolve the effective rate adjustment rule for a specific listing.
	 *
	 * Strict precedence order:
	 * 1. Per-Listing Override (_homey_sync_rate_adjustment_override)
	 * 2. Subarea Taxonomy Rule (listing_area)
	 * 3. Area / City Taxonomy Rule (listing_city)
	 * 4. Global Default Adjustment
	 *
	 * @param int                  $listing_id WordPress listing post ID.
	 * @param array<string, mixed> $options    Plugin options array.
	 * @return array<string, mixed> Resolved rule configuration.
	 */
	public static function resolve_rule( int $listing_id, array $options ): array {
		$defaults        = self::get_default_options();
		$enabled         = '1' === (string) ( $options['rate_adjustment_enabled'] ?? $defaults['rate_adjustment_enabled'] );
		$global_mode     = in_array( (string) ( $options['rate_adjustment_mode'] ?? '' ), self::VALID_MODES, true )
			? (string) $options['rate_adjustment_mode']
			: $defaults['rate_adjustment_mode'];
		$global_value    = is_numeric( $options['rate_adjustment_value'] ?? null ) ? (float) $options['rate_adjustment_value'] : 0.0;
		$global_rounding = in_array( (string) ( $options['rate_adjustment_rounding'] ?? '' ), self::VALID_ROUNDING, true )
			? (string) $options['rate_adjustment_rounding']
			: $defaults['rate_adjustment_rounding'];
		$global_floor    = self::sanitize_floor_value( $options['rate_adjustment_min_floor'] ?? '' );

		if ( ! $enabled ) {
			return array(
				'active'      => false,
				'source'      => 'disabled',
				'excluded_by' => '',
				'mode'        => 'none',
				'value'       => 0.0,
				'rounding'    => $global_rounding,
				'min_floor'   => '',
				'taxonomy'    => '',
				'term_id'     => 0,
				'term_name'   => '',
				'tie_break'   => array(),
				'label'       => __( 'Disabled (Raw PMS)', 'ejames-channel-sync-homey' ),
			);
		}

		// 1. Per-Listing Override (_homey_sync_rate_adjustment_override).
		$raw_override = get_post_meta( $listing_id, self::META_LISTING_OVERRIDE, true );
		$override     = self::sanitize_listing_override( $raw_override );

		if ( 'exclude' === $override['scope'] ) {
			return array(
				'active'      => false,
				'source'      => 'excluded',
				'excluded_by' => 'listing',
				'mode'        => 'exclude',
				'value'       => 0.0,
				'rounding'    => $global_rounding,
				'min_floor'   => '',
				'taxonomy'    => '',
				'term_id'     => 0,
				'term_name'   => '',
				'tie_break'   => array(),
				'label'       => __( 'Excluded', 'ejames-channel-sync-homey' ),
			);
		}

		if ( 'override' === $override['scope'] ) {
			$effective_floor = '' !== $override['min_floor'] ? $override['min_floor'] : $global_floor;
			$delta           = self::format_adjustment_delta( $override['mode'], (float) $override['value'] );

			return array(
				'active'      => true,
				'source'      => 'listing',
				'excluded_by' => '',
				'mode'        => $override['mode'],
				'value'       => (float) $override['value'],
				'rounding'    => $global_rounding,
				'min_floor'   => $effective_floor,
				'taxonomy'    => '',
				'term_id'     => 0,
				'term_name'   => '',
				'tie_break'   => array(),
				'label'       => sprintf(
					/* translators: 1: Formatted adjustment delta (e.g. -10% or -$15) */
					__( 'Listing Override (%s)', 'ejames-channel-sync-homey' ),
					$delta
				),
			);
		}

		// 2. Subarea (listing_area) and 3. Area / City (listing_city) Taxonomy Rules.
		$area_rules = self::sanitize_area_rules( $options['rate_adjustment_area_rules'] ?? array() );
		foreach ( self::TAXONOMY_PRECEDENCE as $taxonomy ) {
			$matched = self::match_taxonomy_rule( $listing_id, $taxonomy, $area_rules, $global_rounding, $global_floor );
			if ( null !== $matched ) {
				return $matched;
			}
		}

		// 4. Global Default Adjustment.
		$delta = self::format_adjustment_delta( $global_mode, $global_value );

		return array(
			'active'      => true,
			'source'      => 'global',
			'excluded_by' => '',
			'mode'        => $global_mode,
			'value'       => $global_value,
			'rounding'    => $global_rounding,
			'min_floor'   => $global_floor,
			'taxonomy'    => '',
			'term_id'     => 0,
			'term_name'   => '',
			'tie_break'   => array(),
			'label'       => sprintf(
				/* translators: 1: Formatted adjustment delta (e.g. -15% or -$10) */
				__( 'Global (%s)', 'ejames-channel-sync-homey' ),
				$delta
			),
		);
	}

	/**
	 * Match a listing against configured rules for a specific taxonomy in priority order.
	 *
	 * @param int                             $listing_id      WordPress listing ID.
	 * @param string                          $taxonomy        Taxonomy slug ('listing_area' or 'listing_city').
	 * @param array<int, array<string,mixed>> $area_rules      Ordered rules list.
	 * @param string                          $global_rounding Global rounding mode.
	 * @param string                          $global_floor    Global floor string.
	 * @return array<string, mixed>|null Matched resolved rule or null if no rule matched.
	 */
	private static function match_taxonomy_rule(
		int $listing_id,
		string $taxonomy,
		array $area_rules,
		string $global_rounding,
		string $global_floor
	): ?array {
		if ( empty( $area_rules ) ) {
			return null;
		}

		if ( function_exists( 'taxonomy_exists' ) && ! taxonomy_exists( $taxonomy ) ) {
			return null;
		}

		$terms = wp_get_post_terms( $listing_id, $taxonomy );
		if ( is_wp_error( $terms ) || empty( $terms ) || ! is_array( $terms ) ) {
			return null;
		}

		$term_map = array();
		foreach ( $terms as $term ) {
			if ( is_object( $term ) && isset( $term->term_id ) ) {
				$term_map[ (int) $term->term_id ] = isset( $term->name ) ? (string) $term->name : (string) $term->term_id;
			}
		}

		if ( empty( $term_map ) ) {
			return null;
		}

		// Evaluate rules strictly in configured priority order.
		$matched_rules = array();
		foreach ( $area_rules as $priority_index => $rule ) {
			if ( ( $rule['taxonomy'] ?? '' ) !== $taxonomy ) {
				continue;
			}
			$rule_term_id = (int) ( $rule['term_id'] ?? 0 );
			if ( isset( $term_map[ $rule_term_id ] ) ) {
				$matched_rules[] = array(
					'priority_index' => $priority_index,
					'rule'           => $rule,
					'term_id'        => $rule_term_id,
					'term_name'      => $term_map[ $rule_term_id ],
				);
			}
		}

		if ( empty( $matched_rules ) ) {
			return null;
		}

		$winner    = $matched_rules[0];
		$win_rule  = $winner['rule'];
		$term_name = $winner['term_name'];
		$tie_break = array();

		if ( count( $matched_rules ) > 1 ) {
			foreach ( $matched_rules as $m ) {
				$tie_break[] = array(
					'priority_index' => $m['priority_index'],
					'term_id'        => $m['term_id'],
					'term_name'      => $m['term_name'],
					'mode'           => $m['rule']['mode'],
					'value'          => $m['rule']['value'],
				);
			}
		}

		$prefix = ( 'listing_area' === $taxonomy )
			? __( 'Subarea', 'ejames-channel-sync-homey' )
			: __( 'Area', 'ejames-channel-sync-homey' );

		if ( 'exclude' === $win_rule['mode'] ) {
			return array(
				'active'      => false,
				'source'      => 'excluded',
				'excluded_by' => $taxonomy,
				'mode'        => 'exclude',
				'value'       => 0.0,
				'rounding'    => $global_rounding,
				'min_floor'   => '',
				'taxonomy'    => $taxonomy,
				'term_id'     => $winner['term_id'],
				'term_name'   => $term_name,
				'tie_break'   => $tie_break,
				'label'       => sprintf(
					/* translators: 1: Taxonomy label (Area or Subarea), 2: Term name */
					__( 'Excluded (%1$s: %2$s)', 'ejames-channel-sync-homey' ),
					$prefix,
					$term_name
				),
			);
		}

		$effective_floor = '' !== $win_rule['min_floor'] ? $win_rule['min_floor'] : $global_floor;
		$delta           = self::format_adjustment_delta( $win_rule['mode'], (float) $win_rule['value'] );

		return array(
			'active'      => true,
			'source'      => $taxonomy,
			'excluded_by' => '',
			'mode'        => $win_rule['mode'],
			'value'       => (float) $win_rule['value'],
			'rounding'    => $global_rounding,
			'min_floor'   => $effective_floor,
			'taxonomy'    => $taxonomy,
			'term_id'     => $winner['term_id'],
			'term_name'   => $term_name,
			'tie_break'   => $tie_break,
			'label'       => sprintf(
				/* translators: 1: Taxonomy label (Area or Subarea), 2: Term name, 3: Adjustment delta */
				__( '%1$s: %2$s (%3$s)', 'ejames-channel-sync-homey' ),
				$prefix,
				$term_name,
				$delta
			),
		);
	}

	/**
	 * Compute the adjusted nightly rate for a single raw PMS rate and date.
	 *
	 * Applies percentage/fixed math, floating-point normalization, rounding rule,
	 * minimum nightly rate floor clamping, non-positive protection, and the
	 * `homey_channel_sync_adjusted_rate` WordPress filter hook.
	 *
	 * @param float                $raw_rate   Upstream raw PMS rate.
	 * @param array<string, mixed> $rule       Resolved rule from resolve_rule().
	 * @param int                  $listing_id WordPress listing post ID.
	 * @param string               $date_str   Date string (YYYY-MM-DD).
	 * @return array{rate: float, raw_rate: float, clamped: bool, clamped_reason: string, floor_applied: float}
	 */
	public static function calculate_rate(
		float $raw_rate,
		array $rule,
		int $listing_id = 0,
		string $date_str = ''
	): array {
		$result = array(
			'rate'           => $raw_rate,
			'raw_rate'       => $raw_rate,
			'clamped'        => false,
			'clamped_reason' => '',
			'floor_applied'  => 0.0,
		);

		if ( $raw_rate <= 0 ) {
			return $result;
		}

		$source = (string) ( $rule['source'] ?? 'disabled' );
		if ( 'disabled' === $source ) {
			return $result;
		}

		$is_active = ! empty( $rule['active'] ) && 'exclude' !== ( $rule['mode'] ?? '' ) && 'none' !== ( $rule['mode'] ?? '' );

		if ( ! $is_active ) {
			$adjusted = $raw_rate;
		} else {
			$mode     = (string) ( $rule['mode'] ?? 'percentage' );
			$value    = (float) ( $rule['value'] ?? 0.0 );
			$rounding = (string) ( $rule['rounding'] ?? 'nearest' );

			if ( 'fixed' === $mode ) {
				$computed = $raw_rate + $value;
			} else {
				$computed = $raw_rate * ( 1.0 + ( $value / 100.0 ) );
			}

			// Guard against IEEE-754 floating point drift (e.g. 110 * 1.1 = 121.00000000000001).
			$computed = round( $computed, 6 );

			switch ( $rounding ) {
				case 'floor':
					$adjusted = floor( $computed );
					break;
				case 'ceil':
					$adjusted = ceil( $computed );
					break;
				case 'exact':
					$adjusted = round( $computed, 2 );
					break;
				case 'nearest':
				default:
					$adjusted = round( $computed, 0 );
					break;
			}

			// Enforce optional Minimum Nightly Rate Floor.
			$min_floor = ( isset( $rule['min_floor'] ) && '' !== $rule['min_floor'] && is_numeric( $rule['min_floor'] ) )
				? (float) $rule['min_floor']
				: 0.0;

			if ( $min_floor > 0 && $adjusted < $min_floor ) {
				$adjusted                 = $min_floor;
				$result['clamped']        = true;
				$result['clamped_reason'] = 'floor';
				$result['floor_applied']  = $min_floor;
			}

			// Non-positive protection guardrail: adjusted nightly rate must always be > 0.
			if ( $adjusted <= 0 ) {
				$safe_min                 = ( 'exact' === $rounding ) ? 0.01 : 1.0;
				$adjusted                 = $safe_min;
				$result['clamped']        = true;
				$result['clamped_reason'] = 'non_positive';
				$result['floor_applied']  = $safe_min;
			}
		}

		// Expose extensibility filter before persistence.
		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filter the adjusted nightly rate before persisting to Homey post meta.
			 *
			 * @param float                $adjusted_rate     Computed adjusted nightly rate.
			 * @param float                $raw_rate          Original upstream PMS nightly rate.
			 * @param int                  $listing_id        Homey listing post ID.
			 * @param string               $date_str          Date string (YYYY-MM-DD).
			 * @param array<string, mixed> $adjustment_config Resolved adjustment rule config.
			 */
			$filtered_rate = apply_filters(
				'homey_channel_sync_adjusted_rate',
				$adjusted,
				$raw_rate,
				$listing_id,
				$date_str,
				$rule
			);

			if ( is_numeric( $filtered_rate ) ) {
				$adjusted = (float) $filtered_rate;
			}
		}

		$result['rate'] = (float) $adjusted;
		return $result;
	}

	/**
	 * Apply resolved rate adjustment rule across an entire map of daily rates.
	 *
	 * @param int                  $listing_id      WordPress listing ID.
	 * @param array<string, float> $raw_daily_rates Date => raw PMS rate map.
	 * @param array<string, mixed> $options         Plugin options array.
	 * @return array<string, mixed> Summary containing rule, adjusted_rates, samples, and clamp diagnostics.
	 */
	public static function adjust_daily_rates( int $listing_id, array $raw_daily_rates, array $options ): array {
		$rule            = self::resolve_rule( $listing_id, $options );
		$adjusted_rates  = array();
		$samples         = array();
		$clamped_count   = 0;
		$clamped_samples = array();

		foreach ( $raw_daily_rates as $date_str => $raw_rate ) {
			$raw_float = (float) $raw_rate;
			$calc      = self::calculate_rate( $raw_float, $rule, $listing_id, (string) $date_str );

			$adjusted_rates[ $date_str ] = $calc['rate'];

			if ( count( $samples ) < 3 ) {
				$samples[] = array(
					'date'     => (string) $date_str,
					'raw'      => $raw_float,
					'adjusted' => $calc['rate'],
				);
			}

			if ( $calc['clamped'] ) {
				$clamped_count++;
				if ( count( $clamped_samples ) < 3 ) {
					$clamped_samples[] = array(
						'date'   => (string) $date_str,
						'raw'    => $raw_float,
						'rate'   => $calc['rate'],
						'reason' => $calc['clamped_reason'],
						'floor'  => $calc['floor_applied'],
					);
				}
			}
		}

		return array(
			'rule'            => $rule,
			'raw_rates'       => $raw_daily_rates,
			'adjusted_rates'  => $adjusted_rates,
			'samples'         => $samples,
			'clamped_count'   => $clamped_count,
			'clamped_samples' => $clamped_samples,
		);
	}

	/**
	 * Count how many mapped listings belong to each term in listing_city and listing_area.
	 *
	 * @return array<string, array<int, int>> Map of taxonomy => [ term_id => mapped_listing_count ].
	 */
	public static function get_mapped_listing_counts_by_term(): array {
		$counts = array(
			'listing_city' => array(),
			'listing_area' => array(),
		);

		$mapped_listings = get_posts(
			array(
				'post_type'      => 'listing',
				'posts_per_page' => -1,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'fields'         => 'ids',
				'meta_query'     => array(
					'relation' => 'AND',
					array(
						'key'     => '_homey_sync_cm_property_id',
						'value'   => '',
						'compare' => '!=',
					),
					array(
						'key'     => '_homey_sync_cm_room_id',
						'value'   => '',
						'compare' => '!=',
					),
				),
			)
		);

		if ( empty( $mapped_listings ) || ! is_array( $mapped_listings ) ) {
			return $counts;
		}

		foreach ( array_keys( $counts ) as $taxonomy ) {
			if ( function_exists( 'taxonomy_exists' ) && ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}

			foreach ( $mapped_listings as $listing_id ) {
				$term_ids = wp_get_post_terms( (int) $listing_id, $taxonomy, array( 'fields' => 'ids' ) );
				if ( is_wp_error( $term_ids ) || ! is_array( $term_ids ) ) {
					continue;
				}
				foreach ( $term_ids as $tid ) {
					$tid = (int) $tid;
					if ( ! isset( $counts[ $taxonomy ][ $tid ] ) ) {
						$counts[ $taxonomy ][ $tid ] = 0;
					}
					$counts[ $taxonomy ][ $tid ]++;
				}
			}
		}

		return $counts;
	}

	/**
	 * Fetch available location terms for listing_city and listing_area with mapped counts.
	 *
	 * Gracefully handles environments where taxonomies do not exist or have no terms.
	 *
	 * @return array<string, array<int, array{term_id: int, name: string, slug: string, mapped_count: int}>>
	 */
	public static function get_location_taxonomy_terms(): array {
		$mapped_counts = self::get_mapped_listing_counts_by_term();
		$result        = array(
			'listing_city' => array(),
			'listing_area' => array(),
		);

		foreach ( array_keys( $result ) as $taxonomy ) {
			if ( function_exists( 'taxonomy_exists' ) && ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}

			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'orderby'    => 'name',
					'order'      => 'ASC',
				)
			);

			if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
				continue;
			}

			foreach ( $terms as $term ) {
				if ( ! is_object( $term ) || ! isset( $term->term_id ) ) {
					continue;
				}
				$tid                  = (int) $term->term_id;
				$result[ $taxonomy ][] = array(
					'term_id'      => $tid,
					'name'         => (string) $term->name,
					'slug'         => (string) ( $term->slug ?? '' ),
					'mapped_count' => (int) ( $mapped_counts[ $taxonomy ][ $tid ] ?? 0 ),
				);
			}
		}

		return $result;
	}
}
