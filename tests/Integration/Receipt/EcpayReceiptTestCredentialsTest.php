<?php
/** 綠界電子收據內建的測試憑證 */

declare( strict_types=1 );

namespace Tests\Integration\Receipt;

use J7\PowerCheckout\Domains\Receipt\Ecpay\DTOs\EcpayReceiptSettingsDTO;
use Tests\Integration\TestCase;

/**
 * 內建值來自綠界官方文件 https://developers.ecpay.com.tw/64232/ ，只在測試模式且欄位空白時帶入。
 *
 * @group receipt
 * @group ecpay
 */
final class EcpayReceiptTestCredentialsTest extends TestCase {

	/** 無外部依賴 */
	protected function configure_dependencies(): void {}

	/**
	 * @param array<string, mixed> $stored 已儲存的設定
	 * @return array{0: string, 1: string, 2: string}
	 */
	private static function credentials( array $stored ): array {
		$settings = new EcpayReceiptSettingsDTO( $stored );
		return [ $settings->merchant_id, $settings->hash_key, $settings->hash_iv ];
	}

	/** @group happy */
	public function test_測試模式欄位空白時帶入官方測試憑證(): void {
		$general = [ '2000132', '5294y06JbISpM5x9', 'v77hoKGq4kWxNNIS' ];
		$this->assertSame( $general, self::credentials( [ 'mode' => 'test' ] ) );
		$this->assertSame(
			$general,
			self::credentials(
				[
					'mode'                 => 'test',
					'default_receipt_type' => 2,
				]
			)
		);
		$this->assertSame(
			[ '3002607', 'pwFHCqoQZGmho4w6', 'EkRm7iFT261dpevs' ],
			self::credentials(
				[
					'mode'                 => 'test',
					'default_receipt_type' => 4,
				]
			)
		);
	}

	/** @group edge */
	public function test_店家自己填的憑證與正式模式不受影響(): void {
		$own = [ '1234567', 'ownHashKey000001', 'ownHashIv0000001' ];
		foreach ( [ 'test', 'prod' ] as $mode ) {
			$this->assertSame(
				$own,
				self::credentials(
					[
						'mode'        => $mode,
						'merchant_id' => $own[0],
						'hash_key'    => $own[1],
						'hash_iv'     => $own[2],
					]
				)
			);
		}
		$this->assertSame( [ '', '', '' ], self::credentials( [ 'mode' => 'prod' ] ) );
	}

	/** @group edge */
	public function test_已經存下舊版內建值的站維持儲存的值(): void {
		$old = [ '2000132', 'ejCk326UnaZWKisg', 'q9jcZX8Ib9LM8wYk' ];
		$this->assertSame(
			$old,
			self::credentials(
				[
					'mode'        => 'test',
					'merchant_id' => $old[0],
					'hash_key'    => $old[1],
					'hash_iv'     => $old[2],
				]
			)
		);
	}
}
