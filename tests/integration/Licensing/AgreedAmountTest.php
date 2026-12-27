<?php
/**
 * Agreed amount (an order's licences sold below list price) and amount received, on the order screen.
 *
 * @package WPLM\Tests
 */

namespace WPLM\Tests\Integration\Licensing;

use WPLM\Integrations\WooCommerce\AgreedAmount;
use WPLM\Integrations\WooCommerce\SelfServiceRenewal;
use WPLM\Models\Package;
use WPLM\Models\Plan;
use WPLM\Services\PlanService;
use WPLM\Services\Subscriptions\RenewalProcessor;
use WPLM\Tests\TestCase;

/**
 * Everything is driven through WooCommerce's own order-screen save: its items save (10), this
 * feature (35) and its order-data save (40, which sets the status and so sends the Completed email),
 * on the same `woocommerce_process_shop_order_meta` action WooCommerce fires.
 */
class AgreedAmountTest extends TestCase {

	/** @var array{plan_id:int, packages:Package[]} */
	private array $plan;

	private \WC_Product_Simple $product;

	private int $admin;

	/** @var array[] What wp_mail() was asked to send (to, subject, message, …). */
	private array $mails = array();

	/** @var array<int, float> Order totals the Completed email's own order object carried, by order id. */
	private array $emailed_totals = array();

