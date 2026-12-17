# 數位商品 / 訂閱制交易的風控欄位傳值規範

> 來源：SHOPLINE Payments 提供的 Google Doc《SHOPLINE Payments 台灣數位商戶或訂閱製交易的 API 交易欄位規範》（2026-12-17 收錄）。
> 適用：沒有實體配送的商戶（遊戲儲值、軟體訂閱、線上課程等），以及**所有定期扣款（Recurring）**。實體商品的 `order.shipping` 照實帶收件資料即可，其他欄位的規則一樣適用。

## 為什麼要照這份規範

數位商品沒有物流資料，串接時常把欄位寫成固定值，例如每筆訂單同一個 email、IP 填 `0.0.0.0`、國家一律 `TW`。發卡行和通道的風控會把這種資料當成「盜卡集團用機器批次測卡」，結果是：

1. **大量交易失敗**：發卡行直接拒絕扣款，正常買家也付不了錢。
2. **高額拒付（Chargeback）**：買家收不到收據或看不懂扣款，直接向銀行申請拒付。

## 欄位規則總表

| 欄位 | 等級 | 規則 | ❌ 錯誤 | ✅ 正確 |
|---|---|---|---|---|
| `client.ip` | 🔴 絕對紅線 | 買家主動付款 / 首次綁卡：傳買家裝置的**真實公網 IP**。系統背景自動續扣（買家不在場）：傳**商戶伺服器或辦公室的固定公網 IP** | `0.0.0.0`、`127.0.0.1`、`192.168.x.x`、留空 | `210.61.xxx.xxx` |
| `email`（`billing` / `customer` 的 `personalInfo.email`） | 🔴 絕對紅線 | 每筆訂單帶**該買家**註冊或下單時留的真實信箱 | `admin@company.com`（商戶公用信箱）、`test@gmail.com`（寫死） | 各訂單對應各自買家的信箱 |
| `customer.referenceCustomerId` | 🔴 絕對紅線 | 用特店系統內的**會員 ID**；不可直接放會員 email（違反欄位定義，且 email 屬個資） | 會員 email | 特店會員 ID，或由會員資料另外產生的 ID |
| `address.countryCode` | 🟠 高危 | 依持卡人帳單國家（或買家 IP 所在國家）**動態**帶 2 碼國碼，禁止在程式裡寫死 `TW` | 不管什麼卡一律 `"TW"` | 台灣卡 `TW`、美國卡 `US`、香港卡 `HK` |
| `billing.address`（帳單地址） | 🟠 高危 | 盡量收集持卡人真實帳單地址。歐美發卡行（US / CA / GB）多有 AVS 地址驗證，亂填會扣款失敗；收不到街道時，至少國家、城市、郵遞區號要真實 | 亂填 | 真實帳單地址 |
| `address.street`（聯絡 / 收件街道） | 🟡 兜底 | 虛擬商品若此欄必填，首購與續扣都可以統一填**商戶辦公室地址**；必須是有意義的真實地址，**建議英文或拼音** | `test`、`123456`、`none`、`臺北市`（繁中在部分國際通道會變成 `???` 觸發攔截） | `No. 100, Sec. 3, Nanjing E. Rd., Zhongshan Dist., Taipei City` |
| `personalInfo.lastName` | 一般 | 盡量用買家真實姓氏 | 一律 `Guest` / `User` | `Chen`、`Lin`、`Wang` |

## 實作要點

- **前端拿不到買家 IP 時**：提示買家「網路異常，請重新整理再試」，不要送出 `0.0.0.0`。後端取 IP 時注意反向代理（`X-Forwarded-For` / CDN header），避免拿到內網 IP。
- **首購和續扣用不同 IP 來源**：`paymentBehavior` 是 `Recurring` 時用商戶伺服器固定公網 IP（見 `card-binding-recurring.md` 定期扣款參數表）；`Regular` / `CardBind` / `CardBindPayment` / `QuickPayment` 用買家 IP。
- **email 不可 fallback 成商戶信箱**：會員沒留 email 時改帶 `phone`（`email` 與 `phone` 至少擇一，見 `api-reference.md` PersonalInfo）。
- **`referenceCustomerId` 長度 ≤ 32**：可用會員流水號，或對會員 ID 做 hash 後截短，不要用 email。

## 與本 skill 其他內容的落差（待確認）

| 項目 | 本 skill 目前內容 | 本規範 | 處理 |
|---|---|---|---|
| `Address.countryCode` 列舉 | `api-reference.md` 寫 `CN` / `TW` / `HK` | 要求依卡片帶 `US` 等其他國碼 | 官方 API reference 列舉可能不完整；需要帶非 CN/TW/HK 國碼時，先在沙盒實測或用 MCP 確認 |
| SDK 初始化 `countryCode` | `embedded-sdk.md`：目前僅支援 `TW` | — | 這是前端元件的參數，和 Server API 的 `address.countryCode` 是兩件事，不衝突 |
| 範例地址 | `SKILL.md`、`embedded-sdk.md` 範例用繁中 `信義路五段7號`、`台北市` | 建議英文或拼音 | 範例僅示意欄位結構；正式串接建議改用英文地址 |
