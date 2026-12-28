<?php
/**
 * Public, read-only REST routes for dated offers: what is on offer now, and the exact price of a choice.
 *
 * @package WPLM\Rest\Controllers
 */

namespace WPLM\Rest\Controllers;

defined( 'ABSPATH' ) || exit;

use WPLM\Models\Offer;
use WPLM\Models\Package;
use WPLM\Services\OfferService;
use WPLM\Services\PackageExtrasService;
use WPLM\Services\PlanService;

/**
 * `GET /wplm/v1/offers` and `GET /wplm/v1/offers/quote`, for a storefront that is not this site (a
 * marketing site's pricing page, or a server that places orders here over the REST API).
 *
 * Public: they say only what the product pages already show (offer names, dates, list and offer
 * prices of active licence types). Nothing is written. Prices come from the same code the cart uses
 * ({@see OfferService::best_for()}), so a page that shows them shows what checkout charges.
 *
 * Cache-safe: responses carry `Cache-Control: public, max-age` no longer than the time to the next
 * start or end of an offer (at most 5 minutes), and the end as a Unix time, so a page can count down
 * and hide its banner by itself. Browsers on other sites can read them: WordPress answers REST
 * requests with its usual CORS headers (the request's origin, `Vary: Origin`).
 */
class OffersController extends BaseController {

	const NAMESPACE = 'wplm/v1';

	/** Longest a response may be cached, in seconds. */
	const MAX_AGE = 300;

