<?php
/**
 * Offers: dated price cuts on licence types, applied automatically (no coupon code).
 *
 * @package WPLM\Services
 */

namespace WPLM\Services;

defined( 'ABSPATH' ) || exit;

use WPLM\Models\Offer;
use WPLM\Models\Package;
use WPLM\Models\Plan;
use WPLM\Repositories\OfferRepository;

/**
 * Picks the offer a licence type sells at now and works out its price. One place does both, so the
 * product page, the cart, the order line and fulfilment never disagree.
 *
 * **The window.** An offer applies from its start (inclusive) to its end (exclusive), both stored in UTC
 * and entered in the site's time zone. Only a switched-on offer applies.
 *
 * **What it discounts.** The licence type's price per billing period (or for life), and the add-ons
 * (package extras) bought with it when the offer includes add-ons. That is the price every renewal
 * bills: the subscription is created at the offer price, so the customer keeps it on every renewal.
 * A lifetime licence pays it once.
 *
 * - **Percent:** each part (the licence type, each add-on) is cut by the percentage and rounded to the
 *   shop's decimals.
 * - **Fixed:** the amount comes off the licence's price per period (licence type plus included add-ons),
 *   spread over the parts in proportion to list price; what rounding leaves over goes on the licence type
 *   (as an agreed amount is spread, {@see \WPLM\Integrations\WooCommerce\AgreedAmount::split()}).
 * - An offer that would make the licence, or any part of it that has a price, free does not apply to
 *   that licence type: it sells at list.
 *
 * **Sign-up fee:** charged in full: neither discounted nor waived. The offer is a cut in the plan's
 * price, which is what renews; a fee is a separate one-off charge. (An agreed amount set on the order
 * screen waives the fee, because the admin's figure is the whole deal; an offer is not.) This keeps an
 * order's subtotal at the list first payment, fee included, as the agreed amount reads it.
 *
 * **Free trial:** nothing is charged during the trial, so the first order only charges the sign-up fee
 * (if any) and shows no discount; the subscription is created at the offer price, so the first payment
 * after the trial and every renewal bill it.
 *
 * **Not covered:** add-on plans (add-ons for a licence the customer already has) and plans whose package
 * is built at purchase sell at their own prices.
 *
 * **Overlaps:** two switched-on offers whose windows overlap may not cover the same licence type
 * ({@see self::overlap()}, refused at save). Should two ever apply, the lower price wins, then the
 * offer that ends first, then the lower id.
 */
class OfferService {

	/** Line meta: the offer's id (also what "used" is counted from). */
	public const META_ID = '_wplm_offer_id';
	/**
	 * Years over which an offer and a coupon are compared for a licence line (filter
	 * `wplm_offer_compare_years`). The customer gets whichever costs them less in total over this time:
	 * the offer (the sign-up fee, then every payment at the offer price) or the coupon (as WooCommerce
	 * applies it, the rest at list price). Owner decision 2026-12-28: three years.
	 */
	public const COMPARE_YEARS = 3;

	/** Line meta: the terms the line was sold at (JSON). */
	public const META_TERMS = '_wplm_offer';
	/** Order meta: the offers its lines were sold at (JSON list of {id, name}). */
	public const ORDER_META = '_wplm_offers';

	/** The line meta keys offers own. */
	public const ITEM_KEYS = array( self::META_ID, self::META_TERMS );
	/** The order meta keys offers own. */
	public const ORDER_KEYS = array( self::ORDER_META );

	/** @var OfferRepository */
	private OfferRepository $repo;

	/** @var PlanService */
	private PlanService $plans;

	/** @var array<int, bool> Per-request: whether a plan takes offers. */
	private array $kinds = array();

	/**
	 * @param OfferRepository $repo  Offers.
	 * @param PlanService     $plans Plans (an offer never covers an add-on or built-at-purchase plan).
	 */
	public function __construct( OfferRepository $repo, PlanService $plans ) {
		$this->repo  = $repo;
		$this->plans = $plans;
	}

	/** The repository. */
	public function repository(): OfferRepository {
		return $this->repo;
	}

	/**
	 * Now, as offers read it (filterable for tests: `wplm_offers_now`).
	 *
	 * @return int Unix time.
	 */
	public static function now(): int {
		return (int) apply_filters( 'wplm_offers_now', time() );
	}

