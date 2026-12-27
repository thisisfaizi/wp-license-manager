<?php
/**
 * Agreed amount and amount received: the shop sells a plan line below list price, and records what
 * the customer has paid so far.
 *
 * @package WPLM\Integrations\WooCommerce
 */

namespace WPLM\Integrations\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * The shop sometimes closes a deal below list price (a Rs 50,000 licence type sold for Rs 20,000),
 * and sometimes is paid in parts. On the WooCommerce order screen:
 *
 * - **Agreed amount**, per plan line (`woocommerce_after_order_itemmeta`): what the customer pays for
 *   that line. Blank is list price. Saved with the order (`woocommerce_process_shop_order_meta` at 35:
 *   after WooCommerce saves the items at 10, before it saves the status at 40). The line keeps its list
 *   price as its subtotal and gets the agreed amount as its total, so the order, the admin screen and
 *   every email show "Discount −30,000" and the lower total. Because it is written before the status
 *   is saved, the order WooCommerce then reads, completes and hands to the Completed email already has
 *   the new totals: the email never renders an order loaded before the change.
 *
 *   Fulfilment issues the licence at the agreed amount ({@see PlanCheckout::sold_at_agreed_amount()}):
 *   the licence type's price becomes `_wplm_agreed_price`, so a monthly or yearly subscription's
 *   recurring total and its item bill it, and every renewal does too. The rule:
 *   - the agreed amount is both what the customer pays now and what each renewal bills; a sign-up fee
 *     is waived (the list first payment is the subtotal, so the waived fee is part of the discount);
 *   - it may be 0 to the list price per billing period (a lifetime or one-time licence: its price;
 *     never more than a renewal would cost); a monthly or yearly licence may not be free (its renewal
 *     invoices would be for nothing);
 *   - extras on the line keep their prices, the discount comes off the licence type: the agreed amount
 *     may not be below the extras. On a lifetime licence, monthly / yearly extras renew at their own
 *     price on their add-ons subscription;
 *   - refused, with the reason on the line: an add-on for a licence the customer already has, a
 *     free-trial licence type, a quantity other than 1, an order with a coupon.
 *
 *   Once a line's licence (or subscription) is issued its agreed amount is locked: it is shown, not
 *   edited, and a posted value is ignored. A live subscription's price is changed on its own screen
 *   (License Manager → Subscriptions → Recurring Amount).
 *
 * - **Amount received**, per order (in the order totals): what the customer has paid so far. Blank is
 *   paid in full, which shows nothing. Set, the order note, the admin totals, the customer's emails and
 *   My account show "Agreed · Received · Balance due" (agreed is the order total). It stays editable
 *   after fulfilment, to record a later payment; each change is noted on the order. Stored as order meta
 *   `_wplm_amount_received`. The licence is never held back for a balance.
 *
 * A field missing from the post leaves its value as it is; only an empty field posted clears it.
 * Nothing is saved when any agreed amount is invalid, and the order is then not marked Completed on that
 * save (WooCommerce would otherwise issue the licence at list price): the screen shows why.
 */
class AgreedAmount {

	/** Line meta: what the customer pays for the line (decimal string). */
	public const AMOUNT_META = '_wplm_agreed_amount';

	/** Line meta: the licence type's price the line is issued and renewed at (decimal string). */
	public const PRICE_META = '_wplm_agreed_price';

	/** Line meta: the list price the agreed amount was measured against (decimal string). */
	public const LIST_META = '_wplm_agreed_list';

	/** Order meta: what the customer has paid so far (decimal string; absent = paid in full). */
	public const RECEIVED_META = '_wplm_amount_received';

