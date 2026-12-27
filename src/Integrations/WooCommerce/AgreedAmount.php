<?php
/**
 * Agreed amount and amount received: the shop sells an order's licences below list price, and records
 * what the customer has paid so far.
 *
 * @package WPLM\Integrations\WooCommerce
 */

namespace WPLM\Integrations\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * The shop sometimes closes a deal below list price (a licence type of Rs 40,000 with Rs 10,000 of
 * extras, sold for Rs 20,000), and sometimes is paid in parts. On the WooCommerce order screen, in the
 * order totals:
 *
 * - **Agreed amount (whole order)**: what the customer pays for the order's licences and their extras
 *   together. Blank is list price. Saved with the order (`woocommerce_process_shop_order_meta` at 35:
 *   after WooCommerce saves the items at 10, before it saves the status at 40). Because it is written
 *   before the status is saved, the order WooCommerce then reads, completes and hands to the Completed
 *   email already has the new totals: the email never renders an order loaded before the change.
 *
 *   **The split.** The agreed amount is spread over every part of every plan line — each licence type
 *   at its list price per billing period, each extra at its list price — in proportion to list price,
 *   each share rounded to the shop's decimals; what rounding leaves over goes on the first licence type,
 *   so the shares add up to exactly the agreed amount. Each line keeps its list price as its subtotal
 *   and gets its shares as its total, so the order, the admin screen and every email show the discount.
 *   Each line records its shares (`_wplm_agreed_price` for the licence type, `_wplm_agreed_extras` for
 *   the extras in snapshot order); the order records the amount and the list total it was measured
 *   against.
 *
 *   Fulfilment issues each licence at its share ({@see PlanCheckout::sold_at_agreed_amount()}) and each
 *   extra at its share ({@see PlanCheckout::extras_at_agreed_amount()}), so a monthly or yearly licence's
 *   subscription, and a lifetime licence's monthly / yearly add-ons subscription, bill — and renew at —
 *   the discounted prices. Fulfilment trusts nothing stored on the lines: it works the shares out again
 *   from the order's agreed amount and refuses (the licence is not issued; the note says why; completing
 *   again retries) unless the order still takes it and every licence line's total is what the agreed
 *   amount makes it ({@see verified_shares()}): a coupon, quantity or line total changed afterwards, or
 *   meta written by hand, never issues a licence at a price the order does not charge. The meta is also
 *   hidden from the line meta editor and refused from the REST API. The rules:
 *   - a sign-up fee is waived: the list first payment is the subtotal, so the fee is part of the
 *     discount, and a licence type weighs its price per period;
 *   - the amount may be 0 up to the list total per billing period (never more than a renewal would cost
 *     at list); nothing that renews may be left free (its renewal invoices would be for nothing);
 *   - refused, with the reason on the line: an add-on for a licence the customer already has, a
 *     free-trial licence type, a quantity other than 1, an order with a coupon. One refused line refuses
 *     the order's agreed amount (the split covers every licence line). Lines that sell no licence are
 *     left as they are.
 *
 *   Only users with WPLM's manage capability (`manage_options`, as for a subscription's Recurring
 *   Amount) see and set it: it sets what renewals bill. Once any licence (or subscription) of the order
 *   is issued, the agreed amount is locked: shown, not edited, and a posted value is ignored. A live subscription's price is changed on its own screen
 *   (License Manager → Subscriptions → Recurring Amount).
 *
 * - **Amount received**: what the customer has paid so far. Blank is paid in full, which shows nothing.
 *   Set, the order note, the admin totals, the customer's emails and My account show "Agreed · Received ·
 *   Balance due" (agreed is the order total). It stays editable after fulfilment, to record a later
 *   payment; each change is noted on the order. Stored as order meta `_wplm_amount_received`. The licence
 *   is never held back for a balance.
 *
 * A field missing from the post leaves its value as it is; only an empty field posted clears it. Amounts
 * are numbers of 0 or more with no more decimals than the shop's prices. Both fields are checked before
 * either is saved; the one check that needs the new order total (amount received at most the total) runs
 * after the agreed amount is applied, and if it fails the amount received is not saved. On any refusal
 * the order is not marked Completed on that save (WooCommerce would otherwise issue the licences): the
 * screen shows why.
 */
class AgreedAmount {

	/** Line meta: the line's share of the agreed amount (decimal string). */
	public const AMOUNT_META = '_wplm_agreed_amount';

	/** Line meta: the licence type's share, which it is issued and renewed at (decimal string). */
	public const PRICE_META = '_wplm_agreed_price';

	/** Line meta: the extras' shares, in snapshot order (JSON list of numbers). */
	public const EXTRAS_META = '_wplm_agreed_extras';

	/** Line meta: the line's list price (decimal string). */
	public const LIST_META = '_wplm_agreed_list';

	/** Order meta: the agreed amount for the whole order, as entered (decimal string). */
	public const ORDER_META = '_wplm_agreed_total';

	/** Order meta: the list total it was measured against (decimal string). */
	public const ORDER_LIST_META = '_wplm_agreed_list_total';

	/** Order meta: what the customer has paid so far (decimal string; absent = paid in full). */
	public const RECEIVED_META = '_wplm_amount_received';

	/** The form fields and the nonce action. */
	public const FIELD          = 'wplm_agreed_total';
	public const RECEIVED_FIELD = 'wplm_amount_received';
	public const NONCE          = 'wplm_agreed_amount_nonce';

	/** @var PlanCheckout */
	private PlanCheckout $checkout;

	/**
	 * @param PlanCheckout $checkout Knows each plan line's list price.
	 */
	public function __construct( PlanCheckout $checkout ) {
		$this->checkout = $checkout;
	}

