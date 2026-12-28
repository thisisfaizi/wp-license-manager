<?php
/**
 * Offer model — a dated price cut on plans and licence types (a seasonal offer).
 *
 * @package WPLM\Models
 */

namespace WPLM\Models;

defined( 'ABSPATH' ) || exit;

/**
 * A row in wplm_offers. Between its start and its end (UTC; entered in the site's time zone) the
 * licence types it targets sell below list price, with no coupon code. Whoever buys during it keeps
 * the offer price on every renewal of that subscription ({@see \WPLM\Services\OfferService}).
 */
class Offer {

	/** A percentage off. */
	public const TYPE_PERCENT = 'percent';
	/** A fixed amount off each licence's price per billing period. */
	public const TYPE_FIXED = 'fixed';

	/** Every discount type. */
	public const TYPES = array( self::TYPE_PERCENT, self::TYPE_FIXED );

	public int $id      = 0;
	public string $name = '';
	/** First second of the offer, UTC `Y-m-d H:i:s` (inclusive). */
	public string $starts_at = '';
	/** End of the offer, UTC `Y-m-d H:i:s` (exclusive: at this second it is over). */
	public string $ends_at       = '';
	public string $discount_type = self::TYPE_PERCENT;
	/** Percent (0 < p < 100) or amount in the shop's currency (> 0). */
	public float $amount = 0.0;
	/** Every plan's licence types (add-on and built-at-purchase plans excepted). */
	public bool $all_plans = false;
	/** @var int[] Plans whose licence types it covers. */
	public array $plan_ids = array();
	/** @var int[] Single licence types it covers. */
	public array $package_ids = array();
	/** Whether add-ons (package extras) bought with the licence are discounted too. */
	public bool $include_extras = true;
	/** Switched off by hand: an inactive offer never applies. */
	public bool $active = true;
	/** Orders that bought at it. An offer that was used is never deleted, only ended. */
	public int $uses          = 0;
	public string $created_at = '';
	public string $updated_at = '';

	/**
	 * Hydrate from a database row.
	 *
	 * @param array $row Row.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		$o                 = new self();
		$o->id             = (int) ( $row['id'] ?? 0 );
		$o->name           = (string) ( $row['name'] ?? '' );
		$o->starts_at      = (string) ( $row['starts_at'] ?? '' );
		$o->ends_at        = (string) ( $row['ends_at'] ?? '' );
		$o->discount_type  = in_array( $row['discount_type'] ?? '', self::TYPES, true ) ? (string) $row['discount_type'] : self::TYPE_PERCENT;
		$o->amount         = (float) ( $row['amount'] ?? 0 );
		$targets           = json_decode( (string) ( $row['targets'] ?? '' ), true );
		$targets           = is_array( $targets ) ? $targets : array();
		$o->all_plans      = ! empty( $targets['all'] );
		$o->plan_ids       = array_values( array_unique( array_map( 'intval', (array) ( $targets['plans'] ?? array() ) ) ) );
		$o->package_ids    = array_values( array_unique( array_map( 'intval', (array) ( $targets['packages'] ?? array() ) ) ) );
		$o->include_extras = ! empty( $row['include_extras'] );
		$o->active         = ! empty( $row['active'] );
		$o->uses           = (int) ( $row['uses'] ?? 0 );
		$o->created_at     = (string) ( $row['created_at'] ?? '' );
		$o->updated_at     = (string) ( $row['updated_at'] ?? '' );
		return $o;
	}

	/** The targets as stored. */
	public function targets_json(): string {
		return (string) wp_json_encode(
			array(
				'all'      => $this->all_plans,
				'plans'    => array_values( array_map( 'intval', $this->plan_ids ) ),
				'packages' => array_values( array_map( 'intval', $this->package_ids ) ),
			)
		);
	}

	/** Unix time of the first second. */
	public function starts_ts(): int {
		return (int) strtotime( $this->starts_at . ' UTC' );
	}

	/** Unix time of the end (the first second it no longer applies). */
	public function ends_ts(): int {
		return (int) strtotime( $this->ends_at . ' UTC' );
	}

	/**
	 * Whether the offer applies at a moment: switched on, started (start inclusive) and not over (end
	 * exclusive).
	 *
	 * @param int $now Unix time.
	 * @return bool
	 */
	public function is_live( int $now ): bool {
		return $this->active && $now >= $this->starts_ts() && $now < $this->ends_ts();
	}

	/**
	 * Whether the offer covers a licence type (by itself or through its plan).
	 *
	 * @param int $plan_id    The licence type's plan.
	 * @param int $package_id The licence type.
	 * @return bool
	 */
	public function covers( int $plan_id, int $package_id ): bool {
		return $this->all_plans || in_array( $plan_id, $this->plan_ids, true ) || in_array( $package_id, $this->package_ids, true );
	}

	/** A short description of the discount: "30%" or the amount as the shop shows it. */
	public function discount_label(): string {
		if ( self::TYPE_PERCENT === $this->discount_type ) {
			return rtrim( rtrim( number_format( $this->amount, 2, '.', '' ), '0' ), '.' ) . '%';
		}
		return function_exists( 'wc_price' ) ? trim( html_entity_decode( wp_strip_all_tags( wc_price( $this->amount ) ), ENT_QUOTES, 'UTF-8' ) ) : (string) $this->amount;
	}
}