	public function set_up(): void {
		parent::set_up();
		update_option( 'woocommerce_currency', 'PKR' );
		update_option( 'woocommerce_price_num_decimals', '0' );
		update_option( 'woocommerce_calc_taxes', 'no' );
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
			),
			array(
				'name'    => 'Acme Office',
				'profile' => 'acme-office',
			)
		);
		$this->product = $this->create_plan_product( $this->plan['plan_id'] );
		$this->admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		$this->clear_errors(); // WooCommerce keeps screen errors in a static.
		reset_phpmailer_instance();
		// WooCommerce's emails hook themselves in once per request, when the mailer is first made; the
		// suite restores hooks after every test. Hook them in again, as the mailer does.
		if ( ! has_action( 'woocommerce_email_order_details', array( WC()->mailer(), 'order_details' ) ) ) {
			WC()->mailer()->__construct();
		}
		add_filter(
			'wp_mail',
			function ( $args ) {
				$this->mails[] = $args;
				return $args;
			}
		);
		// What WooCommerce's Completed email (priority 10) is handed: the order object it renders.
		add_action(
			'woocommerce_order_status_completed',
			function ( $order_id, $order = null ) {
				if ( $order instanceof \WC_Order ) {
					$this->emailed_totals[ (int) $order_id ] = (float) $order->get_total();
				}
			},
			10,
			2
		);
	}

	public function tear_down(): void {
		$_POST = array();
		remove_all_filters( 'wplm_package_extras' );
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

	/** An order for one package, as checkout leaves it for a bank transfer: on-hold, not fulfilled. */
	private function order_for( string $package, int $qty = 1 ): \WC_Order {
		$customer = $this->create_customer();
		$order    = wc_create_order( array( 'customer_id' => $customer ) );
		$item_id  = $order->add_product( $this->product, $qty );
		$item     = $order->get_item( $item_id );
		$pkg      = $this->package( $package );
		$item->add_meta_data( '_wplm_package_id', $pkg->id, true );
		$item->add_meta_data( '_wplm_plan_id', $this->plan['plan_id'], true );
		// Priced as the cart prices it: the first payment (sign-up fee + price, or the fee alone in a trial).
		$first = $pkg->is_recurring() ? $pkg->signup_fee + ( $pkg->trial_days > 0 ? 0 : $pkg->price ) : $pkg->price;
		$item->set_subtotal( (string) ( $first * $qty ) );
		$item->set_total( (string) ( $first * $qty ) );
		$item->save();
		$order->set_payment_method( 'bacs' );
		$order->set_billing_email( 'customer' . $customer . '@example.org' );
		$order->calculate_totals();
		$order->save();
		$order->update_status( 'on-hold' );
		return wc_get_order( $order->get_id() );
	}

	private function line( \WC_Order $order ): \WC_Order_Item_Product {
		$order = wc_get_order( $order->get_id() );
		$items = array_values( $order->get_items() );
		return $items[0];
	}

	/**
	 * Save the order screen as WooCommerce does: the posted form, then `woocommerce_process_shop_order_meta`
	 * with WooCommerce's items save (10) and order-data save (40) beside this feature's (35).
	 *
	 * @param \WC_Order   $order  The order.
	 * @param array       $fields Posted fields (wplm_agreed_total, wplm_amount_received).
	 * @param string|null $status Status chosen on the screen (default: unchanged).
	 * @return \WC_Order The order read again.
	 */
	private function save_screen( \WC_Order $order, array $fields, ?string $status = null ): \WC_Order {
		$order = wc_get_order( $order->get_id() );
		$items = array();
		foreach ( $order->get_items() as $id => $item ) {
			// The items table posts every line's current totals back (hidden inputs).
			$items['order_item_id'][]      = $id;
			$items['order_item_qty'][ $id ] = $item->get_quantity();
			$items['line_total'][ $id ]     = $item->get_total();
			$items['line_subtotal'][ $id ]  = $item->get_subtotal();
		}
		$_POST = array_merge(
			$items,
			array(
				AgreedAmount::NONCE => wp_create_nonce( AgreedAmount::NONCE ),
				'order_status'      => 'wc-' . ( $status ?? $order->get_status() ),
				'_payment_method'   => $order->get_payment_method(),
				'customer_user'     => (string) $order->get_customer_id(),
			),
			$fields
		);
		add_action( 'woocommerce_process_shop_order_meta', 'WC_Meta_Box_Order_Items::save', 10 );
		add_action( 'woocommerce_process_shop_order_meta', 'WC_Meta_Box_Order_Data::save', 40 );
		do_action( 'woocommerce_process_shop_order_meta', $order->get_id(), $order );
		remove_action( 'woocommerce_process_shop_order_meta', 'WC_Meta_Box_Order_Items::save', 10 );
		remove_action( 'woocommerce_process_shop_order_meta', 'WC_Meta_Box_Order_Data::save', 40 );
		$_POST = array();
		return wc_get_order( $order->get_id() );
	}

	/** The registered feature (the one the save above runs). */
	private function feature(): AgreedAmount {
		foreach ( $GLOBALS['wp_filter']['woocommerce_process_shop_order_meta']->callbacks[35] ?? array() as $callback ) {
			if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof AgreedAmount ) {
				return $callback['function'][0];
			}
		}
		$this->fail( 'AgreedAmount is not registered at 35.' );
	}

	private function agreed( \WC_Order $order, string $amount, array $more = array(), ?string $status = null ): \WC_Order {
		return $this->save_screen( $order, array( AgreedAmount::FIELD => $amount ) + $more, $status );
	}

	private function notes( \WC_Order $order ): string {
		return implode( "\n", wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ) );
	}

	private function subscription_items( int $subscription_id ): array {
		return $this->make( \WPLM\Repositories\SubscriptionRepository::class )->get_items( $subscription_id );
	}

	/** The Completed email sent to the customer, as text (from wp_mail, before MIME encoding), or ''. */
	private function completed_email(): string {
		foreach ( $this->mails as $mail ) {
			if ( false !== stripos( (string) $mail['subject'], 'complete' ) ) {
				return html_entity_decode( wp_strip_all_tags( (string) $mail['message'] ), ENT_QUOTES, 'UTF-8' );
			}
		}
		return '';
	}

	private function money( float $amount ): string {
		return AgreedAmount::money( $amount, 'PKR' );
	}

	private function errors(): array {
		$property = new \ReflectionProperty( \WC_Admin_Meta_Boxes::class, 'meta_box_errors' );
		$property->setAccessible( true );
		return (array) $property->getValue();
	}

	private function clear_errors(): void {
		$property = new \ReflectionProperty( \WC_Admin_Meta_Boxes::class, 'meta_box_errors' );
		$property->setAccessible( true );
		$property->setValue( null, array() );
	}

	// ---------------------------------------------------------------------------------------------
	// Agreed amount: the order, the email, the licence
	// ---------------------------------------------------------------------------------------------

	public function test_an_agreed_amount_saved_with_completed_shows_as_a_discount_and_the_completed_email_carries_it(): void {
		$order = $this->order_for( 'Lifetime' );
		$order = $this->agreed( $order, '20,000', array(), 'completed' );

		$this->assertSame( 'completed', $order->get_status() );
		$item = $this->line( $order );
		$this->assertEqualsWithDelta( 50000.0, (float) $item->get_subtotal(), 0.001, 'The line keeps its list price as its subtotal.' );
		$this->assertEqualsWithDelta( 20000.0, (float) $item->get_total(), 0.001, 'Its total is the agreed amount.' );
		$this->assertEqualsWithDelta( 30000.0, (float) $order->get_discount_total(), 0.001, 'WooCommerce shows the difference as a discount.' );
		$this->assertEqualsWithDelta( 20000.0, (float) $order->get_total(), 0.001 );
		$this->assertSame( '20000', (string) $item->get_meta( AgreedAmount::AMOUNT_META ) );

		// The licence went out on the same save.
		$this->assertNotSame( '', (string) $item->get_meta( '_wplm_license_ids' ) );
		$this->assertSame( '1', (string) $order->get_meta( '_wplm_plan_fulfilled' ) );

		// The Completed email rendered the new totals: its own order object, and the mail itself.
		$this->assertEqualsWithDelta( 20000.0, $this->emailed_totals[ $order->get_id() ] ?? -1.0, 0.001, 'The email was handed an order with the agreed total.' );
		$email = $this->completed_email();
		$this->assertNotSame( '', $email, 'The Completed email was sent.' );
		$this->assertStringContainsString( $this->money( 50000 ), $email, 'Subtotal: list price.' );
		$this->assertStringContainsString( $this->money( 30000 ), $email, 'Discount.' );
		$this->assertMatchesRegularExpression( '/Total:\s*' . preg_quote( $this->money( 20000 ), '/' ) . '/u', $email );

		$this->assertSame( '20000', (string) $order->get_meta( AgreedAmount::ORDER_META ) );
		$this->assertStringContainsString( 'Agreed amount ' . $this->money( 20000 ) . ' for the licences and add-ons (list ' . $this->money( 50000 ) . ').', $this->notes( $order ) );
		$this->assertStringContainsString( 'The licence is paid once.', $this->notes( $order ), 'A lifetime licence is paid once.' );
	}

	public function test_a_monthly_licence_sold_at_an_agreed_amount_bills_it_on_its_subscription_and_every_renewal(): void {
		$order = $this->order_for( 'Monthly' );
		$order = $this->agreed( $order, '20000' );
		$this->assertSame( 'on-hold', $order->get_status(), 'Saved before completion.' );
		$order->update_status( 'completed' ); // Completed later, from the orders list.

		$item   = $this->line( $order );
		$sub_id = (int) $item->get_meta( '_wplm_subscription_id' );
		$this->assertGreaterThan( 0, $sub_id );
		$sub = $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( $sub_id );
		$this->assertEqualsWithDelta( 20000.0, $sub->recurring_total, 0.001, 'The subscription bills the agreed amount.' );
		$sub_items = $this->subscription_items( $sub_id );
		$this->assertCount( 1, $sub_items );
		$this->assertEqualsWithDelta( 20000.0, $sub_items[0]->line_total, 0.001, 'Its item too (add-ons re-derive the total from items).' );
		$this->assertEqualsWithDelta( 20000.0, $this->emailed_totals[ $order->get_id() ] ?? -1.0, 0.001 );

		// The renewal invoice and the card charge both bill the agreed amount.
		$renewal = $this->make( SelfServiceRenewal::class )->create_renewal_order_object( $sub_id );
		$this->assertInstanceOf( \WC_Order::class, $renewal );
		$this->assertEqualsWithDelta( 20000.0, (float) $renewal->get_total(), 0.001, 'The renewal invoice is the agreed amount.' );
		$processor = $this->make( RenewalProcessor::class );
		$this->assertEqualsWithDelta( 20000.0, $processor->renewal_amount( $sub, $processor->items_paid_ahead( $sub ) ), 0.001 );
		$this->assertStringContainsString( 'Renews at ' . $this->money( 20000 ) . ', every month.', $this->notes( $order ) );
	}

	public function test_a_sign_up_fee_is_waived_and_the_cap_is_the_price_per_period(): void {
		$order = $this->order_for( 'Yearly with fee' );
		$order = $this->agreed( $order, '6000' ); // Above 5,000 a year, below the 7,000 first payment.
		$this->assertSame( '', (string) $this->line( $order )->get_meta( AgreedAmount::AMOUNT_META ), 'Refused: a renewal would cost more than list.' );
		$this->assertStringContainsString( 'per billing period (' . $this->money( 5000 ) . '); sign-up fees are waived', implode( ' ', $this->errors() ) );
		$this->clear_errors();

		$order = $this->agreed( $order, '4000', array(), 'completed' );
		$item  = $this->line( $order );
		$this->assertEqualsWithDelta( 7000.0, (float) $item->get_subtotal(), 0.001, 'Subtotal: the list first payment, fee included.' );
		$this->assertEqualsWithDelta( 4000.0, (float) $order->get_total(), 0.001, 'The customer pays the agreed amount now.' );
		$sub = $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( (int) $item->get_meta( '_wplm_subscription_id' ) );
		$this->assertEqualsWithDelta( 4000.0, $sub->recurring_total, 0.001, 'And every year.' );
		$this->assertEqualsWithDelta( 0.0, $sub->signup_fee, 0.001, 'The sign-up fee is waived.' );
		$this->assertStringContainsString( 'The sign-up fee is waived.', $this->notes( $order ) );
	}

	public function test_a_blank_field_keeps_list_price_and_clearing_goes_back_to_it(): void {
		$order = $this->order_for( 'Monthly' );
		$order = $this->agreed( $order, '', array(), 'completed' );
		$item  = $this->line( $order );
		$this->assertSame( '', (string) $item->get_meta( AgreedAmount::AMOUNT_META ) );
		$sub = $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( (int) $item->get_meta( '_wplm_subscription_id' ) );
		$this->assertEqualsWithDelta( 50000.0, $sub->recurring_total, 0.001, 'List price, as before.' );
		$this->assertStringNotContainsString( 'Agreed amount', $this->notes( $order ) );

		// Set, then cleared before completion: back to list price.
		$order = $this->order_for( 'Lifetime' );
		$order = $this->agreed( $order, '20000' );
		$order = $this->agreed( $order, '' );
		$item  = $this->line( $order );
		$this->assertSame( '', (string) $item->get_meta( AgreedAmount::AMOUNT_META ) );
		$this->assertSame( '', (string) $item->get_meta( AgreedAmount::PRICE_META ) );
		$this->assertSame( '', (string) $order->get_meta( AgreedAmount::ORDER_META ) );
		$this->assertEqualsWithDelta( 50000.0, (float) $item->get_total(), 0.001 );
		$this->assertEqualsWithDelta( 50000.0, (float) $order->get_total(), 0.001 );
		$this->assertStringContainsString( 'agreed amount removed', $this->notes( $order ) );

		// Not posted at all (the field was not on the form): unchanged.
		$order = $this->agreed( $order, '20000' );
		$order = $this->save_screen( $order, array() );
		$this->assertSame( '20000', (string) $this->line( $order )->get_meta( AgreedAmount::AMOUNT_META ) );
	}

	public function test_invalid_amounts_are_refused_save_nothing_and_keep_the_order_from_completing(): void {
		$order = $this->order_for( 'Monthly' );
		foreach ( array( '-1', 'abc', '50001', '0' ) as $bad ) {
			$this->clear_errors();
			$order = $this->agreed( $order, $bad, array(), 'completed' );
			$this->assertSame( 'on-hold', $order->get_status(), "{$bad}: not completed." );
			$this->assertSame( '', (string) $this->line( $order )->get_meta( '_wplm_license_ids' ), "{$bad}: no licence at list price." );
			$this->assertSame( '', (string) $this->line( $order )->get_meta( AgreedAmount::AMOUNT_META ), "{$bad}: nothing saved." );
			$this->assertNotSame( array(), $this->errors(), "{$bad}: the screen says why." );
			$this->assertStringContainsString( 'was not marked Completed', implode( ' ', $this->errors() ) );
		}
		$this->assertStringContainsString( 'free', implode( ' ', $this->errors() ), 'A monthly licence may not be agreed at 0.' );

		// The list price itself, and 0 for a lifetime licence, are fine.
		$this->clear_errors();
		$order = $this->agreed( $order, '50000' );
		$this->assertSame( array(), $this->errors() );
		$life = $this->agreed( $this->order_for( 'Lifetime' ), '0', array(), 'completed' );
		$this->assertSame( array(), $this->errors() );
		$this->assertSame( 'completed', $life->get_status() );
		$this->assertEqualsWithDelta( 0.0, (float) $life->get_total(), 0.001 );
		$this->assertNotSame( '', (string) $this->line( $life )->get_meta( '_wplm_license_ids' ) );
	}

	public function test_the_agreed_amount_is_locked_once_the_licence_is_issued(): void {
		$order = $this->agreed( $this->order_for( 'Monthly' ), '20000', array(), 'completed' );
		$item  = $this->line( $order );
		$sub   = (int) $item->get_meta( '_wplm_subscription_id' );

		$order = $this->agreed( $order, '10000' );
		$this->assertSame( '20000', (string) $this->line( $order )->get_meta( AgreedAmount::AMOUNT_META ), 'A posted value is ignored.' );
		$order = $this->agreed( $order, '' );
		$this->assertSame( '20000', (string) $order->get_meta( AgreedAmount::ORDER_META ), 'A posted blank too.' );
		$this->assertStringNotContainsString( 'agreed amount removed', $this->notes( $order ) );
		$this->assertEqualsWithDelta( 20000.0, (float) $order->get_total(), 0.001 );
		$this->assertEqualsWithDelta( 20000.0, $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( $sub )->recurring_total, 0.001 );

		ob_start();
		$this->feature()->render_item( $item->get_id(), $this->line( $order ), null );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Locked: the licence is issued.', $html );
		ob_start();
		$this->feature()->render_totals( $order->get_id() );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Locked: the licence is issued.', $html );
		$this->assertStringNotContainsString( 'name="wplm_agreed_total"', $html, 'Read-only.' );

		ob_start();
		$this->feature()->render_totals( $this->order_for( 'Monthly' )->get_id() );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'name="wplm_agreed_total"', $html, 'Before fulfilment: one field for the whole order.' );
		$this->assertStringContainsString( 'Agreed amount for licences and add-ons (what the customer pays for them)', $html );
		$this->assertStringContainsString( 'Leave blank for list price. Other lines and shipping are added on top.', $html );
	}

	public function test_lines_that_cannot_take_an_agreed_amount_say_why(): void {
		$trial = $this->order_for( 'Monthly with trial' );
		ob_start();
		$this->feature()->render_item( $this->line( $trial )->get_id(), $this->line( $trial ), null );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'not available for this order, because its licence type starts with a free trial', $html );
		ob_start();
		$this->feature()->render_totals( $trial->get_id() );
		$html = html_entity_decode( ob_get_clean(), ENT_QUOTES, 'UTF-8' );
		$this->assertStringContainsString( 'Not available: "Licensed product": its licence type starts with a free trial', $html );
		$this->assertStringNotContainsString( 'name="wplm_agreed_total"', $html );
		$this->agreed( $trial, '1000' );
		$this->assertStringContainsString( 'free trial', implode( ' ', $this->errors() ) );
		$this->clear_errors();

		$two = $this->order_for( 'Lifetime', 2 );
		$this->agreed( $two, '1000' );
		$this->assertStringContainsString( 'quantity is not 1', implode( ' ', $this->errors() ) );
		$this->assertSame( '', (string) $this->line( $two )->get_meta( AgreedAmount::AMOUNT_META ) );
	}

	public function test_fulfilment_trusts_no_price_stored_on_the_line(): void {
		$order = $this->agreed( $this->order_for( 'Monthly' ), '20000' );
		$item  = $this->line( $order );
		$item->update_meta_data( AgreedAmount::PRICE_META, '0' ); // Written by hand, or by other code.
		$item->save();

		wc_get_order( $order->get_id() )->update_status( 'completed' );
		$order = wc_get_order( $order->get_id() );
		$sub   = $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( (int) $this->line( $order )->get_meta( '_wplm_subscription_id' ) );
		$this->assertEqualsWithDelta( 20000.0, $sub->recurring_total, 0.001, 'The share is worked out again from the agreed amount, not read from the line.' );

		// Anything but the order screen's save writing the agreed amount (the order meta, or the saved
		// split, which is signed): nothing is issued until it is saved again there.
		$order = $this->agreed( $this->order_for( 'Monthly' ), '20000' );
		$order->update_meta_data( AgreedAmount::ORDER_META, '100' );
		$order->save();
		$order->update_status( 'completed' );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( -1.0, $this->sub_total( $order ), 'The order meta changed by hand: no licence.' );
		$this->assertSame( '', (string) $order->get_meta( '_wplm_plan_fulfilled' ), 'Retryable.' );
		$this->assertStringContainsString( 'must be saved again on the order screen', $this->notes( $order ) );

		$order = $this->agreed( $this->order_for( 'Monthly' ), '20000' );
		$split = json_decode( (string) $order->get_meta( AgreedAmount::SPLIT_META ), true );
		$split['lines'][ (string) $this->line( $order )->get_id() ]['shares']['licence'] = 1;
		$order->update_meta_data( AgreedAmount::SPLIT_META, wp_json_encode( $split ) );
		$order->save();
		$order->update_status( 'completed' );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( -1.0, $this->sub_total( $order ), 'The saved split changed: its signature fails, no licence.' );
		$this->assertStringContainsString( 'must be saved again on the order screen', $this->notes( $order ) );
	}

	public function test_after_the_sites_security_keys_change_nothing_is_issued_until_the_amount_is_saved_again(): void {
		$order = $this->agreed( $this->order_for( 'Monthly' ), '20000' );
		add_filter( 'salt', static fn( $salt ) => $salt . '-rotated' ); // A host move, a security plugin, a staging push.
		wc_get_order( $order->get_id() )->update_status( 'completed' );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( -1.0, $this->sub_total( $order ), 'Not at list price while the order charges 20,000.' );
		$this->assertStringContainsString( 'must be saved again on the order screen', $this->notes( $order ) );

		// Saved again (same amount): signed with the new keys, then completed.
		$order->update_status( 'on-hold' );
		$order = $this->agreed( wc_get_order( $order->get_id() ), '20000', array(), 'completed' );
		$this->assertSame( array(), $this->errors() );
		$this->assertSame( 'completed', $order->get_status() );
		$this->assertEqualsWithDelta( 20000.0, $this->sub_total( $order ), 0.001 );
		remove_all_filters( 'salt' );
	}

	public function test_after_the_keys_change_a_partly_issued_order_keeps_its_issued_shares_on_a_resave(): void {
		$order = $this->two_line_order();
		$order = $this->agreed( $order, '40000' );
		$this->fail_monthly_generator( true );
		wc_get_order( $order->get_id() )->update_status( 'completed' );
		$order = wc_get_order( $order->get_id() );
		$order->update_status( 'on-hold' );
		add_filter( 'salt', static fn( $salt ) => $salt . '-rotated' );

		// Re-saved at 40,000: the issued lifetime line's 20,000 is read back from the line, not dropped.
		$order = $this->agreed( wc_get_order( $order->get_id() ), '40000' );
		$this->assertSame( array(), $this->errors() );
		$items = array_values( $order->get_items() );
		$this->assertSame( '20000', (string) $items[1]->get_meta( AgreedAmount::PRICE_META ), 'The monthly line: the other 20,000, not all 40,000.' );
		$this->assertEqualsWithDelta( 40000.0, (float) $order->get_total(), 0.001 );

		$this->fail_monthly_generator( false );
		wc_get_order( $order->get_id() )->update_status( 'completed' );
		$items = array_values( wc_get_order( $order->get_id() )->get_items() );
		$sub   = $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( (int) $items[1]->get_meta( '_wplm_subscription_id' ) );
		$this->assertEqualsWithDelta( 20000.0, $sub->recurring_total, 0.001 );
		remove_all_filters( 'salt' );
	}

	public function test_after_the_keys_change_an_issued_share_that_cannot_be_confirmed_refuses_the_save(): void {
		// The recorded shares no longer what the line charged (both moved), or no longer adding up.
		$tampers = array(
			'charged' => array(
				AgreedAmount::PRICE_META  => '5000',
				AgreedAmount::AMOUNT_META => '5000',
			),
			'sum'     => array( AgreedAmount::AMOUNT_META => '5000' ),
		);
		foreach ( $tampers as $case => $meta ) {
			$order = $this->agreed( $this->two_line_order(), '40000' );
			$this->fail_monthly_generator( true );
			wc_get_order( $order->get_id() )->update_status( 'completed' );
			$order = wc_get_order( $order->get_id() );
			$order->update_status( 'on-hold' );
			$items = array_values( $order->get_items() );
			foreach ( $meta as $key => $value ) {
				$items[0]->update_meta_data( $key, $value );
			}
			$items[0]->save();
			add_filter( 'salt', static fn( $salt ) => $salt . '-rotated' );
			$this->clear_errors();

			$order = $this->agreed( wc_get_order( $order->get_id() ), '40000' );
			$this->assertStringContainsString( 'cannot be confirmed', implode( ' ', $this->errors() ), "{$case}: refused." );
			$items = array_values( $order->get_items() );
			$this->assertSame( '20000', (string) $items[1]->get_meta( AgreedAmount::PRICE_META ), "{$case}: nothing changed." );
			$this->clear_errors();
			$this->agreed( $order, '' );
			$this->assertStringContainsString( 'cannot be confirmed', implode( ' ', $this->errors() ), "{$case}: nor cleared." );
			remove_all_filters( 'salt' );
			$this->fail_monthly_generator( false );
		}
	}

	/** An order of two licence lines: Lifetime 50,000 then Monthly 50,000. */
	private function two_line_order(): \WC_Order {
		$order = $this->order_for( 'Lifetime' );
		$item  = $order->get_item( $order->add_product( $this->product, 1 ) );
		$item->add_meta_data( '_wplm_package_id', $this->package( 'Monthly' )->id, true );
		$item->add_meta_data( '_wplm_plan_id', $this->plan['plan_id'], true );
		$item->set_subtotal( '50000' );
		$item->set_total( '50000' );
		$item->save();
		$order = wc_get_order( $order->get_id() );
		$order->calculate_totals();
		return wc_get_order( $order->get_id() );
	}

	/** Make the monthly package's key generator missing (its line fails to issue), or put it back. */
	private function fail_monthly_generator( bool $fail ): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'wplm_packages', array( 'generator_id' => $fail ? 999999 : 0 ), array( 'id' => $this->package( 'Monthly' )->id ) );
		wp_cache_flush();
	}

	private function sub_total( \WC_Order $order ): float {
		$sub = $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( (int) $this->line( $order )->get_meta( '_wplm_subscription_id' ) );
		return $sub ? (float) $sub->recurring_total : -1.0;
	}

	public function test_a_shop_manager_writing_the_order_meta_through_the_hpos_custom_fields_box_gets_list_price(): void {
		$order = $this->order_for( 'Monthly' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$item = $this->line( $order );
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_item_id'  => array( $item->get_id() ),
				'order_item_qty' => array( $item->get_id() => 1 ),
				'line_subtotal'  => array( $item->get_id() => 50000 ),
				'line_total'     => array( $item->get_id() => 100 ),
			)
		);
		$_POST = array(
			'metakeyinput' => AgreedAmount::ORDER_META,
			'metavalue'    => '100',
		);
		( new \Automattic\WooCommerce\Internal\Admin\Orders\MetaBoxes\CustomMetaBox() )->handle_metadata_changes( wc_get_order( $order->get_id() ) );
		$_POST = array();
		wc_get_order( $order->get_id() )->update_status( 'completed' );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( -1.0, $this->sub_total( $order ), 'No signed split: nothing issued, never at 100.' );
		$this->assertStringContainsString( 'must be saved again on the order screen', $this->notes( $order ) );
	}

	private function coupon( string $code, float $amount ): void {
		$coupon = new \WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( $amount );
		$coupon->save();
	}

	public function test_a_coupon_added_after_the_agreed_amount_blocks_the_licence_until_it_is_cleared(): void {
		$this->coupon( 'later1000', 1000 );
		$order = $this->agreed( $this->order_for( 'Monthly' ), '20000' );
		$order = wc_get_order( $order->get_id() );
		$order->apply_coupon( 'later1000' ); // "Apply coupon" on the order screen.
		$order = wc_get_order( $order->get_id() );

		ob_start();
		$this->feature()->render_totals( $order->get_id() );
		$html = html_entity_decode( ob_get_clean(), ENT_QUOTES, 'UTF-8' );
		$this->assertStringContainsString( 'name="wplm_agreed_total"', $html, 'The field stays, so it can be cleared.' );
		$this->assertStringContainsString( 'the order has a coupon', $html );
		$this->assertStringContainsString( 'Clear the field to sell at list price', $html );
		ob_start();
		$this->feature()->render_item( $this->line( $order )->get_id(), $this->line( $order ), null );
		$this->assertStringContainsString( 'is still stored', html_entity_decode( ob_get_clean(), ENT_QUOTES, 'UTF-8' ) );

		// Saved with Completed, the amount posted back as it was: refused, not completed.
		$order = $this->agreed( $order, '20000', array(), 'completed' );
		$this->assertNotSame( 'completed', $order->get_status() );
		$this->assertStringContainsString( 'the order has a coupon', implode( ' ', $this->errors() ) );

		// Completed from the orders list instead: the licence is not issued at a price the order does not charge.
		$order->update_status( 'completed' );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', (string) $this->line( $order )->get_meta( '_wplm_license_ids' ) );
		$this->assertSame( 0, (int) $this->line( $order )->get_meta( '_wplm_subscription_id' ) );
		$this->assertStringContainsString( 'no longer matches its agreed amount', $this->notes( $order ) );
	}

	public function test_a_coupon_added_and_removed_again_reapplies_the_agreed_amount_on_save(): void {
		$this->coupon( 'gone500', 500 );
		$order = $this->agreed( $this->order_for( 'Monthly' ), '20000' );
		$order = wc_get_order( $order->get_id() );
		$order->apply_coupon( 'gone500' );
		$order = wc_get_order( $order->get_id() );
		$order->remove_coupon( 'gone500' );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 50000.0, (float) $order->get_total(), 0.001, 'WooCommerce put the line back at list.' );

		// Completed from the list as it is: refused.
		$listed = wc_get_order( $order->get_id() );
		$listed->update_status( 'completed' );
		$this->assertSame( '', (string) $this->line( $listed )->get_meta( '_wplm_license_ids' ) );
		$listed->update_status( 'on-hold' );
		$this->clear_errors();

		// Saved from the screen with the same amount posted back: the lines are put right, then completed.
		$order = $this->agreed( wc_get_order( $order->get_id() ), '20000', array(), 'completed' );
		$this->assertSame( array(), $this->errors() );
		$this->assertSame( 'completed', $order->get_status() );
		$this->assertEqualsWithDelta( 20000.0, (float) $order->get_total(), 0.001 );
		$this->assertEqualsWithDelta( 20000.0, $this->emailed_totals[ $order->get_id() ] ?? -1.0, 0.001 );
		$sub = $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( (int) $this->line( $order )->get_meta( '_wplm_subscription_id' ) );
		$this->assertEqualsWithDelta( 20000.0, $sub->recurring_total, 0.001 );
	}

	public function test_a_quantity_or_line_total_changed_after_the_agreed_amount_issues_nothing(): void {
		$order = $this->agreed( $this->order_for( 'Monthly' ), '20000' );
		$item  = $this->line( $order );
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_item_id'  => array( $item->get_id() ),
				'order_item_qty' => array( $item->get_id() => 2 ),
				'line_subtotal'  => array( $item->get_id() => 100000 ),
				'line_total'     => array( $item->get_id() => 40000 ),
			)
		);
		wc_get_order( $order->get_id() )->update_status( 'completed' );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 0, (int) $this->line( $order )->get_meta( '_wplm_subscription_id' ), 'Quantity 2: no subscription at 20,000 for an order of 40,000.' );
		$this->assertStringContainsString( 'quantity is not 1', $this->notes( $order ) );

		// A line total edited in the items box.
		$order = $this->agreed( $this->order_for( 'Monthly' ), '20000' );
		$item  = $this->line( $order );
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_item_id'  => array( $item->get_id() ),
				'order_item_qty' => array( $item->get_id() => 1 ),
				'line_subtotal'  => array( $item->get_id() => 50000 ),
				'line_total'     => array( $item->get_id() => 30000 ),
			)
		);
		wc_get_order( $order->get_id() )->update_status( 'completed' );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 0, (int) $this->line( $order )->get_meta( '_wplm_subscription_id' ) );
		$this->assertStringContainsString( 'total was changed after it was set', $this->notes( $order ) );
	}

	public function test_the_meta_cannot_be_written_from_the_line_meta_editor_or_the_rest_api(): void {
		$order = $this->order_for( 'Monthly' );
		$item  = $this->line( $order );
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_item_id'  => array( $item->get_id() ),
				'order_item_qty' => array( $item->get_id() => 1 ),
				'line_subtotal'  => array( $item->get_id() => 50000 ),
				'line_total'     => array( $item->get_id() => 50000 ),
				'meta_key'       => array(
					$item->get_id() => array(
						'new-1' => AgreedAmount::AMOUNT_META,
						'new-2' => AgreedAmount::PRICE_META,
					),
				),
				'meta_value'     => array(
					$item->get_id() => array(
						'new-1' => '1',
						'new-2' => '0',
					),
				),
			)
		);
		$this->assertSame( '', (string) $this->line( $order )->get_meta( AgreedAmount::AMOUNT_META ), 'Refused by the line meta editor.' );
		$this->assertSame( '', (string) $this->line( $order )->get_meta( AgreedAmount::PRICE_META ) );
		wc_get_order( $order->get_id() )->update_status( 'completed' );
		$sub = $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( (int) $this->line( $order )->get_meta( '_wplm_subscription_id' ) );
		$this->assertEqualsWithDelta( 50000.0, $sub->recurring_total, 0.001 );

		// The REST API: refused before WooCommerce saves the line, so nothing is stored.
		$order   = $this->order_for( 'Monthly' );
		$request = new \WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_body_params(
			array(
				'line_items' => array(
					array(
						'id'         => $this->line( $order )->get_id(),
						'product_id' => $this->product->get_id(),
						'quantity'   => 1,
						'meta_data'  => array(
							array(
								'key'   => AgreedAmount::AMOUNT_META,
								'value' => '1',
							),
						),
					),
				),
			)
		);
		$response = rest_do_request( $request );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'wplm_agreed_amount_rest', $response->as_error()->get_error_code() );
		$this->assertSame( '', (string) $this->line( $order )->get_meta( AgreedAmount::AMOUNT_META ), 'Not stored.' );

		$request = new \WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_body_params( array( 'meta_data' => array( array( 'key' => AgreedAmount::ORDER_META, 'value' => '100' ) ) ) );
		$this->assertSame( 400, rest_do_request( $request )->get_status() );
		$this->assertSame( '', (string) wc_get_order( $order->get_id() )->get_meta( AgreedAmount::ORDER_META ), 'Not stored.' );

		$request = new \WP_REST_Request( 'POST', '/wc/v3/orders/batch' );
		$request->set_body_params( array( 'update' => array( array( 'id' => $order->get_id(), 'meta_data' => array( array( 'key' => AgreedAmount::SPLIT_META, 'value' => '{}' ) ) ) ) ) );
		$this->assertSame( 400, rest_do_request( $request )->get_status(), 'A batch too.' );

		$request = new \WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_body_params( array( 'customer_note' => 'Hello' ) );
		$this->assertSame( 200, rest_do_request( $request )->get_status(), 'Anything else goes through.' );

		// A tool that reads an order and writes it back unchanged: the meta is not in what it reads, and
		// a stored value sent back as it is passes.
		$order = $this->agreed( $this->order_for( 'Monthly' ), '20000' );
		$read  = rest_do_request( new \WP_REST_Request( 'GET', '/wc/v3/orders/' . $order->get_id() ) )->get_data();
		$own   = array_merge( AgreedAmount::ITEM_KEYS, AgreedAmount::ORDER_KEYS );
		$this->assertSame( array(), array_intersect( $own, wp_list_pluck( (array) $read['meta_data'], 'key' ) ), 'Not in the order\'s REST meta.' );
		$this->assertSame( array(), array_intersect( $own, wp_list_pluck( (array) $read['line_items'][0]['meta_data'], 'key' ) ), 'Nor the line\'s.' );
		$request = new \WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_body_params(
			array(
				'status'    => 'on-hold',
				'meta_data' => array_merge(
					(array) $read['meta_data'],
					array(
						array(
							'key'   => AgreedAmount::ORDER_META,
							'value' => (string) $order->get_meta( AgreedAmount::ORDER_META ),
						),
					)
				),
			)
		);
		$this->assertSame( 200, rest_do_request( $request )->get_status(), 'Round-trip, a stored value sent back unchanged: accepted.' );
		$this->assertSame( '20000', (string) wc_get_order( $order->get_id() )->get_meta( AgreedAmount::ORDER_META ) );
	}

	public function test_a_partly_fulfilled_order_retries_at_the_saved_shares_after_a_list_price_change(): void {
		$order = $this->order_for( 'Lifetime' );
		$item  = $order->get_item( $order->add_product( $this->product, 1 ) );
		$item->add_meta_data( '_wplm_package_id', $this->package( 'Monthly' )->id, true );
		$item->add_meta_data( '_wplm_plan_id', $this->plan['plan_id'], true );
		$item->set_subtotal( '50000' );
		$item->set_total( '50000' );
		$item->save();
		$order = wc_get_order( $order->get_id() );
		$order->calculate_totals();
		$order = $this->agreed( $order, '40000' );

		// The monthly line fails on the first attempt (its key generator is missing).
		global $wpdb;
		$table = $wpdb->prefix . 'wplm_packages';
		$wpdb->update( $table, array( 'generator_id' => 999999 ), array( 'id' => $this->package( 'Monthly' )->id ) );
		wp_cache_flush();
		wc_get_order( $order->get_id() )->update_status( 'completed' );
		$items = array_values( wc_get_order( $order->get_id() )->get_items() );
		$this->assertNotSame( '', (string) $items[0]->get_meta( '_wplm_license_ids' ), 'The lifetime line is issued.' );
		$this->assertSame( '', (string) $items[1]->get_meta( '_wplm_license_ids' ), 'The monthly line failed.' );

		// Meanwhile the shop raises the lifetime list price. The generator is fixed; completing again retries.
		$wpdb->update( $table, array( 'generator_id' => 0 ), array( 'id' => $this->package( 'Monthly' )->id ) );
		$wpdb->update( $table, array( 'price' => 60000 ), array( 'id' => $this->package( 'Lifetime' )->id ) );
		wp_cache_flush();
		$order = wc_get_order( $order->get_id() );
		$order->update_status( 'processing' );
		wc_get_order( $order->get_id() )->update_status( 'completed' );
		$order = wc_get_order( $order->get_id() );
		$items = array_values( $order->get_items() );
		$this->assertNotSame( '', (string) $items[1]->get_meta( '_wplm_license_ids' ), 'Issued on the retry.' );
		$sub = $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( (int) $items[1]->get_meta( '_wplm_subscription_id' ) );
		$this->assertEqualsWithDelta( 20000.0, $sub->recurring_total, 0.001, 'At its saved share, weighed at the old list prices.' );
	}

	public function test_lines_not_yet_issued_can_be_saved_again_or_cleared_while_issued_ones_keep_their_shares(): void {
		$order = $this->order_for( 'Lifetime' );
		$item  = $order->get_item( $order->add_product( $this->product, 1 ) );
		$item->add_meta_data( '_wplm_package_id', $this->package( 'Monthly' )->id, true );
		$item->add_meta_data( '_wplm_plan_id', $this->plan['plan_id'], true );
		$item->set_subtotal( '50000' );
		$item->set_total( '50000' );
		$item->save();
		$order = wc_get_order( $order->get_id() );
		$order->calculate_totals();
		$order = $this->agreed( $order, '40000' );
		global $wpdb;
		$table = $wpdb->prefix . 'wplm_packages';
		$wpdb->update( $table, array( 'generator_id' => 999999 ), array( 'id' => $this->package( 'Monthly' )->id ) );
		wp_cache_flush();
		wc_get_order( $order->get_id() )->update_status( 'completed' );
		$order = wc_get_order( $order->get_id() );
		$order->update_status( 'on-hold' );

		ob_start();
		$this->feature()->render_totals( $order->get_id() );
		$html = html_entity_decode( wp_strip_all_tags( ob_get_clean(), false ), ENT_QUOTES, 'UTF-8' );
		$this->assertStringContainsString( 'Licences already issued keep their shares (' . $this->money( 20000 ), $html );

		$this->agreed( $order, '19000' );
		$this->assertStringContainsString( 'less than the shares of the licences already issued', implode( ' ', $this->errors() ) );
		$this->clear_errors();

		// 30,000: the issued line keeps 20,000, the monthly line takes the other 10,000.
		$order = $this->agreed( wc_get_order( $order->get_id() ), '30000' );
		$this->assertSame( array(), $this->errors() );
		$items = array_values( $order->get_items() );
		$this->assertSame( '20000', (string) $items[0]->get_meta( AgreedAmount::PRICE_META ), 'Issued: unchanged.' );
		$this->assertSame( '10000', (string) $items[1]->get_meta( AgreedAmount::PRICE_META ) );
		$this->assertEqualsWithDelta( 30000.0, (float) $order->get_total(), 0.001 );

		// Cleared: the monthly line goes back to list; the issued line keeps its share.
		$order = $this->agreed( $order, '' );
		$items = array_values( $order->get_items() );
		$this->assertSame( '', (string) $items[1]->get_meta( AgreedAmount::AMOUNT_META ) );
		$this->assertSame( '20000', (string) $items[0]->get_meta( AgreedAmount::AMOUNT_META ) );
		$this->assertEqualsWithDelta( 70000.0, (float) $order->get_total(), 0.001 );
		$this->assertStringContainsString( 'those already issued keep their shares', $this->notes( $order ) );

		$wpdb->update( $table, array( 'generator_id' => 0 ), array( 'id' => $this->package( 'Monthly' )->id ) );
		wp_cache_flush();
		wc_get_order( $order->get_id() )->update_status( 'completed' );
		$items = array_values( wc_get_order( $order->get_id() )->get_items() );
		$sub   = $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( (int) $items[1]->get_meta( '_wplm_subscription_id' ) );
		$this->assertEqualsWithDelta( 50000.0, $sub->recurring_total, 0.001, 'At list price.' );
	}

	public function test_only_the_manage_capability_sets_an_agreed_amount_but_a_shop_manager_records_payments(): void {
		$order = $this->order_for( 'Monthly' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		ob_start();
		$this->feature()->render_totals( $order->get_id() );
		$html = ob_get_clean();
		$this->assertStringNotContainsString( 'name="wplm_agreed_total"', $html, 'No field.' );
		$this->assertStringContainsString( 'name="wplm_amount_received"', $html );

		$order = $this->agreed( $order, '100', array( AgreedAmount::RECEIVED_FIELD => '1000' ), 'completed' );
		$this->assertSame( '', (string) $order->get_meta( AgreedAmount::ORDER_META ), 'A posted agreed amount is ignored.' );
		$this->assertSame( '1000', (string) $order->get_meta( AgreedAmount::RECEIVED_META ), 'The amount received is saved.' );
		$sub = $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( (int) $this->line( $order )->get_meta( '_wplm_subscription_id' ) );
		$this->assertEqualsWithDelta( 50000.0, $sub->recurring_total, 0.001, 'List price.' );
	}

	public function test_amounts_with_more_decimals_than_the_shop_are_refused(): void {
		$this->assertNull( AgreedAmount::parse( '20.000' ), 'Not 20 in a shop without decimals.' );
		$this->assertNull( AgreedAmount::parse( '20000.5' ) );
		$this->assertSame( 20000.0, AgreedAmount::parse( '20,000' ) );
		$this->assertSame( 20000.0, AgreedAmount::parse( ' 20000 ' ) );
		$this->assertNull( AgreedAmount::parse( '1e3' ) );
		$order = $this->agreed( $this->order_for( 'Lifetime' ), '20.000', array(), 'completed' );
		$this->assertNotSame( 'completed', $order->get_status() );
		$this->assertStringContainsString( 'whole number', implode( ' ', $this->errors() ) );

		update_option( 'woocommerce_price_num_decimals', '2' );
		$this->assertSame( 20.5, AgreedAmount::parse( '20.50' ) );
		$this->assertNull( AgreedAmount::parse( '20.505' ) );
	}

	public function test_two_licence_lines_share_the_agreed_amount_with_the_remainder_on_the_first(): void {
		$order = $this->order_for( 'Lifetime' );
		$item  = $order->get_item( $order->add_product( $this->product, 1 ) );
		$item->add_meta_data( '_wplm_package_id', $this->package( 'Monthly' )->id, true );
		$item->add_meta_data( '_wplm_plan_id', $this->plan['plan_id'], true );
		$item->set_subtotal( '50000' );
		$item->set_total( '50000' );
		$item->save();
		$order = wc_get_order( $order->get_id() );
		$order->calculate_totals();
		$this->assertEqualsWithDelta( 100000.0, (float) $order->get_total(), 0.001 );

		// 33,333 over 50,000 + 50,000: 16,666.5 each, rounded to 16,667 (one too many): the first line gives it back.
		$order = $this->agreed( $order, '33333', array(), 'completed' );
		$this->assertSame( array(), $this->errors() );
		$this->assertSame( 'completed', $order->get_status() );
		$items = array_values( $order->get_items() );
		$this->assertSame( '16666', (string) $items[0]->get_meta( AgreedAmount::PRICE_META ), 'The first licence line takes the remainder.' );
		$this->assertSame( '16667', (string) $items[1]->get_meta( AgreedAmount::PRICE_META ) );
		$this->assertEqualsWithDelta( 33333.0, (float) $order->get_total(), 0.001 );
		$this->assertNotSame( '', (string) $items[0]->get_meta( '_wplm_license_ids' ) );
		$sub_id = (int) $items[1]->get_meta( '_wplm_subscription_id' );
		$sub    = $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( $sub_id );
		$this->assertEqualsWithDelta( 16667.0, $sub->recurring_total, 0.001, 'The monthly line renews at its share.' );
		$this->assertEqualsWithDelta( 16667.0, (float) $this->make( SelfServiceRenewal::class )->create_renewal_order_object( $sub_id )->get_total(), 0.001 );
	}

	public function test_a_package_built_at_purchase_takes_an_agreed_amount(): void {
		$plan_id = $this->make( PlanService::class )->create_plan(
			array(
				'name'    => 'Build your own',
				'profile' => 'acme-office',
				'kind'    => Plan::KIND_DYNAMIC,
			)
		);
		$pkg                   = new Package();
		$pkg->plan_id          = $plan_id;
		$pkg->name             = 'Your plan';
		$pkg->billing_type     = Package::TYPE_RECURRING;
		$pkg->billing_period   = 'year';
		$pkg->billing_interval = 1;
		$pkg->price            = 30000;
		$pkg->max_activations  = 1;
		$pkg->entitlements     = array(
			array(
				'kind' => 'module',
				'code' => 'base',
			),
		);
		$product               = $this->create_plan_product( $plan_id );
		$customer              = $this->create_customer();
		$order                 = wc_create_order( array( 'customer_id' => $customer ) );
		$item                  = $order->get_item( $order->add_product( $product, 1 ) );
		$item->add_meta_data( '_wplm_plan_id', $plan_id, true );
		$item->add_meta_data( '_wplm_dynamic_spec', '{}', true );
		$item->add_meta_data( '_wplm_dynamic_package', wp_json_encode( $pkg->to_array() ), true );
		$item->save();
		$order->set_payment_method( 'bacs' );
		$order->set_billing_email( 'customer' . $customer . '@example.org' );
		$order->calculate_totals();
		$order->save();

		$order = $this->agreed( $order, '12000', array(), 'completed' );
		$this->assertEqualsWithDelta( 30000.0, (float) $this->line( $order )->get_subtotal(), 0.001 );
		$this->assertEqualsWithDelta( 12000.0, (float) $order->get_total(), 0.001 );
		$sub = $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( (int) $this->line( $order )->get_meta( '_wplm_subscription_id' ) );
		$this->assertEqualsWithDelta( 12000.0, $sub->recurring_total, 0.001 );
	}

	/**
	 * Offer extras: monthly / yearly modules on a recurring licence type; on a lifetime one, FBR is paid
	 * monthly on its own add-ons subscription.
	 */
	private function offer_extras(): void {
		add_filter(
			'wplm_package_extras',
			static function ( $offers, $ctx ) {
				$module = static fn( string $code, string $label, $unit, $recurring = null ): array => array(
					'id'         => 'module:' . $code,
					'label'      => $label,
					'group'      => 'module',
					'unit_price' => $unit,
					'recurring'  => $recurring,
					'max_qty'    => 1,
					'lines'      => array(
						array(
							'kind' => 'module',
							'code' => $code,
							'qty'  => 1,
						),
					),
				);
				if ( 'lifetime' === $ctx['billing'] ) {
					$offers[] = $module( 'factory', 'Factory', 10000 );
					$offers[] = $module( 'fbr', 'FBR', null, array( 'month' => 2000 ) );
				} else {
					$offers[] = $module( 'factory', 'Factory', 1500 );
					$offers[] = $module( 'pos', 'POS', 1500 );
				}
				return $offers;
			},
			10,
			2
		);
	}

	/** An order bought at checkout with extras, as a bank transfer leaves it. */
	private function order_with_extras( string $package, array $extras ): \WC_Order {
		$this->offer_extras();
		wc_load_cart();
		WC()->cart->empty_cart();
		$customer = $this->create_customer();
		wp_set_current_user( $customer );
		$_POST['wplm_package_id'] = (string) $this->package( $package )->id;
		$_POST['wplm_extras']     = array_fill_keys( $extras, '1' );
		$this->assertTrue( apply_filters( 'woocommerce_add_to_cart_validation', true, $this->product->get_id(), 1 ) );
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );
		$_POST = array();
		WC()->cart->calculate_totals();
		$order = new \WC_Order();
		$order->set_customer_id( $customer );
		$order->set_currency( get_woocommerce_currency() );
		WC()->checkout()->create_order_line_items( $order, WC()->cart );
		$order->set_payment_method( 'bacs' );
		$order->set_billing_email( 'customer' . $customer . '@example.org' );
		$order->calculate_totals();
		$order->save();
		WC()->cart->empty_cart();
		wp_set_current_user( $this->admin );
		return wc_get_order( $order->get_id() );
	}

	public function test_with_extras_the_agreed_amount_is_spread_by_list_price_and_each_part_renews_at_its_share(): void {
		$order = $this->order_with_extras( 'Monthly', array( 'module:factory', 'module:pos' ) );
		$this->assertEqualsWithDelta( 53000.0, (float) $order->get_total(), 0.001, 'List: 50,000 + Factory 1,500 + POS 1,500 a month.' );

		$this->agreed( $order, '53001' );
		$this->assertStringContainsString( 'more than the list price of the order\'s licences and add-ons', implode( ' ', $this->errors() ) );
		$this->clear_errors();

		// 21,000 / 53,000: licence 19,811.32 → 19,811, each module 594.34 → 594; the 1 left over goes on
		// the licence type, so the parts add up to exactly 21,000.
		$order = $this->agreed( $order, '21000', array(), 'completed' );
		$this->assertSame( array(), $this->errors() );
		$this->assertSame( 'completed', $order->get_status() );
		$item = $this->line( $order );
		$this->assertSame( '19812', (string) $item->get_meta( AgreedAmount::PRICE_META ), 'The licence type takes the rounding remainder.' );
		$this->assertEquals( array( 594.0, 594.0 ), json_decode( (string) $item->get_meta( AgreedAmount::EXTRAS_META ), true ) );
		$this->assertEqualsWithDelta( 53000.0, (float) $item->get_subtotal(), 0.001 );
		$this->assertEqualsWithDelta( 21000.0, (float) $order->get_total(), 0.001 );
		$this->assertEqualsWithDelta( 21000.0, $this->emailed_totals[ $order->get_id() ] ?? -1.0, 0.001, 'The Completed email carried the agreed total.' );
		$this->assertMatchesRegularExpression( '/Total:\s*' . preg_quote( $this->money( 21000 ), '/' ) . '/u', $this->completed_email() );

		$sub_id = (int) $item->get_meta( '_wplm_subscription_id' );
		$sub    = $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( $sub_id );
		$this->assertEqualsWithDelta( 21000.0, $sub->recurring_total, 0.001, 'Licence 19,812 + Factory 594 + POS 594.' );
		$totals = array_map( static fn( $i ) => round( $i->line_total, 2 ), $this->subscription_items( $sub_id ) );
		sort( $totals );
		$this->assertSame( array( 594.0, 594.0, 19812.0 ), $totals, 'Each part bills its share.' );
		$this->assertEqualsWithDelta( 21000.0, (float) $this->make( SelfServiceRenewal::class )->create_renewal_order_object( $sub_id )->get_total(), 0.001, 'And renews at it.' );
		$processor = $this->make( RenewalProcessor::class );
		$this->assertEqualsWithDelta( 21000.0, $processor->renewal_amount( $sub, $processor->items_paid_ahead( $sub ) ), 0.001 );

		$notes = $this->notes( $order );
		$this->assertStringContainsString( 'Agreed amount ' . $this->money( 21000 ) . ' for the licences and add-ons (list ' . $this->money( 53000 ) . ').', $notes );
		$this->assertStringContainsString( 'licence type ' . $this->money( 19812 ) . ', Factory ' . $this->money( 594 ) . ', POS ' . $this->money( 594 ), $notes );
		$this->assertStringContainsString( 'Renews at ' . $this->money( 21000 ) . ', every month.', $notes );
	}

	public function test_the_agreed_amount_may_be_below_the_extras_total(): void {
		// The old rule (add-ons keep their price) is gone: any amount from 0 to the list total.
		$order = $this->order_with_extras( 'Monthly', array( 'module:factory' ) );
		$order = $this->agreed( $order, '1000', array(), 'completed' );
		$this->assertSame( array(), $this->errors() );
		$item = $this->line( $order );
		// 1,000 / 51,500: licence 970.87 → 971, Factory 29.13 → 29.
		$this->assertSame( '971', (string) $item->get_meta( AgreedAmount::PRICE_META ) );
		$this->assertEquals( array( 29.0 ), json_decode( (string) $item->get_meta( AgreedAmount::EXTRAS_META ), true ) );
		$sub = $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( (int) $item->get_meta( '_wplm_subscription_id' ) );
		$this->assertEqualsWithDelta( 1000.0, $sub->recurring_total, 0.001 );
	}

	public function test_a_lifetime_licence_with_a_monthly_extra_renews_the_add_ons_subscription_at_its_share(): void {
		$order = $this->order_with_extras( 'Lifetime', array( 'module:factory', 'module:fbr' ) );
		$this->assertEqualsWithDelta( 62000.0, (float) $order->get_total(), 0.001, 'List: 50,000 + Factory 10,000 once + FBR 2,000 a month.' );

		// 31,000 is half: licence 25,000, Factory 5,000, FBR 1,000 a month.
		$order = $this->agreed( $order, '31000', array(), 'completed' );
		$this->assertSame( array(), $this->errors() );
		$item = $this->line( $order );
		$this->assertSame( '25000', (string) $item->get_meta( AgreedAmount::PRICE_META ) );
		$this->assertEquals( array( 5000.0, 1000.0 ), json_decode( (string) $item->get_meta( AgreedAmount::EXTRAS_META ), true ) );
		$this->assertEqualsWithDelta( 31000.0, (float) $order->get_total(), 0.001 );
		$this->assertEqualsWithDelta( 31000.0, $this->emailed_totals[ $order->get_id() ] ?? -1.0, 0.001 );
		$this->assertSame( 0, (int) $item->get_meta( '_wplm_subscription_id' ), 'The licence itself is paid once.' );

		$addons_id = (int) $item->get_meta( '_wplm_addons_subscription_id' );
		$this->assertGreaterThan( 0, $addons_id, 'FBR is billed on its own add-ons subscription.' );
		$addons = $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( $addons_id );
		$this->assertEqualsWithDelta( 1000.0, $addons->recurring_total, 0.001, 'At its share, not its 2,000 list price.' );
		$this->assertSame( array( 1000.0 ), array_map( static fn( $i ) => round( $i->line_total, 2 ), $this->subscription_items( $addons_id ) ) );
		$this->assertEqualsWithDelta( 1000.0, (float) $this->make( SelfServiceRenewal::class )->create_renewal_order_object( $addons_id )->get_total(), 0.001, 'Its renewal invoice.' );
		$this->assertStringContainsString( 'Its monthly / yearly add-ons renew at ' . $this->money( 1000 ) . ', every month.', $this->notes( $order ) );

		// Agreed so low that FBR's share rounds to 0: refused, it would renew for nothing.
		$this->clear_errors();
		$other = $this->order_with_extras( 'Lifetime', array( 'module:fbr' ) );
		$this->agreed( $other, '10', array(), 'completed' );
		$this->assertStringContainsString( 'would leave FBR free', implode( ' ', $this->errors() ) );
		$this->assertNotSame( 'completed', wc_get_order( $other->get_id() )->get_status() );
	}

	public function test_the_split_puts_the_rounding_remainder_on_the_licence_type(): void {
		$lines = array(
			7 => array(
				'terms' => array(
					'cap'     => 3.0,
					'licence' => 1.0,
					'items'   => array( array( 'amount' => 1.0 ), array( 'amount' => 1.0 ) ),
				),
			),
		);
		$this->assertSame( array( 7 => array( 'licence' => 34.0, 'extras' => array( 33.0, 33.0 ) ) ), AgreedAmount::split( 100, $lines ), '33.33 each: +1 on the licence type.' );
		$this->assertSame( array( 7 => array( 'licence' => 66.0, 'extras' => array( 67.0, 67.0 ) ) ), AgreedAmount::split( 200, $lines ), '66.67 each: −1 on the licence type.' );

		// Even when an add-on's share is larger: 10 over 1 : 3 : 3 is 1.43 / 4.29 / 4.29.
		$small = array(
			2 => array(
				'terms' => array(
					'cap'     => 7.0,
					'licence' => 1.0,
					'items'   => array( array( 'amount' => 3.0 ), array( 'amount' => 3.0 ) ),
				),
			),
		);
		$this->assertSame( array( 2 => array( 'licence' => 2.0, 'extras' => array( 4.0, 4.0 ) ) ), AgreedAmount::split( 10, $small ) );

		// A free licence type cannot go below 0: the remainder goes on the largest share.
		$free = array(
			3 => array(
				'terms' => array(
					'cap'     => 2.0,
					'licence' => 0.0,
					'items'   => array( array( 'amount' => 1.0 ), array( 'amount' => 1.0 ) ),
				),
			),
		);
		$this->assertSame( array( 3 => array( 'licence' => 0.0, 'extras' => array( 2.0, 2.0 ) ) ), AgreedAmount::split( 4, $free ) );
		$split = AgreedAmount::split( 5, $free ); // 2.5 → 3 each, 1 too many.
		$this->assertSame( 0.0, $split[3]['licence'] );
		$this->assertSame( 5.0, array_sum( $split[3]['extras'] ) );

		// Two decimals: the remainder is a paisa.
		update_option( 'woocommerce_price_num_decimals', '2' );
		$split = AgreedAmount::split( 100, $lines );
		$this->assertSame( 33.34, $split[7]['licence'] );
		$this->assertSame( array( 33.33, 33.33 ), $split[7]['extras'] );
	}

	public function test_with_prices_entered_including_tax_the_customer_pays_exactly_the_agreed_amount(): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_tax_display_cart', 'incl' );
		update_option( 'woocommerce_default_country', 'PK' );
		$rate = \WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate'          => '16.0000',
				'tax_rate_name'     => 'GST',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 1,
				'tax_rate_class'    => '',
			)
		);
		$order = $this->order_for( 'Monthly' );
		// As the cart leaves it: the price entered with tax, stored without it.
		$item = $this->line( $order );
		$item->set_subtotal( (string) ( 50000 / 1.16 ) );
		$item->set_total( (string) ( 50000 / 1.16 ) );
		$item->save();
		$order = wc_get_order( $order->get_id() );
		$order->calculate_totals( true );
		$this->assertEqualsWithDelta( 50000.0, (float) $order->get_total(), 0.001, 'List, tax included.' );

		$order = $this->agreed( $order, '20000', array(), 'completed' );
		$this->assertSame( array(), $this->errors() );
		$this->assertEqualsWithDelta( 20000.0, (float) $order->get_total(), 0.001, 'Exactly the agreed amount, tax included.' );
		$this->assertEqualsWithDelta( 30000.0, (float) $order->get_discount_total() + (float) $order->get_discount_tax(), 1.0, 'The discount, tax included.' );
		$this->assertGreaterThan( 0.0, (float) $order->get_total_tax(), 'Tax is still charged on what is paid.' );
		$sub = $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( (int) $this->line( $order )->get_meta( '_wplm_subscription_id' ) );
		$this->assertEqualsWithDelta( 20000.0, $sub->recurring_total, 0.001, 'The subscription carries the agreed amount as entered.' );

		// The issued line's total and tax edited by hand, then totalled without taxes (as the order
		// screen's item save does): the line goes back to its share and its tax is calculated again.
		$item = $this->line( $order );
		$item->set_total( '1000' );
		$item->set_taxes(
			array(
				'total'    => array( $rate => '5' ),
				'subtotal' => array( $rate => (string) ( 50000 - 50000 / 1.16 ) ),
			)
		);
		$item->save();
		$order = wc_get_order( $order->get_id() );
		$order->calculate_totals( false );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 20000.0, (float) $order->get_total(), 0.011, 'The agreed amount, tax included, again.' );
		$this->assertEqualsWithDelta( 20000.0 - 20000 / 1.16, (float) $this->line( $order )->get_total_tax(), 1.0, 'Its tax recalculated, not the 5 set by hand.' );
		$this->assertStringContainsString( 'kept at its agreed share ' . $this->money( 20000 ), $this->notes( $order ) );
	}

	// ---------------------------------------------------------------------------------------------
	// Amount received
	// ---------------------------------------------------------------------------------------------

	public function test_amount_received_shows_agreed_received_and_balance_due_in_the_note_the_screen_and_the_email(): void {
		$order = $this->order_for( 'Lifetime' );
		$order = $this->agreed( $order, '35000', array( AgreedAmount::RECEIVED_FIELD => '10000' ), 'completed' );

		$this->assertSame( 'completed', $order->get_status(), 'The licence is not held back for the balance.' );
		$this->assertNotSame( '', (string) $this->line( $order )->get_meta( '_wplm_license_ids' ) );
		$this->assertSame( '10000', (string) $order->get_meta( AgreedAmount::RECEIVED_META ) );
		$three = 'Agreed ' . $this->money( 35000 ) . ' · Received ' . $this->money( 10000 ) . ' · Balance due ' . $this->money( 25000 );
		$this->assertStringContainsString( $three, $this->notes( $order ) );

		$email = $this->completed_email();
		$this->assertNotSame( '', $email, 'The Completed email was sent.' );
		$this->assertMatchesRegularExpression( '/Agreed:\s*' . preg_quote( $this->money( 35000 ), '/' ) . '/u', $email );
		$this->assertMatchesRegularExpression( '/Received:\s*' . preg_quote( $this->money( 10000 ), '/' ) . '/u', $email );
		$this->assertMatchesRegularExpression( '/Balance due:\s*' . preg_quote( $this->money( 25000 ), '/' ) . '/u', $email );

		ob_start();
		$this->feature()->render_totals( $order->get_id() );
		$html = html_entity_decode( wp_strip_all_tags( ob_get_clean() ), ENT_QUOTES, 'UTF-8' );
		$this->assertStringContainsString( 'Balance due:', $html );
		$this->assertStringContainsString( $this->money( 25000 ), $html );

		// A later payment, after fulfilment: still editable, noted each time.
		$order = $this->save_screen( $order, array( AgreedAmount::RECEIVED_FIELD => '30000' ) );
		$this->assertSame( '30000', (string) $order->get_meta( AgreedAmount::RECEIVED_META ) );
		$this->assertStringContainsString( 'Received ' . $this->money( 30000 ) . ' · Balance due ' . $this->money( 5000 ), $this->notes( $order ) );
		$rows = $order->get_order_item_totals();
		$this->assertArrayHasKey( 'wplm_balance', $rows );
		$this->assertStringContainsString( '5,000', $rows['wplm_balance']['value'] );
	}

	public function test_amount_received_blank_means_paid_in_full_and_is_validated(): void {
		$order = $this->save_screen( $this->order_for( 'Lifetime' ), array( AgreedAmount::RECEIVED_FIELD => '' ), 'completed' );
		$this->assertSame( '', (string) $order->get_meta( AgreedAmount::RECEIVED_META ) );
		$this->assertArrayNotHasKey( 'wplm_balance', $order->get_order_item_totals(), 'No balance line.' );
		$this->assertStringNotContainsString( 'Balance due', $this->completed_email() );

		// No agreed amount: capped at the list price (the order total).
		$order = $this->order_for( 'Lifetime' );
		foreach ( array( '-5', 'ten', '50001' ) as $bad ) {
			$this->clear_errors();
			$order = $this->save_screen( $order, array( AgreedAmount::RECEIVED_FIELD => $bad ), 'completed' );
			$this->assertSame( '', (string) $order->get_meta( AgreedAmount::RECEIVED_META ), "{$bad}: not saved." );
			$this->assertSame( 'on-hold', $order->get_status(), "{$bad}: not completed." );
			$this->assertNotSame( array(), $this->errors() );
		}
		$this->clear_errors();
		$order = $this->save_screen( $order, array( AgreedAmount::RECEIVED_FIELD => '50000' ) );
		$this->assertSame( '50000', (string) $order->get_meta( AgreedAmount::RECEIVED_META ) );

		// Not a number: nothing is saved, the agreed amount included.
		$this->clear_errors();
		$order = $this->agreed( $this->order_for( 'Lifetime' ), '35000', array( AgreedAmount::RECEIVED_FIELD => 'ten' ) );
		$this->assertSame( '', (string) $order->get_meta( AgreedAmount::ORDER_META ), 'Checked before anything is saved.' );
		$this->assertNotSame( array(), $this->errors() );
		$this->clear_errors();

		// With an agreed amount the cap is the agreed total.
		$order = $this->agreed( $this->order_for( 'Lifetime' ), '35000', array( AgreedAmount::RECEIVED_FIELD => '35001' ) );
		$this->assertSame( '', (string) $order->get_meta( AgreedAmount::RECEIVED_META ) );
		$this->assertStringContainsString( 'more than the order total', implode( ' ', $this->errors() ) );

		// Cleared later: paid in full again, noted.
		$this->clear_errors();
		$order = $this->save_screen( $order, array( AgreedAmount::RECEIVED_FIELD => '1000' ) );
		$order = $this->save_screen( $order, array( AgreedAmount::RECEIVED_FIELD => '' ) );
		$this->assertSame( '', (string) $order->get_meta( AgreedAmount::RECEIVED_META ) );
		$this->assertStringContainsString( 'amount received cleared', $this->notes( $order ) );
	}

	public function test_renewals_bill_the_agreed_amount_whatever_was_received(): void {
		$order  = $this->agreed( $this->order_for( 'Monthly' ), '35000', array( AgreedAmount::RECEIVED_FIELD => '10000' ), 'completed' );
		$sub_id = (int) $this->line( $order )->get_meta( '_wplm_subscription_id' );
		$this->assertEqualsWithDelta( 35000.0, (float) $this->make( SelfServiceRenewal::class )->create_renewal_order_object( $sub_id )->get_total(), 0.001 );
	}

	// ---------------------------------------------------------------------------------------------
	// Change agreed amount (an issued order)
	// ---------------------------------------------------------------------------------------------

	/** "Change agreed amount" on the order screen: the amount, the confirmation, the invoice email. */
	private function change( \WC_Order $order, string $amount, bool $confirm = true, bool $email = false, array $more = array() ): \WC_Order {
		$fields = array( AgreedAmount::CHANGE_FIELD => $amount ) + $more;
		if ( $confirm ) {
			$fields[ AgreedAmount::CHANGE_CONFIRM ] = '1';
		}
		if ( $email ) {
			$fields[ AgreedAmount::CHANGE_EMAIL ] = '1';
		}
		return $this->save_screen( $order, $fields );
	}

	/** An order completed (its licence issued) at list price, as before 1.4.0. */
	private function issued_at_list( \WC_Order $order ): \WC_Order {
		wc_get_order( $order->get_id() )->update_status( 'completed' );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '1', (string) $order->get_meta( '_wplm_plan_fulfilled' ), 'Issued.' );
		$this->assertSame( 'none', AgreedAmount::saved_split( $order )['state'], 'No split, no signature: as before 1.4.0.' );
		$this->mails          = array();
		$this->emailed_totals = array();
		return $order;
	}

	/** The plugin's own AgreedAmount, as registered on the order screen's save. */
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

	/** The change went through: the screen says so, and says nothing else. */
	private function assert_changed( float $amount ): void {
		$this->assertSame( array( 'Agreed amount changed to ' . $this->money( $amount ) . '.' ), $this->errors() );
		$this->clear_errors();
	}

	private function licence_count( int $user_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wplm_licenses WHERE user_id = %d", $user_id ) );
	}

	private function subscription_count( int $user_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wplm_subscriptions WHERE user_id = %d", $user_id ) );
	}

	private function render( \WC_Order $order ): string {
		ob_start();
		$this->feature()->render_totals( $order->get_id() );
		return (string) ob_get_clean();
	}

	public function test_a_lifetime_licence_issued_before_1_4_0_is_repriced_without_issuing_anything_again(): void {
		$order    = $this->issued_at_list( $this->order_for( 'Lifetime' ) );
		$customer = $order->get_customer_id();
		$keys     = (string) $this->line( $order )->get_meta( '_wplm_license_ids' );
		$this->assertSame( 1, $this->licence_count( $customer ) );

		$html = $this->render( $order );
		$this->assertStringContainsString( 'List price. Locked: the licence is issued.', $html );
		$this->assertStringContainsString( 'Change agreed amount', $html );
		$this->assertStringContainsString( 'name="' . AgreedAmount::CHANGE_FIELD . '"', $html );
		$this->assertStringContainsString( 'I understand this changes the order total and future renewals', $html );
		$this->assertStringContainsString( 'Email the customer the updated invoice', $html );
		$this->assertStringNotContainsString( 'name="' . AgreedAmount::CHANGE_EMAIL . '" value="1" checked', $html, 'Unticked by default.' );
		$this->assertStringNotContainsString( 'name="wplm_agreed_total"', $html, 'The locked field stays read-only.' );

		$order = $this->change( $order, '35,000' );
		$this->assert_changed( 35000 );
		$this->assertSame( 'completed', $order->get_status() );
		$item = $this->line( $order );
		$this->assertEqualsWithDelta( 50000.0, (float) $item->get_subtotal(), 0.001, 'The line keeps its list price as its subtotal.' );
		$this->assertEqualsWithDelta( 35000.0, (float) $item->get_total(), 0.001 );
		$this->assertEqualsWithDelta( 35000.0, (float) $order->get_total(), 0.001, 'The order total is the agreed amount.' );
		$this->assertEqualsWithDelta( 15000.0, (float) $order->get_discount_total(), 0.001 );
		$this->assertSame( '35000', (string) $item->get_meta( AgreedAmount::AMOUNT_META ) );
		$this->assertSame( '35000', (string) $item->get_meta( AgreedAmount::PRICE_META ) );
		$this->assertSame( '50000', (string) $item->get_meta( AgreedAmount::LIST_META ) );
		$this->assertSame( '35000', (string) $order->get_meta( AgreedAmount::ORDER_META ) );
		$saved = AgreedAmount::saved_split( $order );
		$this->assertSame( 'ok', $saved['state'], 'The split is built from the lines and signed.' );
		$this->assertEquals( 50000, $saved['split']['lines'][ (string) $item->get_id() ]['weights']['licence'], 'Weighed at the list price the line recorded.' );

		// Nothing issued again, no Completed email, no email at all (the invoice box was not ticked).
		$this->assertSame( $keys, (string) $item->get_meta( '_wplm_license_ids' ) );
		$this->assertSame( 1, $this->licence_count( $customer ), 'No new licence.' );
		$this->assertSame( '', $this->completed_email(), 'No Completed email.' );
		$this->assertSame( array(), $this->emailed_totals );
		$this->assertSame( array(), $this->mails, 'Nothing emailed.' );
		$name = get_userdata( $this->admin )->display_name;
		$this->assertStringContainsString( 'Agreed amount changed from ' . $this->money( 50000 ) . ' to ' . $this->money( 35000 ) . ' by ' . $name, $this->notes( $order ) );
		$this->assertStringContainsString( 'No licence was issued again.', $this->notes( $order ) );
		$this->assertStringContainsString( $this->money( 35000 ) . ' (list ' . $this->money( 50000 ) . ').', $this->render( $order ), 'Shown as the agreed amount now.' );

		// Changed again, with the invoice emailed: the customer gets WooCommerce's order details, not the
		// Completed email.
		$order = $this->change( $order, '30000', true, true );
		$this->assert_changed( 30000 );
		$this->assertEqualsWithDelta( 30000.0, (float) $order->get_total(), 0.001 );
		$this->assertStringContainsString( 'changed from ' . $this->money( 35000 ) . ' to ' . $this->money( 30000 ), $this->notes( $order ) );
		$this->assertCount( 1, $this->mails, 'One email.' );
		$this->assertSame( $order->get_billing_email(), is_array( $this->mails[0]['to'] ) ? $this->mails[0]['to'][0] : $this->mails[0]['to'] );
		$this->assertStringContainsString( 'order #' . $order->get_order_number(), (string) $this->mails[0]['subject'] );
		$this->assertStringNotContainsStringIgnoringCase( 'complete', (string) $this->mails[0]['subject'] );
		$this->assertStringContainsString( $this->money( 30000 ), html_entity_decode( wp_strip_all_tags( (string) $this->mails[0]['message'] ), ENT_QUOTES, 'UTF-8' ) );
		$this->assertSame( 1, $this->licence_count( $customer ) );

		// The amount received is measured against the new total.
		$this->save_screen( $order, array( AgreedAmount::RECEIVED_FIELD => '30001' ) );
		$this->assertStringContainsString( 'more than the order total (' . $this->money( 30000 ) . ')', implode( ' ', $this->errors() ) );
	}

	public function test_a_monthly_order_with_extras_is_repriced_on_its_subscription_items_and_the_next_renewal(): void {
		add_filter(
			'wplm_package_extras',
			static function ( $offers, $ctx ) {
				if ( 'lifetime' !== $ctx['billing'] ) {
					$offers[] = array(
						'id'         => 'module:assets',
						'label'      => 'Assets',
						'group'      => 'module',
						'unit_price' => 3000,
						'recurring'  => null,
						'max_qty'    => 1,
						'lines'      => array(
							array(
								'kind' => 'module',
								'code' => 'assets',
								'qty'  => 1,
							),
						),
					);
				}
				return $offers;
			},
			20,
			2
		);
		$order  = $this->issued_at_list( $this->order_with_extras( 'Monthly', array( 'module:factory', 'module:assets' ) ) );
		$item   = $this->line( $order );
		$sub_id = (int) $item->get_meta( '_wplm_subscription_id' );
		$subs   = $this->subscription_count( $order->get_customer_id() );
		$this->assertEqualsWithDelta( 54500.0, $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( $sub_id )->recurring_total, 0.001, 'At list: 50,000 + Factory 1,500 + Assets 3,000.' );
		$before = array();
		foreach ( $this->subscription_items( $sub_id ) as $sub_item ) {
			$before[ $sub_item->id ] = (string) ( $sub_item->meta['extra_id'] ?? 'licence' );
		}
		// The same add-on bought again later, on another order, joins the same subscription: not this
		// order's, so not repriced.
		$other                        = $this->make( \WPLM\Repositories\SubscriptionRepository::class )->add_item(
			$sub_id,
			array(
				'product_id' => $this->product->get_id(),
				'line_total' => 1500,
				'meta'       => array(
					'addon'         => true,
					'extra_id'      => 'module:factory',
					'order_item_id' => 999999,
				),
			)
		);
		$before[ $other ]             = 'other order';
		$this->make( \WPLM\Repositories\SubscriptionRepository::class )->update( $sub_id, array( 'recurring_total' => 56000 ) );

		// 21,800 is 40%: licence 20,000, Factory 600, Assets 1,200.
		$order = $this->change( $order, '21800' );
		$this->assert_changed( 21800 );
		$this->assertEqualsWithDelta( 21800.0, (float) $order->get_total(), 0.001 );
		$this->assertSame( '20000', (string) $this->line( $order )->get_meta( AgreedAmount::PRICE_META ) );
		$sub = $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( $sub_id );
		$this->assertEqualsWithDelta( 23300.0, $sub->recurring_total, 0.001, 'The new amount, plus the other order\'s add-on.' );
		$after = array();
		foreach ( $this->subscription_items( $sub_id ) as $sub_item ) {
			$after[ $before[ $sub_item->id ] ] = round( $sub_item->line_total, 2 );
		}
		$this->assertSame(
			array(
				'licence'        => 20000.0,
				'module:factory' => 600.0,
				'module:assets'  => 1200.0,
				'other order'    => 1500.0,
			),
			$after,
			'Each item its own new share (the same items, nothing added); the other order\'s item as it was.'
		);
		$this->assertEqualsWithDelta( 23300.0, (float) $this->make( SelfServiceRenewal::class )->create_renewal_order_object( $sub_id )->get_total(), 0.001, 'The next renewal.' );
		$processor = $this->make( RenewalProcessor::class );
		$this->assertEqualsWithDelta( 23300.0, $processor->renewal_amount( $sub, $processor->items_paid_ahead( $sub ) ), 0.001, 'And a card renewal.' );
		$this->assertSame( $subs, $this->subscription_count( $order->get_customer_id() ), 'No new subscription.' );
		$this->assertSame( '', $this->completed_email() );
		$this->assertStringContainsString( 'Subscription #' . $sub_id . ' now bills ' . $this->money( 23300 ) . ' from its next renewal (was ' . $this->money( 56000 ) . ').', $this->notes( $order ) );
		$this->assertStringContainsString( 'Renews at ' . $this->money( 21800 ) . ', every month.', $this->notes( $order ) );
	}

	public function test_a_lifetime_licences_add_ons_subscription_is_repriced(): void {
		$order     = $this->issued_at_list( $this->order_with_extras( 'Lifetime', array( 'module:factory', 'module:fbr' ) ) );
		$item      = $this->line( $order );
		$addons_id = (int) $item->get_meta( '_wplm_addons_subscription_id' );
		$this->assertGreaterThan( 0, $addons_id );
		$this->assertEqualsWithDelta( 2000.0, $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( $addons_id )->recurring_total, 0.001 );

		// Half of 62,000: licence 25,000, Factory 5,000 once, FBR 1,000 a month.
		$order = $this->change( $order, '31000' );
		$this->assert_changed( 31000 );
		$this->assertEqualsWithDelta( 31000.0, (float) $order->get_total(), 0.001 );
		$this->assertEquals( array( 5000.0, 1000.0 ), json_decode( (string) $this->line( $order )->get_meta( AgreedAmount::EXTRAS_META ), true ) );
		$this->assertEqualsWithDelta( 1000.0, $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( $addons_id )->recurring_total, 0.001 );
		$this->assertSame( array( 1000.0 ), array_map( static fn( $i ) => round( $i->line_total, 2 ), $this->subscription_items( $addons_id ) ) );
		$this->assertEqualsWithDelta( 1000.0, (float) $this->make( SelfServiceRenewal::class )->create_renewal_order_object( $addons_id )->get_total(), 0.001, 'Its next renewal.' );
		$this->assertSame( 0, (int) $this->line( $order )->get_meta( '_wplm_subscription_id' ), 'The licence itself stays paid once.' );

		// FBR removed from the add-ons subscription since: nothing renews to change, and that is said.
		$repo = $this->make( \WPLM\Repositories\SubscriptionRepository::class );
		foreach ( $this->subscription_items( $addons_id ) as $sub_item ) {
			$repo->delete_item( $sub_item->id );
		}
		$order = $this->change( $order, '24800' );
		$this->assertEqualsWithDelta( 24800.0, (float) $order->get_total(), 0.001, 'The order still changes.' );
		$this->assertStringContainsString( 'FBR is no longer billed on a subscription, so no renewal of it changed.', $this->notes( $order ) );
		$this->assertStringContainsString( 'Agreed amount changed to ' . $this->money( 24800 ) . '. FBR is no longer billed', implode( ' ', $this->errors() ) );
	}

	public function test_an_unpaid_renewal_already_created_keeps_its_amount_and_is_listed(): void {
		$order   = $this->issued_at_list( $this->order_for( 'Monthly' ) );
		$sub_id  = (int) $this->line( $order )->get_meta( '_wplm_subscription_id' );
		$closed  = $this->make( SelfServiceRenewal::class )->create_renewal_order_object( $sub_id );
		$closed->set_status( 'cancelled' );
		$closed->save();
		$renewal = $this->make( SelfServiceRenewal::class )->create_renewal_order_object( $sub_id );
		$this->assertEqualsWithDelta( 50000.0, (float) $renewal->get_total(), 0.001 );
		$listed = '#' . $renewal->get_order_number() . ' (' . $this->money( 50000 ) . ')';
		$this->assertStringContainsString( $listed, $this->render( $order ), 'Shown before the change.' );
		$this->assertStringNotContainsString( '#' . $closed->get_order_number() . ' (', $this->render( $order ), 'A cancelled renewal is not unpaid.' );

		$order = $this->change( $order, '20000' );
		$this->assertEqualsWithDelta( 20000.0, (float) $order->get_total(), 0.001 );
		$this->assertEqualsWithDelta( 20000.0, $this->sub_total( $order ), 0.001 );
		$this->assertEqualsWithDelta( 50000.0, (float) wc_get_order( $renewal->get_id() )->get_total(), 0.001, 'The unpaid renewal is not changed.' );
		$text = 'Renewal orders already created and unpaid keep their old amounts: ' . $listed . '. Change or cancel them by hand.';
		$this->assertStringContainsString( $text, $this->notes( $order ), 'Listed in the order note.' );
		$this->assertContains( 'Agreed amount changed to ' . $this->money( 20000 ) . '. ' . $text, $this->errors(), 'And on the screen after the save, saying the change was made.' );
		$this->assertSame( 'completed', $order->get_status(), 'The notice does not hold the order back.' );
		$this->assertEqualsWithDelta( 20000.0, (float) $this->make( SelfServiceRenewal::class )->create_renewal_order_object( $sub_id )->get_total(), 0.001, 'A renewal created now bills the new amount.' );
	}

	public function test_only_the_manage_capability_changes_an_issued_orders_amount_and_only_when_confirmed(): void {
		$order = $this->issued_at_list( $this->order_for( 'Monthly' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$this->assertStringNotContainsString( AgreedAmount::CHANGE_FIELD, $this->render( $order ), 'A shop manager sees no action.' );
		$order = $this->change( $order, '20000' );
		$this->assertEqualsWithDelta( 50000.0, (float) $order->get_total(), 0.001, 'A shop manager\'s post is ignored.' );
		$this->assertEqualsWithDelta( 50000.0, $this->sub_total( $order ), 0.001 );
		$this->assertSame( '', (string) $order->get_meta( AgreedAmount::ORDER_META ) );
		wp_set_current_user( $this->admin );

		$order = $this->change( $order, '20000', false );
		$this->assertStringContainsString( 'tick "I understand this changes the order total and future renewals"', implode( ' ', $this->errors() ) );
		$this->assertEqualsWithDelta( 50000.0, (float) $order->get_total(), 0.001, 'Not confirmed: nothing changes.' );
		$this->assertEqualsWithDelta( 50000.0, $this->sub_total( $order ), 0.001 );
		$this->assertStringNotContainsString( 'Agreed amount changed', $this->notes( $order ) );
		$this->clear_errors();

		// The folded-away field is posted blank with every save: nothing happens.
		$order = $this->change( $order, '', true, true );
		$this->assertSame( array(), $this->errors() );
		$this->assertSame( array(), $this->mails );
		$this->assertEqualsWithDelta( 50000.0, (float) $order->get_total(), 0.001 );

		// The plain field is still ignored on an issued order.
		$order = $this->agreed( $order, '20000' );
		$this->assertEqualsWithDelta( 50000.0, (float) $order->get_total(), 0.001 );

		// Before every licence is issued the order's own field sets it; the change action does nothing.
		$open = $this->change( $this->order_for( 'Monthly' ), '20000' );
		$this->assertSame( '', (string) $open->get_meta( AgreedAmount::ORDER_META ) );
		$this->assertEqualsWithDelta( 50000.0, (float) $open->get_total(), 0.001 );
		$part = $this->agreed( $this->two_line_order(), '40000' );
		$this->fail_monthly_generator( true );
		wc_get_order( $part->get_id() )->update_status( 'completed' );
		$this->fail_monthly_generator( false );
		$part = $this->change( wc_get_order( $part->get_id() ), '10000' );
		$this->assertSame( '40000', (string) $part->get_meta( AgreedAmount::ORDER_META ), 'A partly issued order: not changed.' );
		$this->assertEqualsWithDelta( 40000.0, (float) $part->get_total(), 0.001 );
		$this->assertSame( 'ok', AgreedAmount::saved_split( $part )['state'] );
	}

	public function test_changing_an_issued_orders_amount_is_validated(): void {
		$order = $this->issued_at_list( $this->order_for( 'Monthly' ) );
		$cases = array(
			'50001' => 'more than the list price of the order\'s licences and add-ons (' . $this->money( 50000 ) . ')',
			'0'     => 'would leave',
			'ten'   => 'must be a whole number',
			'20.5'  => 'must be a whole number',
			'-5'    => 'must be a whole number',
		);
		foreach ( $cases as $amount => $why ) {
			$this->clear_errors();
			$order = $this->change( $order, (string) $amount );
			$this->assertStringContainsString( $why, implode( ' ', $this->errors() ), "{$amount}: refused." );
			$this->assertEqualsWithDelta( 50000.0, (float) $order->get_total(), 0.001, "{$amount}: nothing changed." );
			$this->assertEqualsWithDelta( 50000.0, $this->sub_total( $order ), 0.001 );
		}

		// A licence paid once may go to 0.
		$this->clear_errors();
		$life = $this->change( $this->issued_at_list( $this->order_for( 'Lifetime' ) ), '0' );
		$this->assert_changed( 0 );
		$this->assertEqualsWithDelta( 0.0, (float) $life->get_total(), 0.001 );

		// A quantity other than 1 is refused.
		$two = $this->issued_at_list( $this->order_for( 'Lifetime', 2 ) );
		$this->assertStringContainsString( 'Cannot be changed:', $this->render( $two ) );
		$two = $this->change( $two, '35000' );
		$this->assertStringContainsString( 'its quantity is not 1', implode( ' ', $this->errors() ) );
		$this->assertEqualsWithDelta( 100000.0, (float) $two->get_total(), 0.001 );
		$this->clear_errors();

		// So is an add-on for a licence the customer already has.
		$addon = wc_create_order( array( 'customer_id' => $this->create_customer() ) );
		$line  = $addon->get_item( $addon->add_product( $this->product, 1 ) );
		$line->add_meta_data( '_wplm_extras', wp_json_encode( array( 'items' => array() ) ), true );
		$line->add_meta_data( '_wplm_addon_license_id', 1, true );
		$line->add_meta_data( '_wplm_entitlement_ids', '[1]', true );
		$line->set_subtotal( '1500' );
		$line->set_total( '1500' );
		$line->save();
		$addon->calculate_totals();
		$addon->set_status( 'completed' );
		$addon->save();
		$addon = $this->change( wc_get_order( $addon->get_id() ), '1000' );
		$this->assertStringContainsString( 'it adds to a licence the customer already has', implode( ' ', $this->errors() ) );
		$this->assertEqualsWithDelta( 1500.0, (float) $addon->get_total(), 0.001 );
		$this->clear_errors();

		// A coupon from checkout does not refuse: the amount typed is the licence lines' whole price.
		$this->coupon( 'launch5000', 5000 );
		$coupon = $this->order_for( 'Lifetime' );
		$coupon->apply_coupon( 'launch5000' );
		$coupon = $this->issued_at_list( wc_get_order( $coupon->get_id() ) );
		$this->assertEqualsWithDelta( 45000.0, (float) $coupon->get_total(), 0.001 );
		$coupon = $this->change( $coupon, '35000' );
		$this->assert_changed( 35000 );
		$this->assertEqualsWithDelta( 35000.0, (float) $coupon->get_total(), 0.001 );
		$this->assertStringContainsString( 'changed from ' . $this->money( 45000 ) . ' to ' . $this->money( 35000 ), $this->notes( $coupon ) );
		$this->assertStringContainsString( 'The coupon (launch5000) stays on the order', $this->notes( $coupon ) );

		// A sign-up fee charged at checkout is not weighed (the cap is the price per period), and the line
		// never goes below the fee it was charged. The fee is the one charged (the subscription's), not the
		// licence type's now.
		$fee = $this->issued_at_list( $this->order_for( 'Yearly with fee' ) );
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'wplm_packages', array( 'signup_fee' => 3000 ), array( 'id' => $this->package( 'Yearly with fee' )->id ) );
		wp_cache_flush();
		$fee = $this->change( $fee, '6000' );
		$this->assertStringContainsString( 'per billing period (' . $this->money( 5000 ) . '); sign-up fees are waived', implode( ' ', $this->errors() ) );
		$this->clear_errors();
		$fee = $this->change( $fee, '1500' );
		$this->assertStringContainsString( 'was charged a sign-up fee of ' . $this->money( 2000 ) . ' at checkout, and this amount would take the line to ' . $this->money( 1500 ), implode( ' ', $this->errors() ) );
		$this->assertEqualsWithDelta( 7000.0, (float) $fee->get_total(), 0.001, 'Refused: the order keeps what it charged.' );
		$this->assertEqualsWithDelta( 5000.0, $this->sub_total( $fee ), 0.001 );
		$this->clear_errors();
		$fee = $this->change( $fee, '4500' );
		$this->assert_changed( 4500 );
		$this->assertEqualsWithDelta( 4500.0, (float) $fee->get_total(), 0.001, 'Weighed at the 2,000 fee charged: list 5,000 a year.' );
		$fee = $this->change( $fee, '4000' );
		$this->assert_changed( 4000 );
		$this->assertEqualsWithDelta( 4000.0, (float) $fee->get_total(), 0.001 );
		$this->assertEqualsWithDelta( 7000.0, (float) $this->line( $fee )->get_subtotal(), 0.001, 'Subtotal: the list first payment it recorded.' );
		$this->assertEqualsWithDelta( 4000.0, $this->sub_total( $fee ), 0.001 );

		// An order agreed at 1.4.0 keeps the list prices its signed split weighed, whatever its lines say.
		$signed = $this->agreed( $this->order_for( 'Monthly' ), '20000', array(), 'completed' );
		$item   = $this->line( $signed );
		$item->update_meta_data( AgreedAmount::LIST_META, '90000' );
		$item->save();
		$signed = $this->change( wc_get_order( $signed->get_id() ), '60000' );
		$this->assertStringContainsString( 'more than the list price of the order\'s licences and add-ons (' . $this->money( 50000 ) . ')', implode( ' ', $this->errors() ) );
		$this->assertEqualsWithDelta( 20000.0, (float) $signed->get_total(), 0.001 );
		$this->clear_errors();

		// A subscription whose items no longer match the order is left to its own screen.
		$repo   = $this->make( \WPLM\Repositories\SubscriptionRepository::class );
		$hand   = $this->issued_at_list( $this->order_for( 'Monthly' ) );
		$sub_id = (int) $this->line( $hand )->get_meta( '_wplm_subscription_id' );
		$repo->add_item(
			$sub_id,
			array(
				'product_id' => 0,
				'line_total' => -5000,
				'meta'       => array( 'adjustment' => true ),
			)
		);
		$hand = $this->change( $hand, '20000' );
		$this->assertStringContainsString( 'Subscription #' . $sub_id . ' has an adjustment item', implode( ' ', $this->errors() ) );
		$this->assertEqualsWithDelta( 50000.0, (float) $hand->get_total(), 0.001, 'Nothing changed.' );
		$this->clear_errors();
		$moved  = $this->issued_at_list( $this->order_for( 'Monthly' ) );
		$sub_id = (int) $this->line( $moved )->get_meta( '_wplm_subscription_id' );
		$plan   = $this->subscription_items( $sub_id )[0];
		$repo->update_item( $plan->id, array( 'meta' => array_merge( $plan->meta, array( 'order_item_id' => 999999 ) ) ) );
		$moved = $this->change( $moved, '20000' );
		$this->assertStringContainsString( 'no longer bills the licence type', implode( ' ', $this->errors() ) );
		$this->assertEqualsWithDelta( 50000.0, (float) $moved->get_total(), 0.001 );
		$this->clear_errors();

		// Nor does a free trial: the order keeps what it charged at checkout (nothing), only its renewals
		// change.
		$trial = $this->issued_at_list( $this->order_for( 'Monthly with trial' ) );
		$this->assertEqualsWithDelta( 0.0, (float) $this->line( $trial )->get_total(), 0.001, 'The trial line charged nothing.' );
		// Called directly (the order screen's own item save recalculates first): the change itself leaves
		// the order's totals as they were, here the 10 the fixture stored.
		$before = (float) $trial->get_total();
		$this->assertNotEqualsWithDelta( 0.0, $before, 0.001, 'The fixture stores a total its lines do not add up to.' );
		$errors = $this->agreed_amount()->save( $trial, null, null, array( 'amount' => '5000', 'confirm' => true, 'email' => false ) );
		$this->assertSame( array(), $errors );
		$this->assertEqualsWithDelta( $before, (float) wc_get_order( $trial->get_id() )->get_total(), 0.001, 'The change does not recalculate an order whose only line is a free trial.' );
		$this->assertEqualsWithDelta( 5000.0, $this->sub_total( $trial ), 0.001 );
		$trial = $this->change( wc_get_order( $trial->get_id() ), '4000' );
		$this->assert_changed( 4000 );
		$this->assertEqualsWithDelta( 0.0, (float) $trial->get_total(), 0.001, 'Through the screen: what the line charged (nothing), not the share.' );
		$this->assertEqualsWithDelta( 0.0, (float) $this->line( $trial )->get_total(), 0.001 );
		$this->assertEqualsWithDelta( 4000.0, $this->sub_total( $trial ), 0.001, 'Its renewals bill the new share.' );
		$this->assertStringContainsString( 'started with a free trial, so the order keeps what it charged at checkout (' . $this->money( 0 ) . ': nothing for the licence); its renewals bill ' . $this->money( 4000 ) . ', every month.', $this->notes( $trial ) );
		$this->assertSame( '', (string) $trial->get_meta( AgreedAmount::RECEIVED_META ) );
		$this->assertSame( 'ok', AgreedAmount::saved_split( $trial )['state'] );
		$trial = $this->change( $trial, '3000' );
		$this->assert_changed( 3000 );
		$this->assertStringContainsString( 'changed from ' . $this->money( 4000 ) . ' to ' . $this->money( 3000 ), $this->notes( $trial ) );
		$this->assertEqualsWithDelta( 3000.0, $this->sub_total( $trial ), 0.001 );
		$this->assertEqualsWithDelta( 0.0, (float) wc_get_order( $trial->get_id() )->get_total(), 0.001 );
	}

	public function test_a_subscription_that_no_longer_bills_what_the_order_sold_is_left_to_its_own_screen(): void {
		$repo  = $this->make( \WPLM\Repositories\SubscriptionRepository::class );
		$cases = array(
			'switched' => function ( int $sub_id ) use ( $repo ): void {
				$plan = $this->subscription_items( $sub_id )[0];
				$repo->update_item( $plan->id, array( 'meta' => array_merge( $plan->meta, array( 'switched' => true ) ) ) );
			},
			'schedule' => function ( int $sub_id ) use ( $repo ): void {
				$repo->update( $sub_id, array( 'billing_period' => 'year' ) );
			},
			'by hand'  => function ( int $sub_id ) use ( $repo ): void {
				$repo->update( $sub_id, array( 'recurring_total' => 35000 ) );
			},
		);
		$why   = array(
			'switched' => 'was switched to another plan since',
			'schedule' => 'now bills every year, not as this order sold it',
			'by hand'  => 'bills ' . $this->money( 35000 ) . ', set by hand (its items add up to ' . $this->money( 50000 ) . ')',
		);
		foreach ( $cases as $case => $alter ) {
			$this->clear_errors();
			$order  = $this->issued_at_list( $this->order_for( 'Monthly' ) );
			$sub_id = (int) $this->line( $order )->get_meta( '_wplm_subscription_id' );
			$alter( $sub_id );
			$order = $this->change( $order, '20000' );
			$this->assertStringContainsString( 'Subscription #' . $sub_id . ' ' . $why[ $case ] . ', so the agreed amount cannot be changed here. Change its Recurring Amount on the subscription screen.', implode( ' ', $this->errors() ), "{$case}: refused." );
			$this->assertEqualsWithDelta( 50000.0, (float) $order->get_total(), 0.001, "{$case}: the order is not changed." );
			$this->assertSame( 50000.0, round( $this->subscription_items( $sub_id )[0]->line_total, 2 ), "{$case}: nor the subscription." );
		}
	}

	public function test_the_amount_received_must_fit_and_the_invoice_goes_once_to_the_saved_address(): void {
		$order = $this->issued_at_list( $this->order_for( 'Lifetime' ) );
		$order = $this->save_screen( $order, array( AgreedAmount::RECEIVED_FIELD => '40000' ) );

		// 40,000 received does not fit a 35,000 order: nothing changes, nothing is emailed.
		$order = $this->change( $order, '35000', true, true );
		$this->assertStringContainsString( 'the amount received (' . $this->money( 40000 ) . ') is more than the order total it would leave (' . $this->money( 35000 ) . ')', implode( ' ', $this->errors() ) );
		$this->assertEqualsWithDelta( 50000.0, (float) $order->get_total(), 0.001 );
		$this->assertSame( '', (string) $order->get_meta( AgreedAmount::ORDER_META ) );
		$this->assertStringNotContainsString( 'Agreed amount changed', $this->notes( $order ) );
		$this->assertSame( array(), $this->mails, 'No email on a refusal.' );
		$this->clear_errors();

		// Posted with a lower amount received, and a new billing email: changed, and the invoice goes to
		// the address saved with it.
		$order = $this->change(
			$order,
			'35000',
			true,
			true,
			array(
				AgreedAmount::RECEIVED_FIELD => '30000',
				'_billing_email'             => 'accounts@example.org',
			)
		);
		$this->assert_changed( 35000 );
		$this->assertEqualsWithDelta( 35000.0, (float) $order->get_total(), 0.001 );
		$this->assertSame( '30000', (string) $order->get_meta( AgreedAmount::RECEIVED_META ) );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( 'accounts@example.org', is_array( $this->mails[0]['to'] ) ? $this->mails[0]['to'][0] : $this->mails[0]['to'] );

		// The same amount again: nothing changes, no second email.
		$order = $this->change( $order, '35000', true, true );
		$this->assertSame( array( 'The agreed amount is already ' . $this->money( 35000 ) . ': nothing changed.' ), $this->errors() );
		$this->assertCount( 1, $this->mails, 'No second email.' );
		$this->assertSame( 1, substr_count( $this->notes( $order ), 'Agreed amount changed' ) );
		$this->clear_errors();

		// Should the total the change leaves still not fit (tax rounding the estimate missed), the amount
		// received is refused and nothing is emailed.
		$lower = static function ( $and_taxes, $o ) {
			unset( $and_taxes );
			if ( '34000' === (string) $o->get_meta( AgreedAmount::ORDER_META ) ) {
				$o->set_total( 29000 ); // Only the total the change itself calculates.
			}
		};
		add_action( 'woocommerce_order_after_calculate_totals', $lower, 20, 2 );
		$this->change( $order, '34000', true, true, array( AgreedAmount::RECEIVED_FIELD => '30000' ) );
		remove_action( 'woocommerce_order_after_calculate_totals', $lower, 20 );
		$this->assertStringContainsString( $this->money( 30000 ), implode( ' ', $this->errors() ) );
		$this->assertStringNotContainsString( 'would leave', implode( ' ', $this->errors() ), 'Past the estimate: refused when the amount received is saved.' );
		$this->assertCount( 1, $this->mails, 'No email when the save has an error.' );
	}

	public function test_a_coupon_applied_or_removed_after_a_change_keeps_the_agreed_amount(): void {
		$this->coupon( 'after5000', 5000 );
		$order = $this->change( $this->issued_at_list( $this->order_for( 'Lifetime' ) ), '35000' );
		$this->assert_changed( 35000 );

		$order = wc_get_order( $order->get_id() );
		$order->apply_coupon( 'after5000' );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 35000.0, (float) $order->get_total(), 0.001, 'Applied: the agreed amount stays.' );
		$this->assertEqualsWithDelta( 35000.0, (float) $this->line( $order )->get_total(), 0.001 );

		$order->remove_coupon( 'after5000' );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 35000.0, (float) $order->get_total(), 0.001, 'Removed: the agreed amount stays.' );
		$order->calculate_totals();
		$this->assertEqualsWithDelta( 35000.0, (float) wc_get_order( $order->get_id() )->get_total(), 0.001, 'Recalculated: too.' );

		// A line total edited by hand goes back to its share, and the order note says so once.
		$item = $this->line( $order );
		$item->set_total( '12345' );
		$item->save();
		$order = wc_get_order( $order->get_id() );
		$order->calculate_totals();
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 35000.0, (float) $order->get_total(), 0.001 );
		$this->assertSame( 1, substr_count( $this->notes( $order ), 'kept at its agreed share ' . $this->money( 35000 ) . ' (its total was set to ' . $this->money( 12345 ) . ')' ) );
	}

	public function test_whether_a_line_was_a_free_trial_is_read_from_its_subscription_not_the_licence_type_now(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'wplm_packages';

		// R4: sold with a trial, the trial taken off the licence type since: the line still keeps its 0.
		$trial = $this->issued_at_list( $this->order_for( 'Monthly with trial' ) );
		$wpdb->update( $table, array( 'trial_days' => 0 ), array( 'id' => $this->package( 'Monthly with trial' )->id ) );
		wp_cache_flush();
		$trial = $this->change( $trial, '4000' );
		$this->assert_changed( 4000 );
		$this->assertEqualsWithDelta( 0.0, (float) $this->line( $trial )->get_total(), 0.001, 'The trial line keeps what it charged.' );
		$this->assertEqualsWithDelta( 0.0, (float) $trial->get_total(), 0.001 );
		$this->assertEqualsWithDelta( 4000.0, $this->sub_total( $trial ), 0.001 );

		// R4b: sold without a trial, a trial added to the licence type since: the line follows its share
		// and the order agrees with the subscription.
		$paid = $this->issued_at_list( $this->order_for( 'Monthly' ) );
		$wpdb->update( $table, array( 'trial_days' => 14 ), array( 'id' => $this->package( 'Monthly' )->id ) );
		wp_cache_flush();
		$paid = $this->change( $paid, '20000' );
		$this->assert_changed( 20000 );
		$this->assertEqualsWithDelta( 20000.0, (float) $this->line( $paid )->get_total(), 0.001 );
		$this->assertEqualsWithDelta( 20000.0, (float) $paid->get_total(), 0.001, 'The order total follows the share.' );
		$this->assertEqualsWithDelta( 20000.0, $this->sub_total( $paid ), 0.001, 'And agrees with the subscription.' );
	}

	public function test_after_the_keys_change_add_ons_still_waiting_on_an_issued_line_are_added_at_their_shares(): void {
		$order = $this->agreed( $this->order_with_extras( 'Monthly', array( 'module:factory', 'module:pos' ) ), '21000' );
		$break = true;
		add_action(
			'wplm_entitlement_saved',
			static function ( $line, $op ) use ( &$break ) {
				if ( $break && 'added' === $op && 'addon' === $line->source ) {
					$break = false;
					throw new \RuntimeException( 'database went away' );
				}
			},
			10,
			2
		);
		wc_get_order( $order->get_id() )->update_status( 'completed' );
		$item = $this->line( $order );
		$this->assertNotSame( '', (string) $item->get_meta( '_wplm_license_ids' ), 'The licence was issued.' );
		$this->assertSame( '', (string) $item->get_meta( '_wplm_entitlement_ids' ), 'Its add-ons are still waiting.' );
		$this->assertStringContainsString( 'Locked: the licence is issued.', $this->render( $order ), 'Every licence line is issued.' );

		add_filter( 'salt', static fn( $salt ) => $salt . '-rotated' );
		$order = wc_get_order( $order->get_id() );
		$order->update_status( 'processing' );
		$order->update_status( 'completed' );
		remove_all_filters( 'salt' );

		$item = $this->line( $order );
		$this->assertNotSame( '', (string) $item->get_meta( '_wplm_entitlement_ids' ), 'Added on the retry.' );
		$sub_id = (int) $item->get_meta( '_wplm_subscription_id' );
		$totals = array_map( static fn( $i ) => round( $i->line_total, 2 ), $this->subscription_items( $sub_id ) );
		sort( $totals );
		$this->assertSame( array( 594.0, 594.0, 19812.0 ), $totals, 'At their shares, read back from the line.' );
		$this->assertEqualsWithDelta( 21000.0, $this->sub_total( $order ), 0.001 );
	}

	public function test_add_ons_still_waiting_when_the_amount_changes_are_added_at_the_new_shares(): void {
		$order = $this->order_with_extras( 'Monthly', array( 'module:factory', 'module:pos' ) );
		$break = true;
		add_action(
			'wplm_entitlement_saved',
			static function ( $line, $op ) use ( &$break ) {
				if ( $break && 'added' === $op && 'addon' === $line->source ) {
					$break = false;
					throw new \RuntimeException( 'database went away' );
				}
			},
			10,
			2
		);
		wc_get_order( $order->get_id() )->update_status( 'completed' ); // At list price: no split.
		$order = wc_get_order( $order->get_id() );
		$this->assertNotSame( '', (string) $this->line( $order )->get_meta( '_wplm_license_ids' ), 'The licence was issued.' );
		$this->assertSame( '', (string) $this->line( $order )->get_meta( '_wplm_entitlement_ids' ), 'Its add-ons are still waiting.' );

		$order = $this->change( $order, '21000' );
		$this->assert_changed( 21000 );
		$this->assertStringNotContainsString( 'no longer billed', $this->notes( $order ) );
		$this->assertEqualsWithDelta( 19812.0, $this->sub_total( $order ), 0.001, 'The licence item now; the add-ons join at their shares.' );

		$order->update_status( 'processing' );
		$order->update_status( 'completed' );
		$sub_id = (int) $this->line( $order )->get_meta( '_wplm_subscription_id' );
		$totals = array_map( static fn( $i ) => round( $i->line_total, 2 ), $this->subscription_items( $sub_id ) );
		sort( $totals );
		$this->assertSame( array( 594.0, 594.0, 19812.0 ), $totals );
		$this->assertEqualsWithDelta( 21000.0, $this->sub_total( $order ), 0.001 );
	}

	public function test_the_rest_api_cannot_rename_the_agreed_amount_meta_by_its_row_id(): void {
		$order = $this->agreed( $this->order_for( 'Monthly' ), '20000' );
		$order->add_meta_data( '_shop_note', 'hello' );
		$order->save();
		$order = wc_get_order( $order->get_id() );
		$row   = static function ( $holder, string $key ): int {
			foreach ( $holder->get_meta_data() as $meta ) {
				if ( $key === $meta->key ) {
					return (int) $meta->id;
				}
			}
			return 0;
		};
		$put   = function ( array $body ) use ( $order ): int {
			$request = new \WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
			$request->set_body_params( $body );
			return rest_do_request( $request )->get_status();
		};

		$sig = (string) $order->get_meta( AgreedAmount::SIG_META );
		$this->assertSame( 400, $put( array( 'meta_data' => array( array( 'id' => $row( $order, AgreedAmount::SIG_META ), 'key' => '_renamed', 'value' => $sig ) ) ) ), 'An order row renamed away.' );
		$this->assertSame( 400, $put( array( 'meta_data' => array( array( 'id' => $row( $order, '_shop_note' ), 'key' => AgreedAmount::SIG_META, 'value' => $sig ) ) ) ), 'Another row renamed to one of its keys.' );
		$item = $this->line( $order );
		$this->assertSame(
			400,
			$put(
				array(
					'line_items' => array(
						array(
							'id'        => $item->get_id(),
							'meta_data' => array(
								array(
									'id'    => $row( $item, AgreedAmount::AMOUNT_META ),
									'key'   => '_renamed',
									'value' => '20000',
								),
							),
						),
					),
				)
			),
			'A line row renamed away.'
		);
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( $sig, (string) $order->get_meta( AgreedAmount::SIG_META ), 'Nothing stored.' );
		$this->assertSame( '20000', (string) $this->line( $order )->get_meta( AgreedAmount::AMOUNT_META ) );
		$this->assertSame( 'ok', AgreedAmount::saved_split( $order )['state'] );
		$this->assertSame( 200, $put( array( 'meta_data' => array( array( 'id' => $row( $order, '_shop_note' ), 'key' => '_shop_note', 'value' => 'changed' ) ) ) ), 'Other rows by id go through.' );
	}
}
