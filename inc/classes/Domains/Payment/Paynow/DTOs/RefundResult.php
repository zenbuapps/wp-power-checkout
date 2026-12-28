<?php
/**
 * PayNow 退款結果
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Paynow\DTOs;

use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Enums\PaynowRefundStatus;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowErrorMessage;

/**
 * PayNow 退款結果（開立、單筆查詢、列表共用同一種格式 RefundDto）
 *
 * 官方欄位：uuid / status / rejectReason / amount / paymentIntentId / createdAt。
 * 舊版本存下的明細可能是 id / type / RejectReason，一併接受。
 */
final class RefundResult {

	/**
	 * Constructor
	 *
	 * @param string                  $uuid       PayNow 退款編號（rf_xxx）
	 * @param PaynowRefundStatus|null $status     退款狀態；看不懂時為 null
	 * @param string                  $reason     拒絕／失敗原因（已遮罩、已補官方說明）
	 * @param float                   $amount     退款金額
	 * @param string                  $intent_id  付款意圖編號
	 * @param int                     $created_at 建立時間（timestamp；未提供或沒有標時區為 0）
	 * @param string                  $requested_reason 送出退款時填的原因（PayNow 原樣帶回）
	 */
	private function __construct(
		public readonly string $uuid,
		public readonly ?PaynowRefundStatus $status,
		public readonly string $reason,
		public readonly float $amount,
		public readonly string $intent_id,
		public readonly int $created_at,
		public readonly string $requested_reason
	) {}

	/**
	 * 由 PayNow 的 result 建立
	 *
	 * @param array<mixed> $data        退款資料
	 * @param string       $private_key 需要遮罩的金鑰
	 * @return self
	 */
	public static function from( array $data, string $private_key = '' ): self {
		$text   = static fn( string $key ): string => \is_scalar( $data[ $key ] ?? null ) ? \trim( (string) $data[ $key ] ) : '';
		$status = '' !== $text( 'status' ) ? $text( 'status' ) : $text( 'type' );
		// 沒有標時區就不知道是台灣時間還是 UTC，不可拿來比先後
		$created_at = 1 === \preg_match( '/(?:Z|[+-]\d{2}:?\d{2})$/Di', $text( 'createdAt' ) ) ? \strtotime( $text( 'createdAt' ) ) : false;
		$uuid       = '' !== $text( 'uuid' ) ? $text( 'uuid' ) : $text( 'id' );

		return new self(
			// 會用在查詢網址與備註，格式不對就當成沒有編號
			uuid: 1 === \preg_match( '/^[\w.-]{1,100}$/D', $uuid ) ? $uuid : '',
			status: PaynowRefundStatus::tryFrom( \strtolower( $status ) ),
			reason: PaynowErrorMessage::explain( PaynowErrorMessage::from_response( $data, $private_key ) ),
			amount: (float) $text( 'amount' ),
			intent_id: $text( 'paymentIntentId' ),
			created_at: false === $created_at ? 0 : $created_at,
			requested_reason: $text( 'reason' )
		);
	}

	/** @return bool 代碼表示可能會退款（R017 / R037），不論狀態都要再確認 */
	public function is_undecided(): bool {
		return PaynowErrorMessage::is_undecided( $this->reason );
	}

	/** @return bool PayNow 明確表示沒有退款 */
	public function is_failed(): bool {
		return ! $this->is_undecided() && \in_array( $this->status, [ PaynowRefundStatus::Failed, PaynowRefundStatus::Rejected, PaynowRefundStatus::ValidationError ], true );
	}

	/** @return bool PayNow 明確表示已退款 */
	public function is_success(): bool {
		return PaynowRefundStatus::Success === $this->status;
	}
}
