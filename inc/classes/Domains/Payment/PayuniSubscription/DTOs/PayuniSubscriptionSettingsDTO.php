<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniSubscription\DTOs;

use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Services\PayuniSubscriptionGateway;
use J7\PowerCheckout\Plugin;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use J7\PowerCheckout\Shared\Utils\StrHelper;

/**
 * PAYUNi 信用卡定期定額後台設定（woocommerce_payuni_subscription_settings）
 *
 * 只存本付款方式自己的欄位；商店代號 / HashKey / HashIV / 測試或正式模式一律沿用 PAYUNi 統一金流
 * （payuni_upp）設定，不重複存（同 SLP 嵌入式沿用導轉式憑證的做法）。
 *
 * 不繼承 wp-utils DTO：設定毀損時退回預設值，不讓結帳頁 / 排程續扣因為一個壞值整個失效。
 */
final class PayuniSubscriptionSettingsDTO {

	/** @var int 0 元首期綁卡授權金額下限（新台幣） */
	public const MIN_BIND_AMOUNT = 1;

	/** @var int 0 元首期綁卡授權金額上限（新台幣；只是授權後立即取消，不需要大金額） */
	public const MAX_BIND_AMOUNT = 100;

	/** @var array<string, string> 預設值 */
	private const DEFAULTS = [
		'enabled'            => 'no',
		'title'              => 'PAYUNi 信用卡定期定額',
		'description'        => '前往 PAYUNi 統一金流付款頁輸入信用卡，之後每期自動扣款',
		'order_button_text'  => '前往 PAYUNi 付款',
		'legacy_token_reuse' => 'yes',
		'bind_amount'        => '5',
	];

	/**
	 * Constructor
	 *
	 * @param string $enabled            是否啟用（yes / no）
	 * @param string $title              結帳頁顯示名稱
	 * @param string $description        結帳頁描述
	 * @param string $order_button_text  結帳按鈕文字
	 * @param string $legacy_token_reuse 是否沿用 woomp 舊 Token（yes / no）
	 * @param int    $bind_amount        0 元首期綁卡授權金額（新台幣）
	 */
	private function __construct(
		public readonly string $enabled,
		public readonly string $title,
		public readonly string $description,
		public readonly string $order_button_text,
		public readonly string $legacy_token_reuse,
		public readonly int $bind_amount,
	) {
	}

	/**
	 * 由設定陣列建立；不合法的值拋例外（instance() 會退回預設）
	 *
	 * @param array<string, mixed> $data 設定
	 * @return self
	 * @throws \InvalidArgumentException 值不合法
	 */
	public static function create( array $data ): self {
		$values = [];
		foreach ( self::DEFAULTS as $key => $default ) {
			$raw = $data[ $key ] ?? $default;
			if ( \is_int( $raw ) ) {
				$raw = (string) $raw;
			}
			if ( ! \is_string( $raw ) ) {
				throw new \InvalidArgumentException( "PayuniSubscriptionSettingsDTO：{$key} 必須為字串" );
			}
			$value          = StrHelper::trim_invisible( $raw );
			$values[ $key ] = '' === $value && 'enabled' !== $key ? $default : $value;
		}

		foreach ( [ 'enabled', 'legacy_token_reuse' ] as $key ) {
			if ( ! \in_array( $values[ $key ], [ 'yes', 'no' ], true ) ) {
				throw new \InvalidArgumentException( "PayuniSubscriptionSettingsDTO：{$key} 必須為 yes 或 no" );
			}
		}

		$bind_amount = $values['bind_amount'];
		if ( ! \ctype_digit( $bind_amount ) || (int) $bind_amount < self::MIN_BIND_AMOUNT || (int) $bind_amount > self::MAX_BIND_AMOUNT ) {
			throw new \InvalidArgumentException( 'PayuniSubscriptionSettingsDTO：bind_amount 必須為 1~100 的整數' );
		}

		return new self(
			enabled: $values['enabled'],
			title: $values['title'],
			description: $values['description'],
			order_button_text: $values['order_button_text'],
			legacy_token_reuse: $values['legacy_token_reuse'],
			bind_amount: (int) $bind_amount,
		);
	}

	/** @return self 讀取 WC option（毀損時退回預設值並記 log） */
	public static function instance(): self {
		$option = ProviderUtils::get_option( PayuniSubscriptionGateway::ID );
		try {
			return self::create( \is_array( $option ) ? $option : [] );
		} catch ( \InvalidArgumentException $e ) {
			Plugin::logger( 'PAYUNi 定期定額設定毀損，改用預設值', 'warning', [ 'error' => $e->getMessage() ] );
			return self::create( [ 'enabled' => \is_array( $option ) && 'yes' === ( $option['enabled'] ?? '' ) ? 'yes' : 'no' ] );
		}
	}

	/** @return bool 是否沿用 woomp 舊 Token */
	public function is_legacy_token_reuse_enabled(): bool {
		return 'yes' === $this->legacy_token_reuse;
	}

	/** @return array{enabled: string, title: string, description: string, order_button_text: string, legacy_token_reuse: string, bind_amount: string} 轉陣列 */
	public function to_array(): array {
		return [
			'enabled'            => $this->enabled,
			'title'              => $this->title,
			'description'        => $this->description,
			'order_button_text'  => $this->order_button_text,
			'legacy_token_reuse' => $this->legacy_token_reuse,
			'bind_amount'        => (string) $this->bind_amount,
		];
	}
}
