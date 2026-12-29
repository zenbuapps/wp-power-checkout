<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Helpers;

/**
 * 訂單上已處理完的付款（入帳或已留備註），以平台交易編號記錄；同一筆重送時不再改訂單
 *
 * 入帳前先 begin()，確認狀態寫進資料庫後才 add()：有紀錄但沒有這一筆，就知道是入帳中斷，重送時要補完。
 * 綠界與 PayNow 在這之前已有各自的紀錄（EcpayMetaKeys / PaynowMetaKeys），不使用這個類別。
 */
final class HandledPayments {

	/** @var string 訂單 meta：交易編號陣列；沒有這個 meta = 舊版入帳，或還沒收過款 */
	public const META_KEY = '_pc_handled_payments';

	/** @param \WC_Order $order 訂單 */
	public function __construct( private readonly \WC_Order $order ) {
	}

	/** @return array<int, string> 已處理完的交易編號 */
	public function get_all(): array {
		$value = $this->order->get_meta( self::META_KEY );
		return \is_array( $value ) ? \array_values( \array_filter( $value, 'is_string' ) ) : [];
	}

	/** @return bool 是否有紀錄（false = 舊版入帳，或還沒收過款） */
	public function has_record(): bool {
		return $this->order->meta_exists( self::META_KEY );
	}

	/**
	 * 這筆是否已經處理完；舊版入帳的訂單沒有紀錄，看交易編號與付款時間
	 *
	 * @param string $transaction_id 交易編號
	 * @return bool
	 */
	public function contains( string $transaction_id ): bool {
		return '' !== $transaction_id && \in_array( $transaction_id, $this->has_record() ? $this->get_all() : $this->get_legacy(), true );
	}

	/**
	 * 開始處理一筆付款，請在寫入付款明細前呼叫
	 *
	 * @return void
	 * @throws \RuntimeException 沒有寫進資料庫（之後會分不出入帳中斷與舊版入帳，所以不可繼續）
	 */
	public function begin(): void {
		if ( $this->has_record() ) {
			return;
		}
		$this->save( $this->get_legacy() );
		if ( ! ( new self( OrderLock::fresh( $this->order ) ) )->has_record() ) {
			throw new \RuntimeException( "訂單 #{$this->order->get_id()} 的付款紀錄沒有寫進資料庫" );
		}
	}

	/**
	 * 這筆已處理完
	 *
	 * @param string $transaction_id 交易編號
	 * @return void
	 */
	public function add( string $transaction_id ): void {
		if ( '' !== $transaction_id && ! ( $this->has_record() && $this->contains( $transaction_id ) ) ) {
			$this->save( \array_values( \array_unique( [ ...( $this->has_record() ? $this->get_all() : $this->get_legacy() ), $transaction_id ] ) ) );
		}
	}

	/** @return array<int, string> 舊版已入帳的交易編號 */
	private function get_legacy(): array {
		$transaction_id = (string) $this->order->get_transaction_id();
		return '' !== $transaction_id && null !== $this->order->get_date_paid() ? [ $transaction_id ] : [];
	}

	/**
	 * @param array<int, string> $transaction_ids 交易編號
	 * @return void
	 */
	private function save( array $transaction_ids ): void {
		$this->order->update_meta_data( self::META_KEY, $transaction_ids );
		$this->order->save_meta_data();
	}
}
