<?php
/**
 * License Manager → Offers: list, add, edit, end and delete dated offers.
 *
 * @package WPLM\Admin\Screens
 */

namespace WPLM\Admin\Screens;

defined( 'ABSPATH' ) || exit;

use WPLM\Admin\Flash;
use WPLM\Models\Offer;
use WPLM\Services\OfferService;
use WPLM\Services\PlanService;

/**
 * Every offer with its window (in the site's time zone), discount, licence types, state and the orders
 * bought at it. Add / Edit; End now (it keeps every order bought at it); Delete only for an offer nobody
 * bought at. Only WPLM's manage capability (`manage_options`) sees or changes offers: they set what
 * renewals bill.
 */
class OfferScreen {

	public const SAVE   = 'wplm_save_offer';
	public const ACTION = 'wplm_offer_action';

	/** Transient prefix: the form as posted, refilled after a refused save. */
	private const DRAFT = 'wplm_offer_draft_';

	/** @var OfferService */
	private OfferService $offers;

	/** @var PlanService */
	private PlanService $plans;

	/**
	 * @param OfferService $offers Offers.
	 * @param PlanService  $plans  Plans (what an offer can cover).
	 */
	public function __construct( OfferService $offers, PlanService $plans ) {
		$this->offers = $offers;
		$this->plans  = $plans;
	}

