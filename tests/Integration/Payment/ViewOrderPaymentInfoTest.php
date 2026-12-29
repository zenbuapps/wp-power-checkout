<?php
/**
 * 我的帳號「查看訂單」頁的「繳費資訊」（issue #206）
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Services\AioRedirectGateway;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Services\MpgRedirectGateway;
use J7\PowerCheckout\Domains\Payment\Payuni\Services\PayuniUppGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PaymentInfoView;
use J7\PowerCheckout\Domains\Payment\TcatPay\Services\TcatPayGateway;
use Tests\Integration\TestCase;

/**
 * @group integration
 * @group payment
 */
final class ViewOrderPaymentInfoTest extends TestCase {

	/** @var int 訂單主人 */
	private int $customer_id;

	/** 清空同請求導轉記錄、登入訂單主人 */
	protected function configure_dependencies(): void {
		foreach ( [ AioRedirectGateway::class, MpgRedirectGateway::class, PayuniUppGateway::class ] as $class ) {
			$property = new \ReflectionProperty( $class, 'redirect_attempts' );
			$property->setAccessible( true );
			$property->setValue( null, [] );
		}
		$this->customer_id = (int) self::factory()->user->create( [ 'role' => 'customer' ] );
		\wp_set_current_user( $this->customer_id );
	}

	/** 還原 query var 與資源佇列 */
	public function tear_down(): void {
		\wp_dequeue_script( 'pc-payment-info' );
		\wp_dequeue_style( 'pc-payment-info' );
		\set_query_var( 'view-order', '' );
		\remove_all_filters( 'woocommerce_is_order_received_page' );
		parent::tear_down();
	}

	/** @return array<string, array{string, array<string, string>, array<int, string>}> 付款方式、訂單 meta、畫面要有的文字 */
	public static function provide_orders(): array {
		return [
			'綠界 ATM'    => [
				AioRedirectGateway::ID,
				[ '_pc_ecpay_payment_info' => [ 'BankCode' => '812', 'vAccount' => '9103522175887271', 'ExpireDate' => '2099/12/31' ] ],
				[ '812', '9103522175887271', '2099/12/31', '複製轉帳帳號' ],
			],
			'綠界超商條碼'    => [
				AioRedirectGateway::ID,
				[ '_pc_ecpay_payment_info' => [ 'Barcode1' => '991231C09', 'Barcode2' => '3453010376480018', 'Barcode3' => '123145000001000', 'ExpireDate' => '2099/12/31 23:59:59' ] ],
				[ '991231C09', '3453010376480018', '123145000001000', '2099/12/31 23:59:59' ],
			],
			'藍新 ATM'    => [
				MpgRedirectGateway::ID,
				[ '_pc_newebpay_payment_info' => [ 'PaymentType' => 'VACC', 'BankCode' => '017', 'CodeNo' => '9876543210123456', 'ExpireDate' => '2099-12-31', 'ExpireTime' => '23:59:59' ] ],
				[ '017', '9876543210123456', '2099-12-31 23:59:59', '複製轉帳帳號' ],
			],
			'PAYUNi 超商' => [
				PayuniUppGateway::ID,
				[ '_pc_payuni_payment_info' => [ 'PaymentType' => '3', 'Store' => '7-ELEVEN', 'PayNo' => 'CVS123456789', 'ExpireDate' => '2099-12-31 23:59:59' ] ],
				[ '7-ELEVEN', 'CVS123456789', '2099-12-31 23:59:59', '複製繳費代碼' ],
			],
			'黑貓PAY ibon' => [
				TcatPayGateway::ID,
				[ '_pc_tcat_pay_method' => 'cvs_ibon', '_pc_tcat_pay_payment_info' => [ 'ibon_code' => '909606553021', 'expire_date' => '2099-12-31', 'bill_amount' => 1030 ] ],
				[ '909606553021', '2099-12-31', '繳費金額：<strong>1030<', '複製繳費代碼' ],
			],
		];
	}

