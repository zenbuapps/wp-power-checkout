<?php
/**
 * 站內付付款區文字（綠界 / PAYUNi / PayNow / SHOPLINE 共用）整合測試（issue #158 #159 #160 #161）
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Enums\EcpayPaymentMethod;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Domains\Payment\Ecpg\Services\EcpgGateway;
use J7\PowerCheckout\Domains\Payment\Ecpg\Shared\Helpers\EcpgMetaKeys;
use J7\PowerCheckout\Domains\Payment\Paynow\Managers\StatusManager;
use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowMetaKeys;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Services\PayuniUniEmbedGateway;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Helpers\PayuniUniEmbedMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Abstracts\AbstractPaymentGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\EmbeddedPaymentPanel;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Services\EmbeddedGateway;
use J7\PowerCheckout\Domains\Settings\Services\SettingTabService;
use Tests\Integration\Payment\Doubles\SlpEmbeddedTestTrait;
use Tests\Integration\TestCase;

/**
 * 站內付付款區文字測試類別
 *
 * @group integration
 * @group payment
 */
final class EmbeddedPaymentPanelTest extends TestCase {
	use SlpEmbeddedTestTrait;

	/** 每個測試前：TWD、SHOPLINE test 模式 */
	protected function configure_dependencies(): void {
		$this->setup_slp_embedded();
	}

	/** 清理 */
	public function tear_down(): void {
		\remove_all_filters( 'paynow_mock_retrieve_payment_intent_response' );
		\remove_all_filters( 'paynow_mock_retrieve_exception' );
		\remove_all_filters( 'pre_http_request' );
		unset( $_GET['key'] );
		\WC()->session?->set( 'customer', null );
		\wp_set_current_user( 0 );
		$this->reset_slp_embedded_http();
		\wp_deregister_script( SettingTabService::$handle );
		parent::tear_down();
	}

	/**
	 * 金額為後端格式化後的純文字，不含 HTML 標籤與 entity
	 *
	 * @group happy
	 */
	public function test_應付金額為純文字(): void {
		\update_option( 'woocommerce_price_num_decimals', 0 );
		$order = $this->create_embedded_order( EcpgGateway::ID );
		$order->set_total( '1234' );
		$order->save();
		SettingTabService::enqueue_vue_app();

		EmbeddedPaymentPanel::localize_amount( $order->get_id() );
		EmbeddedPaymentPanel::localize_amount( $order->get_id() );

		$amount = $this->get_localized( 'power_checkout_embedded_payment_amount' )['text'] ?? '';
		$this->assertSame( '應付金額：NT$1,234', $amount );
		$this->assertSame( 1, \substr_count( (string) \wp_scripts()->get_data( SettingTabService::$handle, 'data' ), 'embedded_payment_amount' ) );
	}