	/**
	 * The offers that apply at a moment.
	 *
	 * @param int|null $now Unix time (default: now).
	 * @return Offer[]
	 */
	public function live( ?int $now = null ): array {
		$now = $now ?? self::now();
		return array_values( array_filter( $this->repo->all(), static fn( Offer $o ): bool => $o->is_live( $now ) ) );
	}

	/**
	 * The offers that apply now or start later (for the admin and the banner).
	 *
	 * @param int|null $now Unix time.
	 * @return Offer[]
	 */
	public function upcoming( ?int $now = null ): array {
		$now = $now ?? self::now();
		return array_values( array_filter( $this->repo->all(), static fn( Offer $o ): bool => $o->active && $o->ends_ts() > $now ) );
	}

	/**
	 * Whether a plan may be sold at an offer: a plan that sells a licence of its own.
	 *
	 * @param int $plan_id Plan id.
	 * @return bool
	 */
	public function plan_takes_offers( int $plan_id ): bool {
		if ( ! isset( $this->kinds[ $plan_id ] ) ) {
			$plan                    = $this->plans->get( $plan_id );
			$this->kinds[ $plan_id ] = null !== $plan && ! $plan->is_addon() && ! $plan->is_dynamic();
		}
		return $this->kinds[ $plan_id ];
	}

	/**
	 * The terms a licence type sells at now, at the best offer that covers it; null at list price.
	 *
	 * @param Package  $pkg    The licence type (at list price).
	 * @param float[]  $extras The add-ons bought with it: each one's list amount, in snapshot order.
	 * @param int|null $now    Unix time (default: now).
	 * @return array|null {@see self::terms()}.
	 */
	public function best_for( Package $pkg, array $extras = array(), ?int $now = null ): ?array {
		if ( $pkg->id <= 0 ) {
			return null;
		}
		$covering = array_filter( $this->live( $now ), static fn( Offer $o ): bool => $o->covers( (int) $pkg->plan_id, (int) $pkg->id ) );
		if ( array() === $covering || ! $this->plan_takes_offers( (int) $pkg->plan_id ) ) {
			return null;
		}
		$best = null;
		foreach ( $covering as $offer ) {
			$terms = self::terms( $offer, $pkg, $extras );
			if ( null === $terms ) {
				continue;
			}
			if ( null === $best || self::better( $terms, $offer, $best ) ) {
				$best = $terms;
			}
		}
		return $best;
	}

	/**
	 * The live offer that covers a licence type, whatever it would cut (the one that ends first, then the
	 * lower id); null when none does. {@see self::best_for()} decides the price.
	 *
	 * @param Package  $pkg The licence type.
	 * @param int|null $now Unix time.
	 * @return Offer|null
	 */
	public function covering( Package $pkg, ?int $now = null ): ?Offer {
		$covering = array_values( array_filter( $this->live( $now ), static fn( Offer $o ): bool => $o->covers( (int) $pkg->plan_id, (int) $pkg->id ) ) );
		if ( array() === $covering || ! $this->plan_takes_offers( (int) $pkg->plan_id ) ) {
			return null;
		}
		usort( $covering, static fn( Offer $a, Offer $b ): int => array( $a->ends_ts(), $a->id ) <=> array( $b->ends_ts(), $b->id ) );
		return $covering[0];
	}

	/**
	 * Whether `$terms` (at `$offer`) beats `$best`: a lower first payment, then a lower renewal, then the
	 * offer that ends first, then the lower id.
	 *
	 * @param array $terms Candidate.
	 * @param Offer $offer Its offer.
	 * @param array $best  Best so far.
	 * @return bool
	 */
	private static function better( array $terms, Offer $offer, array $best ): bool {
		$keys = array(
			array( $terms['offer_first'], $best['offer_first'] ),
			array( $terms['offer_period'], $best['offer_period'] ),
			array( (float) $offer->ends_ts(), (float) strtotime( $best['ends_at'] . ' UTC' ) ),
			array( (float) $offer->id, (float) $best['offer_id'] ),
		);
		foreach ( $keys as list( $a, $b ) ) {
			if ( abs( $a - $b ) > 0.00001 ) {
				return $a < $b;
			}
		}
		return false;
	}

