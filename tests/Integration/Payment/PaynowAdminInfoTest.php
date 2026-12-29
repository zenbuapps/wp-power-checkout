<?php
/**
 * PayNow 後台：繳費資訊顯示、繳費提醒信排程、補查付款意圖的付款方式記錄
 *
 * 查詢回應的形狀取自 PayNow 測試環境實際回應：付款方式在 result.payment.paymentMethod、
 * 交易編號在 result.payment.transactionNo，外層沒有 paymentType / transactionNo。
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Paynow\DTOs\PaynowSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Paynow\Managers\StatusManager;
use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PaymentReminderJob;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * PayNow 後台繳費資訊與補查測試類別
 *
 * @group integration
 * @group paynow
 * @group payment
 */
final class PaynowAdminInfoTest extends TestCase {

	private const INTENT_ID = 'pp_admin_001';

	/** @var array<int, array<string, mixed>> 送往退款 API 的次數記錄 */
	private array $refund_calls = [];

	/** 啟用 paynow（test 模式） */
	protected function configure_dependencies(): void {
		$this->refund_calls = [];
		ProviderUtils::update_option(
			PaynowSettingsDTO::ID,
			[ 'enabled' => 'yes', 'mode' => 'test', 'public_key' => 'pk', 'private_key' => 'sk' ]
		);
		\add_filter(
			'paynow_mock_refund_response',
			function (): array {
				$this->refund_calls[] = [];
				return [ 'status' => 200, 'type' => 'success', 'message' => '', 'result' => [] ];
			}
		);
	}

	/** 還原 */
	public function tear_down(): void {
		\remove_all_filters( 'paynow_mock_refund_response' );
		\remove_all_filters( 'paynow_mock_retrieve_payment_intent_response' );
		\delete_option( ProviderUtils::get_option_name( PaynowSettingsDTO::ID ) );
		parent::tear_down();
	}

	/** @return array<string, mixed> 沙盒實際回應的 ATM 繳費資訊 */
	private static function atm_info( string $expired_at = '2099-12-29T23:59:59+08:00' ): array {
		return [
			'atmInfo' => [
				'bankCode'         => '009',
				'bankName'         => '彰化商業銀行',
				'bankBranchCode'   => '5067',
				'bankBranchName'   => '大同分行',
				'virtualAccountNo' => '95533636300057',
				'expiredAt'        => $expired_at,
			],
		];
	}

	/** @return array<string, mixed> 沙盒實際回應的 ibon 繳費資訊 */
	private static function ibon_info(): array {
		return [
			'convenienceStoreInfo' => [
				'codeType'  => 'ibon',
				'payCodeNo' => 'PNM7110112290000381',
				'expiredAt' => '2099-12-29T23:59:59+08:00',
				'qrCode'    => 'iVBORw0KGgo',
			],
		];
	}

	/** 建立待付款的 PayNow 訂單 */
	private function create_order(): \WC_Order {
		$order = $this->create_wc_order( [ 'status' => 'pending', 'payment_method' => PaynowGateway::ID, 'total' => 100 ] );
		$order->set_currency( 'TWD' );
		$order->save();
		( new PaynowMetaKeys( $order ) )->update_payment_intent_id( self::INTENT_ID );
		return $order;
	}

	/**
	 * 模擬付款意圖查詢回應
	 *
	 * @param string                    $status  付款意圖狀態
	 * @param array<string, mixed>|null $payment payment 物件
	 * @param array<string, mixed>      $meta    meta 物件
	 */
	private function mock_intent( string $status, ?array $payment, array $meta = [] ): void {
		\remove_all_filters( 'paynow_mock_retrieve_payment_intent_response' );
		\add_filter(
			'paynow_mock_retrieve_payment_intent_response',
			static fn (): array => [
				'status' => 200,
				'type'   => 'success',
				'result' => [
					'id'                      => self::INTENT_ID,
					'allowPaymentMethodTypes' => [ 'CreditCard', 'ATM', 'ConvenienceStore' ],
					'amount'                  => 100,
					'status'                  => $status,
					'payment'                 => $payment,
					'meta'                    => $meta,
				],
			]
		);
	}

	/** 執行「補查付款意圖」後重讀訂單 */
	private function query( \WC_Order $order ): \WC_Order {
		PaynowGateway::handle_query_action( $order );
		return \wc_get_order( $order->get_id() );
	}

	/** 後台帳單地址下方輸出 */
	private function render( \WC_Order $order ): string {
		\ob_start();
		( new PaynowGateway() )->render_after_billing_address( $order );
		return (string) \ob_get_clean();
	}

