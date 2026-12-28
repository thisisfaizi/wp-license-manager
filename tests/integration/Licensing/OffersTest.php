<?php
/**
 * Offers: dated price cuts applied automatically, kept on every renewal.
 *
 * @package WPLM\Tests
 */

namespace WPLM\Tests\Integration\Licensing;

use WPLM\Integrations\WooCommerce\AgreedAmount;
use WPLM\Integrations\WooCommerce\OfferBanner;
use WPLM\Integrations\WooCommerce\OfferCheckout;
use WPLM\Integrations\WooCommerce\SelfServiceRenewal;
use WPLM\Models\Offer;
use WPLM\Models\Package;
use WPLM\Repositories\OfferRepository;
use WPLM\Services\OfferService;
use WPLM\Services\Subscriptions\RenewalProcessor;
use WPLM\Services\Subscriptions\SubscriptionService;
use WPLM\Tests\TestCase;

/**
 * Time is set through `wplm_offers_now`; carts and orders go through WooCommerce's own cart and its
 * classic checkout (`WC_Checkout::create_order()`), then on-hold → Completed as a bank transfer does.
 */
class OffersTest extends TestCase {

	/** 2027-01-15 08:00:00 UTC. */
	private const T = 1800000000;

	private int $now = self::T;

	/** @var array{plan_id:int, packages:Package[]} */
	private array $plan;

	private \WC_Product_Simple $product;

	private int $admin;

	public function set_up(): void {
		parent::set_up();
		update_option( 'woocommerce_currency', 'PKR' );
		update_option( 'woocommerce_price_num_decimals', '0' );
		update_option( 'woocommerce_calc_taxes', 'no' );
		update_option( 'timezone_string', 'UTC' );
		$lines         = array(
			array(
				'kind' => 'module',
				'code' => 'base',
			),
		);
		$this->plan    = $this->create_plan(
			array(
				array(
					'name'         => 'Lifetime',
					'billing_type' => 'lifetime',
					'price'        => 50000,
					'entitlements' => $lines,
				),
				array(
					'name'             => 'Yearly',
					'billing_type'     => 'recurring',
					'billing_period'   => 'year',
					'billing_interval' => 1,
					'price'            => 50000,
					'entitlements'     => $lines,
				),
				array(
					'name'             => 'Monthly',
					'billing_type'     => 'recurring',
					'billing_period'   => 'month',
					'billing_interval' => 1,
					'price'            => 50000,
					'entitlements'     => $lines,
				),
				array(
					'name'             => 'Yearly with fee',
					'billing_type'     => 'recurring',
					'billing_period'   => 'year',
					'billing_interval' => 1,
					'price'            => 5000,
					'signup_fee'       => 2000,
					'entitlements'     => $lines,
				),
				array(
					'name'             => 'Monthly with trial',
					'billing_type'     => 'recurring',
					'billing_period'   => 'month',
					'billing_interval' => 1,
					'price'            => 5000,
					'trial_days'       => 14,
					'entitlements'     => $lines,
				),
				array(
					'name'             => 'Monthly trial with fee',
					'billing_type'     => 'recurring',
					'billing_period'   => 'month',
					'billing_interval' => 1,
					'price'            => 5000,
					'signup_fee'       => 1000,
					'trial_days'       => 14,
					'entitlements'     => $lines,
				),
			),
			array(
				'name'    => 'Acme Office',
				'profile' => 'acme-office',
			)
		);
		$this->product = $this->create_plan_product( $this->plan['plan_id'] );
		$this->admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->make( OfferRepository::class )->flush();
		add_filter( 'wplm_offers_now', fn() => $this->now );
		wc_load_cart();
		WC()->cart->empty_cart();
		WC()->cart->remove_coupons();
		wc_clear_notices();
	}

	public function tear_down(): void {
		$_POST = array();
		remove_all_filters( 'wplm_offers_now' );
		remove_all_filters( 'wplm_package_extras' );
		if ( function_exists( 'WC' ) && null !== WC()->cart ) {
			WC()->cart->empty_cart();
			WC()->cart->remove_coupons();
		}
		wc_clear_notices();
		$this->make( OfferRepository::class )->flush();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	// ---------------------------------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------------------------------

	private function package( string $name ): Package {
		foreach ( $this->plan['packages'] as $package ) {
			if ( $name === $package->name ) {
				return $package;
			}
		}
		$this->fail( "No package {$name}." );
	}

	private function service(): OfferService {
		return $this->make( OfferService::class );
	}

	/** A local (site time zone) date-time for the admin form, with seconds. */
	private function local( int $ts ): string {
		return wp_date( 'Y-m-d H:i:s', $ts );
	}

	/**
	 * Save an offer through the admin save (checks and all).
	 *
	 * @param array $input Overrides.
	 * @return Offer
	 */
	private function offer( array $input = array() ): Offer {
		$offer = $this->service()->save(
			$input + array(
				'name'           => 'Ramazan Offer',
				'starts_at'      => $this->local( self::T - DAY_IN_SECONDS ),
				'ends_at'        => $this->local( self::T + DAY_IN_SECONDS ),
				'discount_type'  => 'percent',
				'amount'         => '30',
				'plan_ids'       => array( $this->plan['plan_id'] ),
				'include_extras' => '1',
				'active'         => '1',
			)
		);
		$this->assertInstanceOf( Offer::class, $offer, is_wp_error( $offer ) ? $offer->get_error_message() : '' );
		return $offer;
	}

	private function money( float $amount ): string {
		return AgreedAmount::money( $amount, 'PKR' );
	}

	/** Add a licence type to the cart as the product page posts it, and total the cart. */
	private function cart( string $package, int $customer = 0, array $more = array() ): string {
		$customer = $customer ?: $this->create_customer();
		wp_set_current_user( $customer );
		$_POST = array( 'wplm_package_id' => (string) $this->package( $package )->id ) + $more;
		$this->assertTrue( apply_filters( 'woocommerce_add_to_cart_validation', true, $this->product->get_id(), 1 ) );
		$key = WC()->cart->add_to_cart( $this->product->get_id(), 1 );
		$this->assertNotFalse( $key );
		$_POST = array();
		WC()->cart->calculate_totals();
		return (string) $key;
	}

	/**
	 * Place the order through WooCommerce's classic checkout, as a bank transfer: on-hold.
	 *
	 * @return \WC_Order|\WP_Error
	 */
	private function checkout() {
		WC()->cart->calculate_totals();
		$user     = wp_get_current_user();
		$order_id = WC()->checkout()->create_order(
			array(
				'payment_method'     => 'bacs',
				'billing_email'      => $user->user_email ?: 'buyer@example.org',
				'billing_first_name' => 'Test',
				'billing_last_name'  => 'Buyer',
				'billing_country'    => 'PK',
			)
		);
		if ( is_wp_error( $order_id ) ) {
			return $order_id;
		}
		$order = wc_get_order( $order_id );
		$order->set_customer_id( get_current_user_id() );
		$order->save();
		$order->update_status( 'on-hold' );
		WC()->cart->empty_cart();
		return wc_get_order( $order_id );
	}

	private function placed( string $package ): \WC_Order {
		$this->cart( $package );
		$order = $this->checkout();
		$this->assertInstanceOf( \WC_Order::class, $order, is_wp_error( $order ) ? $order->get_error_message() : '' );
		return $order;
	}

	private function complete( \WC_Order $order ): \WC_Order {
		wp_set_current_user( $this->admin );
		$order = wc_get_order( $order->get_id() );
		$order->update_status( 'completed' );
		return wc_get_order( $order->get_id() );
	}

	private function line( \WC_Order $order ): \WC_Order_Item_Product {
		$items = array_values( wc_get_order( $order->get_id() )->get_items() );
		return $items[0];
	}

	private function notes( \WC_Order $order ): string {
		return implode( "\n", wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ) );
	}

	private function subscription( \WC_Order $order ): \WPLM\Models\Subscription {
		$sub_id = (int) $this->line( $order )->get_meta( '_wplm_subscription_id' );
		$this->assertGreaterThan( 0, $sub_id, 'A subscription was opened.' );
		return $this->make( SubscriptionService::class )->get( $sub_id );
	}

	private function subscription_items( int $sub_id ): array {
		return $this->make( \WPLM\Repositories\SubscriptionRepository::class )->get_items( $sub_id );
	}

	private function renewal_total( \WPLM\Models\Subscription $sub ): float {
		return (float) $this->make( SelfServiceRenewal::class )->create_renewal_order_object( $sub->id )->get_total();
	}

	private function coupon( string $code, string $type, float $amount ): void {
		$coupon = new \WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( $type );
		$coupon->set_amount( $amount );
		$coupon->save();
	}

