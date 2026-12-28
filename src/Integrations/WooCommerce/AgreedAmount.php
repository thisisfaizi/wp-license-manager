<?php
/**
 * Agreed amount and amount received: the shop sells an order's licences below list price, and records
 * what the customer has paid so far.
 *
 * @package WPLM\Integrations\WooCommerce
 */

namespace WPLM\Integrations\WooCommerce;

use WPLM\Repositories\SubscriptionRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The shop sometimes closes a deal below list price (a licence type of Rs 40,000 with Rs 10,000 of
 * extras, sold for Rs 20,000), and sometimes is paid in parts. On the WooCommerce order screen, in the
 * order totals:
 *
 * - **Agreed amount for licences and add-ons**: what the customer pays for the order's licences and
 *   their extras together; other lines and shipping are added on top. Blank is list price. Saved with
 *   the order (`woocommerce_process_shop_order_meta` at 35: after WooCommerce saves the items at 10,
 *   before it saves the status at 40). Because it is written before the status is saved, the order
 *   WooCommerce then reads, completes and hands to the Completed email already has the new totals: the
 *   email never renders an order loaded before the change.
 *
 *   **The split.** The agreed amount is spread over every part of every licence line — each licence
 *   type at its list price per billing period, each extra at its list price — in proportion to list
 *   price, each share rounded to the shop's decimals; what rounding leaves over goes on the first licence
 *   type, so the shares add up to exactly the agreed amount. Each line keeps its list price as its
 *   subtotal and gets its shares as its total, so the order, the admin screen and every email show the
 *   discount. The order stores the split as saved (`_wplm_agreed_split`: the amount, and per line the
 *   list prices it was weighed at and its shares) with an HMAC over it (`_wplm_agreed_sig`), so only this
 *   screen's save can produce a valid agreed amount. The line meta (`_wplm_agreed_price`, …) is a record
 *   for people, never read for a price.
 *
 *   **Fulfilment** issues each licence at its saved share ({@see PlanCheckout::sold_at_agreed_amount()})
 *   and each extra at its saved share ({@see PlanCheckout::extras_at_agreed_amount()}), so a monthly or
 *   yearly licence's subscription, and a lifetime licence's monthly / yearly add-ons subscription, bill —
 *   and renew at — the discounted prices ({@see verified_shares()}). A split without a valid signature
 *   (order meta written any other way, or the site's security keys changed since) issues nothing: the
 *   order note asks for the amount to be saved again on the order screen, which signs it again. When
 *   the signature no longer holds, the shares of lines already issued are read back from the lines
 *   themselves (only if their recorded shares match what they charged; else the amount cannot be
 *   changed), never dropped. A line not yet issued
 *   is refused (the note says why; completing again retries) unless the order still takes an agreed
 *   amount for it and its total is still its share: a coupon, quantity or line total changed afterwards
 *   never issues a licence at a price the order does not charge. The shares are the saved ones, so a list
 *   price changed between a partial fulfilment and its retry never blocks the retry. The line meta is
 *   hidden from the line meta editor, and REST writes of any of this meta are refused before WooCommerce
 *   saves anything. The rules:
 *   - a sign-up fee is waived: the list first payment is the subtotal, so the fee is part of the
 *     discount, and a licence type weighs its price per period;
 *   - the amount may be 0 up to the list total per billing period (never more than a renewal would cost
 *     at list); nothing that renews may be left free (its renewal invoices would be for nothing);
 *   - refused, with the reason on the line: an add-on for a licence the customer already has, a
 *     free-trial licence type, a quantity other than 1, an order with a coupon. One refused line refuses
 *     the agreed amount (the split covers every licence line not yet issued).
 *
 *   Only users with WPLM's manage capability (`manage_options`, as for a subscription's Recurring
 *   Amount) see and set it: it sets what renewals bill. **The lock is per line**: an issued line's share
 *   is final; lines not yet issued can still be saved again or cleared (the amount then includes the
 *   issued shares, and must be at least their total). Once every licence line is issued the field is
 *   shown, not edited, and a posted value is ignored.
 *
 * - **Change agreed amount** (an order whose licences are all issued, including one issued at list
 *   price or before 1.4.0): an explicit action under the locked amount, with a required confirmation
 *   ("I understand this changes the order total and future renewals") and an optional "Email the
 *   customer the updated invoice" (off by default). The licence lines' totals become the new shares
 *   (same split, same rules: 0 up to the list total per period, nothing that renews left free, a
 *   quantity other than 1 or an add-on for an existing licence refused), the totals are recalculated
 *   and the split is signed again; the subscription items of the order's monthly / yearly parts (the
 *   licence's subscription, a lifetime licence's add-ons subscription) bill their new shares and each
 *   recurring total is again the sum of its items. Nothing is issued again, no key is generated, the
 *   status and the Completed email are not touched. Renewal orders already created and unpaid keep
 *   their amounts; they are listed in the note and on the screen. An order issued without a split
 *   (before 1.4.0, or at list price) is weighed at the list price its lines recorded (the subtotal,
 *   less the extras and the sign-up fee charged at checkout). A coupon does not refuse here: nothing is
 *   issued at the new price, and the amount typed is the licence lines' whole price. A free trial does
 *   not either: its order line keeps what it charged at checkout and only its subscription bills the
 *   new share. A line charged a sign-up fee is never taken below it. Refused, pointing to the
 *   subscription's own Recurring Amount: a subscription switched to another plan, billed on another
 *   schedule, or whose recurring amount is not the sum of its items (set by hand). The amount received
 *   must fit the new total, or nothing changes. Once changed, an issued line keeps its share through a
 *   coupon applied or removed afterwards ({@see keep_issued_shares()}).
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

	/**
	 * Order meta: the split as saved (JSON): the amount, and per line its weights (list prices of the
	 * licence type and each extra), its shares and its list price. Fulfilment reads this, never the line
	 * meta, and only when {@see SIG_META} vouches for it.
	 */
	public const SPLIT_META = '_wplm_agreed_split';

	/** Order meta: HMAC over the order id and {@see SPLIT_META}, written only by the order screen's save. */
	public const SIG_META = '_wplm_agreed_sig';

	/** Order meta: what the customer has paid so far (decimal string; absent = paid in full). */
	public const RECEIVED_META = '_wplm_amount_received';

	/** The form fields and the nonce action. */
	public const FIELD          = 'wplm_agreed_total';
	public const RECEIVED_FIELD = 'wplm_amount_received';
	public const NONCE          = 'wplm_agreed_amount_nonce';

	/** "Change agreed amount" on an issued order: the new amount, its confirmation, and the invoice email. */
	public const CHANGE_FIELD   = 'wplm_change_agreed_total';
	public const CHANGE_CONFIRM = 'wplm_change_agreed_confirm';
	public const CHANGE_EMAIL   = 'wplm_change_agreed_email';

	/** @var PlanCheckout */
	private PlanCheckout $checkout;

	/** @var SubscriptionRepository */
	private SubscriptionRepository $subscriptions;

	/** @var string[] What the last save wants the screen to show besides errors (unpaid renewals). */
	private array $notices = array();

	/** @var int The order whose updated invoice is emailed once WooCommerce has saved its billing details. */
	private int $invoice_due = 0;

	/**
	 * @param PlanCheckout                $checkout      Knows each plan line's list price.
	 * @param SubscriptionRepository|null $subscriptions Subscriptions (their items are repriced with an issued order).
	 */
	public function __construct( PlanCheckout $checkout, ?SubscriptionRepository $subscriptions = null ) {
		$this->checkout      = $checkout;
		$this->subscriptions = $subscriptions ?? new SubscriptionRepository();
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
		// Before the endpoint runs: WooCommerce saves a line (and its meta) before its pre-insert filter.
		add_filter( 'rest_request_before_callbacks', array( $this, 'refuse_rest_request' ), 10, 3 );
		add_filter( 'woocommerce_rest_prepare_shop_order_object', array( $this, 'hide_from_rest' ), 20 );
		// An issued licence line keeps its agreed share through a coupon applied or removed afterwards (and
		// "Recalculate"): WooCommerce resets line totals then.
		add_action( 'woocommerce_order_after_calculate_totals', array( $this, 'keep_issued_shares' ), 10, 2 );
	}

	/**
	 * `woocommerce_order_after_calculate_totals`: put every issued licence line of a signed split back at
	 * its share, and total again, when something reset its total (WooCommerce recalculates coupons from
	 * the subtotals when one is applied or removed). The agreed amount of an issued order changes only
	 * through "Change agreed amount". A free trial's line (which keeps what it charged) is left alone.
	 *
	 * @param mixed $and_taxes Whether taxes were calculated.
	 * @param mixed $order     The order.
	 * @return void
	 */
	public function keep_issued_shares( $and_taxes, $order ): void {
		static $busy = false;
		if ( $busy || ! $order instanceof \WC_Order || '' === (string) $order->get_meta( self::SPLIT_META ) ) {
			return;
		}
		$saved = self::saved_split( $order );
		if ( 'ok' !== $saved['state'] ) {
			return;
		}
		$decimals = max( 0, (int) wc_get_price_decimals() );
		$slack    = max( 0.01, 0.5 * pow( 10, -$decimals ) );
		$fixed    = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$entry = $saved['split']['lines'][ (string) $item_id ] ?? null;
			if ( ! self::issued( $item ) || ! is_array( $entry ) || ! empty( $entry['kept'] )
				|| ! is_numeric( $entry['shares']['licence'] ?? null ) || ! is_array( $entry['shares']['extras'] ?? null ) ) {
				continue;
			}
			$share = round( (float) $entry['shares']['licence'] + array_sum( array_map( 'floatval', $entry['shares']['extras'] ) ), $decimals );
			$ex    = self::ex_tax( $share, $item );
			if ( abs( (float) $item->get_total() - $ex ) > $slack ) {
				$fixed[] = sprintf(
					/* translators: 1: product name, 2: agreed share, 3: the total it was given */
					__( '"%1$s" kept at its agreed share %2$s (its total was set to %3$s).', 'wp-license-manager' ),
					$item->get_name(),
					self::money( $share, $order->get_currency() ),
					self::money( self::with_tax( (float) $item->get_total(), (float) $item->get_total_tax(), $item ), $order->get_currency() )
				);
				$item->set_total( (string) $ex );
			}
		}
		if ( array() === $fixed ) {
			return;
		}
		unset( $and_taxes ); // Taxes are recalculated whatever the outer call did: a reset line keeps no hand-set tax.
		$busy = true;
		try {
			$order->calculate_totals( true );
		} finally {
			$busy = false;
		}
		$order->add_order_note( __( 'WPLM:', 'wp-license-manager' ) . ' ' . implode( ' ', $fixed ) . ' ' . __( 'An issued order\'s agreed amount changes only through "Change agreed amount".', 'wp-license-manager' ) );
	}

	/** The line meta keys this feature owns. */
	public const ITEM_KEYS = array( self::AMOUNT_META, self::PRICE_META, self::EXTRAS_META, self::LIST_META );

	/** The order meta keys only this screen writes (the amount received is noted, not a price). */
	public const ORDER_KEYS = array( self::ORDER_META, self::ORDER_LIST_META, self::SPLIT_META, self::SIG_META );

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
	 * `rest_request_before_callbacks`: refuse a WooCommerce orders request (`/wc/vN/orders…`, batch
	 * included) that writes the agreed-amount meta, on the order or on a line, before anything is saved.
	 * The agreed amount is set on the order screen only.
	 *
	 * @param mixed            $response The response so far (an error stops here).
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
			if ( self::changes_own_meta( $order_id, $data ) ) {
				return new \WP_Error( 'wplm_agreed_amount_rest', __( 'The agreed amount is set on the order screen only.', 'wp-license-manager' ), array( 'status' => 400 ) );
			}
		}
		return $response;
	}

	/**
	 * Whether REST order data sets one of this feature's meta keys (on the order or a line) to anything
	 * but its stored value, or renames one of its rows (an entry with a row's `id` and another key).
	 * Sending a stored value back unchanged (a read-then-write round-trip) is fine.
	 *
	 * @param int   $order_id The order (0: a new order).
	 * @param mixed $data     Its request data.
	 * @return bool
	 */
	private static function changes_own_meta( int $order_id, $data ): bool {
		return self::changes_meta( $order_id, $data, array_merge( self::ITEM_KEYS, self::ORDER_KEYS ) );
	}

	/**
	 * Whether REST order data sets one of `$own` meta keys (on the order or a line) to anything but its
	 * stored value, or renames a row to or from one of them. Shared with offers ({@see OfferCheckout}).
	 *
	 * @param int      $order_id The order (0: a new order).
	 * @param mixed    $data     Its request data.
	 * @param string[] $own      The protected keys.
	 * @return bool
	 */
	public static function changes_meta( int $order_id, $data, array $own ): bool {
		if ( ! is_array( $data ) ) {
			return false;
		}
		$order   = $order_id > 0 ? wc_get_order( $order_id ) : null;
		$order   = $order instanceof \WC_Order ? $order : null;
		$differs = static function ( $meta, $holder ) use ( $own ): bool {
			if ( ! is_array( $meta ) ) {
				return false;
			}
			$key = (string) ( $meta['key'] ?? '' );
			// An entry naming a stored meta row by id updates that row, key included: renaming one of this
			// feature's rows (or another row to one of its keys) is a write of it.
			if ( null !== $holder && ! empty( $meta['id'] ) ) {
				foreach ( $holder->get_meta_data() as $row ) {
					if ( (int) $row->id === (int) $meta['id'] ) {
						if ( (string) $row->key !== $key && ( in_array( (string) $row->key, $own, true ) || in_array( $key, $own, true ) ) ) {
							return true;
						}
						break;
					}
				}
			}
			if ( ! in_array( $key, $own, true ) ) {
				return false;
			}
			$stored = null === $holder ? '' : (string) $holder->get_meta( $key );
			$value  = $meta['value'] ?? '';
			return ! is_scalar( $value ) || (string) $value !== $stored;
		};
		foreach ( (array) ( $data['meta_data'] ?? array() ) as $meta ) {
			if ( $differs( $meta, $order ) ) {
				return true;
			}
		}
		foreach ( (array) ( $data['line_items'] ?? array() ) as $line ) {
			$item = null !== $order && is_array( $line ) && ! empty( $line['id'] ) ? $order->get_item( (int) $line['id'] ) : null;
			foreach ( (array) ( is_array( $line ) ? ( $line['meta_data'] ?? array() ) : array() ) as $meta ) {
				if ( $differs( $meta, $item instanceof \WC_Order_Item ? $item : null ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * `woocommerce_rest_prepare_shop_order_object`: leave this feature's meta out of REST responses (the
	 * order's and its lines'), so a tool that reads an order and writes it back never sends it.
	 *
	 * @param mixed $response The response.
	 * @return mixed
	 */
	public function hide_from_rest( $response ) {
		if ( ! $response instanceof \WP_REST_Response ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}
		$own  = array_merge( self::ITEM_KEYS, self::ORDER_KEYS );
		$keep = static fn( array $metas ): array => array_values(
			array_filter(
				$metas,
				static function ( $meta ) use ( $own ): bool {
					$key = is_array( $meta ) ? ( $meta['key'] ?? '' ) : ( is_object( $meta ) ? ( $meta->key ?? '' ) : '' );
					return ! in_array( (string) $key, $own, true );
				}
			)
		);
		if ( is_array( $data['meta_data'] ?? null ) ) {
			$data['meta_data'] = $keep( $data['meta_data'] );
		}
		foreach ( (array) ( $data['line_items'] ?? array() ) as $i => $line ) {
			if ( is_array( $line ) && is_array( $line['meta_data'] ?? null ) ) {
				$data['line_items'][ $i ]['meta_data'] = $keep( $line['meta_data'] );
			}
		}
		$response->set_data( $data );
		return $response;
	}

	// -------------------------------------------------------------------------
	// Reading
	// -------------------------------------------------------------------------

	/**
	 * The split the order screen saved ({@see SPLIT_META}), if its signature holds.
	 *
	 * @param \WC_Order $order The order.
	 * @return array{state: string, split: array} `none` (nothing saved), `invalid` (written by anything
	 *                                           but the order screen's save, or unreadable) or `ok`.
	 */
	public static function saved_split( \WC_Order $order ): array {
		$json = (string) $order->get_meta( self::SPLIT_META );
		$sig  = (string) $order->get_meta( self::SIG_META );
		if ( '' === $json && '' === $sig && '' === (string) $order->get_meta( self::ORDER_META ) ) {
			return array(
				'state' => 'none',
				'split' => array(),
			);
		}
		$split = json_decode( $json, true );
		$ok    = '' !== $sig && hash_equals( self::sign( (int) $order->get_id(), $json ), $sig )
			&& is_array( $split ) && is_array( $split['lines'] ?? null ) && is_numeric( $split['amount'] ?? null )
			&& is_numeric( (string) $order->get_meta( self::ORDER_META ) )
			&& abs( (float) $order->get_meta( self::ORDER_META ) - (float) $split['amount'] ) < 0.00005;
		return array(
			'state' => $ok ? 'ok' : 'invalid',
			'split' => $ok ? $split : array(),
		);
	}

	/**
	 * The signature of a saved split: only the order screen's save, which checked it, can write one.
	 *
	 * @param int    $order_id The order.
	 * @param string $json     The split as stored.
	 * @return string
	 */
	private static function sign( int $order_id, string $json ): string {
		return hash_hmac( 'sha256', 'wplm-agreed|' . $order_id . '|' . $json, wp_salt( 'auth' ) );
	}

	/**
	 * Store a split and its signature on the order (not saved).
	 *
	 * @param \WC_Order $order The order.
	 * @param array     $split The split.
	 * @return void
	 */
	private static function store_split( \WC_Order $order, array $split ): void {
		$json = (string) wp_json_encode( $split );
		$order->update_meta_data( self::SPLIT_META, $json );
		$order->update_meta_data( self::SIG_META, self::sign( (int) $order->get_id(), $json ) );
	}

	/**
	 * Whether a line's licence (or subscription) is issued. An issued line's share is final.
	 *
	 * @param \WC_Order_Item $item The line.
	 * @return bool
	 */
	public static function issued( $item ): bool {
		return $item instanceof \WC_Order_Item && (
			'' !== (string) $item->get_meta( '_wplm_license_ids' )
			|| (int) $item->get_meta( '_wplm_subscription_id' ) > 0
			|| '' !== (string) $item->get_meta( '_wplm_entitlement_ids' ) );
	}

	/**
	 * What fulfilment sells a line at: its share of the order's agreed amount (`licence`, and `extras` in
	 * snapshot order), or null when it sells at list price.
	 *
	 * The share comes from the split the order screen saved, and only when its signature holds; nothing
	 * on the line, and no order meta written any other way, is trusted: with a bad signature nothing is
	 * issued until the amount is saved again on the order screen. The one exception is a line already
	 * issued (its add-ons retried): its share is read back from the line when the line's recorded shares
	 * add up and are what it charged ({@see issued_entry()}), else it is refused too. The split carries the list prices it
	 * was weighed at, so a list price changed since never moves a share. A line not yet issued is also refused unless the
	 * order still takes an agreed amount for it (no coupon, quantity 1, no trial, not an add-on) and its
	 * total is still its share — so a coupon added or removed, or a quantity or line total changed
	 * afterwards, never issues a licence at a price the order does not charge. A line already issued
	 * (its extras retried) keeps its saved share.
	 *
	 * @param \WC_Order              $order    The order.
	 * @param \WC_Order_Item_Product $item     The line being fulfilled.
	 * @param PlanCheckout           $checkout Knows each line's terms.
	 * @return array{licence: float, extras: float[]}|null
	 * @throws \RuntimeException When the line has a saved share but the order no longer matches it, or the
	 *                           agreed amount's signature does not hold.
	 */
	public static function verified_shares( \WC_Order $order, $item, PlanCheckout $checkout ): ?array {
		$saved = self::saved_split( $order );
		if ( 'none' === $saved['state'] && '' === (string) $item->get_meta( self::AMOUNT_META ) ) {
			return null;
		}
		if ( 'ok' !== $saved['state'] ) {
			// An issued line (its add-ons still waiting) keeps the share it was sold at, read back from the
			// line when the line confirms it ({@see issued_entry()}): no list price, no new save needed.
			$entry = self::issued( $item ) ? self::issued_entry( $item ) : false;
			if ( null === $entry ) {
				return null;
			}
			if ( is_array( $entry ) ) {
				return $entry['shares'];
			}
			// Neither the agreed price (unverifiable) nor list price (not what the order charges): stop, so
			// the shop saves it again (which signs it again). Also after the site's salts change.
			throw new \RuntimeException( __( 'the agreed amount must be saved again on the order screen: it was not saved there, was changed since, or the site\'s security keys changed', 'wp-license-manager' ) );
		}
		$entry = $saved['split']['lines'][ (string) $item->get_id() ] ?? null;
		if ( ! is_array( $entry ) || ! is_numeric( $entry['shares']['licence'] ?? null ) || ! is_array( $entry['shares']['extras'] ?? null ) ) {
			return null; // Not part of the agreed amount (added since): list price.
		}
		$shares = array(
			'licence' => (float) $entry['shares']['licence'],
			'extras'  => array_map( 'floatval', array_values( $entry['shares']['extras'] ) ),
		);
		if ( self::issued( $item ) ) {
			return $shares;
		}
		$fail  = static fn( string $why ): \RuntimeException => new \RuntimeException(
			/* translators: %s: what does not match */
			sprintf( __( 'the order no longer matches its agreed amount (%s). Set the agreed amount again on the order screen, or clear it', 'wp-license-manager' ), $why )
		);
		$terms = $checkout->agreed_terms( $order, $item );
		if ( is_wp_error( $terms ) ) {
			throw $fail( $terms->get_error_message() );
		}
		if ( null === $terms || count( $terms['items'] ) !== count( $shares['extras'] ) ) {
			throw $fail( __( 'this line\'s licence type or add-ons changed', 'wp-license-manager' ) );
		}
		$line = array(
			(int) $item->get_id() => array(
				'item'  => $item,
				'terms' => $terms,
			),
		);
		if ( ! self::totals_match( $line, array( (int) $item->get_id() => $shares ) ) ) {
			throw $fail( __( 'a licence line\'s total was changed after it was set', 'wp-license-manager' ) );
		}
		return $shares;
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
	private static function problems( float $amount, array $plan, string $cur, float $fixed = 0.0 ): array {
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
					? sprintf( __( 'The agreed amount (%1$s) is more than the list price of the order\'s licences and add-ons per billing period (%2$s); sign-up fees are waived.', 'wp-license-manager' ), self::money( $amount + $fixed, $cur ), self::money( $cap + $fixed, $cur ) )
					/* translators: 1: amount, 2: list total */
					: sprintf( __( 'The agreed amount (%1$s) is more than the list price of the order\'s licences and add-ons (%2$s).', 'wp-license-manager' ), self::money( $amount + $fixed, $cur ), self::money( $cap + $fixed, $cur ) ),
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
		unset( $order );
		return self::issued( $item );
	}

	/** Whether the current user may set an agreed amount (WPLM's manage capability). */
	public static function can_agree(): bool {
		return current_user_can( \WPLM\Admin\KeyReveal::CAPABILITY );
	}

	/**
	 * Whether the order's agreed amount is locked: every licence line is issued (lines not yet issued
	 * can still be re-saved or cleared).
	 *
	 * @param \WC_Order    $order    The order.
	 * @param PlanCheckout $checkout Knows the licence lines.
	 * @return bool
	 */
	public static function order_locked( \WC_Order $order, PlanCheckout $checkout ): bool {
		$issued = false;
		foreach ( $order->get_items() as $item ) {
			if ( self::issued( $item ) ) {
				$issued = true;
			} elseif ( null !== $checkout->agreed_terms( $order, $item ) ) {
				return false;
			}
		}
		return $issued;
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
		$terms  = self::issued( $item ) ? null : $this->checkout->agreed_terms( $order, $item );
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
	public static function plan_lines( \WC_Order $order, PlanCheckout $checkout, bool $open_only = false ): array {
		$lines   = array();
		$refused = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( $open_only && self::issued( $item ) ) {
				continue;
			}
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
			echo '<tr class="wplm-agreed-field"><td class="label"><label for="wplm-agreed-total">' . esc_html__( 'Agreed amount for licences and add-ons (what the customer pays for them):', 'wp-license-manager' ) . '</label></td><td width="1%"></td><td class="total">';
			if ( self::order_locked( $order, $this->checkout ) ) {
				echo '' !== $agreed
					/* translators: 1: agreed amount, 2: list total */
					? esc_html( sprintf( __( '%1$s (list %2$s). Locked: the licence is issued.', 'wp-license-manager' ), self::money( (float) $agreed, $cur ), self::money( (float) $order->get_meta( self::ORDER_LIST_META ), $cur ) ) )
					: esc_html__( 'List price. Locked: the licence is issued.', 'wp-license-manager' );
				$this->render_change( $order );
			} else {
				$plan  = self::plan_lines( $order, $this->checkout, true );
				$fixed = self::issued_shares( $order );
				if ( '' !== $fixed['error'] ) {
					$plan['refused'][] = $fixed['error'];
				}
				$cap  = $fixed['amount'];
				$list = $fixed['list'];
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
						__( 'Leave blank for list price. Other lines and shipping are added on top.', 'wp-license-manager' ),
						/* translators: %s: list total of the order's licences and add-ons */
						sprintf( __( 'List %s, licences and add-ons.', 'wp-license-manager' ), self::money( $list, $cur ) ),
						__( 'The discount is spread over the licences and add-ons by their list prices; renewals bill the discounted prices.', 'wp-license-manager' ),
					);
					if ( $fee ) {
						/* translators: %s: most it can be agreed at */
						$hints[] = sprintf( __( 'Sign-up fees are waived; at most %s.', 'wp-license-manager' ), self::money( $cap, $cur ) );
					}
					if ( $fixed['amount'] > 0 ) {
						/* translators: %s: the issued licences' shares */
						$hints[] = sprintf( __( 'Licences already issued keep their shares (%s): the amount includes them.', 'wp-license-manager' ), self::money( $fixed['amount'], $cur ) );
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
	 * "Change agreed amount" on an issued order: folded away until opened, then the new amount, the
	 * confirmation it needs, and whether to email the customer the updated invoice (off by default).
	 *
	 * @param \WC_Order $order The order, every licence line issued.
	 * @return void
	 */
	private function render_change( \WC_Order $order ): void {
		$cur  = $order->get_currency();
		$plan = $this->issued_plan( $order );
		echo '<details class="wplm-change-agreed"><summary><a>' . esc_html__( 'Change agreed amount', 'wp-license-manager' ) . '</a></summary>';
		if ( array() !== $plan['refused'] ) {
			/* translators: %s: the lines that refuse it, and why */
			echo '<span class="description">' . esc_html( sprintf( __( 'Cannot be changed: %s.', 'wp-license-manager' ), implode( '; ', $plan['refused'] ) ) ) . '</span>';
			echo '</details>';
			return;
		}
		$cap  = 0.0;
		$list = 0.0;
		$fee  = false;
		foreach ( $plan['lines'] as $line ) {
			$cap  += $line['terms']['cap'];
			$list += $line['terms']['list'];
			$fee   = $fee || $line['terms']['list'] > $line['terms']['cap'];
		}
		echo '<input type="text" inputmode="decimal" style="width:8em" id="wplm-change-agreed-total" name="' . esc_attr( self::CHANGE_FIELD ) . '" value="" placeholder="' . esc_attr( wc_format_localized_price( (string) $cap ) ) . '"><br>';
		$hints = array(
			/* translators: %s: list total of the order's licences and add-ons */
			sprintf( __( 'List %s, licences and add-ons.', 'wp-license-manager' ), self::money( $list, $cur ) ),
			__( 'The order total (a free trial\'s line keeps what it charged) and what its subscriptions bill from the next renewal change; no licence is issued again and no Completed email is sent.', 'wp-license-manager' ),
		);
		if ( $fee ) {
			/* translators: %s: most it can be agreed at */
			$hints[] = sprintf( __( 'Sign-up fees are waived; at most %s.', 'wp-license-manager' ), self::money( $cap, $cur ) );
		}
		$renewals = self::renewals_text( $this->unpaid_renewals( self::order_subscriptions( $order ) ) );
		if ( '' !== $renewals ) {
			$hints[] = $renewals;
		}
		echo '<span class="description">' . esc_html( implode( ' ', $hints ) ) . '</span><br>';
		echo '<label><input type="checkbox" name="' . esc_attr( self::CHANGE_CONFIRM ) . '" value="1"> ' . esc_html__( 'I understand this changes the order total and future renewals', 'wp-license-manager' ) . '</label><br>';
		echo '<label><input type="checkbox" name="' . esc_attr( self::CHANGE_EMAIL ) . '" value="1"> ' . esc_html__( 'Email the customer the updated invoice', 'wp-license-manager' ) . '</label>';
		echo '</details>';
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
		// "Change agreed amount" (an issued order): the field is posted even while folded away, so a blank
		// one changes nothing.
		$change = null;
		if ( self::can_agree() && isset( $_POST[ self::CHANGE_FIELD ] ) && is_string( $_POST[ self::CHANGE_FIELD ] ) && '' !== trim( (string) wp_unslash( $_POST[ self::CHANGE_FIELD ] ) ) ) {
			$change = array(
				'amount'  => trim( (string) wp_unslash( $_POST[ self::CHANGE_FIELD ] ) ),
				'confirm' => ! empty( $_POST[ self::CHANGE_CONFIRM ] ),
				'email'   => ! empty( $_POST[ self::CHANGE_EMAIL ] ),
			);
		}
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		$errors = $this->save( $order, $agreed, $received, $change );
		foreach ( $this->notices as $notice ) {
			\WC_Admin_Meta_Boxes::add_error( $notice ); // WooCommerce's only message after an order save.
		}
		if ( $this->invoice_due > 0 ) {
			// After WooCommerce saves the billing details (40): the invoice goes to the address on the screen.
			add_action( 'woocommerce_process_shop_order_meta', array( $this, 'send_due_invoice' ), 50, 1 );
		}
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
	 * `woocommerce_process_shop_order_meta` (50, added by a save that changed the agreed amount with
	 * "Email the customer the updated invoice" ticked): email the invoice once WooCommerce has saved the
	 * order's billing details.
	 *
	 * @param int $order_id The order.
	 * @return void
	 */
	public function send_due_invoice( $order_id ): void {
		remove_action( 'woocommerce_process_shop_order_meta', array( $this, 'send_due_invoice' ), 50 );
		if ( $this->invoice_due !== (int) $order_id ) {
			return;
		}
		$this->invoice_due = 0;
		$order             = wc_get_order( (int) $order_id );
		if ( $order instanceof \WC_Order ) {
			$this->send_invoice( $order );
		}
	}

	/**
	 * Save the agreed amount for the whole order and the amount received (each the posted text, or null
	 * when not posted), or change the agreed amount of an issued order. The amount received is then
	 * checked against the order total the agreed amount leaves.
	 *
	 * @param \WC_Order   $order    The order.
	 * @param string|null $agreed   Posted agreed amount.
	 * @param string|null $received Posted amount received.
	 * @param array|null  $change   "Change agreed amount" on an issued order: amount (text), confirm, email.
	 * @return string[] What was refused (empty: all saved).
	 */
	public function save( \WC_Order $order, ?string $agreed, ?string $received, ?array $change = null ): array {
		$this->notices     = array();
		$this->invoice_due = 0;
		$received          = null === $received ? null : trim( $received );
		if ( null !== $received && '' !== $received && ( null === self::parse( $received ) || self::parse( $received ) < 0 ) ) {
			return array( self::number_error( __( 'Amount received', 'wp-license-manager' ) ) ); // Nothing saved.
		}
		$locked  = self::order_locked( $order, $this->checkout );
		$changed = false;
		if ( null !== $agreed && ! $locked ) {
			$errors = $this->save_agreed( $order, trim( $agreed ) );
			if ( array() !== $errors ) {
				return $errors; // Nothing saved.
			}
		} elseif ( null !== $change && $locked ) {
			$result = $this->change_issued( $order, (string) ( $change['amount'] ?? '' ), ! empty( $change['confirm'] ), $received );
			if ( is_array( $result ) ) {
				return $result; // Nothing saved.
			}
			$changed = true === $result;
		}
		$errors = $this->save_received( $order, $received );
		if ( $changed && ! empty( $change['email'] ) && array() === $errors ) {
			$this->invoice_due = (int) $order->get_id();
		}
		return $errors;
	}

	// -------------------------------------------------------------------------
	// Changing the agreed amount of an issued order
	// -------------------------------------------------------------------------

	/**
	 * Change the agreed amount of an order whose licences are all issued (or set one on an order issued
	 * at list price, before 1.4.0 too): the licence lines' totals become the new shares (their subtotals
	 * stay at list), the order's totals are recalculated and the split is signed again, and each monthly
	 * / yearly part bills its new share from the next renewal on its subscription (the licence's, and a
	 * lifetime licence's add-ons subscription). Nothing is issued again, no key is generated, the status
	 * is not touched (so no Completed email). Renewal orders already created and unpaid keep their
	 * amounts: they are listed in the order note and on the screen.
	 *
	 * A line whose licence type started with a free trial keeps what it charged at checkout: only its
	 * subscription changes. A line charged a sign-up fee at checkout is never taken below that fee. The
	 * amount received (posted, or as stored) must fit the order total the change leaves, or nothing
	 * changes.
	 *
	 * @param \WC_Order   $order    The order, every licence line issued.
	 * @param string      $raw      The new amount as typed.
	 * @param bool        $confirm  "I understand this changes the order total and future renewals" ticked.
	 * @param string|null $received The amount received posted with it (null: not posted).
	 * @return true|string|string[] True when changed, 'unchanged' when it already was that amount, else
	 *                              what was refused.
	 */
	private function change_issued( \WC_Order $order, string $raw, bool $confirm, ?string $received = null ) {
		$cur      = $order->get_currency();
		$decimals = max( 0, (int) wc_get_price_decimals() );
		$amount   = self::parse( $raw );
		if ( null === $amount || $amount < 0 ) {
			return array( self::number_error( __( 'The agreed amount', 'wp-license-manager' ) ) );
		}
		if ( ! $confirm ) {
			return array( __( 'The agreed amount was not changed: tick "I understand this changes the order total and future renewals" to change it.', 'wp-license-manager' ) );
		}
		$plan = $this->issued_plan( $order );
		if ( array() !== $plan['refused'] ) {
			/* translators: %s: the lines that refuse it, and why */
			return array( sprintf( __( 'The agreed amount cannot be changed: %s.', 'wp-license-manager' ), implode( '; ', $plan['refused'] ) ) );
		}
		if ( array() === $plan['lines'] ) {
			return 'unchanged';
		}
		$problems = self::problems( $amount, $plan, $cur );
		if ( array() !== $problems ) {
			return $problems;
		}
		$shares = self::split( $amount, $plan['lines'] );
		$fees   = array();
		$lines  = array(); // The lines whose order total follows their share (not a free trial's).
		foreach ( $plan['lines'] as $item_id => $line ) {
			if ( ! empty( $line['terms']['kept'] ) ) {
				continue;
			}
			$lines[ $item_id ] = $line;
			$total             = round( $shares[ $item_id ]['licence'] + array_sum( $shares[ $item_id ]['extras'] ), $decimals );
			if ( $line['terms']['charged_fee'] > 0 && $total < $line['terms']['charged_fee'] - 0.00001 ) {
				$fees[] = sprintf(
					/* translators: 1: product name, 2: sign-up fee, 3: the line's share */
					__( '"%1$s" was charged a sign-up fee of %2$s at checkout, and this amount would take the line to %3$s. Enter more, or change the renewal amount on the subscription screen (License Manager → Subscriptions → Recurring Amount).', 'wp-license-manager' ),
					$line['item']->get_name(),
					self::money( $line['terms']['charged_fee'], $cur ),
					self::money( $total, $cur )
				);
			}
		}
		if ( array() !== $fees ) {
			return $fees;
		}
		$saved = self::saved_split( $order );
		if ( 'ok' === $saved['state'] && abs( (float) $saved['split']['amount'] - $amount ) < 0.00005
			&& self::same_shares( $saved['split'], $shares ) && self::totals_match( $lines, $shares ) ) {
			/* translators: %s: agreed amount */
			$this->notices[] = sprintf( __( 'The agreed amount is already %s: nothing changed.', 'wp-license-manager' ), self::money( $amount, $cur ) );
			return 'unchanged';
		}

		// The amount received must fit the total the change leaves, before anything is written.
		$total   = self::estimated_total( $order, $lines, $shares );
		$current = (string) $order->get_meta( self::RECEIVED_META );
		if ( null === $received ) {
			$paid = is_numeric( $current ) ? (float) $current : null;
		} else {
			$paid = '' === $received ? null : self::parse( $received );
		}
		if ( null !== $paid && $paid > $total + 0.00001 ) {
			return array(
				sprintf(
					/* translators: 1: amount received, 2: the order total the change would leave */
					__( 'The agreed amount was not changed: the amount received (%1$s) is more than the order total it would leave (%2$s). Lower the amount received, or enter a higher agreed amount.', 'wp-license-manager' ),
					self::money( $paid, $cur ),
					self::money( $total, $cur )
				),
			);
		}

		$missing = array();
		$subs    = $this->subscription_changes( $plan, $shares, $missing );
		if ( is_string( $subs ) ) {
			return array( $subs );
		}

		$was = 0.0;
		foreach ( $plan['lines'] as $item_id => $line ) {
			$entry = 'ok' === $saved['state'] ? ( $saved['split']['lines'][ (string) $item_id ] ?? null ) : null;
			if ( is_array( $entry ) && is_numeric( $entry['shares']['licence'] ?? null ) && is_array( $entry['shares']['extras'] ?? null ) ) {
				$was += (float) $entry['shares']['licence'] + array_sum( array_map( 'floatval', $entry['shares']['extras'] ) );
			} elseif ( ! empty( $line['terms']['kept'] ) ) {
				$was += $line['terms']['cap']; // A trial charged no price: it billed its list price per period.
			} else {
				$was += self::charged( $line['item'] );
			}
		}
		$was = round( $was, $decimals );

		$split = array(
			'amount' => (float) wc_format_decimal( $amount, $decimals ),
			'lines'  => array(),
		);
		$list  = 0.0;
		$notes = array();
		foreach ( $plan['lines'] as $item_id => $line ) {
			$item  = $line['item'];
			$terms = $line['terms'];
			$share = $shares[ $item_id ];
			$list += $terms['list'];
			$entry = array(
				'weights' => array(
					'licence' => (float) $terms['licence'],
					'extras'  => array_map( static fn( $extra ) => (float) $extra['amount'], $terms['items'] ),
				),
				'shares'  => $share,
				'list'    => (float) $terms['list'],
			);
			if ( ! empty( $terms['kept'] ) ) {
				$entry['kept'] = true; // The order line keeps what it charged; only renewals bill the share.
				$renews        = $share['licence'];
				foreach ( $terms['items'] as $n => $extra ) {
					$renews += $extra['renews'] ? $share['extras'][ $n ] : 0.0;
				}
				$notes[] = sprintf(
					/* translators: 1: product name, 2: what it charged at checkout, 3: renewal amount, 4: billing schedule */
					__( '"%1$s" started with a free trial, so the order keeps what it charged at checkout (%2$s: nothing for the licence); its renewals bill %3$s, %4$s.', 'wp-license-manager' ),
					$item->get_name(),
					self::money( self::charged( $item ), $cur ),
					self::money( $renews, $cur ),
					$terms['schedule']
				);
			} else {
				$this->write_line( $item, $terms, $share );
				$notes[] = $this->line_note( $item, $terms, $share, $cur );
			}
			$split['lines'][ (string) $item_id ] = $entry;
		}
		$order->update_meta_data( self::ORDER_META, wc_format_decimal( $amount, $decimals ) );
		$order->update_meta_data( self::ORDER_LIST_META, wc_format_decimal( $list, $decimals ) );
		self::store_split( $order, $split );
		if ( array() !== $lines ) {
			$order->calculate_totals( wc_tax_enabled() ); // Only free trials: the order's totals are left as they were.
		}

		$notes = array_merge( $notes, $this->apply_subscription_changes( $subs ), $missing, $plan['notes'] );
		if ( array() !== $order->get_coupon_codes() ) {
			$notes[] = sprintf(
				/* translators: %s: coupon codes */
				__( 'The coupon (%s) stays on the order as it was at checkout; the agreed amount replaces the licence lines\' price.', 'wp-license-manager' ),
				implode( ', ', $order->get_coupon_codes() )
			);
		}
		$renewals = self::renewals_text( $this->unpaid_renewals( array_keys( $subs ) ) );
		if ( '' !== $renewals ) {
			$notes[] = $renewals;
		}
		// Shown after the save (WooCommerce's only message box there is its error box): first that the
		// change was made.
		$this->notices[] = trim(
			sprintf(
				/* translators: %s: new agreed amount */
				__( 'Agreed amount changed to %s.', 'wp-license-manager' ),
				self::money( $amount, $cur )
			) . ' ' . implode( ' ', array_filter( array_merge( $missing, array( $renewals ) ) ) )
		);
		$user = wp_get_current_user();
		$who  = $user instanceof \WP_User && $user->exists() ? ( '' !== (string) $user->display_name ? (string) $user->display_name : (string) $user->user_login ) : __( 'an unknown user', 'wp-license-manager' );
		$order->add_order_note(
			sprintf(
				/* translators: 1: old amount, 2: new amount, 3: user, 4: list total */
				__( 'WPLM: Agreed amount changed from %1$s to %2$s by %3$s (list %4$s). No licence was issued again.', 'wp-license-manager' ),
				self::money( $was, $cur ),
				self::money( $amount, $cur ),
				$who,
				self::money( $list, $cur )
			) . ' ' . implode( ' ', $notes )
		);
		$order->save();
		return true;
	}

	/**
	 * The order total the new shares would leave: the order's total with each changed line's total (and
	 * its tax, in proportion, or at the base rates when the line charged nothing) replaced.
	 *
	 * @param \WC_Order $order  The order.
	 * @param array     $lines  The lines that change ({@see issued_plan()}).
	 * @param array     $shares {@see split()}.
	 * @return float
	 */
	private static function estimated_total( \WC_Order $order, array $lines, array $shares ): float {
		$decimals = max( 0, (int) wc_get_price_decimals() );
		$total    = (float) $order->get_total();
		foreach ( $lines as $item_id => $line ) {
			$item    = $line['item'];
			$new_ex  = self::ex_tax( round( $shares[ $item_id ]['licence'] + array_sum( $shares[ $item_id ]['extras'] ), $decimals ), $item );
			$old_ex  = (float) $item->get_total();
			$old_tax = (float) $item->get_total_tax();
			if ( $old_ex > 0 ) {
				$new_tax = $old_tax * $new_ex / $old_ex;
			} elseif ( wc_tax_enabled() && 'taxable' === $item->get_tax_status() ) {
				$new_tax = array_sum( \WC_Tax::calc_tax( $new_ex, \WC_Tax::get_base_tax_rates( $item->get_tax_class() ), false ) );
			} else {
				$new_tax = 0.0;
			}
			$total += $new_ex + $new_tax - $old_ex - $old_tax;
		}
		return round( $total, $decimals );
	}

	/**
	 * The licence lines of an issued order with what they are weighed at, and why the agreed amount
	 * cannot be changed (a quantity other than 1, an add-on for a licence the customer already has).
	 *
	 * Weights: the ones the saved split recorded, when it is signed; otherwise (an order issued before
	 * 1.4.0, at list price, or a split no longer signed) the list price the line recorded: its subtotal
	 * (or its recorded list price), less the extras' list prices and the sign-up fee it was charged (its
	 * subscription's; the licence type's current fee, noted, when there is none), is the licence type's
	 * price per period. When that leaves nothing (a free trial charged no price at checkout) the licence
	 * type's price is used.
	 *
	 * Each line's terms also carry `charged_fee` (the sign-up fee charged at checkout) and `kept` (a free
	 * trial: the order line keeps what it charged).
	 *
	 * @param \WC_Order $order The order.
	 * @return array{lines: array<int, array{item: \WC_Order_Item_Product, terms: array}>, refused: string[], notes: string[]}
	 */
	private function issued_plan( \WC_Order $order ): array {
		$saved    = self::saved_split( $order );
		$decimals = max( 0, (int) wc_get_price_decimals() );
		$lines    = array();
		$refused  = array();
		$notes    = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! self::issued( $item ) ) {
				continue;
			}
			$terms = $this->checkout->agreed_terms( $order, $item, true );
			if ( null === $terms ) {
				continue;
			}
			if ( is_wp_error( $terms ) ) {
				/* translators: 1: product name, 2: reason */
				$refused[] = sprintf( __( '"%1$s": %2$s', 'wp-license-manager' ), $item->get_name(), $terms->get_error_message() );
				continue;
			}
			$sub_id  = (int) $item->get_meta( '_wplm_subscription_id' );
			$sub     = $terms['recurring'] && $sub_id > 0 ? $this->subscriptions->find_by_id( $sub_id ) : null;
			$charged = null !== $sub ? max( 0.0, (float) $sub->signup_fee ) : null; // The fee charged at checkout.
			$entry   = 'ok' === $saved['state'] ? ( $saved['split']['lines'][ (string) $item_id ] ?? null ) : null;
			$weights = is_array( $entry ) ? ( $entry['weights'] ?? null ) : null;
			if ( is_array( $weights ) && empty( $entry['rebuilt'] ) && is_numeric( $weights['licence'] ?? null ) && is_array( $weights['extras'] ?? null )
				&& count( $weights['extras'] ) === count( $terms['items'] ) && is_numeric( $entry['list'] ?? null ) ) {
				$licence = (float) $weights['licence'];
				$extras  = array_map( 'floatval', array_values( $weights['extras'] ) );
				$list    = (float) $entry['list'];
				$charged = $charged ?? 0.0;
			} else {
				$extras = array_map( static fn( $extra ) => (float) $extra['amount'], $terms['items'] );
				$fee    = $charged ?? max( 0.0, $terms['list'] - $terms['cap'] );
				if ( null === $charged && $fee > 0 ) {
					$notes[] = sprintf(
						/* translators: 1: product name, 2: sign-up fee */
						__( '"%1$s": the sign-up fee charged at checkout is not recorded, so the licence type\'s current fee (%2$s) was taken off its list price.', 'wp-license-manager' ),
						$item->get_name(),
						self::money( $fee, $order->get_currency() )
					);
				}
				$charged  = $fee;
				$recorded = (string) $item->get_meta( self::LIST_META );
				$recorded = is_numeric( $recorded ) ? (float) $recorded : self::with_tax( (float) $item->get_subtotal(), (float) $item->get_subtotal_tax(), $item );
				$licence  = round( $recorded - $fee - array_sum( $extras ), $decimals );
				$list     = $recorded;
				if ( $licence < 0 || ( $licence <= 0 && $terms['licence'] > 0 ) ) {
					$licence = $terms['licence'];
					$list    = $fee + $licence + array_sum( $extras );
				}
			}
			foreach ( array_keys( $terms['items'] ) as $n ) {
				$terms['items'][ $n ]['amount'] = $extras[ $n ];
			}
			$terms['licence']     = round( $licence, $decimals );
			$terms['extras']      = round( array_sum( $extras ), $decimals );
			$terms['cap']         = round( $licence + array_sum( $extras ), $decimals );
			$terms['list']        = round( $list, $decimals );
			$terms['charged_fee'] = round( (float) $charged, $decimals );
			// Sold with a free trial: fulfilment sets the subscription's trial end only then (whatever the
			// licence type says now).
			$terms['kept']           = $terms['recurring'] && null !== $sub && null !== $sub->trial_end && '' !== (string) $sub->trial_end;
			$lines[ (int) $item_id ] = array(
				'item'  => $item,
				'terms' => $terms,
			);
		}
		return array(
			'lines'   => $lines,
			'refused' => $refused,
			'notes'   => $notes,
		);
	}

	/**
	 * Write a licence line's shares: the record for people, its subtotal at list and its total at its
	 * share (saved).
	 *
	 * @param \WC_Order_Item_Product $item  The line.
	 * @param array                  $terms Its terms.
	 * @param array                  $share Its shares.
	 * @return void
	 */
	private function write_line( $item, array $terms, array $share ): void {
		$decimals = max( 0, (int) wc_get_price_decimals() );
		$total    = round( $share['licence'] + array_sum( $share['extras'] ), $decimals );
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
	}

	/**
	 * What each subscription item of the order's monthly / yearly parts bills after the change: the
	 * licence type's item on the licence's subscription, and each renewing extra's item (on that
	 * subscription, or on a lifetime licence's add-ons subscription). Items of other orders are never
	 * touched. A renewing extra already added whose item is not on the subscription (removed since) has
	 * nothing to change: it is named in `$missing`, for the note and the screen.
	 *
	 * @param array    $plan    {@see issued_plan()}.
	 * @param array    $shares  {@see split()}.
	 * @param string[] $missing Filled with what renews on the order but is not on a subscription.
	 * @return array<int, array<int, float>>|string Subscription id => item id => new line total; or why not.
	 */
	private function subscription_changes( array $plan, array $shares, array &$missing ) {
		$changes = array();
		$expect  = array(); // Subscription id => array( interval, period ) as the order sold it.
		$items   = array();
		$read    = function ( int $sub_id ) use ( &$items ): array {
			if ( ! isset( $items[ $sub_id ] ) ) {
				$items[ $sub_id ] = $this->subscriptions->get_items( $sub_id );
			}
			return $items[ $sub_id ];
		};
		foreach ( $plan['lines'] as $item_id => $line ) {
			$item  = $line['item'];
			$terms = $line['terms'];
			$share = $shares[ $item_id ];
			$sub   = (int) $item->get_meta( '_wplm_subscription_id' );
			if ( $terms['recurring'] && $sub > 0 ) {
				$found = null;
				$plain = array();
				foreach ( $read( $sub ) as $sub_item ) {
					if ( ! empty( $sub_item->meta['addon'] ) || ! empty( $sub_item->meta['adjustment'] ) ) {
						continue;
					}
					$plain[] = $sub_item;
					if ( (int) ( $sub_item->meta['order_item_id'] ?? 0 ) === (int) $item_id ) {
						$found = $sub_item;
					}
				}
				if ( null === $found && 1 === count( $plain ) && ! isset( $plain[0]->meta['order_item_id'] ) ) {
					$found = $plain[0]; // Written before items named their order line.
				}
				if ( null === $found ) {
					/* translators: 1: subscription id, 2: product name */
					return sprintf( __( 'Subscription #%1$d no longer bills the licence type of "%2$s" (it was changed since), so the agreed amount cannot be changed here. Change its Recurring Amount on the subscription screen.', 'wp-license-manager' ), $sub, $item->get_name() );
				}
				$changes[ $sub ][ $found->id ] = $share['licence'];
				$expect[ $sub ]                = array( max( 1, (int) $terms['pkg']->billing_interval ), (string) $terms['pkg']->billing_period );
			}
			$extras_sub = $terms['recurring'] ? $sub : (int) $item->get_meta( '_wplm_addons_subscription_id' );
			// Extras still waiting (not added yet) are added later at the new shares the split now holds.
			$added = '' !== (string) $item->get_meta( '_wplm_entitlement_ids' );
			foreach ( $terms['items'] as $n => $extra ) {
				if ( ! $extra['renews'] ) {
					continue;
				}
				$matched = false;
				foreach ( $extras_sub > 0 ? $read( $extras_sub ) : array() as $sub_item ) {
					if ( ! empty( $sub_item->meta['addon'] ) && (int) ( $sub_item->meta['order_item_id'] ?? 0 ) === (int) $item_id
						&& (string) ( $sub_item->meta['extra_id'] ?? '' ) === (string) $extra['id'] ) {
						$changes[ $extras_sub ][ $sub_item->id ] = $share['extras'][ $n ];
						$matched                                 = true;
						if ( ! $terms['recurring'] && null !== $extra['cycle'] ) {
							$expect[ $extras_sub ] = array( 1, (string) $extra['cycle'] );
						}
					}
				}
				if ( ! $matched && $added ) {
					$missing[] = sprintf(
						/* translators: %s: add-on label */
						__( '%s is no longer billed on a subscription, so no renewal of it changed.', 'wp-license-manager' ),
						'' !== $extra['label'] ? $extra['label'] : $item->get_name()
					);
				}
			}
		}
		// A subscription that no longer bills what the order sold is left to its own screen: switched to
		// another plan, billed on another schedule, or its recurring amount set by hand.
		foreach ( array_keys( $changes ) as $sub_id ) {
			$sub = $this->subscriptions->find_by_id( (int) $sub_id );
			$sum = 0.0;
			$why = '';
			foreach ( $read( $sub_id ) as $sub_item ) {
				$sum += $sub_item->line_total;
				if ( '' === $why && ! empty( $sub_item->meta['adjustment'] ) ) {
					$why = __( 'has an adjustment item (its recurring amount was changed by hand before an add-on was added)', 'wp-license-manager' );
				}
				if ( '' === $why && ! empty( $sub_item->meta['switched'] ) ) {
					$why = __( 'was switched to another plan since', 'wp-license-manager' );
				}
			}
			if ( '' === $why && null !== $sub && isset( $expect[ $sub_id ] )
				&& ( max( 1, (int) $sub->billing_interval ) !== $expect[ $sub_id ][0] || (string) $sub->billing_period !== $expect[ $sub_id ][1] ) ) {
				/* translators: %s: billing schedule, e.g. "every year" */
				$why = sprintf( __( 'now bills %s, not as this order sold it', 'wp-license-manager' ), \WPLM\Services\AddonService::schedule( max( 1, (int) $sub->billing_interval ), (string) $sub->billing_period ) );
			}
			if ( '' === $why && null !== $sub && abs( (float) $sub->recurring_total - $sum ) > 0.005 ) {
				/* translators: 1: recurring amount, 2: what its items add up to */
				$why = sprintf( __( 'bills %1$s, set by hand (its items add up to %2$s)', 'wp-license-manager' ), self::money( (float) $sub->recurring_total, (string) $sub->currency ), self::money( $sum, (string) $sub->currency ) );
			}
			if ( '' !== $why ) {
				/* translators: 1: subscription id, 2: why */
				return sprintf( __( 'Subscription #%1$d %2$s, so the agreed amount cannot be changed here. Change its Recurring Amount on the subscription screen.', 'wp-license-manager' ), (int) $sub_id, $why );
			}
		}
		return $changes;
	}

	/**
	 * Write the new line totals onto the subscriptions; each recurring total is again the sum of its
	 * items (as add-ons keep it).
	 *
	 * @param array<int, array<int, float>> $changes {@see subscription_changes()}.
	 * @return string[] One note per subscription.
	 */
	private function apply_subscription_changes( array $changes ): array {
		$notes = array();
		foreach ( $changes as $sub_id => $totals ) {
			$before = $this->subscriptions->find_by_id( (int) $sub_id );
			foreach ( $totals as $sub_item_id => $total ) {
				$this->subscriptions->update_item( (int) $sub_item_id, array( 'line_total' => round( (float) $total, 4 ) ) );
			}
			$sum = 0.0;
			foreach ( $this->subscriptions->get_items( (int) $sub_id ) as $sub_item ) {
				$sum += $sub_item->line_total;
			}
			$this->subscriptions->update( (int) $sub_id, array( 'recurring_total' => round( $sum, 4 ) ) );
			$cur     = null !== $before ? (string) $before->currency : '';
			$notes[] = sprintf(
				/* translators: 1: subscription id, 2: new recurring amount, 3: old recurring amount */
				__( 'Subscription #%1$d now bills %2$s from its next renewal (was %3$s).', 'wp-license-manager' ),
				(int) $sub_id,
				self::money( $sum, $cur ),
				self::money( null !== $before ? (float) $before->recurring_total : 0.0, $cur )
			);
		}
		return $notes;
	}

	/**
	 * Renewal orders already created for these subscriptions and not paid (pending, on hold, failed):
	 * the orders stamped with one of them (`_wplm_subscription_id` order meta, which only renewal orders
	 * carry), newest 100 at most.
	 *
	 * @param int[] $sub_ids Subscription ids.
	 * @return \WC_Order[]
	 */
	private function unpaid_renewals( array $sub_ids ): array {
		global $wpdb;
		$sub_ids = array_values( array_unique( array_filter( array_map( 'intval', $sub_ids ) ) ) );
		if ( array() === $sub_ids ) {
			return array();
		}
		$hpos   = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$table  = $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta;
		$column = $hpos ? 'order_id' : 'post_id';
		$in     = implode( ',', array_fill( 0, count( $sub_ids ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery -- table and column are WooCommerce's; values are placeholders.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT {$column} FROM {$table} WHERE meta_key = '_wplm_subscription_id' AND meta_value IN ({$in}) ORDER BY {$column} DESC LIMIT 100",
				array_map( 'strval', $sub_ids )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery
		$found = array();
		foreach ( (array) $ids as $id ) {
			$o = wc_get_order( (int) $id );
			if ( $o instanceof \WC_Order && in_array( $o->get_status(), array( 'pending', 'on-hold', 'failed' ), true )
				&& '1' === (string) $o->get_meta( '_wplm_is_renewal' ) && in_array( (int) $o->get_meta( '_wplm_subscription_id' ), $sub_ids, true ) ) {
				$found[ $o->get_id() ] = $o;
			}
		}
		ksort( $found );
		return array_values( $found );
	}

	/**
	 * "Renewal orders already created and unpaid keep their amounts: #12 (Rs 50,000) …", or ''.
	 *
	 * @param \WC_Order[] $orders Unpaid renewal orders.
	 * @return string
	 */
	private static function renewals_text( array $orders ): string {
		if ( array() === $orders ) {
			return '';
		}
		$list = array();
		foreach ( $orders as $renewal ) {
			$list[] = sprintf( '#%1$s (%2$s)', $renewal->get_order_number(), self::money( (float) $renewal->get_total(), $renewal->get_currency() ) );
		}
		/* translators: %s: renewal orders and their totals */
		return sprintf( __( 'Renewal orders already created and unpaid keep their old amounts: %s. Change or cancel them by hand.', 'wp-license-manager' ), implode( ', ', $list ) );
	}

	/**
	 * The subscriptions an order's issued licence lines bill on (the licence's, and add-ons').
	 *
	 * @param \WC_Order $order The order.
	 * @return int[]
	 */
	private static function order_subscriptions( \WC_Order $order ): array {
		$ids = array();
		foreach ( $order->get_items() as $item ) {
			foreach ( array( '_wplm_subscription_id', '_wplm_addons_subscription_id' ) as $key ) {
				$id = (int) $item->get_meta( $key );
				if ( $id > 0 ) {
					$ids[ $id ] = $id;
				}
			}
		}
		return array_values( $ids );
	}

	/**
	 * Email the customer WooCommerce's invoice / order details for the order (its new totals).
	 *
	 * @param \WC_Order $order The order.
	 * @return void
	 */
	private function send_invoice( \WC_Order $order ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->mailer() ) {
			return;
		}
		$emails = WC()->mailer()->get_emails();
		if ( ! isset( $emails['WC_Email_Customer_Invoice'] ) ) {
			return;
		}
		$emails['WC_Email_Customer_Invoice']->trigger( $order->get_id(), $order );
		$order->add_order_note( __( 'WPLM: the updated invoice was emailed to the customer.', 'wp-license-manager' ) );
	}

	/**
	 * What a line charges, as the shop enters prices (its total, plus its tax when prices include tax).
	 *
	 * @param \WC_Order_Item_Product $item The line.
	 * @return float
	 */
	private static function charged( $item ): float {
		return self::with_tax( (float) $item->get_total(), (float) $item->get_total_tax(), $item );
	}

	/**
	 * An amount before tax as the shop enters prices: with its tax when prices include tax.
	 *
	 * @param float                  $amount Before tax.
	 * @param float                  $tax    Its tax.
	 * @param \WC_Order_Item_Product $item   The line.
	 * @return float
	 */
	private static function with_tax( float $amount, float $tax, $item ): float {
		if ( ! wc_tax_enabled() || ! wc_prices_include_tax() || 'taxable' !== $item->get_tax_status() ) {
			return $amount;
		}
		return $amount + $tax;
	}

	/**
	 * Save (or clear, with '') the order's agreed amount.
	 *
	 * @param \WC_Order $order The order, not locked.
	 * @param string    $raw   Posted text.
	 * @return string[] What was refused.
	 */
	private function save_agreed( \WC_Order $order, string $raw ): array {
		$cur   = $order->get_currency();
		$plan  = self::plan_lines( $order, $this->checkout, true ); // Lines not yet issued.
		$fixed = self::issued_shares( $order );                     // Issued lines keep their shares.
		$saved = self::saved_split( $order );
		if ( '' !== $fixed['error'] ) {
			return array( $fixed['error'] );
		}

		if ( '' === $raw ) {
			if ( 'none' !== $saved['state'] || $this->has_shares( $order ) ) {
				$this->clear( $order, $fixed );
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
		if ( $amount < $fixed['amount'] - 0.00001 ) {
			return array(
				sprintf(
					/* translators: 1: amount, 2: the issued licences' shares */
					__( 'The agreed amount (%1$s) is less than the shares of the licences already issued (%2$s), which cannot change.', 'wp-license-manager' ),
					self::money( $amount, $cur ),
					self::money( $fixed['amount'], $cur )
				),
			);
		}
		$decimals = max( 0, (int) wc_get_price_decimals() );
		$open     = round( $amount - $fixed['amount'], $decimals );
		$problems = self::problems( $open, $plan, $cur, $fixed['amount'] );
		if ( array() !== $problems ) {
			return $problems;
		}
		$shares = self::split( $open, $plan['lines'] );
		if ( 'ok' === $saved['state'] && abs( (float) $saved['split']['amount'] - $amount ) < 0.00005
			&& self::totals_match( $plan['lines'], $shares ) && self::same_shares( $saved['split'], $shares ) ) {
			return array(); // Unchanged, and the lines still carry it.
		}

		$split = array(
			'amount' => (float) wc_format_decimal( $amount, $decimals ),
			'lines'  => $fixed['lines'],
		);
		$list  = $fixed['list'];
		$notes = array();
		foreach ( $plan['lines'] as $item_id => $line ) {
			$item  = $line['item'];
			$terms = $line['terms'];
			$share = $shares[ $item_id ];
			$list += $terms['list'];
			$this->write_line( $item, $terms, $share );
			$split['lines'][ (string) $item_id ] = array(
				'weights' => array(
					'licence' => (float) $terms['licence'],
					'extras'  => array_map( static fn( $extra ) => (float) $extra['amount'], $terms['items'] ),
				),
				'shares'  => $share,
				'list'    => (float) $terms['list'],
			);
			$notes[]                             = $this->line_note( $item, $terms, $share, $cur );
		}
		$order->update_meta_data( self::ORDER_META, wc_format_decimal( $amount, $decimals ) );
		$order->update_meta_data( self::ORDER_LIST_META, wc_format_decimal( $list, $decimals ) );
		self::store_split( $order, $split );
		$order->calculate_totals( wc_tax_enabled() );
		$order->add_order_note(
			sprintf(
				/* translators: 1: agreed amount, 2: list total */
				__( 'WPLM: Agreed amount %1$s for the licences and add-ons (list %2$s).', 'wp-license-manager' ),
				self::money( $amount, $cur ),
				self::money( $list, $cur )
			) . ' ' . implode( ' ', $notes )
		);
		$order->save();
		return array();
	}

	/**
	 * The saved shares of the lines already issued, which never change: their total, their list prices
	 * and their entries of the saved split.
	 *
	 * @param \WC_Order $order The order.
	 * @return array{amount: float, list: float, lines: array}
	 */
	private static function issued_shares( \WC_Order $order ): array {
		$saved = self::saved_split( $order );
		$out   = array(
			'amount' => 0.0,
			'list'   => 0.0,
			'lines'  => array(),
			'error'  => '',
		);
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! self::issued( $item ) ) {
				continue;
			}
			if ( 'ok' === $saved['state'] ) {
				$entry = $saved['split']['lines'][ (string) $item_id ] ?? null;
			} else {
				// The signature no longer holds (the site's security keys changed, or meta was edited): read
				// the share back from what the line actually charged, never drop it.
				$entry = self::issued_entry( $item );
				if ( false === $entry ) {
					$out['error'] = sprintf(
						/* translators: %s: product name */
						__( 'The share of the licence already issued for "%s" cannot be confirmed (the agreed amount\'s signature no longer holds and the line does not show what it was sold at), so the agreed amount cannot be changed on this order.', 'wp-license-manager' ),
						$item->get_name()
					);
					return $out;
				}
			}
			if ( is_array( $entry ) ) {
				$out['amount']                    += (float) ( $entry['shares']['licence'] ?? 0 ) + array_sum( array_map( 'floatval', (array) ( $entry['shares']['extras'] ?? array() ) ) );
				$out['list']                      += (float) ( $entry['list'] ?? 0 );
				$out['lines'][ (string) $item_id ] = $entry;
			}
		}
		return $out;
	}

	/**
	 * An issued line's split entry read back from the line itself, when the saved split cannot be
	 * trusted: null when it was sold at list price (no agreed share), false when it cannot be confirmed.
	 * The shares recorded on the line are taken only when they add up to its share and the line's total
	 * is that share (what the order charged for it).
	 *
	 * @param \WC_Order_Item_Product $item The issued line.
	 * @return array|null|false
	 */
	private static function issued_entry( $item ) {
		$amount = (string) $item->get_meta( self::AMOUNT_META );
		if ( '' === $amount ) {
			return null;
		}
		$price  = (string) $item->get_meta( self::PRICE_META );
		$extras = (string) $item->get_meta( self::EXTRAS_META );
		$extras = '' === $extras ? array() : json_decode( $extras, true );
		if ( ! is_numeric( $amount ) || ! is_numeric( $price ) || ! is_array( $extras ) ) {
			return false;
		}
		foreach ( $extras as $value ) {
			if ( ! is_numeric( $value ) ) {
				return false;
			}
		}
		$extras   = array_map( 'floatval', array_values( $extras ) );
		$decimals = max( 0, (int) wc_get_price_decimals() );
		$slack    = max( 0.01, 0.5 * pow( 10, -$decimals ) );
		$total    = round( (float) $price + array_sum( $extras ), $decimals );
		if ( abs( $total - (float) $amount ) > $slack || abs( (float) $item->get_total() - self::ex_tax( $total, $item ) ) > $slack ) {
			return false;
		}
		$shares = array(
			'licence' => (float) $price,
			'extras'  => $extras,
		);
		return array(
			'weights' => $shares, // Not known any more; an issued line's weights are never used.
			'shares'  => $shares,
			'list'    => (float) $item->get_meta( self::LIST_META ),
			'rebuilt' => true,
		);
	}

	/**
	 * Whether a saved split already gives these lines these shares.
	 *
	 * @param array $split  The saved split.
	 * @param array $shares Item id => shares.
	 * @return bool
	 */
	private static function same_shares( array $split, array $shares ): bool {
		foreach ( $shares as $item_id => $share ) {
			$entry = $split['lines'][ (string) $item_id ]['shares'] ?? null;
			if ( ! is_array( $entry ) || abs( (float) ( $entry['licence'] ?? -1 ) - $share['licence'] ) > 0.00005
				|| array_map( 'floatval', (array) ( $entry['extras'] ?? array() ) ) != $share['extras'] ) { // phpcs:ignore Universal.Operators.StrictComparisons -- floats from JSON.
				return false;
			}
		}
		return true;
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
	 * Clear the order's agreed amount: every line not yet issued back to its list price, and a note.
	 * Issued lines keep their saved shares (and the split keeps them, signed, for a retry of their
	 * extras).
	 *
	 * @param \WC_Order $order The order.
	 * @param array     $fixed {@see issued_shares()}.
	 * @return void
	 */
	private function clear( \WC_Order $order, array $fixed ): void {
		$cur   = $order->get_currency();
		$freed = 0.0;
		$sold  = false; // A line goes back to the offer price it was sold at, not its list price.
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product || self::issued( $item ) || '' === (string) $item->get_meta( self::AMOUNT_META ) ) {
				continue;
			}
			$list   = (float) $item->get_meta( self::LIST_META );
			$offer  = json_decode( (string) $item->get_meta( \WPLM\Services\OfferService::META_TERMS ), true );
			$back   = is_array( $offer ) && is_numeric( $offer['offer_first'] ?? null ) ? (float) $offer['offer_first'] : $list;
			$sold   = $sold || $back !== $list;
			$freed += $back;
			$ex     = self::ex_tax( $list, $item );
			foreach ( self::ITEM_KEYS as $key ) {
				$item->delete_meta_data( $key );
			}
			$item->set_subtotal( (string) $ex );
			// Sold at an offer at checkout: back to the offer price, which the order was placed at.
			$item->set_total( (string) self::ex_tax( $back, $item ) );
			$item->save();
		}
		if ( array() === $fixed['lines'] ) {
			foreach ( self::ORDER_KEYS as $key ) {
				$order->delete_meta_data( $key );
			}
		} else {
			$decimals = max( 0, (int) wc_get_price_decimals() );
			$order->update_meta_data( self::ORDER_META, wc_format_decimal( $fixed['amount'], $decimals ) );
			$order->update_meta_data( self::ORDER_LIST_META, wc_format_decimal( $fixed['list'], $decimals ) );
			self::store_split(
				$order,
				array(
					'amount' => $fixed['amount'],
					'lines'  => $fixed['lines'],
				)
			);
		}
		$order->calculate_totals( wc_tax_enabled() );
		$order->add_order_note(
			array() === $fixed['lines']
				? ( $sold
					/* translators: %s: total at the checkout prices */
					? sprintf( __( 'WPLM: agreed amount removed: back to the prices of checkout (offer price where the line was sold at an offer) %s.', 'wp-license-manager' ), self::money( $freed, $cur ) )
					/* translators: %s: list total */
					: sprintf( __( 'WPLM: agreed amount removed: back to list price %s.', 'wp-license-manager' ), self::money( $freed, $cur ) ) )
				/* translators: 1: list total of the lines cleared, 2: the issued licences' shares */
				: sprintf( __( 'WPLM: agreed amount removed from the licences not yet issued (back to list price %1$s); those already issued keep their shares (%2$s).', 'wp-license-manager' ), self::money( $freed, $cur ), self::money( $fixed['amount'], $cur ) )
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