	/**
	 * How many payments a licence type takes within {@see COMPARE_YEARS} of buying it: today's, then one
	 * each period until the time is up. A free trial moves the first paid period to the trial's end
	 * (today's payment is then the sign-up fee alone). Lifetime and one-time types: 1.
	 *
	 * @param Package $pkg The licence type.
	 * @return int Paid periods (today's payment counts as one unless there is a trial).
	 */
	public static function periods_in_compare_window( Package $pkg ): int {
		if ( ! $pkg->is_recurring() ) {
			return 1;
		}
		$years = max( 1, (int) apply_filters( 'wplm_offer_compare_years', self::COMPARE_YEARS ) );
		$unit  = in_array( $pkg->billing_period, array( 'day', 'week', 'month', 'year' ), true ) ? $pkg->billing_period : 'month';
		$step  = max( 1, (int) $pkg->billing_interval );
		$start = new \DateTimeImmutable( '2001-01-01 00:00:00', new \DateTimeZone( 'UTC' ) ); // Any fixed day: no drift by run date.
		$end   = $start->modify( '+' . $years . ' years' );
		$at    = (int) $pkg->trial_days > 0 ? $start->modify( '+' . (int) $pkg->trial_days . ' days' ) : $start;
		$count = 0;
		while ( $at < $end && $count < 10000 ) {
			++$count;
			$at = $at->modify( '+' . $step . ' ' . $unit );
		}
		return max( 1, $count );
	}

	/**
	 * Whether a licence line sells at its offer rather than with a coupon: the offer wins when what the
	 * customer pays over {@see COMPARE_YEARS} at the offer is no more than with the coupon (a tie goes to
	 * the offer). The one rule for the cart and orders placed over the REST API.
	 *
	 * - Offer: today's payment at the offer (the sign-up fee in full), then every later payment at the
	 *   offer price: renewals keep it.
	 * - Coupon: today's payment less what the coupon takes off it, then every later payment less
	 *   `$coupon_each`. WP License Manager bills renewals without coupons, so a WooCommerce coupon is
	 *   once-only and `$coupon_each` is 0; it is there for a coupon that discounts every payment.
	 *
	 * @param array $terms        Offer terms with `periods` ({@see terms()}, {@see periods_in_compare_window()}).
	 * @param float $coupon_first What the coupon takes off today's payment of one unit.
	 * @param float $coupon_each  What it takes off each later payment of one unit.
	 * @return bool
	 */
	public static function offer_beats_coupon( array $terms, float $coupon_first, float $coupon_each = 0.0 ): bool {
		$periods = max( 1, (int) ( $terms['periods'] ?? 1 ) );
		$later   = ! empty( $terms['recurring'] ) ? ( ! empty( $terms['trial'] ) ? $periods : $periods - 1 ) : 0;
		$offer   = (float) $terms['offer_first'] + $later * (float) $terms['offer_period'];
		$coupon  = (float) $terms['list_first'] - $coupon_first + $later * ( (float) $terms['list_period'] - $coupon_each );
		return $offer <= $coupon + 0.00001;
	}

