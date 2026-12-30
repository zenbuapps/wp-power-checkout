<?php

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Services\AioRedirectGateway;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Domains\Payment\Ecpg\Services\EcpgGateway;
use J7\PowerCheckout\Domains\Payment\Ecpg\Shared\Helpers\EcpgMetaKeys;
use J7\PowerCheckout\Domains\Payment\Linepay\Services\LinepayGateway;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Services\MpgRedirectGateway;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Shared\Helpers\MpgMetaKeys;
use J7\PowerCheckout\Domains\Payment\Paynow\DTOs\PaynowSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowMetaKeys;
use J7\PowerCheckout\Domains\Payment\Payuni\Services\PayuniUppGateway;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\PayuniMetaKeys;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Services\PayuniSubscriptionGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentActions;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Domains\Payment\TcatPay\Services\TcatPayGateway;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers\TcatPayMetaKeys;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * 付款確認中的完成頁：不可一邊請顧客不要重複付款，一邊又給繳費代碼或「前往付款」
 *
 * @group integration
 * @group payment
 */
final class ConfirmingHidesPaymentEntryTest extends TestCase {
	use OrderStorageTestTrait;
	use PendingPaymentTestTrait;

	private const CODE = '9103522175887271';

	private const REF = 'REF1';

	/** @var array<string, array{class-string, string}> 各家掛在 woocommerce_thankyou_{id} 的函式 */
	private const RENDERERS = [
		AioRedirectGateway::ID        => [ AioRedirectGateway::class, 'render_pending_payment_notice' ],
		MpgRedirectGateway::ID        => [ MpgRedirectGateway::class, 'render_thankyou_payment_info' ],
		PayuniUppGateway::ID          => [ PayuniUppGateway::class, 'render_thankyou_payment_info' ],
		TcatPayGateway::ID            => [ TcatPayGateway::class, 'render_thankyou' ],
		EcpgGateway::ID               => [ EcpgGateway::class, 'render_pending_payment_notice' ],
		PaynowGateway::ID             => [ PaynowGateway::class, 'render_pending_payment_notice' ],
		LinepayGateway::ID            => [ LinepayGateway::class, 'render_thankyou' ],
		PayuniSubscriptionGateway::ID => [ PayuniSubscriptionGateway::class, 'render_thankyou_pending' ],
	];

	protected function configure_dependencies(): void {
	}

	public function tear_down(): void {
		\putenv( 'API_MODE' );
		\remove_all_filters( 'paynow_mock_retrieve_payment_intent_response' );
		\delete_option( ProviderUtils::get_option_name( PaynowSettingsDTO::ID ) );
		parent::tear_down();
	}

	/** 訂單目前的付款方式已取號（tcat_credit = 黑貓PAY 刷卡，沒有代碼） */
	private function create_order( string $method, string $status = 'pending' ): \WC_Order {
		$order = $this->create_pending_order( 'tcat_credit' === $method ? TcatPayGateway::ID : $method );
		match ( $method ) {
			AioRedirectGateway::ID => ( new EcpayMetaKeys( $order ) )->update_payment_info(
				[
					'BankCode'   => '812',
					'vAccount'   => self::CODE,
					'ExpireDate' => '2099/12/31',
				]
				),
			MpgRedirectGateway::ID => ( new MpgMetaKeys( $order ) )->update_payment_info(
				[
					'PaymentType' => 'VACC',
					'BankCode'    => '812',
					'CodeNo'      => self::CODE,
					'ExpireDate'  => '2099-12-31',
				]
				),
			PayuniUppGateway::ID   => ( new PayuniMetaKeys( $order ) )->update_payment_info(
				[
					'PaymentType' => '2',
					'BankType'    => '812',
					'PayNo'       => self::CODE,
					'ExpireDate'  => '2099-12-31',
				]
				),
			PaynowGateway::ID      => ( new PaynowMetaKeys( $order ) )->update_payment_info(
				[
					'atmInfo' => [
						'bankCode'         => '812',
						'virtualAccountNo' => self::CODE,
						'expiredAt'        => '2099-12-31T23:59:59+08:00',
					],
				]
				),
			EcpgGateway::ID        => $this->issue_ecpg_code( $order ),
			TcatPayGateway::ID     => $this->issue_tcat_code( $order, 'atm' ),
			'tcat_credit'          => $this->issue_tcat_code( $order, 'credit' ),
			default                => null,
		};
		if ( 'pending' !== $status ) {
			$order->update_status( $status );
		}
		return $this->reload( $order );
	}

