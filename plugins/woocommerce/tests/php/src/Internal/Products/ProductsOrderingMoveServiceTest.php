<?php declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Products;

use Automattic\WooCommerce\Internal\Products\ProductsOrderingMoveService;
use Automattic\WooCommerce\Internal\Products\ProductsOrderingReindexService;
use WC_Unit_Test_Case;

/**
 * Tests for the ProductsOrderingMoveService class.
 */
final class ProductsOrderingMoveServiceTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var ProductsOrderingMoveService
	 */
	private ProductsOrderingMoveService $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut = new ProductsOrderingMoveService();
		$this->sut->init( new ProductsOrderingReindexService() );
	}

	/**
	 * @testdox move() repositions a product within a fully indexed catalog and shifts the affected range.
	 * @dataProvider move_provider
	 *
	 * @param int   $sorting_idx     Index (0-based) of the product being moved.
	 * @param int   $previd_idx      Index of the product immediately before the drop target, or -1 if dropped at the top.
	 * @param int   $nextid_idx      Index of the product immediately after the drop target, or -1 if dropped at the bottom.
	 * @param int[] $expected_orders Expected menu_order values indexed by original product position [P1..P5].
	 */
	public function test_move( int $sorting_idx, int $previd_idx, int $nextid_idx, array $expected_orders ): void {
		global $wpdb;

		$products    = array();
		$product_ids = array();
		for ( $i = 1; $i <= 5; ++$i ) {
			$product = new \WC_Product_Simple();
			$product->set_menu_order( $i );
			$product->save();

			$product_id              = $product->get_id();
			$product_ids[]           = $product_id;
			$products[ $product_id ] = $product;
		}

		$result = $this->sut->move(
			$previd_idx >= 0 ? $product_ids[ $previd_idx ] : 0,
			$product_ids[ $sorting_idx ],
			$nextid_idx >= 0 ? $product_ids[ $nextid_idx ] : 0
		);

		$this->assertEmpty( $result->reindexed, 'No reindex should occur when all products are already sequentially indexed.' );
		foreach ( $product_ids as $index => $product_id ) {
			$actual = (int) $wpdb->get_var( $wpdb->prepare( "SELECT menu_order FROM {$wpdb->posts} WHERE ID = %d", $product_id ) );
			$this->assertSame( $expected_orders[ $index ], $actual, "Product at index {$index} has wrong menu_order." );
			$products[ $product_id ]->delete( true );
		}
	}

	/**
	 * Data provider for test_move.
	 *
	 * Columns: sorting_idx, previd_idx (-1 = none), nextid_idx (-1 = none), expected menu_orders [P1..P5].
	 *
	 * @return array
	 */
	public function move_provider(): array {
		return array(
			'last to first'             => array( 4, -1, 0, array( 2, 3, 4, 5, 1 ) ),
			'first to last'             => array( 0, 4, -1, array( 5, 1, 2, 3, 4 ) ),
			'middle one position left'  => array( 2, 0, 1, array( 1, 3, 2, 4, 5 ) ),
			'middle one position right' => array( 2, 3, 4, array( 1, 2, 4, 3, 5 ) ),
			'middle to first'           => array( 2, -1, 0, array( 2, 3, 1, 4, 5 ) ),
			'middle to last'            => array( 2, 4, -1, array( 1, 2, 5, 3, 4 ) ),
			'drop in place'             => array( 2, 1, 3, array( 1, 2, 3, 4, 5 ) ),
		);
	}

	/**
	 * @testdox move() triggers a full reindex and then applies the move when no products have been indexed yet.
	 */
	public function test_move_with_no_prior_indexing(): void {
		global $wpdb;

		$alpha_id = $this->create_product( 'Alpha', 0 );
		$beta_id  = $this->create_product( 'Beta',  0 );
		$gamma_id = $this->create_product( 'Gamma', 0 );
		$products = array( $alpha_id, $beta_id, $gamma_id );

		$result = $this->sut->move( $alpha_id, $gamma_id, $beta_id );

		$this->assertSame( array( $alpha_id => 1 ), $result->reindexed );
		$this->assertSame( array( $gamma_id => 2, $beta_id => 3 ), $result->moved );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$db_positions = $wpdb->get_results( $wpdb->prepare( "SELECT ID, menu_order FROM {$wpdb->posts} WHERE ID IN (%d, %d, %d) ORDER BY menu_order ASC", $alpha_id, $gamma_id, $beta_id ) );
		$this->assertEquals( array( $alpha_id => 1, $gamma_id => 2, $beta_id => 3 ), array_column( $db_positions, 'menu_order', 'ID' ) );

		array_walk( $products, fn( $id ) => wc_get_product( $id )->delete( true ) );
	}

	/**
	 * @testdox move() triggers a full reindex when the target position is adjacent to an unindexed product.
	 */
	public function test_move_from_indexed_into_unindexed_group(): void {
		global $wpdb;

		// Unindexed products created first so their IDs are lower, giving predictable PK-order tie-breaking.
		$delta_id = $this->create_product( 'Delta', 0 );
		$gamma_id = $this->create_product( 'Gamma', 0 );
		$alpha_id = $this->create_product( 'Alpha', 1 );
		$beta_id  = $this->create_product( 'Beta',  2 );
		$products = array( $delta_id, $gamma_id, $alpha_id, $beta_id );

		// Move Beta to sit between Delta and Gamma (both unindexed).
		// Target new_position resolves to 0 (Gamma's menu_order) → triggers reindex.
		// After reindex (menu_order ASC, title ASC): Delta=1, Gamma=2, Alpha=3, Beta=4.
		// After move: Beta lands between Delta(1) and Gamma(3) → Delta=1, Beta=2, Gamma=3, Alpha=4.
		$result = $this->sut->move( $delta_id, $beta_id, $gamma_id );

		$this->assertNotEmpty( $result->reindexed, 'Reindex should fire when the target position is adjacent to menu_order = 0.' );

		$beta_order  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT menu_order FROM {$wpdb->posts} WHERE ID = %d", $beta_id ) );
		$delta_order = (int) $wpdb->get_var( $wpdb->prepare( "SELECT menu_order FROM {$wpdb->posts} WHERE ID = %d", $delta_id ) );
		$gamma_order = (int) $wpdb->get_var( $wpdb->prepare( "SELECT menu_order FROM {$wpdb->posts} WHERE ID = %d", $gamma_id ) );

		$this->assertGreaterThan( 0, $delta_order, 'All products must receive a positive sequential position.' );
		$this->assertGreaterThan( $delta_order, $beta_order, 'Beta should sort after Delta.' );
		$this->assertLessThan( $gamma_order, $beta_order, 'Beta should sort before Gamma.' );

		array_walk( $products, fn( $id ) => wc_get_product( $id )->delete( true ) );
	}

	/**
	 * @testdox move() does not reindex and leaves unindexed products untouched when the move stays within the indexed group.
	 */
	public function test_move_within_indexed_group_with_unindexed_present(): void {
		global $wpdb;

		$alpha_id   = $this->create_product( 'Alpha',   1 );
		$beta_id    = $this->create_product( 'Beta',    2 );
		$gamma_id   = $this->create_product( 'Gamma',   3 );
		$delta_id   = $this->create_product( 'Delta',   0 );
		$epsilon_id = $this->create_product( 'Epsilon', 0 );
		$products   = array( $alpha_id, $beta_id, $gamma_id, $delta_id, $epsilon_id );

		// Move Gamma before Beta — both anchors are in the indexed group; unindexed products must not be touched.
		$result = $this->sut->move( $alpha_id, $gamma_id, $beta_id );

		$this->assertEmpty( $result->reindexed, 'No reindex should occur when the move stays within the indexed group.' );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT menu_order FROM {$wpdb->posts} WHERE ID = %d", $alpha_id ) ) );
		$this->assertSame( 2, (int) $wpdb->get_var( $wpdb->prepare( "SELECT menu_order FROM {$wpdb->posts} WHERE ID = %d", $gamma_id ) ) );
		$this->assertSame( 3, (int) $wpdb->get_var( $wpdb->prepare( "SELECT menu_order FROM {$wpdb->posts} WHERE ID = %d", $beta_id ) ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT menu_order FROM {$wpdb->posts} WHERE ID = %d", $delta_id ) ), 'Delta must remain unindexed.' );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT menu_order FROM {$wpdb->posts} WHERE ID = %d", $epsilon_id ) ), 'Epsilon must remain unindexed.' );

		array_walk( $products, fn( $id ) => wc_get_product( $id )->delete( true ) );
	}

	/**
	 * @param string $name       Product name (controls reindex sort order via post_title ASC).
	 * @param int    $menu_order Initial menu_order value.
	 * @return int
	 */
	private function create_product( string $name, int $menu_order ): int {
		$product = new \WC_Product_Simple();
		$product->set_name( $name );
		$product->set_menu_order( $menu_order );
		$product->save();
		return $product->get_id();
	}
}