	/**
	 * What a licence type (and the add-ons bought with it) costs at an offer, or null when the offer
	 * gives it nothing (nothing to cut, or it would make a part free).
	 *
	 * - `offer_id`, `name`, `type`, `amount`, `include_extras`, `ends_at` (UTC): the offer;
	 * - `licence_list` / `licence`: the licence type's price per period (or for life), list / offer;
	 * - `extras_list` / `extras`: each add-on's amount, list / offer (unchanged when not included);
	 * - `fee`: the sign-up fee, charged in full (recurring licence types only);
	 * - `trial`: a free trial: only the fee is charged now;
	 * - `list_first` / `offer_first`: what the first payment would be at list / is at the offer;
	 * - `list_period` / `offer_period`: the licence's price per period (licence type and add-ons).
	 *
	 * @param Offer   $offer  The offer.
	 * @param Package $pkg    The licence type at list price.
	 * @param float[] $extras Each add-on's list amount.
	 * @return array|null
	 */
	public static function terms( Offer $offer, Package $pkg, array $extras = array() ): ?array {
		$decimals = self::decimals();
		$licence  = round( max( 0.0, (float) $pkg->price ), $decimals );
		$extras   = array_values( array_map( static fn( $v ): float => round( max( 0.0, (float) $v ), $decimals ), $extras ) );
		$include  = $offer->include_extras;
		$cut      = $include ? $extras : array();

		if ( Offer::TYPE_PERCENT === $offer->discount_type ) {
			if ( $offer->amount <= 0 || $offer->amount >= 100 ) {
				return null;
			}
			$keep          = ( 100 - $offer->amount ) / 100;
			$offer_licence = round( $licence * $keep, $decimals );
			$offer_cut     = array_map( static fn( float $v ): float => round( $v * $keep, $decimals ), $cut );
		} else {
			$weight = $licence + array_sum( $cut );
			$total  = round( $weight - $offer->amount, $decimals );
			if ( $offer->amount <= 0 || $total <= 0 || $weight <= 0 ) {
				return null;
			}
			list( $offer_licence, $offer_cut ) = self::spread( $total, $licence, $cut, $weight, $decimals );
		}

		// A part with a price is never made free (a renewal would bill nothing for it).
		if ( ( $licence > 0 && $offer_licence <= 0 ) ) {
			return null;
		}
		foreach ( $cut as $n => $value ) {
			if ( $value > 0 && $offer_cut[ $n ] <= 0 ) {
				return null;
			}
		}
		$offer_extras = $include ? array_values( $offer_cut ) : $extras;

		$recurring    = $pkg->is_recurring();
		$fee          = $recurring ? round( max( 0.0, (float) $pkg->signup_fee ), $decimals ) : 0.0;
		$trial        = $recurring && (int) $pkg->trial_days > 0;
		$list_period  = round( $licence + array_sum( $extras ), $decimals );
		$offer_period = round( $offer_licence + array_sum( $offer_extras ), $decimals );
		if ( $offer_period >= $list_period ) {
			return null; // Nothing to cut.
		}
		return array(
			'offer_id'       => $offer->id,
			'name'           => $offer->name,
			'type'           => $offer->discount_type,
			'amount'         => $offer->amount,
			'include_extras' => $include,
			'ends_at'        => $offer->ends_at,
			'licence_list'   => $licence,
			'licence'        => $offer_licence,
			'extras_list'    => $extras,
			'extras'         => $offer_extras,
			'fee'            => $fee,
			'trial'          => $trial,
			'list_first'     => round( $fee + ( $trial ? 0.0 : $licence ) + array_sum( $extras ), $decimals ),
			'offer_first'    => round( $fee + ( $trial ? 0.0 : $offer_licence ) + array_sum( $offer_extras ), $decimals ),
			'list_period'    => $list_period,
			'offer_period'   => $offer_period,
		);
	}

	/**
	 * A fixed offer's total spread over the licence type and the included add-ons, in proportion to list
	 * price, rounded; the remainder on the licence type (or, if that would take it below 0, the largest).
	 *
	 * @param float   $total    The offer total.
	 * @param float   $licence  The licence type's list price.
	 * @param float[] $cut      The included add-ons' list amounts.
	 * @param float   $weight   Their sum with the licence type.
	 * @param int     $decimals Shop decimals.
	 * @return array{0: float, 1: float[]}
	 */
	private static function spread( float $total, float $licence, array $cut, float $weight, int $decimals ): array {
		$part  = static fn( float $v ): float => round( $total * $v / $weight, $decimals );
		$lic   = $part( $licence );
		$parts = array_map( $part, $cut );
		$left  = round( $total - $lic - array_sum( $parts ), $decimals );
		if ( 0.0 !== $left ) {
			if ( $lic + $left >= 0 ) {
				$lic = round( $lic + $left, $decimals );
			} else {
				$n           = (int) array_search( max( $parts ), $parts, true );
				$parts[ $n ] = round( $parts[ $n ] + $left, $decimals );
			}
		}
		return array( $lic, $parts );
	}

	/** The shop's price decimals. */
	public static function decimals(): int {
		return max( 0, (int) ( function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2 ) );
	}

	// -------------------------------------------------------------------------
	// Saving (the admin screen)
	// -------------------------------------------------------------------------

