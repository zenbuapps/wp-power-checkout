<?php
/**
 * 信用卡智慧退款狀態（金流交易查詢 → 退款路徑判定結果）
 *
 * 綠界 AIO / 綠界 ECPG / PAYUNi UNi Embed 共用的純值物件，由各金流的 RefundRouter::resolve() 建構。
 * to_array() 與藍新 MpgRefundState 同一組鍵（REST power-checkout/v1/refund/state，前端 utils/refund-state.ts）。
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\DTOs;

use J7\PowerCheckout\Domains\Payment\Shared\Enums\SmartRefundMode;
use J7\PowerCheckout\Shared\Errors\ErrorCode;
use J7\PowerCheckout\Shared\Errors\NormalizedError;

/** 信用卡智慧退款狀態 */
final class SmartRefundStateDTO {

	/**
	 * Constructor
	 *
	 * @param SmartRefundMode       $mode              退款路徑
	 * @param int                   $authorized_amount 授權金額（取消授權 / 放棄用）
	 * @param int|null              $refundable_amount 金流剩餘可退金額（REFUND / CANCEL_CLOSE_OR_REFUND 才有值）
	 * @param string                $reason            給商家看的說明（UNAVAILABLE 為不能退的原因）
	 * @param array<string, string> $statuses          金流狀態原值（例：close_status / trade_status），一併回給後台
	 */
	public function __construct(
		public readonly SmartRefundMode $mode,
		public readonly int $authorized_amount = 0,
		public readonly ?int $refundable_amount = null,
		public readonly string $reason = '',
		public readonly array $statuses = [],
	) {
	}

	/**
	 * 本次退款金額的上限（取消授權 = 授權金額；退款 = 剩餘可退；不能退 = 0；未知 = null 不限制）
	 *
	 * @return int|null
	 */
	public function max_amount(): ?int {
		return match ( true ) {
			$this->mode->is_full_only() => $this->authorized_amount,
			SmartRefundMode::REFUND === $this->mode, SmartRefundMode::CANCEL_CLOSE_OR_REFUND === $this->mode => $this->refundable_amount,
			SmartRefundMode::UNAVAILABLE === $this->mode => 0,
			default => null,
		};
	}

	/**
	 * 是否為「整筆」：本次金額（新台幣整數，無條件進位）等於授權金額，且金流端還沒退過
	 *
	 * @param int $amt 本次退款金額（已進位）
	 * @return bool
	 */
	public function is_full_amount( int $amt ): bool {
		$untouched = null === $this->refundable_amount || $this->refundable_amount === $this->authorized_amount;
		return $amt === $this->authorized_amount && $untouched;
	}

	/**
	 * 依交易狀態檢查本次退款金額（不發 API）
	 *
	 * @param float  $amount         本次退款金額（WC 計算）
	 * @param string $provider_id    金流 ID（錯誤上下文）
	 * @param string $provider_name  金流名稱（訊息用）
	 * @param string $capture_hint   部分退款要先請款的做法（完整一句，例：請先在訂單動作執行「…請款」，請款完成後再退）
	 * @return \WP_Error|null 不允許時回正規化錯誤；允許回 null
	 */
	public function validate( float $amount, string $provider_id, string $provider_name, string $capture_hint ): ?\WP_Error {
		$amt     = (int) \ceil( $amount ); // 與 API 送出的金額一致（新台幣整數，無條件進位）
		$context = [ 'provider' => $provider_id ];

		if ( SmartRefundMode::UNAVAILABLE === $this->mode ) {
			return NormalizedError::from( ErrorCode::CONFLICT, $this->reason, $context );
		}

		if ( $this->mode->is_full_only() && $amt !== $this->authorized_amount ) {
			return NormalizedError::from(
				ErrorCode::VALIDATION,
				\sprintf(
					/* translators: 1: 金流名稱 2: 授權金額 3: 本次退款金額 4: 先請款的做法 */
					\__( '這筆刷卡還沒請款，%1$s 只能整筆取消授權（%2$d 元），不能只退 %3$d 元。要部分退款，%4$s', 'power_checkout' ),
					$provider_name,
					$this->authorized_amount,
					$amt,
					$capture_hint
				),
				$context
			);
		}

		$max = $this->max_amount();
		if ( ( SmartRefundMode::REFUND === $this->mode || SmartRefundMode::CANCEL_CLOSE_OR_REFUND === $this->mode ) && null !== $max && $amt > $max ) {
			return NormalizedError::from(
				ErrorCode::VALIDATION,
				\sprintf(
					/* translators: 1: 金流名稱 2: 剩餘可退 3: 本次退款金額 */
					\__( '%1$s 這筆交易剩餘可退 %2$d 元，不能退 %3$d 元', 'power_checkout' ),
					$provider_name,
					$max,
					$amt
				),
				$context
			);
		}

		return null;
	}

	/**
	 * 查詢結果的訂單備註
	 *
	 * @param string $provider_name 金流名稱
	 * @return string
	 */
	public function note( string $provider_name ): string {
		if ( SmartRefundMode::UNKNOWN === $this->mode ) {
			return "⚠️ {$provider_name}交易查詢失敗或沒有請款狀態，沿用直接退款。{$this->reason}";
		}
		$pairs = [];
		foreach ( $this->statuses as $key => $value ) {
			$pairs[] = "{$key}={$value}";
		}
		return \sprintf(
			'%1$s交易查詢：%2$s → %3$s。%4$s',
			$provider_name,
			\implode( '，', $pairs ),
			SmartRefundMode::UNAVAILABLE === $this->mode ? '不送出' : "改走「{$this->mode->label()}」",
			$this->reason
		);
	}

	/**
	 * 給後台 UI 的陣列（REST refund/state）
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return [
			'mode'            => $this->mode->value,
			'label'           => $this->mode->label(),
			'can_refund'      => SmartRefundMode::UNAVAILABLE !== $this->mode,
			'partial_allowed' => ! $this->mode->is_full_only() && SmartRefundMode::UNAVAILABLE !== $this->mode,
			'max_amount'      => $this->max_amount(),
			'reason'          => $this->reason,
		] + $this->statuses;
	}
}
