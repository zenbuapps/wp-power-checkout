<?php
/**
 * 作廢後重新開立，再作廢時必須真的送出（issue #142）
 *
 * 原本只要訂單有舊的作廢資料就直接回傳，第二次作廢會回成功、但發票仍有效。
 */

declare( strict_types=1 );

namespace Tests\Integration\Invoice;

use J7\PowerCheckout\Domains\Invoice\Amego\Services\AmegoProvider;
use J7\PowerCheckout\Domains\Invoice\Ecpay\Services\EcpayInvoiceProvider;
use J7\PowerCheckout\Domains\Invoice\Ezpay\Services\EzpayInvoiceProvider;
use J7\PowerCheckout\Domains\Invoice\Paynow\Services\PaynowInvoiceProvider;
use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\MetaKeys;
use Tests\Integration\TestCase;

/**
 * 開立 → 作廢 → 再開立 → 再作廢
 *
 * @group integration
 * @group invoice
 */
final class InvoiceReissueCancelTest extends TestCase {

	/** @return array<string, array{0: string, 1: class-string}> 服務商 */
	public function providers(): array {
		return [
			'amego'  => [ AmegoProvider::ID, AmegoProvider::class ],
			'ecpay'  => [ EcpayInvoiceProvider::ID, EcpayInvoiceProvider::class ],
			'ezpay'  => [ EzpayInvoiceProvider::ID, EzpayInvoiceProvider::class ],
			'paynow' => [ PaynowInvoiceProvider::ID, PaynowInvoiceProvider::class ],
		];
	}

	/**
	 * @test
	 * @group edge
	 * @dataProvider providers
	 * @param class-string $class_name 服務商類別
	 */
	public function test_重新開立後可再次作廢( string $id, string $class_name ): void {
		$this->enable_provider( $id, [ 'mode' => 'test' ] );
		$product = new \WC_Product_Simple();
		$product->set_name( '測試商品' );
		$product->set_regular_price( '105' );
		$product->save();
		$order = $this->create_wc_order( [ 'status' => 'processing' ] );
		$order->add_product( $product, 1 );
		$order->set_billing_first_name( '小明' );
		$order->set_billing_email( 'buyer@example.com' );
		$order->calculate_totals();
		$order->set_total( '105' );
		$order->save();

		$provider = $class_name::instance();
		foreach ( [ 1, 2 ] as $round ) {
			$fresh = \wc_get_order( $order->get_id() );
			$this->assertIsArray( $provider->issue( $fresh ), "第 {$round} 次開立" );
			$this->assertNotEmpty( ( new MetaKeys( \wc_get_order( $order->get_id() ) ) )->get_issued_data() );

			$fresh = \wc_get_order( $order->get_id() );
			$this->assertIsArray( $provider->cancel( $fresh ), "第 {$round} 次作廢" );
			$this->assertEmpty( ( new MetaKeys( \wc_get_order( $order->get_id() ) ) )->get_issued_data(), "第 {$round} 次作廢後不可仍是已開立" );
		}
	}
}
