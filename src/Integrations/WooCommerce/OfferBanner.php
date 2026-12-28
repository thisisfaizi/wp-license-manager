<?php
/**
 * The offer banner: the offer's name, what it takes off and a countdown to its end.
 *
 * @package WPLM\Integrations\WooCommerce
 */

namespace WPLM\Integrations\WooCommerce;

defined( 'ABSPATH' ) || exit;

use WPLM\Models\Offer;
use WPLM\Services\OfferService;

/**
 * Shown automatically at the top of the summary of a product whose plan an offer covers, and anywhere
 * with `[wplm_offer_banner]` (`plan="ID"` or `package="ID"` narrows it to the offer on those; with none,
 * the live offer that ends first). Nothing is printed when no offer applies.
 *
 * It is safe behind a page cache: the HTML is the same for every visitor, the countdown runs in the
 * browser from the end time the server printed (`data-wplm-offer-ends`, Unix seconds), and the browser
 * hides the banner once that time passes. Prices are never taken from the page: the cart prices every
 * line again on the server, so a page cached during an offer cannot sell at it after it ends.
 *
 * Accessible: an `<aside>` named after the offer, a static "Ends <date>" for screen readers (the ticking
 * countdown is `aria-hidden`, never a live region), and with `prefers-reduced-motion` the countdown moves
 * once a minute, without seconds.
 *
 * Extensible: `wplm_offer_banner_args` (headline, text, class, cta_url, cta_label) and
 * `wplm_offer_banner_html` let a product add-on reword or restyle it.
 */
class OfferBanner {

	public const SHORTCODE = 'wplm_offer_banner';
	public const HANDLE    = 'wplm-offer-banner';

	/** @var OfferService */
	private OfferService $offers;

	/**
	 * @param OfferService $offers Offers.
	 */
	public function __construct( OfferService $offers ) {
		$this->offers = $offers;
	}

	/** Register the shortcode and the product-page banner. */
	public function register(): void {
		add_shortcode( self::SHORTCODE, array( $this, 'shortcode' ) );
		add_action( 'woocommerce_single_product_summary', array( $this, 'product_banner' ), 6 );
	}

	/**
	 * `[wplm_offer_banner plan="" package=""]`.
	 *
	 * @param mixed $atts Attributes.
	 * @return string
	 */
	public function shortcode( $atts ): string {
		$atts    = shortcode_atts(
			array(
				'plan'    => 0,
				'package' => 0,
			),
			is_array( $atts ) ? $atts : array(),
			self::SHORTCODE
		);
		$plan    = absint( $atts['plan'] );
		$package = absint( $atts['package'] );
		$offer   = $this->pick(
			static function ( Offer $o ) use ( $plan, $package ): bool {
				if ( $package > 0 ) {
					return $o->all_plans || in_array( $package, $o->package_ids, true ) || ( $plan > 0 && in_array( $plan, $o->plan_ids, true ) );
				}
				return $plan <= 0 || $o->all_plans || in_array( $plan, $o->plan_ids, true );
			}
		);
		return null === $offer ? '' : $this->render( $offer, 'shortcode', array( 'plan_id' => $plan ) );
	}