	/**
	 * 四家 × 傳統 / 區塊完成頁：未驗證 Email 的訪客、未登入的會員訂單，頁面與前端資料都沒有金額；驗證後才有
	 *
	 * 走 WooCommerce 實際的完成頁，不模擬它的判斷。
	 *
	 * @dataProvider provide_pages
	 * @group security
	 *
	 * @param class-string<AbstractPaymentGateway> $gateway_class gateway
	 * @param string                               $data_name     localize 物件名稱
	 * @param bool                                 $is_block      是否為區塊完成頁
	 */
	public function test_未驗證時不輸出金額( string $gateway_class, string $data_name, bool $is_block ): void {
		$gateway = new $gateway_class();
		$order   = $this->create_unverified_order( $gateway->id );

		// 訪客未驗證
		$data = $this->render_order_received( $gateway, $order, $data_name );
		$html = $this->render_wc_page( $order, $is_block );
		$this->assertNotNull( $data, '付款元件照舊顯示' );
		$this->assertStringContainsString( 'woocommerce-verify-email', $html );
		$this->assert_no_order_data( $html, '1,000' );
		$this->assertArrayNotHasKey( 'amount', $data['panel'] );

		// 會員訂單、未登入
		$user_id = self::factory()->user->create();
		$order->set_customer_id( $user_id );
		$order->save();
		\wp_deregister_script( SettingTabService::$handle );
		$this->render_order_received( $gateway, $order, $data_name );
		$this->assert_no_order_data( $this->render_wc_page( $order, $is_block ), '1,000' );

		// 會員登入後
		\wp_set_current_user( $user_id );
		$this->render_wc_page( $order, $is_block );
		$this->assertSame( '應付金額：NT$1,000', $this->get_localized( 'power_checkout_embedded_payment_amount' )['text'] ?? '' );

		// 剛下單的訪客（WooCommerce 的免驗證期間）
		\wp_set_current_user( 0 );
		$order->set_customer_id( 0 );
		$order->set_date_created( \time() );
		$order->save();
		\wp_deregister_script( SettingTabService::$handle );
		$this->render_order_received( $gateway, $order, $data_name );
		$this->render_wc_page( $order, $is_block );
		$this->assertSame( '應付金額：NT$1,000', $this->get_localized( 'power_checkout_embedded_payment_amount' )['text'] ?? '' );
	}

	/** @return array<string, array{class-string<AbstractPaymentGateway>, string, bool}> */
	public static function provide_pages(): array {
		$pages = [];
		foreach ( self::provide_gateways() as $name => [ $gateway_class, $data_name ] ) {
			$pages[ "{$name}｜傳統" ] = [ $gateway_class, $data_name, false ];
			$pages[ "{$name}｜區塊" ] = [ $gateway_class, $data_name, true ];
		}
		return $pages;
	}

	/**
	 * PayNow / 綠界取號後：未驗證的訪客看不到銀行帳號與期限，驗證後才列出
	 *
	 * @dataProvider provide_code_pages
	 * @group security
	 *
	 * @param class-string<AbstractPaymentGateway> $gateway_class gateway
	 * @param string                               $data_name     localize 物件名稱
	 * @param bool                                 $is_block      是否為區塊完成頁
	 */
	public function test_未驗證時不顯示取號資訊( string $gateway_class, string $data_name, bool $is_block ): void {
		$gateway = new $gateway_class();
		$order   = $this->create_unverified_order( $gateway->id );
		if ( EcpgGateway::ID === $gateway->id ) {
			( new EcpgMetaKeys( $order ) )->update_payment( EcpayPaymentMethod::ATM );
			( new EcpayMetaKeys( $order ) )->update_payment_info(
				[
					'ATMInfo' => [
						'BankCode'   => '822',
						'vAccount'   => '95533636300015',
						'ExpireDate' => '2099/12/29',
					],
				]
			);
			EcpgGateway::delete_ecpg_token( $order ); // 取號成功時會清掉 Token
		} else {
			$this->mock_paynow_intent( 'pending_review', self::provide_paynow_codes()['ATM'][0] );
		}
		\remove_all_actions( 'woocommerce_thankyou_' . $gateway->id );
		\add_action( 'woocommerce_thankyou_' . $gateway->id, [ $gateway_class, 'render_pending_payment_notice' ] );

		$this->assertNull( $this->render_order_received( $gateway, $order, $data_name ) );
		$html = $this->render_wc_page( $order, $is_block );
		$this->assertStringContainsString( 'woocommerce-verify-email', $html );
		foreach ( [ '95533636300015', '2099', '1,000' ] as $secret ) {
			$this->assert_no_order_data( $html, $secret );
		}

		$order = \wc_get_order( $order->get_id() );
		$order->set_date_created( \time() );
		$order->save();
		$this->assertStringContainsString( '95533636300015', $this->render_wc_page( $order, $is_block ) );
	}

