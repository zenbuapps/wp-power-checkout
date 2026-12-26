<?php
/**
 * 光貿自然人憑證載具：只接受 TP 開頭 + 14 碼數字，格式不符時擋下，不送出金額為 0 的發票
 *
 * @see https://invoice.amego.tw/info_detail?mid=74
 *
 * @group invoice
 * @group amego
 */

declare( strict_types=1 );

namespace Tests\Integration\Invoice;

use J7\PowerCheckout\Domains\Invoice\Amego\DTOs\AmegoSettingsDTO;
use J7\PowerCheckout\Domains\Invoice\Amego\DTOs\IssueInvoiceParamsDTO;
use J7\PowerCheckout\Domains\Invoice\Amego\Services\AmegoProvider;
use J7\PowerCheckout\Domains\Invoice\Ecpay\DTOs\IssueParams as EcpayIssue;
use J7\PowerCheckout\Domains\Invoice\Ezpay\DTOs\IssueParams as EzpayIssue;
use J7\PowerCheckout\Domains\Invoice\Paynow\DTOs\IssueParams as PaynowIssue;
use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\InvoiceParamsValidator;
use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Shared\Errors\ErrorCode;
use Tests\Integration\TestCase;

/** 光貿自然人憑證格式 */
final class AmegoMoicaFormatTest extends TestCase {

	private const MOICA = [ 'invoiceType' => 'individual', 'individual' => 'moica' ];

	/** 重置設定單例 */
	public function set_up(): void {
		parent::set_up();
		$prop = ( new \ReflectionClass( AmegoSettingsDTO::class ) )->getProperty( 'instance' );
		$prop->setAccessible( true );
		$prop->setValue( null, null );
	}

	/** @param array<string, string> $issue_params 發票資訊 */
	private function make_order( array $issue_params ): \WC_Order {
		$order = \wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_name( '測試商品' );
		$item->set_quantity( 1 );
		$item->set_subtotal( '105' );
		$item->set_total( '105' );
		$order->add_item( $item );
		$order->set_billing_first_name( '小明' );
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_total( '105' );
		$order->save();
		( new MetaKeys( $order ) )->update_issue_params( $issue_params );
		return $order;
	}

	/** @return array<string, array{0: string, 1: bool, 2: bool}> [自然人憑證, 光貿是否接受, 其他服務商是否接受] */
	public function provider_moica(): array {
		return [
			'TP 開頭'   => [ 'TP12345678901234', true, true ],
			'其他英文開頭'  => [ 'AB12345678901234', false, true ],
			'小寫'      => [ 'tp12345678901234', false, false ],
			'少一碼'     => [ 'TP1234567890123', false, false ],
			'多一碼'     => [ 'TP123456789012345', false, false ],
			'數字夾英文'   => [ 'TP1234567890123A', false, false ],
			'空白'      => [ '', false, false ],
		];
	}

	/**
	 * 結帳檢查、開立前檢查、送出內容三處結果要一致
	 *
	 * @test
	 * @group happy
	 * @dataProvider provider_moica
	 */
	public function test_光貿結帳檢查與開立結果一致( string $moica, bool $is_amego_ok ): void {
		$params = self::MOICA + [ 'moica' => $moica ];
		$this->assertSame( $is_amego_ok, self::passes_form( 'amego', $params ), '結帳檢查' );

		$order  = $this->make_order( $params );
		$result = AmegoProvider::instance()->issue( $order );
		if ( $is_amego_ok ) {
			$this->assertIsArray( $result );
			$payload = IssueInvoiceParamsDTO::create( $order )->to_array();
			$this->assertSame( $moica, $payload['CarrierId1'] );
			$this->assertSame( $moica, $payload['CarrierId2'] );
			$this->assertSame( 105.0, (float) $payload['SalesAmount'] );
			return;
		}

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( ErrorCode::VALIDATION->value, $result->get_error_code() );
		$this->assertStringContainsString( '需為 TP 開頭加 14 碼數字', $result->get_error_message() );
		$this->assertEmpty( ( new MetaKeys( \wc_get_order( $order->get_id() ) ) )->get_issued_data() );
	}

	/**
	 * @test
	 * @group edge
	 * @dataProvider provider_moica
	 */
	public function test_其他服務商維持財政部格式( string $moica, bool $is_amego_ok, bool $is_other_ok ): void {
		$params = self::MOICA + [ 'moica' => $moica ];
		foreach ( [ 'ecpay', 'ezpay', 'paynow_invoice' ] as $provider ) {
			$this->assertSame( $is_other_ok, self::passes_form( $provider, $params ), $provider );
		}
		if ( $is_other_ok ) {
			$order = $this->make_order( $params );
			$this->assertSame( $moica, EcpayIssue::from_order( $order, '2000132' )->to_array()['CarrierNum'] );
			$this->assertSame( $moica, EzpayIssue::from_order( $order )->to_array()['CarrierNum'] );
			$this->assertSame( $moica, PaynowIssue::from_order( $order )->to_array()['carrier_id1'] );
		}
	}

	/** @return array<string, array{0: array<string, string>}> 不合光貿規定的載具 */
	public function provider_invalid_payload(): array {
		return [
			'自然人憑證' => [ self::MOICA + [ 'moica' => 'AB12345678901234' ] ],
			'手機條碼'  => [ [ 'invoiceType' => 'individual', 'individual' => 'barcode', 'carrier' => 'ABC' ] ],
		];
	}

	/**
	 * 以前驗證失敗只寫進 log，仍會送出 SalesAmount = 0 的發票
	 *
	 * @test
	 * @group error
	 * @dataProvider provider_invalid_payload
	 * @param array<string, string> $issue_params 發票資訊
	 */
	public function test_內容不符時不產生金額為0的送出內容( array $issue_params ): void {
		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( '格式不符' );
		IssueInvoiceParamsDTO::create( $this->make_order( $issue_params ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_換成其他發票類型後殘留的自然人憑證不影響開立(): void {
		foreach ( [ [ 'invoiceType' => 'individual', 'individual' => 'cloud' ], [ 'invoiceType' => 'donate', 'donateCode' => '168001', 'individual' => 'moica' ] ] as $params ) {
			$this->assertIsArray( AmegoProvider::instance()->issue( $this->make_order( $params + [ 'moica' => 'AB12345678901234' ] ) ) );
		}
	}

	/**
	 * 結帳表單檢查是否通過
	 *
	 * @param string                $provider 服務商 id
	 * @param array<string, string> $params   發票資訊
	 */
	private static function passes_form( string $provider, array $params ): bool {
		try {
			InvoiceParamsValidator::validate( [ 'provider' => $provider ] + $params );
			return true;
		} catch ( \InvalidArgumentException ) {
			return false;
		}
	}
}
