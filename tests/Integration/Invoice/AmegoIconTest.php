<?php
/**
 * 光貿 icon 使用外掛內圖檔（issue #229）
 *
 * @group invoice
 */

declare(strict_types=1);

namespace Tests\Integration\Invoice;

use J7\PowerCheckout\Domains\Invoice\Amego\DTOs\AmegoSettingsDTO;
use J7\PowerCheckout\Plugin;
use Tests\Integration\TestCase;

/** 光貿 icon */
final class AmegoIconTest extends TestCase {

	/**
	 * @test
	 * @group happy
	 */
	public function 預設使用外掛內存在的圖檔(): void {
		$icon = ( new AmegoSettingsDTO( [] ) )->icon;

		$this->assertSame( Plugin::$url . '/inc/assets/images/icons/amego.png', $icon );
		$this->assertFileExists( Plugin::$dir . '/inc/assets/images/icons/amego.png' );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function 已存設定含舊的外部網址時也顯示新圖(): void {
		$dto = new AmegoSettingsDTO(
			[
				'icon'    => 'https://invoice-static.amego.tw/www/images/amego_20231206.svg',
				'mode'    => 'prod',
				'invoice' => '87654321',
			]
		);

		$this->assertSame( Plugin::$url . '/inc/assets/images/icons/amego.png', $dto->to_array()['icon'] );
		$this->assertSame( '87654321', $dto->invoice, '其他已存設定不受影響' );
	}
}