	/** @return array<string, array{class-string<AbstractPaymentGateway>, string, bool}> */
	public static function provide_code_pages(): array {
		return \array_filter(
			self::provide_pages(),
			static fn ( array $page ): bool => \in_array( $page[0], [ EcpgGateway::class, PaynowGateway::class ], true )
		);
	}

	/**
	 * 四家：待付款有付款區文字；已付款不輸出任何付款資料
	 *
	 * @dataProvider provide_gateways
	 * @group happy
	 *
	 * @param class-string<AbstractPaymentGateway> $gateway_class gateway
	 * @param string                               $data_name     localize 物件名稱
	 */
	public function test_待付款才輸出付款區文字( string $gateway_class, string $data_name ): void {
		$gateway = new $gateway_class();
		$order   = $this->create_wc_order();
		$order->set_payment_method( $gateway->id );
		$order->set_currency( 'TWD' );
		$order->set_total( '1000' );
		$order->update_meta_data( '_pc_ecpay_ecpg_token', 'token' );
		$order->save();
		( new PayuniUniEmbedMetaKeys( $order ) )->update_sdk_token( 'token' );
		( new PaynowMetaKeys( $order ) )->update_secret( 'secret' );

		$data = $this->render_order_received( $gateway, $order, $data_name );
		$this->assertNotNull( $data );
		$this->assertSame( '請完成付款', $data['panel']['title'] );
		$this->assertNotSame( '', $data['panel']['hint'] );

		\wp_deregister_script( SettingTabService::$handle );
		$order->update_status( 'processing' );
		$this->assertNull( $this->render_order_received( $gateway, $order, $data_name ) );
	}

	/** @return array<string, array{class-string<AbstractPaymentGateway>, string}> */
	public static function provide_gateways(): array {
		return [
			'綠界站內付'    => [ EcpgGateway::class, 'power_checkout_ecpg_data' ],
			'PAYUNi'   => [ PayuniUniEmbedGateway::class, 'power_checkout_payuni_uni_data' ],
			'PayNow'   => [ PaynowGateway::class, 'power_checkout_paynow_data' ],
			'SHOPLINE' => [ EmbeddedGateway::class, 'power_checkout_slp_embedded_data' ],
		];
	}

	/**
	 * 綠界：有 Token 就顯示付款區（指定 ATM 時由付款區取號）；取號後 Token 已清除，改列繳費資訊
	 *
	 * @group edge
	 */
	public function test_綠界取號前顯示付款區_取號後列繳費資訊(): void {
		$order = $this->create_embedded_order( EcpgGateway::ID );
		( new EcpgMetaKeys( $order ) )->update_payment( EcpayPaymentMethod::ATM );

		// 取 Token 失敗：沒有號碼可列，只提供「前往付款」
		$this->assertNull( $this->render_order_received( new EcpgGateway(), $order, 'power_checkout_ecpg_data' ) );
		$html = $this->render_notice( EcpgGateway::class, $order );
		$this->assertStringNotContainsString( '繳費資訊', $html );
		$this->assertStringContainsString( '前往付款', $html );

		$order->update_meta_data( '_pc_ecpay_ecpg_token', 'token' );
		$order->save();
		$data = $this->render_order_received( new EcpgGateway(), $order, 'power_checkout_ecpg_data' );
		$this->assertNotNull( $data );
		$this->assertStringNotContainsString( '信用卡', $data['panel']['hint'] );
		$this->assertSame( '', $this->render_notice( EcpgGateway::class, $order ) );

		// 已取號
		EcpgGateway::delete_ecpg_token( $order );
		( new EcpayMetaKeys( $order ) )->update_payment_info(
			[
				'ATMInfo' => [
					'BankCode'   => '822',
					'vAccount'   => '9103522175887271',
					'ExpireDate' => '2099/12/31',
				],
			]
		);
		$this->assertStringContainsString( '9103522175887271', $this->render_notice( EcpgGateway::class, $order ) );
	}

