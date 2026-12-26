<?php

declare( strict_types=1 );

namespace J7\PowerCheckout\Shared\Utils;

/**
 * 整理送給第三方的電話。只回傳整理後的字串，不會改訂單或設定。
 * 各 API 的長度與格式規則不同，由呼叫端自行判斷結果能不能用。
 */
final class PhoneNumber {

	/** 結尾的分機，第 1 組為分機號碼 */
	private const EXTENSION_PATTERN = '/(?:[#＃*＊]|ext|x|分機|內線|轉)[\s:：.]*(\d*)\s*$/iu';

	/**
	 * 只留下主要號碼：全形數字轉半形，移除分機、橫線、括號、空白與 +。國碼照原樣保留。
	 * 無法辨識的文字會留在結果裡，讓呼叫端能判斷為不合格式。
	 *
	 * @param string $phone 原始電話
	 *
	 * @return string
	 */
	public static function strip( string $phone ): string {
		$phone = self::to_half_width( $phone );
		// 分機不是電話號碼的一部分，併進去會變成另一個號碼
		$phone = (string) \preg_replace( self::EXTENSION_PATTERN, '', $phone );
		// +886 (0)912… 的 (0) 是「國內撥打才加」的提示
		$phone = (string) \preg_replace( '/^(\s*[+＋][\d\s-]+)[(（]0[)）]/u', '$1', $phone );
		return (string) \preg_replace( '/[\s\p{Z}\p{Cf}\p{Pd}\x{2212}()（）.．+＋]/u', '', $phone );
	}

	/**
	 * 同 strip()，並把台灣國碼 886 換成開頭的 0（+886 912… → 0912…）。其他國碼保留並加回 +。
	 *
	 * @param string $phone 原始電話
	 *
	 * @return string
	 */
	public static function to_local( string $phone ): string {
		$stripped = self::strip( $phone );
		if ( 1 === \preg_match( '/^(?:00)?8860?(\d{8,9})$/D', $stripped, $matches ) ) {
			return "0{$matches[1]}";
		}
		return 1 === \preg_match( '/^\s*[+＋]/u', $phone ) ? "+{$stripped}" : $stripped;
	}

	/**
	 * 取得分機號碼
	 *
	 * @param string $phone 原始電話
	 *
	 * @return string 沒有分機時為空字串
	 */
	public static function extension( string $phone ): string {
		return 1 === \preg_match( self::EXTENSION_PATTERN, self::to_half_width( $phone ), $matches ) ? $matches[1] : '';
	}

	/**
	 * 整理成台灣手機（09 開頭共 10 碼）
	 *
	 * @param string $phone 原始電話
	 *
	 * @return string 不是台灣手機時為空字串
	 */
	public static function to_tw_mobile( string $phone ): string {
		$local = self::to_local( $phone );
		return 1 === \preg_match( '/^09\d{8}$/D', $local ) ? $local : '';
	}

	/**
	 * 全形數字轉半形
	 *
	 * @param string $phone 原始電話
	 *
	 * @return string
	 */
	private static function to_half_width( string $phone ): string {
		return \str_replace( [ '０', '１', '２', '３', '４', '５', '６', '７', '８', '９' ], [ '0', '1', '2', '3', '4', '5', '6', '7', '8', '9' ], $phone );
	}
}
