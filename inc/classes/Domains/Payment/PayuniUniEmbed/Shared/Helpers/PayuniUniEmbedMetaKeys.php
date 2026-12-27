<?php
/**
 * PAYUNi UNi Embed V3 專用 Order Meta Key 存取（HPOS 相容）
 *
 * 設計比照 Payuni\Shared\Helpers\PayuniMetaKeys，但所有 meta key 前綴一律改為
 * `_pc_payuni_uni_`（UPP 為 `_pc_payuni_`），確保兩個 gateway 的 order meta 完全隔離，
 * 即使以 `get_orders([meta_key => '_pc_payuni_'])` 查詢也不會誤撈 UNi Embed 資料。
 *
 * ⚠️ 全程 $order->get_meta() / update_meta_data()（HPOS 相容），禁用 get_post_meta()。
 *
 * 6 個 meta key（對齊 specs/open-issue/payuni-uni-embed-execution-plan.md §Phase 02）：
 *  - _pc_payuni_uni_trade_no       MerTradeNo（冪等鍵，merchant_trade 階段寫入，NotifyURL 反查主鍵）
 *  - _pc_payuni_uni_sdk_token      token_get 取得的 SDK_TOKEN（10 分鐘有效，供前端 SDK + merchant_trade 共用）
 *  - _pc_payuni_uni_payment_detail merchant_trade / NotifyURL 解密後授權結果（含 TradeNo / Gateway=9 / PaymentType=1）
 *  - _pc_payuni_uni_capture_status 信用卡請款 / 取消授權狀態（''｜'captured'｜'voided'｜'refunded'）
 *  - _pc_payuni_uni_credit_hash    買方 Token Hash（CreditHash，⚠️ 僅存 hash，絕不存卡號 / CVC）
 *  - _pc_payuni_uni_credit_life    買方 Token 有效日期（CreditLife，MMYY 格式）
 *  - 其餘（付款記錄 / 查詢時間 / 對帳輪次 / 已留備註）見各常數說明
 *
 * @see .claude/skills/payuni-uni-embed-v3/SKILL.md
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Helpers;

/** PAYUNi UNi Embed V3 Order Meta Key 存取 Helper */
final class PayuniUniEmbedMetaKeys {

	/** @var string MerTradeNo（冪等鍵） */
	public const TRADE_NO = '_pc_payuni_uni_trade_no';

	/** @var string token_get 取得的 SDK_TOKEN（10 分鐘有效，供前端 SDK） */
	public const SDK_TOKEN = '_pc_payuni_uni_sdk_token';

	/** @var string 授權結果明細（merchant_trade / NotifyURL 解密後） */
	public const PAYMENT_DETAIL = '_pc_payuni_uni_payment_detail';

	/** @var string 請款 / 取消授權狀態機（''｜'captured'｜'voided'｜'refunded'） */
	public const CAPTURE_STATUS = '_pc_payuni_uni_capture_status';

	/** @var string 買方 Token Hash（CreditHash，⚠️ 僅存 hash，絕不存卡號 / CVC） */
	public const CREDIT_HASH = '_pc_payuni_uni_credit_hash';

	/** @var string 買方 Token 有效日期（CreditLife，MMYY） */
	public const CREDIT_LIFE = '_pc_payuni_uni_credit_life';

	/** @var string 每次付款的記錄（由舊到新；結構見 AttemptManager），舊編號之後才成功時據此找回訂單 */
	public const ATTEMPTS = '_pc_payuni_uni_attempts';

	/** @var string 最近一次在付款流程中查詢 PAYUNi 的時間（頻率限制） */
	public const CHECKED_AT = '_pc_payuni_uni_checked_at';

	/** @var string 背景對帳已完成輪次 */
	public const RECONCILE_ROUND = '_pc_payuni_uni_reconcile_round';

	/** @var string 已留過「重複付款 / 金額不符」備註的 TradeNo，同一筆只留一次 */
	public const NOTED_TRADES = '_pc_payuni_uni_noted_trades';

	/** @var string 最近幾次向 PAYUNi 取 token 的時間（每張訂單的頻率限制） */
	public const TOKEN_FETCHES = '_pc_payuni_uni_token_fetches';

	/** Constructor */
	public function __construct(
		private readonly \WC_Order $order,
	) {}

	/** @return string 取得 MerTradeNo（未設定回空字串） */
	public function get_trade_no(): string {
		return (string) ( $this->order->get_meta( self::TRADE_NO ) ?: '' );
	}

