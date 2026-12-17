# 導轉式（託管頁 hosted session）已知限制 — 實戰紀錄

> **來源**：zenbu-site-2.0 `docs/shopline-payments-hosted-limitations.md`（issue #367 / #1630）與該 repo `apps/api-gateway` 的 SHOPLINE 實作（`shopline.service.ts`、`shopline-payment-detail.ts`）。
> **驗證方式**：2026-08-04 沙盒 webhook 時間軸（`payment_webhook_logs`）、2026-08-23 正式站首筆 ATM 實際入帳、2026-08-23 掃 101 站商戶設定。
> 本檔把**已證實**與**尚未驗證**分開寫，不要混用。

---

## 1. ATM 虛擬帳號：顧客按下託管頁「支付」後才產生（已證實）

導轉式 ATM 的實際流程：

1. 顧客在我方結帳頁選 ATM → 送出
2. Server `POST /api/v1/trade/sessions/create`（`mode: 'regular'`、`allowPaymentMethodList: ['VirtualAccount']`）→ `sessionUrl`
3. 前端導向 `sessionUrl`，顧客**離站**
4. 託管頁只剩一個已選好的「ATM 銀行轉帳」+ 同意條款 + 「支付 NT$xxx」按鈕
5. **顧客按下去，SLP 才產生虛擬帳號**，以 `trade.customer_action` webhook 通知
6. 導回成功頁，這時才拿得到銀行代碼 / 帳號 / 期限

**第 4 步在導轉式繞不過去**，原因是取號路徑被三個事實鎖死：

| 事實 | 說明 |
|---|---|
| 虛擬帳號只出現在 `POST /api/v1/trade/payment/get` 的回應（及 `trade.*` webhook） | Session Query 不給帳號 |
| **`trade/payment/get` 只吃 `tradeOrderId`** | 傳 `sessionId` 或 `referenceOrderId` 一律回 **`1004 tradeOrderId is required`** |
| `tradeOrderId` 只能從 `trade.*` webhook 或 Session Query 的 `paymentDetails[0].tradeOrderId` 取得 | 交易進行中（PENDING）時 `paymentDetails` 是 `null` |

2026-08-04 沙盒實測時間軸（VirtualAccount 訂單）：

```
05:07:32 session.created        → paymentDetails: null
05:07:35 trade.customer_action  → paymentMethod=VirtualAccount、tradeOrderId 有值、
                                  virtualAccount 六個欄位全是空字串
05:07:36 session.pending        → paymentDetails: null
05:07:39 trade.succeeded / session.succeeded（顧客已繳款後）
```

⇒ 在顧客按下託管頁按鈕之前，號碼不存在。

**實作建議**：

- 結帳頁在選到會離站的付款方式時先告知顧客（「按下送出後會前往付款頁面…」），取號類（ATM / 超商代碼）補一句「繳費帳號會在那一頁產生」。
- 判斷「會跳轉」用金流商**白名單**而非「站內金流」黑名單：白名單漏一家只是多一句話，黑名單漏一家會讓顧客毫無預警被丟出去。
- 要取帳號 → 等 `trade.customer_action` / `trade.*` webhook 拿 `tradeOrderId`，再呼叫 `trade/payment/get`；注意 `trade.customer_action` 當下 `virtualAccount` 欄位可能仍是空字串。

---

## 2. 託管頁顯示的商戶名稱 = 開戶登記名稱（列入上線檢查）

託管頁上方顯示的商戶名稱是**該 `merchantId` 在 SLP 端登記的顯示名稱**，不是 session 參數能覆寫的東西（目前未見可覆寫的參數）。2026-08-23 掃 101 站確認：設定了 merchant id 的 4 個站是 4 個不同 merchant，不是共用商戶造成的錯名。

**上線檢查清單必列**：

- [ ] 託管頁顯示名稱與站家品牌一致（不一致就向 SLP 開戶窗口 / 商戶後台修改）

否則每一筆 ATM / 信用卡付款都會在最關鍵的一頁露出錯的品牌——顧客付一筆大額款項，中途跳到掛著陌生名字的頁面，容易放棄或客訴。

---

## 3. 嵌入式（SDK）ATM 能否直接取帳號：尚未驗證

SLP 有 non-hosted 的「建立付款交易」`POST /api/v1/trade/payment/create`（`acquirerType: 'SDK'`，前端 SDK 取得 `paySession` 後由伺服器建單，見 `api-reference.md` §3、`embedded-sdk.md`）。

| 付款方式 | 嵌入式狀態（zenbu-site-2.0，2026-11-18） |
|---|---|
| 信用卡（含分期、付款並綁卡、`Recurring`） | ✅ 已上線 |
| **ATM 虛擬帳號** | ⚠️ **能否同步取回帳號、免跳託管頁——尚未在沙盒實證** |
| LINE Pay / 街口 / 中租 / Apple Pay | 仍走導轉式 |

在實證之前，**不要假設嵌入式 ATM 可以站內直接顯示帳號**；第 1 節的限制對導轉式 ATM 依然成立。

---

## 4. 分期期數的回拋位置（已確認）

顧客在託管頁選的分期期數在：

```
data.payment.paymentMethodOptions.installments.{count, installPay, installDownPay}
```

- `count` 為字串；一次付清時三者皆 `null`。
- **只出現在 `trade.*` 事件與 Trade Query（`trade/payment/get`）**，`session.succeeded` / Session Query 的 `paymentDetails[]` 不帶。
- 常見錯誤：以為在 `payment.creditCard` 底下 → 期數永遠是 null。導轉式在 session 側確認付款時，要再用 `tradeOrderId` 查一次交易補上期數。

---

## 5. 參考實作

zenbu-site-2.0（NestJS）：`apps/api-gateway/src/commerce/payments/` 底下的 SHOPLINE 模組（`shopline.service.ts` 的 `buildSlpRequestBody`、`case 'trade.customer_action'` 註解記錄上述時間軸；`shopline-payment-detail.ts` 讀分期期數）。前端離站提示判準：`apps/web/lib/shop/offsite-payment.ts`。