	/**
	 * Check and save an offer from the admin form.
	 *
	 * Times are entered in the site's time zone (`Y-m-d\TH:i`, as a datetime-local field posts them) and
	 * stored in UTC. An offer that was used keeps its discount and its targets: only its name, its end
	 * (to end it early or extend it) and whether it is switched on change.
	 *
	 * @param array    $input name, starts_at, ends_at, discount_type, amount, all_plans, plan_ids[],
	 *                        package_ids[], include_extras, active; id to edit.
	 * @param int|null $now   Unix time.
	 * @return Offer|\WP_Error
	 */
	public function save( array $input, ?int $now = null ) {
		$now      = $now ?? self::now();
		$id       = (int) ( $input['id'] ?? 0 );
		$existing = $id > 0 ? $this->repo->find( $id ) : null;
		if ( $id > 0 && null === $existing ) {
			return new \WP_Error( 'wplm_offer_missing', __( 'That offer no longer exists.', 'wp-license-manager' ) );
		}
		$offer = null !== $existing ? clone $existing : new Offer();
		$used  = null !== $existing && $this->used( $existing );

		$offer->name = trim( sanitize_text_field( (string) ( $input['name'] ?? '' ) ) );
		if ( '' === $offer->name ) {
			return new \WP_Error( 'wplm_offer_name', __( 'Give the offer a name (for example "Ramazan Offer"). Customers see it.', 'wp-license-manager' ) );
		}
		$starts = self::to_utc( (string) ( $input['starts_at'] ?? '' ) );
		$ends   = self::to_utc( (string) ( $input['ends_at'] ?? '' ) );
		if ( null === $starts || null === $ends ) {
			return new \WP_Error( 'wplm_offer_dates', __( 'Enter the start and the end as a date and a time.', 'wp-license-manager' ) );
		}
		if ( strtotime( $ends . ' UTC' ) <= strtotime( $starts . ' UTC' ) ) {
			return new \WP_Error( 'wplm_offer_order', __( 'The offer must end after it starts.', 'wp-license-manager' ) );
		}
		$offer->active = ! empty( $input['active'] );

		if ( $used ) {
			// A used offer keeps what it sold at: its start, discount and targets are locked.
			if ( $starts !== $existing->starts_at || self::discount_changed( $existing, $input ) || self::targets_changed( $existing, $input ) ) {
				return new \WP_Error( 'wplm_offer_locked', __( 'Customers have bought at this offer, so its start, discount and licence types cannot change. You can rename it, switch it off, or move its end (to end it early, set the end to now).', 'wp-license-manager' ) );
			}
			$offer->ends_at = $ends;
		} else {
			$offer->starts_at     = $starts;
			$offer->ends_at       = $ends;
			$offer->discount_type = in_array( $input['discount_type'] ?? '', Offer::TYPES, true ) ? (string) $input['discount_type'] : '';
			if ( '' === $offer->discount_type ) {
				return new \WP_Error( 'wplm_offer_type', __( 'Choose a percentage or a fixed amount off.', 'wp-license-manager' ) );
			}
			$amount = self::parse_number( (string) ( $input['amount'] ?? '' ) );
			if ( null === $amount || $amount <= 0 ) {
				return new \WP_Error( 'wplm_offer_amount', __( 'Enter how much the offer takes off: a number above 0.', 'wp-license-manager' ) );
			}
			if ( Offer::TYPE_PERCENT === $offer->discount_type && $amount >= 100 ) {
				return new \WP_Error( 'wplm_offer_percent', __( 'A percentage off must be below 100: an offer never makes a licence free.', 'wp-license-manager' ) );
			}
			$offer->amount         = $amount;
			$offer->all_plans      = ! empty( $input['all_plans'] );
			$offer->plan_ids       = $offer->all_plans ? array() : self::ids( $input['plan_ids'] ?? array() );
			$offer->package_ids    = $offer->all_plans ? array() : self::ids( $input['package_ids'] ?? array() );
			$offer->include_extras = ! empty( $input['include_extras'] );
			if ( ! $offer->all_plans && array() === $offer->plan_ids && array() === $offer->package_ids ) {
				return new \WP_Error( 'wplm_offer_targets', __( 'Choose the plans or licence types the offer covers, or "Every plan".', 'wp-license-manager' ) );
			}
		}

		$clash = $offer->active ? $this->overlap( $offer ) : null;
		if ( null !== $clash ) {
			return new \WP_Error(
				'wplm_offer_overlap',
				sprintf(
					/* translators: 1: other offer's name, 2: its start, 3: its end */
					__( 'This offer overlaps "%1$s" (%2$s to %3$s) on the same licence types. Two offers never run on one licence type at the same time: change the dates or the licence types, or switch one off.', 'wp-license-manager' ),
					$clash->name,
					self::local( $clash->starts_at ),
					self::local( $clash->ends_at )
				)
			);
		}

		if ( null === $existing ) {
			if ( $this->repo->create( $offer ) <= 0 ) {
				return new \WP_Error( 'wplm_offer_db', __( 'The offer could not be saved. Try again.', 'wp-license-manager' ) );
			}
		} elseif ( ! $this->repo->update( $offer ) ) {
			return new \WP_Error( 'wplm_offer_db', __( 'The offer could not be saved. Try again.', 'wp-license-manager' ) );
		}
		unset( $now );
		return $this->repo->find( $offer->id ) ?? $offer;
	}

