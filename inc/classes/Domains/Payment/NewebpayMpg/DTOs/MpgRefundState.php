<?php
/**
 * 藍新 MPG 信用卡退款狀態（QueryTradeInfo → 退款路徑判定結果）
 *
 * 不繼承 wp-utils DTO：純值物件，由 RefundRouter::resolve() 建構。
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\NewebpayMpg\DTOs;

use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Shared\Enums\MpgRefundMode;

/** 藍新 MPG 信用卡退款狀態 */
final class MpgRefundState {

	/**
	 * Constructor
	 *
	 * @param MpgRefundMode $mode              退款路徑
	 * @param int           $authorized_amount 授權金額（QueryTradeInfo Amt；取消授權用）
	 * @param int|null      $refundable_amount 藍新剩餘可退金額（BackBalance；僅 REFUND 有值）
	 * @param string        $reason            給商家看的說明（UNAVAILABLE 為不能退的原因）
	 * @param string        $trade_status      TradeStatus 原值
	 * @param string        $close_status      CloseStatus 原值
	 * @param string        $back_status       BackStatus 原值
	 */
	public function __construct(
		public readonly MpgRefundMode $mode,
		public readonly int $authorized_amount = 0,
		public readonly ?int $refundable_amount = null,
		public readonly string $reason = '',
		public readonly string $trade_status = '',
		public readonly string $close_status = '',
		public readonly string $back_status = '',
	) {
	}

	/**
	 * 本次退款金額的上限（取消授權 = 授權金額；退款 = 剩餘可退；未知 = null 不限制）
	 *
	 * @return int|null
	 */
	public function max_amount(): ?int {
		if ( $this->mode->is_full_only() ) {
			return $this->authorized_amount;
		}
		if ( MpgRefundMode::REFUND === $this->mode ) {
			return $this->refundable_amount;
		}
		if ( MpgRefundMode::UNAVAILABLE === $this->mode ) {
			return 0;
		}
		return null;
	}

	/**
	 * 給後台 UI 的陣列（REST refund/state）
	 *
	 * @return array{mode: string, label: string, can_refund: bool, partial_allowed: bool, max_amount: int|null, reason: string, trade_status: string, close_status: string, back_status: string}
	 */
	public function to_array(): array {
		return [
			'mode'            => $this->mode->value,
			'label'           => $this->mode->label(),
			'can_refund'      => MpgRefundMode::UNAVAILABLE !== $this->mode,
			'partial_allowed' => ! $this->mode->is_full_only() && MpgRefundMode::UNAVAILABLE !== $this->mode,
			'max_amount'      => $this->max_amount(),
			'reason'          => $this->reason,
			'trade_status'    => $this->trade_status,
			'close_status'    => $this->close_status,
			'back_status'     => $this->back_status,
		];
	}
}