	private function errors_shown(): string {
		return implode( ' ', wp_list_pluck( wc_get_notices( 'error' ), 'notice' ) );
	}

	// ---------------------------------------------------------------------------------------------
	// The window and the price
	// ---------------------------------------------------------------------------------------------

	public function test_the_offer_applies_from_its_first_second_to_the_second_before_its_end(): void {
		$offer = $this->offer();
		$pkg   = $this->package( 'Yearly' );
		$start = self::T - DAY_IN_SECONDS;
		$end   = self::T + DAY_IN_SECONDS;
		$this->assertSame( $start, $offer->starts_ts() );
		$this->assertSame( $end, $offer->ends_ts() );

		$this->assertNull( $this->service()->best_for( $pkg, array(), $start - 1 ), 'One second before it starts: list price.' );
		$this->assertEqualsWithDelta( 35000.0, $this->service()->best_for( $pkg, array(), $start )['licence'], 0.001, 'Its first second.' );
		$this->assertEqualsWithDelta( 35000.0, $this->service()->best_for( $pkg, array(), $end - 1 )['licence'], 0.001, 'Its last second.' );
		$this->assertNull( $this->service()->best_for( $pkg, array(), $end ), 'At its end it is over.' );

		// The same through the cart, at both edges of the end.
		$this->now = $end - 1;
		$this->cart( 'Yearly' );
		$this->assertEqualsWithDelta( 35000.0, (float) WC()->cart->get_total( 'edit' ), 0.001 );
		$this->now = $end;
		WC()->cart->calculate_totals();
		$this->assertEqualsWithDelta( 50000.0, (float) WC()->cart->get_total( 'edit' ), 0.001, 'A cart made during the offer goes back to list price at its end.' );
	}

	public function test_an_offer_switched_off_or_for_another_plan_does_not_apply(): void {
		$other = $this->create_plan(
			array(
				array(
					'name'         => 'Other lifetime',
					'billing_type' => 'lifetime',
					'price'        => 10000,
				),
			)
		);
		$this->offer( array( 'plan_ids' => array( $other['plan_id'] ) ) );
		$this->assertNull( $this->service()->best_for( $this->package( 'Yearly' ) ), 'Another plan\'s offer.' );
		$this->assertNotNull( $this->service()->best_for( $other['packages'][0] ) );

		$off = $this->offer(
			array(
				'name'      => 'Paused',
				'active'    => '',
				'plan_ids'  => array(),
				'all_plans' => '1',
			)
		);
		$this->assertFalse( $off->active );
		$this->assertNull( $this->service()->best_for( $this->package( 'Lifetime' ) ), 'A switched-off offer never applies.' );

		$single = $this->offer(
			array(
				'name'        => 'Lifetime only',
				'plan_ids'    => array(),
				'package_ids' => array( $this->package( 'Lifetime' )->id ),
			)
		);
		$this->assertSame( $single->id, $this->service()->best_for( $this->package( 'Lifetime' ) )['offer_id'], 'A single licence type.' );
		$this->assertNull( $this->service()->best_for( $this->package( 'Yearly' ) ), 'Not its siblings.' );
	}

	public function test_percent_and_fixed_prices_and_an_offer_never_makes_a_licence_free(): void {
		$pkg     = $this->package( 'Monthly' );
		$percent = new Offer();
		$percent->id            = 1;
		$percent->name          = 'P';
		$percent->discount_type = 'percent';
		$percent->amount        = 30;
		$percent->include_extras = true;
		$percent->ends_at       = '2030-01-01 00:00:00';
		$t = OfferService::terms( $percent, $pkg, array( 1500, 1500 ) );
		$this->assertSame( 35000.0, $t['licence'] );
		$this->assertSame( array( 1050.0, 1050.0 ), $t['extras'], 'Each add-on is cut by the percentage.' );
		$this->assertSame( 53000.0, $t['list_first'] );
		$this->assertSame( 37100.0, $t['offer_first'] );

		$percent->include_extras = false;
		$this->assertSame( array( 1500.0, 1500.0 ), OfferService::terms( $percent, $pkg, array( 1500, 1500 ) )['extras'], 'Add-ons not included keep their price.' );

		$fixed                 = clone $percent;
		$fixed->discount_type  = 'fixed';
		$fixed->amount         = 15000;
		$fixed->include_extras = true;
		$t = OfferService::terms( $fixed, $pkg, array( 1500, 1500 ) );
		// 38,000 over 53,000: licence 35,849.06 → 35,849, add-ons 1,075.47 → 1,075 each; +1 on the licence.
		$this->assertSame( 38000.0, $t['offer_period'] );
		$this->assertSame( 35850.0, $t['licence'], 'The rounding remainder goes on the licence type.' );
		$this->assertSame( array( 1075.0, 1075.0 ), $t['extras'] );

		$fixed->amount = 50000;
		$this->assertNull( OfferService::terms( $fixed, $pkg ), 'A fixed amount that would make the licence free does not apply.' );
		$fixed->amount = 49999;
		$this->assertSame( 1.0, OfferService::terms( $fixed, $pkg )['licence'] );

		$this->assertInstanceOf( \WP_Error::class, $this->service()->save( array( 'name' => 'X', 'starts_at' => $this->local( self::T ), 'ends_at' => $this->local( self::T + 60 ), 'discount_type' => 'percent', 'amount' => '100', 'all_plans' => '1', 'active' => '1' ) ), '100% is refused at save.' );
		$this->assertInstanceOf( \WP_Error::class, $this->service()->save( array( 'name' => 'X', 'starts_at' => $this->local( self::T + 60 ), 'ends_at' => $this->local( self::T ), 'discount_type' => 'percent', 'amount' => '10', 'all_plans' => '1', 'active' => '1' ) ), 'An end before the start is refused.' );
		$this->assertInstanceOf( \WP_Error::class, $this->service()->save( array( 'name' => 'X', 'starts_at' => $this->local( self::T ), 'ends_at' => $this->local( self::T + 60 ), 'discount_type' => 'percent', 'amount' => '10', 'active' => '1' ) ), 'An offer that covers nothing is refused.' );
	}

	public function test_offer_times_are_entered_in_the_site_time_zone(): void {
		update_option( 'timezone_string', 'Asia/Karachi' );
		$offer = $this->offer(
			array(
				'starts_at' => '2027-02-18T00:00',
				'ends_at'   => '2027-03-20T23:59',
			)
		);
		$this->assertSame( '2027-02-17 19:00:00', $offer->starts_at, 'Midnight in Karachi is 19:00 UTC the day before.' );
		$this->assertSame( '2027-03-20 18:59:00', $offer->ends_at );
		$this->assertSame( '2027-02-18T00:00', OfferService::local_input( $offer->starts_at ), 'Shown back in Karachi time.' );
		$this->assertFalse( $offer->is_live( (int) strtotime( '2027-02-17 18:59:59 UTC' ) ) );
		$this->assertTrue( $offer->is_live( (int) strtotime( '2027-02-17 19:00:00 UTC' ) ) );
	}

	// ---------------------------------------------------------------------------------------------
	// Cart, checkout, invoice
	// ---------------------------------------------------------------------------------------------

	public function test_the_cart_sells_at_the_offer_price_and_shows_the_list_price_struck_through(): void {
		$this->offer();
		$key  = $this->cart( 'Yearly' );
		$item = WC()->cart->get_cart()[ $key ];
		$this->assertEqualsWithDelta( 35000.0, (float) WC()->cart->get_total( 'edit' ), 0.001 );
		$this->assertSame( 35000.0, (float) $item['wplm_offer']['offer_first'] );

		$price = (string) apply_filters( 'woocommerce_cart_item_price', '', $item, $key );
		$this->assertStringContainsString( '<del', $price );
		$this->assertStringContainsString( '50,000', $price );
		$this->assertStringContainsString( '35,000', $price );
		$data = (string) wp_json_encode( apply_filters( 'woocommerce_get_item_data', array(), $item ) );
		$this->assertStringContainsString( 'Ramazan Offer: 30% off.', $data );
		$this->assertStringContainsString( 'Renews at', $data );
	}

