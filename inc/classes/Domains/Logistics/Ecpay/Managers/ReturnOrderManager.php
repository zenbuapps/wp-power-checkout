<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Logistics\Ecpay\Managers;

use J7\PowerCheckout\Domains\Logistics\Ecpay\Services\EcpayLogisticsProvider;
use J7\PowerCheckout\Domains\Logistics\Ecpay\Shared\Exceptions\EcpayLogisticsException;
use J7\PowerCheckout\Domains\Logistics\Shared\Helpers\LogisticsMetaKeys;
use J7\PowerCheckout\Shared\Errors\ErrorCode;

/**
 * 綠界退貨單（逆物流）的狀態與防重複
 *
 * 每次建立退貨單在訂單 meta `_pc_logistics_return_records` 留一筆紀錄，送出前先寫入「建立中」：
 *  - sending：已送出、還沒有結果。超過 STALE_SECONDS 視為 unknown（PHP 中斷等）
 *  - success：綠界已建立。之後再按只回傳這一筆，不呼叫綠界
 *  - unknown：逾時或回應看不懂，綠界可能已經建立。不可直接重送，店家確認後才放行
 * 綠界明確回覆失敗時移除紀錄，可以直接重試。
 *
 * 需要第二張退貨單（例如前一張過期）時，由訂單動作呼叫 release() 把目前這筆標記為 released，
 * 舊單號留在紀錄與通知反查用的索引裡。
 *
 * @phpstan-type ReturnRecord array{id: string, status: string, ref: string, trade_no: string, order_no: string, booking_no: string, sub_type: string, created_at: int, released: bool, notify_status: string, notify_name: string}
 */
final class ReturnOrderManager {

	public const STATUS_SENDING = 'sending';
	public const STATUS_SUCCESS = 'success';
	public const STATUS_UNKNOWN = 'unknown';

	/** @var int 「建立中」超過這個秒數視為結果不明（API 逾時為 60 秒） */
	private const STALE_SECONDS = 180;

	/** @var int 綠界 ServerReplyURL 的長度上限 */
	private const REPLY_URL_MAX_LENGTH = 200;

	/** @var string 通知網址上辨識訂單與紀錄的參數 */
	private const QUERY_RECORD = 'pc_ret';

	/** @var string 通知網址上的驗證碼參數 */
	private const QUERY_TOKEN = 'pc_rt';

	/** @var LogisticsMetaKeys 訂單物流 meta */
	private readonly LogisticsMetaKeys $meta;

	/** Constructor */
	public function __construct(
		/** @var \WC_Order 訂單 */
		private readonly \WC_Order $order,
	) {
		$this->meta = new LogisticsMetaKeys( $order );
	}

	// region 讀取

	/**
	 * 所有退貨單紀錄（舊 → 新）
	 *
	 * 舊版只存了 `_pc_logistics_return_ref` 的訂單，視為一筆已建立的退貨單。
	 *
	 * @return array<int, ReturnRecord>
	 */
	public function get_records(): array {
		$records = \array_map( [ self::class, 'normalize' ], $this->meta->get_return_records() );
		$ref     = $this->meta->get_return_ref();
		if ( [] === $records && '' !== $ref ) {
			$records[] = self::normalize(
				[
					'id'       => 'legacy',
					'status'   => self::STATUS_SUCCESS,
					'ref'      => $ref,
					'sub_type' => $this->meta->get_sub_type(),
				]
			);
		}
		return $records;
	}

	/** @return ReturnRecord|null 目前有效的退貨單（已放行的不算） */
	public function get_active(): ?array {
		$records = $this->get_records();
		$last    = \end( $records );
		return false === $last || $last['released'] ? null : $last;
	}

