<?php
/**
 * 訂單完成頁「繳費資訊」區塊（綠界 AIO / 藍新 / PAYUNi 共用）整合測試（issue #145）
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Services\AioRedirectGateway;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Services\MpgRedirectGateway;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Shared\Helpers\MpgMetaKeys;
use J7\PowerCheckout\Domains\Payment\Payuni\Services\PayuniUppGateway;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\PayuniMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PaymentInfoView;
use J7\PowerCheckout\Domains\Payment\TcatPay\Services\TcatPayGateway;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers\TcatPayMetaKeys;
use Tests\Integration\TestCase;

/**
 * 訂單完成頁繳費資訊測試類別
 *
 * @group integration
 * @group payment
 */
final class ThankyouPaymentInfoTest extends TestCase {

	/** @var array<string, string> 綠界 ATM 取號（PaymentInfoURL 實際欄位，未用到的欄位為空字串） */
	private const ECPAY_ATM = [
		'MerchantTradeNo' => '145TS1',
		'RtnCode'         => '2',
		'PaymentType'     => 'ATM_TAISHIN',
		'BankCode'        => '812',
		'vAccount'        => '9103522175887271',
		'PaymentNo'       => '',
		'Barcode1'        => '',
		'Barcode2'        => '',
		'Barcode3'        => '',
		'ExpireDate'      => '2099/12/31',
	];

	/** @var array<string, string> 綠界超商代碼取號 */
	private const ECPAY_CVS = [
		'MerchantTradeNo' => '145TS2',
		'RtnCode'         => '10100073',
		'PaymentType'     => 'CVS_CVS',
		'PaymentNo'       => 'LLL24112512345',
		'Barcode1'        => '',
		'Barcode2'        => '',
		'Barcode3'        => '',
		'ExpireDate'      => '2099/12/31 18:30:00',
	];

	/** @var array<string, string> 綠界超商條碼取號 */
	private const ECPAY_BARCODE = [
		'MerchantTradeNo' => '145TS3',
		'RtnCode'         => '10100073',
		'PaymentType'     => 'BARCODE_BARCODE',
		'PaymentNo'       => '',
		'Barcode1'        => '991231C09',
		'Barcode2'        => '3453010376480018',
		'Barcode3'        => '123145000001000',
		'ExpireDate'      => '2099/12/31 23:59:59',
	];

	/** 清空同請求導轉記錄 */
	protected function configure_dependencies(): void {
		$property = new \ReflectionProperty( AioRedirectGateway::class, 'redirect_attempts' );
		$property->setAccessible( true );
		$property->setValue( null, [] );
	}

	/** 還原 query var 與資源佇列 */
	public function tear_down(): void {
		\wp_dequeue_script( 'pc-payment-info' );
		\wp_dequeue_style( 'pc-payment-info' );
		\set_query_var( 'order-received', '' );
		\remove_all_filters( 'woocommerce_is_order_received_page' );
		parent::tear_down();
	}

