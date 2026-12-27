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
}