	/**
	 * 儲存 MerTradeNo（冪等鍵）
	 *
	 * @param string $value MerTradeNo
	 * @return void
	 */
	public function update_trade_no( string $value ): void {
		$this->order->update_meta_data( self::TRADE_NO, $value );
		$this->order->save_meta_data();
	}

	/** @return string 取得 SDK_TOKEN（未設定回空字串） */
	public function get_sdk_token(): string {
		return (string) ( $this->order->get_meta( self::SDK_TOKEN ) ?: '' );
	}

	/**
	 * 儲存 SDK_TOKEN（token_get 成功後寫入，供前端 SDK 收卡）
	 *
	 * @param string $value SDK_TOKEN
	 * @return void
	 */
	public function update_sdk_token( string $value ): void {
		$this->order->update_meta_data( self::SDK_TOKEN, $value );
		$this->order->save_meta_data();
	}

	/** @return array<string, mixed> 取得授權結果明細（未設定回空陣列） */
	public function get_payment_detail(): array {
		$value = $this->order->get_meta( self::PAYMENT_DETAIL ) ?: [];
		return \is_array( $value ) ? $value : [];
	}

	/**
	 * 儲存授權結果明細
	 *
	 * @param array<string, mixed> $value 授權結果明細（PAYUNi 回傳）
	 * @return void
	 */
	public function update_payment_detail( array $value ): void {
		$this->order->update_meta_data( self::PAYMENT_DETAIL, $value );
		$this->order->save_meta_data();
	}

	/** @return string 取得請款 / 取消授權狀態（未設定回空字串） */
	public function get_capture_status(): string {
		return (string) ( $this->order->get_meta( self::CAPTURE_STATUS ) ?: '' );
	}

	/**
	 * 儲存請款 / 取消授權狀態機
	 *
	 * 值集：''（未請款）｜'captured' 已請款｜'voided' 已取消授權｜'refunded' 已退款。
	 *
	 * @param string $value 狀態機值
	 * @return void
	 */
	public function update_capture_status( string $value ): void {
		$this->order->update_meta_data( self::CAPTURE_STATUS, $value );
		$this->order->save_meta_data();
	}

	/** @return string 取得買方 Token Hash（未設定回空字串） */
	public function get_credit_hash(): string {
		return (string) ( $this->order->get_meta( self::CREDIT_HASH ) ?: '' );
	}

	/**
	 * 儲存買方 Token Hash（CreditHash）
	 *
	 * ⚠️ 僅允許儲存 PAYUNi 回傳的 CreditHash（壓碼後的 Token），絕不存卡號 / CVC。
	 *
	 * @param string $value CreditHash
	 * @return void
	 */
	public function update_credit_hash( string $value ): void {
		$this->order->update_meta_data( self::CREDIT_HASH, $value );
		$this->order->save_meta_data();
	}

	/** @return string 取得買方 Token 有效日期（未設定回空字串） */
	public function get_credit_life(): string {
		return (string) ( $this->order->get_meta( self::CREDIT_LIFE ) ?: '' );
	}

	/**
	 * 儲存買方 Token 有效日期（CreditLife，MMYY）
	 *
	 * @param string $value CreditLife（MMYY 格式）
	 * @return void
	 */
	public function update_credit_life( string $value ): void {
		$this->order->update_meta_data( self::CREDIT_LIFE, $value );
		$this->order->save_meta_data();
	}

	/** @return array<int, array{no: string, token_id: string, token_at: int, sent_at: int, amount: int, state: string, mer_id: string, mode: string, legacy: int, last_status: string, noted: string}> 每次付款的記錄（由舊到新） */
	public function get_attempts(): array {
		$value    = $this->order->get_meta( self::ATTEMPTS );
		$attempts = [];
		foreach ( \is_array( $value ) ? $value : [] as $attempt ) {
			if ( ! \is_array( $attempt ) ) {
				continue;
			}
			$attempts[] = [
				'no'          => (string) ( $attempt['no'] ?? '' ),
				'token_id'    => (string) ( $attempt['token_id'] ?? '' ),
				'token_at'    => (int) ( $attempt['token_at'] ?? 0 ),
				'sent_at'     => (int) ( $attempt['sent_at'] ?? 0 ),
				'amount'      => (int) ( $attempt['amount'] ?? 0 ),
				'state'       => (string) ( $attempt['state'] ?? '' ),
				'mer_id'      => (string) ( $attempt['mer_id'] ?? '' ),
				'mode'        => (string) ( $attempt['mode'] ?? '' ),
				'legacy'      => (int) ( $attempt['legacy'] ?? 0 ),
				'last_status' => (string) ( $attempt['last_status'] ?? '' ),
				'noted'       => (string) ( $attempt['noted'] ?? '' ),
			];
		}
		return $attempts;
	}

