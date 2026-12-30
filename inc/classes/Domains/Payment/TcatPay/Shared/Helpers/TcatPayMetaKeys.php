<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers;

use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Enums\TcatPayMethod;

/**
 * 黑貓PAY 訂單 meta（HPOS-aware：一律 $order->get_meta / update_meta_data）
 *
 * | Key | 說明 |
 * |---|---|
 * | `_pc_tcat_pay_trade_no` | 目前嘗試的 cust_order_no |
 * | `_pc_tcat_pay_trade_no_history` | 每次嘗試一筆 meta row（非唯一 key），APN / 導轉反查用 |
 * | `_pc_tcat_pay_method` | 子方式 credit / cvs_ibon / atm |
 * | `_pc_tcat_pay_charge_amount` | 送平台的金額快照（元，整數）；金額守衛與退款 order_amount 依據 |
 * | `_pc_tcat_pay_payment_url` | COCS 刷卡短網址 |
 * | `_pc_tcat_pay_payment_url_at` | 顧客前往刷卡頁的時間；改用別家付款最多等 30 分鐘，由此起算 |
 * | `_pc_tcat_pay_returned` | 刷卡成功導回（驗章正確）的交易編號 => `1` 結果未定 / `0` 已確認失敗（ReturnedPaymentManager） |
 * | `_pc_tcat_pay_payment_info` | CVS / ATM 取號資訊（ibon_code / virtual_account / expire_date…） |
 * | `_pc_tcat_pay_code_history` | 每次取號一筆 meta row（trade_no / method / expire_date）；取號後改刷卡，舊代碼仍可繳費 |
 * | `_pc_tcat_pay_payment_detail` | 平台查詢確認已付款時的查詢結果 |
 * | `_pc_tcat_pay_processed_status` | 冪等：已處理的 `"{cust_order_no}:{status}"` |
 * | `_pc_tcat_pay_reconcile_round` | 自動補單已執行的查詢輪次（TcatPayReconcileJob 退避依據） |
 * | `_pc_tcat_pay_reconcile_failures` | 自動補單連續查詢失敗次數 |
 */
final class TcatPayMetaKeys {

	public const TRADE_NO_KEY           = '_pc_tcat_pay_trade_no';
	public const TRADE_NO_HISTORY_KEY   = '_pc_tcat_pay_trade_no_history';
	public const METHOD_KEY             = '_pc_tcat_pay_method';
	public const CHARGE_AMOUNT_KEY      = '_pc_tcat_pay_charge_amount';
	public const PAYMENT_URL_KEY        = '_pc_tcat_pay_payment_url';
	public const PAYMENT_URL_AT_KEY     = '_pc_tcat_pay_payment_url_at';
	public const RETURNED_KEY           = '_pc_tcat_pay_returned';
	public const PAYMENT_INFO_KEY       = '_pc_tcat_pay_payment_info';
	public const CODE_HISTORY_KEY       = '_pc_tcat_pay_code_history';
	public const PAYMENT_DETAIL_KEY     = '_pc_tcat_pay_payment_detail';
	public const PROCESSED_STATUS_KEY   = '_pc_tcat_pay_processed_status';
	public const RECONCILE_ROUND_KEY    = '_pc_tcat_pay_reconcile_round';
	public const RECONCILE_FAILURES_KEY = '_pc_tcat_pay_reconcile_failures';

	/** @var int 冪等陣列保留筆數 */
	private const MAX_PROCESSED = 50;

	/**
	 * Constructor
	 *
	 * @param \WC_Order $order 訂單
	 */
	public function __construct( private readonly \WC_Order $order ) {
	}

