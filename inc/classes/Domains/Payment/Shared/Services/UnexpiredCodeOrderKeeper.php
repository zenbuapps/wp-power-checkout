<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Services;

use J7\PowerCheckout\Domains\Payment\Shared\DTOs\PaymentInfoDTO;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\PaymentInfoResolver;
use J7\PowerCheckout\Plugin;

/**
 * 已取號、還沒到繳費期限的訂單，不因 WooCommerce「保留庫存」時間到而被自動取消
 *
 *  - 只掛 WooCommerce 自動取消前的 filter，且只會把「要取消」改成「先不取消」；手動取消、其他外掛的取消不經過這裡
 *  - WooCommerce 每一輪都會重新詢問，所以期限一過就回到原本的規則，訂單不會永久占住庫存
 *  - 平台文件寫明「繳費到通知有延遲」的金流，期限過後再多留幾天（GRACE），等最後一刻繳費的通知到
 *  - 沒取號、沒有期限、期限格式無法確認 → 不干預
 *  - 以訂單上所有取號資訊判斷，不只看目前的付款方式：顧客取號後改選刷卡卻沒刷完，手上的號碼在期限前仍可繳
 */
final class UnexpiredCodeOrderKeeper {

	/**
	 * 各金流的取號資訊：meta key => [ 內層欄位（'' = 沒有內層）, 號碼欄位（任一有值即已取號）, 期限欄位（多個以空白相接） ]
	 *
	 * @var array<string, array<int, array{0: string, 1: array<int, string>, 2: array<int, string>}>>
	 */
	private const SOURCES = [
		// 綠界 AIO（攤平）與綠界站內付（放在 ATMInfo / CVSInfo / BarcodeInfo 內）共用同一個 meta key
		'_pc_ecpay_payment_info'    => [
			[ '', [ 'vAccount', 'PaymentNo', 'Barcode1' ], [ 'ExpireDate' ] ],
			[ 'ATMInfo', [ 'vAccount' ], [ 'ExpireDate' ] ],
			[ 'CVSInfo', [ 'PaymentNo' ], [ 'ExpireDate' ] ],
			[ 'BarcodeInfo', [ 'Barcode1' ], [ 'ExpireDate' ] ],
		],
		'_pc_newebpay_payment_info' => [ [ '', [ 'CodeNo', 'Barcode_1' ], [ 'ExpireDate', 'ExpireTime' ] ] ],
		'_pc_payuni_payment_info'   => [ [ '', [ 'PayNo' ], [ 'ExpireDate' ] ] ],
		'_pc_tcat_pay_payment_info' => [ [ '', [ 'virtual_account', 'ibon_code', 'st_barcode1' ], [ 'expire_date' ] ] ],
		// PayNow 付款意圖的 meta
		'_pc_paynow_payment_info'   => [
			[ 'atmInfo', [ 'virtualAccountNo' ], [ 'expiredAt' ] ],
			[ 'convenienceStoreInfo', [ 'payCodeNo' ], [ 'expiredAt' ] ],
		],
	];

	/**
	 * 期限過後再多留的秒數：meta key => 秒數（沒列出的為 0）
	 *
	 * 只有官方文件寫明延遲的才列入。綠界超商條碼「付款結果通知會延遲約 2 天」，多留 3 天；
	 * AIO 與站內付共用同一個 meta key，所以兩者一致。
	 *
	 * @var array<string, int>
	 */
	private const GRACE = [
		'_pc_ecpay_payment_info' => 3 * 86400,
	];

	/** Register hooks（無條件註冊，gateway 停用後已取號的訂單仍適用） @return void */
	public static function register_hooks(): void {
		\add_filter( 'woocommerce_cancel_unpaid_order', [ __CLASS__, 'maybe_keep' ], 20, 2 );
	}

	/**
	 * WooCommerce 自動取消未付款訂單前的詢問（never-throw，出錯時維持原本的決定）
	 *
	 * @param mixed $should_cancel 是否取消
	 * @param mixed $order         訂單
	 * @return mixed 未到繳費期限時回 false，其餘原值
	 */
	public static function maybe_keep( mixed $should_cancel, mixed $order = null ): mixed {
		if ( ! $should_cancel || ! $order instanceof \WC_Order ) {
			return $should_cancel;
		}

		try {
			return self::has_unexpired_code( $order ) ? false : $should_cancel;
		} catch ( \Throwable $e ) {
			Plugin::logger( "UnexpiredCodeOrderKeeper 失敗：{$e->getMessage()}", 'error', [ 'order_id' => $order->get_id() ] );
			return $should_cancel;
		}
	}

	/**
	 * 訂單上是否有還沒到期（含寬限）的繳費號碼
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	private static function has_unexpired_code( \WC_Order $order ): bool {
		if ( self::is_future( PaymentInfoResolver::from_order( $order )?->get_expire_timestamp() ) ) {
			return true;
		}

		foreach ( self::SOURCES as $meta_key => $shapes ) {
			$info = $order->get_meta( $meta_key );
			if ( ! \is_array( $info ) ) {
				continue;
			}
			$grace = self::GRACE[ $meta_key ] ?? 0;
			foreach ( $shapes as [ $group, $code_keys, $expire_keys ] ) {
				$fields = '' === $group ? $info : ( $info[ $group ] ?? null );
				if ( \is_array( $fields ) && '' !== self::join( $fields, $code_keys ) && self::is_future( self::parse_expire( self::join( $fields, $expire_keys ) ), $grace ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * 期限文字 → timestamp；除了共用的台灣時間格式，另接受帶時區的 ISO 8601（PayNow）
	 *
	 * @param string $expire 期限文字
	 * @return int|null 格式無法確認回 null
	 */
	private static function parse_expire( string $expire ): ?int {
		$timestamp = ( new PaymentInfoDTO( method: '', expire: $expire ) )->get_expire_timestamp();
		if ( null !== $timestamp ) {
			return $timestamp;
		}

		$date = \DateTimeImmutable::createFromFormat( \DATE_ATOM, $expire );
		return $date ? $date->getTimestamp() : null;
	}

	/**
	 * 是否還沒到期（含寬限）
	 *
	 * @param int|null $expire_at 期限 timestamp
	 * @param int      $grace     寬限秒數
	 * @return bool
	 */
	private static function is_future( ?int $expire_at, int $grace = 0 ): bool {
		return null !== $expire_at && $expire_at + $grace > \time();
	}

	/**
	 * 取出欄位並以空白相接（非純量、空字串略過）
	 *
	 * @param array<mixed>       $fields 取號資訊
	 * @param array<int, string> $keys   欄位名
	 * @return string
	 */
	private static function join( array $fields, array $keys ): string {
		$values = [];
		foreach ( $keys as $key ) {
			$value = $fields[ $key ] ?? '';
			if ( \is_scalar( $value ) && '' !== \trim( (string) $value ) ) {
				$values[] = \trim( (string) $value );
			}
		}
		return \implode( ' ', $values );
	}
}
