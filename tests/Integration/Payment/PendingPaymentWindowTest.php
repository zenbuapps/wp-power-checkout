<?php

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use Tests\Integration\TestCase;

/**
 * 入帳互斥
 *
 * @group integration
 * @group payment
 */
final class PendingPaymentWindowTest extends TestCase {

	protected function configure_dependencies(): void {
	}

	/** @return array{\WC_Order, \WC_Order} 同一張訂單先後載入的兩份：第一份已入帳，第二份還是舊內容 */
	private function create_stale_order(): array {
		$order = $this->create_wc_order(
			[
				'status' => 'pending',
				'total'  => 1000,
			]
		);
		$stale = \wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $stale );
		$order->payment_complete( 'T1' );
		$this->assertTrue( $stale->needs_payment(), '前提：手上是入帳前載入的內容' );
		return [ $order, $stale ];
	}

	/** @group security */
	public function test_入帳前重讀訂單_不會用舊內容重複入帳(): void {
		[ , $stale ] = $this->create_stale_order();
		$needs       = null;
		PendingPaymentWindow::settle(
			$stale,
			static function () use ( $stale, &$needs ): void {
				$needs = $stale->needs_payment();
			}
		);
		$this->assertFalse( $needs );
	}

	/** @group edge */
	public function test_等不到鎖_仍以最新內容處理一次(): void {
		[ , $stale ] = $this->create_stale_order();
		$no_lock     = static fn( string $sql ): string => \str_starts_with( $sql, 'SELECT GET_LOCK' ) ? 'SELECT 0' : $sql;
		\add_filter( 'query', $no_lock );
		$needs       = [];
		try {
			PendingPaymentWindow::settle(
				$stale,
				static function () use ( $stale, &$needs ): void {
					$needs[] = $stale->needs_payment();
				}
			);
		} finally {
			\remove_filter( 'query', $no_lock );
		}
		$this->assertSame( [ false ], $needs );
	}

	/** @group error */
	public function test_入帳本身失敗_不重做並照樣往外丟(): void {
		[ $order ] = $this->create_stale_order();
		$count     = 0;
		try {
			PendingPaymentWindow::settle(
				$order,
				static function () use ( &$count ): void {
					++$count;
					throw new \RuntimeException( '入帳失敗' );
				}
			);
			$this->fail( '應丟出例外' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( '入帳失敗', $e->getMessage() );
		}
		$this->assertSame( 1, $count );
	}

	private function create_order( string $status = 'pending' ): \WC_Order {
		return $this->create_wc_order(
			[
				'status' => $status,
				'total'  => 1000,
			]
		);
	}

	/** @group happy */
	public function test_等待時間可由指定時間起算(): void {
		$order = $this->create_order();
		$this->assertTrue( PendingPaymentWindow::open( $order, 'g', 'A', \time() - PendingPaymentWindow::WAIT + 60 ) );
		$this->assertTrue( PendingPaymentWindow::is_waiting( $order ) );
		$this->assertTrue( PendingPaymentWindow::open( $order, 'h', 'B', \time() - PendingPaymentWindow::WAIT - 1 ) );
		$this->assertFalse( PendingPaymentWindow::is_waiting( $order, 'h' ) );
		$this->assertSame( [ 'B' ], PendingPaymentWindow::get_unresolved( $order, 'h' ), '到期後仍要繼續查詢' );
	}

	/** @group security */
	public function test_金額不符轉保留_不再等待也不再查詢(): void {
		$order = $this->create_order();
		PendingPaymentWindow::open( $order, 'g', 'A' );
		PendingPaymentWindow::hold( $order, 'g', '某家', 'A', '900', 1000, 'T1' );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertSame( 'T1', $order->get_transaction_id() );
		$this->assertTrue( PendingPaymentWindow::is_held( $order, 'A' ) );
		$this->assertFalse( PendingPaymentWindow::is_waiting( $order ) );
		$this->assertSame( [], PendingPaymentWindow::get_unresolved( $order, 'g' ) );
		$this->assertFalse( PendingPaymentWindow::is_held_by_other( $order, 'A' ) );
		$this->assertTrue( PendingPaymentWindow::is_held_by_other( $order, 'B' ) );
	}

	/**
	 * @group edge
	 * @dataProvider provide_untouched_status
	 */
	public function test_不是等待付款的訂單_只留備註不改狀態( string $status ): void {
		$order = $this->create_order( $status );
		PendingPaymentWindow::hold( $order, 'g', '某家', 'A', '900', 1000 );
		$this->assertSame( $status, $order->get_status() );
		$this->assertSame( '', $order->get_transaction_id() );
		$this->assertCount( 1, \array_filter( \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), static fn( $note ): bool => \str_contains( $note->content, '金額不符' ) ) );
	}

	/** @return array<string, array{string}> */
	public static function provide_untouched_status(): array {
		return [
			'已取消' => [ 'cancelled' ],
			'處理中' => [ 'processing' ],
		];
	}

	/** @group error */
	public function test_轉保留途中被中斷_再收到同一筆會接著處理(): void {
		$order = $this->create_order();
		$break = static function (): void {
			throw new \Error( 'boom' );
		};
		\add_action( 'woocommerce_order_status_on-hold', $break );
		try {
			PendingPaymentWindow::hold( $order, 'g', '某家', 'A', '900', 1000, 'T1' );
			$this->fail( '應丟出例外' );
		} catch ( \Error $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		} finally {
			\remove_action( 'woocommerce_order_status_on-hold', $break );
		}
		$this->assertFalse( PendingPaymentWindow::is_held( $order, 'A' ) );

		PendingPaymentWindow::hold( $order, 'g', '某家', 'A', '900', 1000, 'T1' );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertTrue( PendingPaymentWindow::is_held( $order, 'A' ) );
	}

	/** @group edge */
	public function test_一般保留訂單沒有收過款_不算另一筆收款(): void {
		$this->assertFalse( PendingPaymentWindow::is_held_by_other( $this->create_order( 'on-hold' ), 'A' ) );
	}
}
