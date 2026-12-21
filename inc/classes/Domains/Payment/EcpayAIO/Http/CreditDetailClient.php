<?php
/**
 * 綠界信用卡單筆明細查詢（ecpayment domain /1.0.0/CreditDetail/QueryTrade）
 *
 * 用途：退款前查信用卡請款 / 關帳狀態（已授權 / 要關帳 / 已關帳 / 已取消 / 操作取消）。
 * 綠界 AIO 與站內付 2.0（ECPG）共用：
 *  - 官方 AIO 文件（https://developers.ecpay.com.tw/2894.md 注意事項）說明可用 MerchantTradeNo
 *    呼叫「站內付信用卡明細查詢 API」（https://developers.ecpay.com.tw/9088.md）；
 *    AIO 自己的 /CreditDetail/QueryTrade/V2 需要 CreditRefundId（gwsr）與後台的 CreditCheckCode，本外掛沒有。
 *  - 協議：AES-JSON（{MerchantID, RqHeader{Timestamp}, Data: AES-128-CBC}），TransCode=1 才解密 Data；
 *    Data.RtnMsg 空字串 = 成功，RtnValue 才有值（error_Stop / error_nopay / error = 失敗）。
 *
 * 唯讀查詢，不改任何綠界資料。MOCK 模式（API_MODE=mock）回「已關帳」fixture（可用 filter 覆寫），不打真 API。
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\EcpayAIO\Http;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\AesJsonCrypto;
use J7\PowerCheckout\Plugin;

/** 綠界信用卡單筆明細查詢 client */
final class CreditDetailClient {

	/** @var string 查詢端點路徑（ecpayment domain） */
	public const PATH = '/1.0.0/CreditDetail/QueryTrade';

	/** @var int 預設逾時秒數 */
	public const DEFAULT_TIMEOUT = 20;

	/** @var string MOCK 模式的 RtnValue fixture filter（測試用；回 array 覆寫，回 \Throwable 則拋出） */
	public const FILTER_MOCK_RTN_VALUE = 'power_checkout_ecpay_mock_credit_detail';

	/**
	 * Constructor
	 *
	 * @param \WC_Order $order            訂單（log 用）
	 * @param string    $merchant_id      特店編號
	 * @param string    $hash_key         HashKey
	 * @param string    $hash_iv          HashIV
	 * @param string    $payment_endpoint ecpayment domain（例 https://ecpayment-stage.ecpay.com.tw）
	 * @param int       $timeout          逾時秒數
	 */
	public function __construct(
		private readonly \WC_Order $order,
		private readonly string $merchant_id,
		private readonly string $hash_key,
		private readonly string $hash_iv,
		private readonly string $payment_endpoint,
		private readonly int $timeout = self::DEFAULT_TIMEOUT,
	) {
	}

	/**
	 * 查詢信用卡明細
	 *
	 * @param string $merchant_trade_no 特店交易編號（付款成功的那次 MerchantTradeNo）
	 * @return array<string, mixed> RtnValue（TradeID / Amount / ClsAmt / AuthTime / Status / CloseData）
	 * @throws \Exception 缺編號 / 連線失敗 / TransCode≠1 / RtnMsg 非空 / RtnValue 缺漏
	 */
	public function query( string $merchant_trade_no ): array {
		if ( '' === $merchant_trade_no ) {
			throw new \Exception( '綠界信用卡明細查詢缺少 MerchantTradeNo' );
		}

		if ( self::is_mock() ) {
			return $this->mock_rtn_value();
		}

		$crypto   = new AesJsonCrypto( $this->hash_key, $this->hash_iv );
		$envelope = [
			'MerchantID' => $this->merchant_id,
			'RqHeader'   => [ 'Timestamp' => \time() ],
			'Data'       => $crypto->encrypt(
				[
					'MerchantID'      => $this->merchant_id,
					'MerchantTradeNo' => $merchant_trade_no,
				]
			),
		];

		$url      = \rtrim( $this->payment_endpoint, '/' ) . self::PATH;
		$response = \wp_remote_post(
			$url,
			[
				'body'     => (string) \wp_json_encode( $envelope ),
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'blocking' => true,
				'timeout'  => $this->timeout,
			]
		);

		if ( \is_wp_error( $response ) ) {
			throw new \Exception( "綠界信用卡明細查詢連線失敗：{$response->get_error_message()}" );
		}

		$http_code = (int) \wp_remote_retrieve_response_code( $response );
		$body      = \json_decode( (string) \wp_remote_retrieve_body( $response ), true );
		if ( ! \is_array( $body ) ) {
			throw new \Exception( "綠界信用卡明細查詢回應無法解析（HTTP {$http_code}）" );
		}

		return $this->parse_response( $body, $crypto );
	}