	/**
	 * 開始新的付款嘗試：寫入目前編號、追加歷史、記錄金額快照
	 *
	 * @param string $trade_no 交易編號
	 * @param int    $amount   送平台金額（元）
	 * @return void
	 */
	public function start_attempt( string $trade_no, int $amount ): void {
		$this->order->update_meta_data( self::TRADE_NO_KEY, $trade_no );
		if ( ! \in_array( $trade_no, $this->get_trade_no_history(), true ) ) {
			$this->order->add_meta_data( self::TRADE_NO_HISTORY_KEY, $trade_no );
		}
		$this->order->update_meta_data( self::CHARGE_AMOUNT_KEY, (string) $amount );
		$this->order->delete_meta_data( self::PAYMENT_URL_KEY ); // 上一次的刷卡頁；建單失敗時才不會誤以為這次已開啟刷卡頁
		$this->order->delete_meta_data( self::PAYMENT_URL_AT_KEY );
		$this->order->save();
	}

	/**
	 * 實際收款的是先前的付款嘗試：把目前編號改成它，之後的查詢與退款才會對到
	 *
	 * @param string $trade_no 交易編號
	 * @return void
	 */
	public function settle_trade_no( string $trade_no ): void {
		if ( $trade_no !== $this->get_trade_no() && $this->owns_trade_no( $trade_no ) ) {
			$this->order->update_meta_data( self::TRADE_NO_KEY, $trade_no );
			$this->order->save();
		}
	}

	/** @return string 目前交易編號 */
	public function get_trade_no(): string {
		return self::to_string( $this->order->get_meta( self::TRADE_NO_KEY ) );
	}

	/** @return array<int, string> 所有嘗試過的交易編號 */
	public function get_trade_no_history(): array {
		$values = [];
		$rows   = $this->order->get_meta( self::TRADE_NO_HISTORY_KEY, false );
		foreach ( \is_array( $rows ) ? $rows : [] as $meta ) {
			$value = self::to_string( $meta instanceof \WC_Meta_Data ? ( $meta->get_data()['value'] ?? '' ) : $meta );
			if ( '' !== $value ) {
				$values[] = $value;
			}
		}
		return $values;
	}

	/**
	 * 交易編號是否屬於本訂單（目前或歷史）
	 *
	 * @param string $trade_no 交易編號
	 * @return bool
	 */
	public function owns_trade_no( string $trade_no ): bool {
		return '' !== $trade_no
		&& ( $trade_no === $this->get_trade_no() || \in_array( $trade_no, $this->get_trade_no_history(), true ) );
	}

	/** @return string 子方式 */
	public function get_method(): string {
		return self::to_string( $this->order->get_meta( self::METHOD_KEY ) );
	}

	/**
	 * @param string $method 子方式
	 * @return void
	 */
	public function update_method( string $method ): void {
		$this->order->update_meta_data( self::METHOD_KEY, $method );
		$this->order->save();
	}

	/** @return int 送平台金額快照（無快照時退回訂單總額四捨五入） */
	public function get_charge_amount(): int {
		$value = $this->order->get_meta( self::CHARGE_AMOUNT_KEY );
		return \is_numeric( $value ) ? (int) $value : (int) \round( (float) $this->order->get_total() );
	}

	/**
	 * 改成平台上的實際金額（收款金額與訂單不符時）
	 *
	 * @param int $amount 金額（元）
	 * @return void
	 */
	public function update_charge_amount( int $amount ): void {
		$this->order->update_meta_data( self::CHARGE_AMOUNT_KEY, (string) $amount );
		$this->order->save();
	}

	/** @return string COCS 刷卡短網址 */
	public function get_payment_url(): string {
		return self::to_string( $this->order->get_meta( self::PAYMENT_URL_KEY ) );
	}

