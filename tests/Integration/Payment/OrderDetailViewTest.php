<?php
/**
 * 後台訂單頁：綠界（issue #243）與 LINE Pay（issue #241）付款明細
 *
 * 執行：vendor/bin/phpunit --filter OrderDetailView --no-coverage
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayPaymentDetail;
use Tests\Integration\TestCase;

/**
 * 付款明細顯示
 *
 * @group integration
 * @group payment
 */
final class OrderDetailViewTest extends TestCase {

	/** 沒有外部依賴 */
	protected function configure_dependencies(): void {}

	/**
	 * 建立訂單並取得後台帳單地址下方的內容
	 *
	 * @param string               $gateway_id 金流
	 * @param array<string, mixed> $meta       訂單 meta
	 * @return string
	 */
	private function render( string $gateway_id, array $meta ): string {
		$order = \wc_create_order();
		$order->set_payment_method( $gateway_id );
		$order->set_date_paid( '2026-12-30T10:20:30+00:00' );
		foreach ( $meta as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		$order->save();

		\ob_start();
		\WC()->payment_gateways()->payment_gateways()[ $gateway_id ]->render_after_billing_address( $order );
		$html = (string) \ob_get_clean();

		$order = \wc_get_order( $order->get_id() );
		foreach ( $meta as $key => $value ) {
			$this->assertSame( $value, $order->get_meta( $key ), '訂單內的原始資料不變' );
		}
		return $html;
	}

	/** @return array<string, array{0: string, 1: array<string, mixed>}> 綠界兩種資料結構 */
	public static function ecpay_details(): array {
		return [
			'全方位金流' => [
				'ecpay_aio',
				[
					'RtnCode'         => '1',
					'RtnMsg'          => '交易成功',
					'StoreID'         => '',
					'MerchantTradeNo' => 'M101',
					'TradeNo'         => 'T2612',
					'TradeAmt'        => '1850',
					'PaymentDate'     => '2026/12/30 10:20:30',
					'PaymentType'     => 'Credit_CreditCard',
					'card4no'         => '2222',
					'card6no'         => '431195',
					'auth_code'       => '777777',
				],
			],
			'站內付'   => [
				'ecpay_ecpg',
				[
					'RtnCode'   => 1,
					'RtnMsg'    => 'Success',
					'OrderInfo' => [
						'MerchantTradeNo' => 'M101',
						'TradeNo'         => 'T2612',
						'TradeAmt'        => 1850,
						'PaymentDate'     => '2026/12/30 10:20:30',
						'PaymentType'     => 'Credit_CreditCard',
					],
					'CardInfo'  => [
						'Card4No'  => '2222',
						'Card6No'  => '431195',
						'AuthCode' => '777777',
					],
				],
			],
		];
	}

	/**
	 * @test
	 * @group happy
	 * @dataProvider ecpay_details
	 * @param string               $gateway_id 金流
	 * @param array<string, mixed> $detail     付款明細
	 */
	public function test_綠界付款明細只顯示中文欄位( string $gateway_id, array $detail ): void {
		$html = $this->render( $gateway_id, [ '_pc_ecpay_payment_detail' => $detail ] );

		foreach ( [ '付款方式', '信用卡', '付款時間', '2026/12/30 10:20:30', 'NT$1,850', '綠界交易編號', 'T2612', '商店訂單編號', 'M101', '卡號末四碼', '2222', '授權碼', '777777' ] as $text ) {
			$this->assertStringContainsString( $text, $html );
		}
		foreach ( [ 'PaymentType', 'TradeNo', 'RtnCode', 'RtnMsg', 'TradeAmt', 'PaymentDate', 'card4no', 'card6no', 'auth_code', 'Credit_', 'Array', '431195', '付款結果' ] as $text ) {
			$this->assertStringNotContainsStringIgnoringCase( $text, $html );
		}
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_綠界空值不顯示且未成功會標示(): void {
		$html = $this->render(
			'ecpay_aio',
			[
				'_pc_ecpay_payment_detail' => [
					'RtnCode'     => '10100058',
					'RtnMsg'      => '<b>授權失敗</b>',
					'PaymentType' => 'Credit_CreditCard',
				],
			]
			);
		$this->assertStringContainsString( '未成功 &lt;b&gt;授權失敗', $html );
		$this->assertSame( 2, \substr_count( $html, '<dt' ), '只有付款結果與付款方式兩列' );
		$this->assertStringNotContainsString( 'NT$', $html );
		$this->assertSame( '', $this->render( 'ecpay_aio', [] ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_綠界各付款方式都有中文名稱(): void {
		$expected = [
			'ATM_TAISHIN'          => 'ATM 轉帳',
			'WebATM_TAISHIN'       => '網路 ATM',
			'CVS_IBON'             => '超商代碼',
			'BARCODE_BARCODE'      => '超商條碼',
			'ApplePay'             => 'Apple Pay',
			'Flexible_Installment' => '信用卡（圓夢彈性分期）',
			'New_Method'           => '其他（New_Method）',
		];
		foreach ( $expected as $type => $label ) {
			$this->assertSame( $label, EcpayPaymentDetail::to_rows( [ 'PaymentType' => $type ] )['付款方式'] );
		}
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_LINE_Pay付款與多筆退款分開顯示(): void {
		$html = $this->render(
			'linepay',
			[
				'_pc_linepay_payment_detail' => [
					'transactionId'   => '2026123001234567890',
					'transactionDate' => '2026-12-30T02:20:30Z',
					'transactionType' => 'PAYMENT',
					'payStatus'       => 'CAPTURE',
					'payInfo'         => [
						[
							'method'                 => 'CREDIT_CARD',
							'amount'                 => 1800,
							'maskedCreditCardNumber' => '************1111',
						],
						[
							'method' => 'POINT',
							'amount' => 50,
						],
					],
					'packages'        => [ [ 'amount' => 1850 ] ],
				],
				'_pc_linepay_refund_detail'  => [
					[
						'refundTransactionId'   => '2026123001234567891',
						'refundAmount'          => 300,
						'refundTransactionDate' => '2026-12-30T05:00:00Z',
					],
					[
						'refundTransactionId'   => '2026123001234567892',
						'refundAmount'          => 1200,
						'refundTransactionDate' => '',
					],
				],
			]
		);

		foreach ( [ '2026123001234567890', '信用卡、LINE POINTS 點數', 'NT$1,850', '已付款', 'NT$300', 'NT$1,200', '2026123001234567892', \wp_date( 'Y-m-d H:i:s', \strtotime( '2026-12-30T02:20:30Z' ) ) ] as $text ) {
			$this->assertStringContainsString( $text, $html );
		}
		$this->assertSame( 3, \substr_count( $html, '<dl' ), '付款一組、退款每筆一組' );
		foreach ( [ 'Array', 'transaction', 'payStatus', 'payInfo', 'packages', 'refundAmount', '**1111' ] as $text ) {
			$this->assertStringNotContainsString( $text, $html );
		}
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_LINE_Pay_confirm回應沒有時間與狀態時用訂單付款時間(): void {
		$html = $this->render(
			'linepay',
			[
				'_pc_linepay_transaction_id' => '2026123001234567899',
				'_pc_linepay_payment_detail' => [
					'orderId' => 'PCL1-1-abcdef',
					'payInfo' => [
						[
							'method' => 'BALANCE',
							'amount' => 99,
						],
					],
				],
			]
		);
		foreach ( [ '2026123001234567899', '2026-12-30', 'LINE Pay 餘額', 'NT$99', '已付款' ] as $text ) {
			$this->assertStringContainsString( $text, $html );
		}
		$this->assertSame( '', $this->render( 'linepay', [] ) );
	}
}