	private function issue_ecpg_code( \WC_Order $order ): void {
		( new EcpgMetaKeys( $order ) )->update_payment( 'ATM', true );
		( new EcpayMetaKeys( $order ) )->update_payment_info(
			[
				'ATMInfo' => [
					'BankCode'   => '812',
					'vAccount'   => self::CODE,
					'ExpireDate' => '2099/12/31',
				],
			]
			);
	}

	private function issue_tcat_code( \WC_Order $order, string $method ): void {
		( new TcatPayMetaKeys( $order ) )->update_method( $method );
		( new TcatPayMetaKeys( $order ) )->update_payment_info(
			[
				'bank_id'         => '812',
				'virtual_account' => self::CODE,
				'expire_date'     => '2099-12-31',
			]
			);
	}

	/** 完成頁：上方說明 + 目前付款方式的區塊（woocommerce_thankyou_{id}，測試環境沒啟用金流，直接呼叫） */
	private function thankyou( \WC_Order $order ): string {
		\ob_start();
		\do_action( 'woocommerce_before_thankyou', $order->get_id() );
		( self::RENDERERS[ $order->get_payment_method() ] )( $order->get_id() );
		return (string) \ob_get_clean();
	}

	private function assert_only_notice( \WC_Order $order ): void {
		$html = $this->thankyou( $order );
		$this->assertStringNotContainsString( self::CODE, $html, '確認中不可顯示繳費代碼' );
		$this->assertStringNotContainsString( '<a ', $html, '確認中不可顯示付款按鈕' );
		$this->assertStringContainsString( '請勿重複付款', $html, '要說明為什麼看不到' );
		$this->assertSame( 1, \substr_count( $html, 'pc-payment-confirming' ), '說明只出現一次' );
		$this->assertTrue( PendingPaymentActions::should_hide_payment_entry( $order ) );
	}

	private function assert_normal( \WC_Order $order, string $method ): void {
		$html = $this->thankyou( $order );
		$this->assertStringNotContainsString( '請勿重複付款', $html );
		$this->assertStringContainsString( \in_array( $method, self::METHODS_WITHOUT_CODE, true ) ? '前往付款' : self::CODE, $html );
		$this->assertFalse( PendingPaymentActions::should_hide_payment_entry( $order ) );
	}

	/** @var array<int, string> 只有「前往付款」、沒有代碼的情況 */
	private const METHODS_WITHOUT_CODE = [ 'tcat_credit', LinepayGateway::ID, PayuniSubscriptionGateway::ID ];

	/** @return array<string, array{string, bool}> */
	public static function provide_methods(): array {
		$cases = [];
		foreach ( [ AioRedirectGateway::ID, MpgRedirectGateway::ID, PayuniUppGateway::ID, TcatPayGateway::ID, PaynowGateway::ID, ...self::METHODS_WITHOUT_CODE ] as $method ) {
			$cases[ "{$method}｜HPOS 開" ] = [ $method, true ];
			$cases[ "{$method}｜HPOS 關" ] = [ $method, false ];
		}
		return $cases;
	}

	/**
	 * @group security
	 * @dataProvider provide_methods
	 */
	public function test_別家付款確認中_不顯示代碼與前往付款_有結果就恢復( string $method, bool $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->create_order( $method );
		$this->assert_stored( $order, $hpos );
		$this->assert_normal( $order, $method );

		PendingPaymentWindow::open( $order, EcpgGateway::ID, self::REF );
		$this->assert_only_notice( $this->reload( $order ) );

		PendingPaymentWindow::close( $order, self::REF );
		$this->assert_normal( $this->reload( $order ), $method );
	}