	/** @return int 目前這筆前往刷卡頁的時間（0 = 舊版建立的訂單，沒有記錄） */
	public function get_payment_url_at(): int {
		$value = $this->order->get_meta( self::PAYMENT_URL_AT_KEY );
		return \is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * 取得刷卡網址（隨即把顧客導向刷卡頁，因此同時記下時間）
	 *
	 * @param string $url 刷卡短網址
	 * @return void
	 */
	public function update_payment_url( string $url ): void {
		$this->order->update_meta_data( self::PAYMENT_URL_KEY, $url );
		$this->order->update_meta_data( self::PAYMENT_URL_AT_KEY, (string) \time() );
		$this->order->save();
	}

	/** @return array<array-key, bool> 刷卡成功導回過的交易編號 => 結果是否還沒確定 */
	public function get_returned(): array {
		return \array_map( static fn( mixed $value ): bool => '1' === $value, self::to_array( $this->order->get_meta( self::RETURNED_KEY ) ) );
	}

	/**
	 * 記錄刷卡成功導回的交易編號
	 *
	 * @param string $trade_no     交易編號
	 * @param bool   $is_undecided 結果是否還沒確定
	 * @return void
	 */
	public function update_returned( string $trade_no, bool $is_undecided ): void {
		$values              = self::to_array( $this->order->get_meta( self::RETURNED_KEY ) );
		$values[ $trade_no ] = $is_undecided ? '1' : '0';
		$this->order->update_meta_data( self::RETURNED_KEY, $values );
		$this->order->save_meta_data();
	}

	/** @return array<string, mixed> 取號資訊 */
	public function get_payment_info(): array {
		return self::to_array( $this->order->get_meta( self::PAYMENT_INFO_KEY ) );
	}

	/**
	 * @param array<string, mixed> $info 取號資訊
	 * @return void
	 */
	public function update_payment_info( array $info ): void {
		$this->order->update_meta_data( self::PAYMENT_INFO_KEY, $info );
		$this->order->save();

		/**
		 * 訂單的取號繳費資訊（ATM 帳號 / 超商代碼 / 條碼與期限）已寫入
		 *
		 * @param \WC_Order $order 訂單
		 */
		\do_action( 'power_checkout_payment_info_updated', $this->order );
	}

	/**
	 * 取號成功：保存取號資訊，並記下這個交易編號是哪一種取號、何時到期
	 *
	 * @param string               $trade_no 交易編號
	 * @param string               $method   子方式
	 * @param array<string, mixed> $info     取號資訊
	 * @return void
	 */
	public function add_code( string $trade_no, string $method, array $info ): void {
		$this->order->add_meta_data(
			self::CODE_HISTORY_KEY,
			[
				'trade_no'    => $trade_no,
				'method'      => $method,
				'expire_date' => self::to_string( $info['expire_date'] ?? '' ),
			]
		);
		$this->update_payment_info( $info );
	}

	/**
	 * 這張訂單取過的所有號碼（舊到新）
	 *
	 * 舊版沒有逐筆紀錄，由取號資訊上的編號補回最後一次取的號。
	 *
	 * @return array<string, array{method: string, expire_date: string}> 交易編號 => 子方式與期限
	 */
	public function get_codes(): array {
		$codes = [];
		$info  = $this->get_payment_info();
		$no    = self::to_string( $info['cust_order_no'] ?? '' );
		if ( $this->owns_trade_no( $no ) ) {
			$codes[ $no ] = [
				'method'      => '' !== self::to_string( $info['virtual_account'] ?? '' ) ? TcatPayMethod::ATM->value : TcatPayMethod::CVS_IBON->value,
				'expire_date' => self::to_string( $info['expire_date'] ?? '' ),
			];
		}

		$rows    = $this->order->get_meta( self::CODE_HISTORY_KEY, false );
		$history = [];
		foreach ( \is_array( $rows ) ? $rows : [] as $meta ) {
			$row = self::to_array( $meta instanceof \WC_Meta_Data ? ( $meta->get_data()['value'] ?? null ) : $meta );
			$no  = self::to_string( $row['trade_no'] ?? '' );
			if ( '' !== $no ) {
				$history[ $no ] = [
					'method'      => self::to_string( $row['method'] ?? '' ),
					'expire_date' => self::to_string( $row['expire_date'] ?? '' ),
				];
			}
		}
		return [ ...$codes, ...$history ];
	}

	/**
	 * 這個交易編號是取號（ibon / ATM）還是刷卡：看當初怎麼建立的，不看訂單目前選的子方式
	 *
	 * @param string $trade_no 交易編號
	 * @param bool   $fallback 沒有紀錄可查時（升級前的舊編號）的答案
	 * @return bool
	 */
	public function is_code_trade( string $trade_no, bool $fallback = false ): bool {
		if ( isset( $this->get_codes()[ $trade_no ] ) ) {
			return true;
		}
		return $trade_no === $this->get_trade_no() ? ( TcatPayMethod::tryFrom( $this->get_method() )?->is_cvs() ?? false ) : $fallback;
	}

	/** @return array<string, mixed> 付款明細 */
	public function get_payment_detail(): array {
		return self::to_array( $this->order->get_meta( self::PAYMENT_DETAIL_KEY ) );
	}

	/**
	 * @param array<string, mixed> $detail 付款明細
	 * @return void
	 */
	public function update_payment_detail( array $detail ): void {
		$this->order->update_meta_data( self::PAYMENT_DETAIL_KEY, $detail );
		$this->order->save();
	}

	/** @return array<int, string> 已處理的 "{cust_order_no}:{status}" */
	public function get_processed_status(): array {
		$values = $this->order->get_meta( self::PROCESSED_STATUS_KEY );
		if ( ! \is_array( $values ) ) {
			return [];
		}
		return \array_values( \array_map( [ self::class, 'to_string' ], $values ) );
	}

	/**
	 * @param string $key "{cust_order_no}:{status}"
	 * @return bool
	 */
	public function is_processed( string $key ): bool {
		return \in_array( $key, $this->get_processed_status(), true );
	}

	/**
	 * 記錄已處理（只保留最新 MAX_PROCESSED 筆）
	 *
	 * @param string $key "{cust_order_no}:{status}"
	 * @return void
	 */
	public function add_processed_status( string $key ): void {
		$values = $this->get_processed_status();
		if ( \in_array( $key, $values, true ) ) {
			return;
		}
		$values[] = $key;
		$this->order->update_meta_data( self::PROCESSED_STATUS_KEY, \array_slice( $values, -self::MAX_PROCESSED ) );
		$this->order->save();
	}

	/** @return int 自動補單已執行的查詢輪次 */
	public function get_reconcile_round(): int {
		$value = $this->order->get_meta( self::RECONCILE_ROUND_KEY );
		return \is_numeric( $value ) ? (int) $value : 0;
	}

	/** @return int 自動補單連續查詢失敗次數 */
	public function get_reconcile_failures(): int {
		$value = $this->order->get_meta( self::RECONCILE_FAILURES_KEY );
		return \is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * 寫入自動補單狀態
	 *
	 * @param int $round    已執行的查詢輪次
	 * @param int $failures 連續查詢失敗次數
	 * @return void
	 */
	public function update_reconcile_state( int $round, int $failures ): void {
		$this->order->update_meta_data( self::RECONCILE_ROUND_KEY, (string) $round );
		$this->order->update_meta_data( self::RECONCILE_FAILURES_KEY, (string) $failures );
		$this->order->save();
	}

	/**
	 * 以交易編號（歷史任一筆）反查黑貓PAY訂單
	 *
	 * 不從編號 parse 訂單 ID（不信任外部字串）；只認付款方式仍是 tcat_pay 的訂單。
	 *
	 * @param string $trade_no 交易編號
	 * @return \WC_Order|null
	 */
	public static function get_order_by_trade_no( string $trade_no ): ?\WC_Order {
		if ( '' === $trade_no ) {
			return null;
		}

		$orders = \wc_get_orders(
			[
				'limit'      => 2,
				'meta_key'   => self::TRADE_NO_HISTORY_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $trade_no, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			]
		);
		if ( ! \is_array( $orders ) || 1 !== \count( $orders ) ) {
			return null;
		}

		// 不比對訂單目前的付款方式：顧客送出後可能又改選別家，款項仍要認得（編號由我方寫入，入帳前還會向平台查詢）
		return \reset( $orders );
	}

	/**
	 * @param mixed $value 值
	 * @return string
	 */
	private static function to_string( mixed $value ): string {
		return \is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * @param mixed $value 值
	 * @return array<string, mixed>
	 */
	private static function to_array( mixed $value ): array {
		if ( ! \is_array( $value ) ) {
			return [];
		}
		/** @var array<string, mixed> $value */
		return $value;
	}
}
