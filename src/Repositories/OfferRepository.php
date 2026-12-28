<?php
/**
 * Offer repository — all $wpdb access for wplm_offers.
 *
 * @package WPLM\Repositories
 */

namespace WPLM\Repositories;

use WPLM\Models\Offer;

defined( 'ABSPATH' ) || exit;

/**
 * Data-access layer for the wplm_offers table. Between uploading 1.5.0 and its database upgrade the
 * table may not exist yet: every read then returns nothing, so no offer applies.
 */
class OfferRepository {

	/** @var array<int, Offer[]>|null Per-request cache of every offer. */
	private ?array $cache = null;

	/** @return string Fully-qualified table name. */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'wplm_offers';
	}

	/** Whether the table exists (the 1.5.0 database upgrade has run). */
	public function table_exists(): bool {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Every offer, newest start first.
	 *
	 * @return Offer[]
	 */
	public function all(): array {
		if ( null !== $this->cache ) {
			return $this->cache;
		}
		global $wpdb;
		if ( ! $this->table_exists() ) {
			return array();
		}
		$table = $this->table();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows        = $wpdb->get_results( "SELECT id, name, starts_at, ends_at, discount_type, amount, targets, include_extras, active, uses, created_at, updated_at FROM `{$table}` ORDER BY starts_at DESC, id DESC", ARRAY_A );
		$this->cache = is_array( $rows ) ? array_map( array( Offer::class, 'from_row' ), $rows ) : array();
		return $this->cache;
	}

	/**
	 * One offer.
	 *
	 * @param int $id Row id.
	 * @return Offer|null
	 */
	public function find( int $id ): ?Offer {
		foreach ( $this->all() as $offer ) {
			if ( $offer->id === $id ) {
				return $offer;
			}
		}
		return null;
	}

	/**
	 * Insert an offer.
	 *
	 * @param Offer $offer The offer (its id is set).
	 * @return int The new id (0 on failure).
	 */
	public function create( Offer $offer ): int {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok          = $wpdb->insert(
			$this->table(),
			array_merge(
				$this->row( $offer ),
				array(
					'uses'       => 0,
					'created_at' => $now,
					'updated_at' => $now,
				)
			),
			array( '%s', '%s', '%s', '%s', '%f', '%s', '%d', '%d', '%d', '%s', '%s' )
		);
		$this->cache = null;
		$offer->id   = $ok ? (int) $wpdb->insert_id : 0;
		return $offer->id;
	}

	/**
	 * Save an offer's fields (not its use count).
	 *
	 * @param Offer $offer The offer.
	 * @return bool
	 */
	public function update( Offer $offer ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok          = $wpdb->update(
			$this->table(),
			array_merge( $this->row( $offer ), array( 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ) ),
			array( 'id' => $offer->id ),
			array( '%s', '%s', '%s', '%s', '%f', '%s', '%d', '%d', '%s' ),
			array( '%d' )
		);
		$this->cache = null;
		return false !== $ok;
	}

	/**
	 * Delete an offer.
	 *
	 * @param int $id Row id.
	 * @return bool
	 */
	public function delete( int $id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok          = $wpdb->delete( $this->table(), array( 'id' => $id ), array( '%d' ) );
		$this->cache = null;
		return (bool) $ok;
	}

	/**
	 * Count one more order that bought at the offer (atomic).
	 *
	 * @param int $id Row id.
	 * @return void
	 */
	public function count_use( int $id ): void {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET uses = uses + 1 WHERE id = %d", $id ) );
		$this->cache = null;
	}

	/**
	 * Order lines that carry the offer: a second check beside the use count, for orders made any way.
	 * Order items live in `woocommerce_order_itemmeta` under both order storages.
	 *
	 * @param int $id Row id.
	 * @return int
	 */
	public function lines_using( int $id ): int {
		global $wpdb;
		$meta = $wpdb->prefix . 'woocommerce_order_itemmeta';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $meta ) ) );
		if ( $found !== $meta ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$meta}` WHERE meta_key = %s AND meta_value = %s", '_wplm_offer_id', (string) $id ) );
	}

	/** Forget the per-request cache (tests, or after another request wrote). */
	public function flush(): void {
		$this->cache = null;
	}

	/**
	 * The writable columns.
	 *
	 * @param Offer $offer The offer.
	 * @return array
	 */
	private function row( Offer $offer ): array {
		return array(
			'name'           => $offer->name,
			'starts_at'      => $offer->starts_at,
			'ends_at'        => $offer->ends_at,
			'discount_type'  => $offer->discount_type,
			'amount'         => $offer->amount,
			'targets'        => $offer->targets_json(),
			'include_extras' => $offer->include_extras ? 1 : 0,
			'active'         => $offer->active ? 1 : 0,
		);
	}
}
