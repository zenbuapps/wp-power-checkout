<?php
/**
 * PayNow 錯誤訊息整理
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers;

/**
 * 把 PayNow 回傳的錯誤整理成商家看得懂、可以寫進訂單備註的一句話
 *
 * 官方欄位為 camelCase（result.rejectReason，例：「退款失敗：R018」），說明文字寫成 RejectReason，兩種都收。
 *
 * @see https://docs.paynow.com.tw/developer/docs/apidoc/payment-intent-refund
 * @see https://docs.paynow.com.tw/developer/docs/understanding-paynow/refund/refund-reject-reason
 */
final class PaynowErrorMessage {

	/** @var int 訊息長度上限 */
	private const MAX_LENGTH = 200;

	/** @var string 半形與全形數字 */
	private const DIGIT = '[0-9\x{FF10}-\x{FF19}]';

	/** @var string 半形與全形的連字號、各種破折號 */
	private const DASH = '\-\x{2010}-\x{2015}\x{2212}\x{FE58}\x{FE63}\x{FF0D}';

	/** @var string 不遮罩的內容：PayNow 付款編號、付款意圖編號、UUID、日期時間 */
	private const KEEP = '\bPCN\d+(?:_\d{10})?(?!\d)|\bpp_[\w\-]+|\b[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\b'
	. '|(?<!\d)(?:19|20)\d{2}([\-\/.])(?:0?[1-9]|1[0-2])\1(?:0?[1-9]|[12]\d|3[01])(?!\d)(?:[ T]\d{1,2}:\d{2}(?::\d{2}(?:\.\d+)?)?)?';

	/** @var array<string, string> 退款 Reject 代碼（官方表） */
	private const REJECT_REASONS = [
		'R000' => '退款系統程式錯誤，請與系統商連絡',
		'R001' => '申請人類別無填寫',
		'R002' => '參數錯誤：訂單編號',
		'R003' => '參數錯誤：賣家會員帳號',
		'R004' => '參數錯誤：買家會員帳號',
		'R005' => '參數錯誤：退貨原因',
		'R006' => '參數錯誤：退貨日期',
		'R007' => '參數錯誤：EC 廠商名稱',
		'R008' => '參數錯誤：IDKey 檢驗識別碼',
		'R009' => '參數錯誤：PassCode 檢驗識別碼',
		'R010' => '參數錯誤：退貨型態',
		'R011' => '今日交易不可當日退款',
		'R012' => '此交易賣家與申請退貨賣家不符',
		'R013' => '查無此交易',
		'R014' => '參數錯誤：銀行帳號',
		'R015' => '參數錯誤：銀行代碼',
		'R016' => '參數錯誤：撥款銀行分行名稱',
		'R017' => '由賣家取消信用卡交易，系統自動通知發卡行退還額度',
		'R018' => '非成功交易不得退款',
		'R019' => '此貨品已配送不得退款',
		'R020' => '此交易超過保管天數不得退款',
		'R021' => '此交易小於 30 元不得退款',
		'R022' => '此交易買家與申請退貨買家不符',
		'R023' => '此交易已請款不得退款',
		'R024' => '參數錯誤：消費者身分證字號',
		'R025' => '退貨取消錯誤，請聯絡系統商',
		'R026' => '此買家無可退貨交易',
		'R027' => '交易已報送發卡行待回覆，目前不得退款',
		'R028' => '只能是商家發動退款',
		'R029' => '只能是確認退款狀態',
		'R030' => '只能是信用卡交易',
		'R031' => '退款金額錯誤',
		'R032' => '此交易不支援部分退款',
		'R033' => '今日請款金額（+30）須大於退款金額',
		'R035' => '退款無法取消',
		'R036' => '票券訂單已核銷，無法退款',
		'R037' => '已撥款超過 180 天的交易，退款需 2～3 個工作天；3 個工作天後仍未顯示退款，請與 PayNow 聯繫',
	];

	/** @var array<string> 字面上錢會退或已受理的代碼；官方沒寫會搭配哪個退款狀態，不能當成失敗 */
	private const UNDECIDED_CODES = [ 'R017', 'R037' ];

	/**
	 * 訊息裡的代碼是否表示「可能會退款」：不論退款狀態寫什麼，都不能當成失敗
	 *
	 * @param string $message 訊息
	 * @return bool
	 */
	public static function is_undecided( string $message ): bool {
		return \in_array( self::reject_code( $message ), self::UNDECIDED_CODES, true );
	}

	/**
	 * PayNow 是否表示付款編號已經用過（沙盒實測：HTTP 400「PaymentNo already exists.」）
	 *
	 * @param string $message 訊息
	 * @return bool
	 */
	public static function is_duplicate_no( string $message ): bool {
		return 1 === \preg_match( '/\bpayment\s?no\s+already\s+exists\b/i', $message );
	}

	/**
	 * 從回應取出原因；沒有提供時回空字串
	 *
	 * @param array<mixed> $data    PayNow 回應（外層或 result）
	 * @param string       $private_key 需要遮罩的金鑰
	 * @return string
	 */
	public static function from_response( array $data, string $private_key = '' ): string {
		$result = \is_array( $data['result'] ?? null ) ? $data['result'] : [];

		$parts = [];
		foreach ( [ $result, $data ] as $source ) {
			foreach ( [ 'rejectReason', 'RejectReason' ] as $key ) {
				$parts[] = \is_scalar( $source[ $key ] ?? null ) ? (string) $source[ $key ] : '';
			}
		}
		$reason = self::first( $parts );

		if ( '' === $reason ) {
			$reason = \is_scalar( $data['message'] ?? null ) ? \trim( (string) $data['message'] ) : '';
			// 422 驗證錯誤的細節在 result：{ "Amount": [ "原因" ] }
			$fields = \is_scalar( $data['status'] ?? null ) && 422 === (int) $data['status'] ? self::field_errors( $result ) : '';
			if ( '' !== $fields ) {
				$reason = '' === $reason ? $fields : "{$reason}（{$fields}）";
			}
		}

		return self::sanitize( self::strip_prefix( $reason ), $private_key );
	}