	/**
	 * PayNow：完成頁向 PayNow 查到已取號 → 不顯示付款元件，列出帳號與台灣時間期限，且不存 QR code 圖檔
	 *
	 * @dataProvider provide_paynow_codes
	 * @group happy
	 *
	 * @param array<string, mixed> $meta     付款意圖的 meta
	 * @param array<int, string>   $expected 頁面應出現的文字
	 */
	public function test_PayNow取號後顯示繳費資訊( array $meta, array $expected ): void {
		$order = $this->create_embedded_order( PaynowGateway::ID );
		$this->mock_paynow_intent( 'pending_review', $meta );

		$this->assertNull( $this->render_order_received( new PaynowGateway(), $order, 'power_checkout_paynow_data' ) );

		$html = $this->render_notice( PaynowGateway::class, $order );
		foreach ( $expected as $text ) {
			$this->assertStringContainsString( $text, $html );
		}
		$this->assertArrayNotHasKey( 'qrCode', ( new PaynowMetaKeys( $order ) )->get_payment_info()['convenienceStoreInfo'] ?? [] );
	}

	/** @return array<string, array{array<string, mixed>, array<int, string>}> */
	public static function provide_paynow_codes(): array {
		return [
			'ATM'  => [
				[
					'atmInfo'              => [
						'bankCode'         => '009',
						'virtualAccountNo' => '95533636300015',
						'expiredAt'        => '2099-12-29T15:59:59+00:00',
					],
					'convenienceStoreInfo' => null,
				],
				[ 'ATM 虛擬帳號', '009', '95533636300015', '2099-12-29 23:59:59', '前往付款' ],
			],
			'ibon' => [
				[
					'atmInfo'              => null,
					'convenienceStoreInfo' => [
						'codeType'  => 'ibon',
						'payCodeNo' => 'PNM7110163630000180',
						'expiredAt' => '2099-12-29T23:59:59+08:00',
						'qrCode'    => 'aaaa',
					],
				],
				[ '超商代碼', '7-ELEVEN ibon', 'PNM7110163630000180', '2099-12-29 23:59:59' ],
			],
		];
	}

	/**
	 * PayNow：尚未送出或查詢失敗照舊顯示付款元件；已送出刷卡只顯示「付款確認中」
	 *
	 * @group edge
	 */
	public function test_PayNow依付款意圖狀態顯示付款元件或確認中(): void {
		$order = $this->create_embedded_order( PaynowGateway::ID );
		foreach ( [
			'draft'          => 'no',
			'canceled'       => 'no',
			'pending_review' => 'yes',
			'success'        => 'yes',
		] as $status => $awaiting ) {
			$this->mock_paynow_intent( $status, [ 'atmInfo' => null ] );
			$data = $this->render_order_received( new PaynowGateway(), $order, 'power_checkout_paynow_data' );
			$this->assertSame( $awaiting, $data['awaiting_confirmation'] ?? null, $status );
			\wp_deregister_script( SettingTabService::$handle );
		}

		// 查詢失敗：送出過的繼續等，沒送出過的照舊顯示付款元件
		\add_filter( 'paynow_mock_retrieve_exception', '__return_true' );
		$data = $this->render_order_received( new PaynowGateway(), $order, 'power_checkout_paynow_data' );
		$this->assertSame( 'yes', $data['awaiting_confirmation'] ?? null );
		\wp_deregister_script( SettingTabService::$handle );

		$order = $this->create_embedded_order( PaynowGateway::ID );
		$data  = $this->render_order_received( new PaynowGateway(), $order, 'power_checkout_paynow_data' );
		$this->assertSame( 'no', $data['awaiting_confirmation'] ?? null );
		$this->assertSame( '', $this->render_notice( PaynowGateway::class, $order ) );
	}

