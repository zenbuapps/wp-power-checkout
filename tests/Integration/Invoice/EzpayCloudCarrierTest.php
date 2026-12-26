<?php
/**
 * ezPay 雲端發票要帶載具編號；沒有 Email 的訂單先擋下
 *
 * 基準檔 fixtures/ezpay-issue-payloads.json 由修正前的程式（47a637d）產生：
 * `PC_WRITE_EZPAY_FIXTURE=1 vendor/bin/phpunit --filter EzpayCloudCarrierTest`。
 */

declare( strict_types=1 );

namespace Tests\Integration\Invoice;

use J7\PowerCheckout\Domains\Invoice\Ezpay\DTOs\EzpaySettingsDTO;
use J7\PowerCheckout\Domains\Invoice\Ezpay\DTOs\IssueParams;
use J7\PowerCheckout\Domains\Invoice\Ezpay\Services\EzpayInvoiceProvider;
use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\InvoiceApiService;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\InvoiceIssueFailureService;
use J7\PowerCheckout\Shared\Errors\ErrorCode;
use J7\PowerCheckout\Shared\Errors\NormalizedError;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * ezPay 雲端發票載具編號
 *
 * @group integration
 * @group invoice
 * @group ezpay
 */
final class EzpayCloudCarrierTest extends TestCase {

	private const FIXTURE = __DIR__ . '/fixtures/ezpay-issue-payloads.json';

	/** 會開成雲端發票的填法 */
	private const CLOUD_TYPES = [
		'未填'      => [],
		'雲端載具'    => [
			'invoiceType' => 'individual',
			'individual'  => 'cloud',
		],
		'個人未選載具' => [ 'invoiceType' => 'individual' ],
	];

	/** 其他填法：送出內容不能變 */
	private const OTHER_TYPES = [
		'手機條碼'  => [
			'invoiceType' => 'individual',
			'individual'  => 'barcode',
			'carrier'     => '/ABC+123',
		],
		'自然人憑證' => [
			'invoiceType' => 'individual',
			'individual'  => 'moica',
			'moica'       => 'TP12345678901234',
		],
		'紙本'    => [
			'invoiceType' => 'individual',
			'individual'  => 'paper',
		],
		'捐贈'    => [
			'invoiceType' => 'donate',
			'donateCode'  => '168001',
		],
		'公司'    => [
			'invoiceType' => 'company',
			'companyName' => '測試公司',
			'companyId'   => '04595257',
		],
	];

	public function set_up(): void {
		parent::set_up();
		$this->reset_settings_instance();
		$this->enable_provider(
			EzpayInvoiceProvider::ID,
			[
				'mode'        => 'test',
				'merchant_id' => 'MS12345678',
				'hash_key'    => 'abcdefghijklmnopqrstuvwxyzabcdef',
				'hash_iv'     => '1234567891234567',
			]
		);
		ProviderUtils::$container[ EzpayInvoiceProvider::ID ] = EzpayInvoiceProvider::instance();
	}

	public function tear_down(): void {
		$this->reset_settings_instance();
		unset( ProviderUtils::$container[ EzpayInvoiceProvider::ID ] );
		\delete_option( ProviderUtils::get_option_name( EzpayInvoiceProvider::ID ) );
		parent::tear_down();
	}

	private function reset_settings_instance(): void {
		$prop = ( new \ReflectionClass( EzpaySettingsDTO::class ) )->getProperty( 'instance' );
		$prop->setAccessible( true );
		$prop->setValue( null, null );
	}

	/**
	 * 商品＋運費＋折價券的訂單
	 *
	 * @param array<string, string> $issue_params 發票資訊
	 * @param string                $email        帳單 Email
	 */
	private function make_order( array $issue_params, string $email = 'buyer+tw@example.com' ): \WC_Order {
		$order = \wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_name( '測試商品' );
		$item->set_quantity( 3 );
		$item->set_subtotal( '1000' );
		$item->set_total( '900' );
		$order->add_item( $item );
		$item = new \WC_Order_Item_Shipping();
		$item->set_name( '宅配' );
		$item->set_total( '60' );
		$order->add_item( $item );
		$item = new \WC_Order_Item_Coupon();
		$item->set_code( 'sale' );
		$item->set_discount( '100' );
		$order->add_item( $item );
		$order->set_billing_first_name( '買家' );
		$order->set_billing_email( $email );
		$order->set_billing_phone( '0912345678' );
		$order->set_total( '960' );
		$order->save();
		if ( $issue_params ) {
			( new MetaKeys( $order ) )->update_issue_params( $issue_params );
		}
		return $order;
	}