	/**
	 * 建立綠界訂單並渲染訂單完成頁區塊
	 *
	 * @param array<string, string> $info   取號資訊（空陣列 = 未取號）
	 * @param string                $status 訂單狀態
	 * @return string HTML
	 */
	private function render_ecpay( array $info, string $status = 'pending' ): string {
		$order = $this->create_wc_order(
			[
				'status'         => $status,
				'payment_method' => AioRedirectGateway::ID,
				'total'          => 1000,
			]
		);
		if ( $info ) {
			( new EcpayMetaKeys( $order ) )->update_payment_info( $info );
		}

		\ob_start();
		AioRedirectGateway::render_pending_payment_notice( $order->get_id() );
		return (string) \ob_get_clean();
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_綠界ATM已取號顯示銀行代碼帳號期限(): void {
		$html = $this->render_ecpay( self::ECPAY_ATM );

		foreach ( [ '繳費資訊', 'ATM 虛擬帳號', '銀行代碼', '812', '轉帳帳號', '9103522175887271', '繳費期限', '2099/12/31' ] as $text ) {
			$this->assertStringContainsString( $text, $html );
		}
		$this->assertStringContainsString( 'aria-label="複製轉帳帳號"', $html );
		$this->assertStringNotContainsString( '條碼', $html, '空欄位不顯示' );
		$this->assertStringNotContainsString( '若已取得', $html, '已取號時提示文字不得再寫「若已取得」' );
		$this->assertStringContainsString( '前往付款', $html, '仍保留重新付款入口' );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_綠界超商代碼顯示代碼且不顯示空條碼(): void {
		$html = $this->render_ecpay( self::ECPAY_CVS );

		$this->assertStringContainsString( '超商代碼', $html );
		$this->assertStringContainsString( 'LLL24112512345', $html );
		$this->assertStringContainsString( '2099/12/31 18:30:00', $html );
		$this->assertStringContainsString( 'aria-label="複製繳費代碼"', $html );
		$this->assertStringNotContainsString( '條碼', $html );
		$this->assertStringNotContainsString( '銀行代碼', $html );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_綠界超商條碼顯示三段條碼(): void {
		$html = $this->render_ecpay( self::ECPAY_BARCODE );

		foreach ( [ '超商條碼', '991231C09', '3453010376480018', '123145000001000' ] as $text ) {
			$this->assertStringContainsString( $text, $html );
		}
		$this->assertStringNotContainsString( '繳費代碼', $html );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_綠界尚未取號維持前往付款提示(): void {
		$html = $this->render_ecpay( [] );

		$this->assertStringContainsString( '若已取得 ATM 虛擬帳號或超商繳費代碼', $html );
		$this->assertStringContainsString( '前往付款', $html );
		$this->assertStringNotContainsString( 'pc-payment-info', $html );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_綠界已付款或已取消不顯示(): void {
		foreach ( [ 'processing', 'completed', 'cancelled', 'refunded' ] as $status ) {
			$this->assertSame( '', \trim( $this->render_ecpay( self::ECPAY_ATM, $status ) ), "{$status} 不應顯示繳費資訊" );
		}
	}

	/**
	 * @test
	 * @group security
	 */
	public function test_繳費資訊內容會escape(): void {
		$html = $this->render_ecpay( [ 'vAccount' => '<script>alert(1)</script>"' ] + self::ECPAY_ATM );

		$this->assertStringNotContainsString( '<script>alert', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_藍新與PAYUNi只有帳號代碼有複製按鈕(): void {
		$mpg = $this->create_wc_order( [ 'status' => 'pending', 'payment_method' => MpgRedirectGateway::ID, 'total' => 1000 ] );
		( new MpgMetaKeys( $mpg ) )->update_payment_info(
			[
				'PaymentType' => 'VACC',
				'BankCode'    => '017',
				'CodeNo'      => '9876543210123456',
				'ExpireDate'  => '2099-12-31',
				'ExpireTime'  => '23:59:59',
			]
		);
		$payuni = $this->create_wc_order( [ 'status' => 'pending', 'payment_method' => PayuniUppGateway::ID, 'total' => 1000 ] );
		( new PayuniMetaKeys( $payuni ) )->update_payment_info(
			[
				'PaymentType' => '3',
				'Store'       => '7-ELEVEN',
				'PayNo'       => 'CVS123456789',
				'ExpireDate'  => '2099-12-31 23:59:59',
			]
		);

		\ob_start();
		MpgRedirectGateway::render_thankyou_payment_info( $mpg->get_id() );
		$mpg_html = (string) \ob_get_clean();
		\ob_start();
		PayuniUppGateway::render_thankyou_payment_info( $payuni->get_id() );
		$payuni_html = (string) \ob_get_clean();

		$this->assertStringContainsString( 'pc-newebpay-mpg-payment-info', $mpg_html );
		$this->assertStringContainsString( '2099-12-31 23:59:59', $mpg_html );
		$this->assertSame( 1, \substr_count( $mpg_html, '<button' ) );
		$this->assertStringContainsString( 'aria-label="複製轉帳帳號"', $mpg_html );

		$this->assertStringContainsString( 'pc-payuni-upp-payment-info', $payuni_html );
		$this->assertStringContainsString( '7-ELEVEN', $payuni_html );
		$this->assertSame( 1, \substr_count( $payuni_html, '<button' ) );
		$this->assertStringContainsString( 'aria-label="複製繳費代碼"', $payuni_html );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_複製按鈕資源只在已取號的訂單完成頁載入(): void {
		$order = $this->create_wc_order( [ 'status' => 'pending', 'payment_method' => AioRedirectGateway::ID, 'total' => 1000 ] );
		\set_query_var( 'order-received', $order->get_id() );

		\add_filter( 'woocommerce_is_order_received_page', '__return_true' );
		PaymentInfoView::enqueue_assets();
		$this->assertFalse( \wp_script_is( 'pc-payment-info', 'enqueued' ), '未取號不載入' );

		( new EcpayMetaKeys( $order ) )->update_payment_info( self::ECPAY_ATM );
		\remove_all_filters( 'woocommerce_is_order_received_page' );
		\add_filter( 'woocommerce_is_order_received_page', '__return_false' );
		PaymentInfoView::enqueue_assets();
		$this->assertFalse( \wp_script_is( 'pc-payment-info', 'enqueued' ), '非訂單完成頁不載入' );

		\remove_all_filters( 'woocommerce_is_order_received_page' );
		\add_filter( 'woocommerce_is_order_received_page', '__return_true' );
		PaymentInfoView::enqueue_assets();
		$this->assertTrue( \wp_script_is( 'pc-payment-info', 'enqueued' ) );
		$this->assertTrue( \wp_style_is( 'pc-payment-info', 'enqueued' ) );
	}

	/**
	 * 建立黑貓PAY 訂單
	 *
	 * @param string               $method 子方式
	 * @param array<string, mixed> $info   取號資訊
	 * @param string               $status 訂單狀態
	 * @return \WC_Order
	 */
	private function make_tcat( string $method, array $info, string $status = 'pending' ): \WC_Order {
		$order = $this->create_wc_order( [ 'status' => $status, 'payment_method' => TcatPayGateway::ID, 'total' => 1000 ] );
		$order->update_meta_data( '_pc_tcat_pay_method', $method );
		$order->save();
		if ( $info ) {
			( new TcatPayMetaKeys( $order ) )->update_payment_info( $info );
		}
		return $order;
	}

	/** 渲染黑貓PAY 訂單完成頁區塊 */
	private function render_tcat( \WC_Order $order ): string {
		\ob_start();
		TcatPayGateway::render_thankyou( $order->get_id() );
		return (string) \ob_get_clean();
	}

	/**
	 * issue #191
	 *
	 * @test
	 * @group happy
	 */
	public function test_黑貓PAY使用共用繳費資訊區塊(): void {
		$ibon = $this->render_tcat( $this->make_tcat( 'cvs_ibon', [ 'ibon_code' => '909606553021', 'expire_date' => '2099-12-31', 'bill_amount' => 1030 ] ) );
		foreach ( [ 'pc-payment-info pc-tcat-pay-payment-info', '>繳費資訊<', '請於繳費期限內完成付款', '909606553021', 'aria-label="複製繳費代碼"', '2099-12-31', '繳費金額：<strong>1030<' ] as $text ) {
			$this->assertStringContainsString( $text, $ibon );
		}
		$this->assertStringNotContainsString( '銀行代碼', $ibon );
		$this->assertSame( 1, \substr_count( $ibon, '<button' ) );

		$atm = $this->render_tcat( $this->make_tcat( 'atm', [ 'bank_id' => '812', 'virtual_account' => '9103522175887271', 'expire_date' => '2099-12-31' ] ) );
		foreach ( [ '銀行代碼', '812', '9103522175887271', 'aria-label="複製轉帳帳號"' ] as $text ) {
			$this->assertStringContainsString( $text, $atm );
		}
		$this->assertStringNotContainsString( '繳費金額', $atm, '平台沒回金額就不列' );
	}

	/**
	 * issue #191：信用卡不受影響；取號後改刷卡不顯示舊代碼
	 *
	 * @test
	 * @group edge
	 */
	public function test_黑貓PAY信用卡顯示前往付款且已結束訂單不顯示代碼(): void {
		$info   = [ 'ibon_code' => '909606553021', 'expire_date' => '2099-12-31' ];
		$credit = $this->render_tcat( $this->make_tcat( 'credit', $info ) );
		$this->assertStringContainsString( '尚未完成信用卡付款', $credit );
		$this->assertStringContainsString( '前往付款', $credit );
		$this->assertStringNotContainsString( '909606553021', $credit );

		foreach ( [ 'processing', 'completed', 'cancelled', 'refunded' ] as $status ) {
			$this->assertStringNotContainsString( '909606553021', $this->render_tcat( $this->make_tcat( 'cvs_ibon', $info, $status ) ), $status );
		}
		$this->assertSame( '', $this->render_tcat( $this->make_tcat( 'cvs_ibon', [] ) ), '未取號不輸出' );
	}

	/**
	 * issue #191
	 *
	 * @test
	 * @group security
	 */
	public function test_黑貓PAY平台回傳內容會escape(): void {
		$html = $this->render_tcat( $this->make_tcat( 'cvs_ibon', [ 'ibon_code' => '<script>alert(1)</script>', 'bill_amount' => '<img src=x>' ] ) );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '<img', $html );
	}

	/**
	 * issue #191
	 *
	 * @test
	 * @group happy
	 */
	public function test_黑貓PAY已取號的訂單完成頁載入複製資源(): void {
		$order = $this->make_tcat( 'cvs_ibon', [ 'ibon_code' => '909606553021' ] );
		\set_query_var( 'order-received', $order->get_id() );
		\add_filter( 'woocommerce_is_order_received_page', '__return_true' );
		PaymentInfoView::enqueue_assets();
		$this->assertTrue( \wp_script_is( 'pc-payment-info', 'enqueued' ) );
		$this->assertTrue( \wp_style_is( 'pc-payment-info', 'enqueued' ) );
	}
}