	/** Register the admin-post handlers. */
	public function register(): void {
		add_action( 'admin_post_' . self::SAVE, array( $this, 'handle_save' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_action' ) );
	}

	/** The page. */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'wp-license-manager' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- navigation only.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		$id     = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		echo '<div class="wrap wplm-offers">';
		Flash::render( Flash::take( get_current_user_id() ) );
		if ( 'add' === $action || ( 'edit' === $action && $id > 0 ) ) {
			$this->render_form( 'edit' === $action ? $this->offers->repository()->find( $id ) : null );
		} else {
			$this->render_list();
		}
		echo '</div>';
	}

	/** The list. */
	private function render_list(): void {
		printf(
			'<h1 class="wp-heading-inline">%1$s</h1> <a href="%2$s" class="page-title-action">%3$s</a><hr class="wp-header-end">',
			esc_html__( 'Offers', 'wp-license-manager' ),
			esc_url( admin_url( 'admin.php?page=wplm-offers&action=add' ) ),
			esc_html__( 'Add offer', 'wp-license-manager' )
		);
		printf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: time zone name */
					__( 'During its dates an offer lowers the price of the licence types it covers, with no coupon code. Whoever buys during it keeps the offer price on every renewal; a lifetime licence gets it once. Times are in the site\'s time zone (%s).', 'wp-license-manager' ),
					wp_timezone_string()
				)
			)
		);
		$all = $this->offers->repository()->all();
		echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';
		foreach ( array( __( 'Offer', 'wp-license-manager' ), __( 'Dates', 'wp-license-manager' ), __( 'Discount', 'wp-license-manager' ), __( 'Covers', 'wp-license-manager' ), __( 'State', 'wp-license-manager' ), __( 'Orders', 'wp-license-manager' ) ) as $col ) {
			echo '<th scope="col">' . esc_html( $col ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( array() === $all ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No offers yet.', 'wp-license-manager' ) . '</td></tr>';
		}
		$now = OfferService::now();
		foreach ( $all as $offer ) {
			$used    = $this->offers->used( $offer );
			$actions = array(
				sprintf( '<a href="%1$s">%2$s</a>', esc_url( admin_url( 'admin.php?page=wplm-offers&action=edit&id=' . $offer->id ) ), esc_html__( 'Edit', 'wp-license-manager' ) ),
			);
			if ( $offer->active && $offer->ends_ts() > $now ) {
				$actions[] = $this->action_link( $offer, 'end', __( 'End now', 'wp-license-manager' ), __( 'End this offer now? Orders already placed keep it.', 'wp-license-manager' ) );
			}
			if ( ! $used ) {
				$actions[] = $this->action_link( $offer, 'delete', __( 'Delete', 'wp-license-manager' ), __( 'Delete this offer?', 'wp-license-manager' ), 'submitdelete' );
			}
			printf(
				'<tr><td><strong><a href="%1$s">%2$s</a></strong><div class="row-actions">%3$s</div></td><td>%4$s<br>%5$s</td><td>%6$s%7$s</td><td>%8$s</td><td>%9$s</td><td>%10$d</td></tr>',
				esc_url( admin_url( 'admin.php?page=wplm-offers&action=edit&id=' . $offer->id ) ),
				esc_html( $offer->name ),
				implode( ' | ', $actions ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
				/* translators: %s: start */
				esc_html( sprintf( __( 'From %s', 'wp-license-manager' ), OfferService::local( $offer->starts_at ) ) ),
				/* translators: %s: end */
				esc_html( sprintf( __( 'until %s', 'wp-license-manager' ), OfferService::local( $offer->ends_at ) ) ),
				/* translators: %s: discount */
				esc_html( sprintf( __( '%s off', 'wp-license-manager' ), $offer->discount_label() ) ),
				$offer->include_extras ? '<br><small>' . esc_html__( 'add-ons included', 'wp-license-manager' ) . '</small>' : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal markup around escaped text.
				esc_html( $this->covers_text( $offer ) ),
				esc_html( self::state( $offer, $now ) ),
				(int) max( $offer->uses, $this->offers->repository()->lines_using( $offer->id ) )
			);
		}
		echo '</tbody></table>';
	}

	/**
	 * A row action (a small form posted to admin-post, with a nonce).
	 *
	 * @param Offer  $offer   The offer.
	 * @param string $do      end|delete.
	 * @param string $label   Link text.
	 * @param string $confirm Confirmation.
	 * @param string $class   Extra class.
	 * @return string
	 */
	private function action_link( Offer $offer, string $do, string $label, string $confirm, string $class = '' ): string {
		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'do'     => $do,
					'id'     => $offer->id,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION . '_' . $offer->id
		);
		return sprintf( '<a class="%1$s" href="%2$s" onclick="return confirm(%3$s);">%4$s</a>', esc_attr( $class ), esc_url( $url ), esc_attr( (string) wp_json_encode( $confirm ) ), esc_html( $label ) );
	}

	/**
	 * Scheduled, Live, Ended or Off.
	 *
	 * @param Offer $offer The offer.
	 * @param int   $now   Unix time.
	 * @return string
	 */
	public static function state( Offer $offer, int $now ): string {
		if ( ! $offer->active ) {
			return __( 'Off', 'wp-license-manager' );
		}
		if ( $now < $offer->starts_ts() ) {
			return __( 'Scheduled', 'wp-license-manager' );
		}
		return $now < $offer->ends_ts() ? __( 'Live', 'wp-license-manager' ) : __( 'Ended', 'wp-license-manager' );
	}

	/**
	 * What an offer covers, in words.
	 *
	 * @param Offer $offer The offer.
	 * @return string
	 */
	private function covers_text( Offer $offer ): string {
		if ( $offer->all_plans ) {
			return __( 'Every plan', 'wp-license-manager' );
		}
		$names = array();
		foreach ( $offer->plan_ids as $plan_id ) {
			$plan    = $this->plans->get( $plan_id );
			$names[] = null !== $plan ? $plan->name : '#' . $plan_id;
		}
		foreach ( $offer->package_ids as $package_id ) {
			$pkg     = \WPLM\Plugin::get_instance()->container()->make( \WPLM\Repositories\PackageRepository::class )->find_by_id( $package_id );
			$plan    = null !== $pkg ? $this->plans->get( (int) $pkg->plan_id ) : null;
			$names[] = null !== $pkg ? ( null !== $plan ? $plan->name . ' — ' : '' ) . $pkg->name : '#' . $package_id;
		}
		return implode( ', ', $names );
	}

	/**
	 * The add / edit form. A used offer shows its start, discount and licence types read-only.
	 *
	 * @param Offer|null $offer The offer, or null for a new one.
	 * @return void
	 */
	private function render_form( ?Offer $offer ): void {
		$used  = null !== $offer && $this->offers->used( $offer );
		$o     = $offer ?? new Offer();
		$draft = self::take_draft( get_current_user_id() ); // The form as posted, after a refusal.
		$v     = static fn( string $key, $default ) => is_array( $draft ) && array_key_exists( $key, $draft ) ? $draft[ $key ] : $default;
		$lock  = $used ? ' disabled' : '';

		printf( '<h1>%s</h1>', esc_html( null === $offer ? __( 'Add offer', 'wp-license-manager' ) : __( 'Edit offer', 'wp-license-manager' ) ) );
		if ( $used ) {
			printf( '<div class="notice notice-info inline"><p>%s</p></div>', esc_html__( 'Customers have bought at this offer, so its start, discount and licence types are locked. You can rename it, switch it off, or move its end (set the end to now to end it early).', 'wp-license-manager' ) );
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::SAVE );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SAVE ) . '"><input type="hidden" name="id" value="' . (int) $o->id . '">';
		echo '<table class="form-table" role="presentation"><tbody>';

		printf(
			'<tr><th scope="row"><label for="wplm-offer-name">%1$s</label></th><td><input type="text" class="regular-text" id="wplm-offer-name" name="name" value="%2$s" required maxlength="191"><p class="description">%3$s</p></td></tr>',
			esc_html__( 'Name', 'wp-license-manager' ),
			esc_attr( (string) $v( 'name', $o->name ) ),
			esc_html__( 'Customers see it on the banner, in the cart, on invoices and in emails ("Ramazan Offer discount").', 'wp-license-manager' )
		);
		$tz = wp_timezone_string();
		printf(
			'<tr><th scope="row"><label for="wplm-offer-start">%1$s</label></th><td><input type="datetime-local" id="wplm-offer-start" name="starts_at" value="%2$s" required%5$s> <span class="description">%3$s</span>%4$s</td></tr>',
			esc_html__( 'Starts', 'wp-license-manager' ),
			esc_attr( (string) $v( 'starts_at', '' !== $o->starts_at ? OfferService::local_input( $o->starts_at ) : '' ) ),
			esc_html( $tz ),
			$used ? '<input type="hidden" name="starts_at" value="' . esc_attr( OfferService::local_input( $o->starts_at ) ) . '">' : '',
			$lock // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal.
		);
		printf(
			'<tr><th scope="row"><label for="wplm-offer-end">%1$s</label></th><td><input type="datetime-local" id="wplm-offer-end" name="ends_at" value="%2$s" required> <span class="description">%3$s</span><p class="description">%4$s</p></td></tr>',
			esc_html__( 'Ends', 'wp-license-manager' ),
			esc_attr( (string) $v( 'ends_at', '' !== $o->ends_at ? OfferService::local_input( $o->ends_at ) : '' ) ),
			esc_html( $tz ),
			esc_html__( 'At this minute the offer is over: carts go back to list price, and a checkout started at the offer price is stopped so the customer sees the new price first. Orders already placed keep the offer.', 'wp-license-manager' )
		);

		$type = (string) $v( 'discount_type', $o->discount_type );
		echo '<tr><th scope="row">' . esc_html__( 'Discount', 'wp-license-manager' ) . '</th><td><fieldset' . $lock . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal.
		printf(
			'<label><input type="radio" name="discount_type" value="percent"%1$s> %2$s</label><br><label><input type="radio" name="discount_type" value="fixed"%3$s> %4$s</label><br><input type="text" inputmode="decimal" name="amount" value="%5$s" class="small-text" required aria-label="%6$s"><p class="description">%7$s</p>',
			checked( Offer::TYPE_PERCENT, $type, false ),
			esc_html__( 'Percentage off (below 100)', 'wp-license-manager' ),
			checked( Offer::TYPE_FIXED, $type, false ),
			esc_html__( 'Fixed amount off each licence\'s price per billing period', 'wp-license-manager' ),
			esc_attr( (string) $v( 'amount', $o->amount > 0 ? rtrim( rtrim( number_format( $o->amount, 4, '.', '' ), '0' ), '.' ) : '' ) ),
			esc_attr__( 'Amount', 'wp-license-manager' ),
			esc_html__( 'The sign-up fee is charged in full. An offer that would make a licence free does not apply to it.', 'wp-license-manager' )
		);
		printf(
			'<p><label><input type="checkbox" name="include_extras" value="1"%1$s> %2$s</label></p>',
			checked( (bool) $v( 'include_extras', null === $offer ? true : $o->include_extras ), true, false ),
			esc_html__( 'Also take it off the add-ons bought with the licence', 'wp-license-manager' )
		);
		echo '</fieldset>';
		if ( $used ) {
			// A disabled field posts nothing: send the locked values, so the save can tell nothing changed.
			printf( '<input type="hidden" name="discount_type" value="%1$s"><input type="hidden" name="amount" value="%2$s">', esc_attr( $o->discount_type ), esc_attr( (string) $o->amount ) );
			if ( $o->include_extras ) {
				echo '<input type="hidden" name="include_extras" value="1">';
			}
		}
		echo '</td></tr>';

		$all      = (bool) $v( 'all_plans', $o->all_plans );
		$plan_ids = array_map( 'intval', (array) $v( 'plan_ids', $o->plan_ids ) );
		$pkg_ids  = array_map( 'intval', (array) $v( 'package_ids', $o->package_ids ) );
		echo '<tr><th scope="row">' . esc_html__( 'Covers', 'wp-license-manager' ) . '</th><td><fieldset' . $lock . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal.
		printf( '<p><label><input type="checkbox" name="all_plans" value="1"%1$s> <strong>%2$s</strong></label></p>', checked( $all, true, false ), esc_html__( 'Every plan', 'wp-license-manager' ) );
		echo '<p class="description">' . esc_html__( 'Or choose plans (all their licence types) or single licence types. Add-on plans (add-ons for a licence the customer already has) and plans built at purchase are sold at their own prices.', 'wp-license-manager' ) . '</p>';
		foreach ( $this->plans->get_all() as $plan ) {
			if ( $plan->is_addon() || $plan->is_dynamic() ) {
				continue;
			}
			printf(
				'<p style="margin:8px 0 2px"><label><input type="checkbox" name="plan_ids[]" value="%1$d"%2$s> <strong>%3$s</strong></label></p>',
				(int) $plan->id,
				checked( in_array( (int) $plan->id, $plan_ids, true ), true, false ),
				esc_html( $plan->name )
			);
			foreach ( $plan->packages as $pkg ) {
				printf(
					'<label style="margin-left:24px;display:inline-block"><input type="checkbox" name="package_ids[]" value="%1$d"%2$s> %3$s</label> ',
					(int) $pkg->id,
					checked( in_array( (int) $pkg->id, $pkg_ids, true ), true, false ),
					esc_html( $pkg->name )
				);
			}
		}
		echo '</fieldset>';
		if ( $used ) {
			if ( $o->all_plans ) {
				echo '<input type="hidden" name="all_plans" value="1">';
			}
			foreach ( $o->plan_ids as $plan_id ) {
				echo '<input type="hidden" name="plan_ids[]" value="' . (int) $plan_id . '">';
			}
			foreach ( $o->package_ids as $pkg_id ) {
				echo '<input type="hidden" name="package_ids[]" value="' . (int) $pkg_id . '">';
			}
		}
		echo '</td></tr>';
		printf(
			'<tr><th scope="row">%1$s</th><td><label><input type="checkbox" name="active" value="1"%2$s> %3$s</label></td></tr>',
			esc_html__( 'Switched on', 'wp-license-manager' ),
			checked( (bool) $v( 'active', null === $offer ? true : $o->active ), true, false ),
			esc_html__( 'Applies during its dates (untick to pause it)', 'wp-license-manager' )
		);
		echo '</tbody></table>';
		submit_button( null === $offer ? __( 'Add offer', 'wp-license-manager' ) : __( 'Save offer', 'wp-license-manager' ) );
		echo '</form>';
		printf( '<p><a href="%1$s">&larr; %2$s</a></p>', esc_url( admin_url( 'admin.php?page=wplm-offers' ) ), esc_html__( 'All offers', 'wp-license-manager' ) );
	}

	/**
	 * Take (and forget) the form an admin posted before a refused save.
	 *
	 * @param int $user_id Admin.
	 * @return array|null
	 */
	private static function take_draft( int $user_id ): ?array {
		$draft = get_transient( self::DRAFT . $user_id );
		delete_transient( self::DRAFT . $user_id );
		return is_array( $draft ) ? $draft : null;
	}

	/** `admin_post_wplm_save_offer`. */
	public function handle_save(): void {
		check_admin_referer( self::SAVE );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'wp-license-manager' ) );
		}
		$post   = (array) wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- OfferService sanitises each field.
		$result = $this->offers->save( $post );
		$user   = get_current_user_id();
		if ( is_wp_error( $result ) ) {
			Flash::set(
				$user,
				array(
					'ok'      => false,
					'message' => $result->get_error_message(),
				)
			);
			set_transient( self::DRAFT . $user, $post, 300 );
			$id = absint( $post['id'] ?? 0 );
			wp_safe_redirect( admin_url( $id > 0 ? 'admin.php?page=wplm-offers&action=edit&id=' . $id : 'admin.php?page=wplm-offers&action=add' ) );
			exit;
		}
		Flash::set(
			$user,
			array(
				'ok'      => true,
				/* translators: %s: offer name */
				'message' => sprintf( __( 'Offer "%s" saved.', 'wp-license-manager' ), $result->name ),
			)
		);
		wp_safe_redirect( admin_url( 'admin.php?page=wplm-offers' ) );
		exit;
	}

	/** `admin_post_wplm_offer_action`: end now, or delete. */
	public function handle_action(): void {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( self::ACTION . '_' . $id );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'wp-license-manager' ) );
		}
		$do     = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		$result = 'delete' === $do ? $this->offers->delete( $id ) : ( 'end' === $do ? $this->offers->end_now( $id ) : new \WP_Error( 'wplm_offer_action', __( 'Unknown action.', 'wp-license-manager' ) ) );
		Flash::set(
			get_current_user_id(),
			is_wp_error( $result )
				? array(
					'ok'      => false,
					'message' => $result->get_error_message(),
				)
				: array(
					'ok'      => true,
					'message' => 'delete' === $do ? __( 'Offer deleted.', 'wp-license-manager' ) : __( 'Offer ended. Orders already placed keep it.', 'wp-license-manager' ),
				)
		);
		wp_safe_redirect( admin_url( 'admin.php?page=wplm-offers' ) );
		exit;
	}
}