	public function test_checkout_records_the_offer_and_the_invoice_reads_list_price_discount_and_total(): void {
		$offer = $this->offer();
		$order = $this->placed( 'Yearly' );
		$item  = $this->line( $order );

		$this->assertEqualsWithDelta( 50000.0, (float) $item->get_subtotal(), 0.001, 'Subtotal: the list price.' );
		$this->assertEqualsWithDelta( 35000.0, (float) $item->get_total(), 0.001, 'Total: the offer price.' );
		$this->assertEqualsWithDelta( 15000.0, (float) $order->get_discount_total(), 0.001, 'The order counts the offer as its discount.' );
		$this->assertEqualsWithDelta( 35000.0, (float) $order->get_total(), 0.001 );
		$this->assertSame( (string) $offer->id, (string) $item->get_meta( OfferService::META_ID ) );
		$this->assertSame( array( array( 'id' => $offer->id, 'name' => 'Ramazan Offer' ) ), json_decode( (string) $order->get_meta( OfferService::ORDER_META ), true ) );

		$rows = $order->get_order_item_totals();
		$this->assertSame( 'List price:', $rows['cart_subtotal']['label'] );
		$this->assertArrayNotHasKey( 'discount', $rows, 'No plain "Discount" row: the offer has its own.' );
		$this->assertSame( 'Ramazan Offer discount:', $rows[ 'wplm_offer_' . $offer->id ]['label'] );
		$this->assertStringContainsString( '15,000', $rows[ 'wplm_offer_' . $offer->id ]['value'] );
		$order_of = array_values( array_intersect( array_keys( $rows ), array( 'cart_subtotal', 'wplm_offer_' . $offer->id, 'order_total' ) ) );
		$this->assertSame( array( 'cart_subtotal', 'wplm_offer_' . $offer->id, 'order_total' ), $order_of, 'List price, the offer\'s discount, then the total.' );

		$this->make( OfferRepository::class )->flush();
		$this->assertSame( 1, $this->make( OfferRepository::class )->find( $offer->id )->uses, 'One order bought at it.' );
	}

	public function test_a_yearly_licence_bought_in_the_offer_renews_at_the_offer_price(): void {
		$offer = $this->offer();
		$order = $this->complete( $this->placed( 'Yearly' ) );
		$sub   = $this->subscription( $order );

		$this->assertEqualsWithDelta( 35000.0, $sub->recurring_total, 0.001, 'The subscription bills the offer price.' );
		$items = $this->subscription_items( $sub->id );
		$this->assertCount( 1, $items );
		$this->assertEqualsWithDelta( 35000.0, $items[0]->line_total, 0.001 );
		$this->assertSame( $offer->id, (int) $items[0]->meta['offer_id'], 'The subscription records the offer.' );
		$this->assertSame( 'Ramazan Offer', $items[0]->meta['offer_name'] );
		$this->assertEqualsWithDelta( 35000.0, $this->renewal_total( $sub ), 0.001, 'The renewal invoice.' );
		$processor = $this->make( RenewalProcessor::class );
		$this->assertEqualsWithDelta( 35000.0, $processor->renewal_amount( $sub, $processor->items_paid_ahead( $sub ) ), 0.001, 'The card charge.' );

		global $wpdb;
		$notes = implode( ' ', $wpdb->get_col( $wpdb->prepare( "SELECT note FROM {$wpdb->prefix}wplm_subscription_notes WHERE subscription_id = %d", $sub->id ) ) );
		$this->assertStringContainsString( 'Sold at the Ramazan Offer (offer #' . $offer->id . ')', $notes );
		$this->assertStringContainsString( 'was issued at the Ramazan Offer price: ' . $this->money( 35000 ) . ' (list ' . $this->money( 50000 ) . ')', $this->notes( $order ) );

		// Long after the offer ended, the renewal still bills the offer price.
		$this->now = self::T + 400 * DAY_IN_SECONDS;
		$this->assertEqualsWithDelta( 35000.0, $this->renewal_total( $sub ), 0.001 );
	}

	public function test_an_order_placed_in_the_offer_and_completed_after_it_ends_keeps_it(): void {
		$this->offer();
		$order     = $this->placed( 'Monthly' );
		$this->now = self::T + 10 * DAY_IN_SECONDS; // The bank transfer arrives after the offer.
		$order     = $this->complete( $order );
		$this->assertEqualsWithDelta( 35000.0, $this->subscription( $order )->recurring_total, 0.001, 'The order was placed at the offer: it keeps it.' );
	}

	public function test_a_lifetime_licence_pays_the_offer_price_once(): void {
		$this->offer();
		$order = $this->complete( $this->placed( 'Lifetime' ) );
		$item  = $this->line( $order );
		$this->assertEqualsWithDelta( 35000.0, (float) $order->get_total(), 0.001 );
		$this->assertSame( 0, (int) $item->get_meta( '_wplm_subscription_id' ), 'No subscription: paid once.' );
		$this->assertNotSame( '', (string) $item->get_meta( '_wplm_license_ids' ) );
	}

	public function test_the_sign_up_fee_is_charged_in_full(): void {
		$this->offer();
		$order = $this->placed( 'Yearly with fee' );
		$item  = $this->line( $order );
		$this->assertEqualsWithDelta( 7000.0, (float) $item->get_subtotal(), 0.001, 'List first payment: fee 2,000 + 5,000.' );
		$this->assertEqualsWithDelta( 5500.0, (float) $order->get_total(), 0.001, 'Fee 2,000 in full + 3,500 (30% off 5,000).' );
		$sub = $this->subscription( $this->complete( $order ) );
		$this->assertEqualsWithDelta( 3500.0, $sub->recurring_total, 0.001, 'Renews at the offer price.' );
		$this->assertEqualsWithDelta( 2000.0, $sub->signup_fee, 0.001, 'The subscription records the fee charged.' );
	}

