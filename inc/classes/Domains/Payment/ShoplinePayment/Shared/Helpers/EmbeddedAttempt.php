<?php
/**
 * EmbeddedAttempt（SLP 嵌入式：最近一次付款嘗試的狀況）
 *
 * 用來判斷再按一次「確認付款」時該怎麼做：
 *  - trade 為空：建立交易時沒有收到明確結果。再送時沿用同一個 referenceOrderId，對方已建立的話會回 1001，不會變成兩筆
 *  - trade 有值：交易已建立，要先查詢結果才能決定可否重付
 *
 * 升級前的訂單沒有這個紀錄，視為很久以前送出：查不到結果時不擋顧客。
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Helpers;

use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Enums\ResponseStatus;

/** SLP 嵌入式最近一次付款嘗試 */
final class EmbeddedAttempt {

	/** @var string 訂單 meta */
	public const META_KEY = '_pc_slp_embedded_attempt';

	/** @var int 查不到結果時，最多擋多久不讓顧客重付（秒） */
	public const WAIT = 1800;

	/**
	 * Constructor
	 *
	 * @param string $reference referenceOrderId（空字串 = 沒有未完成的嘗試）
	 * @param string $trade     tradeOrderId（空字串 = 建立交易的結果不明）
	 * @param int    $at        送出時間
	 * @param string $status    最後一次查到的 SLP 狀態（空字串 = 還沒查到過）
	 */
	private function __construct(
		public readonly string $reference,
		public readonly string $trade,
		public readonly int $at,
		public readonly string $status,
	) {
	}

	/**
	 * @param \WC_Order $order 訂單
	 * @return self
	 */
	public static function from_order( \WC_Order $order ): self {
		$meta = $order->get_meta( self::META_KEY );
		$meta = \is_array( $meta ) ? $meta : [];
		return new self( (string) ( $meta['ref'] ?? '' ), (string) ( $meta['trade'] ?? '' ), (int) ( $meta['at'] ?? 0 ), (string) ( $meta['status'] ?? '' ) );
	}

	/**
	 * 記錄這次嘗試；送出前與建立成功後各寫一次
	 *
	 * @param \WC_Order $order     訂單
	 * @param string    $reference referenceOrderId
	 * @param string    $trade     tradeOrderId
	 * @return void
	 */
	public static function save( \WC_Order $order, string $reference, string $trade = '' ): void {
		self::write( $order, new self( $reference, $trade, \time(), '' ) );
	}

	/**
	 * 記錄查到的狀態
	 *
	 * @param \WC_Order $order  訂單
	 * @param string    $trade  查詢的 tradeOrderId
	 * @param string    $status SLP 狀態
	 * @return void
	 */
	public static function save_status( \WC_Order $order, string $trade, string $status ): void {
		$attempt = self::from_order( $order );
		if ( '' !== $trade && $trade === $attempt->trade && $status !== $attempt->status ) {
			self::write( $order, new self( $attempt->reference, $trade, $attempt->at, $status ) );
		}
	}

	/**
	 * 明確失敗：下次付款用新編號
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function clear( \WC_Order $order ): void {
		$order->delete_meta_data( self::META_KEY );
		$order->save_meta_data();
	}

	/** @return bool 建立交易的結果不明，再送時要沿用同一編號 */
	public function is_create_unknown(): bool {
		return '' !== $this->reference && '' === $this->trade;
	}

	/** @return bool 還在等待時間內 */
	public function is_recent(): bool {
		return \time() < $this->at + self::WAIT;
	}

	/**
	 * 這個狀態下可以重新付款：還沒扣款，或已明確失敗
	 *
	 * @param string $status SLP 狀態
	 * @return bool
	 */
	public static function is_payable_status( string $status ): bool {
		return self::is_failed_status( $status ) || \in_array( ResponseStatus::tryFrom( $status ), [ ResponseStatus::CREATED, ResponseStatus::CUSTOMER_ACTION ], true );
	}

	/**
	 * 已明確失敗，之後不會再扣款
	 *
	 * @param string $status SLP 狀態
	 * @return bool
	 */
	public static function is_failed_status( string $status ): bool {
		return \in_array( ResponseStatus::tryFrom( $status ), [ ResponseStatus::FAILED, ResponseStatus::EXPIRED, ResponseStatus::CANCELLED ], true );
	}

	/**
	 * @param \WC_Order $order   訂單
	 * @param self      $attempt 嘗試
	 * @return void
	 */
	private static function write( \WC_Order $order, self $attempt ): void {
		$order->update_meta_data(
			self::META_KEY,
			[
				'ref'    => $attempt->reference,
				'trade'  => $attempt->trade,
				'at'     => $attempt->at,
				'status' => $attempt->status,
			]
		);
		$order->save_meta_data();
	}
}