	/**
	 * 去掉開頭的「退款失敗」：PayNow 實際會重複兩次，而訂單備註的開頭已經寫了
	 *
	 * @param string $reason 原因
	 * @return string
	 */
	private static function strip_prefix( string $reason ): string {
		$text = \trim( (string) \preg_replace( '/^(?:\s*退款失敗\s*[：:])+/u', '', $reason ) );
		return '' === $text ? $reason : $text;
	}

	/**
	 * 取出訊息裡的 Reject 代碼
	 *
	 * @param string $message 訊息
	 * @return string|null 例：R018
	 */
	public static function reject_code( string $message ): ?string {
		return 1 === \preg_match( '/\bR\d{3}\b/', $message, $matches ) ? $matches[0] : null;
	}

	/**
	 * 代碼後面補上官方說明（訊息已含說明時不重複）
	 *
	 * @param string $message 訊息
	 * @return string
	 */
	public static function explain( string $message ): string {
		$text = self::REJECT_REASONS[ self::reject_code( $message ) ?? '' ] ?? '';
		return '' === $text || \str_contains( $message, $text ) ? $message : "{$message}（{$text}）";
	}

	/**
	 * 去除 HTML、遮罩金鑰與 9 碼以上的數字（卡號、銀行帳號只留末四碼），並限制長度
	 *
	 * 卡號不論用空格、連字號、破折號、點、斜線或全形數字分隔都遮罩。
	 *
	 * @param string             $message     訊息
	 * @param string             $private_key 需要遮罩的金鑰
	 * @param array<int, string> $keep        已知不是卡號、不可遮罩的編號（例：這張訂單的編號）
	 * @return string
	 */
	public static function sanitize( string $message, string $private_key = '', array $keep = [] ): string {
		if ( '' !== $private_key ) {
			$message = \str_replace( $private_key, '***', $message );
		}
		$message = (string) \preg_replace( '/Bearer\s+\S+/i', 'Bearer ***', $message );
		$message = \trim( (string) \preg_replace( '/\s+/u', ' ', \wp_strip_all_tags( $message ) ) );
		$message = self::mask_numbers( $message, $keep );

		return \mb_strlen( $message ) > self::MAX_LENGTH ? \mb_substr( $message, 0, self::MAX_LENGTH ) . '…' : $message;
	}

	/**
	 * 遮罩卡號與銀行帳號，只留末四碼
	 *
	 * 點與斜線也會出現在金額和日期，所以只有排成卡號的樣子（4-4-4-4、4-4-4-4-3、4-6-5、4-6-4）才遮罩。
	 *
	 * @param string             $message 訊息（空白已整理成單一空格）
	 * @param array<int, string> $keep    不可遮罩的編號
	 * @return string
	 */
	private static function mask_numbers( string $message, array $keep ): string {
		$digit = self::DIGIT;
		$dash  = self::DASH;
		$sep   = "[ .\\/\\x{00B7}\\x{2022}\\x{30FB}\\x{FF0E}\\x{FF0F}{$dash}]{1,3}";
		$skip  = self::KEEP;
		foreach ( \array_filter( $keep ) as $value ) {
			$skip .= '|(?<![0-9])' . \preg_quote( $value, '/' ) . '(?![0-9])';
		}

		$patterns = [
			"(?<!{$digit}){$digit}{4}(?:(?:{$sep}{$digit}{4}){2}{$sep}{$digit}{3,4}(?:{$sep}{$digit}{3})?|{$sep}{$digit}{6}{$sep}{$digit}{4,5})(?!{$digit})",
			"{$digit}(?:[ {$dash}]?{$digit}){8,}",
		];
		foreach ( $patterns as $pattern ) {
			$message = (string) \preg_replace_callback(
				"/(?:{$skip})(*SKIP)(*FAIL)|{$pattern}/u",
				static function ( array $matches ): string {
					\preg_match_all( '/' . self::DIGIT . '/u', $matches[0], $digits );
					return '****' . \implode( '', \array_slice( $digits[0], -4 ) );
				},
				$message
			);
		}
		return $message;
	}

	/**
	 * 欄位驗證錯誤 → 「Amount：原因」
	 *
	 * @param array<mixed> $result 422 回應的 result
	 * @return string
	 */
	private static function field_errors( array $result ): string {
		$errors = [];
		foreach ( $result as $field => $messages ) {
			$texts = \array_filter( \array_map( static fn( mixed $text ): string => \is_scalar( $text ) ? \trim( (string) $text ) : '', (array) $messages ) );
			if ( \is_string( $field ) ) {
				$errors[] = [] === $texts ? $field : $field . '：' . \implode( '、', $texts );
			}
		}
		return \implode( '；', $errors );
	}

	/**
	 * 第一個非空字串
	 *
	 * @param array<string> $values 候選值
	 * @return string
	 */
	private static function first( array $values ): string {
		foreach ( $values as $value ) {
			if ( '' !== \trim( $value ) ) {
				return \trim( $value );
			}
		}
		return '';
	}
}
