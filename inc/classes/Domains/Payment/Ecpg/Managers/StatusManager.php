<?php
/**
 * 綠界站內付 2.0（ECPG）StatusManager
 *
 * 依 ReturnURL 幕後通知（已解密的 Data）的 RtnCode（整數）轉換訂單狀態：
 *  - 取號通知（RtnCode 2 / 10100073，或 RtnCode 1 但 TradeStatus 0 的 ATM / 超商）→ 只存繳費資訊，不改狀態
 *  - RtnCode === 1（付款成功）→ 處理中；金額與訂單不符 → 款項已收，轉保留請商家處理
 *  - 其他 RtnCode（付款失敗）→ 維持等待付款，記錄 RtnCode / RtnMsg
 *
 * ⚠️ 與 AIO StatusManager 的關鍵差異：AIO（CMV 類）RtnCode 為「字串」'1'；
 * 站內付 2.0（AES-JSON 類）解密後 RtnCode 為「整數」1，故本 Manager 以整數比對，
 * 不可共用 AIO StatusManager（型別比對不同會永遠失敗）。
 *
 * @see .claude/skills/ECPay-API-Skill/guides/02-payment-ecpg.md §RtnCode 整數
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Ecpg\Managers;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Domains\Payment\Ecpg\Services\EcpgGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\OrderStatus;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\WpUtils\Classes\WP;

/** 綠界站內付 2.0 StatusManager */
final class StatusManager {

	/**
	 * Constructor
	 *
	 * @param array<string, mixed> $_payload ReturnURL 解密後的 Data（業務資料）
	 * @param \WC_Order            $order    訂單
	 */
	public function __construct(
		private readonly array $_payload,
		private readonly \WC_Order $order,
	) {}

	/**
	 * 依 RtnCode（整數）更新訂單狀態
	 *
	 * @return void
	 */
	public function update_order_status(): void {
		// 取號通知不是付款結果：不可當成已付款，也不可記成付款失敗
		if ( OfflinePaymentManager::is_code_issued_notice( $this->_payload ) ) {
			OfflinePaymentManager::handle_code_issued_notice( $this->order, $this->_payload );
			PendingPaymentWindow::close( $this->order, $this->get_trade_no() );
			return;
		}

		$rtn_code = (int) ( $this->_payload['RtnCode'] ?? 0 );
		$rtn_msg  = (string) ( $this->_payload['RtnMsg'] ?? '' );

		$trade_no   = $this->get_trade_no();
		$is_matched = $this->is_amount_matched();
		if ( 1 === $rtn_code && ! $is_matched && PendingPaymentWindow::is_held( $this->order, $trade_no ) ) {
			return; // 同一筆重送
		}

		// 顧客已改選別家付款，或訂單已因另一筆收款保留，先前的刷卡才失敗：只留備註，不動訂單目前的付款狀態
		if ( 1 !== $rtn_code && ( EcpgGateway::ID !== $this->order->get_payment_method() || PendingPaymentWindow::is_held_by_other( $this->order, $trade_no ) ) ) {
			$this->order->add_order_note( \sprintf( '綠界站內付先前的付款失敗，RtnCode：%d，RtnMsg：%s', $rtn_code, $rtn_msg ) );
			PendingPaymentWindow::close( $this->order, $this->get_trade_no() );
			return;
		}

		$meta_keys = new EcpayMetaKeys( $this->order );
		if ( 1 === $rtn_code ) {
			$meta_keys->begin_handling();
		}

		// 寫入付款明細（沿用 AIO 的 EcpayMetaKeys，key 為 _pc_ecpay_payment_detail）
		$meta_keys->update_payment_detail( $this->_payload );

		// order note 記錄付款明細
		$note = WP::array_to_html(
			$this->_payload,
			[ 'title' => '綠界站內付 2.0 付款結果通知' ]
		);
		$this->order->add_order_note( $note );

		$order_status = ( 1 === $rtn_code ) ? OrderStatus::PROCESSING : OrderStatus::PENDING;

		if ( OrderStatus::PENDING === $order_status ) {
			$this->order->add_order_note(
				\sprintf( '綠界站內付付款失敗，RtnCode：%d，RtnMsg：%s', $rtn_code, $rtn_msg )
			);
			// 刷過的編號不能再送：完成頁不再顯示付款畫面，改為「前往付款」取得新編號
			if ( $trade_no === ( new EcpayMetaKeys( $this->order ) )->get_trade_no() ) {
				EcpgGateway::delete_ecpg_token( $this->order );
			}
		}

		if ( OrderStatus::PROCESSING === $order_status ) {
			PendingPaymentWindow::restore_payment_method( $this->order, EcpgGateway::ID, '綠界站內付' );
			$this->record_paid_trade_no();

			// 安全：綠界回傳金額（OrderInfo.TradeAmt）與訂單總額不符 → 絕不自動完成付款；款項已收，轉保留請商家處理
			if ( ! $is_matched ) {
				$order_info = $this->_payload['OrderInfo'] ?? [];
				PendingPaymentWindow::hold(
					$this->order,
					EcpgGateway::ID,
					'綠界站內付',
					$trade_no,
					(string) $this->get_notified_amount(),
					$this->get_order_amount(),
					\is_array( $order_info ) ? (string) ( $order_info['TradeNo'] ?? '' ) : ''
				);
				return;
			}
		}

		$is_updated = $this->order->update_status( $order_status->value );
		if ( OrderStatus::PROCESSING === $order_status && $is_updated ) {
			$meta_keys->add_handled_trade_no( $trade_no );
		}
		PendingPaymentWindow::close( $this->order, $trade_no );
	}