	/** The form fields and the nonce action. */
	public const FIELD          = 'wplm_agreed_amount';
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
	}

	// -------------------------------------------------------------------------
	// Reading
	// -------------------------------------------------------------------------

	/**
	 * The licence-type price an agreed amount sells a line at, or null when none was agreed.
	 *
	 * @param \WC_Order_Item $item The line.
	 * @return float|null
	 * @throws \RuntimeException When an amount was agreed but its price is unreadable.
	 */
	public static function agreed_price( $item ): ?float {
		if ( ! $item instanceof \WC_Order_Item || '' === (string) $item->get_meta( self::AMOUNT_META ) ) {
			return null;
		}
		$price = (string) $item->get_meta( self::PRICE_META );
		if ( ! is_numeric( $price ) || (float) $price < 0 || ! is_finite( (float) $price ) ) {
			throw new \RuntimeException( 'the agreed amount on this line has no readable price; set it again on the order screen' );
		}
		return (float) $price;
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
	 * `woocommerce_after_order_itemmeta`: the agreed amount under a plan line — a field, the locked
	 * amount, or why the line cannot take one.
	 *
	 * @param int            $item_id Item id.
	 * @param \WC_Order_Item $item    The line.
	 * @param mixed          $product Its product.
	 * @return void
	 */
	public function render_item( $item_id, $item, $product = null ): void {
		unset( $product );
		if ( ! $item instanceof \WC_Order_Item_Product || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$order = $item->get_order();
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$amount = (string) $item->get_meta( self::AMOUNT_META );
		$list   = (string) $item->get_meta( self::LIST_META );
		$cur    = $order->get_currency();

		if ( self::locked( $order, $item ) ) {
			if ( '' === $amount ) {
				return;
			}
			echo '<p class="wplm-agreed-amount"><strong>' . esc_html__( 'Agreed amount:', 'wp-license-manager' ) . '</strong> ';
			echo esc_html(
				sprintf(
					/* translators: 1: agreed amount, 2: list price */
					__( '%1$s (list %2$s). Locked: the licence is issued.', 'wp-license-manager' ),
					self::money( (float) $amount, $cur ),
					self::money( (float) $list, $cur )
				)
			);
			echo '</p>';
			return;
		}

		$terms = $this->checkout->agreed_terms( $order, $item );
		if ( null === $terms ) {
			return;
		}
		if ( is_wp_error( $terms ) ) {
			echo '<p class="wplm-agreed-amount description">';
			/* translators: %s: why the line cannot take an agreed amount */
			echo esc_html( sprintf( __( 'Agreed amount: not available, because %s.', 'wp-license-manager' ), $terms->get_error_message() ) );
			echo '</p>';
			return;
		}

		$id = 'wplm-agreed-' . (int) $item_id;
		echo '<p class="wplm-agreed-amount">';
		echo '<label for="' . esc_attr( $id ) . '"><strong>' . esc_html__( 'Agreed amount (what the customer pays). Leave blank for list price.', 'wp-license-manager' ) . '</strong></label><br>';
		echo '<input type="text" inputmode="decimal" style="width:10em" id="' . esc_attr( $id ) . '" name="' . esc_attr( self::FIELD ) . '[' . (int) $item_id . ']" value="' . esc_attr( $amount ) . '" placeholder="' . esc_attr( wc_format_localized_price( (string) $terms['cap'] ) ) . '"> ';
		echo '<span class="description">';
		$hints = array(
			/* translators: %s: list price */
			sprintf( __( 'List price %s.', 'wp-license-manager' ), self::money( $terms['list'], $cur ) ),
		);
		if ( $terms['recurring'] ) {
			/* translators: %s: billing schedule (every month) */
			$hints[] = sprintf( __( 'Renewals bill the agreed amount too, %s.', 'wp-license-manager' ), $terms['schedule'] );
			if ( (float) $terms['pkg']->signup_fee > 0 ) {
				/* translators: %s: most it can be agreed at */
				$hints[] = sprintf( __( 'The sign-up fee is waived; at most %s.', 'wp-license-manager' ), self::money( $terms['cap'], $cur ) );
			}
		}
		if ( $terms['extras'] > 0 ) {
			/* translators: %s: the extras' total */
			$hints[] = sprintf( __( 'Add-ons keep their price (%s); the discount comes off the licence type.', 'wp-license-manager' ), self::money( $terms['extras'], $cur ) );
		}
		echo esc_html( implode( ' ', $hints ) );
		echo '</span></p>';
	}

	/**
	 * `woocommerce_admin_order_totals_after_total`: the "Amount received" field, the three lines when it
	 * is set, and the nonce for both fields.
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
		echo '<tr class="wplm-received-field"><td class="label"><label for="wplm-amount-received">' . esc_html__( 'Amount received (blank = paid in full):', 'wp-license-manager' ) . '</label></td><td width="1%"></td><td class="total">';
		echo '<input type="text" inputmode="decimal" style="width:8em" id="wplm-amount-received" name="' . esc_attr( self::RECEIVED_FIELD ) . '" value="' . esc_attr( (string) $order->get_meta( self::RECEIVED_META ) ) . '">';
		wp_nonce_field( self::NONCE, self::NONCE );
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
		$amounts  = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? array_map( 'strval', wp_unslash( $_POST[ self::FIELD ] ) ) : array();
		$received = isset( $_POST[ self::RECEIVED_FIELD ] ) ? (string) wp_unslash( $_POST[ self::RECEIVED_FIELD ] ) : null;
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		$errors = $this->save( $order, $amounts, $received );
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
	 * Save agreed amounts (line id => posted text) and the amount received (posted text, or null when
	 * not posted). Agreed amounts are all saved or none; the amount received is then checked against the
	 * order total they leave.
	 *
	 * @param \WC_Order   $order    The order.
	 * @param string[]    $amounts  Posted agreed amounts by line id.
	 * @param string|null $received Posted amount received.
	 * @return string[] What was refused (empty: all saved).
	 */
	public function save( \WC_Order $order, array $amounts, ?string $received ): array {
		$errors  = array();
		$changes = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! array_key_exists( $item_id, $amounts ) || ! $item instanceof \WC_Order_Item_Product ) {
				continue; // Not posted: unchanged.
			}
			if ( self::locked( $order, $item ) ) {
				continue; // Issued: the agreed amount is locked, whatever was posted.
			}
			$raw     = trim( (string) $amounts[ $item_id ] );
			$current = (string) $item->get_meta( self::AMOUNT_META );
			$terms   = $this->checkout->agreed_terms( $order, $item );
			if ( null === $terms ) {
				continue;
			}
			if ( '' === $raw ) {
				if ( '' !== $current ) {
					$changes[ $item_id ] = array( $item, null, $terms );
				}
				continue;
			}
			if ( is_wp_error( $terms ) ) {
				/* translators: 1: product name, 2: reason */
				$errors[] = sprintf( __( 'Agreed amount for "%1$s" cannot be set, because %2$s.', 'wp-license-manager' ), $item->get_name(), $terms->get_error_message() );
				continue;
			}
			$amount = self::parse( $raw );
			$error  = null === $amount ? __( 'must be a number of 0 or more', 'wp-license-manager' ) : $this->agreed_problem( $amount, $terms, $order->get_currency() );
			if ( null !== $error ) {
				/* translators: 1: product name, 2: what is wrong */
				$errors[] = sprintf( __( 'Agreed amount for "%1$s" %2$s.', 'wp-license-manager' ), $item->get_name(), $error );
				continue;
			}
			if ( '' === $current || abs( (float) $current - $amount ) >= 0.00005 ) {
				$changes[ $item_id ] = array( $item, $amount, $terms );
			}
		}
		if ( array() !== $errors ) {
			return $errors; // Nothing saved.
		}

		if ( array() !== $changes ) {
			// The order's own line objects: calculate_totals() reads those, not copies loaded again.
			foreach ( $changes as $change ) {
				$this->apply( $order, $change[0], $change[1], $change[2] );
			}
			$order->calculate_totals( wc_tax_enabled() );
			$order->save();
		}

		return $this->save_received( $order, $received );
	}

	/**
	 * Why an agreed amount cannot be used for a line, or null.
	 *
	 * @param float  $amount   The amount.
	 * @param array  $terms    {@see PlanCheckout::agreed_terms()}.
	 * @param string $currency Order currency.
	 * @return string|null
	 */
	private function agreed_problem( float $amount, array $terms, string $currency ): ?string {
		if ( $amount < 0 ) {
			return __( 'must be a number of 0 or more', 'wp-license-manager' );
		}
		if ( $amount > $terms['cap'] + 0.00001 ) {
			return (float) $terms['pkg']->signup_fee > 0 && $terms['recurring']
				/* translators: 1: amount, 2: list price per billing period */
				? sprintf( __( '(%1$s) is more than its list price per billing period (%2$s); the sign-up fee is waived', 'wp-license-manager' ), self::money( $amount, $currency ), self::money( $terms['cap'], $currency ) )
				/* translators: 1: amount, 2: list price */
				: sprintf( __( '(%1$s) is more than its list price (%2$s)', 'wp-license-manager' ), self::money( $amount, $currency ), self::money( $terms['cap'], $currency ) );
		}
		if ( $amount < $terms['extras'] - 0.00001 ) {
			/* translators: 1: amount, 2: the extras' total */
			return sprintf( __( '(%1$s) is below its add-ons (%2$s): add-ons keep their price and the discount comes off the licence type', 'wp-license-manager' ), self::money( $amount, $currency ), self::money( $terms['extras'], $currency ) );
		}
		if ( $terms['recurring'] && round( $amount - $terms['extras'], 4 ) <= 0 ) {
			return __( 'cannot leave a monthly or yearly licence free: every renewal invoice would be for nothing. Enter more than 0, or sell it as lifetime', 'wp-license-manager' );
		}
		return null;
	}

	/**
	 * Write an agreed amount on a line (or clear it, with null): its metas, its subtotal at the list
	 * price and its total at the agreed amount, and a note. The caller recalculates and saves the order.
	 *
	 * @param \WC_Order              $order  The order.
	 * @param \WC_Order_Item_Product $item   The line.
	 * @param float|null             $amount The agreed amount, or null to go back to list price.
	 * @param array|\WP_Error        $terms  {@see PlanCheckout::agreed_terms()}.
	 * @return void
	 */
	private function apply( \WC_Order $order, $item, ?float $amount, $terms ): void {
		$cur      = $order->get_currency();
		$decimals = max( 0, (int) wc_get_price_decimals() );
		$list     = is_array( $terms ) ? (float) $terms['list'] : (float) $item->get_meta( self::LIST_META );

		if ( null === $amount ) {
			$item->delete_meta_data( self::AMOUNT_META );
			$item->delete_meta_data( self::PRICE_META );
			$item->delete_meta_data( self::LIST_META );
			$ex = self::ex_tax( $list, $item );
			$item->set_subtotal( (string) $ex );
			$item->set_total( (string) $ex );
			$item->save();
			$order->add_order_note(
				/* translators: 1: product name, 2: list price */
				sprintf( __( 'WPLM: agreed amount removed for "%1$s": back to list price %2$s.', 'wp-license-manager' ), $item->get_name(), self::money( $list, $cur ) )
			);
			return;
		}

		$price = round( $amount - (float) $terms['extras'], $decimals );
		$item->update_meta_data( self::AMOUNT_META, wc_format_decimal( $amount, $decimals ) );
		$item->update_meta_data( self::PRICE_META, wc_format_decimal( $price, $decimals ) );
		$item->update_meta_data( self::LIST_META, wc_format_decimal( $list, $decimals ) );
		$item->set_subtotal( (string) self::ex_tax( $list, $item ) );
		$item->set_total( (string) self::ex_tax( $amount, $item ) );
		$item->save();

		$parts = array(
			sprintf(
				/* translators: 1: agreed amount, 2: product name, 3: list price */
				__( 'WPLM: Agreed amount %1$s for "%2$s" (list %3$s).', 'wp-license-manager' ),
				self::money( $amount, $cur ),
				$item->get_name(),
				self::money( $list, $cur )
			),
		);
		if ( $terms['recurring'] ) {
			/* translators: 1: renewal amount, 2: billing schedule */
			$parts[] = sprintf( __( 'Renewals bill %1$s, %2$s.', 'wp-license-manager' ), self::money( $amount, $cur ), $terms['schedule'] );
			if ( (float) $terms['pkg']->signup_fee > 0 ) {
				$parts[] = __( 'The sign-up fee is waived.', 'wp-license-manager' );
			}
		} else {
			$parts[] = __( 'Paid once.', 'wp-license-manager' );
		}
		if ( $terms['extras'] > 0 ) {
			/* translators: 1: the licence type's agreed price, 2: the extras' total */
			$parts[] = sprintf( __( 'The licence type is sold at %1$s; the add-ons keep their price (%2$s).', 'wp-license-manager' ), self::money( $price, $cur ), self::money( (float) $terms['extras'], $cur ) );
		}
		$order->add_order_note( implode( ' ', $parts ) );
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
			return array( __( 'Amount received must be a number of 0 or more.', 'wp-license-manager' ) );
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
		if ( 1 !== preg_match( '/^-?[0-9]+(\.[0-9]+)?$/', $text ) ) {
			return null;
		}
		$value = round( (float) $text, max( 0, (int) wc_get_price_decimals() ) );
		return is_finite( $value ) ? $value : null;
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
