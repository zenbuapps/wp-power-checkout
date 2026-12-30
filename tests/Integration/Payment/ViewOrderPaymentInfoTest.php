<?php
/**
 * 我的帳號「查看訂單」頁的「繳費資訊」（issue #206）
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Services\AioRedirectGateway;
use J7\PowerCheckout\Domains\Payment\Ecpg\Services\EcpgGateway;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Services\MpgRedirectGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\Payuni\Services\PayuniUppGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PaymentInfoView;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Domains\Payment\TcatPay\Services\TcatPayGateway;
use Tests\Integration\TestCase;

/**
 * @group integration
 * @group payment
 */
final class ViewOrderPaymentInfoTest extends TestCase {
	use OrderStorageTestTrait;

	private const REF = 'REF1';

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
			'綠界 ATM' => [
				AioRedirectGateway::ID,
				[
					'_pc_ecpay_payment_info' => [
						'BankCode'   => '812',
						'vAccount'   => '9103522175887271',
						'ExpireDate' => '2099/12/31',
					],
				],
				[ '812', '9103522175887271', '2099/12/31', '複製轉帳帳號' ],
			],
			'綠界超商條碼' => [
				AioRedirectGateway::ID,
				[
					'_pc_ecpay_payment_info' => [
						'Barcode1'   => '991231C09',
						'Barcode2'   => '3453010376480018',
						'Barcode3'   => '123145000001000',
						'ExpireDate' => '2099/12/31 23:59:59',
					],
				],
				[ '991231C09', '3453010376480018', '123145000001000', '2099/12/31 23:59:59' ],
			],
			'藍新 ATM' => [
				MpgRedirectGateway::ID,
				[
					'_pc_newebpay_payment_info' => [
						'PaymentType' => 'VACC',
						'BankCode'    => '017',
						'CodeNo'      => '9876543210123456',
						'ExpireDate'  => '2099-12-31',
						'ExpireTime'  => '23:59:59',
					],
				],
				[ '017', '9876543210123456', '2099-12-31 23:59:59', '複製轉帳帳號' ],
			],
			'PAYUNi 超商' => [
				PayuniUppGateway::ID,
				[
					'_pc_payuni_payment_info' => [
						'PaymentType' => '3',
						'Store'       => '7-ELEVEN',
						'PayNo'       => 'CVS123456789',
						'ExpireDate'  => '2099-12-31 23:59:59',
					],
				],
				[ '7-ELEVEN', 'CVS123456789', '2099-12-31 23:59:59', '複製繳費代碼' ],
			],
			'黑貓PAY ibon' => [
				TcatPayGateway::ID,
				[
					'_pc_tcat_pay_method'       => 'cvs_ibon',
					'_pc_tcat_pay_payment_info' => [
						'ibon_code'   => '909606553021',
						'expire_date' => '2099-12-31',
						'bill_amount' => 1030,
					],
				],
				[ '909606553021', '2099-12-31', '繳費金額：<strong>1030<', '複製繳費代碼' ],
			],
			'PayNow ATM' => [
				PaynowGateway::ID,
				[
					'_pc_paynow_payment_info' => [
						'atmInfo' => [
							'bankCode'         => '812',
							'virtualAccountNo' => '9103522175887272',
							'expiredAt'        => '2099-12-31T23:59:59+08:00',
						],
					],
				],
				[ '812', '9103522175887272', '2099', '複製轉帳帳號' ],
			],
		];
	}

	/** @return array<string, array{string, array<string, mixed>, array<int, string>, bool}> 每種取號各跑 HPOS 開、關 */
	public static function provide_orders_and_storage(): array {
		$cases = [];
		foreach ( self::provide_orders() as $name => $args ) {
			$cases[ "{$name}｜HPOS 開" ] = [ ...$args, true ];
			$cases[ "{$name}｜HPOS 關" ] = [ ...$args, false ];
		}
		return $cases;
	}

	/** 建立訂單主人的訂單 */
	private function make_order( string $gateway, array $meta, string $status = 'pending' ): \WC_Order {
		$order = $this->create_wc_order(
			[
				'status'         => $status,
				'payment_method' => $gateway,
				'total'          => 1000,
			]
			);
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
			PaynowGateway::ID      => [ PaynowGateway::class, 'render_pending_payment_notice' ],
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
	 * @dataProvider provide_orders_and_storage
	 */
	public function test_待付款訂單顯示一次且內容與完成頁相同( string $gateway, array $meta, array $texts, bool $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->make_order( $gateway, $meta );
		$this->assert_stored( $order, $hpos );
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
	 * @dataProvider provide_orders_and_storage
	 */
	public function test_已付款已取消或沒取號不顯示( string $gateway, array $meta, array $texts, bool $hpos ): void {
		$this->use_storage( $hpos );
		foreach ( [ 'processing', 'completed', 'cancelled', 'refunded' ] as $status ) {
			$this->assertSame( [], $this->get_lists( $this->make_order( $gateway, $meta, $status ) ), $status );
		}
		$this->assertSame( [], $this->get_lists( $this->make_order( $gateway, [] ) ), '沒取號' );
		$this->assertSame( [], $this->get_lists( $this->make_order( 'bacs', $meta ) ), '已改用其他付款方式' );
	}

	/** 會員訂單頁完整輸出（付款確認中說明 + 繳費資訊 + 訂單明細） */
	private function get_view_order_html( \WC_Order $order ): string {
		$this->open_view_order_page( $order );
		\ob_start();
		\do_action( 'woocommerce_view_order', $order->get_id() );
		return (string) \ob_get_clean();
	}

	/** 只有一次「付款確認中」，沒有代碼 */
	private function assert_only_notice( \WC_Order $order, string $code ): void {
		$html = $this->get_view_order_html( $order );
		$this->assertStringNotContainsString( $code, $html, '確認中不可顯示繳費代碼' );
		$this->assertStringNotContainsString( 'pc-payment-info', $html );
		$this->assertSame( 1, \substr_count( $html, 'pc-payment-confirming' ), '說明剛好一次' );
		$this->assertStringContainsString( '請勿重複付款', $html );
		$this->assertStringNotContainsString( 'pay_for_order', $html, '說明旁邊不可留著付款按鈕' );
	}

	/** 照常顯示一次繳費資訊，沒有「付款確認中」 */
	private function assert_code_shown( \WC_Order $order, string $code ): void {
		$html = $this->get_view_order_html( $order );
		$this->assertSame( 1, \substr_count( $html, 'pc-view-order-payment-info' ) );
		$this->assertStringContainsString( $code, $html );
		$this->assertStringNotContainsString( '付款確認中', $html );
	}

	/**
	 * @test
	 * @group security
	 * @dataProvider provide_orders_and_storage
	 */
	public function test_付款確認中不顯示代碼_失敗或過了等待時間或放行就恢復( string $gateway, array $meta, array $texts, bool $hpos ): void {
		$this->use_storage( $hpos );
		// 確認中的可能是站內付，或已改選別家的黑貓PAY 刷卡（訂單目前就是黑貓PAY 時仍可重新付款，不算）
		$confirming = [ EcpgGateway::ID, PaynowGateway::ID, ...( TcatPayGateway::ID === $gateway ? [] : [ TcatPayGateway::ID ] ) ];
		foreach ( $confirming as $other ) {
			foreach ( [ 'pending', 'failed' ] as $status ) {
				$order = $this->make_order( $gateway, $meta, $status );
				$this->assert_stored( $order, $hpos );
				PendingPaymentWindow::open( $order, $other, self::REF );
				$this->assert_only_notice( $order, $texts[1] );

				PendingPaymentWindow::close( $order, self::REF );
				$this->assert_code_shown( $order, $texts[1] );
			}

			$order = $this->make_order( $gateway, $meta );
			PendingPaymentWindow::open( $order, $other, self::REF, \time() - PendingPaymentWindow::WAIT - 1 );
			$this->assert_code_shown( $order, $texts[1] );

			$order = $this->make_order( $gateway, $meta );
			PendingPaymentWindow::open( $order, $other, self::REF );
			PendingPaymentWindow::handle_release_action( $order );
			$this->assert_code_shown( $order, $texts[1] );
		}
	}

	/**
	 * @test
	 * @group security
	 * @dataProvider provide_storage
	 */
	public function test_黑貓PAY刷卡未定後改選沒有代碼的付款_也看得到一次說明且沒有付款按鈕( bool $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->make_order( 'bacs', [] );
		PendingPaymentWindow::open( $order, TcatPayGateway::ID, self::REF );
		$this->assertSame( 1, \substr_count( $this->get_view_order_html( $order ), 'pc-payment-confirming' ) );

		$this->open_view_order_page( $order );
		$actions = \apply_filters(
			'woocommerce_my_account_my_orders_actions',
			[
				'pay'     => [],
				'cancel'  => [],
				'invoice' => [],
			],
			$order
			);
		$this->assertSame( [ 'invoice' ], \array_keys( $actions ), '說明旁邊不可留著付款按鈕，其他外掛的按鈕保留' );

		PendingPaymentWindow::close( $order, self::REF );
		$this->assertStringNotContainsString( '付款確認中', $this->get_view_order_html( $order ) );
		$this->assertArrayHasKey( 'pay', \apply_filters( 'woocommerce_my_account_my_orders_actions', [ 'pay' => [] ], $order ) );
	}

	/** 切到會員訂單頁 */
	private function open_view_order_page( \WC_Order $order ): void {
		\add_filter( 'woocommerce_is_order_received_page', '__return_false' );
		$this->go_to( \wc_get_endpoint_url( 'view-order', (string) $order->get_id(), \home_url( '/' ) ) );
		$GLOBALS['wp']->query_vars['view-order'] = (string) $order->get_id();
		\set_query_var( 'view-order', (string) $order->get_id() );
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
		$order = $this->make_order(
			AioRedirectGateway::ID,
			[
				'_pc_ecpay_payment_info' => [
					'BankCode'   => '812',
					'vAccount'   => '9103522175887271',
					'ExpireDate' => '2020/01/01',
				],
			]
			);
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
		$confirming         = $this->make_order( $gateway, $meta );
		PendingPaymentWindow::open( $confirming, EcpgGateway::ID, self::REF );

		foreach ( [ [ $this->make_order( $gateway, $meta, 'cancelled' ), false ], [ $confirming, false ], [ $this->make_order( $gateway, $meta ), true ] ] as [ $order, $expected ] ) {
			$this->open_view_order_page( $order );
			PaymentInfoView::enqueue_assets();
			$this->assertSame( $expected, \wp_script_is( 'pc-payment-info', 'enqueued' ) );
			$this->assertSame( $expected, \wp_style_is( 'pc-payment-info', 'enqueued' ) );
		}
	}
}