	/**
	 * 解析外層回應（拆出來方便測試）
	 *
	 * @param array<mixed, mixed> $body   外層 JSON
	 * @param AesJsonCrypto       $crypto 加解密器
	 * @return array<string, mixed> RtnValue
	 * @throws \Exception 傳輸層 / 業務層失敗
	 */
	public function parse_response( array $body, AesJsonCrypto $crypto ): array {
		$trans_code = \is_numeric( $body['TransCode'] ?? null ) ? (int) $body['TransCode'] : 0;
		if ( 1 !== $trans_code ) {
			$trans_msg = \is_scalar( $body['TransMsg'] ?? null ) ? (string) $body['TransMsg'] : 'unknown';
			throw new \Exception( "綠界信用卡明細查詢傳輸層失敗 TransCode={$trans_code}：{$trans_msg}" );
		}

		$data    = $crypto->decrypt( \is_string( $body['Data'] ?? null ) ? $body['Data'] : '' );
		$rtn_msg = \is_scalar( $data['RtnMsg'] ?? null ) ? \trim( (string) $data['RtnMsg'] ) : '';
		if ( '' !== $rtn_msg ) {
			throw new \Exception( "綠界信用卡明細查詢失敗 RtnMsg={$rtn_msg}" );
		}

		$value = $data['RtnValue'] ?? null;
		if ( ! \is_array( $value ) || ! $value ) {
			throw new \Exception( '綠界信用卡明細查詢回應缺少 RtnValue' );
		}

		$normalized = [];
		foreach ( $value as $key => $item ) {
			$normalized[ (string) $key ] = $item;
		}

		Plugin::logger(
			"綠界信用卡明細查詢 #{$this->order->get_id()}",
			'info',
			[
				'status' => \is_scalar( $normalized['Status'] ?? null ) ? (string) $normalized['Status'] : '',
				'amount' => \is_scalar( $normalized['Amount'] ?? null ) ? (string) $normalized['Amount'] : '',
				'clsamt' => \is_scalar( $normalized['ClsAmt'] ?? null ) ? (string) $normalized['ClsAmt'] : '',
			]
		);

		return $normalized;
	}

	/**
	 * MOCK 模式 fixture：預設「已關帳、已關帳金額 = 訂單金額」（與改版前直接退款等價，舊 mock 測試不受影響）
	 *
	 * @return array<string, mixed>
	 * @throws \Throwable Filter 回傳例外時拋出（模擬查詢失敗）
	 */
	private function mock_rtn_value(): array {
		$amount  = (int) \ceil( (float) $this->order->get_total() );
		$default = [
			'TradeID'   => '0000000001',
			'Amount'    => $amount,
			'ClsAmt'    => $amount,
			'AuthTime'  => \wp_date( 'Y/m/d H:i:s' ) ?: '',
			'Status'    => 'Captured',
			'CloseData' => [
				[
					'Status'   => 'Captured',
					'Amount'   => $amount,
					'DateTime' => \wp_date( 'Y/m/d H:i:s' ) ?: '',
				],
			],
		];

		/** @var mixed $value */
		$value = \apply_filters( self::FILTER_MOCK_RTN_VALUE, $default, $this->order );
		if ( $value instanceof \Throwable ) {
			throw $value;
		}
		if ( ! \is_array( $value ) ) {
			return $default;
		}

		$normalized = [];
		foreach ( $value as $key => $item ) {
			$normalized[ (string) $key ] = $item;
		}
		return $normalized;
	}

	/** @return bool 是否為 MOCK 模式 */
	private static function is_mock(): bool {
		$mode = \str_replace( ' ', '', \getenv( 'API_MODE' ) ?: '' );
		return 'mock' === \strtolower( $mode );
	}
}