	/** 建立訂單主人的訂單 */
	private function make_order( string $gateway, array $meta, string $status = 'pending' ): \WC_Order {
		$order = $this->create_wc_order( [ 'status' => $status, 'payment_method' => $gateway, 'total' => 1000 ] );
		$order->set_customer_id( $this->customer_id );
		foreach ( $meta as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		$order->save();
		return $order;
	}

	/** 觸發會員訂單頁的 hook，只取「繳費資訊」清單 */
	private function get_lists( \WC_Order $order ): array {
		return $this->extract_lists( static fn () => \do_action( 'woocommerce_view_order', $order->get_id() ) );
	}

	/** 完成頁（hook 只在金流啟用時註冊，測試直接呼叫各家的輸出函式） */
	private function get_thankyou_lists( \WC_Order $order ): array {
		$render = match ( $order->get_payment_method() ) {
			AioRedirectGateway::ID => [ AioRedirectGateway::class, 'render_pending_payment_notice' ],
			MpgRedirectGateway::ID => [ MpgRedirectGateway::class, 'render_thankyou_payment_info' ],
			PayuniUppGateway::ID   => [ PayuniUppGateway::class, 'render_thankyou_payment_info' ],
			TcatPayGateway::ID     => [ TcatPayGateway::class, 'render_thankyou' ],
		};
		return $this->extract_lists( static fn () => $render( $order->get_id() ) );
	}

	/** 取出畫面上每一個「繳費資訊」區塊的清單 */
	private function extract_lists( callable $render ): array {
		\ob_start();
		$render();
		\preg_match_all( '#<section class="[^"]*pc-payment-info [^"]*">.*?(<ul>.*?</ul>)#s', (string) \ob_get_clean(), $matches );
		return $matches[1];
	}

	/**
	 * @test
	 * @group happy
	 * @dataProvider provide_orders
	 */
	public function test_待付款訂單顯示一次且內容與完成頁相同( string $gateway, array $meta, array $texts ): void {
		$order = $this->make_order( $gateway, $meta );
		$lists = $this->get_lists( $order );

		$this->assertCount( 1, $lists );
		foreach ( $texts as $text ) {
			$this->assertStringContainsString( $text, $lists[0] );
		}
		$this->assertSame( $lists, $this->get_thankyou_lists( $order ), '與完成頁相同，完成頁也只有一次' );
	}

	/**
	 * @test
	 * @group edge
	 * @dataProvider provide_orders
	 */
	public function test_已付款已取消或沒取號不顯示( string $gateway, array $meta ): void {
		foreach ( [ 'processing', 'completed', 'cancelled', 'refunded' ] as $status ) {
			$this->assertSame( [], $this->get_lists( $this->make_order( $gateway, $meta, $status ) ), $status );
		}
		$this->assertSame( [], $this->get_lists( $this->make_order( $gateway, [] ) ), '沒取號' );
		$this->assertSame( [], $this->get_lists( $this->make_order( 'bacs', $meta ) ), '已改用其他付款方式' );
	}

	/**
	 * @test
	 * @group security
	 */
	public function test_別人與未登入看不到(): void {
		[ $gateway, $meta ] = self::provide_orders()['綠界 ATM'];
		$order              = $this->make_order( $gateway, $meta );

		\wp_set_current_user( (int) self::factory()->user->create( [ 'role' => 'customer' ] ) );
		$this->assertSame( [], $this->get_lists( $order ) );
		\wp_set_current_user( 0 );
		$this->assertSame( [], $this->get_lists( $order ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_過了繳費期限提醒不要再繳(): void {
		$order = $this->make_order( AioRedirectGateway::ID, [ '_pc_ecpay_payment_info' => [ 'BankCode' => '812', 'vAccount' => '9103522175887271', 'ExpireDate' => '2020/01/01' ] ] );
		\ob_start();
		PaymentInfoView::render_view_order( $order->get_id() );
		$html = (string) \ob_get_clean();

		$this->assertStringContainsString( '繳費期限已過，請勿再使用', $html );
		$this->assertStringNotContainsString( '請於繳費期限內完成付款', $html );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_複製按鈕資源在會員訂單頁載入(): void {
		[ $gateway, $meta ] = self::provide_orders()['綠界 ATM'];
		\add_filter( 'woocommerce_is_order_received_page', '__return_false' );

		foreach ( [ [ 'cancelled', false ], [ 'pending', true ] ] as [ $status, $expected ] ) {
			$order_id = $this->make_order( $gateway, $meta, $status )->get_id();
			$this->go_to( \wc_get_endpoint_url( 'view-order', (string) $order_id, \home_url( '/' ) ) );
			$GLOBALS['wp']->query_vars['view-order'] = (string) $order_id;
			\set_query_var( 'view-order', (string) $order_id );
			PaymentInfoView::enqueue_assets();
			$this->assertSame( $expected, \wp_script_is( 'pc-payment-info', 'enqueued' ), $status );
			$this->assertSame( $expected, \wp_style_is( 'pc-payment-info', 'enqueued' ), $status );
		}
	}
}
