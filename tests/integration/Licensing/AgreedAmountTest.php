<?php
/**
 * Agreed amount (a plan line sold below list price) and amount received, on the order screen.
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
	 * @param array       $fields Posted fields (wplm_agreed_amount[...], wplm_amount_received).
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
		$item = $this->line( $order );
		return $this->save_screen( $order, array( AgreedAmount::FIELD => array( $item->get_id() => $amount ) ) + $more, $status );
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

		$this->assertStringContainsString( 'Agreed amount ' . $this->money( 20000 ) . ' for "Licensed product" (list ' . $this->money( 50000 ) . ').', $this->notes( $order ) );
		$this->assertStringContainsString( 'Paid once.', $this->notes( $order ), 'A lifetime licence is paid once.' );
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
		$this->assertStringContainsString( 'Renewals bill ' . $this->money( 20000 ) . ', every month.', $this->notes( $order ) );
	}

	public function test_a_sign_up_fee_is_waived_and_the_cap_is_the_price_per_period(): void {
		$order = $this->order_for( 'Yearly with fee' );
		$order = $this->agreed( $order, '6000' ); // Above 5,000 a year, below the 7,000 first payment.
		$this->assertSame( '', (string) $this->line( $order )->get_meta( AgreedAmount::AMOUNT_META ), 'Refused: a renewal would cost more than list.' );
		$this->assertStringContainsString( 'more than its list price per billing period', implode( ' ', $this->errors() ) );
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
		$this->assertEqualsWithDelta( 20000.0, (float) $order->get_total(), 0.001 );
		$this->assertEqualsWithDelta( 20000.0, $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( $sub )->recurring_total, 0.001 );

		ob_start();
		$this->feature()->render_item( $item->get_id(), $this->line( $order ), null );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Locked: the licence is issued.', $html );
		$this->assertStringNotContainsString( '<input', $html, 'Read-only.' );

		ob_start();
		$this->feature()->render_item( $item->get_id(), $this->line( $this->order_for( 'Monthly' ) ), null );
		$this->assertStringContainsString( 'name="wplm_agreed_amount[', ob_get_clean(), 'Before fulfilment: a field.' );
	}

	public function test_lines_that_cannot_take_an_agreed_amount_say_why(): void {
		$trial = $this->order_for( 'Monthly with trial' );
		ob_start();
		$this->feature()->render_item( $this->line( $trial )->get_id(), $this->line( $trial ), null );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'not available, because its licence type starts with a free trial', $html );
		$this->assertStringNotContainsString( '<input', $html );
		$this->agreed( $trial, '1000' );
		$this->assertStringContainsString( 'free trial', implode( ' ', $this->errors() ) );
		$this->clear_errors();

		$two = $this->order_for( 'Lifetime', 2 );
		$this->agreed( $two, '1000' );
		$this->assertStringContainsString( 'quantity is not 1', implode( ' ', $this->errors() ) );
		$this->assertSame( '', (string) $this->line( $two )->get_meta( AgreedAmount::AMOUNT_META ) );
	}

	public function test_an_unreadable_agreed_price_never_issues_the_licence_at_list_price(): void {
		$order = $this->agreed( $this->order_for( 'Monthly' ), '20000' );
		$item  = $this->line( $order );
		$item->update_meta_data( AgreedAmount::PRICE_META, 'garbage' );
		$item->save();

		wc_get_order( $order->get_id() )->update_status( 'completed' );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', (string) $this->line( $order )->get_meta( '_wplm_license_ids' ), 'No licence at list price.' );
		$this->assertSame( '', (string) $order->get_meta( '_wplm_plan_fulfilled' ), 'Retryable.' );
		$this->assertStringContainsString( 'no readable price', $this->notes( $order ) );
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

	public function test_with_extras_the_discount_comes_off_the_licence_type_and_renewals_bill_the_agreed_amount(): void {
		add_filter(
			'wplm_package_extras',
			static function ( $offers, $ctx ) {
				$offers[] = array(
					'id'         => 'module:factory',
					'label'      => 'Factory',
					'group'      => 'module',
					'unit_price' => 'month' === $ctx['billing'] ? 1500 : 15000,
					'max_qty'    => 1,
					'lines'      => array(
						array(
							'kind' => 'module',
							'code' => 'factory',
							'qty'  => 1,
						),
					),
				);
				return $offers;
			},
			10,
			2
		);
		wc_load_cart();
		WC()->cart->empty_cart();
		$customer = $this->create_customer();
		wp_set_current_user( $customer );
		$_POST['wplm_package_id'] = (string) $this->package( 'Monthly' )->id;
		$_POST['wplm_extras']     = array( 'module:factory' => '1' );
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
		$this->assertEqualsWithDelta( 51500.0, (float) $order->get_total(), 0.001, 'List: 50,000 + Factory 1,500 a month.' );

		$this->agreed( $order, '1000' );
		$this->assertStringContainsString( 'below its add-ons', implode( ' ', $this->errors() ) );
		$this->clear_errors();

		$order = $this->agreed( $order, '21500', array(), 'completed' );
		$this->assertSame( array(), $this->errors() );
		$item = $this->line( $order );
		$this->assertSame( '20000', (string) $item->get_meta( AgreedAmount::PRICE_META ), 'The licence type: agreed amount less the add-ons.' );
		$this->assertEqualsWithDelta( 21500.0, (float) $order->get_total(), 0.001 );
		$sub_id = (int) $item->get_meta( '_wplm_subscription_id' );
		$sub    = $this->make( \WPLM\Services\Subscriptions\SubscriptionService::class )->get( $sub_id );
		$this->assertEqualsWithDelta( 21500.0, $sub->recurring_total, 0.001, 'Licence type 20,000 + Factory 1,500.' );
		$totals = array_map( static fn( $i ) => round( $i->line_total, 2 ), $this->subscription_items( $sub_id ) );
		sort( $totals );
		$this->assertSame( array( 1500.0, 20000.0 ), $totals );
		$renewal = $this->make( SelfServiceRenewal::class )->create_renewal_order_object( $sub_id );
		$this->assertEqualsWithDelta( 21500.0, (float) $renewal->get_total(), 0.001 );
	}

	public function test_with_prices_entered_including_tax_the_customer_pays_exactly_the_agreed_amount(): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_tax_display_cart', 'incl' );
		update_option( 'woocommerce_default_country', 'PK' );
		\WC_Tax::_insert_tax_rate(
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
}
