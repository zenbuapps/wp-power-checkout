<?php

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Paynow\DTOs\PaynowSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Paynow\Http\PaynowCallback;
use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * PayNow 上一筆付款結果未定時，不可改用別家付款
 *
 * @group integration
 * @group paynow
 * @group payment
 */
final class PaynowPendingPaymentTest extends TestCase {
	use PendingPaymentTestTrait;

	private const PRIVATE_KEY = 'test_private_key_pending';

	private const INTENT_ID = 'pp_pending_001';

	/** @var array<string, mixed>|null 付款意圖查詢結果；null = 查詢失敗 */
	private ?array $intent = null;

	/** @var int 查詢次數 */
	private int $query_count = 0;

	protected function configure_dependencies(): void {
		\putenv( 'API_MODE=mock' );
		ProviderUtils::update_option(
			PaynowSettingsDTO::ID,
			[
				'enabled'     => 'yes',
				'mode'        => 'test',
				'public_key'  => 'test_public_key',
				'private_key' => self::PRIVATE_KEY,
			]
		);
		\add_filter(
			'paynow_mock_retrieve_payment_intent_response',
			function (): array {
				++$this->query_count;
				if ( null === $this->intent ) {
					throw new \RuntimeException( '連線逾時' );
				}
				return [
					'status' => 200,
					'type'   => 'success',
					'result' => $this->intent,
				];
			}
		);
	}

	public function tear_down(): void {
		\putenv( 'API_MODE' );
		\remove_all_filters( 'paynow_mock_retrieve_payment_intent_response' );
		\delete_option( ProviderUtils::get_option_name( PaynowSettingsDTO::ID ) );
		parent::tear_down();
	}

	private function create_order( ?string $status ): \WC_Order {
		$order = $this->create_pending_order( PaynowGateway::ID );
		( new PaynowMetaKeys( $order ) )->update_payment_intent_id( self::INTENT_ID );
		$this->set_intent( $status );
		return $order;
	}

	/** @param array<string, mixed> $extra 其他欄位 */
	private function set_intent( ?string $status, array $extra = [] ): void {
		$this->intent = null === $status ? null : [
			'id'     => self::INTENT_ID,
			'status' => $status,
			'amount' => 1000,
			...$extra,
		];
	}

	private function notify( string $intent_id = self::INTENT_ID ): void {
		$body = (string) \wp_json_encode(
			[
				'Status'          => 'Success',
				'Amount'          => '1000',
				'PaymentIntentId' => $intent_id,
				'PaymentType'     => 'CreditCard',
				'TransactionNo'   => 'TX1',
			]
		);
		PaynowCallback::instance()->handle_notify( $body, \strtoupper( \hash_hmac( 'sha256', $body, self::PRIVATE_KEY ) ) );
	}

	/**
	 * @group security
	 * @dataProvider provide_undecided_status
	 */
	public function test_結果未定_不可改用別家( ?string $status ): void {
		$order = $this->create_order( $status );
		$this->assert_blocked( $order );
		$this->assertSame( '', $this->switch_method( $order, PaynowGateway::ID ), '繼續用 PayNow 不由這裡擋' );
	}

	/** @return array<string, array{string|null}> */
	public static function provide_undecided_status(): array {
		return [
			'3D 驗證中' => [ 'pending_review' ],
			'處理中'    => [ 'processing' ],
			'未知狀態'   => [ 'something_new' ],
			'查詢失敗'   => [ null ],
		];
	}

	/**
	 * @group happy
	 * @dataProvider provide_not_paid_status
	 */
	public function test_沒有送出或已取消_可改用別家( string $status ): void {
		$this->assert_allowed( $this->create_order( $status ) );
	}

	/** @return array<string, array{string}> */
	public static function provide_not_paid_status(): array {
		return [
			'只開過付款畫面' => [ 'draft' ],
			'已取消'     => [ 'canceled' ],
		];
	}

	/** @group happy */
	public function test_已取號還沒繳費_可改用別家(): void {
		$order = $this->create_order( null );
		$this->set_intent(
			'pending_review',
			[
				'meta' => [
					'atmInfo' => [
						'bankCode'   => '812',
						'vAccount'   => '9103522850',
						'expireDate' => '2099-12-31',
					],
				],
			]
			);
		$this->assert_allowed( $order );
	}

	/** @group happy */
	public function test_等待三十分鐘後放行(): void {
		$order = $this->create_order( 'pending_review' );
		$this->assert_blocked( $order );
		$this->travel( $order, PendingPaymentWindow::WAIT - 60 );
		$this->assert_blocked( $order );
		$this->travel( $order, 65 );
		$this->assert_allowed( $order );
	}

	/** @group happy */
	public function test_商家手動放行(): void {
		$order = $this->create_order( 'pending_review' );
		$this->assert_blocked( $order );
		$this->release( $order );
		$this->assert_allowed( $order );
		$this->assertArrayHasKey( PaynowGateway::ACTION_QUERY, PaynowGateway::add_order_actions( [], $this->reload( $order ) ), '改用別家後仍可查詢 PayNow' );
	}

	/** @group security */
	public function test_查到已付款_直接入帳並改回PayNow(): void {
		$order = $this->create_order( 'success' );
		$order->set_payment_method( 'bacs' ); // 區塊版在選付款方式時就會寫入
		$order->save();

		$response = $this->store_api_pay( $order );
		$this->assertSame( 400, $response->get_status() );
		$fresh = $this->reload( $order );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( PaynowGateway::ID, $fresh->get_payment_method() );
		$this->assertStringContainsString( '已經收到付款', $response->get_data()['message'] );
	}

	/** @group security */
	public function test_查到已付款但金額不符_不入帳也不放行(): void {
		$order = $this->create_order( null );
		$this->set_intent( 'success', [ 'amount' => 1 ] );
		$this->assert_blocked( $order );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
	}

	/** @group security */
	public function test_改用別家付款後_PayNow才收到款項_留一次備註(): void {
		$order = $this->create_order( 'draft' );
		$order->set_payment_method( 'bacs' );
		$order->payment_complete( 'OTHER1' );

		$this->notify();
		$this->notify();
		$fresh = $this->reload( $order );
		$this->assertSame( 'OTHER1', $fresh->get_transaction_id() );
		$this->assertSame( 1, $this->count_notes( $order, '疑似重複付款' ) );
	}

	/** @group happy */
	public function test_PayNow自己的通知重送_不留重複付款備註(): void {
		$order = $this->create_order( 'draft' );
		$this->notify();
		$this->notify();
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
		$this->assertSame( 0, $this->count_notes( $order, '疑似重複付款' ) );
	}

	/** @group security */
	public function test_已改選別家但還沒付款_PayNow收到款項時入帳並改回付款方式(): void {
		$order = $this->create_order( 'draft' );
		$order->set_payment_method( 'bacs' );
		$order->update_status( 'on-hold' );
		$this->notify();
		$fresh = $this->reload( $order );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( PaynowGateway::ID, $fresh->get_payment_method() );
	}

	/** @group happy */
	public function test_沒用過PayNow的訂單_不查詢也不受影響(): void {
		$order = $this->create_pending_order( 'cheque' );
		$this->assert_allowed( $order );
		$this->assertSame( 0, $this->query_count );
	}
}