	/**
	 * 已有退貨單時的結果；可以建立時回 null
	 *
	 * @return array<string, mixed>|null
	 * @throws EcpayLogisticsException 建立中 / 上一次結果不明
	 */
	public function get_existing_result(): ?array {
		$active = $this->get_active();
		if ( null === $active ) {
			return null;
		}
		return match ( $active['status'] ) {
			self::STATUS_SUCCESS => self::to_result( $active ) + [
				'idempotent' => true,
				'notice'     => \__( '這筆訂單已經有退貨單，沒有重複建立', 'power_checkout' ),
			],
			self::STATUS_SENDING => throw new EcpayLogisticsException(
				\__( '退貨單正在建立中，請稍候再重新整理訂單查看結果', 'power_checkout' ),
				ErrorCode::CONFLICT
			),
			default => throw new EcpayLogisticsException( self::unknown_message(), ErrorCode::CONFLICT ),
		};
	}

	// endregion

	// region 建立流程

	/**
	 * 送出前登記「建立中」；已有退貨單時回傳既有結果
	 *
	 * @param string $sub_type 物流子類型
	 * @return array<string, mixed>|null null = 可以送出
	 * @throws EcpayLogisticsException 建立中 / 上一次結果不明
	 */
	public function begin( string $sub_type ): ?array {
		return $this->with_lock(
			function () use ( $sub_type ): ?array {
				$existing = $this->get_existing_result();
				if ( null !== $existing ) {
					return $existing;
				}
				$records   = $this->get_records();
				$records[] = self::normalize(
					[
						'id'         => \substr( \md5( \wp_generate_uuid4() ), 0, 8 ),
						'status'     => self::STATUS_SENDING,
						'sub_type'   => $sub_type,
						'created_at' => \time(),
					]
				);
				$this->meta->update_return_records( $records );
				return null;
			}
		);
	}

	/**
	 * 綠界已建立退貨單：存下單號
	 *
	 * 超商回 RtnMerchantTradeNo（綠界逆物流交易編號）與 RtnOrderNo（顧客在超商機台輸入的退貨編號）；
	 * 宅配只回 RtnCode，沒有單號，之後由逆物流狀態通知補上。
	 *
	 * @param array<string, mixed> $data 解密後的綠界回應（RtnCode 已確認為 1）
	 * @return array{return_logistics_id: string, return_trade_no: string, return_order_no: string}
	 */
	public function complete( array $data ): array {
		$trade_no = self::text( $data, 'RtnMerchantTradeNo' );
		$order_no = self::text( $data, 'RtnOrderNo' );
		$ref      = '';
		foreach ( [ self::text( $data, 'ReturnLogisticsID' ), $trade_no, $order_no, self::text( $data, 'LogisticsID' ) ] as $candidate ) {
			if ( '' !== $candidate ) {
				$ref = $candidate;
				break;
			}
		}

		$record = $this->with_lock(
			function () use ( $ref, $trade_no, $order_no ): array {
				$record = $this->update_last(
					[
						'status'   => self::STATUS_SUCCESS,
						'ref'      => $ref,
						'trade_no' => $trade_no,
						'order_no' => $order_no,
					]
				);
				// 宅配沒有單號時清空：上一張的單號已留在紀錄與索引
				$this->meta->update_return_ref( $record['ref'] );
				$this->meta->add_return_trade_no( $record['trade_no'] );
				return $record;
			}
		);

		return self::to_result( $record );
	}

	/**
	 * 結果不明：保留紀錄並提醒店家先確認
	 *
	 * @param string $reason 原因
	 * @return void
	 */
	public function mark_unknown( string $reason ): void {
		$this->with_lock(
			fn(): array => $this->update_last( [ 'status' => self::STATUS_UNKNOWN ] )
		);
		$this->order->add_order_note(
			'⚠️ ' . self::unknown_message() . \sprintf(
				/* translators: %s: 原因 */
				\__( '（原因：%s）', 'power_checkout' ),
				\esc_html( $reason )
			)
		);
	}

	/** 綠界明確回覆失敗：移除這次的紀錄，可以直接重試 @return void */
	public function discard(): void {
		$this->with_lock(
			function (): void {
				$records = $this->get_records();
				\array_pop( $records );
				$this->meta->update_return_records( $records );
			}
		);
	}