	/**
	 * End an offer now (it keeps every order that bought at it). An offer not started yet is switched off.
	 *
	 * @param int      $id  Offer id.
	 * @param int|null $now Unix time.
	 * @return true|\WP_Error
	 */
	public function end_now( int $id, ?int $now = null ) {
		$now   = $now ?? self::now();
		$offer = $this->repo->find( $id );
		if ( null === $offer ) {
			return new \WP_Error( 'wplm_offer_missing', __( 'That offer no longer exists.', 'wp-license-manager' ) );
		}
		if ( $offer->ends_ts() <= $now ) {
			return true; // Already over.
		}
		$offer = clone $offer;
		if ( $offer->starts_ts() > $now ) {
			$offer->active = false;
		} else {
			$offer->ends_at = gmdate( 'Y-m-d H:i:s', $now );
		}
		return $this->repo->update( $offer ) ? true : new \WP_Error( 'wplm_offer_db', __( 'The offer could not be saved. Try again.', 'wp-license-manager' ) );
	}

	/**
	 * Delete an offer nobody bought at. A used offer can only be ended.
	 *
	 * @param int $id Offer id.
	 * @return true|\WP_Error
	 */
	public function delete( int $id ) {
		$offer = $this->repo->find( $id );
		if ( null === $offer ) {
			return true;
		}
		if ( $this->used( $offer ) ) {
			return new \WP_Error( 'wplm_offer_used', __( 'Customers have bought at this offer, so it cannot be deleted: their orders and renewals name it. End it instead.', 'wp-license-manager' ) );
		}
		return $this->repo->delete( $id ) ? true : new \WP_Error( 'wplm_offer_db', __( 'The offer could not be deleted. Try again.', 'wp-license-manager' ) );
	}

	/**
	 * Whether any order bought at an offer: its use count, or any order line that names it.
	 *
	 * @param Offer $offer The offer.
	 * @return bool
	 */
	public function used( Offer $offer ): bool {
		return $offer->uses > 0 || $this->repo->lines_using( $offer->id ) > 0;
	}

	/**
	 * The switched-on offer whose window overlaps `$offer`'s and which covers one of the same licence
	 * types; null when there is none.
	 *
	 * @param Offer $offer The offer being saved.
	 * @return Offer|null
	 */
	public function overlap( Offer $offer ): ?Offer {
		$a = self::covered( $offer );
		foreach ( $this->repo->all() as $other ) {
			if ( $other->id === $offer->id || ! $other->active ) {
				continue;
			}
			if ( $other->starts_ts() >= $offer->ends_ts() || $offer->starts_ts() >= $other->ends_ts() ) {
				continue; // The windows do not meet (an end is exclusive, so back to back is fine).
			}
			$b = self::covered( $other );
			if ( $a['all'] || $b['all'] || array_intersect( $a['packages'], $b['packages'] ) ) {
				return $other;
			}
		}
		return null;
	}