	/** @return array<string, string> 送出的欄位（訂單編號換成固定值） */
	private function payload( \WC_Order $order ): array {
		return [ 'MerchantOrderNo' => '*' ] + IssueParams::from_order( $order )->to_array();
	}

	/** @return array<string, array<string, string>> 修正前送出的內容 */
	private function baseline(): array {
		return \json_decode( (string) \file_get_contents( self::FIXTURE ), true );
	}

	/**
	 * @test
	 * @group smoke
	 */
	public function test_其他發票類型送出的內容與修正前完全相同(): void {
		if ( \getenv( 'PC_WRITE_EZPAY_FIXTURE' ) ) {
			$all = \array_map( fn( array $params ): array => $this->payload( $this->make_order( $params ) ), self::CLOUD_TYPES + self::OTHER_TYPES );
			\file_put_contents( self::FIXTURE, \wp_json_encode( $all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) . "\n" );
		}
		foreach ( self::OTHER_TYPES as $name => $params ) {
			$this->assertSame( $this->baseline()[ $name ], $this->payload( $this->make_order( $params ) ), $name );
		}
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_雲端發票只多了載具編號_帶訂單Email(): void {
		foreach ( self::CLOUD_TYPES as $name => $params ) {
			$actual = $this->payload( $this->make_order( $params ) );
			$this->assertSame( '2', $actual['CarrierType'], $name );
			$this->assertSame( 'buyer+tw@example.com', $actual['CarrierNum'], $name );
			unset( $actual['CarrierNum'] );
			$this->assertSame( $this->baseline()[ $name ], $actual, $name );
		}
	}

	/**
	 * @test
	 * @group error
	 */
	public function test_雲端發票沒有Email時擋下並說明原因(): void {
		foreach ( self::CLOUD_TYPES as $name => $params ) {
			$order  = $this->make_order( $params, '' );
			$result = EzpayInvoiceProvider::instance()->issue( $order );

			$this->assertInstanceOf( \WP_Error::class, $result, $name );
			$this->assertSame( ErrorCode::VALIDATION, NormalizedError::get_code( $result ), $name );
			$this->assertStringContainsString( '補上 Email', $result->get_error_message(), $name );
			$this->assertFalse( (bool) ( new MetaKeys( $order ) )->get_issued_data(), $name );
		}
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_其他發票類型沒有Email仍可開立(): void {
		foreach ( self::OTHER_TYPES as $name => $params ) {
			$this->assertIsArray( EzpayInvoiceProvider::instance()->issue( $this->make_order( $params, '' ) ), $name );
		}
	}

	/**
	 * 更新前因 INV10013 開立失敗的訂單，更新後從後台重新開立
	 *
	 * @test
	 * @group happy
	 */
	public function test_更新前失敗的訂單可從後台重新開立並清除失敗紀錄(): void {
		$order = $this->make_order( [] );
		InvoiceIssueFailureService::record(
			$order,
			NormalizedError::from(
				ErrorCode::VALIDATION,
				'發票參數驗證未通過',
				[
					'provider' => 'ezpay',
					'raw_code' => 'INV10013',
				]
			),
			'ezpay'
		);
		$this->assertSame( '1', \wc_get_order( $order->get_id() )->get_meta( '_pc_invoice_issue_failed' ) );

		$request = new \WP_REST_Request( 'POST' );
		$request->set_url_params( [ 'id' => (string) $order->get_id() ] );
		$request->set_body_params( [ 'provider' => 'ezpay' ] + self::CLOUD_TYPES['雲端載具'] );
		$response = InvoiceApiService::instance()->post_issue_with_id_callback( $request );

		$this->assertSame( 200, $response->get_status() );
		$order = \wc_get_order( $order->get_id() );
		$this->assertNotEmpty( ( new MetaKeys( $order ) )->get_issued_data() );
		$this->assertSame( '', $order->get_meta( '_pc_invoice_issue_failed' ) );
	}
}
