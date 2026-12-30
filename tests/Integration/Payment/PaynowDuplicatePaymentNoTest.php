<?php

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Paynow\DTOs\PaynowSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Paynow\Http\PaynowCallback;
use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowMetaKeys;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * PayNow 說付款編號已用過（兩個網站共用金鑰、網站重裝）時，換新編號再建立一次
 *
 * 模擬的平台和沙盒實測相同：編號重複回 HTTP 400「PaymentNo already exists.」，不能用編號查詢付款意圖。
 *
 * @group integration
 * @group paynow
 * @group payment
 */
final class PaynowDuplicatePaymentNoTest extends TestCase {
	use PendingPaymentTestTrait;

	private const PRIVATE_KEY = 'test_private_key_duplicate';

	/** @var array<string, string> 平台上已存在的付款編號 => 付款意圖（不是我們這次建立的為 'other'） */
	private array $platform = [];

	/** @var array<int, string> 依序送出的付款編號 */
	private array $sent = [];

	/** @var array<int, mixed> 接下來幾次建立要改用的回應；callable 會收到付款編號 */
	private array $next = [];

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
		\add_filter( 'pre_http_request', [ $this, 'answer' ], 10, 3 );
	}

	public function tear_down(): void {
		\putenv( 'API_MODE' );
		\remove_filter( 'pre_http_request', [ $this, 'answer' ], 10 );
		\delete_option( ProviderUtils::get_option_name( PaynowSettingsDTO::ID ) );
		\wc_clear_notices();
		parent::tear_down();
	}

	/** @param array<string, mixed> $args 請求 */
	public function answer( mixed $pre, array $args, string $url ): mixed {
		if ( ! \str_ends_with( $url, '/api/v1/payment-intents' ) ) {
			return $pre;
		}
		$no           = (string) \json_decode( (string) $args['body'], true )['paymentNo'];
		$this->sent[] = $no;
		$next         = \array_shift( $this->next );
		if ( null !== $next ) {
			return \is_callable( $next ) ? $next( $no ) : $next;
		}
		if ( isset( $this->platform[ $no ] ) ) {
			return self::duplicate();
		}
		return $this->create( $no );
	}

	/** 平台建立付款意圖 */
	private function create( string $no ): array {
		$id                    = 'pp_new_' . ( \count( $this->platform ) + 1 );
		$this->platform[ $no ] = $id;
		return self::response(
			200,
			[
				'status' => 200,
				'type'   => 'draft',
				'result' => [
					'id'     => $id,
					'secret' => "{$id}_st_x",
				],
			]
		);
	}

	/** 沙盒實測的重複回應 */
	private static function duplicate(): array {
		return self::response(
			400,
			[
				'status'  => 400,
				'type'    => 'failed',
				'message' => 'PaymentNo already exists.',
				'result'  => [],
			]
		);
	}

	/** @param array<string, mixed>|string $body 內容 */
	private static function response( int $code, array|string $body ): array {
		return [
			'headers'  => [],
			'body'     => \is_array( $body ) ? (string) \wp_json_encode( $body ) : $body,
			'response' => [
				'code'    => $code,
				'message' => '',
			],
			'cookies'  => [],
		];
	}

	private function pay( \WC_Order $order ): string {
		return (string) ( new PaynowGateway() )->process_payment( $order->get_id() )['result'];
	}

	private function meta( \WC_Order $order ): PaynowMetaKeys {
		return new PaynowMetaKeys( $this->reload( $order ) );
	}

	/** @param array<string, mixed> $extra 其他欄位 */
	private function notify( string $intent_id, string $no, array $extra = [] ): void {
		$body = (string) \wp_json_encode(
			[
				'Status'          => 'Success',
				'Amount'          => '1000',
				'PaymentIntentId' => $intent_id,
				'PaymentNo'       => $no,
				'PaymentType'     => 'CreditCard',
				'TransactionNo'   => 'TX1',
				...$extra,
			]
		);
		PaynowCallback::instance()->handle_notify( $body, \strtoupper( \hash_hmac( 'sha256', $body, self::PRIVATE_KEY ) ) );
	}

	/** 建立一張編號已被別的網站用掉、改用新編號的訂單 */
	private function create_renumbered_order(): \WC_Order {
		$order                                     = $this->create_pending_order( PaynowGateway::ID );
		$this->platform[ "PCN{$order->get_id()}" ] = 'other';
		$this->assertSame( 'success', $this->pay( $order ) );
		return $this->reload( $order );
	}

	/** @group happy */
	public function test_編號重複_換新編號再建立一次(): void {
		$order = $this->create_renumbered_order();
		$no    = "PCN{$order->get_id()}";

		$this->assertCount( 2, $this->sent );
		$this->assertSame( $no, $this->sent[0] );
		$this->assertMatchesRegularExpression( "/^{$no}_\d{10}$/", $this->sent[1] );
		$meta = $this->meta( $order );
		$this->assertSame( 'pp_new_2', $meta->get_payment_intent_id() );
		$this->assertSame( 'pp_new_2_st_x', $meta->get_secret() );
		$this->assertSame( $this->sent[1], $meta->get_trade_no() );
		$this->assertSame( 1, $this->count_notes( $order, $this->sent[1] ), '備註寫明換成哪個編號' );

		$this->pay( $order );
		$this->assertCount( 2, $this->sent, '再按一次沿用同一筆，不再建立' );

		$this->notify( 'pp_new_2', $this->sent[1] );
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
	}

	/**
	 * @group security
	 * @dataProvider provide_unclear
	 */
	public function test_結果不明_不換編號( mixed $response ): void {
		$this->next = [ $response ];
		$order      = $this->create_pending_order( PaynowGateway::ID );
		$this->assertSame( 'failure', $this->pay( $order ) );
		$this->assertCount( 1, $this->sent, '不可再建立第二筆' );
		$this->assertSame( '', $this->meta( $order )->get_payment_intent_id() );

		$this->pay( $order );
		$this->assertSame( $this->sent[0], $this->sent[1], '下次先用原本的編號' );
	}

	/** @return array<string, array{mixed}> */
	public static function provide_unclear(): array {
		$text = [
			'status'  => 500,
			'type'    => 'failed',
			'message' => 'PaymentNo already exists.',
		];
		return [
			'逾時'             => [ new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ],
			'500 但文字寫重複'     => [ self::response( 500, $text ) ],
			'轉址但內容寫重複'       => [ self::response( 302, [ 'status' => 400 ] + $text ) ],
			'看不懂的內容'         => [ self::response( 200, '<html>PaymentNo already exists.</html>' ) ],
			'400 但內容不是 JSON' => [ self::response( 400, 'PaymentNo already exists.' ) ],
			'成功但沒有編號'        => [
				self::response(
					200,
					[
						'status' => 200,
						'type'   => 'draft',
						'result' => [],
					]
				),
			],
			'其他原因的拒絕'        => [
				self::response(
					400,
					[
						'status'  => 400,
						'type'    => 'failed',
						'message' => 'Amount is invalid.',
					]
				),
			],
		];
	}

	/** @group edge */
	public function test_上次逾時但平台已建立_再付款時換編號_不留兩筆可付款的交易(): void {
		$order      = $this->create_pending_order( PaynowGateway::ID );
		$this->next = [
			function ( string $no ): \WP_Error {
				$this->create( $no ); // 平台已建立，但回應沒有送到，付款金鑰沒有任何人拿到
				return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
			},
		];
		$this->assertSame( 'failure', $this->pay( $order ) );
		$this->assertSame( 'success', $this->pay( $order ) );
		$this->assertSame( 'pp_new_2', $this->meta( $order )->get_payment_intent_id() );
		$this->assertCount( 3, $this->sent );
	}

	/** @group error */
	public function test_一直重複_最多換兩次就停(): void {
		$order      = $this->create_pending_order( PaynowGateway::ID );
		$this->next = \array_fill( 0, 10, self::duplicate() );
		$this->assertSame( 'failure', $this->pay( $order ) );
		$this->assertCount( 3, $this->sent );
		$this->assertCount( 3, \array_unique( $this->sent ), '每次都是不同編號' );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
		$this->assertSame( '', $this->meta( $order )->get_payment_intent_id() );
	}

	/** @group security */
	public function test_同一張訂單同時送出_沿用另一個請求剛建立的那筆(): void {
		$order      = $this->create_pending_order( PaynowGateway::ID );
		$this->next = [
			function () use ( $order ): array {
				$meta = $this->meta( $order );
				$meta->update_payment_intent_id( 'pp_first' );
				$meta->update_secret( 'pp_first_st_x' );
				return self::duplicate();
			},
		];
		$this->assertSame( 'success', $this->pay( $order ) );
		$this->assertCount( 1, $this->sent, '不可再建立一筆' );
		$this->assertSame( 'pp_first', $this->meta( $order )->get_payment_intent_id() );
		$this->assertSame( 'pp_first_st_x', $this->meta( $order )->get_secret() );
	}

	/** @group error */
	public function test_已取號後重新付款_新編號重複時也會再換(): void {
		$order = $this->create_pending_order( PaynowGateway::ID );
		$this->pay( $order );
		$this->meta( $order )->update_payment_info(
			[
				'atmInfo' => [
					'bankCode'         => '009',
					'virtualAccountNo' => '12345678901234',
					'expiredAt'        => \gmdate( \DATE_ATOM, \time() + 3 * \DAY_IN_SECONDS ),
				],
			]
		);
		$this->next = [ self::duplicate() ];
		$this->assertSame( 'success', $this->pay( $order ) );
		$this->assertCount( 3, \array_unique( $this->sent ) );
		$this->assertSame( 'pp_new_2', $this->meta( $order )->get_payment_intent_id() );

		$this->notify( 'pp_new_1', $this->sent[0] ); // 舊代碼後來被繳費
		$fresh = $this->reload( $order );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( 'pp_new_1', $this->meta( $order )->get_payment_intent_id() );
	}

	/** @group security */
	public function test_不認得的付款意圖_只有自己產生的新編號且金額相符才入帳(): void {
		$order = $this->create_renumbered_order();
		$no    = $this->sent[1];

		$this->notify( 'pp_lost', "PCN{$order->get_id()}" ); // 原始編號已被別的網站用過
		$this->notify( 'pp_lost', "PCN{$order->get_id()}" );
		$this->notify( 'pp_lost2', $no, [ 'Amount' => '900' ] );
		$fresh = $this->reload( $order );
		$this->assertSame( 'pending', $fresh->get_status() );
		$this->assertSame( '', $fresh->get_transaction_id() );
		$this->assertSame( 1, $this->count_notes( $order, 'pp_lost）' ), '同一筆只留一次備註' );
		$this->assertSame( 1, $this->count_notes( $order, 'pp_lost2' ) );

		$this->notify( 'pp_lost3', "PCN{$order->get_id()}_1234567890" ); // 沒有送出過的編號
		$this->notify( 'pp_lost4', $no, [ 'Status' => 'Failed' ] );
		$this->assertSame( 0, $this->count_notes( $order, 'pp_lost3' ) + $this->count_notes( $order, 'pp_lost4' ) );

		$this->notify( 'pp_lost5', $no );
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
		$this->assertSame( 'pp_lost5', $this->meta( $order )->get_payment_intent_id() );
	}

	/** @group error */
	public function test_建立失敗_客人看到中文說明_原始訊息留在備註(): void {
		$order      = $this->create_pending_order( PaynowGateway::ID );
		$this->next = [
			self::response(
				400,
				[
					'status'  => 400,
					'type'    => 'failed',
					'message' => 'Merchant is not allowed. ' . self::PRIVATE_KEY . ' 4000221111111111',
				]
			),
		];
		$this->pay( $order );
		$notices = (string) \wp_json_encode( \wc_get_notices( 'error' ), \JSON_UNESCAPED_UNICODE );
		$this->assertStringContainsString( '請稍候再試一次，或改用其他付款方式', $notices );
		$this->assertStringNotContainsString( 'Merchant', $notices );
		$this->assertStringNotContainsString( 'log', $notices );
		$this->assertSame( 1, $this->count_notes( $order, 'Merchant is not allowed' ) );
		$this->assertSame( 0, $this->count_notes( $order, self::PRIVATE_KEY ) + $this->count_notes( $order, '4000221111111111' ) );
	}
}