	/**
	 * Every licence type an offer covers (a plan's are expanded).
	 *
	 * @param Offer $offer The offer.
	 * @return array{all: bool, packages: int[]}
	 */
	private function covered( Offer $offer ): array {
		if ( $offer->all_plans ) {
			return array(
				'all'      => true,
				'packages' => array(),
			);
		}
		$ids = $offer->package_ids;
		foreach ( $offer->plan_ids as $plan_id ) {
			$plan = $this->plans->get( (int) $plan_id );
			foreach ( null !== $plan ? $plan->packages : array() as $pkg ) {
				$ids[] = (int) $pkg->id;
			}
			$ids[] = -1 * (int) $plan_id; // A plan with no licence types yet still clashes with itself.
		}
		return array(
			'all'      => false,
			'packages' => array_values( array_unique( array_map( 'intval', $ids ) ) ),
		);
	}

	/**
	 * Whether a used offer's discount would change.
	 *
	 * @param Offer $offer The stored offer.
	 * @param array $input The form.
	 * @return bool
	 */
	private static function discount_changed( Offer $offer, array $input ): bool {
		$amount = self::parse_number( (string) ( $input['amount'] ?? '' ) );
		return ( $input['discount_type'] ?? '' ) !== $offer->discount_type || null === $amount || abs( $amount - $offer->amount ) > 0.00001
			|| ! empty( $input['include_extras'] ) !== $offer->include_extras;
	}

	/**
	 * Whether a used offer's targets would change.
	 *
	 * @param Offer $offer The stored offer.
	 * @param array $input The form.
	 * @return bool
	 */
	private static function targets_changed( Offer $offer, array $input ): bool {
		$all = ! empty( $input['all_plans'] );
		if ( $all !== $offer->all_plans ) {
			return true;
		}
		if ( $all ) {
			return false;
		}
		$plans    = self::ids( $input['plan_ids'] ?? array() );
		$packages = self::ids( $input['package_ids'] ?? array() );
		$was      = array( $offer->plan_ids, $offer->package_ids );
		sort( $was[0] );
		sort( $was[1] );
		return $plans !== $was[0] || $packages !== $was[1];
	}

	/**
	 * Ids from a form list, sorted.
	 *
	 * @param mixed $raw The posted list.
	 * @return int[]
	 */
	private static function ids( $raw ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $raw ) ) ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * A plain decimal number (no thousands separators), or null.
	 *
	 * @param string $raw Text.
	 * @return float|null
	 */
	public static function parse_number( string $raw ): ?float {
		$raw = trim( $raw );
		return 1 === preg_match( '/^\d+(\.\d+)?$/', $raw ) ? (float) $raw : null;
	}

	/**
	 * A site-time-zone `Y-m-d\TH:i[:s]` (or `Y-m-d H:i[:s]`) as UTC `Y-m-d H:i:s`; null when unreadable.
	 *
	 * @param string $local Local date and time.
	 * @return string|null
	 */
	public static function to_utc( string $local ): ?string {
		$local = str_replace( 'T', ' ', trim( $local ) );
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $local ) ) {
			return null;
		}
		$format = 16 === strlen( $local ) ? 'Y-m-d H:i' : 'Y-m-d H:i:s';
		$date   = \DateTimeImmutable::createFromFormat( '!' . $format, $local, wp_timezone() );
		if ( false === $date || $date->format( $format ) !== $local ) {
			return null;
		}
		return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * A UTC `Y-m-d H:i:s` in the site's time zone, as the admin reads it ("28 Feb 2026, 6:00 pm").
	 *
	 * @param string $utc UTC time.
	 * @return string
	 */
	public static function local( string $utc ): string {
		$ts = strtotime( $utc . ' UTC' );
		return false === $ts ? $utc : wp_date( get_option( 'date_format', 'j M Y' ) . ', ' . get_option( 'time_format', 'g:i a' ), $ts );
	}

	/**
	 * A UTC `Y-m-d H:i:s` as a datetime-local value in the site's time zone.
	 *
	 * @param string $utc UTC time.
	 * @return string
	 */
	public static function local_input( string $utc ): string {
		$ts = strtotime( $utc . ' UTC' );
		return false === $ts ? '' : wp_date( 'Y-m-d\TH:i', $ts );
	}
}
