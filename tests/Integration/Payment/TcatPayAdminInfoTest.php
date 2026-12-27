<?php
/**
 * 黑貓PAY 後台訂單：繳費資訊與付款明細改為中文欄位
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\TcatPay\Services\TcatPayGateway;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers\TcatPayMetaKeys;
use Tests\Integration\Payment\Doubles\TcatPayTestTrait;
use Tests\Integration\TestCase;

/**
 * 黑貓PAY 後台顯示測試類別
 *
 * @group integration
 * @group tcat_pay
 * @group payment
 */
final class TcatPayAdminInfoTest extends TestCase {

	use TcatPayTestTrait;

	private const TRADE_NO = 'PCT99-abcde';

	/** 平台欄位代號不可出現在畫面上 */
	private const RAW_KEYS = '/cust_order_no|order_amount|bill_amount|cs_fee|expire_date|ibon_code|ibon_shopid|virtual_account|bank_id|short_url|process_code|acquirer_type|period_type|card_no|auth_code|grant_|request_|pay_route|storeId|null/';

	/** 啟用黑貓PAY（假憑證） */
	protected function configure_dependencies(): void {
		$this->setup_tcat_pay();
	}

	/**
	 * 建立黑貓PAY 訂單
	 *
	 * @param string               $method 子方式
	 * @param array<string, mixed> $info   取號資訊
	 * @param array<string, mixed> $detail 付款明細
	 */
	private function create_order( string $method, array $info = [], array $detail = [] ): \WC_Order {
		$order = $this->create_wc_order(
			[
				'status'         => 'pending',
				'payment_method' => TcatPayGateway::ID,
				'total'          => 1000,
			]
			);
		$meta  = new TcatPayMetaKeys( $order );
		$meta->update_method( $method );
		if ( $info ) {
			$meta->update_payment_info( $info );
		}
		if ( $detail ) {
			$meta->update_payment_detail( $detail );
		}
		return \wc_get_order( $order->get_id() );
	}

	/** 與取號時相同，只留有值的欄位 @return array<string, mixed> */
	private function info( string $fixture ): array {
		$keys = [ 'cust_order_no', 'order_amount', 'bill_amount', 'cs_fee', 'expire_date', 'ibon_code', 'ibon_shopid', 'virtual_account', 'bank_id', 'st_barcode1', 'st_barcode2', 'st_barcode3', 'short_url' ];
		return \array_filter( \array_intersect_key( $this->tcat_fixture( $fixture, self::TRADE_NO ), \array_flip( $keys ) ), static fn ( $value ): bool => null !== $value );
	}

	/** 後台輸出 */
	private function render( \WC_Order $order ): string {
		\ob_start();
		( new TcatPayGateway() )->render_after_billing_address( $order );
		return (string) \ob_get_clean();
	}

	/** @return array<string, string> 畫面上的欄位名稱 => 值 */
	private static function rows( string $html ): array {
		\preg_match_all( '#<div>([^<]*)</div><div>([^<]*)</div>#', $html, $matches );
		return \array_combine( $matches[1], $matches[2] );
	}

	/**
	 * ATM：帳號、期限與繳費金額
	 *
	 * @group happy
	 */
	public function test_ATM繳費資訊(): void {
		$info  = $this->info( 'cvs_order_append_atm' );
		$order = $this->create_order( 'atm', $info );

		$html = $this->render( $order );

		$this->assertSame(
			[
				'付款方式' => 'ATM 虛擬帳號轉帳',
				'銀行代碼' => '822',
				'轉帳帳號' => '98214000000965',
				'繳費期限' => '2026-11-24',
				'繳費金額' => '1000',
				'訂單金額' => '1000',
				'交易編號' => self::TRADE_NO,
				'繳費網址' => 'https://short.example/atm',
			],
			self::rows( $html )
		);
		$this->assertDoesNotMatchRegularExpression( self::RAW_KEYS, $html );
		$this->assertSame( $info, ( new TcatPayMetaKeys( $order ) )->get_payment_info(), '只改顯示，不改已存資料' );
	}