	/** Register the routes. */
	public function register(): void {
		register_rest_route(
			self::NAMESPACE,
			'/offers',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_offers' ),
				'permission_callback' => array( $this, 'public_route' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/offers/quote',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_quote' ),
				'permission_callback' => array( $this, 'public_route' ),
				'args'                => array(
					'package_id' => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'cycle'      => array(
						'required' => false,
						'enum'     => array( 'month', 'year' ),
					),
				),
			)
		);
	}

	private function offers(): OfferService {
		return $this->container->make( OfferService::class );
	}

	private function plans(): PlanService {
		return $this->container->make( PlanService::class );
	}

	/**
	 * Every live offer, with each active licence type it sells at and its prices.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function get_offers( \WP_REST_Request $req ): \WP_REST_Response {
		unset( $req );
		$now    = OfferService::now();
		$live   = $this->offers()->live( $now );
		$byid   = array();
		$result = array();
		foreach ( $live as $offer ) {
			$byid[ $offer->id ] = $this->offer_json( $offer ) + array( 'packages' => array() );
		}
		if ( array() !== $byid ) {
			foreach ( $this->plans()->get_all( true ) as $plan ) {
				if ( ! $this->offers()->plan_takes_offers( (int) $plan->id ) ) {
					continue;
				}
				foreach ( $plan->packages as $pkg ) {
					$terms = $this->offers()->best_for( $pkg, array(), $now );
					if ( null === $terms || ! isset( $byid[ (int) $terms['offer_id'] ] ) ) {
						continue;
					}
					$byid[ (int) $terms['offer_id'] ]['packages'][] = array(
						'package_id'   => (int) $pkg->id,
						'package_name' => (string) $pkg->name,
						'plan_id'      => (int) $plan->id,
						'plan_name'    => (string) $plan->name,
						'plan_profile' => (string) $plan->profile,
						'billing'      => self::billing( $pkg ),
						'signup_fee'   => (float) $terms['fee'],
						'trial'        => (bool) $terms['trial'],
						'list_first'   => (float) $terms['list_first'],
						'offer_first'  => (float) $terms['offer_first'],
						'list_period'  => (float) $terms['list_period'],
						'offer_period' => (float) $terms['offer_period'],
					);
				}
			}
			$result = array_values( $byid );
		}
		return $this->respond(
			array(
				'now'      => $now,
				'currency' => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
				'decimals' => OfferService::decimals(),
				'offers'   => $result,
			),
			$this->max_age( $now )
		);
	}

	/**
	 * The exact first payment and price per period of a licence type with chosen add-ons, now: at list
	 * price and at the offer that applies (or null), as the cart prices it.
	 *
	 * @param \WP_REST_Request $req package_id, extras (id => quantity), cycle.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_quote( \WP_REST_Request $req ) {
		$now  = OfferService::now();
		$pkg  = $this->container->make( \WPLM\Repositories\PackageRepository::class )->find_by_id( (int) $req['package_id'] );
		$plan = null !== $pkg ? $this->plans()->get( (int) $pkg->plan_id, true ) : null;
		if ( null === $pkg || null === $plan || 1 !== (int) $pkg->status || 1 !== (int) $plan->status || $plan->is_addon() || $plan->is_dynamic() ) {
			return new \WP_Error( 'wplm_quote_package', __( 'That licence type cannot be bought.', 'wp-license-manager' ), array( 'status' => 404 ) );
		}
		$choice  = PackageExtrasService::parse_choice( $req['extras'] ?? array() );
		$amounts = array();
		$cycle   = null;
		if ( array() !== $choice ) {
			$extras = $this->container->make( PackageExtrasService::class );
			$ctx    = $extras->context_for_package( $plan, $pkg );
			if ( null === $ctx ) {
				return new \WP_Error( 'wplm_quote_extras', __( 'Add-ons cannot be added to this licence type.', 'wp-license-manager' ), array( 'status' => 400 ) );
			}
			$chosen = $extras->choose( $ctx, $choice, isset( $req['cycle'] ) ? (string) $req['cycle'] : null );
			if ( is_wp_error( $chosen ) ) {
				$chosen->add_data( array( 'status' => 400 ) );
				return $chosen;
			}
			$amounts = array_map( static fn( array $i ): float => (float) $i['amount'], $chosen['items'] );
			$cycle   = $chosen['cycle'];
		}
		$terms    = $this->offers()->best_for( $pkg, $amounts, $now );
		$decimals = OfferService::decimals();
		$fee      = $pkg->is_recurring() ? round( max( 0.0, (float) $pkg->signup_fee ), $decimals ) : 0.0;
		$trial    = $pkg->is_recurring() && (int) $pkg->trial_days > 0;
		$licence  = round( max( 0.0, (float) $pkg->price ), $decimals );
		$period   = round( $licence + array_sum( $amounts ), $decimals );
		$first    = round( $fee + ( $trial ? 0.0 : $licence ) + array_sum( $amounts ), $decimals );
		$offer    = null !== $terms ? $this->offers()->repository()->find( (int) $terms['offer_id'] ) : null;
		return $this->respond(
			array(
				'now'         => $now,
				'package_id'  => (int) $pkg->id,
				'billing'     => self::billing( $pkg ),
				'cycle'       => $cycle,
				'signup_fee'  => $fee,
				'trial'       => $trial,
				'list_first'  => $first,
				'list_period' => $period,
				'first'       => null !== $terms ? (float) $terms['offer_first'] : $first,
				'period'      => null !== $terms ? (float) $terms['offer_period'] : $period,
				'extras'      => null !== $terms ? $terms['extras'] : $amounts,
				'extras_list' => $amounts,
				'offer'       => null !== $offer ? $this->offer_json( $offer ) : null,
			),
			$this->max_age( $now )
		);
	}

	/**
	 * An offer as the routes show it.
	 *
	 * @param Offer $offer The offer.
	 * @return array
	 */
	private function offer_json( Offer $offer ): array {
		return array(
			'id'             => $offer->id,
			'name'           => $offer->name,
			'type'           => $offer->discount_type,
			'amount'         => $offer->amount,
			'label'          => $offer->discount_label(),
			'include_extras' => $offer->include_extras,
			'starts_at'      => $offer->starts_ts(),
			'ends_at'        => $offer->ends_ts(),
			'ends_at_iso'    => gmdate( 'c', $offer->ends_ts() ),
		);
	}

	/**
	 * `lifetime`, `month`, `year` (or another recurring period).
	 *
	 * @param Package $pkg The licence type.
	 * @return string
	 */
	private static function billing( Package $pkg ): string {
		return $pkg->is_recurring() ? (string) $pkg->billing_period : 'lifetime';
	}

	/**
	 * Seconds until the next offer starts or ends, capped at {@see MAX_AGE}.
	 *
	 * @param int $now Unix time.
	 * @return int
	 */
	private function max_age( int $now ): int {
		$next = $now + self::MAX_AGE;
		foreach ( $this->offers()->live( $now ) as $offer ) {
			$next = min( $next, $offer->ends_ts() );
		}
		foreach ( $this->offers()->upcoming( $now ) as $offer ) {
			if ( $offer->starts_ts() > $now ) {
				$next = min( $next, $offer->starts_ts() );
			}
		}
		return max( 0, $next - $now );
	}

	/**
	 * A response with cache headers.
	 *
	 * @param array $data    Body.
	 * @param int   $max_age Seconds.
	 * @return \WP_REST_Response
	 */
	private function respond( array $data, int $max_age ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, 200 );
		$response->header( 'Cache-Control', $max_age > 0 ? 'public, max-age=' . $max_age : 'no-store' );
		return $response;
	}
}