	/**
	 * @group edge
	 * @dataProvider provide_methods
	 */
	public function test_過了等待時間或商家放行就恢復( string $method, bool $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->create_order( $method );
		PendingPaymentWindow::open( $order, EcpgGateway::ID, self::REF, \time() - PendingPaymentWindow::WAIT - 1 );
		$this->assert_normal( $this->reload( $order ), $method );

		$order = $this->create_order( $method );
		PendingPaymentWindow::open( $order, EcpgGateway::ID, self::REF );
		PendingPaymentWindow::handle_release_action( $order );
		$this->assert_normal( $this->reload( $order ), $method );
	}

	/** @group security */
	public function test_同一家確認中_不顯示上一次的代碼(): void {
		foreach ( [ EcpgGateway::ID, PaynowGateway::ID ] as $method ) {
			foreach ( [ 'pending', 'failed' ] as $status ) {
				$order = $this->create_order( $method, $status );
				PendingPaymentWindow::open( $order, $method, self::REF );
				$html = $this->thankyou( $this->reload( $order ) );
				$this->assertStringNotContainsString( self::CODE, $html, "{$method} {$status}" );
				$this->assertStringNotContainsString( '前往付款', $html );
				$this->assertSame( 1, \substr_count( $html, 'pc-payment-confirming' ) );

				PendingPaymentWindow::close( $order, self::REF );
				$this->assertStringContainsString( self::CODE, $this->thankyou( $this->reload( $order ) ), "{$method} {$status} 恢復" );
			}
		}
	}

	/** @group security */
	public function test_失敗訂單_確認中也不顯示代碼(): void {
		foreach ( [ AioRedirectGateway::ID, MpgRedirectGateway::ID, PayuniUppGateway::ID, TcatPayGateway::ID ] as $method ) {
			$order = $this->create_order( $method, 'failed' );
			PendingPaymentWindow::open( $order, PaynowGateway::ID, self::REF );
			$html = $this->thankyou( $this->reload( $order ) );
			$this->assertStringNotContainsString( self::CODE, $html );
			$this->assertStringContainsString( '請勿重複付款', $html );
		}
	}

	/** @group security */
	public function test_黑貓PAY刷卡確認中_改選別家的完成頁不顯示舊代碼(): void {
		foreach ( [ AioRedirectGateway::ID, MpgRedirectGateway::ID, PayuniUppGateway::ID ] as $method ) {
			$order = $this->create_order( $method );
			PendingPaymentWindow::open( $order, TcatPayGateway::ID, self::REF );
			$this->assert_only_notice( $this->reload( $order ) );
			PendingPaymentWindow::close( $order, self::REF );
			$this->assert_normal( $this->reload( $order ), $method );
		}
	}

	/** @group edge */
	public function test_黑貓PAY自己仍可重新付款_改選別家後會員訂單列表收起付款(): void {
		// 黑貓PAY 開啟刷卡頁就可能被記成確認中，照舊可以用黑貓PAY 重新付款
		$order = $this->create_order( 'tcat_credit' );
		PendingPaymentWindow::open( $order, TcatPayGateway::ID, self::REF );
		$order = $this->reload( $order );
		$this->assert_normal( $order, 'tcat_credit' );
		$this->assertArrayHasKey( 'pay', \wc_get_account_orders_actions( $order ) );

		$order->set_payment_method( 'bacs' );
		$order->save();
		$this->assertTrue( PendingPaymentActions::is_confirming( $order ), '列表和單張訂單頁一致' );
		$this->assertArrayNotHasKey( 'pay', \wc_get_account_orders_actions( $order ) );
	}