	/**
	 * 放行再建立一張退貨單（店家在訂單動作確認後）
	 *
	 * @return bool 目前沒有可放行的退貨單時為 false
	 */
	public function release(): bool {
		$record = $this->with_lock(
			function (): ?array {
				$active = $this->get_active();
				if ( null === $active || self::STATUS_SENDING === $active['status'] ) {
					return null;
				}
				$this->meta->add_return_trade_no( $active['ref'] );
				return $this->update_last( [ 'released' => true ] );
			}
		);
		if ( null === $record ) {
			return false;
		}
		$number = $record['order_no'] ?: $record['ref'];
		$this->order->add_order_note(
			'' === $number
			? \__( '已允許重新建立綠界退貨單', 'power_checkout' )
			: \sprintf(
				/* translators: %s: 前一張退貨單號 */
				\__( '已允許再建立一張綠界退貨單，前一張單號：%s。外掛不會取消前一張，需要取消請到綠界後台處理', 'power_checkout' ),
				\esc_html( $number )
			)
		);
		return true;
	}

	// endregion

	// region 逆物流狀態通知

	/**
	 * 在通知網址加上訂單與紀錄編號，讓沒有單號的宅配與結果不明的退貨單也能對到訂單
	 *
	 * @param string $url ServerReplyURL
	 * @return string 超過綠界長度上限時回原網址
	 */
	public function get_reply_url( string $url ): string {
		$active = $this->get_active();
		if ( null === $active ) {
			return $url;
		}
		$record = $this->order->get_id() . '-' . $active['id'];
		$signed = \add_query_arg(
			[
				self::QUERY_RECORD => $record,
				self::QUERY_TOKEN  => self::token( $record ),
			],
			$url
		);
		return \strlen( $signed ) > self::REPLY_URL_MAX_LENGTH ? $url : $signed;
	}

	/**
	 * 處理逆物流狀態通知（Data 帶 RtnMerchantTradeNo）
	 *
	 * 貨態只記在退貨單紀錄，不覆寫正向物流的貨態。
	 *
	 * @param array<string, mixed> $data  解密後 Data
	 * @param array<string, mixed> $query 通知網址上的參數
	 * @return bool 找不到對應的退貨單紀錄時為 false
	 */
	public static function handle_notification( array $data, array $query ): bool {
		$trade_no = self::text( $data, 'RtnMerchantTradeNo' );
		if ( '' === $trade_no ) {
			return false;
		}
		[ $order, $record_id ] = self::resolve_notification( $trade_no, self::text( $data, 'LogisticsID' ), $query );
		if ( null === $order ) {
			return false;
		}
		$provider_id = ( new LogisticsMetaKeys( $order ) )->get_provider_id();
		if ( '' !== $provider_id && EcpayLogisticsProvider::ID !== $provider_id ) {
			return false;
		}
		return ( new self( $order ) )->apply_notification( $record_id, $trade_no, $data );
	}

	/**
	 * 找出通知對應的訂單
	 *
	 * @param string               $trade_no     RtnMerchantTradeNo
	 * @param string               $logistics_id LogisticsID
	 * @param array<string, mixed> $query        通知網址上的參數
	 * @return array{0: \WC_Order|null, 1: string} 訂單與紀錄 id（以單號對到時 id 為空字串）
	 */
	private static function resolve_notification( string $trade_no, string $logistics_id, array $query ): array {
		$record = self::text( $query, self::QUERY_RECORD );
		if ( '' !== $record && \hash_equals( self::token( $record ), self::text( $query, self::QUERY_TOKEN ) ) ) {
			[ $order_id, $record_id ] = \array_pad( \explode( '-', $record, 2 ), 2, '' );
			$order                    = \wc_get_order( (int) $order_id );
			if ( $order instanceof \WC_Order ) {
				return [ $order, $record_id ];
			}
		}
		$order = LogisticsMetaKeys::get_order_by_return_trade_no( $trade_no )
		?? LogisticsMetaKeys::get_order_by_return_trade_no( $logistics_id );
		return [ $order, '' ];
	}