	/** 訂單備註全文 */
	private static function notes( \WC_Order $order ): string {
		return \implode( "\n", \array_map( static fn ( $note ): string => $note->content, \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) ) );
	}

	/** @return array<int, int> 待執行的提醒排程時間 */
	private static function schedules( \WC_Order $order ): array {
		$actions = \as_get_scheduled_actions(
			[ 'hook' => PaymentReminderJob::HOOK, 'args' => [ $order->get_id() ], 'group' => PaymentReminderJob::GROUP, 'status' => \ActionScheduler_Store::STATUS_PENDING ]
		);
		return \array_values( \array_map( static fn ( $action ): int => $action->get_schedule()->get_date()->getTimestamp(), $actions ) );
	}

	/**
	 * 後台顯示 ATM / ibon 中文繳費資訊
	 *
	 * @dataProvider provide_info
	 * @group happy
	 *
	 * @param array<string, mixed> $info     已存的繳費資訊
	 * @param array<int, string>   $expected 應出現的文字
	 */
	public function test_後台顯示繳費資訊( array $info, array $expected ): void {
		$order = $this->create_order();
		( new PaynowMetaKeys( $order ) )->update_payment_info( $info );

		$html = $this->render( $order );

		foreach ( [ 'PayNow 繳費資訊', '付款方式', '繳費期限', '2099-12-29 23:59:59', ...$expected ] as $text ) {
			$this->assertStringContainsString( $text, $html );
		}
		$this->assertDoesNotMatchRegularExpression( '/atmInfo|virtualAccountNo|payCodeNo|codeType|expiredAt/', $html );
		$this->assertSame( $info, ( new PaynowMetaKeys( \wc_get_order( $order->get_id() ) ) )->get_payment_info() );
	}

	/** @return array<string, array{array<string, mixed>, array<int, string>}> */
	public static function provide_info(): array {
		return [
			'ATM'  => [ self::atm_info(), [ 'ATM 虛擬帳號', '銀行代碼', '009', '轉帳帳號', '95533636300057' ] ],
			'ibon' => [ self::ibon_info(), [ '超商代碼', '繳費超商', '7-ELEVEN ibon', '繳費代碼', 'PNM7110112290000381' ] ],
		];
	}

	/**
	 * 未取號、或訂單已改用其他付款方式時不顯示；內容逐欄 escape
	 *
	 * @group security
	 */
	public function test_未取號與其他付款方式不顯示且會escape(): void {
		$order = $this->create_order();
		$this->assertSame( '', $this->render( $order ) );

		$info                                = self::atm_info();
		$info['atmInfo']['virtualAccountNo'] = '<script>1</script>';
		( new PaynowMetaKeys( $order ) )->update_payment_info( $info );
		$this->assertStringNotContainsString( '<script>', $this->render( $order ) );

		$order->set_payment_method( 'bacs' );
		$this->assertSame( '', $this->render( $order ) );
	}

	/**
	 * 取號後於期限前 24 小時排提醒信；重新付款清掉代碼時一併取消
	 *
	 * @group happy
	 */
	public function test_取號後排程提醒信_重新付款時取消(): void {
		$order  = $this->create_order();
		$meta   = new PaynowMetaKeys( $order );
		$expire = \time() + 3 * DAY_IN_SECONDS;

		$meta->update_payment_info( self::atm_info( \gmdate( \DATE_ATOM, $expire ) ) );
		$this->assertSame( [ $expire - DAY_IN_SECONDS ], self::schedules( $order ) );

		$meta->update_payment_info( [] );
		$this->assertSame( [], self::schedules( $order ) );
	}

	/**
	 * 升級前就已存有代碼的舊訂單：後台開啟、補查、重看完成頁都不會補排提醒信
	 *
	 * @group edge
	 */
	public function test_既有取號訂單不補排提醒信(): void {
		$order = $this->create_order();
		$order->update_meta_data( PaynowMetaKeys::PAYMENT_INFO, self::atm_info() );
		$order->save();
		$this->mock_intent( 'pending_review', [ 'paymentMethod' => 'ATM' ], self::atm_info( '2099-12-31T23:59:59+08:00' ) );

		$this->render( $order );
		$order = $this->query( $order );

		$this->assertSame( [], self::schedules( $order ) );
		$this->assertSame( self::atm_info(), ( new PaynowMetaKeys( $order ) )->get_payment_info() );
	}

	/**
	 * 待繳通知不可蓋掉已取得的帳號
	 *
	 * @group edge
	 */
	public function test_待繳通知不蓋掉已取得的帳號(): void {
		$order = $this->create_order();
		( new PaynowMetaKeys( $order ) )->update_payment_info( self::atm_info() );

		( new StatusManager(
			[ 'Status' => 'Pending', 'PaymentType' => 'ATM', 'PaymentIntentId' => self::INTENT_ID, 'Meta' => [ 'BankCode' => '009' ] ],
			$order
		) )->update_order_status();

		$this->assertSame( self::atm_info(), ( new PaynowMetaKeys( $order ) )->get_payment_info() );
		$this->assertCount( 1, self::schedules( $order ) );
	}

	/**
	 * 已取號未繳費時補查：寫入繳費資訊（不含圖檔）、不改訂單狀態
	 *
	 * @group happy
	 */
	public function test_補查已取號訂單時寫入繳費資訊(): void {
		$order = $this->create_order();
		$this->mock_intent( 'pending_review', [ 'paymentMethod' => 'ConvenienceStore', 'transactionNo' => '1' ], self::ibon_info() );

		$order = $this->query( $order );

		$this->assertSame( 'pending', $order->get_status() );
		$this->assertStringContainsString( 'PNM7110112290000381', $this->render( $order ) );
		$this->assertArrayNotHasKey( 'qrCode', ( new PaynowMetaKeys( $order ) )->get_payment_info()['convenienceStoreInfo'] );
		$this->assertStringContainsString( '付款方式：超商代碼', self::notes( $order ) );
	}

	/**
	 * 補查補單：記 PayNow 回傳的付款方式與交易編號，退款依付款方式放行或擋下
	 *
	 * @dataProvider provide_method
	 * @group happy
	 *
	 * @param string $method     payment.paymentMethod
	 * @param bool   $refundable 是否可從網站退款
	 */
	public function test_補查依實際付款方式記錄( string $method, bool $refundable ): void {
		$order = $this->create_order();
		$this->mock_intent( 'success', [ 'paymentMethod' => $method, 'transactionNo' => '6400002612275380336' ] );

		$order = $this->query( $order );

		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( '6400002612275380336', $order->get_transaction_id() );
		$this->assertSame( $method, ( new PaynowMetaKeys( $order ) )->get_payment_detail()['PaymentType'] );
		$result = ( new PaynowGateway() )->process_refund( $order->get_id(), 100.0 );
		$refundable ? $this->assertTrue( $result ) : $this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringNotContainsString( '無法辨識', self::notes( $order ) );
	}

	/** @return array<string, array{string, bool}> */
	public static function provide_method(): array {
		return [
			'信用卡'      => [ 'CreditCard', true ],
			'信用卡分期'    => [ 'CreditCardInstallment', true ],
			'ATM'      => [ 'ATM', true ],
			'超商代碼'     => [ 'ConvenienceStore', false ],
			'LINE Pay' => [ 'LINEPayOnline', false ],
		];
	}

	/**
	 * 補查補單的 ATM 訂單沒填銀行資料就退款：擋下、不送出請求、不留退款紀錄
	 *
	 * @group error
	 */
	public function test_補查的ATM訂單退款仍要求銀行資料(): void {
		$order = $this->create_order();
		$this->mock_intent( 'success', [ 'paymentMethod' => 'ATM', 'transactionNo' => '1' ] );
		$order = $this->query( $order );

		$refund = \wc_create_refund( [ 'order_id' => $order->get_id(), 'amount' => 100, 'refund_payment' => false ] );
		$refund->set_refunded_payment( true );
		$refund->save();
		( new PaynowGateway() )->process_gateway_refund( $order->get_id(), $refund->get_id() );

		$this->assertSame( [], $this->refund_calls );
		$this->assertStringContainsString( '銀行', self::notes( $order ) );
		$this->assertSame( [], \wc_get_order( $order->get_id() )->get_refunds() );
	}

	/**
	 * 付款方式沒回傳或不認得：照常入帳，但不記成信用卡、不開放退款並留備註
	 *
	 * @dataProvider provide_unknown
	 * @group error
	 *
	 * @param array<string, mixed>|null $payment  payment 物件
	 * @param string                    $recorded 應記錄的付款方式
	 */
	public function test_補查辨識不出付款方式時不猜信用卡( ?array $payment, string $recorded ): void {
		$order = $this->create_order();
		$this->mock_intent( 'success', $payment );

		$order = $this->query( $order );

		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( $recorded, ( new PaynowMetaKeys( $order ) )->get_payment_detail()['PaymentType'] );
		$this->assertInstanceOf( \WP_Error::class, ( new PaynowGateway() )->process_refund( $order->get_id(), 100.0 ) );
		$this->assertStringContainsString( '無法辨識 PayNow 回傳的付款方式', self::notes( $order ) );
	}

	/** @return array<string, array{array<string, mixed>|null, string}> */
	public static function provide_unknown(): array {
		return [
			'沒有 payment' => [ null, '' ],
			'缺付款方式'      => [ [ 'transactionNo' => '1' ], '' ],
			'格式不對'       => [ [ 'paymentMethod' => [ 'x' ], 'transactionNo' => [ 'x' ] ], '' ],
			'新的付款方式'     => [ [ 'paymentMethod' => 'NewPay' ], 'NewPay' ],
		];
	}

	/**
	 * 已入帳的舊訂單（可能記錯成信用卡）補查時不改寫紀錄，備註列出實際付款方式供比對
	 *
	 * @group edge
	 */
	public function test_已入帳的舊訂單不改寫(): void {
		$order  = $this->create_order();
		$detail = [ 'Status' => 'Success', 'Amount' => 100, 'PaymentIntentId' => self::INTENT_ID, 'PaymentType' => 'CreditCard', 'TransactionNo' => '' ];
		( new PaynowMetaKeys( $order ) )->update_payment_detail( $detail );
		$order->update_status( 'processing' );
		$this->mock_intent( 'success', [ 'paymentMethod' => 'ATM', 'transactionNo' => '1' ], self::atm_info() );

		$order = $this->query( $order );

		$this->assertSame( $detail, ( new PaynowMetaKeys( $order ) )->get_payment_detail() );
		$this->assertStringContainsString( '付款方式：ATM 虛擬帳號', self::notes( $order ) );
	}
}
