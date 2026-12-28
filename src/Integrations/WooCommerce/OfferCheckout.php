<?php
/**
 * Offers in the cart, at checkout and on the order: the offer price, the coupon rule, the order line's
 * record of the offer, and the "<Offer> discount" row of invoices and emails.
 *
 * @package WPLM\Integrations\WooCommerce
 */

namespace WPLM\Integrations\WooCommerce;

defined( 'ABSPATH' ) || exit;

use WPLM\Services\OfferService;

/**
 * **Cart.** {@see PlanCheckout::apply_package_price()} prices each licence line at its list price and asks
 * {@see self::settle()} for the offer price. The cart item keeps the terms it was priced at
 * (`wplm_offer`), worked out again on every total, so a cart made during an offer goes back to list price
 * once it ends, even when the product page the customer saw was cached. The customer is told (once) and
 * a checkout started on a cart priced at the offer is stopped once, so nobody pays list price unawares.
 *
 * **Coupons do not stack with an offer: on each licence line the better price wins.** A coupon's saving on
 * the line at list price ({@see \WC_Discounts}) is compared with the offer's saving on today's payment;
 * the offer wins a tie. Where the offer wins, coupons skip the line; where the coupon wins, the line is
 * at list price and the coupon applies. The line says which, and why. A coupon is paid once: a line where
 * the coupon won renews at list price, as any coupon line does. (On WooCommerce before 8.8, which cannot
 * keep a coupon off one line, any coupon in the cart puts every line at list price.)
 *
 * **Checkout.** The order line is stamped again at the moment it is made: an offer that has ended in the
 * meantime stops the checkout with a message instead of charging a price that no longer exists. The line
 * keeps its list price as its subtotal and the offer price as its total (with a sign-up fee in full in
 * both), so the order, the admin screen, every email and the invoice show the list price, the
 * "<Offer> discount" and the total. The terms are recorded on the line (`_wplm_offer_id`, `_wplm_offer`),
 * the offers on the order (`_wplm_offers`), and fulfilment sells the licence at them
 * ({@see PlanCheckout::sold_at_agreed_amount()}): the subscription's recurring total and its item bill the
 * offer price, so every renewal does. An order placed during the offer keeps it when it is paid or
 * completed later. An agreed amount set on the order screen overrides the offer.
 */
class OfferCheckout {

	/** @var OfferService */
	private OfferService $offers;

	/** @var bool While a coupon's saving at list price is being worked out, coupons see every line. */
	private bool $measuring = false;

	/** @var array<int, float> REST order lines sold at an offer in this request (object id => line total). */
	private static array $rest_lines = array();

	/** @var array<int, true> Lines already noted as not sold at their offer (per request). */
	private static array $noted = array();

	/**
	 * @param OfferService $offers Offers.
	 */
	public function __construct( OfferService $offers ) {
		$this->offers = $offers;
	}