	/**
	 * 把通知內容寫進對應的退貨單紀錄
	 *
	 * @param string               $record_id 紀錄 id（空字串 = 以單號比對）
	 * @param string               $trade_no  RtnMerchantTradeNo
	 * @param array<string, mixed> $data      解密後 Data
	 * @return bool 找不到對應紀錄時為 false
	 */
	private function apply_notification( string $record_id, string $trade_no, array $data ): bool {
		$numbers = [ $trade_no, self::text( $data, 'LogisticsID' ) ];
		$status  = self::text( $data, 'LogisticsStatus' );
		$name    = self::text( $data, 'LogisticsStatusName' );

		$result = $this->with_lock(
			function () use ( $record_id, $trade_no, $data, $numbers, $status, $name ): string {
				$records = $this->get_records();
				$index   = null;
				foreach ( $records as $i => $record ) {
					$matched = '' !== $record_id
						? $record['id'] === $record_id
						: \in_array( $record['trade_no'], $numbers, true ) || \in_array( $record['ref'], $numbers, true );
					if ( $matched ) {
						$index = $i;
					}
				}
				if ( null === $index ) {
					return 'not_found';
				}
				if ( $this->meta->is_processed( $trade_no, $status ) ) {
					return 'duplicate';
				}

				$record                  = $records[ $index ];
				$record['trade_no']      = $record['trade_no'] ?: $trade_no;
				$record['ref']           = $record['ref'] ?: $trade_no;
				$record['booking_no']    = self::text( $data, 'BookingNote' ) ?: $record['booking_no'];
				$record['notify_status'] = $status;
				$record['notify_name']   = $name;
				// 收到通知代表綠界確實有這張退貨單
				$record['status']  = self::STATUS_SUCCESS;
				$records[ $index ] = $record;

				$this->meta->update_return_records( $records );
				$this->meta->add_return_trade_no( $record['trade_no'] );
				if ( \array_key_last( $records ) === $index ) {
					$this->meta->update_return_ref( $record['ref'] );
				}
				$this->meta->mark_processed( $trade_no, $status );
				return 'updated';
			}
		);

		if ( 'updated' === $result ) {
			EcpayLogisticsProvider::logger(
				\sprintf( '↩️ 退貨單貨態更新：%s（綠界逆物流交易編號：%s）', \esc_html( \trim( "{$status} {$name}" ) ), \esc_html( $trade_no ) ),
				'info',
				[],
				0,
				$this->order
			);
		}
		return 'not_found' !== $result;
	}

	// endregion

	// region helpers

	/** @return string 結果不明時給店家的說明 */
	public static function unknown_message(): string {
		return \sprintf(
			/* translators: 1: WooCommerce 訂單頁「訂單動作」區塊的標題 2: 選項名稱 */
			\__( '無法確認綠界是否已經建立退貨單，請先到綠界後台確認，不要直接重新建立。確認綠界沒有這張退貨單後，在訂單頁的「%1$s」選「%2$s」再試一次。', 'power_checkout' ),
			self::order_actions_title(),
			self::release_label( self::STATUS_UNKNOWN )
		);
	}

	/**
	 * 訂單動作選單的選項名稱（說明文字引用同一份，避免對不上）
	 *
	 * @param string $status 目前這筆退貨單的狀態
	 * @return string 不能放行時為空字串
	 */
	public static function release_label( string $status ): string {
		return match ( $status ) {
			self::STATUS_SUCCESS => \__( '綠界退貨單：允許再建立一張（例如前一張已過期）', 'power_checkout' ),
			self::STATUS_UNKNOWN => \__( '綠界退貨單：已確認沒有建立，允許重新建立', 'power_checkout' ),
			default => '',
		};
	}

	/** @return string WooCommerce 訂單頁「訂單動作」區塊的標題，與 WooCommerce Edit::add_order_meta_boxes() 同一組字串 */
	private static function order_actions_title(): string {
		$name = \get_post_type_object( 'shop_order' )?->labels->singular_name ?? \_x( 'Order', 'shop_order post type singular name', 'woocommerce' );
		/* translators: %s: 訂單類型名稱 */
		return \sprintf( \__( '%s actions', 'woocommerce' ), $name );
	}

