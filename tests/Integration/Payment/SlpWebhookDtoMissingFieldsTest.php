<?php
/**
 * SLP webhook DTO 缺欄位測試
 *
 * 根因：Webhook\Order::create() / Webhook\Payment::create() 直接讀 $args['amount'] /
 * $args['customer'] / $args['paidAmount']，payload 缺欄位時先產生 PHP Warning（Undefined array key），
 * 之後才因 Amount::parse(null) 拋 TypeError。發版前 E2E 送不完整 webhook 時 debug.log 留下 warning。
 *
 * 契約：缺欄位（或不是物件）一律在讀取前拋 \InvalidArgumentException，不產生任何 PHP Warning；
 * 呼叫端（WebHook / ReturnSync / 後台顯示）原本就以 \Throwable 接住，行為不變。
 *
 * 執行：
 *   vendor/bin/phpunit --filter SlpWebhookDtoMissingFields --no-coverage
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\ShoplinePayment\DTOs\Components\Webhook\Order;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\DTOs\Components\Webhook\Payment;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\DTOs\Trade\Payment\PaymentDTO;
use Tests\Integration\TestCase;

/**
 * SLP webhook DTO 缺欄位不產生 PHP Warning
 *
 * @group integration
 * @group payment
 * @group shopline_payment_redirect
 */
final class SlpWebhookDtoMissingFieldsTest extends TestCase {

	/** @var array<int, string> 測試期間攔到的 PHP warning / notice */
	private array $php_errors = [];

	/** 每個測試攔截 warning / notice */
	public function set_up(): void {
		parent::set_up();
		$this->php_errors = [];
		\set_error_handler(
			function ( int $errno, string $errstr ): bool {
				$this->php_errors[] = $errstr;
				return true;
			},
			E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE
		);
	}

	/** 還原 error handler */
	public function tear_down(): void {
		\restore_error_handler();
		parent::tear_down();
	}

	/**
	 * 執行 callable，回傳拋出的例外類別（沒拋回空字串）
	 *
	 * @param callable $callback 要執行的函式
	 */
	private function thrown_class( callable $callback ): string {
		try {
			$callback();
		} catch ( \Throwable $e ) {
			return $e::class;
		}
		return '';
	}

	/**
	 * Order 缺 amount → InvalidArgumentException，無 warning
	 *
	 * @group error
	 */
	public function test_order_missing_amount_throws_without_warning(): void {
		$class = $this->thrown_class(
			static fn() => Order::create(
			[
				'merchantId'       => 'm',
				'referenceOrderId' => '1',
				'createTime'       => 1,
				'customer'         => [],
			]
			)
			);
		$this->assertSame( \InvalidArgumentException::class, $class );
		$this->assertSame( [], $this->php_errors );
	}

	/**
	 * Order 缺 customer → InvalidArgumentException，無 warning
	 *
	 * @group error
	 */
	public function test_order_missing_customer_throws_without_warning(): void {
		$class = $this->thrown_class(
			static fn() => Order::create(
				[
					'merchantId'       => 'm',
					'referenceOrderId' => '1',
					'createTime'       => 1,
					'amount'           => [
						'value'    => 100,
						'currency' => 'TWD',
					],
				]
			)
		);
		$this->assertSame( \InvalidArgumentException::class, $class );
		$this->assertSame( [], $this->php_errors );
	}

	/**
	 * Order 的 amount 不是物件 → InvalidArgumentException，無 warning
	 *
	 * @group edge
	 */
	public function test_order_amount_not_array_throws_without_warning(): void {
		$class = $this->thrown_class(
			static fn() => Order::create(
			[
				'amount'   => 'oops',
				'customer' => [],
			]
			)
			);
		$this->assertSame( \InvalidArgumentException::class, $class );
		$this->assertSame( [], $this->php_errors );
	}

	/**
	 * Payment 缺 paidAmount → InvalidArgumentException，無 warning
	 *
	 * @group error
	 */
	public function test_payment_missing_paid_amount_throws_without_warning(): void {
		$class = $this->thrown_class( static fn() => Payment::create( [ 'paymentMethod' => 'CreditCard' ] ) );
		$this->assertSame( \InvalidArgumentException::class, $class );
		$this->assertSame( [], $this->php_errors );
	}

	/**
	 * 整個 payload 只有 tradeOrderId（E2E 送的不完整 webhook）→ PaymentDTO 拋例外，無 warning
	 *
	 * @group security
	 */
	public function test_payment_dto_with_incomplete_payload_throws_without_warning(): void {
		$class = $this->thrown_class( static fn() => PaymentDTO::create( [ 'tradeOrderId' => 'T1' ] ) );
		$this->assertNotSame( '', $class );
		$this->assertSame( [], $this->php_errors );
	}
}