	/**
	 * Ibon：代碼、廠商代碼、條碼、含手續費的繳費金額
	 *
	 * @group happy
	 */
	public function test_ibon繳費資訊保留廠商代碼與手續費(): void {
		$info = \array_merge(
			$this->info( 'cvs_order_append_ibon' ),
			[
				'bill_amount' => 1015,
				'cs_fee'      => 15,
			]
			);

		$html = $this->render( $this->create_order( 'cvs_ibon', $info ) );
		$rows = self::rows( $html );

		$this->assertSame( '909606553021', $rows['繳費代碼'] );
		$this->assertSame( 'CCAT', $rows['ibon 廠商代碼'] );
		$this->assertSame( 1, \substr_count( $html, 'pc-admin-payment-info' ), '同一張表格，欄寬才會一致' );
		$this->assertSame( '030222619', $rows['條碼一'] );
		$this->assertSame( '1015', $rows['繳費金額'] );
		$this->assertSame( '1000', $rows['訂單金額'] );
		$this->assertSame( '15', $rows['超商手續費'] );
		$this->assertDoesNotMatchRegularExpression( self::RAW_KEYS, $html );
	}

	/**
	 * 平台沒回帳單金額時，以訂單金額作為繳費金額；沒有帳號時顯示說明並保留繳費網址
	 *
	 * @group edge
	 */
	public function test_缺帳單金額與帳號(): void {
		$info = [
			'cust_order_no' => self::TRADE_NO,
			'order_amount'  => 1000,
			'short_url'     => 'https://short.example/atm',
		];

		$html = $this->render( $this->create_order( 'atm', $info ) );

		$this->assertStringContainsString( '訂單上沒有轉帳帳號或繳費代碼', $html );
		$this->assertSame(
			[
				'繳費金額' => '1000',
				'交易編號' => self::TRADE_NO,
				'繳費網址' => 'https://short.example/atm',
			],
			self::rows( $html )
			);
	}

	/**
	 * 取號後改刷卡：不顯示先前的取號資訊，只顯示中文刷卡明細；兩份資料都還在訂單上
	 *
	 * @group happy
	 */
	public function test_取號後改刷卡(): void {
		$info   = $this->info( 'cvs_order_append_atm' );
		$detail = $this->tcat_fixture( 'cocs_order_query_authorized', self::TRADE_NO );
		$order  = $this->create_order( 'credit', $info, $detail );

		$html = $this->render( $order );

		$this->assertStringNotContainsString( '繳費資訊', $html );
		$this->assertStringNotContainsString( '98214000000965', $html );
		$this->assertStringContainsString( '黑貓PAY 付款明細', $html );
		$this->assertSame(
			[
				'交易編號'   => self::TRADE_NO,
				'付款時狀態'  => '授權完成',
				'狀態時間'   => '2026-11-21 10:05:00',
				'訂單金額'   => '1000',
				'付款類別'   => '一次付清',
				'信用卡號'   => '552199******1864',
				'授權碼'    => '123456',
				'收單銀行'   => '統一金流',
				'預計請款日期' => '2026-11-22',
				'預計請款金額' => '1000',
				'預計撥款日期' => '2026-11-25',
				'預計撥款金額' => '980',
				'建立時間'   => '2026-11-21 10:00:00',
				'繳費期限'   => '2026-11-22 10:00:00',
			],
			self::rows( $html )
		);
		$meta = new TcatPayMetaKeys( $order );
		$this->assertSame( [ $info, $detail ], [ $meta->get_payment_info(), $meta->get_payment_detail() ] );
	}

	/**
	 * 改刷卡但尚未付款：兩個區塊都不顯示
	 *
	 * @group edge
	 */
	public function test_改刷卡尚未付款不顯示(): void {
		$this->assertSame( '', $this->render( $this->create_order( 'credit', $this->info( 'cvs_order_append_ibon' ) ) ) );
	}

	/**
	 * Ibon 繳費完成的付款明細
	 *
	 * @group happy
	 */
	public function test_ibon付款明細(): void {
		$html = $this->render( $this->create_order( 'cvs_ibon', [], $this->tcat_fixture( 'cvs_order_query_paid', self::TRADE_NO ) ) );
		$rows = self::rows( $html );

		$this->assertSame( '已繳納', $rows['付款時狀態'] );
		$this->assertSame( '1000', $rows['繳款金額'] );
		$this->assertSame( 'ibon 繳費', $rows['繳款通路'] );
		$this->assertSame( '123456', $rows['繳款門市店號'] );
		$this->assertDoesNotMatchRegularExpression( self::RAW_KEYS, $html );
	}

	/**
	 * 規格書沒列的狀態照原代碼顯示；平台內容逐欄 escape；非純量不輸出
	 *
	 * @group security
	 */
	public function test_未知狀態與escape(): void {
		$html = $this->render(
			$this->create_order(
				'credit',
				[],
				[
					'process_code' => 99,
					'period_type'  => '<script>1</script>',
					'card_no'      => [ 'x' ],
				]
			)
		);

		$this->assertStringContainsString( '狀態代碼 99', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '信用卡號', $html );
	}
}
