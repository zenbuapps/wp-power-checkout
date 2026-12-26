<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\DTOs;

/**
 * 顧客繳費資訊（ATM 虛擬帳號 / 超商代碼 / 超商條碼），各金流取號欄位正規化後的結果
 *
 * 由 {@see \J7\PowerCheckout\Domains\Payment\Shared\Helpers\PaymentInfoResolver::from_order()} 建立；
 * 值為原始字串（未 escape），輸出端須自行 escape。
 */
final class PaymentInfoDTO {

	/**
	 * Constructor
	 *
	 * @param string $method     付款方式名稱（顯示用）
	 * @param string $bank_code  銀行代碼（ATM）
	 * @param string $store      繳費超商（超商代碼）
	 * @param string $code_label 帳號 / 代碼的欄位名稱（轉帳帳號｜繳費代碼）
	 * @param string $code       轉帳帳號或繳費代碼
	 * @param string $barcode_1  超商條碼第一段
	 * @param string $barcode_2  超商條碼第二段
	 * @param string $barcode_3  超商條碼第三段
	 * @param string $expire     繳費期限（金流回傳的原始文字）
	 */
	public function __construct(
		public readonly string $method,
		public readonly string $bank_code = '',
		public readonly string $store = '',
		public readonly string $code_label = '',
		public readonly string $code = '',
		public readonly string $barcode_1 = '',
		public readonly string $barcode_2 = '',
		public readonly string $barcode_3 = '',
		public readonly string $expire = '',
	) {}

	/** @return bool 是否已取號（有帳號 / 代碼 / 條碼其中之一） */
	public function has_code(): bool {
		return '' !== $this->code . $this->barcode_1 . $this->barcode_2 . $this->barcode_3;
	}

	/**
	 * 繳費期限的 timestamp
	 *
	 * 金流回傳的期限都是台灣時間（與網站時區無關）；只有日期時視為當天 23:59:59。
	 * 只接受已確認的格式：日期 Y/m/d｜Y-m-d｜Ymd，時間 H:i｜H:i:s｜His。其他格式不猜，回 null。
	 *
	 * @return int|null 沒有期限或格式無法確認時回 null
	 */
	public function get_expire_timestamp(): ?int {
		$pattern = '/^(\d{4})([\/-]?)(\d{2})\2(\d{2})(?:[ T](\d{2}):?(\d{2})(?::?(\d{2}))?)?$/';
		if ( 1 !== \preg_match( $pattern, $this->expire, $matches ) ) {
			return null;
		}

		$has_time = isset( $matches[5] );
		$hour     = $has_time ? (int) $matches[5] : 23;
		$minute   = $has_time ? (int) ( $matches[6] ?? 0 ) : 59;
		$second   = $has_time ? (int) ( $matches[7] ?? 0 ) : 59;
		if ( ! \checkdate( (int) $matches[3], (int) $matches[4], (int) $matches[1] ) || $hour > 23 || $minute > 59 || $second > 59 ) {
			return null;
		}

		return ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Taipei' ) ) )
			->setDate( (int) $matches[1], (int) $matches[3], (int) $matches[4] )
			->setTime( $hour, $minute, $second )
			->getTimestamp();
	}

	/**
	 * 依顯示順序排列的欄位；空值不列出
	 *
	 * @return array<int, array{label: string, value: string, copyable: bool}>
	 */
	public function get_rows(): array {
		$rows = [
			[ \__( '付款方式', 'power_checkout' ), $this->method, false ],
			[ \__( '銀行代碼', 'power_checkout' ), $this->bank_code, false ],
			[ \__( '繳費超商', 'power_checkout' ), $this->store, false ],
			[ $this->code_label, $this->code, true ],
			[ \__( '條碼一', 'power_checkout' ), $this->barcode_1, false ],
			[ \__( '條碼二', 'power_checkout' ), $this->barcode_2, false ],
			[ \__( '條碼三', 'power_checkout' ), $this->barcode_3, false ],
			[ \__( '繳費期限', 'power_checkout' ), $this->expire, false ],
		];

		$result = [];
		foreach ( $rows as [ $label, $value, $copyable ] ) {
			if ( '' === $value ) {
				continue;
			}
			$result[] = [
				'label'    => $label,
				'value'    => $value,
				'copyable' => $copyable,
			];
		}

		return $result;
	}
}
