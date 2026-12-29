<?php
/**
 * 後台訂單「繳費資訊」（綠界 AIO / 藍新 / PAYUNi 共用）整合測試（issue #162）
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Services\AioRedirectGateway;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Services\MpgRedirectGateway;
use J7\PowerCheckout\Domains\Payment\Payuni\Services\PayuniUppGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Abstracts\AbstractPaymentGateway;
use Tests\Integration\TestCase;

/**
 * 後台訂單繳費資訊測試類別
 *
 * @group integration
 * @group payment
 */
final class AdminPaymentInfoTest extends TestCase {

	/** 無外部依賴需設定 */
	protected function configure_dependencies(): void {}

	/**
	 * 中文欄位、不含金流代號與空值列；已存的 meta 不變
	 *
	 * @dataProvider provide_info
	 * @group happy
	 *
	 * @param class-string<AbstractPaymentGateway> $gateway_class gateway
	 * @param string                               $meta_key      取號資訊 meta key
	 * @param array<string, string>                $info          取號資訊
	 * @param array<string, string>                $expected      欄位名稱 => 值
	 */
	public function test_後台顯示中文欄位( string $gateway_class, string $meta_key, array $info, array $expected ): void {
		$order = $this->create_info_order( $gateway_class, $meta_key, $info );

		$html = $this->render( $gateway_class, $order );

		\preg_match_all( '#<div>(.*?)</div>#s', \str_replace( '<div class="array_to_html">', '', $html ), $matches );
		$cells  = \array_map( 'trim', $matches[1] );
		$actual = [];
		foreach ( \array_chunk( $cells, 2 ) as $pair ) {
			$actual[ $pair[0] ] = $pair[1] ?? '';
		}
		$this->assertSame( $expected, $actual );
		$this->assertStringContainsString( '繳費資訊', $html );
		$this->assertStringContainsString( 'class="pc-admin-payment-info"', $html );
		$this->assertDoesNotMatchRegularExpression( '/PaymentType|BankType|BankCode|PayNo|PaySet|CodeNo|vAccount|Barcode|ExpireDate/', $html );
		$this->assertSame( $info, \wc_get_order( $order->get_id() )->get_meta( $meta_key ) );
	}

	/** @return array<string, array{class-string<AbstractPaymentGateway>, string, array<string, string>, array<string, string>}> */
	public static function provide_info(): array {
		return [
			'綠界 ATM'     => [
				AioRedirectGateway::class,
				'_pc_ecpay_payment_info',
				[ 'RtnCode' => '2', 'PaymentType' => 'ATM_TAISHIN', 'BankCode' => '812', 'vAccount' => '9103522175887271', 'PaymentNo' => '', 'Barcode1' => '', 'ExpireDate' => '2099/12/31' ],
				[ '付款方式' => 'ATM 虛擬帳號', '銀行代碼' => '812', '轉帳帳號' => '9103522175887271', '繳費期限' => '2099/12/31' ],
			],
			'綠界條碼'       => [
				AioRedirectGateway::class,
				'_pc_ecpay_payment_info',
				[ 'PaymentType' => 'BARCODE_BARCODE', 'PaymentNo' => '', 'Barcode1' => '991231C09', 'Barcode2' => '3453010376480018', 'Barcode3' => '123145000001000', 'ExpireDate' => '2099/12/31 23:59:59' ],
				[ '付款方式' => '超商條碼', '條碼一' => '991231C09', '條碼二' => '3453010376480018', '條碼三' => '123145000001000', '繳費期限' => '2099/12/31 23:59:59' ],
			],
			'藍新 ATM'     => [
				MpgRedirectGateway::class,
				'_pc_newebpay_payment_info',
				[ 'PaymentType' => 'VACC', 'BankCode' => '017', 'CodeNo' => '9103522850616', 'ExpireDate' => '2099-12-31', 'ExpireTime' => '23:59:59' ],
				[ '付款方式' => 'ATM 虛擬帳號', '銀行代碼' => '017', '轉帳帳號' => '9103522850616', '繳費期限' => '2099-12-31 23:59:59' ],
			],
			'藍新超商代碼（缺期限）' => [
				MpgRedirectGateway::class,
				'_pc_newebpay_payment_info',
				[ 'PaymentType' => 'CVS', 'CodeNo' => 'LLL24112512345' ],
				[ '付款方式' => '超商代碼', '繳費代碼' => 'LLL24112512345' ],
			],
			'PAYUNi ATM' => [
				PayuniUppGateway::class,
				'_pc_payuni_payment_info',
				[ 'PaymentType' => '2', 'BankType' => '822', 'PayNo' => '8220100000551635', 'PaySet' => '1', 'ExpireDate' => '2099-12-31 23:59:59' ],
				[ '付款方式' => 'ATM 轉帳', '銀行代碼' => '822', '轉帳帳號' => '8220100000551635', '繳費期限' => '2099-12-31 23:59:59' ],
			],
		];
	}

	/**
	 * 舊訂單缺帳號 / 代碼：顯示說明，不輸出英文代號
	 *
	 * @group edge
	 */
	public function test_沒有帳號或代碼時顯示說明(): void {
		$order = $this->create_info_order( PayuniUppGateway::class, '_pc_payuni_payment_info', [ 'PaymentType' => '2', 'PaySet' => '1' ] );

		$html = $this->render( PayuniUppGateway::class, $order );

		$this->assertStringContainsString( '請到金流後台查詢', $html );
		$this->assertStringNotContainsString( 'PaySet', $html );
	}

	/**
	 * 尚未取號的訂單不顯示繳費資訊；付款明細維持原樣
	 *
	 * @group edge
	 */
	public function test_未取號不顯示且付款明細不變(): void {
		$order = $this->create_info_order( PayuniUppGateway::class, '_pc_payuni_payment_detail', [ 'TradeNo' => 'T123' ] );

		$html = $this->render( PayuniUppGateway::class, $order );

		$this->assertStringNotContainsString( '繳費資訊', $html );
		$this->assertStringContainsString( 'PAYUNi 付款明細', $html );
		$this->assertStringContainsString( 'TradeNo', $html );
	}

	/**
	 * 金流回傳內容含 HTML 時逐欄 escape
	 *
	 * @group security
	 */
	public function test_金流回傳內容會escape(): void {
		$order = $this->create_info_order( PayuniUppGateway::class, '_pc_payuni_payment_info', [ 'PaymentType' => '2', 'PayNo' => '<script>alert(1)</script>' ] );

		$this->assertStringNotContainsString( '<script>', $this->render( PayuniUppGateway::class, $order ) );
	}

	/**
	 * 建立帶取號資訊的訂單
	 *
	 * @param class-string<AbstractPaymentGateway> $gateway_class gateway
	 * @param string                               $meta_key      meta key
	 * @param array<string, string>                $info          meta 內容
	 * @return \WC_Order
	 */
	private function create_info_order( string $gateway_class, string $meta_key, array $info ): \WC_Order {
		$order = $this->create_wc_order( [ 'status' => 'pending', 'payment_method' => $gateway_class::ID, 'total' => 1000 ] );
		$order->update_meta_data( $meta_key, $info );
		$order->save();
		return $order;
	}

	/**
	 * 渲染後台帳單地址下方內容
	 *
	 * @param class-string<AbstractPaymentGateway> $gateway_class gateway
	 * @param \WC_Order                            $order         訂單
	 * @return string HTML
	 */
	private function render( string $gateway_class, \WC_Order $order ): string {
		\ob_start();
		( new $gateway_class() )->render_after_billing_address( $order );
		return (string) \ob_get_clean();
	}
}
