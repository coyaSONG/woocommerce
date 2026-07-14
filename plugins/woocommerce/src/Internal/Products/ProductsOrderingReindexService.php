<?php declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Products;

final class ProductsOrderingReindexService {
	/**
	 * Designed for an HVM with 500K+ products catalog operating in a clustered environment. To satisfy this setup:
	 * - The batch size is set to 250. Increasing this value may negatively impact catalog browsing performance.
	 * - Cache invalidation targets the posts cache only, since menu_order lives in wp_posts and is not stored in meta or term caches.
	 *
	 * @param int $batch_size Number of products included in each batch for re-indexing.
	 * @return void
	 */
	public function reindex_products( int $batch_size = 250 ): void {
		global $wpdb;

		// Performance note: prefetch product ids; enables deterministic behaviour and faster queries below.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$product_ids      = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' ORDER BY menu_order ASC, post_title ASC" );
		$current_position = 1;

		// Performance: continuously cut a chunk from the IDs array, reducing RAM usage with each iteration.
		while ( ! empty( $product_ids ) ) {
			$batch_ids     = array_splice( $product_ids, 0, $batch_size );

			$case_branches = implode( ' ', array_map( static fn( $id ) => sprintf( 'WHEN %d THEN %d', $id, $current_position++ ), $batch_ids ) );
			$in_values     = implode( ', ', $batch_ids );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET menu_order = CASE ID {$case_branches} END WHERE ID IN ( {$in_values} )" ));

			// Performance note: clear only the posts cache — menu_order lives in wp_posts, not in meta or term caches.
			wp_cache_delete_multiple( $batch_ids, 'posts' );
		}

		wp_cache_set_posts_last_changed();
	}
}