	/**
	 * `woocommerce_single_product_summary` (6): the banner on a product whose plan an offer covers.
	 *
	 * @return void
	 */
	public function product_banner(): void {
		global $product;
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		$plan_id = (int) $product->get_meta( '_wplm_plan_id' );
		if ( $plan_id <= 0 && $product->get_parent_id() > 0 ) {
			$parent  = wc_get_product( $product->get_parent_id() );
			$plan_id = $parent instanceof \WC_Product ? (int) $parent->get_meta( '_wplm_plan_id' ) : 0;
		}
		if ( $plan_id <= 0 || ! $this->offers->plan_takes_offers( $plan_id ) ) {
			return;
		}
		$plan     = \WPLM\Plugin::get_instance()->container()->make( \WPLM\Services\PlanService::class )->get( $plan_id, true );
		$packages = null !== $plan ? array_map( static fn( $p ): int => (int) $p->id, $plan->packages ) : array();
		$offer    = $this->pick( static fn( Offer $o ): bool => $o->all_plans || in_array( $plan_id, $o->plan_ids, true ) || array() !== array_intersect( $packages, $o->package_ids ) );
		if ( null !== $offer ) {
			$extra = array(
				'plan_id'    => $plan_id,
				'product_id' => $product->get_id(),
			);
			echo $this->render( $offer, 'product', $extra ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in render().
		}
	}

	/**
	 * The live offer a test accepts that ends first (then the lower id).
	 *
	 * @param callable $accept Offer => bool.
	 * @return Offer|null
	 */
	private function pick( callable $accept ): ?Offer {
		$live = array_values( array_filter( $this->offers->live(), $accept ) );
		if ( array() === $live ) {
			return null;
		}
		usort( $live, static fn( Offer $a, Offer $b ): int => array( $a->ends_ts(), $a->id ) <=> array( $b->ends_ts(), $b->id ) );
		return $live[0];
	}

	/**
	 * The banner's HTML.
	 *
	 * @param Offer  $offer   The offer.
	 * @param string $context `product` or `shortcode`.
	 * @param array  $extra   plan_id, product_id.
	 * @return string
	 */
	public function render( Offer $offer, string $context, array $extra = array() ): string {
		self::enqueue();
		$off = Offer::TYPE_PERCENT === $offer->discount_type
			/* translators: %s: percentage, e.g. 30% */
			? sprintf( __( '%s off', 'wp-license-manager' ), $offer->discount_label() )
			/* translators: %s: amount */
			: sprintf( __( '%s off', 'wp-license-manager' ), $offer->discount_label() );
		$args = (array) apply_filters(
			'wplm_offer_banner_args',
			array(
				'headline'  => $offer->name,
				'text'      => $offer->include_extras
					/* translators: %s: "30% off" */
					? sprintf( __( '%s licences and add-ons. Renewals keep the offer price.', 'wp-license-manager' ), $off )
					/* translators: %s: "30% off" */
					: sprintf( __( '%s licences. Renewals keep the offer price.', 'wp-license-manager' ), $off ),
				'class'     => '',
				'cta_url'   => '',
				'cta_label' => '',
			),
			$offer,
			$context,
			$extra
		);
		$ends = $offer->ends_ts();
		$id   = 'wplm-offer-' . $offer->id . '-' . wp_unique_id();
		$cta  = '' !== (string) ( $args['cta_url'] ?? '' ) && '' !== (string) ( $args['cta_label'] ?? '' )
			? sprintf( '<a class="wplm-offer-banner__cta" href="%1$s">%2$s</a>', esc_url( (string) $args['cta_url'] ), esc_html( (string) $args['cta_label'] ) )
			: '';
		$html = sprintf(
			'<aside class="wplm-offer-banner %1$s" aria-labelledby="%2$s-title" data-wplm-offer-ends="%3$d" data-wplm-offer="%4$d">'
			. '<div class="wplm-offer-banner__body">'
			. '<p class="wplm-offer-banner__title" id="%2$s-title">%5$s</p>'
			. '<p class="wplm-offer-banner__text">%6$s</p>'
			. '</div>'
			. '<p class="wplm-offer-banner__time">'
			. '<span class="wplm-offer-banner__ends">%7$s</span>'
			. '<span class="wplm-offer-banner__countdown" aria-hidden="true" data-wplm-countdown data-d="%9$s" data-h="%10$s" data-m="%11$s" data-s="%12$s">%8$s</span>'
			. '</p>%13$s</aside>',
			esc_attr( trim( 'wplm-offer-banner--' . sanitize_html_class( $context ) . ' ' . (string) ( $args['class'] ?? '' ) ) ),
			esc_attr( $id ),
			$ends,
			$offer->id,
			esc_html( (string) ( $args['headline'] ?? $offer->name ) ),
			esc_html( (string) ( $args['text'] ?? '' ) ),
			/* translators: %s: end date and time in the site's time zone */
			esc_html( sprintf( __( 'Ends %s', 'wp-license-manager' ), OfferService::local( $offer->ends_at ) ) ),
			esc_html( self::remaining( $ends - OfferService::now() ) ),
			/* translators: abbreviation for days in the countdown (3d) */
			esc_attr_x( 'd', 'countdown days', 'wp-license-manager' ),
			/* translators: abbreviation for hours in the countdown (4h) */
			esc_attr_x( 'h', 'countdown hours', 'wp-license-manager' ),
			/* translators: abbreviation for minutes in the countdown (12m) */
			esc_attr_x( 'm', 'countdown minutes', 'wp-license-manager' ),
			/* translators: abbreviation for seconds in the countdown (9s) */
			esc_attr_x( 's', 'countdown seconds', 'wp-license-manager' ),
			$cta
		);
		return (string) apply_filters( 'wplm_offer_banner_html', $html, $offer, $context, $args );
	}

	/**
	 * Time left as the countdown first shows it ("3d 4h 12m"), before the script takes over.
	 *
	 * @param int $seconds Seconds left.
	 * @return string
	 */
	public static function remaining( int $seconds ): string {
		$seconds = max( 0, $seconds );
		$d       = intdiv( $seconds, 86400 );
		$h       = intdiv( $seconds % 86400, 3600 );
		$m       = intdiv( $seconds % 3600, 60 );
		return ( $d > 0 ? $d . _x( 'd', 'countdown days', 'wp-license-manager' ) . ' ' : '' )
			. $h . _x( 'h', 'countdown hours', 'wp-license-manager' ) . ' '
			. $m . _x( 'm', 'countdown minutes', 'wp-license-manager' );
	}

	/** Enqueue the banner's style and countdown (once). */
	public static function enqueue(): void {
		if ( ! function_exists( 'wp_enqueue_script' ) || ! defined( 'WPLM_PLUGIN_URL' ) ) {
			return;
		}
		$version = defined( 'WPLM_VERSION' ) ? WPLM_VERSION : '1';
		wp_enqueue_style( self::HANDLE, WPLM_PLUGIN_URL . 'assets/css/offer-banner.css', array(), $version );
		wp_enqueue_script( self::HANDLE, WPLM_PLUGIN_URL . 'assets/js/offer-banner.js', array(), $version, true );
	}
}