	/** Register hooks. */
	public function register(): void {
		add_action( 'woocommerce_after_order_itemmeta', array( $this, 'render_item' ), 20, 3 );
		add_action( 'woocommerce_admin_order_totals_after_total', array( $this, 'render_totals' ) );
		// After WooCommerce saves the items (10), before it saves the status (40) and so before the
		// Completed email renders: see the class comment.
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'handle_save' ), 35, 1 );
		add_filter( 'woocommerce_get_order_item_totals', array( $this, 'order_item_totals' ), 20, 2 );
		// The stored amounts are written only by this screen: hidden from (and so refused by) the line
		// meta editor, and refused from the REST API. Fulfilment re-checks them anyway.
		add_filter( 'woocommerce_hidden_order_itemmeta', array( $this, 'hidden_item_meta' ) );
		add_filter( 'woocommerce_rest_pre_insert_shop_order_object', array( $this, 'refuse_rest_meta' ), 10, 2 );
	}

	/** The line meta keys this feature owns. */
	public const ITEM_KEYS = array( self::AMOUNT_META, self::PRICE_META, self::EXTRAS_META, self::LIST_META );

	/** The order meta keys only this screen writes (the amount received is noted, not a price). */
	public const ORDER_KEYS = array( self::ORDER_META, self::ORDER_LIST_META );

	/**
	 * `woocommerce_hidden_order_itemmeta`: hide the agreed-amount line meta from the line meta editor,
	 * which also refuses to save hidden keys.
	 *
	 * @param mixed $keys Hidden keys.
	 * @return array
	 */
	public function hidden_item_meta( $keys ): array {
		return array_values( array_unique( array_merge( (array) $keys, self::ITEM_KEYS ) ) );
	}

	/**
	 * `woocommerce_rest_pre_insert_shop_order_object`: refuse a REST write of the agreed-amount meta, on
	 * the order or on a line. The agreed amount is set on the order screen only.
	 *
	 * @param mixed            $order   The order being saved, or an error.
	 * @param \WP_REST_Request $request The request.
	 * @return mixed
	 */
	public function refuse_rest_meta( $order, $request ) {
		if ( ! $request instanceof \WP_REST_Request || is_wp_error( $order ) ) {
			return $order;
		}
		$keys = array();
		foreach ( (array) $request->get_param( 'meta_data' ) as $meta ) {
			$keys[] = is_array( $meta ) ? (string) ( $meta['key'] ?? '' ) : '';
		}
		foreach ( (array) $request->get_param( 'line_items' ) as $line ) {
			foreach ( (array) ( is_array( $line ) ? ( $line['meta_data'] ?? array() ) : array() ) as $meta ) {
				$keys[] = is_array( $meta ) ? (string) ( $meta['key'] ?? '' ) : '';
			}
		}
		if ( array() !== array_intersect( $keys, array_merge( self::ITEM_KEYS, self::ORDER_KEYS ) ) ) {
			return new \WP_Error( 'wplm_agreed_amount_rest', __( 'The agreed amount is set on the order screen only.', 'wp-license-manager' ), array( 'status' => 400 ) );
		}
		return $order;
	}

	// -------------------------------------------------------------------------
	// Reading
	// -------------------------------------------------------------------------

	/**
	 * What fulfilment sells a line at: its share of the order's agreed amount (`licence`, and `extras` in
	 * snapshot order), or null when no amount was agreed.
	 *
	 * Nothing stored on the line is trusted. The share is worked out again from the order's agreed
	 * amount and the lines as they are now, and refused unless the order still takes it: no coupon, every
	 * licence line at quantity 1, within the list total, nothing renewing free, and every licence line's
	 * total what the agreed amount makes it (so a coupon added or removed, a quantity or a line total
	 * changed afterwards, or meta written by hand, never issues a licence at a price the order does not
	 * charge).
	 *
	 * @param \WC_Order              $order    The order.
	 * @param \WC_Order_Item_Product $item     The line being fulfilled.
	 * @param PlanCheckout           $checkout Knows each line's list price.
	 * @return array{licence: float, extras: float[]}|null
	 * @throws \RuntimeException When an amount was agreed but the order no longer matches it.
	 */
	public static function verified_shares( \WC_Order $order, $item, PlanCheckout $checkout ): ?array {
		$stored = (string) $order->get_meta( self::ORDER_META );
		$line   = $item instanceof \WC_Order_Item ? (string) $item->get_meta( self::AMOUNT_META ) : '';
		if ( '' === $stored && '' === $line ) {
			return null;
		}
		$fail   = static fn( string $why ): \RuntimeException => new \RuntimeException(
			/* translators: %s: what does not match */
			sprintf( __( 'the order no longer matches its agreed amount (%s). Set the agreed amount again on the order screen, or clear it', 'wp-license-manager' ), $why )
		);
		$amount = '' !== $stored && is_numeric( $stored ) ? (float) $stored : null;
		if ( null === $amount ) {
			throw $fail( __( 'no readable agreed amount on the order', 'wp-license-manager' ) );
		}
		$plan     = self::plan_lines( $order, $checkout );
		$problems = self::problems( $amount, $plan, $order->get_currency() );
		if ( array() !== $problems ) {
			throw $fail( implode( ' ', $problems ) );
		}
		$id = (int) $item->get_id();
		if ( ! isset( $plan['lines'][ $id ] ) ) {
			throw $fail( __( 'this line takes no agreed amount', 'wp-license-manager' ) );
		}
		$shares = self::split( $amount, $plan['lines'] );
		if ( ! self::totals_match( $plan['lines'], $shares ) ) {
			throw $fail( __( 'a licence line\'s total was changed after it was set', 'wp-license-manager' ) );
		}
		return $shares[ $id ];
	}

	/**
	 * Whether every licence line's total is what the shares make it.
	 *
	 * @param array $lines  Item id => array{item, terms} ({@see plan_lines()}).
	 * @param array $shares {@see split()}.
	 * @return bool
	 */
	private static function totals_match( array $lines, array $shares ): bool {
		$decimals = max( 0, (int) wc_get_price_decimals() );
		$slack    = max( 0.01, 0.5 * pow( 10, -$decimals ) );
		foreach ( $lines as $item_id => $line ) {
			$item  = $line['item'];
			$total = round( $shares[ $item_id ]['licence'] + array_sum( $shares[ $item_id ]['extras'] ), $decimals );
			if ( abs( (float) $item->get_total() - self::ex_tax( $total, $item ) ) > $slack ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Why an amount cannot be the order's agreed amount: a line refuses one, more than the list total per
	 * period, or something that renews left free. Empty when it can.
	 *
	 * @param float  $amount The amount (0 or more).
	 * @param array  $plan   {@see plan_lines()}.
	 * @param string $cur    Currency.
	 * @return string[]
	 */
	private static function problems( float $amount, array $plan, string $cur ): array {
		if ( array() !== $plan['refused'] ) {
			/* translators: %s: the lines that refuse it, and why */
			return array( sprintf( __( 'The agreed amount cannot be set: %s. Clear the agreed amount to sell at list price.', 'wp-license-manager' ), implode( '; ', $plan['refused'] ) ) );
		}
		if ( $amount < 0 ) {
			return array( __( 'The agreed amount must be a number of 0 or more.', 'wp-license-manager' ) );
		}
		$cap = 0.0;
		$fee = false;
		foreach ( $plan['lines'] as $line ) {
			$cap += $line['terms']['cap'];
			$fee  = $fee || ( $line['terms']['recurring'] && (float) $line['terms']['pkg']->signup_fee > 0 );
		}
		if ( $amount > $cap + 0.00001 ) {
			return array(
				$fee
					/* translators: 1: amount, 2: list total per billing period */
					? sprintf( __( 'The agreed amount (%1$s) is more than the list price of the order\'s licences and add-ons per billing period (%2$s); sign-up fees are waived.', 'wp-license-manager' ), self::money( $amount, $cur ), self::money( $cap, $cur ) )
					/* translators: 1: amount, 2: list total */
					: sprintf( __( 'The agreed amount (%1$s) is more than the list price of the order\'s licences and add-ons (%2$s).', 'wp-license-manager' ), self::money( $amount, $cur ), self::money( $cap, $cur ) ),
			);
		}
		$shares = self::split( $amount, $plan['lines'] );
		$free   = array();
		foreach ( $plan['lines'] as $item_id => $line ) {
			if ( $line['terms']['recurring'] && $line['terms']['licence'] > 0 && $shares[ $item_id ]['licence'] <= 0 ) {
				$free[] = $line['item']->get_name();
			}
			foreach ( $line['terms']['items'] as $n => $extra ) {
				if ( $extra['renews'] && $extra['amount'] > 0 && $shares[ $item_id ]['extras'][ $n ] <= 0 ) {
					$free[] = '' !== $extra['label'] ? $extra['label'] : $line['item']->get_name();
				}
			}
		}
		if ( array() !== $free ) {
			return array(
				sprintf(
					/* translators: %s: what would renew free */
					__( 'The agreed amount would leave %s free, and it renews: every renewal invoice would be for nothing. Enter more.', 'wp-license-manager' ),
					implode( ', ', $free )
				),
			);
		}
		return array();
	}

	/**
	 * Whether a line's agreed amount is locked: its licence or subscription is issued, or the order is
	 * fulfilled.
	 *
	 * @param \WC_Order      $order The order.
	 * @param \WC_Order_Item $item  The line.
	 * @return bool
	 */
	public static function locked( \WC_Order $order, $item ): bool {
		return '1' === (string) $order->get_meta( '_wplm_plan_fulfilled' )
			|| '' !== (string) $item->get_meta( '_wplm_license_ids' )
			|| (int) $item->get_meta( '_wplm_subscription_id' ) > 0
			|| '' !== (string) $item->get_meta( '_wplm_entitlement_ids' );
	}

	/** Whether the current user may set an agreed amount (WPLM's manage capability). */
	public static function can_agree(): bool {
		return current_user_can( \WPLM\Admin\KeyReveal::CAPABILITY );
	}

	/**
	 * Whether the order's agreed amount is locked: any of its licences is issued.
	 *
	 * @param \WC_Order $order The order.
	 * @return bool
	 */
	public static function order_locked( \WC_Order $order ): bool {
		foreach ( $order->get_items() as $item ) {
			if ( self::locked( $order, $item ) ) {
				return true;
			}
		}
		return '1' === (string) $order->get_meta( '_wplm_plan_fulfilled' );
	}

	/**
	 * Agreed, received and balance due, when an amount received is recorded; null otherwise (paid in
	 * full, nothing to show). Agreed is the order total.
	 *
	 * @param \WC_Order $order The order.
	 * @return array{agreed: float, received: float, balance: float}|null
	 */
	public static function summary( \WC_Order $order ): ?array {
		$received = (string) $order->get_meta( self::RECEIVED_META );
		if ( '' === $received || ! is_numeric( $received ) ) {
			return null;
		}
		$decimals = max( 0, (int) wc_get_price_decimals() );
		$agreed   = round( (float) $order->get_total(), $decimals );
		$received = round( (float) $received, $decimals );
		return array(
			'agreed'   => $agreed,
			'received' => $received,
			'balance'  => round( max( 0.0, $agreed - $received ), $decimals ),
		);
	}

	/**
	 * "Agreed Rs 35,000 · Received Rs 10,000 · Balance due Rs 25,000".
	 *
	 * @param \WC_Order $order The order.
	 * @return string Empty when no amount received is recorded.
	 */
	public static function summary_text( \WC_Order $order ): string {
		$summary = self::summary( $order );
		if ( null === $summary ) {
			return '';
		}
		$currency = $order->get_currency();
		return sprintf(
			/* translators: 1: agreed amount, 2: amount received, 3: balance due */
			__( 'Agreed %1$s · Received %2$s · Balance due %3$s', 'wp-license-manager' ),
			self::money( $summary['agreed'], $currency ),
			self::money( $summary['received'], $currency ),
			self::money( $summary['balance'], $currency )
		);
	}

	/**
	 * An amount as plain text in the shop's format ("Rs 20,000").
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency Currency.
	 * @return string
	 */
	public static function money( float $amount, string $currency = '' ): string {
		$html = wc_price( $amount, '' !== $currency ? array( 'currency' => $currency ) : array() );
		return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) );
	}

	// -------------------------------------------------------------------------
	// The order screen
	// -------------------------------------------------------------------------

	/**
	 * `woocommerce_after_order_itemmeta`: under a plan line, its share of the agreed amount, or why it
	 * cannot take one.
	 *
	 * @param int            $item_id Item id.
	 * @param \WC_Order_Item $item    The line.
	 * @param mixed          $product Its product.
	 * @return void
	 */
	public function render_item( $item_id, $item, $product = null ): void {
		unset( $item_id, $product );
		if ( ! $item instanceof \WC_Order_Item_Product || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$order = $item->get_order();
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$amount = (string) $item->get_meta( self::AMOUNT_META );
		$cur    = $order->get_currency();
		$terms  = self::order_locked( $order ) ? null : $this->checkout->agreed_terms( $order, $item );
		if ( is_wp_error( $terms ) ) {
			echo '<p class="wplm-agreed-amount description">';
			/* translators: %s: why the line cannot take an agreed amount */
			echo esc_html( sprintf( __( 'Agreed amount: not available for this order, because %s.', 'wp-license-manager' ), $terms->get_error_message() ) );
			if ( '' !== $amount ) {
				echo ' ' . esc_html(
					sprintf(
						/* translators: %s: the share stored on the line */
						__( 'A share of %s is still stored: clear the agreed amount in the order totals, or the licence is not issued.', 'wp-license-manager' ),
						self::money( (float) $amount, $cur )
					)
				);
			}
			echo '</p>';
			return;
		}
		if ( '' !== $amount ) {
			echo '<p class="wplm-agreed-amount"><strong>' . esc_html__( 'Share of the agreed amount:', 'wp-license-manager' ) . '</strong> ';
			echo esc_html(
				sprintf(
					/* translators: 1: the line's share, 2: its list price */
					__( '%1$s (list %2$s).', 'wp-license-manager' ),
					self::money( (float) $amount, $cur ),
					self::money( (float) $item->get_meta( self::LIST_META ), $cur )
				)
			);
			if ( self::locked( $order, $item ) ) {
				echo ' ' . esc_html__( 'Locked: the licence is issued.', 'wp-license-manager' );
			}
			echo '</p>';
			return;
		}
	}

	/**
	 * The order's plan lines and their terms ({@see PlanCheckout::agreed_terms()}), and why the order
	 * cannot take an agreed amount.
	 *
	 * @param \WC_Order $order The order.
	 * @return array{lines: array<int, array{item: \WC_Order_Item_Product, terms: array}>, refused: string[]}
	 */
	public static function plan_lines( \WC_Order $order, PlanCheckout $checkout ): array {
		$lines   = array();
		$refused = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$terms = $checkout->agreed_terms( $order, $item );
			if ( null === $terms ) {
				continue;
			}
			if ( is_wp_error( $terms ) ) {
				/* translators: 1: product name, 2: reason */
				$refused[] = sprintf( __( '"%1$s": %2$s', 'wp-license-manager' ), $item->get_name(), $terms->get_error_message() );
				continue;
			}
			$lines[ (int) $item_id ] = array(
				'item'  => $item,
				'terms' => $terms,
			);
		}
		return array(
			'lines'   => $lines,
			'refused' => $refused,
		);
	}

	/**
	 * `woocommerce_admin_order_totals_after_total`: the "Agreed amount (whole order)" and "Amount
	 * received" fields, the three lines when an amount received is set, and the nonce for both fields.
	 *
	 * @param int $order_id The order.
	 * @return void
	 */
	public function render_totals( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || ! current_user_can( 'manage_woocommerce' ) || ! $this->has_plan_line( $order ) ) {
			return;
		}
		$summary = self::summary( $order );
		$cur     = $order->get_currency();
		if ( null !== $summary ) {
			$rows = array(
				__( 'Agreed:', 'wp-license-manager' )      => $summary['agreed'],
				__( 'Received:', 'wp-license-manager' )    => $summary['received'],
				__( 'Balance due:', 'wp-license-manager' ) => $summary['balance'],
			);
			foreach ( $rows as $label => $value ) {
				echo '<tr class="wplm-balance-row"><td class="label">' . esc_html( $label ) . '</td><td width="1%"></td><td class="total">' . wp_kses_post( wc_price( $value, array( 'currency' => $cur ) ) ) . '</td></tr>';
			}
		}

		$agreed = (string) $order->get_meta( self::ORDER_META );
		if ( self::can_agree() ) {
			echo '<tr class="wplm-agreed-field"><td class="label"><label for="wplm-agreed-total">' . esc_html__( 'Agreed amount (whole order, what the customer pays):', 'wp-license-manager' ) . '</label></td><td width="1%"></td><td class="total">';
			if ( self::order_locked( $order ) ) {
				echo '' !== $agreed
					/* translators: 1: agreed amount, 2: list total */
					? esc_html( sprintf( __( '%1$s (list %2$s). Locked: the licence is issued.', 'wp-license-manager' ), self::money( (float) $agreed, $cur ), self::money( (float) $order->get_meta( self::ORDER_LIST_META ), $cur ) ) )
					: esc_html__( 'List price. Locked: the licence is issued.', 'wp-license-manager' );
			} else {
				$plan = self::plan_lines( $order, $this->checkout );
				$cap  = 0.0;
				$list = 0.0;
				$fee  = false;
				foreach ( $plan['lines'] as $line ) {
					$cap  += $line['terms']['cap'];
					$list += $line['terms']['list'];
					$fee   = $fee || ( $line['terms']['recurring'] && (float) $line['terms']['pkg']->signup_fee > 0 );
				}
				if ( array() === $plan['refused'] || '' !== $agreed ) {
					// Refused but still set (a coupon added since): the field stays, so it can be cleared.
					echo '<input type="text" inputmode="decimal" style="width:8em" id="wplm-agreed-total" name="' . esc_attr( self::FIELD ) . '" value="' . esc_attr( $agreed ) . '" placeholder="' . esc_attr( wc_format_localized_price( (string) $cap ) ) . '"><br>';
				}
				echo '<span class="description">';
				if ( array() !== $plan['refused'] ) {
					/* translators: %s: the lines that refuse it, and why */
					echo esc_html( sprintf( __( 'Not available: %s.', 'wp-license-manager' ), implode( '; ', $plan['refused'] ) ) );
					if ( '' !== $agreed ) {
						echo ' ' . esc_html__( 'Clear the field to sell at list price; until then the licence is not issued.', 'wp-license-manager' );
					}
				} else {
					$hints = array(
						__( 'Leave blank for list price.', 'wp-license-manager' ),
						/* translators: %s: list total of the order's licences and add-ons */
						sprintf( __( 'List %s, licences and add-ons.', 'wp-license-manager' ), self::money( $list, $cur ) ),
						__( 'The discount is spread over the licences and add-ons by their list prices; renewals bill the discounted prices.', 'wp-license-manager' ),
					);
					if ( $fee ) {
						/* translators: %s: most it can be agreed at */
						$hints[] = sprintf( __( 'Sign-up fees are waived; at most %s.', 'wp-license-manager' ), self::money( $cap, $cur ) );
					}
					echo esc_html( implode( ' ', $hints ) );
				}
				echo '</span>';
			}
			echo '</td></tr>';
		}

		echo '<tr class="wplm-received-field"><td class="label"><label for="wplm-amount-received">' . esc_html__( 'Amount received (blank = paid in full):', 'wp-license-manager' ) . '</label></td><td width="1%"></td><td class="total">';
		echo '<input type="text" inputmode="decimal" style="width:8em" id="wplm-amount-received" name="' . esc_attr( self::RECEIVED_FIELD ) . '" value="' . esc_attr( (string) $order->get_meta( self::RECEIVED_META ) ) . '">';
		wp_nonce_field( self::NONCE, self::NONCE, false );
		echo '</td></tr>';
	}

	/**
	 * Whether an order has a line that sells a plan (the fields only show on such orders).
	 *
	 * @param \WC_Order $order The order.
	 * @return bool
	 */
	private function has_plan_line( \WC_Order $order ): bool {
		foreach ( $order->get_items() as $item ) {
			if ( '' !== (string) $item->get_meta( '_wplm_plan_id' ) || '' !== (string) $item->get_meta( '_wplm_package_id' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * `woocommerce_get_order_item_totals`: after the total, the three lines (customer emails, the
	 * thank-you page, My account) when an amount received is recorded.
	 *
	 * @param mixed     $rows  Total rows.
	 * @param \WC_Order $order The order.
	 * @return mixed
	 */
	public function order_item_totals( $rows, $order = null ) {
		if ( ! is_array( $rows ) || ! $order instanceof \WC_Order ) {
			return $rows;
		}
		$summary = self::summary( $order );
		if ( null === $summary ) {
			return $rows;
		}
		$cur   = $order->get_currency();
		$extra = array(
			'wplm_agreed'   => array(
				'label' => __( 'Agreed:', 'wp-license-manager' ),
				'value' => wc_price( $summary['agreed'], array( 'currency' => $cur ) ),
			),
			'wplm_received' => array(
				'label' => __( 'Received:', 'wp-license-manager' ),
				'value' => wc_price( $summary['received'], array( 'currency' => $cur ) ),
			),
			'wplm_balance'  => array(
				'label' => __( 'Balance due:', 'wp-license-manager' ),
				'value' => wc_price( $summary['balance'], array( 'currency' => $cur ) ),
			),
		);
		$out   = array();
		foreach ( $rows as $key => $row ) {
			$out[ $key ] = $row;
			if ( 'order_total' === $key ) {
				$out  += $extra;
				$extra = array();
			}
		}
		return $out + $extra;
	}

	// -------------------------------------------------------------------------
	// Saving
	// -------------------------------------------------------------------------

	/**
	 * `woocommerce_process_shop_order_meta` (35): save the posted fields. When any is invalid the
	 * screen shows why, and an order being marked Completed on this save stays as it was.
	 *
	 * @param int $order_id The order.
	 * @return void
	 */
	public function handle_save( $order_id ): void {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised by parse().
		if ( ! isset( $_POST[ self::NONCE ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ), self::NONCE ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		// Setting a price renewals bill needs WPLM's manage capability (as Recurring Amount does); the amount
		// received changes no price.
		$agreed   = self::can_agree() && isset( $_POST[ self::FIELD ] ) && is_string( $_POST[ self::FIELD ] ) ? (string) wp_unslash( $_POST[ self::FIELD ] ) : null;
		$received = isset( $_POST[ self::RECEIVED_FIELD ] ) ? (string) wp_unslash( $_POST[ self::RECEIVED_FIELD ] ) : null;
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		$errors = $this->save( $order, $agreed, $received );
		if ( array() === $errors ) {
			return;
		}
		foreach ( $errors as $error ) {
			\WC_Admin_Meta_Boxes::add_error( $error );
		}
		// WooCommerce saves the status at 40 from the post: keep it, so the licence is not issued at
		// a price nobody agreed (the nonce was verified above).
		$posted_status = isset( $_POST['order_status'] ) ? sanitize_text_field( wp_unslash( $_POST['order_status'] ) ) : '';
		if ( 'wc-completed' === $posted_status && 'completed' !== $order->get_status() ) {
			$_POST['order_status'] = 'wc-' . $order->get_status();
			\WC_Admin_Meta_Boxes::add_error( __( 'The order was not marked Completed: fix the amount above, then complete it.', 'wp-license-manager' ) );
		}
	}

	/**
	 * Save the agreed amount for the whole order and the amount received (each the posted text, or null
	 * when not posted). The amount received is then checked against the order total the agreed amount
	 * leaves.
	 *
	 * @param \WC_Order   $order    The order.
	 * @param string|null $agreed   Posted agreed amount.
	 * @param string|null $received Posted amount received.
	 * @return string[] What was refused (empty: all saved).
	 */
	public function save( \WC_Order $order, ?string $agreed, ?string $received ): array {
		$received = null === $received ? null : trim( $received );
		if ( null !== $received && '' !== $received && ( null === self::parse( $received ) || self::parse( $received ) < 0 ) ) {
			return array( self::number_error( __( 'Amount received', 'wp-license-manager' ) ) ); // Nothing saved.
		}
		if ( null !== $agreed && ! self::order_locked( $order ) ) {
			$errors = $this->save_agreed( $order, trim( $agreed ) );
			if ( array() !== $errors ) {
				return $errors; // Nothing saved.
			}
		}
		return $this->save_received( $order, $received );
	}

	/**
	 * Save (or clear, with '') the order's agreed amount.
	 *
	 * @param \WC_Order $order The order, not locked.
	 * @param string    $raw   Posted text.
	 * @return string[] What was refused.
	 */
	private function save_agreed( \WC_Order $order, string $raw ): array {
		$current = (string) $order->get_meta( self::ORDER_META );
		$cur     = $order->get_currency();
		$plan    = self::plan_lines( $order, $this->checkout );

		if ( '' === $raw ) {
			if ( '' !== $current || $this->has_shares( $order ) ) {
				$this->clear( $order );
			}
			return array();
		}
		if ( array() === $plan['lines'] && array() === $plan['refused'] ) {
			return array();
		}
		$amount = self::parse( $raw );
		if ( null === $amount || $amount < 0 ) {
			return array( self::number_error( __( 'The agreed amount', 'wp-license-manager' ) ) );
		}
		$problems = self::problems( $amount, $plan, $cur );
		if ( array() !== $problems ) {
			return $problems;
		}
		$shares = self::split( $amount, $plan['lines'] );
		if ( '' !== $current && abs( (float) $current - $amount ) < 0.00005 && self::totals_match( $plan['lines'], $shares ) ) {
			return array(); // Unchanged, and the lines still carry it.
		}

		$decimals = max( 0, (int) wc_get_price_decimals() );
		$list     = 0.0;
		$notes    = array();
		foreach ( $plan['lines'] as $item_id => $line ) {
			$item  = $line['item'];
			$terms = $line['terms'];
			$share = $shares[ $item_id ];
			$total = round( $share['licence'] + array_sum( $share['extras'] ), $decimals );
			$list += $terms['list'];
			$item->update_meta_data( self::AMOUNT_META, wc_format_decimal( $total, $decimals ) );
			$item->update_meta_data( self::PRICE_META, wc_format_decimal( $share['licence'], $decimals ) );
			if ( array() !== $terms['items'] ) {
				$item->update_meta_data( self::EXTRAS_META, wp_json_encode( array_map( static fn( $v ) => (float) wc_format_decimal( $v, $decimals ), $share['extras'] ) ) );
			} else {
				$item->delete_meta_data( self::EXTRAS_META );
			}
			$item->update_meta_data( self::LIST_META, wc_format_decimal( $terms['list'], $decimals ) );
			$item->set_subtotal( (string) self::ex_tax( $terms['list'], $item ) );
			$item->set_total( (string) self::ex_tax( $total, $item ) );
			$item->save();
			$notes[] = $this->line_note( $item, $terms, $share, $cur );
		}
		$order->update_meta_data( self::ORDER_META, wc_format_decimal( $amount, $decimals ) );
		$order->update_meta_data( self::ORDER_LIST_META, wc_format_decimal( $list, $decimals ) );
		$order->calculate_totals( wc_tax_enabled() );
		$order->add_order_note(
			sprintf(
				/* translators: 1: agreed amount, 2: list total */
				__( 'WPLM: Agreed amount %1$s for the whole order (list %2$s).', 'wp-license-manager' ),
				self::money( $amount, $cur ),
				self::money( $list, $cur )
			) . ' ' . implode( ' ', $notes )
		);
		$order->save();
		return array();
	}

	/**
	 * Spread an agreed amount over the parts of the order's plan lines in proportion to their list
	 * prices (a licence type at its price per period, each extra at its price), each share rounded to the
	 * shop's decimals. What rounding leaves over goes on the first licence type — or, if that would take
	 * it below 0, on the largest share — so the shares add up to exactly the amount.
	 *
	 * @param float $amount The agreed amount (at most the lines' list total).
	 * @param array $lines  Item id => array{terms: array} ({@see plan_lines()}).
	 * @return array<int, array{licence: float, extras: float[]}>
	 */
	public static function split( float $amount, array $lines ): array {
		$decimals = max( 0, (int) wc_get_price_decimals() );
		$weight   = 0.0;
		foreach ( $lines as $line ) {
			$weight += (float) $line['terms']['cap'];
		}
		$shares = array();
		$sum    = 0.0;
		foreach ( $lines as $item_id => $line ) {
			$part = static fn( float $price ): float => $weight > 0 ? round( $amount * $price / $weight, $decimals ) : 0.0;
			$row  = array(
				'licence' => $part( (float) $line['terms']['licence'] ),
				'extras'  => array(),
			);
			$sum += $row['licence'];
			foreach ( $line['terms']['items'] as $extra ) {
				$row['extras'][] = $part( (float) $extra['amount'] );
				$sum            += end( $row['extras'] );
			}
			$shares[ $item_id ] = $row;
		}
		$left = round( $amount - $sum, $decimals );
		if ( 0.0 !== $left && array() !== $shares ) {
			$first = array_key_first( $shares );
			if ( $shares[ $first ]['licence'] + $left >= 0 ) {
				$shares[ $first ]['licence'] = round( $shares[ $first ]['licence'] + $left, $decimals );
			} else {
				// The largest share can always take it: rounding moves each share by under one unit.
				$best = array( $first, 'licence', null, -1.0 );
				foreach ( $shares as $item_id => $row ) {
					if ( $row['licence'] > $best[3] ) {
						$best = array( $item_id, 'licence', null, $row['licence'] );
					}
					foreach ( $row['extras'] as $n => $value ) {
						if ( $value > $best[3] ) {
							$best = array( $item_id, 'extras', $n, $value );
						}
					}
				}
				if ( 'licence' === $best[1] ) {
					$shares[ $best[0] ]['licence'] = round( $best[3] + $left, $decimals );
				} else {
					$shares[ $best[0] ]['extras'][ $best[2] ] = round( $best[3] + $left, $decimals );
				}
			}
		}
		return $shares;
	}

	/**
	 * A line's part of the order note: its share, and what it renews at.
	 *
	 * @param \WC_Order_Item_Product $item  The line.
	 * @param array                  $terms Its terms.
	 * @param array                  $share Its shares.
	 * @param string                 $cur   Currency.
	 * @return string
	 */
	private function line_note( $item, array $terms, array $share, string $cur ): string {
		$total = $share['licence'] + array_sum( $share['extras'] );
		$parts = array(
			sprintf(
				/* translators: 1: product name, 2: its share, 3: its list price */
				__( '"%1$s": %2$s (list %3$s)', 'wp-license-manager' ),
				$item->get_name(),
				self::money( $total, $cur ),
				self::money( (float) $terms['list'], $cur )
			),
		);
		if ( array() !== $terms['items'] ) {
			$labels = array( sprintf( /* translators: %s: amount */ __( 'licence type %s', 'wp-license-manager' ), self::money( $share['licence'], $cur ) ) );
			foreach ( $terms['items'] as $n => $extra ) {
				$labels[] = ( '' !== $extra['label'] ? $extra['label'] : __( 'add-on', 'wp-license-manager' ) ) . ' ' . self::money( $share['extras'][ $n ], $cur );
			}
			$parts[0] .= ' — ' . implode( ', ', $labels );
		}
		$parts[0] .= '.';
		if ( $terms['recurring'] ) {
			$renews = $share['licence'];
			foreach ( $terms['items'] as $n => $extra ) {
				$renews += $extra['renews'] ? $share['extras'][ $n ] : 0.0;
			}
			/* translators: 1: renewal amount, 2: billing schedule */
			$parts[] = sprintf( __( 'Renews at %1$s, %2$s.', 'wp-license-manager' ), self::money( $renews, $cur ), $terms['schedule'] );
			if ( (float) $terms['pkg']->signup_fee > 0 ) {
				$parts[] = __( 'The sign-up fee is waived.', 'wp-license-manager' );
			}
		} else {
			$addons = array();
			foreach ( $terms['items'] as $n => $extra ) {
				if ( null !== $extra['cycle'] ) {
					$addons[ $extra['cycle'] ] = ( $addons[ $extra['cycle'] ] ?? 0.0 ) + $share['extras'][ $n ];
				}
			}
			$parts[] = __( 'The licence is paid once.', 'wp-license-manager' );
			foreach ( $addons as $cycle => $value ) {
				/* translators: 1: renewal amount, 2: billing schedule */
				$parts[] = sprintf( __( 'Its monthly / yearly add-ons renew at %1$s, %2$s.', 'wp-license-manager' ), self::money( $value, $cur ), \WPLM\Services\AddonService::schedule( 1, (string) $cycle ) );
			}
		}
		return implode( ' ', $parts );
	}

	/**
	 * Whether any line of the order carries an agreed share.
	 *
	 * @param \WC_Order $order The order.
	 * @return bool
	 */
	private function has_shares( \WC_Order $order ): bool {
		foreach ( $order->get_items() as $item ) {
			if ( '' !== (string) $item->get_meta( self::AMOUNT_META ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Clear the order's agreed amount: every line back to its list price, and a note.
	 *
	 * @param \WC_Order $order The order, not locked.
	 * @return void
	 */
	private function clear( \WC_Order $order ): void {
		$cur = $order->get_currency();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product || '' === (string) $item->get_meta( self::AMOUNT_META ) ) {
				continue;
			}
			$ex = self::ex_tax( (float) $item->get_meta( self::LIST_META ), $item );
			foreach ( array( self::AMOUNT_META, self::PRICE_META, self::EXTRAS_META, self::LIST_META ) as $key ) {
				$item->delete_meta_data( $key );
			}
			$item->set_subtotal( (string) $ex );
			$item->set_total( (string) $ex );
			$item->save();
		}
		$list = (string) $order->get_meta( self::ORDER_LIST_META );
		$order->delete_meta_data( self::ORDER_META );
		$order->delete_meta_data( self::ORDER_LIST_META );
		$order->calculate_totals( wc_tax_enabled() );
		$order->add_order_note(
			/* translators: %s: list total */
			sprintf( __( 'WPLM: agreed amount removed: back to list price %s.', 'wp-license-manager' ), self::money( (float) $list, $cur ) )
		);
		$order->save();
	}

	/**
	 * Save the amount received (null: not posted, unchanged), checked against the order total.
	 *
	 * @param \WC_Order   $order The order, its totals saved.
	 * @param string|null $raw   Posted text.
	 * @return string[] What was refused.
	 */
	private function save_received( \WC_Order $order, ?string $raw ): array {
		$current = (string) $order->get_meta( self::RECEIVED_META );
		$total   = round( (float) $order->get_total(), max( 0, (int) wc_get_price_decimals() ) );
		$cur     = $order->get_currency();

		if ( null === $raw ) {
			if ( '' !== $current && (float) $current > $total + 0.00001 ) {
				/* translators: 1: amount received, 2: order total */
				return array( sprintf( __( 'Amount received (%1$s) is more than the order total (%2$s). Correct it.', 'wp-license-manager' ), self::money( (float) $current, $cur ), self::money( $total, $cur ) ) );
			}
			return array();
		}
		$raw = trim( $raw );
		if ( '' === $raw ) {
			if ( '' !== $current ) {
				$order->delete_meta_data( self::RECEIVED_META );
				$order->add_order_note( __( 'WPLM: amount received cleared: the order is treated as paid in full.', 'wp-license-manager' ) );
				$order->save();
			}
			return array();
		}
		$amount = self::parse( $raw );
		if ( null === $amount || $amount < 0 ) {
			return array( self::number_error( __( 'Amount received', 'wp-license-manager' ) ) );
		}
		if ( $amount > $total + 0.00001 ) {
			/* translators: 1: amount received, 2: order total */
			return array( sprintf( __( 'Amount received (%1$s) is more than the order total (%2$s).', 'wp-license-manager' ), self::money( $amount, $cur ), self::money( $total, $cur ) ) );
		}
		if ( '' !== $current && abs( (float) $current - $amount ) < 0.00005 ) {
			return array();
		}
		$order->update_meta_data( self::RECEIVED_META, wc_format_decimal( $amount, max( 0, (int) wc_get_price_decimals() ) ) );
		$order->add_order_note(
			/* translators: %s: "Agreed Rs 35,000 · Received Rs 10,000 · Balance due Rs 25,000" */
			sprintf( __( 'WPLM: amount received recorded. %s', 'wp-license-manager' ), self::summary_text( $order ) )
		);
		$order->save();
		return array();
	}

	/**
	 * A typed amount as a number ("20,000", "20000.50", "20 000"; the shop's decimal separator), or
	 * null when it is not one.
	 *
	 * @param string $raw Typed text.
	 * @return float|null
	 */
	public static function parse( string $raw ): ?float {
		$text    = sanitize_text_field( $raw );
		$decimal = wc_get_price_decimal_separator();
		$text    = str_replace( array( ' ', "\u{00a0}", wc_get_price_thousand_separator() ), '', $text );
		if ( '.' !== $decimal ) {
			$text = str_replace( $decimal, '.', $text );
		}
		$decimals = max( 0, (int) wc_get_price_decimals() );
		if ( 1 !== preg_match( '/^-?[0-9]+(\.[0-9]+)?$/', $text, $m ) || strlen( (string) ( $m[1] ?? '' ) ) - 1 > $decimals ) {
			return null; // Not a number, or more decimals than the shop's prices have ("20.000" is not 20).
		}
		$value = round( (float) $text, $decimals );
		return is_finite( $value ) ? $value : null;
	}

	/**
	 * "<field> must be a number of 0 or more, with at most N decimals."
	 *
	 * @param string $field The field's name.
	 * @return string
	 */
	private static function number_error( string $field ): string {
		$decimals = max( 0, (int) wc_get_price_decimals() );
		return 0 === $decimals
			/* translators: %s: field name */
			? sprintf( __( '%s must be a whole number of 0 or more (no decimals).', 'wp-license-manager' ), $field )
			/* translators: 1: field name, 2: number of decimals */
			: sprintf( __( '%1$s must be a number of 0 or more, with at most %2$d decimals.', 'wp-license-manager' ), $field, $decimals );
	}

	/**
	 * An amount as the shop enters prices, as the line's total before tax: less the base tax rates
	 * when prices include tax (as WooCommerce's cart does), else unchanged.
	 *
	 * @param float                  $amount Amount as entered.
	 * @param \WC_Order_Item_Product $item   The line.
	 * @return float
	 */
	private static function ex_tax( float $amount, $item ): float {
		if ( ! wc_tax_enabled() || ! wc_prices_include_tax() || 'taxable' !== $item->get_tax_status() ) {
			return $amount;
		}
		$taxes = \WC_Tax::calc_tax( $amount, \WC_Tax::get_base_tax_rates( $item->get_tax_class() ), true );
		return $amount - array_sum( $taxes );
	}
}