	/**
	 * 付款成功：把「實際付款成功」的 MerchantTradeNo 寫回 `_pc_ecpay_trade_no`
	 *
	 * 每次付款嘗試都換新編號（EcpgApiClient::start_trade_attempt），付款成功的可能不是最近一次的編號
	 * （例：舊分頁的 3DS 晚完成）。退款 DoAction 以 `_pc_ecpay_trade_no` 當 MerchantTradeNo、TradeNo 取自本次寫入的付款明細，
	 * 兩者須成對。其他編號仍留在歷史，callback 照樣反查得到。比照 AIO StatusManager::record_paid_trade_no。
	 *
	 * @return void
	 */
	private function record_paid_trade_no(): void {
		$paid_trade_no = $this->get_trade_no();
		$meta_keys     = new EcpayMetaKeys( $this->order );
		if ( '' === $paid_trade_no || $paid_trade_no === $meta_keys->get_trade_no() ) {
			return;
		}

		$meta_keys->settle_trade_no( $paid_trade_no );
	}

	/** @return string 這筆付款的 MerchantTradeNo（站內付為巢狀，容錯扁平） */
	private function get_trade_no(): string {
		$order_info = $this->_payload['OrderInfo'] ?? [];
		$trade_no   = \is_array( $order_info ) ? (string) ( $order_info['MerchantTradeNo'] ?? '' ) : '';
		return '' !== $trade_no ? $trade_no : (string) ( $this->_payload['MerchantTradeNo'] ?? '' );
	}

	/**
	 * 比對綠界回傳金額（OrderInfo.TradeAmt）是否等於訂單應收總額
	 *
	 * @return bool
	 */
	private function is_amount_matched(): bool {
		return $this->get_notified_amount() === $this->get_order_amount();
	}

	/**
	 * 取得綠界回傳金額（站內付 2.0 為巢狀 OrderInfo.TradeAmt，容錯扁平 TradeAmt）
	 *
	 * @return int
	 */
	private function get_notified_amount(): int {
		$order_info = $this->_payload['OrderInfo'] ?? [];
		if ( \is_array( $order_info ) && isset( $order_info['TradeAmt'] ) ) {
			return (int) $order_info['TradeAmt'];
		}
		return (int) ( $this->_payload['TradeAmt'] ?? 0 );
	}

	/**
	 * 取得訂單應收金額（整數新台幣）
	 *
	 * @return int
	 */
	private function get_order_amount(): int {
		return (int) \ceil( (float) $this->order->get_total() );
	}
}