	/**
	 * PayNow：取號後重新付款換新的付款意圖與編號；舊代碼仍能結算，之後再收到新的一筆只留備註
	 *
	 * @group edge
	 */
	public function test_PayNow取號後重新付款_舊代碼仍能結算(): void {
		$order = $this->create_embedded_order( PaynowGateway::ID );
		$meta  = new PaynowMetaKeys( $order );
		$meta->update_trade_no( "PCN{$order->get_id()}" );
		$meta->update_payment_info( [ 'atmInfo' => [ 'virtualAccountNo' => '95533636300015' ] ] );

		$sent = [];
		\add_filter(
			'pre_http_request',
			static function ( $pre, array $args ) use ( &$sent ): array {
				$sent[] = \json_decode( (string) $args['body'], true )['paymentNo'] ?? '';
				return [
					'headers'  => [],
					'body'     => '{"status":200,"type":"success","result":{"id":"pp_new","secret":"pp_new_st","status":"draft"}}',
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'cookies'  => [],
				];
			},
			10,
			2
		);
		$this->assertSame( 'success', ( new PaynowGateway() )->process_payment( $order->get_id() )['result'] );

		$order = \wc_get_order( $order->get_id() );
		$meta  = new PaynowMetaKeys( $order );
		$this->assertCount( 1, $sent );
		$this->assertMatchesRegularExpression( "/^PCN{$order->get_id()}_\\d+$/", $sent[0] );
		$this->assertSame( [ 'pp_new', 'pp_new_st', [] ], [ $meta->get_payment_intent_id(), $meta->get_secret(), $meta->get_payment_info() ] );

		// 舊意圖遲到的待繳通知不可蓋掉目前狀態
		$notify = [
			'Status'          => 'WaitForPayment',
			'PaymentIntentId' => 'pp_old',
			'PaymentType'     => 'ATM',
			'Amount'          => '1000',
		];
		( new StatusManager( $notify, $order ) )->update_order_status();
		$this->assertSame( [], $meta->get_payment_info() );

		// 舊代碼收到款項：反查得到訂單並結算，退款 / 查詢改用實際付款的意圖
		$found = PaynowMetaKeys::get_order_by_payment_intent_id( 'pp_old' );
		$this->assertSame( $order->get_id(), $found?->get_id() );
		( new StatusManager( \array_merge( $notify, [ 'Status' => 'Success' ] ), $found ) )->update_order_status();
		$order = \wc_get_order( $order->get_id() );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( 'pp_old', ( new PaynowMetaKeys( $order ) )->get_payment_intent_id() );
		$this->assertSame( $order->get_id(), PaynowMetaKeys::get_order_by_payment_intent_id( 'pp_new' )?->get_id() );
	}

	/**
	 * 建立待付款的站內付訂單（PayNow 另寫入付款意圖）
	 *
	 * @param string $gateway_id gateway id
	 * @return \WC_Order
	 */
	private function create_embedded_order( string $gateway_id ): \WC_Order {
		$order = $this->create_wc_order();
		$order->set_payment_method( $gateway_id );
		$order->set_currency( 'TWD' );
		$order->set_total( '1000' );
		$order->save();
		if ( PaynowGateway::ID === $gateway_id ) {
			$meta = new PaynowMetaKeys( $order );
			$meta->update_payment_intent_id( 'pp_old' );
			$meta->update_secret( 'pp_old_st' );
		}
		return $order;
	}

	/**
	 * 建立一小時前的訪客訂單：超過 WooCommerce 免驗證期間，開啟完成頁需要驗證 Email
	 *
	 * @param string $gateway_id gateway id
	 * @return \WC_Order
	 */
	private function create_unverified_order( string $gateway_id ): \WC_Order {
		\update_option( 'woocommerce_price_num_decimals', 0 );
		$order = $this->create_embedded_order( $gateway_id );
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_date_created( \time() - HOUR_IN_SECONDS );
		$order->update_meta_data( '_pc_ecpay_ecpg_token', 'token' );
		$order->save();
		( new PayuniUniEmbedMetaKeys( $order ) )->update_sdk_token( 'token' );
		return $order;
	}