	/** Register the hooks. */
	public function register(): void {
		add_filter( 'woocommerce_coupon_get_items_to_apply', array( $this, 'skip_offer_lines' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_price', array( $this, 'cart_item_price' ), 20, 2 );
		add_filter( 'woocommerce_cart_item_subtotal', array( $this, 'cart_item_subtotal' ), 20, 2 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'cart_item_data' ), 11, 2 );
		add_action( 'woocommerce_check_cart_items', array( $this, 'check_cart_items' ) );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'stamp_line' ), 20, 4 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'classic_discount_total' ), 20, 1 );
		add_action( 'woocommerce_checkout_order_created', array( $this, 'count_uses' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'count_uses' ), 10, 1 );
		add_filter( 'woocommerce_get_order_item_totals', array( $this, 'order_item_totals' ), 15, 3 );
		add_action( 'woocommerce_admin_order_totals_after_discount', array( $this, 'admin_totals' ), 10, 1 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( $this, 'hidden_item_meta' ) );
		add_filter( 'woocommerce_order_item_get_formatted_meta_data', array( $this, 'hide_overridden_offer' ), 10, 2 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'refuse_rest_request' ), 10, 3 );
		add_filter( 'woocommerce_rest_pre_insert_shop_order_object', array( $this, 'rest_order' ), 20, 3 );
		add_action( 'woocommerce_rest_insert_shop_order_object', array( $this, 'rest_order_created' ), 10, 3 );
		add_action( 'woocommerce_order_before_calculate_totals', array( $this, 'keep_rest_offer_totals' ), 10, 2 );
	}

	// -------------------------------------------------------------------------
	// Cart
	// -------------------------------------------------------------------------

	/**
	 * Price the cart's licence lines: each at its offer price, unless a coupon saves the customer more on
	 * that line. Called by {@see PlanCheckout::apply_package_price()} with every licence line's list
	 * price set already.
	 *
	 * @param \WC_Cart $cart  The cart.
	 * @param array    $lines Cart item key => array{list: float (first payment, one unit), terms: array|null}.
	 * @return void
	 */
	public function settle( \WC_Cart $cart, array $lines ): void {
		$contents = $cart->get_cart_contents();
		$coupons  = $cart->get_coupons();
		$offered  = array_filter( $lines, static fn( array $l ): bool => null !== $l['terms'] );
		$winner   = array_fill_keys( array_keys( $offered ), 'offer' );

		if ( array() !== $offered && array() !== $coupons ) {
			if ( ! self::can_skip_lines() ) {
				$winner = array_fill_keys( array_keys( $offered ), 'coupon' );
			} else {
				// What the coupons would save on each line at list price (the lines are at list now).
				$this->measuring = true;
				try {
					$discounts = new \WC_Discounts( $cart );
					foreach ( $coupons as $coupon ) {
						$discounts->apply_coupon( $coupon, false );
					}
					$by_item = $discounts->get_discounts_by_item();
				} finally {
					$this->measuring = false;
				}
				foreach ( $offered as $key => $line ) {
					$qty    = max( 1, (int) ( $contents[ $key ]['quantity'] ?? 1 ) );
					$saving = self::offer_saving( $line['terms'] ) * $qty;
					if ( (float) ( $by_item[ $key ] ?? 0 ) > $saving + 0.00001 ) {
						$winner[ $key ] = 'coupon';
					}
				}
			}
		}

		foreach ( $lines as $key => $line ) {
			if ( ! isset( $contents[ $key ] ) ) {
				continue;
			}
			$had = is_array( $contents[ $key ]['wplm_offer'] ?? null ) ? $contents[ $key ]['wplm_offer'] : null;
			unset( $contents[ $key ]['wplm_offer'], $contents[ $key ]['wplm_offer_lost'] );
			if ( null !== $line['terms'] && 'offer' === ( $winner[ $key ] ?? '' ) ) {
				$contents[ $key ]['data']->set_price( $line['terms']['offer_first'] );
				$contents[ $key ]['wplm_offer'] = $line['terms'];
				unset( $contents[ $key ]['wplm_offer_ended'] );
				continue;
			}
			$contents[ $key ]['data']->set_price( $line['list'] );
			if ( null !== $line['terms'] ) {
				$contents[ $key ]['wplm_offer_lost'] = (string) $line['terms']['name']; // A coupon saves more.
			} elseif ( null !== $had ) {
				// Priced at an offer before, not now: it ended (or no longer covers this licence type).
				$contents[ $key ]['wplm_offer_ended'] = (string) ( $had['name'] ?? '' );
			}
		}
		$cart->set_cart_contents( $contents );
	}

	/** Whether WooCommerce can keep a coupon off one line (`woocommerce_coupon_get_items_to_apply`, 8.8+). */
	private static function can_skip_lines(): bool {
		return defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '8.8', '>=' );
	}

	/**
	 * What an offer saves on one unit of a line, for weighing it against a coupon: the larger of what it
	 * takes off today's payment and off each later payment. Without a trial they are the same; with a
	 * trial today's payment is the sign-up fee (never cut), and the offer's saving is on every payment
	 * after the trial, so a coupon on the fee does not beat it just because it is the only saving today.
	 *
	 * @param array $terms Offer terms ({@see OfferService::terms()}).
	 * @return float
	 */
	public static function offer_saving( array $terms ): float {
		return max(
			(float) $terms['list_first'] - (float) $terms['offer_first'],
			(float) ( $terms['list_period'] ?? 0 ) - (float) ( $terms['offer_period'] ?? 0 )
		);
	}

	/**
	 * `woocommerce_coupon_get_items_to_apply`: a coupon skips a line sold at an offer.
	 *
	 * @param mixed $items  Items the coupon would apply to.
	 * @param mixed $coupon The coupon.
	 * @return mixed
	 */
	public function skip_offer_lines( $items, $coupon = null ) {
		unset( $coupon );
		if ( $this->measuring || ! is_array( $items ) ) {
			return $items;
		}
		return array_values(
			array_filter(
				$items,
				static fn( $item ): bool => ! ( is_object( $item ) && (
					( is_array( $item->object ?? null ) && is_array( $item->object['wplm_offer'] ?? null ) )
					|| ( ( $item->object ?? null ) instanceof \WC_Order_Item_Product && isset( self::$rest_lines[ spl_object_id( $item->object ) ] ) )
				) )
			)
		);
	}

	/**
	 * `woocommerce_cart_item_price`: the list price struck through beside the offer price.
	 *
	 * @param mixed $html      Price HTML.
	 * @param mixed $cart_item Cart item.
	 * @return mixed
	 */
	public function cart_item_price( $html, $cart_item ) {
		$terms = is_array( $cart_item ) && is_array( $cart_item['wplm_offer'] ?? null ) ? $cart_item['wplm_offer'] : null;
		if ( null === $terms || $terms['list_first'] <= $terms['offer_first'] || ! ( $cart_item['data'] ?? null ) instanceof \WC_Product ) {
			return $html;
		}
		$product = $cart_item['data'];
		return wc_format_sale_price(
			wc_get_price_to_display( $product, array( 'price' => $terms['list_first'] ) ),
			wc_get_price_to_display( $product, array( 'price' => $terms['offer_first'] ) )
		);
	}

	/**
	 * `woocommerce_cart_item_subtotal`: the same for the line's subtotal.
	 *
	 * @param mixed $html      Subtotal HTML.
	 * @param mixed $cart_item Cart item.
	 * @return mixed
	 */
	public function cart_item_subtotal( $html, $cart_item ) {
		$terms = is_array( $cart_item ) && is_array( $cart_item['wplm_offer'] ?? null ) ? $cart_item['wplm_offer'] : null;
		if ( null === $terms || $terms['list_first'] <= $terms['offer_first'] || ! ( $cart_item['data'] ?? null ) instanceof \WC_Product ) {
			return $html;
		}
		$product = $cart_item['data'];
		$qty     = max( 1, (int) ( $cart_item['quantity'] ?? 1 ) );
		return wc_format_sale_price(
			wc_get_price_to_display(
				$product,
				array(
					'price' => $terms['list_first'],
					'qty'   => $qty,
				)
			),
			wc_get_price_to_display(
				$product,
				array(
					'price' => $terms['offer_first'],
					'qty'   => $qty,
				)
			)
		);
	}

	/**
	 * `woocommerce_get_item_data`: what the offer does for the line, or why it does not.
	 *
	 * @param mixed $items     Item data rows.
	 * @param mixed $cart_item Cart item.
	 * @return mixed
	 */
	public function cart_item_data( $items, $cart_item ) {
		if ( ! is_array( $items ) || ! is_array( $cart_item ) ) {
			return $items;
		}
		if ( is_array( $cart_item['wplm_offer'] ?? null ) ) {
			$items[] = array(
				'key'   => __( 'Offer', 'wp-license-manager' ),
				'value' => self::describe( $cart_item['wplm_offer'] ),
			);
		} elseif ( '' !== (string) ( $cart_item['wplm_offer_lost'] ?? '' ) ) {
			$items[] = array(
				'key'   => __( 'Offer', 'wp-license-manager' ),
				/* translators: %s: offer name */
				'value' => sprintf( __( 'Your coupon saves you more than the %s on this licence, so the coupon is used instead. Offers and coupons do not combine.', 'wp-license-manager' ), (string) $cart_item['wplm_offer_lost'] ),
			);
		}
		return $items;
	}

	/**
	 * What the offer does, in words: "Ramazan Offer: 30% off. Renews at Rs 35,000 every year."
	 *
	 * @param array $terms {@see OfferService::terms()}.
	 * @return string
	 */
	public static function describe( array $terms ): string {
		$off = 'percent' === ( $terms['type'] ?? '' )
			/* translators: %s: percentage */
			? sprintf( __( '%s off', 'wp-license-manager' ), rtrim( rtrim( number_format( (float) $terms['amount'], 2, '.', '' ), '0' ), '.' ) . '%' )
			/* translators: %s: amount */
			: sprintf( __( '%s off', 'wp-license-manager' ), AgreedAmount::money( (float) $terms['amount'] ) );
		$text = sprintf( '%1$s: %2$s.', (string) $terms['name'], $off );
		if ( ! empty( $terms['recurring'] ) ) {
			/* translators: 1: offer price per period, 2: schedule (every year) */
			$text .= ' ' . sprintf( __( 'Renews at %1$s %2$s.', 'wp-license-manager' ), AgreedAmount::money( (float) $terms['offer_period'] ), (string) ( $terms['schedule'] ?? '' ) );
		}
		if ( ! empty( $terms['trial'] ) ) {
			$text .= ' ' . __( 'Nothing is charged for the trial; the offer price applies from the first payment after it.', 'wp-license-manager' );
		}
		return $text;
	}

	/**
	 * `woocommerce_check_cart_items`: a line priced at an offer that has ended since is now at list price.
	 * Said once, as an error, so a checkout started on the old price stops and the customer sees the new
	 * one before paying.
	 *
	 * @return void
	 */
	public function check_cart_items(): void {
		if ( ! function_exists( 'WC' ) || null === WC()->cart ) {
			return;
		}
		$contents = WC()->cart->get_cart_contents();
		$changed  = false;
		foreach ( $contents as $key => $item ) {
			$name = (string) ( $item['wplm_offer_ended'] ?? '' );
			if ( '' === $name ) {
				continue;
			}
			$product = ( $item['data'] ?? null ) instanceof \WC_Product ? $item['data']->get_name() : '';
			wc_add_notice(
				sprintf(
					/* translators: 1: offer name, 2: product name */
					__( 'The %1$s has ended, so "%2$s" is now at its list price. Please check your cart before you pay.', 'wp-license-manager' ),
					'' !== $name ? $name : __( 'offer', 'wp-license-manager' ),
					$product
				),
				'error'
			);
			unset( $contents[ $key ]['wplm_offer_ended'] );
			$changed = true;
		}
		if ( $changed ) {
			WC()->cart->set_cart_contents( $contents );
			if ( null !== WC()->session ) {
				WC()->cart->set_session();
			}
		}
	}

	// -------------------------------------------------------------------------
	// Checkout: the order line
	// -------------------------------------------------------------------------

	/**
	 * `woocommerce_checkout_create_order_line_item` (20, after {@see PlanCheckout::save_order_line_item()}):
	 * check the offer the cart line was priced at still applies at this moment, then record it: the terms
	 * on the line, the list price as its subtotal, the offer on the order.
	 *
	 * @param \WC_Order_Item_Product $item          The line.
	 * @param string                 $cart_item_key Cart item key.
	 * @param array                  $values        Cart item.
	 * @param \WC_Order              $order         The order.
	 * @return void
	 * @throws \Exception When the offer ended (or changed) since the cart was priced: the checkout stops.
	 */
	public function stamp_line( $item, $cart_item_key, $values, $order ): void {
		unset( $cart_item_key );
		$priced = is_array( $values ) && is_array( $values['wplm_offer'] ?? null ) ? $values['wplm_offer'] : null;
		if ( null === $priced || ! $item instanceof \WC_Order_Item_Product ) {
			return;
		}
		$terms = $this->line_offer( $item );
		if ( null === $terms || (int) $terms['offer_id'] !== (int) $priced['offer_id'] || abs( $terms['offer_first'] - (float) $priced['offer_first'] ) > 0.00001 ) {
			if ( function_exists( 'WC' ) && null !== WC()->cart ) {
				WC()->cart->calculate_totals(); // The cart shows the price that applies now.
			}
			$message = esc_html(
				sprintf(
					/* translators: %s: offer name */
					__( 'The %s has just ended, so your cart is now at list price. Please check it and place your order again.', 'wp-license-manager' ),
					(string) $priced['name']
				)
			);
			// The block checkout (Store API) shows a RouteException's message (a 409, like a cart error);
			// the classic checkout shows any exception's. Both extend \Exception.
			if ( class_exists( \Automattic\WooCommerce\StoreApi\Exceptions\RouteException::class ) ) {
				throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'wplm_offer_ended', $message, 409 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped above.
			}
			throw new \Exception( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped above.
		}
		self::record( $item, $terms, $order instanceof \WC_Order ? $order : null );
	}

	/**
	 * The offer a new order line would be sold at now (its licence type and its add-ons at list price), or
	 * null. Lines of add-on plans and packages built at purchase never take one.
	 *
	 * @param \WC_Order_Item_Product $item The line (with its `_wplm_package_id` and `_wplm_extras`).
	 * @return array|null
	 */
	public function line_offer( \WC_Order_Item_Product $item ): ?array {
		if ( '' !== (string) $item->get_meta( '_wplm_dynamic_package' ) || (int) $item->get_meta( '_wplm_addon_license_id' ) > 0 ) {
			return null;
		}
		$pkg_id = (int) $item->get_meta( '_wplm_package_id' );
		$pkg    = $pkg_id > 0 ? \WPLM\Plugin::get_instance()->container()->make( \WPLM\Repositories\PackageRepository::class )->find_by_id( $pkg_id ) : null;
		if ( null === $pkg ) {
			return null;
		}
		$extras = array();
		$json   = (string) $item->get_meta( '_wplm_extras' );
		if ( '' !== $json ) {
			$snapshot = json_decode( $json, true );
			if ( ! is_array( $snapshot ) || ! is_array( $snapshot['items'] ?? null ) ) {
				return null;
			}
			$pkg = clone $pkg;
			if ( isset( $snapshot['base_price'] ) && is_numeric( $snapshot['base_price'] ) ) {
				$pkg->price = (float) $snapshot['base_price'];
			}
			if ( isset( $snapshot['base_signup_fee'] ) && is_numeric( $snapshot['base_signup_fee'] ) ) {
				$pkg->signup_fee = (float) $snapshot['base_signup_fee'];
			}
			foreach ( $snapshot['items'] as $extra ) {
				$extras[] = is_array( $extra ) && is_numeric( $extra['amount'] ?? null ) ? (float) $extra['amount'] : 0.0;
			}
		}
		return self::with_schedule( $this->offers->best_for( $pkg, $extras ), $pkg );
	}

	/**
	 * Terms with what the customer is told about renewals (`recurring`, `schedule`).
	 *
	 * @param array|null               $terms Terms.
	 * @param \WPLM\Models\Package $pkg   The licence type.
	 * @return array|null
	 */
	public static function with_schedule( ?array $terms, \WPLM\Models\Package $pkg ): ?array {
		if ( null === $terms ) {
			return null;
		}
		$terms['recurring'] = $pkg->is_recurring();
		$terms['schedule']  = $pkg->is_recurring() ? \WPLM\Services\AddonService::schedule( max( 1, (int) $pkg->billing_interval ), (string) $pkg->billing_period ) : '';
		return $terms;
	}

	/**
	 * Record a line's offer: its terms (hidden meta), its name (shown), the list price as its subtotal
	 * (taxes in proportion), and the offer on the order.
	 *
	 * @param \WC_Order_Item_Product $item  The line.
	 * @param array                  $terms Its terms.
	 * @param \WC_Order|null         $order The order (not saved here).
	 * @return void
	 */
	public static function record( \WC_Order_Item_Product $item, array $terms, ?\WC_Order $order ): void {
		$item->update_meta_data( OfferService::META_ID, (string) (int) $terms['offer_id'] );
		$item->update_meta_data( OfferService::META_TERMS, (string) wp_json_encode( $terms ) );
		$item->update_meta_data( __( 'Offer', 'wp-license-manager' ), self::describe( $terms ) );

		$total = (float) $item->get_total();
		if ( $terms['offer_first'] > 0 && $terms['list_first'] > $terms['offer_first'] + 0.00001 && $total > 0 ) {
			$ratio     = $terms['list_first'] / $terms['offer_first'];
			$precision = function_exists( 'wc_get_rounding_precision' ) ? wc_get_rounding_precision() : 6;
			$item->set_subtotal( (string) round( $total * $ratio, $precision ) );
			$taxes = $item->get_taxes();
			if ( is_array( $taxes['total'] ?? null ) && array() !== $taxes['total'] ) {
				$taxes['subtotal'] = array();
				foreach ( $taxes['total'] as $rate => $tax ) {
					$taxes['subtotal'][ $rate ] = '' === $tax ? '' : round( (float) $tax * $ratio, $precision );
				}
				$item->set_taxes( $taxes );
			}
		}

		if ( null !== $order ) {
			$list = json_decode( (string) $order->get_meta( OfferService::ORDER_META ), true );
			$list = is_array( $list ) ? $list : array();
			$ids  = array_map( static fn( $o ) => (int) ( $o['id'] ?? 0 ), $list );
			if ( ! in_array( (int) $terms['offer_id'], $ids, true ) ) {
				$list[] = array(
					'id'   => (int) $terms['offer_id'],
					'name' => (string) $terms['name'],
				);
				$order->update_meta_data( OfferService::ORDER_META, (string) wp_json_encode( $list ) );
			}
		}
	}

	/**
	 * `woocommerce_checkout_create_order` (classic checkout): the order's discount total includes what the
	 * offers took off (their lines' subtotal less total), as WooCommerce counts a line's discount, so the
	 * lines' subtotals less the discount are the order total (gateways that list items rely on it). The
	 * block checkout recalculates the order's totals from its lines by itself.
	 *
	 * @param mixed $order The order (not saved yet).
	 * @return void
	 */
	public function classic_discount_total( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$discount = 0.0;
		$tax      = 0.0;
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product && '' !== (string) $item->get_meta( OfferService::META_TERMS ) ) {
				$discount += (float) $item->get_subtotal() - (float) $item->get_total();
				$tax      += (float) $item->get_subtotal_tax() - (float) $item->get_total_tax();
			}
		}
		if ( $discount <= 0 ) {
			return;
		}
		$order->set_discount_total( (string) ( (float) $order->get_discount_total() + $discount ) );
		$order->set_discount_tax( (string) ( (float) $order->get_discount_tax() + $tax ) );
	}

	/**
	 * After an order is placed: count one use of each offer it was sold at (once per order).
	 *
	 * @param mixed $order The order.
	 * @return void
	 */
	public function count_uses( $order ): void {
		if ( ! $order instanceof \WC_Order || '' !== (string) $order->get_meta( '_wplm_offers_counted' ) ) {
			return;
		}
		$list = json_decode( (string) $order->get_meta( OfferService::ORDER_META ), true );
		if ( ! is_array( $list ) || array() === $list ) {
			return;
		}
		foreach ( $list as $entry ) {
			if ( (int) ( $entry['id'] ?? 0 ) > 0 ) {
				$this->offers->repository()->count_use( (int) $entry['id'] );
			}
		}
		$order->update_meta_data( '_wplm_offers_counted', '1' );
		$order->save_meta_data();
	}

	// -------------------------------------------------------------------------
	// Orders placed over the REST API (another site's checkout)
	// -------------------------------------------------------------------------

	/**
	 * `woocommerce_rest_pre_insert_shop_order_object`: an order created over the WooCommerce REST API
	 * (for example by another site that sells through this shop) follows the cart's rules. Each licence
	 * line (`_wplm_package_id`, with its `_wplm_extras` snapshot if any) sent at its list price, or
	 * already at the offer price, is sold at the offer that applies now and recorded like a checkout
	 * line, so it renews at the offer price. A line at any other price is left as sent (a negotiated
	 * price). With coupons, each line gets whichever saves more, the offer winning a tie; the coupons
	 * then skip the lines sold at the offer, and a line the coupons won is at list price (they never
	 * combine). Before WooCommerce 8.8 a coupon cannot skip a line, so the coupons win.
	 *
	 * Re-checked at creation: a line may carry `_wplm_offer_seen`, the id of the offer the customer was
	 * shown (from `GET wplm/v1/offers`). If that offer is over (ended, switched off or deleted), the
	 * order is refused (409, `wplm_offer_ended`) and nothing is created, so the other site can show the
	 * price that applies now. An offer still on that does not price this line refuses nothing.
	 *
	 * @param mixed            $order    The order (not saved yet).
	 * @param \WP_REST_Request $request  The request.
	 * @param bool             $creating Whether it is being created.
	 * @return mixed The order, or a WP_Error.
	 */
	public function rest_order( $order, $request = null, $creating = false ) {
		if ( ! $creating || ! $order instanceof \WC_Order ) {
			return $order;
		}
		self::$rest_lines = array(); // One order at a time (a batch request creates several).
		$placed           = false;
		try {
			$result = $this->rest_order_lines( $order, $request );
			$placed = ! is_wp_error( $result );
			return $result;
		} finally {
			if ( ! $placed ) {
				self::$rest_lines = array(); // Refused: no line of it may keep an offer total.
			}
		}
	}

	/**
	 * The work of {@see rest_order()}.
	 *
	 * @param \WC_Order $order   The order (not saved yet).
	 * @param mixed     $request The request.
	 * @return \WC_Order|\WP_Error
	 */
	private function rest_order_lines( \WC_Order $order, $request ) {
		$codes = array();
		if ( $request instanceof \WP_REST_Request && is_array( $request['coupon_lines'] ) ) {
			foreach ( $request['coupon_lines'] as $line ) {
				if ( is_array( $line ) && '' !== (string) ( $line['code'] ?? '' ) ) {
					$codes[] = wc_format_coupon_code( wc_clean( (string) $line['code'] ) );
				}
			}
		}
		$saving = null;
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product || (int) $item->get_meta( '_wplm_package_id' ) <= 0 ) {
				continue;
			}
			$seen = (int) $item->get_meta( '_wplm_offer_seen' );
			$item->delete_meta_data( '_wplm_offer_seen' );
			$terms = $this->line_offer( $item );
			$shown = $seen > 0 ? $this->offers->repository()->find( $seen ) : null;
			if ( $seen > 0 && ( null === $shown || ! $shown->is_live( OfferService::now() ) ) ) {
				// Only an offer that is over (ended, switched off, deleted) refuses the order. One still
				// on that does not price this line (another licence type, too small a price) does not:
				// the line sells at whatever applies now, as the cart would.
				$offer = $shown;
				return new \WP_Error(
					'wplm_offer_ended',
					sprintf(
						/* translators: %s: offer name */
						__( 'The %s has ended, so this is now at its list price. Please check the price and order again.', 'wp-license-manager' ),
						null !== $offer ? $offer->name : __( 'offer', 'wp-license-manager' )
					),
					array( 'status' => 409 )
				);
			}
			if ( null === $terms ) {
				continue;
			}
			$qty   = max( 1, (int) $item->get_quantity() );
			$list  = (float) $terms['list_first'] * $qty;
			$offer = (float) $terms['offer_first'] * $qty;
			$total = (float) $item->get_total();
			if ( abs( $total - $list ) > 0.005 && abs( $total - $offer ) > 0.005 ) {
				continue; // A price of its own: left as sent.
			}
			if ( array() !== $codes ) {
				$saving = $saving ?? $this->coupon_savings( $order, $codes );
				if ( ! self::can_skip_lines() || ( $saving[ spl_object_id( $item ) ] ?? 0.0 ) > self::offer_saving( $terms ) * $qty + 0.00001 ) {
					$item->set_total( (string) $list ); // The coupons save more on it: at list price, for them.
					$item->set_subtotal( (string) $list );
					continue;
				}
			}
			$item->set_total( (string) $offer );
			$item->set_subtotal( (string) $offer );
			self::record( $item, $terms, $order );
			self::$rest_lines[ spl_object_id( $item ) ] = $offer;
		}
		return $order;
	}

	/**
	 * What the coupons would take off each line of an order at the prices sent, measured on a copy.
	 *
	 * @param \WC_Order $order The order.
	 * @param string[]  $codes Coupon codes.
	 * @return array<int, float> Line object id => saving.
	 */
	private function coupon_savings( \WC_Order $order, array $codes ): array {
		$probe = new \WC_Order();
		$probe->set_currency( $order->get_currency() );
		$probe->set_billing_email( $order->get_billing_email() );
		$map = array();
		$n   = 0;
		foreach ( $order->get_items() as $item ) {
			$copy = clone $item;
			$copy->set_id( ++$n );
			$probe->add_item( $copy );
			$map[ $n ] = spl_object_id( $item );
		}
		$discounts = new \WC_Discounts( $probe );
		foreach ( $codes as $code ) {
			$coupon = new \WC_Coupon( $code );
			if ( $coupon->get_id() > 0 ) {
				$discounts->apply_coupon( $coupon, false );
			}
		}
		$out = array();
		foreach ( $discounts->get_discounts_by_item() as $key => $amount ) {
			if ( isset( $map[ (int) $key ] ) ) {
				$out[ $map[ (int) $key ] ] = (float) $amount;
			}
		}
		return $out;
	}

	/**
	 * `woocommerce_order_before_calculate_totals`: WooCommerce resets each line to its subtotal before
	 * it applies coupons; a REST order's line sold at an offer keeps the offer price.
	 *
	 * @param mixed $and_taxes Whether taxes are recalculated.
	 * @param mixed $order     The order.
	 * @return void
	 */
	public function keep_rest_offer_totals( $and_taxes, $order = null ): void {
		unset( $and_taxes );
		if ( array() === self::$rest_lines || ! $order instanceof \WC_Order ) {
			return;
		}
		foreach ( $order->get_items() as $item ) {
			$id = spl_object_id( $item );
			if ( isset( self::$rest_lines[ $id ] ) ) {
				$item->set_total( (string) self::$rest_lines[ $id ] );
			}
		}
	}

	/**
	 * `woocommerce_rest_insert_shop_order_object`: count an offer's use once the order exists.
	 *
	 * @param mixed $order    The order.
	 * @param mixed $request  The request.
	 * @param bool  $creating Whether it was created.
	 * @return void
	 */
	public function rest_order_created( $order, $request = null, $creating = false ): void {
		unset( $request );
		self::$rest_lines = array();
		if ( $creating ) {
			$this->count_uses( $order );
		}
	}

	// -------------------------------------------------------------------------
	// Fulfilment
	// -------------------------------------------------------------------------

	/**
	 * The terms an order line sells at: those recorded on it at checkout, while the line still charges
	 * them. The offer's window is not checked: an order placed during the offer keeps it when it is
	 * completed later (a bank transfer, say). A line whose total no longer matches (a coupon or an edit on
	 * the order screen since) sells at list price, and the order note says so. Null at list price.
	 *
	 * @param \WC_Order              $order The order.
	 * @param \WC_Order_Item_Product $item  The line.
	 * @return array|null
	 */
	public static function sold_terms( \WC_Order $order, $item ): ?array {
		if ( ! $item instanceof \WC_Order_Item_Product ) {
			return null;
		}
		$json = (string) $item->get_meta( OfferService::META_TERMS );
		if ( '' === $json ) {
			return null;
		}
		$terms = json_decode( $json, true );
		$ok    = is_array( $terms ) && is_numeric( $terms['licence'] ?? null ) && is_numeric( $terms['offer_first'] ?? null )
			&& is_array( $terms['extras'] ?? null ) && is_numeric( $terms['licence_list'] ?? null )
			&& (float) $terms['licence'] >= 0 && (float) $terms['licence'] <= (float) $terms['licence_list'];
		if ( $ok ) {
			$qty      = max( 1, (int) $item->get_quantity() );
			$decimals = OfferService::decimals();
			$charged  = (float) $item->get_total() + ( $order->get_prices_include_tax() ? (float) $item->get_total_tax() : 0.0 );
			$slack    = max( 0.011, 0.5 * pow( 10, -$decimals ) + 0.01 );
			$ok       = abs( $charged - round( (float) $terms['offer_first'] * $qty, $decimals ) ) <= $slack;
		}
		if ( ! $ok ) {
			if ( ! isset( self::$noted[ $item->get_id() ] ) ) {
				self::$noted[ $item->get_id() ] = true;
				$order->add_order_note(
					sprintf(
						/* translators: 1: product name, 2: offer name */
						__( 'WPLM: "%1$s" was not sold at the %2$s: its total no longer matches the offer price (a coupon or a change on the order screen since checkout). It is issued at list price, and renews at list price.', 'wp-license-manager' ),
						$item->get_name(),
						is_array( $terms ) ? (string) ( $terms['name'] ?? '' ) : __( 'offer', 'wp-license-manager' )
					)
				);
			}
			return null;
		}
		$terms['licence'] = (float) $terms['licence'];
		$terms['extras']  = array_map( 'floatval', array_values( $terms['extras'] ) );
		return $terms;
	}

	// -------------------------------------------------------------------------
	// Invoices and emails
	// -------------------------------------------------------------------------

	/**
	 * What each offer took off an order: offer id => array{name, amount} (the lines' subtotal less total,
	 * with tax when shown with tax).
	 *
	 * @param \WC_Order $order       The order.
	 * @param string    $tax_display `incl` or `excl`.
	 * @return array<int, array{name: string, amount: float}>
	 */
	public static function discounts( \WC_Order $order, string $tax_display = 'excl' ): array {
		$out = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$terms = json_decode( (string) $item->get_meta( OfferService::META_TERMS ), true );
			if ( ! is_array( $terms ) ) {
				continue;
			}
			$amount = (float) $item->get_subtotal() - (float) $item->get_total();
			if ( 'incl' === $tax_display ) {
				$amount += (float) $item->get_subtotal_tax() - (float) $item->get_total_tax();
			}
			if ( $amount <= 0.000001 ) {
				continue;
			}
			$id = (int) ( $terms['offer_id'] ?? 0 );
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = array(
					'name'   => (string) ( $terms['name'] ?? '' ),
					'amount' => 0.0,
				);
			}
			$out[ $id ]['amount'] += $amount;
		}
		return $out;
	}

	/**
	 * `woocommerce_get_order_item_totals` (15): an order sold at an offer reads "List price", then
	 * "<Offer name> discount −X", then the total. A coupon's part (on other lines) keeps its own
	 * "Discount" row. An agreed amount set on the order screen overrides the offer: its discount row is
	 * left alone.
	 *
	 * @param mixed  $rows        Totals rows.
	 * @param mixed  $order       The order.
	 * @param string $tax_display `incl` or `excl`.
	 * @return mixed
	 */
	public function order_item_totals( $rows, $order = null, $tax_display = '' ) {
		if ( ! is_array( $rows ) || ! $order instanceof \WC_Order || '' === (string) $order->get_meta( OfferService::ORDER_META )
			|| '' !== (string) $order->get_meta( AgreedAmount::ORDER_META ) ) {
			return $rows;
		}
		$tax_display = 'incl' === $tax_display || ( '' === $tax_display && 'incl' === get_option( 'woocommerce_tax_display_cart' ) ) ? 'incl' : 'excl';
		$offers      = self::discounts( $order, $tax_display );
		if ( array() === $offers ) {
			return $rows;
		}
		$cur    = array( 'currency' => $order->get_currency() );
		$offer  = array_sum( array_column( $offers, 'amount' ) );
		$rest   = round( (float) $order->get_total_discount( 'excl' === $tax_display ) - $offer, 6 );
		$insert = array();
		foreach ( $offers as $id => $entry ) {
			$insert[ 'wplm_offer_' . $id ] = array(
				'type'  => 'discount',
				/* translators: %s: offer name */
				'label' => sprintf( __( '%s discount:', 'wp-license-manager' ), $entry['name'] ),
				'value' => '-' . wc_price( $entry['amount'], $cur ),
			);
		}
		if ( $rest > 0.005 ) {
			$insert['discount'] = array(
				'type'  => 'discount',
				'label' => __( 'Discount:', 'wp-license-manager' ),
				'value' => '-' . wc_price( $rest, $cur ),
			);
		} elseif ( isset( $rows['cart_subtotal'] ) ) {
			$rows['cart_subtotal']['label'] = __( 'List price:', 'wp-license-manager' );
		}
		$out  = array();
		$done = false;
		foreach ( $rows as $key => $row ) {
			if ( 'discount' === $key ) {
				$out += $insert;
				$done = true;
				continue;
			}
			$out[ $key ] = $row;
			if ( 'cart_subtotal' === $key && ! isset( $rows['discount'] ) ) {
				$out += $insert;
				$done = true;
			}
		}
		return $done ? $out : $insert + $out;
	}

	/**
	 * `woocommerce_admin_order_totals_after_discount`: the offers' part of the order's discount, on the
	 * order screen's totals.
	 *
	 * @param mixed $order_id The order.
	 * @return void
	 */
	public function admin_totals( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || '' !== (string) $order->get_meta( AgreedAmount::ORDER_META ) ) {
			return;
		}
		foreach ( self::discounts( $order ) as $entry ) {
			printf(
				'<tr><td class="label">%1$s</td><td width="1%%"></td><td class="total">-%2$s</td></tr>',
				/* translators: %s: offer name */
				esc_html( sprintf( __( '%s discount:', 'wp-license-manager' ), $entry['name'] ) ),
				wp_kses_post( wc_price( $entry['amount'], array( 'currency' => $order->get_currency() ) ) )
			);
		}
	}

	// -------------------------------------------------------------------------
	// Protection of the record
	// -------------------------------------------------------------------------

	/**
	 * `woocommerce_hidden_order_itemmeta`: the offer's line meta stays out of the line meta editor, which
	 * also refuses to save hidden keys.
	 *
	 * @param mixed $keys Hidden keys.
	 * @return array
	 */
	public function hidden_item_meta( $keys ): array {
		return array_values( array_unique( array_merge( (array) $keys, OfferService::ITEM_KEYS, array( '_wplm_offers_counted', '_wplm_offer_noted' ) ) ) );
	}

	/**
	 * `woocommerce_order_item_get_formatted_meta_data`: once an agreed amount overrides the offer, the
	 * line no longer says it is sold at the offer (on the order screen, invoices and emails).
	 *
	 * @param mixed $meta Formatted meta.
	 * @param mixed $item The line.
	 * @return mixed
	 */
	public function hide_overridden_offer( $meta, $item = null ) {
		if ( ! is_array( $meta ) || ! $item instanceof \WC_Order_Item_Product || '' === (string) $item->get_meta( OfferService::META_TERMS ) ) {
			return $meta;
		}
		$order = $item->get_order();
		if ( ! $order instanceof \WC_Order || '' === (string) $order->get_meta( AgreedAmount::ORDER_META ) ) {
			return $meta;
		}
		$label = __( 'Offer', 'wp-license-manager' );
		return array_filter( $meta, static fn( $m ): bool => ! ( is_object( $m ) && ( $m->key ?? '' ) === $label ) );
	}

	/**
	 * `rest_request_before_callbacks`: a WooCommerce orders request that changes an offer's record (on the
	 * order or a line) is refused before anything is saved. Sending a stored value back unchanged is fine.
	 *
	 * @param mixed            $response The response so far.
	 * @param mixed            $handler  The route handler.
	 * @param \WP_REST_Request $request  The request.
	 * @return mixed
	 */
	public function refuse_rest_request( $response, $handler, $request ) {
		unset( $handler );
		if ( is_wp_error( $response ) || ! $request instanceof \WP_REST_Request
			|| 1 !== preg_match( '#^/wc/v[0-9]+/orders(?:/([0-9]+))?#', (string) $request->get_route(), $m ) ) {
			return $response;
		}
		$own    = array_merge( OfferService::ITEM_KEYS, OfferService::ORDER_KEYS );
		$params = $request->get_params();
		$orders = array();
		if ( isset( $m[1] ) && '' !== $m[1] ) {
			$orders[] = array( (int) $m[1], $params );
		} elseif ( 1 === preg_match( '#/batch$#', (string) $request->get_route() ) ) {
			foreach ( array( 'create', 'update' ) as $op ) {
				foreach ( (array) ( $params[ $op ] ?? array() ) as $entry ) {
					$orders[] = array( 'update' === $op && is_array( $entry ) ? (int) ( $entry['id'] ?? 0 ) : 0, $entry );
				}
			}
		} else {
			$orders[] = array( 0, $params );
		}
		foreach ( $orders as list( $order_id, $data ) ) {
			if ( AgreedAmount::changes_meta( $order_id, $data, $own ) ) {
				return new \WP_Error( 'wplm_offer_rest', __( 'An order\'s offer is recorded at checkout and cannot be changed.', 'wp-license-manager' ), array( 'status' => 400 ) );
			}
		}
		return $response;
	}
}
