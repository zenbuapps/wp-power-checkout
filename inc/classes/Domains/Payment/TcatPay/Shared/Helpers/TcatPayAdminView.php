<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers;

use J7\WpUtils\Classes\WP;

/**
 * 後台訂單的黑貓PAY 中文欄位（只轉換顯示，不改已存的 meta；輸出已逐欄 escape）
 *
 * 欄位與狀態代碼依黑貓PAY 規格書「CVS / COCS 共用回覆欄位」與附件 1、附件 3。
 */
final class TcatPayAdminView {

	/**
	 * 繳費資訊在共用欄位（帳號 / 代碼 / 期限）之外要保留的欄位
	 *
	 * @param array<string, mixed> $info _pc_tcat_pay_payment_info
	 * @return array<string, string> 欄位名稱 => 值（未 escape）
	 */
	public static function get_info_rows( array $info ): array {
		return self::to_rows(
			$info,
			[
				'ibon_shopid'   => \__( 'ibon 廠商代碼', 'power_checkout' ),
				'bill_amount'   => \__( '繳費金額', 'power_checkout' ),
				// 帳單金額已含手續費；平台沒回帳單金額時才用訂單金額
				'order_amount'  => self::has_value( $info, 'bill_amount' ) ? \__( '訂單金額', 'power_checkout' ) : \__( '繳費金額', 'power_checkout' ),
				'cs_fee'        => \__( '超商手續費', 'power_checkout' ),
				'cust_order_no' => \__( '交易編號', 'power_checkout' ),
				'short_url'     => \__( '繳費網址', 'power_checkout' ),
			]
		);
	}

	/**
	 * 付款明細 HTML（平台確認付款當下的查詢結果，刷卡與 CVS / ATM 共用）
	 *
	 * @param array<string, mixed> $detail _pc_tcat_pay_payment_detail
	 * @param string               $title  區塊標題
	 * @return string HTML
	 */
	public static function get_detail_html( array $detail, string $title ): string {
		$rows = self::to_rows(
			$detail,
			[
				'cust_order_no'            => \__( '交易編號', 'power_checkout' ),
				'process_code'             => \__( '付款時狀態', 'power_checkout' ),
				'process_code_update_time' => \__( '狀態時間', 'power_checkout' ),
				'order_amount'             => \__( '訂單金額', 'power_checkout' ),
				'period_type'              => \__( '付款類別', 'power_checkout' ),
				'card_no'                  => \__( '信用卡號', 'power_checkout' ),
				'auth_code'                => \__( '授權碼', 'power_checkout' ),
				'acquirer_type'            => \__( '收單銀行', 'power_checkout' ),
				'pay_amount'               => \__( '繳款金額', 'power_checkout' ),
				'pay_date'                 => \__( '繳款時間', 'power_checkout' ),
				'pay_route'                => \__( '繳款通路', 'power_checkout' ),
				'storeId'                  => \__( '繳款門市店號', 'power_checkout' ),
				'ibon_shopid'              => \__( 'ibon 廠商代碼', 'power_checkout' ),
				'ibon_code'                => \__( '繳費代碼', 'power_checkout' ),
				'bank_id'                  => \__( '銀行代碼', 'power_checkout' ),
				'virtual_account'          => \__( '轉帳帳號', 'power_checkout' ),
				'bankno'                   => \__( '轉入帳號末五碼', 'power_checkout' ),
				'bill_amount'              => \__( '帳單金額', 'power_checkout' ),
				'cs_fee'                   => \__( '超商手續費', 'power_checkout' ),
				'request_date'             => \__( '預計請款日期', 'power_checkout' ),
				'request_amount'           => \__( '預計請款金額', 'power_checkout' ),
				'grant_date'               => \__( '預計撥款日期', 'power_checkout' ),
				'grant_amount'             => \__( '預計撥款金額', 'power_checkout' ),
				'create_time'              => \__( '建立時間', 'power_checkout' ),
				'expire_date'              => \__( '繳費期限', 'power_checkout' ),
				'invoice_no'               => \__( '發票號碼', 'power_checkout' ),
				'invoice_date'             => \__( '發票日期', 'power_checkout' ),
				'random_number'            => \__( '發票隨機碼', 'power_checkout' ),
			]
		);

		return self::to_html( $rows, $title );
	}

