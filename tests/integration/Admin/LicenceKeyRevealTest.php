<?php
/**
 * Licence keys in full for administrators: the licences list (Show / Copy, Customer, Order) and the
 * order screen's "Licence keys" box.
 *
 * @package WPLM\Tests
 */

namespace WPLM\Tests\Integration\Admin;

use WPLM\Admin\KeyReveal;
use WPLM\Admin\Screens\LicenseListTable;
use WPLM\Integrations\WooCommerce\OrderMetaBox;
use WPLM\Repositories\LicenseRepository;
use WPLM\Tests\TestCase;

class LicenceKeyRevealTest extends TestCase {

	/** @var array{order:\WC_Order, license_id:int, subscription_id:int} */
	private array $bought;

	private string $key;

	private int $customer;

	public function set_up(): void {
		parent::set_up();
		KeyReveal::reset();
		set_current_screen( 'dashboard' );
		$plan           = $this->create_plan(
			array(
				array(
					'name'         => 'Lifetime',
					'billing_type' => 'lifetime',
					'price'        => 100,
				),
			)
		);
		$this->customer = $this->create_customer();
		wp_update_user(
			array(
				'ID'           => $this->customer,
				'display_name' => 'Ayesha Traders',
				'user_email'   => 'ayesha@example.org',
			)
		);
		$this->bought = $this->buy( $this->create_plan_product( $plan['plan_id'] ), $plan['packages'][0], $this->customer );
		$this->key    = $this->make( LicenseRepository::class )->find_by_id( $this->bought['license_id'] )->license_key;
		$this->assertGreaterThan( 8, strlen( $this->key ) );
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function as_role( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		KeyReveal::reset();
	}

	private function list_html(): string {
		$table = new LicenseListTable( $this->make( LicenseRepository::class ) );
		$table->prepare_items();
		ob_start();
		$table->display();
		return (string) ob_get_clean();
	}

	private function box(): OrderMetaBox {
		return new OrderMetaBox( $this->make( LicenseRepository::class ) );
	}

	private function box_html( \WC_Order $order ): string {
		ob_start();
		$this->box()->render( $order );
		return (string) ob_get_clean();
	}

	public function test_an_administrator_gets_the_masked_key_with_show_and_copy_and_customer_and_order_columns(): void {
		$this->as_role( 'administrator' );
		$html   = $this->list_html();
		$masked = esc_html( KeyReveal::masked( $this->key ) );

		$this->assertStringContainsString( '<code class="wplm-key-text">' . $masked . '</code>', $html, 'Masked on screen by default.' );
		$this->assertStringContainsString( 'data-wplm-key="' . esc_attr( $this->key ) . '"', $html, 'The full key, for Show / Copy.' );
		$this->assertStringContainsString( 'wplm-key-show', $html );
		$this->assertStringContainsString( 'wplm-key-copy', $html );
		$this->assertSame( 1, substr_count( $html, '<script>' ), 'The script is printed once.' );
		$this->assertDoesNotMatchRegularExpression( '/href="[^"]*' . preg_quote( rawurlencode( $this->key ), '/' ) . '/', $html, 'Never in a URL.' );
		$this->assertDoesNotMatchRegularExpression( '/href="[^"]*' . preg_quote( $this->key, '/' ) . '/', $html, 'Never in a URL.' );

		$this->assertStringContainsString( 'Ayesha Traders', $html, 'Customer column: the name…' );
		$this->assertStringContainsString( 'ayesha@example.org', $html, '…and the email…' );
		$this->assertStringContainsString( 'user-edit.php?user_id=' . $this->customer, $html, '…linked to the user.' );
		$order = $this->bought['order'];
		$this->assertStringContainsString( esc_url( $order->get_edit_order_url() ), $html, 'Order column: linked to the order.' );
		$this->assertStringContainsString( '>#' . $order->get_order_number() . '</a>', $html );
	}

	public function test_a_user_without_the_manage_capability_never_gets_the_full_key(): void {
		foreach ( array( 'shop_manager', 'editor' ) as $role ) {
			$this->as_role( $role );
			$html = $this->list_html();
			$this->assertStringContainsString( esc_html( KeyReveal::masked( $this->key ) ), $html, "{$role}: masked." );
			$this->assertStringNotContainsString( $this->key, $html, "{$role}: no full key anywhere in the page." );
			$this->assertStringNotContainsString( 'data-wplm-key', $html );

			$this->assertSame( '', $this->box_html( $this->bought['order'] ), "{$role}: no order box content." );
			$this->assertStringNotContainsString( $this->key, KeyReveal::html( $this->key ) );
		}
	}

	public function test_the_order_box_lists_the_keys_issued_for_that_order_by_order_id(): void {
		$this->as_role( 'administrator' );
		$repo = $this->make( LicenseRepository::class );

		// A second key for the same order with no order meta pointing at it, and one for another order.
		$generator = (int) get_option( 'wplm_default_generator_id', 0 );
		$keys      = $this->make( \WPLM\Services\GeneratorService::class )->generate_batch( $generator, 2 );
		$licences  = $this->make( \WPLM\Services\LicenseService::class );
		$extra     = $licences->create(
			array(
				'key_string' => $keys[0],
				'order_id'   => $this->bought['order']->get_id(),
				'user_id'    => $this->customer,
				'source'     => 1,
			)
		);
		$other     = $licences->create(
			array(
				'key_string' => $keys[1],
				'order_id'   => $this->bought['order']->get_id() + 1000,
				'user_id'    => $this->customer,
				'source'     => 1,
			)
		);

		$found = array_map( static fn( $l ) => $l->id, $this->box()->licences_for( $this->bought['order']->get_id() ) );
		$this->assertSame( array( $this->bought['license_id'], $extra->id ), $found );

		$html = $this->box_html( $this->bought['order'] );
		$this->assertStringContainsString( 'data-wplm-key="' . esc_attr( $this->key ) . '"', $html );
		$this->assertStringContainsString( 'data-wplm-key="' . esc_attr( $repo->find_by_id( $extra->id )->license_key ) . '"', $html );
		$this->assertStringNotContainsString( $repo->find_by_id( $other->id )->license_key, $html, 'Another order\'s key is not listed.' );
		$this->assertStringContainsString( esc_html( KeyReveal::masked( $this->key ) ), $html, 'Masked by default.' );
		$this->assertStringContainsString( 'wplm-key-copy', $html );

		$empty = wc_create_order( array( 'customer_id' => $this->customer ) );
		$this->assertStringContainsString( 'No licence keys issued for this order.', $this->box_html( $empty ) );
	}

	public function test_the_order_box_is_registered_for_administrators_only(): void {
		global $wp_meta_boxes;
		$this->as_role( 'shop_manager' );
		$wp_meta_boxes = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->box()->add_meta_box();
		$this->assertEmpty( $wp_meta_boxes['shop_order']['side']['high']['wplm-order-licenses'] ?? null );

		$this->as_role( 'administrator' );
		$this->box()->add_meta_box();
		$this->assertSame( 'Licence keys', $wp_meta_boxes['shop_order']['side']['high']['wplm-order-licenses']['title'] ?? null );
	}
}
