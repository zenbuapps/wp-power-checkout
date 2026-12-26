<?php
/**
 * 商品課稅別設定
 *
 * 設定存於 wp_options `woocommerce_invoice_tax_settings`（虛擬 provider id = invoice_tax），四家發票服務商共用。
 * 既有網站與新安裝都預設關閉：關閉時外掛送給服務商的內容與加入這個功能之前完全相同。
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Invoice\Shared\DTOs;

use J7\PowerCheckout\Shared\Utils\ProviderUtils;

/** 商品課稅別設定 */
final class InvoiceTaxSettingsDTO {

	/** @var string 虛擬 provider id（對應 REST 路徑與 option 名稱） */
	public const PROVIDER_ID = 'invoice_tax';

	/** @var array<string, string> 預設值 */
	public const DEFAULTS = [
		'enabled'              => 'no',
		'clearance_mark'       => '',
		'zero_tax_rate_reason' => '',
	];

	/** @var array<string, array<int, string>> 各鍵允許的值 */
	private const ALLOWED = [
		'enabled'              => [ 'yes', 'no' ],
		// '1' = 非經海關出口、'2' = 經海關出口
		'clearance_mark'       => [ '', '1', '2' ],
		// 財政部零稅率原因代碼（營業稅法第 7 條第 1～9 款）
		'zero_tax_rate_reason' => [ '', '71', '72', '73', '74', '75', '76', '77', '78', '79' ],
	];

	/** @return string option 名稱 */
	public static function get_option_name(): string {
		return ProviderUtils::get_option_name( self::PROVIDER_ID );
	}

	/** @return array<string, string> 完整設定（未儲存或不合法的鍵用預設值） */
	public static function get_all(): array {
		return self::merge_valid( \get_option( self::get_option_name(), [] ), self::DEFAULTS );
	}

	/** @return bool 是否依商品課稅別開立發票 */
	public static function is_enabled(): bool {
		return 'yes' === self::get_all()['enabled'];
	}

	/**
	 * 逐鍵驗證合併：合法值覆寫，不合法或沒送的鍵保留原值，未知鍵丟棄
	 *
	 * @param mixed                 $input  輸入值
	 * @param array<string, string> $stored 原本的完整設定
	 *
	 * @return array<string, string>
	 */
	public static function merge_valid( mixed $input, array $stored ): array {
		if ( !\is_array( $input ) ) {
			return $stored;
		}
		foreach ( self::ALLOWED as $key => $allowed ) {
			if ( \in_array( $input[ $key ] ?? null, $allowed, true ) ) {
				$stored[ $key ] = $input[ $key ];
			}
		}
		return $stored;
	}

	/**
	 * 零稅率的申報資料：通關方式與零稅率原因
	 *
	 * @param \WC_Order $order 訂單
	 *
	 * @return array{clearance_mark: string, zero_tax_rate_reason: string} 沒填的是空字串
	 */
	public static function get_zero_tax_params( \WC_Order $order ): array {
		$settings = self::get_all();
		$params   = [
			'clearance_mark'       => $settings['clearance_mark'],
			'zero_tax_rate_reason' => $settings['zero_tax_rate_reason'],
		];

		/**
		 * 依訂單調整零稅率的通關方式與零稅率原因（同一個網站同時有經海關與非經海關的零稅率銷售時使用）
		 *
		 * @param array{clearance_mark: string, zero_tax_rate_reason: string} $params 設定頁填的值
		 * @param \WC_Order                                                   $order  訂單
		 */
		$filtered = self::merge_valid( \apply_filters( 'power_checkout_invoice_zero_tax_params', $params, $order ), $params );

		return [
			'clearance_mark'       => $filtered['clearance_mark'],
			'zero_tax_rate_reason' => $filtered['zero_tax_rate_reason'],
		];
	}
}