	/**
	 * @param array<int, array<string, int|string>> $attempts 每次付款的記錄
	 * @return void
	 */
	public function update_attempts( array $attempts ): void {
		$this->order->update_meta_data( self::ATTEMPTS, $attempts );
		$this->order->save_meta_data();
	}

	/**
	 * 開始新的一次付款：編號、token、記錄一次寫入
	 *
	 * @param string                                $trade_no  MerTradeNo
	 * @param string                                $sdk_token SDK_TOKEN
	 * @param array<int, array<string, int|string>> $attempts  含本次的完整記錄
	 * @return void
	 */
	public function start_attempt( string $trade_no, string $sdk_token, array $attempts ): void {
		$this->order->update_meta_data( self::TRADE_NO, $trade_no );
		$this->order->update_meta_data( self::SDK_TOKEN, $sdk_token );
		$this->update_attempts( $attempts );
	}

	/** @return int 最近一次在付款流程中查詢 PAYUNi 的時間 */
	public function get_checked_at(): int {
		return (int) $this->order->get_meta( self::CHECKED_AT );
	}

	/**
	 * @param int $value 時間
	 * @return void
	 */
	public function update_checked_at( int $value ): void {
		$this->order->update_meta_data( self::CHECKED_AT, (string) $value );
		$this->order->save_meta_data();
	}

	/** @return int 背景對帳已完成輪次 */
	public function get_reconcile_round(): int {
		return (int) $this->order->get_meta( self::RECONCILE_ROUND );
	}

	/**
	 * @param int $value 輪次
	 * @return void
	 */
	public function update_reconcile_round( int $value ): void {
		$this->order->update_meta_data( self::RECONCILE_ROUND, (string) $value );
		$this->order->save_meta_data();
	}

	/** @return array<int, int> 最近幾次向 PAYUNi 取 token 的時間（頻率限制） */
	public function get_token_fetches(): array {
		$value = $this->order->get_meta( self::TOKEN_FETCHES );
		return \array_map(
			static fn( mixed $time ): int => \is_numeric( $time ) ? (int) $time : 0,
			\is_array( $value ) ? \array_values( $value ) : []
		);
	}

	/**
	 * @param array<int, int> $times 時間
	 * @return void
	 */
	public function update_token_fetches( array $times ): void {
		$this->order->update_meta_data( self::TOKEN_FETCHES, $times );
		$this->order->save_meta_data();
	}

	/**
	 * @param string $trade_no TradeNo（UNi 序號）
	 * @return bool 這筆交易是否已留過備註
	 */
	public function is_trade_noted( string $trade_no ): bool {
		$value = $this->order->get_meta( self::NOTED_TRADES );
		return \is_array( $value ) && \in_array( $trade_no, $value, true );
	}

	/**
	 * 記下這筆交易已留過備註
	 *
	 * @param string $trade_no TradeNo（UNi 序號）
	 * @return bool 第一次回 true；已留過回 false
	 */
	public function mark_trade_noted( string $trade_no ): bool {
		$value = $this->order->get_meta( self::NOTED_TRADES );
		$noted = \is_array( $value ) ? $value : [];
		if ( \in_array( $trade_no, $noted, true ) ) {
			return false;
		}
		$noted[] = $trade_no;
		$this->order->update_meta_data( self::NOTED_TRADES, $noted );
		$this->order->save_meta_data();
		return true;
	}

	/**
	 * 以 MerTradeNo 反查訂單（目前的編號優先，其次為重新付款前的舊編號）
	 *
	 * @param string $trade_no MerTradeNo
	 * @return \WC_Order|null 找不到回 null
	 */
	public static function get_order_by_trade_no( string $trade_no ): \WC_Order|null {
		if ( '' === $trade_no ) {
			return null;
		}

		$args = [
			'limit'      => 1,
			'meta_key'   => self::TRADE_NO, // phpcs:ignore
			'meta_value' => $trade_no,      // phpcs:ignore
		];

		$orders = \wc_get_orders( $args );
		$order  = \reset( $orders );
		if ( $order instanceof \WC_Order ) {
			return $order;
		}

		// 舊編號：由編號解出訂單 ID，再確認該訂單的付款記錄裡真的有這個編號
		$order_id = PayuniUniEmbedTradeNo::parse_order_id( $trade_no );
		$order    = null !== $order_id ? \wc_get_order( $order_id ) : false;
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}
		return \in_array( $trade_no, \array_column( ( new self( $order ) )->get_attempts(), 'no' ), true ) ? $order : null;
	}
}