	public function test_a_free_trial_charges_only_its_fee_and_renews_at_the_offer_price(): void {
		$this->offer();
		$order = $this->placed( 'Monthly with trial' );
		$item  = $this->line( $order );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total(), 0.001, 'Nothing is charged for the trial.' );
		$this->assertEqualsWithDelta( 0.0, (float) $item->get_subtotal(), 0.001, 'No discount to show on the first order.' );
		$this->assertStringContainsString( 'from the first payment after it', (string) $item->get_meta( 'Offer' ) );
		$sub = $this->subscription( $this->complete( $order ) );
		$this->assertEqualsWithDelta( 3500.0, $sub->recurring_total, 0.001, 'The first payment after the trial bills the offer price.' );
		$this->assertSame( 'trial', $sub->status );
	}

	public function test_extras_are_discounted_with_the_licence_and_renew_at_their_offer_prices(): void {
		$this->offer_extras();
		$this->offer();
		$this->cart( 'Monthly', 0, array( 'wplm_extras' => array( 'module:factory' => '1', 'module:pos' => '1' ) ) );
		$this->assertEqualsWithDelta( 37100.0, (float) WC()->cart->get_total( 'edit' ), 0.001, '35,000 + 1,050 + 1,050.' );
		$order = $this->checkout();
		$this->assertInstanceOf( \WC_Order::class, $order );
		$this->assertEqualsWithDelta( 53000.0, (float) $this->line( $order )->get_subtotal(), 0.001 );

		$sub = $this->subscription( $this->complete( $order ) );
		$this->assertEqualsWithDelta( 37100.0, $sub->recurring_total, 0.001 );
		$totals = array_map( static fn( $i ) => round( $i->line_total, 2 ), $this->subscription_items( $sub->id ) );
		sort( $totals );
		$this->assertSame( array( 1050.0, 1050.0, 35000.0 ), $totals, 'Each add-on renews at its offer price.' );
		$this->assertEqualsWithDelta( 37100.0, $this->renewal_total( $sub ), 0.001 );
	}

	public function test_extras_keep_their_price_when_the_offer_does_not_include_them(): void {
		$this->offer_extras();
		$this->offer( array( 'include_extras' => '' ) );
		$this->cart( 'Monthly', 0, array( 'wplm_extras' => array( 'module:factory' => '1' ) ) );
		$this->assertEqualsWithDelta( 36500.0, (float) WC()->cart->get_total( 'edit' ), 0.001, '35,000 + Factory 1,500 at list.' );
	}

	// ---------------------------------------------------------------------------------------------
	// After the end
	// ---------------------------------------------------------------------------------------------

	public function test_after_the_end_a_cart_goes_back_to_list_price_and_checkout_is_stopped_once(): void {
		$this->offer();
		$key = $this->cart( 'Yearly' );
		$this->assertEqualsWithDelta( 35000.0, (float) WC()->cart->get_total( 'edit' ), 0.001 );

		$this->now = self::T + DAY_IN_SECONDS; // Over, though the customer still has the old page open.
		WC()->cart->calculate_totals();
		$this->assertEqualsWithDelta( 50000.0, (float) WC()->cart->get_total( 'edit' ), 0.001 );
		$this->assertArrayNotHasKey( 'wplm_offer', WC()->cart->get_cart()[ $key ] );

		do_action( 'woocommerce_check_cart_items' );
		$this->assertStringContainsString( 'The Ramazan Offer has ended, so "Licensed product" is now at its list price.', $this->errors_shown() );
		wc_clear_notices();
		do_action( 'woocommerce_check_cart_items' );
		$this->assertSame( '', $this->errors_shown(), 'Said once: the customer has seen the new price.' );

		$order = $this->checkout();
		$this->assertInstanceOf( \WC_Order::class, $order );
		$this->assertEqualsWithDelta( 50000.0, (float) $order->get_total(), 0.001 );
		$this->assertSame( '', (string) $this->line( $order )->get_meta( OfferService::META_ID ), 'No offer recorded.' );
		$this->assertEqualsWithDelta( 50000.0, $this->subscription( $this->complete( $order ) )->recurring_total, 0.001 );
	}

	public function test_an_offer_that_ends_between_pricing_and_the_order_line_stops_the_checkout(): void {
		$this->offer();
		$this->cart( 'Yearly' );
		$this->now = self::T + DAY_IN_SECONDS; // Ends after the cart was totalled, before the line is made.
		$order     = new \WC_Order();
		try {
			WC()->checkout()->create_order_line_items( $order, WC()->cart );
			$this->fail( 'The checkout must stop.' );
		} catch ( \Exception $e ) {
			$this->assertStringContainsString( 'The Ramazan Offer has just ended, so your cart is now at list price.', $e->getMessage() );
		}
		$this->assertEqualsWithDelta( 50000.0, (float) WC()->cart->get_total( 'edit' ), 0.001, 'The cart shows the price that applies now.' );
	}

	/** Check out through the Store API (the block checkout), as a bank transfer. */
	private function store_api_checkout(): \WP_REST_Response {
		update_option( 'woocommerce_bacs_settings', array( 'enabled' => 'yes' ) );
		WC()->payment_gateways()->init();
		add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
		$address = array(
			'first_name' => 'Test',
			'last_name'  => 'Buyer',
			'address_1'  => '1 Main Road',
			'city'       => 'Lahore',
			'postcode'   => '54000',
			'country'    => 'PK',
			'state'      => 'PB',
			'email'      => 'buyer' . get_current_user_id() . '@example.org',
			'phone'      => '03000000000',
		);
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'billing_address'  => $address,
					'shipping_address' => $address,
					'payment_method'   => 'bacs',
				)
			)
		);
		$response = rest_do_request( $request );
		remove_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
		return $response;
	}

	public function test_the_block_checkout_sells_at_the_offer_and_counts_it(): void {
		$offer    = $this->offer();
		$this->cart( 'Yearly' );
		$response = $this->store_api_checkout();
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$order = wc_get_order( (int) $response->get_data()['order_id'] );
		$this->assertEqualsWithDelta( 35000.0, (float) $order->get_total(), 0.001 );
		$this->assertEqualsWithDelta( 15000.0, (float) $order->get_discount_total(), 0.001 );
		$this->assertSame( (string) $offer->id, (string) $this->line( $order )->get_meta( OfferService::META_ID ) );
		$this->assertNotSame( '', (string) $order->get_meta( OfferService::ORDER_META ) );
		$this->make( OfferRepository::class )->flush();
		$this->assertSame( 1, $this->make( OfferRepository::class )->find( $offer->id )->uses );
		$this->assertEqualsWithDelta( 35000.0, $this->subscription( $this->complete( $order ) )->recurring_total, 0.001 );
	}

	public function test_the_block_checkout_after_the_end_is_refused_with_the_reason_and_the_cart_at_list(): void {
		$this->offer();
		$this->cart( 'Yearly' );
		$this->now = self::T + DAY_IN_SECONDS;
		$response  = $this->store_api_checkout();
		$data      = (array) $response->get_data();
		$this->assertSame( 409, $response->get_status(), 'A clean refusal, not a server error: ' . wp_json_encode( $data ) );
		$this->assertStringContainsString( 'The Ramazan Offer has ended, so "Licensed product" is now at its list price.', (string) ( $data['message'] ?? '' ) );
		$this->assertSame( array(), wc_get_orders( array( 'customer_id' => get_current_user_id(), 'return' => 'ids' ) ), 'No order was placed.' );
		$this->assertEqualsWithDelta( 50000.0, (float) WC()->cart->get_total( 'edit' ), 0.001 );
	}

	public function test_an_offer_that_ends_while_the_block_checkout_makes_the_line_is_a_clean_409(): void {
		$this->offer();
		$this->cart( 'Yearly' );
		$end  = self::T + DAY_IN_SECONDS;
		$flip = function ( $item ) use ( $end ) {
			$this->now = $end; // Ends after the Store API priced the cart, before the line is stamped.
			return $item;
		};
		add_action( 'woocommerce_checkout_create_order_line_item', $flip, 5 );
		$response = $this->store_api_checkout();
		remove_action( 'woocommerce_checkout_create_order_line_item', $flip, 5 );
		$this->assertSame( 409, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertStringContainsString( 'The Ramazan Offer has just ended', (string) ( $response->get_data()['message'] ?? '' ) );
	}

	// ---------------------------------------------------------------------------------------------
	// Coupons and agreed amounts
	// ---------------------------------------------------------------------------------------------

	public function test_a_smaller_coupon_does_not_stack_and_the_offer_price_stays(): void {
		$this->offer();
		$this->coupon( 'save10', 'percent', 10 );
		$key = $this->cart( 'Yearly' );
		WC()->cart->apply_coupon( 'save10' );
		WC()->cart->calculate_totals();
		$this->assertEqualsWithDelta( 35000.0, (float) WC()->cart->get_total( 'edit' ), 0.001, 'Not 31,500: the coupon skips a line at its offer price.' );
		$this->assertEqualsWithDelta( 0.0, (float) WC()->cart->get_discount_total(), 0.001 );
		$this->assertArrayHasKey( 'wplm_offer', WC()->cart->get_cart()[ $key ] );
	}

	public function test_on_a_trial_with_a_fee_a_small_coupon_loses_to_the_offer_and_it_renews_at_the_offer_price(): void {
		$this->offer();
		$this->coupon( 'one', 'percent', 1 );

		// Today's payment is the 1,000 fee, which the offer never cuts. Over three years the offer costs
		// 1,000 + 36 x 3,500 and the coupon 990 + 36 x 5,000: the offer wins.
		$this->cart( 'Monthly trial with fee' );
		WC()->cart->apply_coupon( 'one' );
		WC()->cart->calculate_totals();
		$this->assertEqualsWithDelta( 1000.0, (float) WC()->cart->get_total( 'edit' ), 0.001, 'The fee in full; the coupon skips the offer line.' );
		$order = $this->checkout();
		$this->assertInstanceOf( \WC_Order::class, $order );
		$this->assertNotSame( '', (string) $this->line( $order )->get_meta( OfferService::META_ID ) );
		$this->assertEqualsWithDelta( 3500.0, $this->subscription( $this->complete( $order ) )->recurring_total, 0.001, 'Renews at the offer price.' );

		// The same over the REST API.
		$rest = wc_get_order( (int) $this->rest_order( 'Monthly trial with fee', array(), null, array( 'coupon_lines' => array( array( 'code' => 'one' ) ) ) )->get_data()['id'] );
		$this->assertEqualsWithDelta( 1000.0, (float) $rest->get_total(), 0.001 );
		$this->assertEqualsWithDelta( 3500.0, $this->subscription( $this->complete( $rest ) )->recurring_total, 0.001 );
	}

	public function test_offer_against_coupon_is_what_the_customer_pays_over_three_years(): void {
		$terms = fn( string $name ) => OfferCheckout::with_schedule( $this->service()->best_for( $this->package( $name ) ), $this->package( $name ) );
		$this->offer();
		$this->assertSame( 3, $this->terms_periods( 'Yearly' ) );
		$this->assertSame( 36, $this->terms_periods( 'Monthly' ) );
		$this->assertSame( 36, $this->terms_periods( 'Monthly with trial' ), 'A 14-day trial: 36 monthly payments still fall within three years.' );
		$this->assertSame( 1, $this->terms_periods( 'Lifetime' ) );

		// Yearly 50,000, 30% offer: 35,000 x 3 = 105,000.
		$this->assertTrue( OfferService::offer_beats_coupon( $terms( 'Yearly' ), 25000.0 ), 'A once-only 50% coupon: 25,000 + 2 x 50,000 = 125,000.' );
		$this->assertFalse( OfferService::offer_beats_coupon( $terms( 'Yearly' ), 20000.0, 20000.0 ), 'A 40% coupon on every payment: 30,000 x 3 = 90,000.' );
		$this->assertTrue( OfferService::offer_beats_coupon( $terms( 'Yearly' ), 15000.0, 15000.0 ), 'A 30% coupon on every payment: a tie goes to the offer.' );
		$this->assertFalse( OfferService::offer_beats_coupon( $terms( 'Yearly' ), 47500.0 ), 'A once-only 95% coupon: 2,500 + 100,000 = 102,500.' );
		// Monthly 50,000: the offer is 36 x 35,000 = 1,260,000.
		$this->assertTrue( OfferService::offer_beats_coupon( $terms( 'Monthly' ), 50000.0 ), 'Even a free first month: 35 x 50,000 = 1,750,000.' );
		$this->assertFalse( OfferService::offer_beats_coupon( $terms( 'Monthly' ), 20000.0, 20000.0 ), 'A 40% coupon every month: 36 x 30,000 = 1,080,000.' );
		// Lifetime: one payment, so a bigger once-only coupon wins.
		$this->assertFalse( OfferService::offer_beats_coupon( $terms( 'Lifetime' ), 25000.0 ) );
		$this->assertTrue( OfferService::offer_beats_coupon( $terms( 'Lifetime' ), 10000.0 ) );
		// Trial with a 1,000 fee: 1,000 + 36 x 3,500 against 990 + 36 x 5,000.
		$this->assertTrue( OfferService::offer_beats_coupon( $terms( 'Monthly trial with fee' ), 10.0 ) );

		// The window is a filter.
		add_filter( 'wplm_offer_compare_years', static fn() => 1 );
		$this->assertSame( 12, $this->terms_periods( 'Monthly' ) );
		remove_all_filters( 'wplm_offer_compare_years' );
	}

	private function terms_periods( string $name ): int {
		return OfferService::periods_in_compare_window( $this->package( $name ) );
	}

	public function test_an_agreed_amount_overrides_an_offer_and_a_coupon(): void {
		$this->offer();
		$this->coupon( 'almost', 'percent', 95 );
		$this->cart( 'Yearly' );
		WC()->cart->apply_coupon( 'almost' );
		$order = $this->checkout();
		wp_set_current_user( $this->admin );
		$agreed = $this->agreed_amount();
		$this->assertStringContainsString( 'coupon', implode( ' ', (array) $agreed->save( wc_get_order( $order->get_id() ), '20000', null ) ), 'With a coupon on the order, the coupon goes first: the agreed amount is the whole discount.' );
		$order = wc_get_order( $order->get_id() );
		$order->remove_coupon( 'almost' );
		$order->save();
		$this->assertSame( array(), $agreed->save( wc_get_order( $order->get_id() ), '20000', null ) );
		$sub = $this->subscription( $this->complete( wc_get_order( $order->get_id() ) ) );
		$this->assertEqualsWithDelta( 20000.0, $sub->recurring_total, 0.001, 'Neither the offer nor list: the agreed amount.' );
	}

	public function test_a_once_only_coupon_that_saves_more_today_loses_to_the_offer_over_three_years(): void {
		$this->offer();
		$this->coupon( 'half', 'percent', 50 );
		$key = $this->cart( 'Yearly' );
		WC()->cart->apply_coupon( 'half' );
		WC()->cart->calculate_totals();
		$this->assertEqualsWithDelta( 35000.0, (float) WC()->cart->get_total( 'edit' ), 0.001, 'The offer: 105,000 over three years against 125,000 with the coupon.' );
		$this->assertArrayHasKey( 'wplm_offer', WC()->cart->get_cart()[ $key ] );
		$this->assertEqualsWithDelta( 35000.0, $this->subscription( $this->complete( $this->checkout() ) )->recurring_total, 0.001 );
	}

	public function test_a_coupon_that_costs_less_over_three_years_wins_and_the_line_renews_at_list_price(): void {
		$this->offer();
		$this->coupon( 'almost', 'percent', 95 );
		$key = $this->cart( 'Yearly' );
		WC()->cart->apply_coupon( 'almost' );
		WC()->cart->calculate_totals();
		$this->assertEqualsWithDelta( 2500.0, (float) WC()->cart->get_total( 'edit' ), 0.001, '2,500 + 2 x 50,000 = 102,500 is less than 105,000.' );
		$item = WC()->cart->get_cart()[ $key ];
		$this->assertArrayNotHasKey( 'wplm_offer', $item );
		$this->assertStringContainsString( 'Over 3 years your coupon costs you less than the Ramazan Offer', (string) wp_json_encode( apply_filters( 'woocommerce_get_item_data', array(), $item ) ) );

		$order = $this->checkout();
		$this->assertInstanceOf( \WC_Order::class, $order );
		$this->assertSame( '', (string) $this->line( $order )->get_meta( OfferService::META_ID ), 'A line where the coupon won carries no offer.' );
		$this->assertEqualsWithDelta( 50000.0, $this->subscription( $this->complete( $order ) )->recurring_total, 0.001, 'A coupon is paid once: renewals at list.' );

		// Lifetime is one payment: a once-only 50% coupon beats a 30% offer.
		$this->coupon( 'half', 'percent', 50 );
		$this->cart( 'Lifetime' );
		WC()->cart->apply_coupon( 'half' );
		WC()->cart->calculate_totals();
		$this->assertEqualsWithDelta( 25000.0, (float) WC()->cart->get_total( 'edit' ), 0.001 );
	}

	public function test_an_agreed_amount_overrides_the_offer_and_clearing_it_goes_back_to_the_offer(): void {
		$offer = $this->offer();
		$order = $this->placed( 'Yearly' );
		wp_set_current_user( $this->admin );
		$agreed = $this->agreed_amount();
		$this->assertSame( array(), $agreed->save( wc_get_order( $order->get_id() ), '20000', null ) );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 20000.0, (float) $order->get_total(), 0.001 );
		$rows = $order->get_order_item_totals();
		$this->assertArrayNotHasKey( 'wplm_offer_' . $offer->id, $rows, 'The agreed amount\'s discount, not the offer\'s.' );
		$shown = wp_list_pluck( $this->line( $order )->get_formatted_meta_data(), 'key' );
		$this->assertNotContains( 'Offer', $shown, 'The line no longer says it is sold at the offer.' );

		// Cleared: back to the offer price the order was placed at, not list.
		$this->assertSame( array(), $agreed->save( wc_get_order( $order->get_id() ), '', null ) );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 35000.0, (float) $order->get_total(), 0.001 );

		$this->assertSame( array(), $agreed->save( wc_get_order( $order->get_id() ), '20000', null ) );
		$sub = $this->subscription( $this->complete( wc_get_order( $order->get_id() ) ) );
		$this->assertEqualsWithDelta( 20000.0, $sub->recurring_total, 0.001, 'The agreed amount wins over the offer.' );
	}

	public function test_a_line_changed_after_checkout_is_issued_at_list_price_with_a_note(): void {
		$this->offer();
		$order = $this->placed( 'Yearly' );
		$item  = $this->line( $order );
		$item->set_total( '50000' ); // An edit on the order screen.
		$item->save();
		$order = $this->complete( wc_get_order( $order->get_id() ) );
		$this->assertEqualsWithDelta( 50000.0, $this->subscription( $order )->recurring_total, 0.001 );
		$this->assertStringContainsString( 'was not sold at the Ramazan Offer: its total no longer matches the offer price', $this->notes( $order ) );
	}

	// ---------------------------------------------------------------------------------------------
	// Overlaps, deleting, ending
	// ---------------------------------------------------------------------------------------------

	public function test_overlapping_offers_on_the_same_licence_types_are_refused(): void {
		$first = $this->offer();
		$clash = $this->service()->save(
			array(
				'name'          => 'New Year Offer',
				'starts_at'     => $this->local( self::T ),
				'ends_at'       => $this->local( self::T + 3 * DAY_IN_SECONDS ),
				'discount_type' => 'percent',
				'amount'        => '20',
				'package_ids'   => array( $this->package( 'Yearly' )->id ),
				'active'        => '1',
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $clash );
		$this->assertSame( 'wplm_offer_overlap', $clash->get_error_code() );
		$this->assertStringContainsString( 'overlaps "Ramazan Offer"', $clash->get_error_message() );

		$every = $this->service()->save(
			array(
				'name'          => 'Year-end Offer',
				'starts_at'     => $this->local( self::T ),
				'ends_at'       => $this->local( self::T + 60 ),
				'discount_type' => 'fixed',
				'amount'        => '1000',
				'all_plans'     => '1',
				'active'        => '1',
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $every, 'Every plan overlaps everything.' );

		$next = $this->offer(
			array(
				'name'      => '14 August Offer',
				'starts_at' => $this->local( $first->ends_ts() ),
				'ends_at'   => $this->local( $first->ends_ts() + DAY_IN_SECONDS ),
			)
		);
		$this->assertSame( $first->ends_at, $next->starts_at, 'Back to back is fine: an end is exclusive.' );

		$paused = $this->offer(
			array(
				'name'   => 'Paused clash',
				'active' => '',
			)
		);
		$this->assertFalse( $paused->active, 'A switched-off offer may overlap.' );
		$this->assertInstanceOf( \WP_Error::class, $this->service()->save( array( 'id' => $paused->id, 'active' => '1' ) + $this->form( $paused ) ), 'Switching it on is refused while it clashes.' );
	}

	public function test_when_two_offers_apply_the_lower_price_wins_then_the_one_ending_first(): void {
		$repo = $this->make( OfferRepository::class );
		$make = function ( string $name, float $percent, int $ends ) use ( $repo ): int {
			$o                 = new Offer();
			$o->name           = $name;
			$o->starts_at      = gmdate( 'Y-m-d H:i:s', self::T - 60 );
			$o->ends_at        = gmdate( 'Y-m-d H:i:s', $ends );
			$o->discount_type  = 'percent';
			$o->amount         = $percent;
			$o->all_plans      = true;
			$o->include_extras = true;
			$o->active         = true;
			return $repo->create( $o ); // Written directly: the admin save would refuse the overlap.
		};
		$twenty = $make( 'Twenty', 20, self::T + 600 );
		$thirty = $make( 'Thirty', 30, self::T + 900 );
		$this->assertSame( $thirty, $this->service()->best_for( $this->package( 'Yearly' ) )['offer_id'], 'The lower price wins.' );
		$tie = $make( 'Thirty too', 30, self::T + 300 );
		$this->assertSame( $tie, $this->service()->best_for( $this->package( 'Yearly' ) )['offer_id'], 'Same price: the one that ends first.' );
		unset( $twenty );
	}

	public function test_a_used_offer_cannot_be_deleted_or_have_its_discount_changed_only_ended(): void {
		$unused = $this->offer(
			array(
				'name'      => 'Unused',
				'starts_at' => $this->local( self::T + 10 * DAY_IN_SECONDS ),
				'ends_at'   => $this->local( self::T + 11 * DAY_IN_SECONDS ),
			)
		);
		$this->assertTrue( $this->service()->delete( $unused->id ), 'Never used: it can be deleted.' );
		$this->assertNull( $this->make( OfferRepository::class )->find( $unused->id ) );

		$offer = $this->offer();
		$this->placed( 'Yearly' );
		$this->make( OfferRepository::class )->flush();
		$offer = $this->make( OfferRepository::class )->find( $offer->id );
		$this->assertTrue( $this->service()->used( $offer ) );

		$refused = $this->service()->delete( $offer->id );
		$this->assertInstanceOf( \WP_Error::class, $refused );
		$this->assertSame( 'wplm_offer_used', $refused->get_error_code() );
		$this->assertNotNull( $this->make( OfferRepository::class )->find( $offer->id ), 'Still there.' );

		$locked = $this->service()->save( array( 'amount' => '40' ) + $this->form( $offer ) );
		$this->assertInstanceOf( \WP_Error::class, $locked );
		$this->assertSame( 'wplm_offer_locked', $locked->get_error_code() );

		$renamed = $this->service()->save( array( 'name' => 'Ramazan Mubarak Offer' ) + $this->form( $offer ) );
		$this->assertInstanceOf( Offer::class, $renamed, 'A used offer may be renamed.' );

		$this->assertTrue( $this->service()->end_now( $offer->id ) );
		$this->make( OfferRepository::class )->flush();
		$ended = $this->make( OfferRepository::class )->find( $offer->id );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', self::T ), $ended->ends_at, 'Ended at this second.' );
		$this->assertNull( $this->service()->best_for( $this->package( 'Yearly' ) ) );

		// Even with its use count lost, the order line that names it keeps it from being deleted.
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'wplm_offers', array( 'uses' => 0 ), array( 'id' => $offer->id ) );
		$this->make( OfferRepository::class )->flush();
		$this->assertInstanceOf( \WP_Error::class, $this->service()->delete( $offer->id ) );
	}

	/** An offer as the edit form posts it back. */
	private function form( Offer $offer ): array {
		return array(
			'id'             => $offer->id,
			'name'           => $offer->name,
			'starts_at'      => OfferService::local_input( $offer->starts_at ) . ':' . gmdate( 's', $offer->starts_ts() ),
			'ends_at'        => OfferService::local_input( $offer->ends_at ) . ':' . gmdate( 's', $offer->ends_ts() ),
			'discount_type'  => $offer->discount_type,
			'amount'         => (string) $offer->amount,
			'all_plans'      => $offer->all_plans ? '1' : '',
			'plan_ids'       => $offer->plan_ids,
			'package_ids'    => $offer->package_ids,
			'include_extras' => $offer->include_extras ? '1' : '',
			'active'         => $offer->active ? '1' : '',
		);
	}

	// ---------------------------------------------------------------------------------------------
	// Banner, REST
	// ---------------------------------------------------------------------------------------------

	public function test_the_banner_shows_the_offer_and_a_countdown_only_while_it_is_live(): void {
		$banner = new OfferBanner( $this->service() );
		$this->assertSame( '', $banner->shortcode( array() ), 'No offer: nothing.' );

		$offer = $this->offer();
		$html  = $banner->shortcode( array( 'plan' => (string) $this->plan['plan_id'] ) );
		$this->assertStringContainsString( 'Ramazan Offer', $html );
		$this->assertStringContainsString( '30% off licences and add-ons.', $html );
		$this->assertStringContainsString( 'data-wplm-offer-ends="' . $offer->ends_ts() . '"', $html, 'The browser counts down to the end the server printed.' );
		$this->assertMatchesRegularExpression( '/class="wplm-offer-banner__countdown" aria-hidden="true"/', $html, 'The ticking clock is hidden from screen readers.' );
		$this->assertStringContainsString( 'Ends ', $html, 'A static end for screen readers.' );
		$this->assertStringContainsString( '1d 0h 0m', $html );
		$this->assertStringContainsString( 'aria-labelledby=', $html );
		$this->assertStringNotContainsString( 'aria-live', $html );

		$this->assertSame( '', $banner->shortcode( array( 'plan' => '999999' ) ), 'Another plan: nothing.' );
		$this->now = $offer->ends_ts();
		$this->assertSame( '', $banner->shortcode( array() ), 'Over: nothing.' );
	}

	public function test_rest_cannot_change_an_orders_offer(): void {
		$this->offer();
		$order   = $this->placed( 'Yearly' );
		$request = new \WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_param( 'meta_data', array( array( 'key' => OfferService::ORDER_META, 'value' => '[]' ) ) );
		$result = $this->make( OfferCheckout::class )->refuse_rest_request( null, null, $request );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wplm_offer_rest', $result->get_error_code() );

		$same = new \WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$same->set_param( 'meta_data', array( array( 'key' => OfferService::ORDER_META, 'value' => (string) $order->get_meta( OfferService::ORDER_META ) ) ) );
		$this->assertNull( $this->make( OfferCheckout::class )->refuse_rest_request( null, null, $same ), 'A stored value sent back unchanged is fine.' );
		$this->assertContains( OfferService::META_TERMS, apply_filters( 'woocommerce_hidden_order_itemmeta', array() ), 'Hidden from (and refused by) the line meta editor.' );
	}

	public function test_the_offers_screen_lists_offers_and_offers_delete_only_when_unused(): void {
		wp_set_current_user( $this->admin );
		$used   = $this->offer();
		$unused = $this->offer(
			array(
				'name'      => 'New Year Offer',
				'starts_at' => $this->local( self::T + 10 * DAY_IN_SECONDS ),
				'ends_at'   => $this->local( self::T + 11 * DAY_IN_SECONDS ),
			)
		);
		$this->placed( 'Yearly' );
		wp_set_current_user( $this->admin );
		$this->make( OfferRepository::class )->flush();
		$screen = new \WPLM\Admin\Screens\OfferScreen( $this->service(), $this->make( \WPLM\Services\PlanService::class ) );

		ob_start();
		$screen->render_page();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Ramazan Offer', $html );
		$this->assertStringContainsString( 'New Year Offer', $html );
		$this->assertStringContainsString( 'Live', $html );
		$this->assertStringContainsString( 'Scheduled', $html );
		$this->assertSame( 1, substr_count( $html, 'do=delete' ), 'Delete is offered only for the unused offer.' );
		$this->assertStringContainsString( 'do=delete&#038;id=' . $unused->id, $html );
		$this->assertStringContainsString( 'do=end&#038;id=' . $used->id, $html );

		$_GET = array(
			'action' => 'edit',
			'id'     => (string) $used->id,
		);
		ob_start();
		$screen->render_page();
		$form = (string) ob_get_clean();
		$_GET = array();
		$this->assertStringContainsString( 'its start, discount and licence types are locked', $form );
		$this->assertStringContainsString( 'name="ends_at"', $form );

		// A refused save (an overlap) brings the admin back to the form as they typed it.
		$_POST    = array(
			'_wpnonce'      => wp_create_nonce( \WPLM\Admin\Screens\OfferScreen::SAVE ),
			'name'          => 'Clashing Offer',
			'starts_at'     => $this->local( self::T ),
			'ends_at'       => $this->local( self::T + HOUR_IN_SECONDS ),
			'discount_type' => 'percent',
			'amount'        => '15',
			'all_plans'     => '1',
			'active'        => '1',
		);
		$_REQUEST = $_POST;
		add_filter( 'wp_redirect', static function () {
			throw new \RuntimeException( 'redirected' );
		} );
		try {
			$screen->handle_save();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}
		remove_all_filters( 'wp_redirect' );
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array( 'action' => 'add' );
		ob_start();
		$screen->render_page();
		$again = (string) ob_get_clean();
		$_GET  = array();
		$this->assertStringContainsString( 'overlaps', $again, 'The refusal is shown.' );
		$this->assertStringContainsString( 'value="Clashing Offer"', $again, 'And the form keeps what was typed.' );
		$this->assertStringContainsString( 'value="15"', $again );
	}

	// ---------------------------------------------------------------------------------------------
	// Another site: the public offer routes, and orders placed over the REST API
	// ---------------------------------------------------------------------------------------------

	public function test_the_public_offers_route_lists_live_offers_with_prices_and_cache_headers(): void {
		wp_set_current_user( 0 );
		$empty = rest_do_request( new \WP_REST_Request( 'GET', '/wplm/v1/offers' ) );
		$this->assertSame( 200, $empty->get_status(), 'Public.' );
		$this->assertSame( array(), $empty->get_data()['offers'] );

		$offer = $this->offer();
		$res   = rest_do_request( new \WP_REST_Request( 'GET', '/wplm/v1/offers' ) );
		$data  = $res->get_data();
		$this->assertSame( self::T, $data['now'] );
		$this->assertCount( 1, $data['offers'] );
		$this->assertSame( 'Ramazan Offer', $data['offers'][0]['name'] );
		$this->assertSame( $offer->ends_ts(), $data['offers'][0]['ends_at'] );
		$this->assertSame( '30%', $data['offers'][0]['label'] );
		$byname = array();
		foreach ( $data['offers'][0]['packages'] as $p ) {
			$byname[ $p['package_name'] ] = $p;
		}
		$this->assertSame( 50000.0, $byname['Yearly']['list_first'] );
		$this->assertSame( 35000.0, $byname['Yearly']['offer_first'] );
		$this->assertSame( 'year', $byname['Yearly']['billing'] );
		$this->assertSame( 'lifetime', $byname['Lifetime']['billing'] );
		$this->assertSame( 'acme-office', $byname['Lifetime']['plan_profile'] );
		$this->assertSame( 5500.0, $byname['Yearly with fee']['offer_first'], 'Fee in full + 3,500.' );
		$this->assertSame( 'public, max-age=300', $res->get_headers()['Cache-Control'] );

		$this->now = $offer->ends_ts() - 42;
		$near      = rest_do_request( new \WP_REST_Request( 'GET', '/wplm/v1/offers' ) );
		$this->assertSame( 'public, max-age=42', $near->get_headers()['Cache-Control'], 'Never cached past the end.' );
		$this->now = $offer->ends_ts();
		$this->assertSame( array(), rest_do_request( new \WP_REST_Request( 'GET', '/wplm/v1/offers' ) )->get_data()['offers'], 'Over.' );

		$this->offer(
			array(
				'name'      => 'Year-end Offer',
				'starts_at' => $this->local( $this->now + 90 ),
				'ends_at'   => $this->local( $this->now + DAY_IN_SECONDS ),
			)
		);
		$soon = rest_do_request( new \WP_REST_Request( 'GET', '/wplm/v1/offers' ) );
		$this->assertSame( array(), $soon->get_data()['offers'], 'Not started.' );
		$this->assertSame( 'public, max-age=90', $soon->get_headers()['Cache-Control'], 'Never cached past the next start.' );
	}

	public function test_the_quote_route_prices_a_choice_exactly_as_the_cart(): void {
		$this->offer_extras();
		$this->offer( array( 'discount_type' => 'fixed', 'amount' => '15000' ) );
		wp_set_current_user( 0 );
		$req = new \WP_REST_Request( 'GET', '/wplm/v1/offers/quote' );
		$req->set_query_params(
			array(
				'package_id' => $this->package( 'Monthly' )->id,
				'extras'     => array( 'module:factory' => 1, 'module:pos' => 1 ),
			)
		);
		$q = rest_do_request( $req )->get_data();
		$this->assertSame( 53000.0, $q['list_first'] );
		$this->assertSame( 38000.0, $q['first'] );
		$this->assertSame( array( 1075.0, 1075.0 ), $q['extras'] );
		$this->assertSame( 'Ramazan Offer', $q['offer']['name'] );

		$this->cart( 'Monthly', 0, array( 'wplm_extras' => array( 'module:factory' => '1', 'module:pos' => '1' ) ) );
		$this->assertEqualsWithDelta( $q['first'], (float) WC()->cart->get_total( 'edit' ), 0.001, 'The cart charges what the quote said.' );

		$bad = new \WP_REST_Request( 'GET', '/wplm/v1/offers/quote' );
		$bad->set_query_params( array( 'package_id' => 999999 ) );
		$this->assertSame( 404, rest_do_request( $bad )->get_status() );
	}

	/** Create an order over the WooCommerce REST API, as a selling site's server does. */
	private function rest_order( string $package, array $line_meta = array(), ?float $total = null, array $more = array() ): \WP_REST_Response {
		wp_set_current_user( $this->admin );
		$pkg  = $this->package( $package );
		$meta = array( array( 'key' => '_wplm_package_id', 'value' => (string) $pkg->id ) );
		foreach ( $line_meta as $k => $v ) {
			$meta[] = array( 'key' => $k, 'value' => (string) $v );
		}
		$list = $pkg->is_recurring() ? (float) $pkg->signup_fee + ( $pkg->trial_days > 0 ? 0 : (float) $pkg->price ) : (float) $pkg->price;
		$req  = new \WP_REST_Request( 'POST', '/wc/v3/orders' );
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_body(
			(string) wp_json_encode(
				$more + array(
					'customer_id'    => $this->create_customer(),
					'payment_method' => 'bacs',
					'status'         => 'on-hold',
					'billing'        => array( 'email' => 'buyer@example.org' ),
					'line_items'     => array(
						array(
							'product_id' => $this->product->get_id(),
							'quantity'   => 1,
							'subtotal'   => (string) ( $total ?? $list ),
							'total'      => (string) ( $total ?? $list ),
							'meta_data'  => $meta,
						),
					),
				)
			)
		);
		return rest_do_request( $req );
	}

	public function test_an_order_placed_over_the_rest_api_gets_the_offer_and_renews_at_it(): void {
		$offer = $this->offer();
		$res   = $this->rest_order( 'Yearly', array( '_wplm_offer_seen' => $offer->id ) );
		$this->assertSame( 201, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$order = wc_get_order( (int) $res->get_data()['id'] );
		$this->assertEqualsWithDelta( 35000.0, (float) $order->get_total(), 0.001, 'Sent at list price, sold at the offer.' );
		$this->assertEqualsWithDelta( 15000.0, (float) $order->get_discount_total(), 0.001 );
		$item = $this->line( $order );
		$this->assertSame( (string) $offer->id, (string) $item->get_meta( OfferService::META_ID ) );
		$this->assertSame( '', (string) $item->get_meta( '_wplm_offer_seen' ), 'Not kept.' );
		$this->make( OfferRepository::class )->flush();
		$this->assertSame( 1, $this->make( OfferRepository::class )->find( $offer->id )->uses );
		$this->assertSame( 'List price:', $order->get_order_item_totals()['cart_subtotal']['label'] );
		$this->assertEqualsWithDelta( 35000.0, $this->subscription( $this->complete( $order ) )->recurring_total, 0.001, 'Renews at the offer price.' );
	}

	public function test_a_rest_order_with_add_ons_sells_and_renews_each_part_at_its_offer_price(): void {
		$this->offer_extras();
		$offer = $this->offer();
		// The add-ons snapshot a selling site sends is the one the shop writes on a checkout line.
		$this->cart( 'Monthly', 0, array( 'wplm_extras' => array( 'module:factory' => '1', 'module:pos' => '1' ) ) );
		$model    = $this->line( $this->checkout() );
		$snapshot = (string) $model->get_meta( '_wplm_extras' );
		$this->assertNotSame( '', $snapshot );

		$res = $this->rest_order(
			'Monthly',
			array(
				'_wplm_plan_id'      => (int) $model->get_meta( '_wplm_plan_id' ),
				'_wplm_extras'       => $snapshot,
				'_wplm_extras_total' => (string) $model->get_meta( '_wplm_extras_total' ),
				'_wplm_offer_seen'   => $offer->id,
			),
			53000.0
		);
		$this->assertSame( 201, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$order = wc_get_order( (int) $res->get_data()['id'] );
		$this->assertEqualsWithDelta( 37100.0, (float) $order->get_total(), 0.001, '35,000 + 1,050 + 1,050.' );
		$sub = $this->subscription( $this->complete( $order ) );
		$this->assertEqualsWithDelta( 37100.0, $sub->recurring_total, 0.001 );
		$totals = array_map( static fn( $i ) => round( $i->line_total, 2 ), $this->subscription_items( $sub->id ) );
		sort( $totals );
		$this->assertSame( array( 1050.0, 1050.0, 35000.0 ), $totals, 'Each add-on renews at its offer price.' );
		$this->assertEqualsWithDelta( 37100.0, $this->renewal_total( $sub ), 0.001 );
	}

	public function test_a_rest_order_seeing_a_live_offer_that_does_not_price_its_line_sells_at_list(): void {
		// An offer on Yearly only: a Monthly line sent with it (the site sends the shown offer on every
		// line) is not refused, it sells at list.
		$yearly = $this->offer(
			array(
				'plan_ids'    => array(),
				'package_ids' => array( $this->package( 'Yearly' )->id ),
			)
		);
		$res    = $this->rest_order( 'Monthly', array( '_wplm_offer_seen' => $yearly->id ) );
		$this->assertSame( 201, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$this->assertEqualsWithDelta( 50000.0, (float) wc_get_order( (int) $res->get_data()['id'] )->get_total(), 0.001 );
		$this->service()->end_now( $yearly->id );

		// A 6,000 fixed offer would make a 5,000 licence free, so it does not price it: list, not refused.
		$this->now = self::T + 2 * DAY_IN_SECONDS;
		$fixed     = $this->offer(
			array(
				'discount_type' => 'fixed',
				'amount'        => '6000',
				'starts_at'     => $this->local( $this->now - 60 ),
				'ends_at'       => $this->local( $this->now + DAY_IN_SECONDS ),
			)
		);
		$res       = $this->rest_order( 'Yearly with fee', array( '_wplm_offer_seen' => $fixed->id ) );
		$this->assertSame( 201, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$this->assertEqualsWithDelta( 7000.0, (float) wc_get_order( (int) $res->get_data()['id'] )->get_total(), 0.001, '2,000 fee + 5,000 at list.' );
	}

	public function test_a_refused_rest_order_leaves_no_offer_total_behind(): void {
		$yearly  = $this->offer(
			array(
				'plan_ids'    => array(),
				'package_ids' => array( $this->package( 'Yearly' )->id ),
			)
		);
		$monthly = $this->offer(
			array(
				'name'        => 'Year-end Offer',
				'plan_ids'    => array(),
				'package_ids' => array( $this->package( 'Monthly' )->id ),
			)
		);
		$this->service()->end_now( $monthly->id );
		wp_set_current_user( $this->admin );
		$line = fn( string $name, array $meta ) => array(
			'product_id' => $this->product->get_id(),
			'quantity'   => 1,
			'subtotal'   => '50000',
			'total'      => '50000',
			'meta_data'  => array_merge( array( array( 'key' => '_wplm_package_id', 'value' => (string) $this->package( $name )->id ) ), $meta ),
		);
		$req = new \WP_REST_Request( 'POST', '/wc/v3/orders' );
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_body(
			(string) wp_json_encode(
				array(
					'customer_id'    => $this->create_customer(),
					'payment_method' => 'bacs',
					'billing'        => array( 'email' => 'buyer@example.org' ),
					'line_items'     => array(
						$line( 'Yearly', array() ), // Sold at the Yearly offer first ...
						$line( 'Monthly', array( array( 'key' => '_wplm_offer_seen', 'value' => (string) $monthly->id ) ) ), // ... then refused.
					),
				)
			)
		);
		$this->assertSame( 409, rest_do_request( $req )->get_status() );
		$lines = new \ReflectionProperty( OfferCheckout::class, 'rest_lines' );
		$lines->setAccessible( true );
		$this->assertSame( array(), $lines->getValue(), 'Nothing kept for the next order.' );
		unset( $yearly );
	}

	public function test_a_rest_order_for_an_offer_that_has_ended_is_refused_and_nothing_is_created(): void {
		$offer     = $this->offer();
		$this->now = $offer->ends_ts();
		$before    = count( wc_get_orders( array( 'limit' => -1, 'return' => 'ids' ) ) );
		$res       = $this->rest_order( 'Yearly', array( '_wplm_offer_seen' => $offer->id ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'wplm_offer_ended', $res->get_data()['code'] );
		$this->assertStringContainsString( 'The Ramazan Offer has ended', $res->get_data()['message'] );
		$this->assertSame( $before, count( wc_get_orders( array( 'limit' => -1, 'return' => 'ids' ) ) ), 'No order.' );

		$plain = $this->rest_order( 'Yearly' );
		$this->assertSame( 201, $plain->get_status(), 'Without a seen offer: list price.' );
		$this->assertEqualsWithDelta( 50000.0, (float) wc_get_order( (int) $plain->get_data()['id'] )->get_total(), 0.001 );
	}

	public function test_a_rest_order_at_its_own_price_is_left_and_a_coupon_never_combines_with_the_offer(): void {
		$offer = $this->offer();
		$own = $this->rest_order( 'Yearly', array(), 20000.0 );
		$this->assertEqualsWithDelta( 20000.0, (float) wc_get_order( (int) $own->get_data()['id'] )->get_total(), 0.001, 'A negotiated price is left as sent.' );
		$this->assertSame( '', (string) $this->line( wc_get_order( (int) $own->get_data()['id'] ) )->get_meta( OfferService::META_ID ) );

		$this->coupon( 'save10', 'percent', 10 );
		$coupon = $this->rest_order( 'Yearly', array(), null, array( 'coupon_lines' => array( array( 'code' => 'save10' ) ) ) );
		$this->assertSame( 201, $coupon->get_status(), (string) wp_json_encode( $coupon->get_data() ) );
		$order = wc_get_order( (int) $coupon->get_data()['id'] );
		$this->assertSame( (string) $offer->id, (string) $this->line( $order )->get_meta( OfferService::META_ID ), 'The offer costs less over three years: it wins.' );
		$this->assertEqualsWithDelta( 35000.0, (float) $order->get_total(), 0.001, 'Never both.' );

		$this->coupon( 'save95', 'percent', 95 );
		$big   = $this->rest_order( 'Yearly', array( '_wplm_offer_seen' => $offer->id ), null, array( 'coupon_lines' => array( array( 'code' => 'save95' ) ) ) );
		$this->assertSame( 201, $big->get_status(), (string) wp_json_encode( $big->get_data() ) );
		$order = wc_get_order( (int) $big->get_data()['id'] );
		$this->assertSame( '', (string) $this->line( $order )->get_meta( OfferService::META_ID ), 'The coupon costs less over three years: no offer.' );
		$this->assertEqualsWithDelta( 2500.0, (float) $order->get_total(), 0.001, 'Coupon on the list price.' );
	}

	/** Package extras: two monthly modules on a recurring licence type. */
	private function offer_extras(): void {
		add_filter(
			'wplm_package_extras',
			static function ( $offers, $ctx ) {
				if ( 'lifetime' === $ctx['billing'] ) {
					return $offers;
				}
				foreach ( array( 'factory' => 'Factory', 'pos' => 'POS' ) as $code => $label ) {
					$offers[] = array(
						'id'         => 'module:' . $code,
						'label'      => $label,
						'group'      => 'module',
						'unit_price' => 1500,
						'recurring'  => null,
						'max_qty'    => 1,
						'lines'      => array(
							array(
								'kind' => 'module',
								'code' => $code,
								'qty'  => 1,
							),
						),
					);
				}
				return $offers;
			},
			10,
			2
		);
	}

	/** The AgreedAmount instance the plugin registered. */
	private function agreed_amount(): AgreedAmount {
		global $wp_filter;
		foreach ( $wp_filter['woocommerce_process_shop_order_meta']->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof AgreedAmount ) {
					return $callback['function'][0];
				}
			}
		}
		$this->fail( 'AgreedAmount is not registered.' );
	}
}