	/**
	 * 渲染 WooCommerce 實際的訂單完成頁（傳統短代碼或區塊）
	 *
	 * @param \WC_Order $order    訂單
	 * @param bool      $is_block 是否為區塊完成頁
	 * @return string HTML
	 */
	private function render_wc_page( \WC_Order $order, bool $is_block ): string {
		global $wp;
		$_GET['key'] = $order->get_order_key();
		if ( $is_block ) {
			\set_query_var( 'order-received', (string) $order->get_id() );
			$html = \do_blocks( '<!-- wp:woocommerce/order-confirmation-status /--><!-- wp:woocommerce/order-confirmation-additional-information /-->' );
			\set_query_var( 'order-received', '' );
			return $html;
		}
		$wp->query_vars['order-received'] = (string) $order->get_id();
		\ob_start();
		\WC_Shortcode_Checkout::output( [] );
		unset( $wp->query_vars['order-received'] );
		return (string) \ob_get_clean();
	}

	/**
	 * 頁面 HTML 與前端資料都不含指定的訂單資料
	 *
	 * @param string $html   頁面 HTML
	 * @param string $secret 不應出現的文字
	 */
	private function assert_no_order_data( string $html, string $secret ): void {
		$this->assertStringNotContainsString( $secret, $html );
		$this->assertStringNotContainsString( $secret, (string) \wp_scripts()->get_data( SettingTabService::$handle, 'data' ) );
		$this->assertNull( $this->get_localized( 'power_checkout_embedded_payment_amount' ) );
	}

	/**
	 * 模擬 PayNow 查詢付款意圖的回應
	 *
	 * @param string               $status 付款意圖狀態
	 * @param array<string, mixed> $meta   付款意圖的 meta
	 */
	private function mock_paynow_intent( string $status, array $meta ): void {
		\remove_all_filters( 'paynow_mock_retrieve_payment_intent_response' );
		\add_filter(
			'paynow_mock_retrieve_payment_intent_response',
			static fn (): array => [
				'status' => 200,
				'type'   => 'success',
				'result' => [
					'status' => $status,
					'meta'   => $meta,
				],
			]
		);
	}

	/**
	 * 取得完成頁繳費資訊 / 前往付款的輸出
	 *
	 * @param class-string $gateway_class gateway
	 * @param \WC_Order    $order         訂單
	 * @return string
	 */
	private function render_notice( string $gateway_class, \WC_Order $order ): string {
		\ob_start();
		$gateway_class::render_pending_payment_notice( $order->get_id() );
		return (string) \ob_get_clean();
	}

	/**
	 * 走 before_page_render（含 order_key 與 needs_payment 檢查），取出 localize 的資料
	 *
	 * @param AbstractPaymentGateway $gateway   gateway
	 * @param \WC_Order              $order     訂單
	 * @param string                 $data_name localize 物件名稱
	 * @return array<string, mixed>|null 沒有輸出回 null
	 */
	private function render_order_received( AbstractPaymentGateway $gateway, \WC_Order $order, string $data_name ): ?array {
		global $wp;
		$wp->query_vars['order-received'] = (string) $order->get_id();
		$_GET['key']                      = $order->get_order_key();
		\wc_load_cart();
		$gateway->before_page_render();
		unset( $wp->query_vars['order-received'] );
		return $this->get_localized( $data_name );
	}

	/**
	 * 取出前端 bundle 上的 localize 資料
	 *
	 * @param string $data_name localize 物件名稱
	 * @return array<string, mixed>|null 沒有輸出回 null
	 */
	private function get_localized( string $data_name ): ?array {
		$inline = \wp_scripts()->get_data( SettingTabService::$handle, 'data' );
		if ( ! \is_string( $inline ) || 1 !== \preg_match( '/var ' . $data_name . ' = (\{.*\});/', $inline, $matches ) ) {
			return null;
		}
		return \json_decode( $matches[1], true );
	}
}