	/** @group edge */
	public function test_已付款或沒有等待中的付款_不隱藏(): void {
		$order = $this->create_order( AioRedirectGateway::ID );
		PendingPaymentWindow::open( $order, EcpgGateway::ID, self::REF );
		$order->update_status( 'processing' );
		$this->assertFalse( PendingPaymentActions::should_hide_payment_entry( $order ) );
		$this->assertFalse( PendingPaymentActions::should_hide_payment_entry( $this->create_pending_order( 'bacs' ) ) );
	}

	/**
	 * 顧客在 PayNow 元件按下付款時會先記成「已送出」，取號後要立刻看得到帳號，不可被當成確認中
	 *
	 * @group happy
	 * @dataProvider provide_storage
	 */
	public function test_PayNow剛取號_完成頁馬上顯示帳號( bool $hpos ): void {
		$this->use_storage( $hpos );
		$order  = $this->create_submitted_paynow_order();
		$status = 'pending_review';
		$this->mock_intent( $status );
		$this->visit_paynow( $order );

		$fresh = $this->reload( $order );
		$this->assertFalse( PendingPaymentWindow::is_waiting( $fresh ), '等待繳費不算結果未定' );
		$html = $this->thankyou( $fresh );
		$this->assertStringContainsString( self::CODE, $html );
		$this->assertStringNotContainsString( '請勿重複付款', $html );
	}

	/** @group edge */
	public function test_PayNow已取號但紀錄還在_查到等待繳費就恢復_查詢失敗則維持(): void {
		$order = $this->create_submitted_paynow_order();
		( new PaynowMetaKeys( $order ) )->update_payment_info(
			[
				'atmInfo' => [
					'bankCode'         => '812',
					'virtualAccountNo' => self::CODE,
					'expiredAt'        => '2099-12-31T23:59:59+08:00',
				],
			]
			);
		$this->mock_intent( null );
		$this->visit_paynow( $order );
		$this->assertTrue( PendingPaymentWindow::is_waiting( $this->reload( $order ) ) );
		$this->assertStringNotContainsString( self::CODE, $this->thankyou( $this->reload( $order ) ) );

		$this->mock_intent( 'pending_review' );
		$this->visit_paynow( $order );
		$this->assertStringContainsString( self::CODE, $this->thankyou( $this->reload( $order ) ) );
	}

	private function create_submitted_paynow_order(): \WC_Order {
		\putenv( 'API_MODE=mock' );
		ProviderUtils::update_option(
			PaynowSettingsDTO::ID,
			[
				'enabled'     => 'yes',
				'mode'        => 'test',
				'public_key'  => 'pk',
				'private_key' => 'sk',
			]
			);
		$order = $this->create_pending_order( PaynowGateway::ID );
		( new PaynowMetaKeys( $order ) )->update_payment_intent_id( 'pp_1' );
		( new PaynowMetaKeys( $order ) )->update_secret( 'pp_1_st_x' );
		PendingPaymentWindow::open( $order, PaynowGateway::ID, 'pp_1' );
		return $this->reload( $order );
	}

	/** 付款意圖查詢結果；null = 查詢失敗 */
	private function mock_intent( ?string $status ): void {
		\remove_all_filters( 'paynow_mock_retrieve_payment_intent_response' );
		\add_filter(
			'paynow_mock_retrieve_payment_intent_response',
			static function () use ( $status ): array {
				if ( null === $status ) {
					throw new \RuntimeException( '連線逾時' );
				}
				return [
					'status' => 200,
					'type'   => 'success',
					'result' => [
						'id'     => 'pp_1',
						'status' => $status,
						'amount' => 1000,
						'meta'   => [
							'atmInfo' => [
								'bankCode'         => '812',
								'virtualAccountNo' => self::CODE,
								'expiredAt'        => '2099-12-31T23:59:59+08:00',
							],
						],
					],
				];
			}
		);
	}

	private function visit_paynow( \WC_Order $order ): void {
		( new \ReflectionMethod( PaynowGateway::class, 'before_order_received' ) )->invoke( new PaynowGateway(), $this->reload( $order ) );
	}
}
