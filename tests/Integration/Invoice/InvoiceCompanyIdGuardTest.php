<?php
/**
 * 公司發票統編空白 / 格式錯誤時，開立前就要擋下（issue #143 / #150）
 *
 * 四家服務商都不可送出請求：mock 模式下只要有「送出」就會回成功 fixture 並寫入 issued_data，
 * 因此以「回 VALIDATION + 未寫入 issued_data」證明沒有送出。
 */

declare( strict_types=1 );

namespace Tests\Integration\Invoice;

use J7\PowerCheckout\Domains\Invoice\Amego\Services\AmegoProvider;
use J7\PowerCheckout\Domains\Invoice\Ecpay\Services\EcpayInvoiceProvider;
use J7\PowerCheckout\Domains\Invoice\Ezpay\Services\EzpayInvoiceProvider;
use J7\PowerCheckout\Domains\Invoice\Paynow\Services\PaynowInvoiceProvider;
use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Shared\Errors\ErrorCode;
use Tests\Integration\TestCase;

/**
 * 開立前統編檢查測試類別
 *
 * @group integration
 * @group invoice
 */
final class InvoiceCompanyIdGuardTest extends TestCase {

	/** @var array<string, class-string> 服務商 id => class */
	private const PROVIDERS = [
		AmegoProvider::ID         => AmegoProvider::class,
		EcpayInvoiceProvider::ID  => EcpayInvoiceProvider::class,
		EzpayInvoiceProvider::ID  => EzpayInvoiceProvider::class,
		PaynowInvoiceProvider::ID => PaynowInvoiceProvider::class,
	];

	/** @return array<string, array{0: string}> 每家服務商 */
	public function provider_ids(): array {
		return \array_map( static fn( string $id ): array => [ $id ], \array_combine( \array_keys( self::PROVIDERS ), \array_keys( self::PROVIDERS ) ) );
	}

	/** @return array<string, array{0: string, 1: string}> 服務商 × 不合法統編 */
	public function invalid_company_ids(): array {
		$cases = [];
		foreach ( \array_keys( self::PROVIDERS ) as $id ) {
			foreach ( [ '空白' => '', '只有空格' => '  ', '7碼' => '1234567', '含英文' => '1234567A' ] as $label => $company_id ) {
				$cases[ "{$id} {$label}" ] = [ $id, $company_id ];
			}
		}
		return $cases;
	}

	/**
	 * 建立可開立的訂單
	 *
	 * @param array<string, mixed>|string|null $issue_params 發票資料；字串 = 傳統結帳存的 JSON；null = 沒設定
	 */
	private function create_order( array|string|null $issue_params ): \WC_Order {
		$product = new \WC_Product_Simple();
		$product->set_name( '測試商品' );
		$product->set_regular_price( '105' );
		$product->save();

		$order = $this->create_wc_order( [ 'status' => 'pending' ] );
		$order->add_product( $product, 1 );
		$order->set_billing_first_name( '小明' );
		$order->set_billing_last_name( '王' );
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_billing_phone( '0912345678' );
		$order->calculate_totals();
		$order->set_total( '105' );
		if ( null !== $issue_params ) {
			$order->update_meta_data( MetaKeys::get_issue_params_key(), $issue_params );
		}
		$order->save();
		return $order;
	}

	/** 開立 */
	private function issue( string $provider_id, \WC_Order $order ): array|\WP_Error {
		$this->enable_provider( $provider_id, [ 'mode' => 'test' ] );
		return ( self::PROVIDERS[ $provider_id ] )::instance()->issue( $order );
	}

	/**
	 * @test
	 * @group error
	 * @dataProvider invalid_company_ids
	 */
	public function test_公司發票統編不合法時不送出( string $provider_id, string $company_id ): void {
		$order  = $this->create_order(
			(string) \wp_json_encode(
				[
					'provider'    => $provider_id,
					'invoiceType' => 'company',
					'companyName' => '測試公司',
					'companyId'   => $company_id,
				]
			)
		);
		$result = $this->issue( $provider_id, $order );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( ErrorCode::VALIDATION->value, $result->get_error_code() );
		$this->assertStringContainsString( '統一編號', $result->get_error_message() );
		$this->assertEmpty( ( new MetaKeys( \wc_get_order( $order->get_id() ) ) )->get_issued_data(), '不可送出開立請求' );
	}

	/**
	 * 區塊結帳存的是補齊所有欄位的陣列（individual = ''），不可因空字串轉 enum 而中斷
	 *
	 * @test
	 * @group happy
	 * @dataProvider provider_ids
	 */
	public function test_公司發票統編正確時可開立_區塊結帳格式( string $provider_id ): void {
		$order  = $this->create_order(
			[
				'provider'    => $provider_id,
				'invoiceType' => 'company',
				'individual'  => '',
				'carrier'     => '',
				'moica'       => '',
				'companyName' => '測試公司',
				'companyId'   => '04595257',
				'donateCode'  => '',
			]
		);
		$result = $this->issue( $provider_id, $order );

		$this->assertIsArray( $result, \is_wp_error( $result ) ? $result->get_error_message() . \wp_json_encode( $result->get_error_data() ) : '' );
	}

	/**
	 * @test
	 * @group happy
	 * @dataProvider provider_ids
	 */
	public function test_沒設定發票時維持預設開立方式( string $provider_id ): void {
		$result = $this->issue( $provider_id, $this->create_order( null ) );
		$this->assertIsArray( $result, \is_wp_error( $result ) ? $result->get_error_message() : '' );
	}

	/**
	 * @test
	 * @group edge
	 * @dataProvider provider_ids
	 */
	public function test_個人雲端發票不需要統編( string $provider_id ): void {
		$result = $this->issue(
			$provider_id,
			$this->create_order(
				[
					'provider'    => $provider_id,
					'invoiceType' => 'individual',
					'individual'  => 'cloud',
				]
			)
		);
		$this->assertIsArray( $result, \is_wp_error( $result ) ? $result->get_error_message() : '' );
	}

	/**
	 * 只有服務商、沒有類型：視為沒設定，四家都走預設
	 *
	 * @test
	 * @group edge
	 * @dataProvider provider_ids
	 */
	public function test_只有服務商沒有類型時走預設( string $provider_id ): void {
		$result = $this->issue( $provider_id, $this->create_order( [ 'provider' => $provider_id ] ) );
		$this->assertIsArray( $result, \is_wp_error( $result ) ? $result->get_error_message() : '' );
	}
}