	/**
	 * 更新最後一筆紀錄
	 *
	 * 單號只補不清：通知可能比 API 回應先到。
	 *
	 * @param array<string, mixed> $changes 變更
	 * @return ReturnRecord
	 */
	private function update_last( array $changes ): array {
		$records = $this->get_records();
		$last    = \array_pop( $records ) ?? self::normalize( [] );
		if ( self::STATUS_UNKNOWN === ( $changes['status'] ?? '' ) && self::STATUS_SUCCESS === $last['status'] ) {
			unset( $changes['status'] );
		}
		$last      = self::normalize( \array_filter( $changes, static fn( mixed $value ): bool => '' !== $value ) + $last );
		$records[] = $last;
		$this->meta->update_return_records( $records );
		return $last;
	}

	/**
	 * 每筆訂單依序執行（MySQL 連線鎖跨 PHP 請求，連線結束自動釋放）；呼叫綠界時不持有鎖
	 *
	 * @template T
	 * @param callable(): T $callback 取得鎖並重讀訂單 meta 後執行
	 * @return T
	 * @throws EcpayLogisticsException 無法取得鎖
	 */
	private function with_lock( callable $callback ): mixed {
		global $wpdb;

		$order_id = $this->order->get_id();
		$key      = 'pc_ecret_' . \md5( (string) \constant( 'DB_NAME' ) . ':' . $wpdb->prefix . ':' . $order_id );
		$locked   = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '1' !== (string) $locked ) {
			throw new EcpayLogisticsException( \__( '這筆訂單的退貨單正在處理中，請稍候再試', 'power_checkout' ), ErrorCode::CONFLICT );
		}
		try {
			\wp_cache_delete( $order_id, 'post_meta' );
			$data_store = $this->order->get_data_store();
			if ( $data_store instanceof \WC_Data_Store && \method_exists( $data_store->get_current_class_name(), 'clear_cached_data' ) ) {
				$data_store->clear_cached_data( [ $order_id ] ); // @phpstan-ignore method.notFound (WC_Data_Store::__call 委派給 HPOS)
			}
			$this->order->read_meta_data( true );
			return $callback();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * 給 REST 的結果（`return_logistics_id` 為既有欄位，其餘為新增）
	 *
	 * @param array<string, mixed> $record 紀錄
	 * @phpstan-param ReturnRecord $record
	 * @return array{return_logistics_id: string, return_trade_no: string, return_order_no: string}
	 */
	private static function to_result( array $record ): array {
		return [
			'return_logistics_id' => $record['ref'],
			'return_trade_no'     => $record['trade_no'],
			'return_order_no'     => $record['order_no'],
		];
	}

	/**
	 * 補齊欄位，並把過久的「建立中」視為結果不明
	 *
	 * @param array<string, mixed> $record 紀錄
	 * @return ReturnRecord
	 */
	private static function normalize( array $record ): array {
		$status     = self::text( $record, 'status' );
		$created_at = \is_numeric( $record['created_at'] ?? null ) ? (int) $record['created_at'] : 0;
		if ( self::STATUS_SENDING === $status && \time() - $created_at > self::STALE_SECONDS ) {
			$status = self::STATUS_UNKNOWN;
		}
		return [
			'id'            => self::text( $record, 'id' ),
			'status'        => $status,
			'ref'           => self::text( $record, 'ref' ),
			'trade_no'      => self::text( $record, 'trade_no' ),
			'order_no'      => self::text( $record, 'order_no' ),
			'booking_no'    => self::text( $record, 'booking_no' ),
			'sub_type'      => self::text( $record, 'sub_type' ),
			'created_at'    => $created_at,
			'released'      => (bool) ( $record['released'] ?? false ),
			'notify_status' => self::text( $record, 'notify_status' ),
			'notify_name'   => self::text( $record, 'notify_name' ),
		];
	}

	/**
	 * 取字串欄位
	 *
	 * @param array<string, mixed> $data 資料
	 * @param string               $key  欄位
	 * @return string
	 */
	private static function text( array $data, string $key ): string {
		$value = $data[ $key ] ?? '';
		return \is_scalar( $value ) ? \trim( (string) $value ) : '';
	}

	/**
	 * 通知網址的驗證碼
	 *
	 * @param string $record 訂單與紀錄編號
	 * @return string
	 */
	private static function token( string $record ): string {
		return \substr( \wp_hash( "pc_ecpay_return|{$record}" ), 0, 16 );
	}

	// endregion
}