	/**
	 * 中文欄位 → 後台區塊 HTML（逐欄 escape）
	 *
	 * @param array<string, string> $rows  欄位名稱 => 值
	 * @param string                $title 區塊標題（空字串 = 不輸出標題）
	 * @return string HTML
	 */
	public static function to_html( array $rows, string $title = '' ): string {
		$escaped = [];
		foreach ( $rows as $label => $value ) {
			$escaped[ \esc_html( $label ) ] = \esc_html( $value );
		}
		// 與 PaymentInfoView::get_admin_html() 用同一層外框，兩段表格的欄寬與手機排版才會一致
		return \sprintf( '<div class="pc-admin-payment-info">%s</div>', WP::array_to_html( $escaped, [ 'title' => \esc_html( $title ) ] ) );
	}

	/**
	 * 依對照表取出有值的欄位
	 *
	 * @param array<string, mixed>  $data   平台欄位
	 * @param array<string, string> $labels 欄位 key => 中文名稱
	 * @return array<string, string>
	 */
	private static function to_rows( array $data, array $labels ): array {
		$rows = [];
		foreach ( $labels as $key => $label ) {
			if ( ! self::has_value( $data, $key ) ) {
				continue;
			}
			$value          = $data[ $key ];
			$text           = \is_scalar( $value ) ? (string) $value : '';
			$rows[ $label ] = match ( $key ) {
				'process_code' => self::get_status_label( $text ),
				'pay_route'    => self::get_route_label( $text ),
				default        => $text,
			};
		}
		return $rows;
	}

	/**
	 * 是否有值（平台沒用到的欄位帶 NULL、空字串或 0）
	 *
	 * @param array<string, mixed> $data 平台欄位
	 * @param string               $key  欄位 key
	 * @return bool
	 */
	private static function has_value( array $data, string $key ): bool {
		$value = $data[ $key ] ?? null;
		if ( ! \is_scalar( $value ) || '' === \trim( (string) $value ) ) {
			return false;
		}
		return ! ( \str_ends_with( $key, '_amount' ) || 'cs_fee' === $key ) || 0.0 !== (float) $value;
	}

	/**
	 * 訂單程序狀態代碼（附件 1）→ 中文
	 *
	 * @param string $code process_code
	 * @return string 未列於規格書的代碼照原值顯示
	 */
	private static function get_status_label( string $code ): string {
		return match ( $code ) {
			'4'     => \__( '已繳納', 'power_checkout' ),
			'7'     => \__( '已預約撥款', 'power_checkout' ),
			'8'     => \__( '已完成撥款', 'power_checkout' ),
			'15'    => \__( '授權完成', 'power_checkout' ),
			'20'    => \__( '請求請款', 'power_checkout' ),
			'21'    => \__( '請款作業中', 'power_checkout' ),
			'22'    => \__( '請款完成', 'power_checkout' ),
			/* translators: %s: 平台狀態代碼 */
			default => \sprintf( \__( '狀態代碼 %s', 'power_checkout' ), $code ),
		};
	}

	/**
	 * 繳款通路（附件 3）→ 中文
	 *
	 * @param string $route pay_route
	 * @return string 未列於規格書的通路照原值顯示
	 */
	private static function get_route_label( string $route ): string {
		return match ( $route ) {
			'Bank'    => \__( '銀行 ATM', 'power_checkout' ),
			'IbonPay' => \__( 'ibon 繳費', 'power_checkout' ),
			default   => $route,
		};
	}
}
