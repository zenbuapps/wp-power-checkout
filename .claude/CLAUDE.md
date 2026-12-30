# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

---

## Project Overview

**Power Checkout** is a WooCommerce checkout integration plugin providing payment gateway (Shopline Payment), logistics (ECPay AllInOne), e-invoice (Amego), and checkout field customization. Built with Domain-Driven Design: PHP backend + Vue 3 frontend.

**Integrated Services:**
- **Shopline Payment (SLP)** — Redirect-based payment (credit card, ATM, Apple Pay, LINE Pay, JKOPay, ZingalaCard)
- **SLP Embedded** (`shopline_payment_embedded`) — Embedded payment (JS SDK + `trade/payment/create`, credit card + installment only); credentials shared with SLP redirect (`RedirectSettingsDTO`); two-phase via `/pay/{order_id}/dispatch` (init → confirm); each attempt uses a unique `referenceOrderId`; results via shared SLP webhook or order-received active query; [GAP: SLP sandbox PCI API returns `1005 No interface access permission` — end-to-end payment/refund unverified until SHOPLINE enables SDK permission on the sandbox merchant]
- **ECPay AIO** (`ecpay_aio`) — Redirect-based payment via ECPay Cashier V5; CheckMacValue SHA256; supports credit card (one-time/installment/period), ATM, WebATM, CVS, BARCODE, ApplePay
- **ECPay ECPG** (`ecpay_ecpg`) — Embedded payment (站內付 2.0); frontend JS SDK, AES-128-CBC, 3DS ThreeDURL; credit card, plus optional ATM / CVS code / CVS barcode (`offlinePayments`, default off for every site)
- **ECPay Logistics** (`ecpay_logistics`) — ECPay AllInOne Logistics v2; convenience store (FAMI/UNIMART/HILIFE) + home delivery (HOME, with temperature); B2C (2000132) + C2C (2000933) account types; COD (IsCollection) + online payment; two-phase store selection (TempTrade → CreateByTempTrade); AES-JSON callback
- **Amego** — Taiwan e-invoice issuance/void
- **ECPay Invoice** (`ecpay`) — Taiwan e-invoice via ECPay; AES-128-CBC; company (UBN) invoices use the **B2C** API with `CustomerIdentifier` (see ECPay Company Invoice); parallel with Amego, switchable from admin
- **ezPay Invoice** (`ezpay`) — Taiwan e-invoice B2C/B2B via NewebPay ezPay; AES-256-CBC (PKCS#7 blocksize=32 + ZERO_PADDING + hex lowercase); CheckCode SHA256; issue/void/allowance (open+void)/query; parallel with Amego & ECPay Invoice, switchable from admin
- **PAYUNi UPP** (`payuni_upp`) — Redirect-based payment (UNiPaypage V2.0); AES-256-GCM + `hex(base64(cipher):::base64(tag))` + SHA256 HashInfo; supports credit card (one-time/installment), ATM, CVS, icash Pay, LINE Pay, JKoPay, Apple Pay, Google Pay; NotifyURL + signed ReturnURL sync; per-attempt MerTradeNo (`PCU{order_id}_{ts}` + history); credit card API refund (uncaptured full refund → void auth)/capture/void_auth; query trade; sandbox end-to-end verified (card pay, ATM code, query 補單, capture, void-as-refund)
- **PAYUNi Logistics** (`payuni_logistics`) — 7-ELEVEN B2C/C2C (ship_map store picker → `/api/logistics/trade` 1.3, print_label) + 黑貓宅配 HOME (`/api/home_delivery/trade` 1.2,託運單 `get_obt_number_pdf`, return `/api/home_delivery/refund`) + C2B 退貨便; same MerID/HashKey/HashIV as PAYUNi payment; status Notify `power-checkout/payuni/logistics/status-notify`; `unified_state` mapping; legacy-exempt from capability 501 check; sandbox verified (B2C/C2C/HOME create + query + HOME PDF)
- **PAYUNi UNi Embed** (`payuni_uni_embed`) — Embedded payment (UNi Embed V3, iframe 站內付); AES-256-GCM (reuses PayuniCrypto); two-phase: token_get (`/api/iframe/token_get`) then merchant_trade (`/api/iframe/merchant_trade`); 3DS support; credit card only; single NotifyURL endpoint; credit card API refund/capture/void_auth; buyer token (credit_hash/credit_life) stored but never card number/CVC; parallel with payuni_upp
- **PayNow** (`paynow`) — Embedded payment (立吉富體系 1, Component SDK v2 iframe 站內付); REST PaymentIntent + HMAC-SHA256 Webhook; supports credit card (one-time/installment), ATM, convenience store (ibon/FamiPort), LINE Pay, Apple Pay (excludes ApplePayDeferred); single NotifyURL endpoint; credit card/ATM API refund; query payment intent + refund query admin actions; capture/void_auth no-op (no corresponding endpoint); offline payment two-phase (pending → processing on payment); [GAP: sandbox PublicKey/PrivateKey pending application]
- **Tcat Pay 黑貓PAY** (`tcat_pay`) — Redirect-style payment (統一客樂得 Kolet); sub-methods chosen at checkout (`pc_tcat_pay_method`): credit (COCS short URL redirect) / ibon CVS code / ATM virtual account (CVS-type = get-code, order stays pending); APN callback is trigger-only (checksum has no secret key) → platform query is the source of truth (paid-trigger APN not yet confirmed by the platform → 503 `RETRY`); Action Scheduler reconcile `pc_tcat_pay_reconcile` re-queries pending orders; credit refund via CocsOrderRefund (partial) / CocsOrderCancel (full, uncaptured); CVS/ATM no refund API; [GAP: no test credentials — only the failure path (token error note) was live-verified; capture/void/refund/APN unverified live]
- **LINE Pay Direct** (`linepay`) — Direct Online API v4 (merchant's own Channel ID/Secret; unrelated to LINE Pay proxied by SLP/NewebPay/PAYUNi); api-redirect, auto-capture; **no webhook** → confirmUrl (browser GET) + Action Scheduler reconcile `pc_linepay_reconcile` + admin query action; refund (incl. partial) only, no capture/void; [GAP: real-person payment segment (customer login + confirm) not recorded — only request + redirect to LINE Pay sandbox page verified live]
- **PAYUNi 信用卡定期定額** (`payuni_subscription`) — WooCommerce Subscriptions gateway (default disabled; storefront hidden when WCS inactive, never fatal); credentials shared with `payuni_upp`; first payment = UPP form with `CreditToken` + `UseTokenType=3` (credit card only) → Notify/ReturnURL CreditHash stored as `WC_Payment_Token_CC`; renewals = `/api/credit` 幕後授權 with CreditToken + CreditHash (no `/api/period`); unknown result → lock + reconcile `pc_payuni_sub_reconcile`; 0-amount first period → bind-amount auth then void; reuses woomp PAYUNi subscription tokens read-only (`legacy_token_reuse`, default yes); WP-CLI `power-checkout payuni-subscription migrate`; sandbox verified (first payment, 0-amount bind + void, renewal, failed renewal, partial-refund rejection + full refund void, woomp token reuse with `/api/credit_bind/query`)
- **PayNow Logistics** (`paynow_logistics`) — Convenience store pickup (7-11/FAMI/HiLife) + TCAT home delivery (立吉富體系 1); TripleDES DES-EDE3 ECB encryption (JsonOrder base64(3DES(JSON)), apicode ECB+space→plus); PassCode SHA1; status push callback is unsigned → treated as trigger only, status re-fetched via Get_Order_Info (10s throttle); query/print/cancel; amount limits CVS ≤20000 / home ≤100000; idempotent ReNewOrder when existing valid shipment; create_return throws 尚未實作; [GAP: sandbox user_account/apicode pending; prod key/IV to confirm with PayNow]
- **Tcat Logistics 黑貓宅急便直串** (`tcat_logistics`) — Home delivery only (統一速達 標準印單 API): PrintOBT create / DownloadOBT PDF / OBTStatus query (2h transient cache, E087) / ReserveAdd return; no cancel, no CVS map, no status push; [GAP: no test customer token — create/print live-unverified; test-connection uses ParsingAddress which does NOT validate credentials (`credentials_verified:false`)]
- **HCT Logistics 新竹物流** (`hct_logistics`) — Home delivery only (EDI WebServices V15, hand-built SOAP 1.1); `WaybillNumberAllocator` mod-7 number range or HCT-assigned numbers; label image stored at create (print does not re-call API); create/cancel/return/query (searchGoods DES-CBC, 10min cache); [GAP: no HCT test account/range — official doc test credentials are actually prod; only read-only QueryEDELNO live-verified, create/cancel/return unverified]
- **SF Express 順豐** (`sf_express`) — Home delivery only (IUOP; AES + sign + token cache); create/print (server-side PDF fetch)/query track/cancel (before pickup); signed track-push endpoint; no return/CVS; fully live-verified on the public SIT sandbox (connect → create → PDF → query → signed push); [GAP: TW→TW production eligibility/product must be confirmed with SF Taiwan account manager; push needs SF-side enablement + IP allowlist]
- **Kerry TJ 嘉里大榮** (`kerrytj_logistics`) — Home delivery only (EDIEntrance, Basic Auth); ambient/cold waybill ranges via `WaybillNumberAllocator` (pending-BLN reuse); create/print label/query/pickup-return + Kerry-specific admin REST (update shipment, detail PDF); no cancel API, no COD; [GAP: no test account/ranges — create/print/pickup live-unverified; only settings validation + AUTH-failure ping verified]
- **PayNow Invoice** (`paynow_invoice`) — Taiwan e-invoice B2C/B2B via PayNow (立吉富體系 3); Bearer JWT-Token auth (no symmetric encryption); issue/cancel/allowance (open+void)/query; IInvoiceService + ISupportsAllowance + ISupportsQuery; B2C tax_amount=0 / B2B actual tax; carrier/donation mutual exclusion; zero-tax requires reason; allowance_data uses `allowance_number` key (not ezPay's `allowance_no`); parallel with Amego/ECPay/ezPay, switchable from admin; [GAP: sandbox jwt_token pending application; dev env invoiceapi-dev.paynow.com.tw / prod invoiceapi-prod.paynow.com.tw]
- **Checkout Fields** — Classic checkout custom fields (including invoice info fields)
- **Checkout Enhancement** (`checkout_enhancement`) — Virtual provider (no gateway/provider class); 7 independent toggles; `checkout_two_column` (new two-column classic checkout) defaults `yes` on new installs only (existing sites resolve to `no`, see Two-column classic checkout), the other 6 default `no`: TW county/district dropdown (`tw_address`), TW mobile format check (`tw_phone_validation`), last-name-first (`last_name_first`), hide address fields for all-virtual cart (`virtual_hide_address`), auto-complete all-virtual orders (`virtual_auto_complete`), free-shipping hint (`free_shipping_hint`; + text/color settings), two-column classic checkout (`checkout_two_column`). Option `woocommerce_checkout_enhancement_settings`; classic + Blocks checkout (support differs per feature, see Checkout Enhancement Flow); coexists with woomp (admin UI warns to enable only one side)

**Unified provider interface (branch `feat/unified-gateway-providers`)** — every payment gateway and logistics provider declares a capability meta (`get_provider_meta()`); see Unified Provider Interface section. Existing gateways/providers were only added to, never migrated (webhooks of the original gateways do not use `WebhookPipeline`).

---

## Build & Development Commands

```bash
# Setup
pnpm bootstrap              # pnpm install + composer install

# Frontend dev (Vue 3 main app)
pnpm dev                    # Vite dev server (port 5182)
pnpm build                  # Build to js/dist/

# Frontend dev (React WC Blocks)
pnpm dev:blocks             # Watch mode build for WC block checkout integration
pnpm build:blocks           # Build blocks to inc/assets/dist/blocks/

# Code quality
pnpm lint                   # ESLint (frontend) + PHPCBF
pnpm lint:fix               # Auto-fix frontend + PHPCBF
composer lint               # PHPCS only
vendor/bin/phpstan analyse  # PHPStan level 9

# PHP tests (requires WP test DB — see phpunit.xml for DB config)
composer test               # PHPUnit with API_MODE=mock
composer test:sandbox       # PHPUnit with API_MODE=sandbox
composer test:prod          # PHPUnit with API_MODE=prod

# Run a single test class or method
vendor/bin/phpunit --filter RedirectGatewayTest
vendor/bin/phpunit --filter "test_method_name"

# Frontend pure-logic tests (Node built-in runner, no browser/WP): tests/js/*.test.ts
pnpm test:js                # node --experimental-strip-types --test tests/js/*.test.ts

# Live acceptance recording (real site + gateway/logistics sandbox; one spec at a time)
cd tests/e2e && LIVE_ENV_FILES="<local env file>" npx playwright test --project=live-acceptance 04-live/<spec>

# Release (requires .env with GITHUB_TOKEN)
pnpm release                # Patch release (builds both Vue + Blocks, zips, GitHub release)
pnpm release:minor          # Minor release
pnpm release:major          # Major release
pnpm zip                    # Create plugin zip only
pnpm sync:version           # Sync package.json version → plugin.php header
pnpm i18n                   # Generate .pot translation template
```

---

## Architecture

### Dual Frontend System (Critical)

This plugin has **two separate frontend build pipelines**:

1. **Vue 3 Main App** (`vite.config.ts` → `js/dist/`)
   - Settings SPA, Refund Dialog, Invoice MetaBox, EcpgPayment — **3 Vue apps + 1 TS module** mounted from one bundle
   - Entry: `js/src/index.ts` → mounts on `#power-checkout-wc-setting-app` (injected into WC settings `#mainform`) **only on its own tab** (`utils/settings-mount.ts`: `page=wc-settings&tab=power_checkout_wc_settings`); every WC settings tab shares `#mainform`, so stripping it elsewhere removes WC / woomp「儲存設定」buttons (issue #67)
   - `MountRefundDialog()` creates a Vue instance on order detail pages
   - `MountInvoiceApp()` creates Vue instances on order detail pages (admin MetaBox) AND checkout page (frontend invoice form)
   - `MountEcpgPayment()` from `js/src/external/EcpgPayment/` — mounts on order-received page for ECPay ECPG embedded payment (loads SDK, triggers CreatePayment with PayToken, handles 3DS redirect)
   - `MountPayuniUniEmbed()` from `js/src/external/PayuniUniEmbed/` — mounts on order-received page for PAYUNi UNi Embed V3 (fetches SDK token, renders iframe, triggers merchant_trade, handles 3DS redirect)
   - `MountPaynowPayment()` from `js/src/external/PaynowPayment/` — mounts on order-received page for PayNow Component SDK v2 (loads CDN SDK, renders iframe, calls checkout() directly, handles 3DS; no create-payment POST; result determined by Webhook)
   - `MountShoplineEmbedded()` from `js/src/external/ShoplineEmbedded/` — mounts on order-received page for SLP embedded payment (guards itself on `window.power_checkout_slp_embedded_data`; loads official SDK CDN, POST `/pay/{order_id}/dispatch` init → SDK `createPayment()` paySession → dispatch confirm → `payment.pay(nextAction)`; `awaiting_confirmation=yes` skips rendering the cashier to avoid double charge)
   - Stack: Vue 3 + Element Plus + TanStack Vue Query + Vue Router 4 (memory mode, `createMemoryHistory`)
   - Error messages: `utils/error-code.ts` picks the message table by request path domain (`ERROR_DOMAIN`: `default` = payment/invoice wording; `logistics` = paths under `logistics/…`, AUTH → 「物流憑證錯誤」); pure-logic covered by `pnpm test:js`

2. **React WC Blocks** (`vite.config.block.ts` → `inc/assets/dist/blocks/`)
   - WooCommerce Block Checkout payment method registration
   - Entry: each `inc/assets/blocks/*.tsx` is a separate entry point (auto-discovered via glob)
   - Uses `registerPaymentMethod()` from `@woocommerce/blocks-registry`
   - Externals: jQuery, `@woocommerce/*`, `@wordpress/*` resolved from `window.wc`/`window.wp`

**Hashed build output (cache busting)** — both builds emit content-hashed file names (`js/dist/index-{hash}.js` / `.css`, `inc/assets/dist/blocks/{name}-{hash}.js`, chunks `assets/*-{hash}.js`) plus a non-hidden `manifest.json` in each dist dir; `base: './'` for build so chunk preloads are relative. Reason: some hosts serve plugin static files with `Cache-Control: immutable, max-age=31536000` and **ignore `?ver=`** — with fixed names the browser kept running a year-old bundle after an update (new PHP lists a provider card whose route the cached bundle lacks → gear button did nothing). PHP never hardcodes dist file names: use `Shared\Utils\ViteAsset` (`app_script_url()` / `app_style_url()` / `app_version()`, `block_script_url($name)` / `block_script_exists($name)` / `block_version($name)`), which reads the manifest and falls back to the legacy fixed names when no manifest exists. Hashed entries are registered **without** `?ver=` (version `null`): chunks import the entry without a query string, so `index-{hash}.js?ver=x` would be a second module instance and run the entry twice. `SettingTabService::enqueue_vue_app()` always calls `add_module_handle()` (the bundle is ESM on every path, including the invoice hook on arbitrary admin pages). The settings card gear (`Card.vue`) resolves its route via `utils/settings-route.ts`; an unknown provider id / unregistered route shows「外掛已更新，請重新整理頁面（Ctrl+Shift+R）」instead of doing nothing. Hand-written files under `inc/assets/{js,css}/` are not built and still rely on `?ver=`

### Backend Domain Structure

```
inc/classes/
├── Bootstrap.php                    # Wires all domains, checks Powerhouse compatibility
├── Domains/
│   ├── Payment/
│   │   ├── ProviderRegister.php     # Registers gateways + WC Blocks integration
│   │   ├── ShoplinePayment/         # SLP: redirect gateway, API client, webhook
│   │   │   ├── Managers/StatusManager.php    # Idempotency + terminal/currency/amount guards; StatusSource label
│   │   │   ├── Managers/ReturnSyncManager.php # Return-sync query + settle (never-throw, throttled, order_key gated)
│   │   │   ├── Managers/OrderResolver.php     # Webhook lookup: identity → sessionId → referenceOrderId fallback + gateway check (SLP gateway whitelist: redirect + embedded; attempt-reference path via EmbeddedReference)
│   │   │   ├── Services/EmbeddedGateway.php   # shopline_payment_embedded; implements IEmbeddedPaymentProvider (dispatch init/confirm); credentials from RedirectSettingsDTO, display settings in DTOs/EmbeddedSettingsDTO
│   │   │   ├── Managers/EmbeddedSyncManager.php # order-received active query + settle (never-throw, throttled)
│   │   │   ├── Shared/Helpers/EmbeddedReference.php # per-attempt referenceOrderId `{order_id}-{attempt}-{6 hex}` + history meta ownership check
│   │   │   ├── Shared/Helpers/Requester.php   # masks apiKey/signKey/clientKey (keeps last 4) before writing WC log
│   │   │   └── Shared/Exceptions/SignatureException.php # Distinguishes 401 (retryable) from 200 (do-not-retry)
│   │   ├── EcpayAIO/                # ECPay AIO redirect gateway (ID: ecpay_aio)
│   │   │   ├── Services/AioRedirectGateway.php
│   │   │   ├── Http/AioCallback.php       # ReturnURL + PaymentInfoURL callbacks
│   │   │   ├── Http/DoActionClient.php    # Credit card refund (Action=R, prod-only)
│   │   │   ├── DTOs/                      # AioSettingsDTO, RequestParams
│   │   │   ├── Managers/StatusManager.php
│   │   │   └── Shared/Helpers/            # CheckMacValueService, EcpayMetaKeys, EcpayPaymentType, TradeNo, ItemName, UrlEncoder
│   │   ├── Ecpg/                    # ECPay ECPG embedded gateway (ID: ecpay_ecpg)
│   │   │   ├── Services/EcpgGateway.php
│   │   │   ├── Http/EcpgCallback.php      # ReturnURL callback (AES JSON)
│   │   │   ├── Http/EcpgFrontendApi.php   # ecpg/create-payment (order_key auth)
│   │   │   ├── Http/EcpgApiClient.php     # GetTokenbyTrade + CreatePayment + refund
│   │   │   ├── DTOs/                      # EcpgSettingsDTO, CreatePaymentParams, GetTokenParams
│   │   │   ├── Managers/StatusManager.php
│   │   │   └── Shared/Helpers/AesCrypto.php + EcpgBlocksIntegration.php
│   │   ├── Payuni/                  # PAYUNi UPP V2 redirect gateway (ID: payuni_upp)
│   │   │   ├── Services/PayuniUppGateway.php  # before_process_payment + before_order_received + refund/capture/void_auth/query_trade
│   │   │   ├── Http/PayuniCallback.php         # NotifyURL: power-checkout/payuni upp/notify (AES-256-GCM + HashInfo)
│   │   │   ├── Http/DoActionClient.php         # Credit card close/cancel (/api/trade/close + /api/trade/cancel)
│   │   │   ├── Http/QueryTradeClient.php       # Trade query (/api/trade/query)
│   │   │   ├── DTOs/                           # PayuniSettingsDTO, PayuniRequestParams
│   │   │   ├── Managers/StatusManager.php      # TradeStatus: 0=取號→payment_info, 1=已付款→processing, 2/3/8=pending
│   │   │   └── Shared/                         # Helpers (PayuniCrypto, PayuniMetaKeys, PayuniTradeNo, ItemName), Enums (PayuniPaymentMethod, PayuniTradeStatus)
│   │   ├── PayuniUniEmbed/          # PAYUNi UNi Embed V3 embedded gateway (ID: payuni_uni_embed)
│   │   │   ├── Services/PayuniUniEmbedGateway.php  # before_process_payment=token_get; before_order_received=localize SDK; create-payment REST; refund/capture/void_auth/query_trade
│   │   │   ├── Http/TokenGetClient.php              # /api/iframe/token_get V3.0 (MerID+Timestamp+IFrameDomain only)
│   │   │   ├── Http/MerchantTradeClient.php         # /api/iframe/merchant_trade (幕後授權 + 3DS; TradeAmt 後端算)
│   │   │   ├── Http/PayuniUniEmbedFrontendApi.php   # REST power-checkout/payuni/uni-embed/create-payment (order_key auth)
│   │   │   ├── Http/PayuniUniEmbedCallback.php      # NotifyURL power-checkout/payuni/uni-embed/notify (AES-256-GCM + HashInfo; always 200)
│   │   │   ├── Http/PayuniUniEmbedReturn.php        # ReturnURL power-checkout/payuni/uni-embed/return (browser back after 3DS; always 303)
│   │   │   ├── Http/UniDoActionClient.php           # Credit card close/cancel (/api/trade/close + /api/trade/cancel)
│   │   │   ├── Http/UniQueryTradeClient.php         # Trade query (/api/trade/query)
│   │   │   ├── DTOs/PayuniUniEmbedSettingsDTO.php
│   │   │   ├── Managers/StatusManager.php           # TradeStatus: 1=processing (amount+Gateway=9 guard), 2/3/8=pending
│   │   │   └── Shared/                              # Helpers (PayuniUniEmbedMetaKeys, PayuniUniEmbedTradeNo, ItemName), Enums (PayuniUniEmbedTradeStatus, PayuniUniEmbedPaymentMethod); uses Payuni/Shared/Helpers/PayuniCrypto (no third copy)
│   │   ├── Paynow/                  # PayNow Component SDK v2 embedded gateway (ID: paynow)
│   │   │   ├── Services/PaynowGateway.php            # before_process_payment=create_payment_intent; before_order_received=localize SDK; process_refund; query_trade; admin order actions
│   │   │   ├── Http/PaynowRestClient.php              # Four-in-one: create/retrieve payment_intent + refund/retrieve_refund; Bearer PrivateKey
│   │   │   ├── Http/PaynowCallback.php                # NotifyURL power-checkout/paynow/notify (HMAC-SHA256 raw body + always 200)
│   │   │   ├── DTOs/                                  # PaynowSettingsDTO, CreatePaymentIntentParams, RefundParams
│   │   │   ├── Managers/StatusManager.php             # Status=Success/Failed; offline payment two-phase (_pc_paynow_payment_info + pending); amount guard; idempotency
│   │   │   └── Shared/                                # Helpers (WebhookVerifier, PaynowMetaKeys, PaynowTradeNo, ItemName, PaynowBlocksIntegration), Enums (PaynowPaymentMethod, PaynowIntentStatus, PaynowRefundStatus)
│   │   ├── TcatPay/                 # 黑貓PAY (Kolet) gateway (ID: tcat_pay)
│   │   │   ├── Services/TcatPayGateway.php      # AbstractPaymentGateway; sub-method field `pc_tcat_pay_method`; APN via handle_webhook(); refund/capture/void_auth/query_trade; admin action pc_tcat_pay_query_trade
│   │   │   ├── Http/TcatPayApiClient.php        # token auth (cached) + CvsOrderAppend/Query, CocsOrderAppend/Query/Cancel/CashRequest/Refund; sandbox test.4128888card.com.tw/app, prod cocs.4128888card.com.tw
│   │   │   ├── Http/TcatPayCallback.php         # REST power-checkout/tcat-pay/apn (plain-text `OK`/`RETRY` via rest_pre_echo_response)
│   │   │   ├── DTOs/                            # TcatPaySettingsDTO, CvsOrderAppendParams, CocsOrderAppendParams
│   │   │   ├── Managers/StatusManager.php       # settle_paid() only after platform query confirms; amount guard; processed-status idempotency
│   │   │   ├── Managers/TcatPayReconcileJob.php # Action Scheduler `pc_tcat_pay_reconcile` (scheduled after append; credit back-off / CVS-ATM until expiry; never cancels)
│   │   │   └── Shared/                          # Helpers (TcatPayChecksum, TcatPayMetaKeys, TcatPayTradeNo, TcatPayAmountLimits, TcatPayBlocksIntegration, ItemName), Enums (TcatPayMethod, TcatPayApnStatus), Exceptions (TcatPayApiException, TcatPayRetryLaterException)
│   │   ├── Linepay/                 # LINE Pay direct Online API v4 (ID: linepay)
│   │   │   ├── Services/LinepayGateway.php      # AbstractPaymentGateway; confirm/cancel via handle_webhook() (browser GET); refund (partial OK); admin action pc_linepay_query_trade
│   │   │   ├── Http/LinepayApiClient.php        # HMAC-SHA256 signed; request/check/confirm/details/refund; sandbox-api-pay.line.me / api-pay.line.me
│   │   │   ├── Http/LinepayReturnController.php # REST power-checkout/linepay/confirm + /cancel (GET; order_id + key + LINE-appended transactionId/orderId; always 302)
│   │   │   ├── Managers/StatusManager.php       # confirm + settle (orderId + amount snapshot guard; only transactionType=PAYMENT & payStatus=CAPTURE settles)
│   │   │   ├── Managers/LinepayReconcileJob.php # Action Scheduler `pc_linepay_reconcile` (check status first, never confirm as a probe)
│   │   │   └── Shared/                          # Helpers (LinepaySignature, LinepayOrderId `PCL{order}-{attempt}-{hex}`, LinepayMetaKeys), Enums (LinepayReturnCode, LinepayConfirmResult), Exceptions (LinepayApiException)
│   │   ├── PayuniSubscription/      # PAYUNi 信用卡定期定額 (ID: payuni_subscription; needs WooCommerce Subscriptions)
│   │   │   ├── Services/PayuniSubscriptionGateway.php  # UPP binding form (PayuniRequestParams::instance_for_token_binding) + refund/query (same rules as UPP)
│   │   │   ├── Http/CreditApiClient.php                # /api/credit 1.0 (Token 幕後授權; outcome SUCCESS/FAILED/UNKNOWN) + /api/credit_bind/query
│   │   │   ├── Managers/TokenManager.php               # on `power_checkout_payuni_payment_settled`: save token, bind to subscriptions, void 0-amount bind auth; `wc_subscriptions_object_data` excludes per-attempt meta
│   │   │   ├── Managers/TokenResolver.php              # own token → woomp legacy token (read-only) + CreditToken lookup/cache
│   │   │   ├── Managers/RenewalManager.php             # `woocommerce_scheduled_subscription_payment_payuni_subscription`; lock before API; UNKNOWN never marks failed
│   │   │   ├── Managers/RenewalReconcileJob.php        # AS `pc_payuni_sub_reconcile` (query trade, max 3 rounds)
│   │   │   ├── Managers/LegacyMigrationManager.php + MigrateCommand.php  # WP-CLI migrate (dry run default, --yes; refuses while woomp gateway enabled)
│   │   │   └── Shared/                                 # Helpers (SubscriptionBridge, CreditTokenHelper, PayuniSubscriptionMetaKeys), Enums (ChargeOutcome)
│   │   └── Shared/                  # AbstractPaymentGateway implements IPaymentProvider, PaymentApiService (REST /refund), PaymentDispatchApiService (REST /pay/{id}/dispatch), WebhookPipeline
│   │       ├── Interfaces/IPaymentProvider.php # Payment 領域統一介面（9 methods incl. get_provider_meta + verify_callback，extends IGateway；mirrors ILogisticsProvider）
│   │       ├── Interfaces/IEmbeddedPaymentProvider.php # `dispatch(WC_Order, array): array` — two-phase embedded SDK contract (no pay_session = init; with = confirm)
│   │       ├── DTOs/ProviderMetaDTO.php + PaymentCapabilitiesDTO.php # id / PaymentMode / OrderCreationStrategy / capabilities {refund, partial_refund, capture, void, query, recurring}
│   │       ├── Enums/PaymentMode.php, OrderCreationStrategy.php, WebhookOutcome.php # form-redirect|api-redirect|client-sdk; pre-create-pending|callback-creates-order; PROCESSED/DUPLICATE/SIGNATURE_INVALID/NOT_FOUND/HANDLER_ERROR
│   │       ├── Exceptions/DispatchException.php # business error with ErrorCode + HTTP status (400/409) surfaced by dispatch REST
│   │       └── Services/WebhookPipeline.php # verify → resolve order → idempotency key → handler → audit log → ack (never throws)
│   ├── Logistics/
│   │   ├── ProviderRegister.php     # Registers logistics providers + WC shipping method + checkout meta
│   │   ├── Ecpay/                   # ECPay AllInOne Logistics v2 (ID: ecpay_logistics)
│   │   │   ├── Services/EcpayLogisticsProvider.php  # implements ILogisticsProvider
│   │   │   ├── Services/WC_EcpayLogisticsShipping.php  # extends WC_Shipping_Method (classic checkout)
│   │   │   ├── Http/LogisticsApiClient.php  # AES-128-CBC (reuses Ecpg AesCrypto); RqHeader Revision 1.0.0; 5-min Timestamp
│   │   │   ├── Http/LogisticsCallback.php   # ServerReplyURL (AES-JSON 3-layer) + ClientReplyURL (selection)
│   │   │   └── DTOs/                        # EcpayLogisticsSettingsDTO, StoreSelectionParams, CreateShipmentParams
│   │   ├── Paynow/                  # PayNow Logistics (ID: paynow_logistics)
│   │   │   ├── Services/PaynowLogisticsProvider.php  # implements ILogisticsProvider; SEVEN→01/FAMI→03/HILIFE→05/TCAT→06; CVS ≤20000 / home ≤100000; idempotent ReNewOrder
│   │   │   ├── Services/WC_PaynowLogisticsShipping.php  # extends WC_Shipping_Method (per-service rates)
│   │   │   ├── Http/LogisticsApiClient.php  # Add_Order/ReNewOrder/CancelOrder/Get_Order_Info/print (DELETE for cancel; SEVEN GET /api/Order711; TCAT POST PrintBlackCatLabel)
│   │   │   ├── Http/LogisticsCallback.php   # power-checkout/paynow: logistics/selection-callback + logistics/status-callback (selection: orderid+order_key hash_equals; status: push untrusted → Get_Order_Info query; always HTTP 200)
│   │   │   ├── DTOs/                        # PaynowLogisticsSettingsDTO (test: testlogistic.paynow.com.tw / prod: logistic.paynow.com.tw), CreateShipmentParams
│   │   │   └── Shared/                      # Helpers (TripleDesCrypto [R2: ECB不是CBC], PassCodeService [SHA1], PaynowLogisticsMetaKeys [前綴_pc_paynow_logistics_], ItemName), Enums (PaynowLogisticService, PaynowDeliverMode, PaynowLogisticsStatus)
│   │   ├── Tcat/                    # 黑貓宅急便直串 (ID: tcat_logistics) — HOME only
│   │   │   ├── Services/TcatLogisticsProvider.php   # ILogisticsProvider + ISupportsConnectionTest; PrintOBT/DownloadOBT(PDF)/OBTStatus(2h cache)/ReserveAdd(return)
│   │   │   ├── Services/WC_TcatLogisticsShipping.php
│   │   │   ├── Http/TcatLogisticsApiClient.php      # test egs.suda.com.tw:8443 / prod api.suda.com.tw
│   │   │   └── Shared/                              # Helpers (TcatFieldRules, TcatLogisticsDates, TcatLogisticsMetaKeys, TcatStatusMapper), Enums (TcatSpec, TcatThermosphere), Exceptions (TcatLogisticsException)
│   │   ├── Hct/                     # 新竹物流 EDI SOAP (ID: hct_logistics) — HOME only
│   │   │   ├── Services/HctLogisticsProvider.php    # + static register_hooks(): update_option_woocommerce_hct_logistics_settings → sync waybill range
│   │   │   ├── Http/HctSoapClient.php + HctTrackClient.php  # hand-built SOAP 1.1 (.asmx, `_Json` methods); searchGoods track client
│   │   │   └── Shared/                              # Helpers (HctTrackCrypto, HctStatusMapper, HctLabelImage, HctLogisticsMetaKeys), Enums (HctProductType), Exceptions (HctLogisticsException)
│   │   ├── SfExpress/               # 順豐 IUOP (ID: sf_express) — HOME only
│   │   │   ├── Services/SfExpressProvider.php       # create/print(PDF)/query track/cancel; handle_status_callback = signed track-push
│   │   │   ├── Http/SfApiClient.php + SfTrackPushCallback.php  # push REST power-checkout/sf-express/track-push (registered even when disabled)
│   │   │   ├── Managers/TrackPushManager.php + TrackStatusManager.php  # sign verify → order by event time → per-event ack; trackUniqueId idempotency
│   │   │   └── Shared/                              # Helpers (SfCrypto, SfAccessTokenStore, SfOpcodeMapper, SfRegion, SfExpressMetaKeys), Exceptions (SfExpressException)
│   │   ├── Kerrytj/                 # 嘉里大榮 EDIEntrance (ID: kerrytj_logistics) — HOME only
│   │   │   ├── Services/KerrytjLogisticsProvider.php  # + static register_hooks(): settings save → sync ambient/cold ranges; extra methods update_shipment / print_detail
│   │   │   ├── Http/KerrytjApiClient.php + KerrytjAdminApiService.php  # admin REST logistics/{id}/kerrytj/update|detail (registered only when enabled)
│   │   │   └── Shared/                              # Helpers (KerrytjBln, KerrytjFields, KerrytjStatusMapper, KerrytjLogisticsMetaKeys), Enums (KerrytjBlnKind, KerrytjTemperature), Exceptions (KerrytjLogisticsException)
│   │   └── Shared/
│   │       ├── Interfaces/ILogisticsProvider.php  # 11-method interface incl. get_provider_meta (mirrors IInvoiceService)
│   │       ├── Interfaces/ISupportsConnectionTest.php  # optional `test_connection(): array` (read-only API; not implemented → ping 501)
│   │       ├── Interfaces/IWaybillNumberFormat.php + Helpers/Mod7CheckDigitFormat.php, PlainSerialFormat.php
│   │       ├── DTOs/LogisticsProviderMetaDTO.php + ShipmentCapabilitiesDTO.php  # id / supported_delivery_methods / capabilities {can_create_shipment, can_query_shipment, has_cvs_map, can_print, can_return, can_cancel}
│   │       ├── Enums/                             # LogisticsSubType, LogisticsAccountType, LogisticsTemperature, LogisticsPaymentScenario, LogisticsStatus (ECPay raw), DeliveryMethod (HOME|CVS), ShippingState (11 unified states; new providers return `unified_state`)
│   │       ├── Helpers/LogisticsMetaKeys.php       # Order meta CRUD helper (HPOS-aware)
│   │       └── Services/                          # LogisticsApiService (REST power-checkout/v1; PROVIDER_IDS = 7 ids), LogisticsPingApiService (POST logistics/{provider}/ping), WaybillNumberAllocator (atomic range allocator), CartLogisticsApiService
│   ├── Invoice/
│   │   ├── ProviderRegister.php     # Registers invoice providers + auto-issue hooks
│   │   ├── Amego/                   # AmegoProvider (IInvoiceService), API client, DTOs
│   │   ├── Ecpay/                   # EcpayInvoiceProvider (IInvoiceService, ID: ecpay)
│   │   │   ├── Services/EcpayInvoiceProvider.php
│   │   │   ├── Http/InvoiceApiClient.php  # AES-128-CBC
│   │   │   ├── DTOs/                      # EcpayInvoiceSettingsDTO, IssueParams, CancelParams, IssueResponse
│   │   │   └── Shared/                    # AesCrypto, Enums (EApi, ETaxType, ECarrierType)
│   │   ├── Ezpay/                   # EzpayInvoiceProvider (IInvoiceService + ISupportsAllowance + ISupportsQuery, ID: ezpay)
│   │   │   ├── Services/EzpayInvoiceProvider.php
│   │   │   ├── Http/InvoiceApiClient.php  # AES-256-CBC (PKCS#7 blocksize=32 + ZERO_PADDING + hex); CheckCode SHA256; test: cinv.ezpay.com.tw / prod: inv.ezpay.com.tw
│   │   │   ├── DTOs/                      # EzpaySettingsDTO, IssueParams, CancelParams, IssueResponse, AllowanceParams, AllowanceInvalidParams, AllowanceResponse, QueryParams, QueryResponse
│   │   │   └── Shared/                    # Helpers (AesCrypto, CheckCodeService, UrlEncoder, PiiMasker), Enums (EApi, ETaxType, ECarrierType, ECategory)
│   │   ├── Paynow/                  # PaynowInvoiceProvider (IInvoiceService + ISupportsAllowance + ISupportsQuery, ID: paynow_invoice)
│   │   │   ├── Services/PaynowInvoiceProvider.php  # const ID='paynow_invoice' (R5: 不同於金流 'paynow'); option woocommerce_paynow_invoice_settings
│   │   │   ├── Http/InvoiceApiClient.php  # Bearer JWT-Token (no symmetric encryption); type==='success'; issue/cancel/allowance/cancel-allowance/query; dev: invoiceapi-dev.paynow.com.tw / prod: invoiceapi-prod.paynow.com.tw
│   │   │   ├── DTOs/                      # PaynowInvoiceSettingsDTO, IssueParams (B2C tax_amount=0/B2B actual; carrier/donation mutex; ZeroTax requires reason), IssueResponse, AllowanceParams, AllowanceResponse, QueryParams, QueryResponse
│   │   │   └── Shared/Enums/              # ECarrierType (5 cases), ETaxType (4 cases), EZeroTaxReason (10 cases)
│   │   └── Shared/                  # IInvoiceService interface, InvoiceApiService (REST /invoices)
│   ├── Settings/
│   │   └── Services/                # WC settings tab, REST /settings CRUD (+ `checkout_enhancement` special case), default address format
│   └── Checkout/                    # Checkout Enhancement (virtual provider id `checkout_enhancement`; not in ProviderUtils container)
│       ├── ProviderRegister.php     # Registers every service's hooks unconditionally; toggles are checked at runtime inside callbacks
│       ├── DTOs/
│       │   ├── CheckoutEnhancementSettingsDTO.php  # Static-only (no wp-utils DTO base): DEFAULTS (11 keys), get_defaults (checkout_two_column: new install yes / existing site no), get_all (defaults merged) / get_stored / is_on / merge_valid (per-key validation)
│       │   └── FreeShippingStatusDTO.php           # Free-shipping calc result (achieved / diff)
│       ├── Services/
│       │   ├── NameOrderService.php                # last_name_first: TW locale key, last_name priority before first_name (`woocommerce_get_country_locale` p20)
│       │   ├── TwAddressService.php                # tw_address: `woocommerce_states` TW → 22 counties; enqueues classic-tw-address.js (district + postcode linkage, classic only)
│       │   ├── VirtualCartAddressService.php       # virtual_hide_address: classic unsets billing address fields; Blocks writes TW locale hidden + CSS-hides country (D15); locale cache reset
│       │   ├── PhoneValidationService.php          # tw_phone_validation: `^09\d{8}$` after stripping spaces/hyphens; classic `$errors`, Blocks `RouteException` 400
│       │   ├── VirtualOrderAutoCompleteService.php # virtual_auto_complete: queue on →processing, re-check + complete at `shutdown`; filter `power_checkout_virtual_auto_complete_should_complete`
│       │   ├── FreeShippingHintService.php         # free_shipping_hint: classic table row + Store API extension `power-checkout.free_shipping_hint` + Blocks script enqueue
│       │   └── TwoColumnLayoutService.php          # checkout_two_column (new install yes / existing site no): classic only; enqueues inc/assets/{css,js}/classic-two-column.*, body class `pc-tc-pending`, review-order thumbnails, one-time existing-site resolution on `init`
│       └── Shared/Helpers/
│           ├── CartInspector.php                   # is_all_virtual_cart/order (all items is_virtual; mixed = physical), is_classic_checkout / is_block_checkout
│           ├── FreeShippingCalculator.php          # Same algorithm as WC free_shipping method; returns FreeShippingStatusDTO|null
│           └── TwAdminDivision.php                 # Static TW data: 22 counties (內政部用字「臺」) / 371 districts / 3-digit postcode
└── Shared/
    ├── Utils/ProviderUtils.php      # Provider container + WC options CRUD (central to the system)
    ├── Utils/OrderUtils.php         # HPOS-aware order utilities
    └── DTOs/BaseSettingsDTO.php     # Base for all provider settings DTOs
```

### Provider System Lifecycle

All payment/invoice providers flow through `ProviderUtils`:
1. Listed in `ProviderRegister::$xxx_providers` static arrays
2. Enabled state stored in WC option: `woocommerce_{id}_settings` → `enabled`
3. Only enabled providers instantiated into `ProviderUtils::$container`

```php
ProviderUtils::is_enabled('amego');           // Check if active
ProviderUtils::get_provider('amego');         // Get from container
ProviderUtils::toggle('amego');               // Toggle enabled state
ProviderUtils::get_option('amego', 'key');    // Read setting
ProviderUtils::update_option('amego', [...]);  // Write settings
```

### PHP → JS Data Bridge

Three `wp_localize_script` data objects power the frontend:
- `window.power_checkout_data.env` — global env (nonce, URLs, user, order statuses)
- `window.power_checkout_order_data` — order detail page (gateway info, refund amounts)
- `window.power_checkout_invoice_metabox_app_data` — invoice MetaBox (provider list, invoice state)

Frontend access: always use `utils/env.ts`, never read `window` directly.

### Activation without WooCommerce

`register_activation_hook` callbacks in `plugin.php` run in the activation request, where WooCommerce may be missing or inactive. They must not touch any class that extends a WC class — even reading `SomeGateway::ID` autoloads `WC_Payment_Gateway` and is fatal. They only write options, so everything is initialized even if WooCommerce comes later (guard: `ActivationWithoutWooCommerceTest`, runs in a process without WC). The WooCommerce notice comes from `J7_Required_Plugins` (site admin only); Network Admin > Plugins has its own `Plugin::network_woocommerce_notice()`.

---

## Coding Standards

### PHP
- `declare(strict_types=1)` in every file
- `final class` by default (PHPCS enforced)
- PHP 8.1+ features: enum, readonly, named args, match expression
- PHPStan level 9 — all issues must be resolved
- Text domain: `'power_checkout'` (underscore, not hyphen)
- Hook callbacks: always static methods `[__CLASS__, 'method']`
- Exception handling: catch `\Throwable`, log via `Plugin::logger()`, never expose internals to frontend
- PSR-4: namespace `J7\PowerCheckout` → `inc/classes/`

### Vue 3 Frontend
- `<script setup lang="ts">` — Composition API only, no Options API
- `@/` alias for all imports (no relative paths)
- Element Plus only — no other UI libraries
- TanStack Vue Query defaults: `staleTime: 15min`, `retry: 0`, `refetchOnWindowFocus: false`
- `ElNotification` handled by API interceptor — don't trigger manually

### React WC Blocks
- TypeScript with JSX
- External WP/WC globals via `vite-plugin-optimizer` shimming
- Type declarations in `inc/assets/blocks/types/types.d.ts`

---

## Testing Infrastructure

- Active test suite: `tests/Integration/` — namespace `Tests\Integration\`, base class `Tests\Integration\TestCase extends WP_UnitTestCase`, bootstrap `tests/bootstrap.php`
- Config: `phpunit.xml.dist` — **group whitelist**: only `smoke` / `happy` / `error` / `edge` / `security` groups are collected; tests must be annotated with at least one group to run
- Additional test categories used: `integration`, `invoice`, `<provider>` (e.g. `ezpay`)
- Checkout Enhancement: `tests/Integration/Checkout/` (+ `tests/Integration/Settings/CheckoutEnhancementSettings*Test.php`); base class `Tests\Integration\Checkout\CheckoutTestCase` (cart session, products, shipping zones, classic validation/order creation, Store API checkout, logger capture); class-level `@group checkout`. **S1**: Store API works under `WP_UnitTestCase` — Blocks cases send real orders via `rest_do_request` (no Reflection workaround). Harness pitfalls: physical carts need `create_free_shipping_zone()` first (otherwise `needs_shipping()` is false); payable orders need `enable_bacs_gateway()`; `WC_Checkout::$fields` / `WC()->countries` singleton caches are cleared by the harness
- API mode: controlled by `API_MODE` env var (`mock` / `sandbox` / `prod`)
- Pure-logic offline verification (no WP bootstrap): `tests/offline/ezpay-pure-harness.php` — used when LocalWP DB constraints prevent `WP_UnitTestCase` from running locally
- Legacy directory `inc/tests/` exists but is **not** referenced by `phpunit.xml.dist`; treat as inactive
- E2E tests: `tests/e2e/` (Playwright) with separate `package.json` — admin, frontend, integration suites (project `api-tests`; `04-live/**` is ignored by it)
- **Live acceptance** (`tests/e2e/04-live/*.spec.ts`, Playwright project `live-acceptance`): real site + gateway/logistics sandbox with recorded video/trace; specs `slp-embedded` / `linepay` / `tcat-pay` / `tcat-logistics` / `hct` / `sf-express` / `kerrytj-settings`. Run one spec at a time: `cd tests/e2e && LIVE_ENV_FILES="<local env file(s), ';'-separated>" npx playwright test --project=live-acceptance 04-live/<spec>`. Headed Chrome (`LIVE_BROWSER_CHANNEL`, default `chrome`; headless is often blocked by WAF / cashier anti-automation), no admin storageState (guest checkout; admin steps log in inside the spec), no extra `X-WP-Nonce` header (an empty nonce makes WP answer 403 `rest_cookie_invalid_nonce` to guest `order_key` REST such as dispatch). Credentials come **only** from env vars / a local untracked env file parsed by `helpers/live-env.ts` (`.env.*` and `.tmp/` are gitignored); a spec skips with the list of missing key names; nothing credential-like is committed. Videos land in `tests/e2e/acceptance-videos/` (gitignored). `E2E_BASE_URL` overrides the site; `PC_LIVE_ACCEPTANCE=1` marks a live run (global setup/teardown skipped). SF Express uses the official public SIT credentials parsed at run time; `LIVE_LINEPAY_MANUAL=1` pauses at the LINE Pay page for a real person
- Baseline at the last full mock run (3055 tests): 4 pre-existing failures (`EzpayAesCrypto` edge + `LinePayTest` ×3, the SLP-proxied LINE Pay tests); PHPStan baseline only `RedirectSettingsDTO.php:148 isset.property`
- **Frontend pure-logic tests**: `tests/js/*.test.ts`, run with `pnpm test:js` (Node built-in `node:test` + `--experimental-strip-types`; no browser, no WP) — currently `utils/error-code.ts` domain-aware message tables
- Provider test filters (mock mode): `SlpEmbedded|SlpOrderResolver|SlpWebhookResponse|SlpReturnSync|SlpSessionIdentity`, `LinepayDirect`, `TcatPay`, `TcatLogistics|WC_TcatLogisticsShipping`, `Hct`, `Sf(Crypto|AccessTokenStore|Express|TrackPush|Region)`, `Kerrytj`, `LogisticsPingStatusCode` (see `specs/plan/2026-11-20-acceptance-report.md` §10 for the last run)

---

## REST API

| Namespace | Method | Endpoint | Auth |
|---|---|---|---|
| `power-checkout/v1` | GET | `/settings` | Nonce |
| `power-checkout/v1` | GET/POST | `/settings/{id}` | Nonce |
| `power-checkout/v1` | POST | `/settings/{id}/toggle` | Nonce |
| `power-checkout/v1` | GET/POST | `/settings/checkout_enhancement` | Nonce — special case inside `/settings/{id}` (see Checkout Enhancement Flow): GET fills defaults, POST validates per key |
| `power-checkout/v1` | GET/POST | `/settings/invoice_tax` | Nonce — special case inside `/settings/{id}`: item tax type settings (see Item Tax Type) |
| `power-checkout/v1` | POST | `/refund` | Nonce — nothing left to refund → 409 `CONFLICT` + `raw_code` `no_remaining_amount` (the UI shows the backend message as is, `SPECIFIC_RAW_CODES` in `utils/error-code.ts`) |
| `power-checkout/v1` | POST | `/refund/manual` | Nonce |
| `power-checkout/v1` | GET | `/refund/state?order_id=` | Nonce — refund button state from `AbstractPaymentGateway::get_refund_state()` (default `null` = keep UI); credit orders of NewebPay MPG / ECPay AIO / ECPay ECPG / PAYUNi UNi Embed return `{mode, label, can_refund, partial_allowed, max_amount, reason, wc_remaining}` (`statuses` too for the three smart-refund gateways) |
| `power-checkout/v1/invoices` | POST | `/issue/{order_id}` | Nonce |
| `power-checkout/v1/invoices` | POST | `/cancel/{order_id}` | Nonce |
| `power-checkout/v1` | POST | `/logistics/{order_id}/store-selection` | Nonce |
| `power-checkout/v1` | POST | `/logistics/{order_id}/create-shipment` | Nonce |
| `power-checkout/v1` | GET | `/logistics/{order_id}` | Nonce |
| `power-checkout/v1` | POST | `/logistics/{order_id}/print` | Nonce |
| `power-checkout/v1` | POST | `/logistics/{order_id}/cancel` | Nonce |
| `power-checkout/v1` | POST | `/logistics/{order_id}/return` | Nonce |
| `power-checkout/v1` | GET | `/logistics/providers/meta` | Nonce — enabled providers' `LogisticsProviderMetaDTO::to_array()` keyed by id |
| `power-checkout/v1` | POST | `/logistics/{provider}/ping` | Nonce — connection test (`ISupportsConnectionTest`); always registered (no provider needs to be enabled); unknown provider 404, not implemented 501, VALIDATION 422, other failures **424** (never 5xx) |
| `power-checkout/v1` | POST | `/logistics/{order_id}/kerrytj/update` | Nonce — Kerry TJ update shipment (registered only when `kerrytj_logistics` enabled) |
| `power-checkout/v1` | POST | `/logistics/{order_id}/kerrytj/detail` | Nonce — Kerry TJ detail PDF (same condition) |
| `power-checkout/v1` | POST | `/pay/{order_id}/dispatch` | `__return_true`; body `order_key` `hash_equals` (anti-IDOR) — embedded provider two-phase dispatch |
| `power-checkout/slp` | POST | `/webhook` | HMAC-SHA256 (signature mismatch → 401; everything else → 200, never 500) |
| `power-checkout/ecpay` | POST | `/aio/return` | CheckMacValue SHA256; `1\|OK`, or `0\|order not saved` when a received payment could not be saved (ECPay resends) |
| `power-checkout/ecpay` | POST | `/aio/payment-info` | CheckMacValue SHA256 |
| `power-checkout/ecpay` | POST | `/ecpg/return` | AES-128-CBC (TransCode + RtnCode); same answers as `/aio/return` |
| `power-checkout/ecpay` | POST | `/ecpg/create-payment` | order_key (in body) |
| `power-checkout/ecpay` | POST | `/logistics/status-callback` | MerchantID verified inside |
| `power-checkout/ecpay` | POST | `/logistics/selection-callback` | open (ClientReplyURL) |
| `power-checkout/payuni` | POST | `/upp/notify` | AES-256-GCM + HashInfo SHA256 (verified inside; always HTTP 200) |
| `power-checkout/payuni` | POST | `/uni-embed/create-payment` | order_key hash_equals (in body) |
| `power-checkout/payuni` | POST/GET | `/uni-embed/return` | ReturnURL (browser): `order_id` + `key` (order_key `hash_equals`); always 303 — order-received, or home page when the key does not match |
| `power-checkout/payuni` | POST | `/uni-embed/notify` | AES-256-GCM + HashInfo SHA256 (verified inside; always HTTP 200) |
| `power-checkout/paynow` | POST | `/notify` | HMAC-SHA256 raw body (`X-Payment-Center-Hmac-Sha256`, verified inside; always HTTP 200) |
| `power-checkout/paynow` | POST | `/submitted` | `order_id` + `order_key` (`hash_equals`); records that the customer clicked pay, never a payment result |
| `power-checkout/paynow` | POST | `/logistics/selection-callback` | returnUrl carries `orderid` + `cid`=order_key; both required + `hash_equals` (anti-IDOR) |
| `power-checkout/paynow` | POST | `/logistics/status-callback` | open; push untrusted → server-side Get_Order_Info query is source of truth (10s throttle; always HTTP 200) |
| `power-checkout/tcat-pay` | POST | `/apn` | checksum (no secret → trigger only) + platform query confirms; plain-text `OK` (200) / `RETRY` (503 → platform resends in 15 min) |
| `power-checkout/linepay` | GET | `/confirm` | browser return: `order_id` + `key` (order_key `hash_equals`) + `transactionId` + `orderId` must all match order meta; always 302 |
| `power-checkout/linepay` | GET | `/cancel` | same verification (transactionId/orderId optional on cancel); always 302 |
| `power-checkout/sf-express` | POST | `/track-push` | header `sign` = Base64(MD5(key+body+key)) over raw body; no push key configured → whole batch rejected; HTTP always 200 + SF-format ack |

`GET /settings` additionally returns `data.provider_meta.{payments,logistics}` (id → meta array) (intended for Vue to hide unsupported buttons; not consumed by any page yet).

Nonce auth requires `X-WP-Nonce` header (`wp_create_nonce('wp_rest')`).
ECPay callbacks use `permission_callback: __return_true`; auth is verified inside callback.

---

## Unified Provider Interface

### Payment

- `IPaymentProvider::get_provider_meta(): ProviderMetaDTO` — `AbstractPaymentGateway` supplies a conservative default (`form-redirect` / `pre-create-pending`, capabilities derived by reflection: only a gateway that **overrides** `process_refund` / `capture` / `void_auth` / `query_trade` can declare the capability true — method-level, admin-order-action-only abilities do not count). Gateways declare their real `PaymentMode` by overriding. All gateways are `PRE_CREATE_PENDING` (WC creates the pending order before `process_payment`)
- `GET /settings` exposes the metas under `data.provider_meta.payments`
- **Unified webhook frame** (`WebhookPipeline`, used via `AbstractPaymentGateway::handle_webhook()` — final): `verify_callback()` → `resolve_callback_order()` → `get_callback_idempotency_key()` → `process_callback()` → audit log (provider / outcome / key / elapsed; **never the body**) → `callback_ack_response()`. Always acks, never throws; idempotency key goes to order meta `_pc_callback_processed` (latest 50) **only after the handler succeeds**, so a handler exception lets the provider resend. `verify_callback()` defaults to **fail-closed** (`false`). `WebhookOutcome` tells the ack hook what happened. Used only by `tcat_pay` and `linepay`; every other gateway (including SLP embedded, which shares the SLP webhook) keeps its own callback. Gateways whose key would let a forged request pre-poison idempotency (tcat_pay, linepay) override the key to `''` and keep idempotency in their own `StatusManager`
- **Embedded dispatch** (`IEmbeddedPaymentProvider`, REST `POST /pay/{order_id}/dispatch`): check order → 404; `order_key` `hash_equals` → 403; gateway must implement `IEmbeddedPaymentProvider` → 400 `UNSUPPORTED`; `needs_payment()` → 409; then `dispatch()` (payload = body minus `order_id`/`order_key`; no `pay_session` = init, with = confirm). `DispatchException` → its own ErrorCode/HTTP (400/409, message is user-safe); any other `\Throwable` → 500 generic message (detail only in log). Currently implemented by `shopline_payment_embedded` only

### Logistics

- `ILogisticsProvider::get_provider_meta(): LogisticsProviderMetaDTO` — `supported_delivery_methods` (`DeliveryMethod::HOME|CVS`) + `ShipmentCapabilitiesDTO`. `LogisticsApiService` checks capability **before** calling the provider: declared `false` → HTTP **501** + `error_code UNSUPPORTED`. **Exempt (keep legacy status codes)**: `ecpay_logistics`, `payuni_logistics`, `paynow_logistics` (`CAPABILITY_CHECK_EXEMPT_IDS`). All 4 new providers are checked
- Provider id resolution list `LogisticsApiService::PROVIDER_IDS` (7 ids; new ones last so they never win when the request carries no provider param) is extensible via filter `power_checkout_logistics_provider_ids`
- Error → HTTP mapping in `LogisticsApiService` (`exception_response()`; commit `aaa71a2`): exceptions carrying a normalized `ErrorCode` (`error_code` / `raw_code`; the 4 new providers) map via `http_status_for()` = `ErrorCode::to_http_status()` with provider-side `502` rewritten to **424 Failed Dependency** — `NETWORK` / `PROVIDER` (connection / provider failure) → **424**, `UNSUPPORTED` → **501** (same as the capability-check 501), `AUTH` 401, `VALIDATION` 422, `NOT_FOUND` 404, `CONFLICT` / `NUMBER_EXHAUSTED` 409, `SIGNATURE` 400, `UNKNOWN` (unexpected) → **500**. Cloudflare etc. replace origin 5xx bodies, hiding the diagnostic message, hence 424. Legacy providers' plain `\Exception` (no `error_code`: ecpay / payuni / paynow) keep the message-keyword map (404 order not found / 403 state preconditions / 400 otherwise) and never produce 502. No path in `LogisticsApiService` returns 502 any more
- `ShippingState` (11 values: pending / accepted / in_transit / arrived / ready_for_pickup / picked_up / delivered / returned / failed / expired_unclaimed / cancelled; `is_terminal()`): new providers return `unified_state` from `query_shipment()` alongside their raw status; `LogisticsStatus` (ECPay raw) is untouched
- **Shared checkout layer** (`ISupportsCheckoutStoreSelection` + `Shared/Services/CheckoutLogisticsIntegration`): a provider implementing `get_checkout_shipping_method_id()` / `get_cvs_sub_types()` / `get_cart_store_selection()` gets classic **and** WooCommerce Blocks checkout support at once — one rate per sub-type (rate id `{method}[:{instance}]:{sub_type}` + rate meta `sub_type`), a「選擇門市」button for CVS sub-types (Blocks `inc/assets/blocks/pc_logistics.tsx` via `ExperimentalOrderShippingPackages`; classic `inc/assets/js/classic-pc-logistics.js`; both read `window.pcLogistics` from `wp_localize_script`), cart-level store selection through `CartLogisticsApiService` (`provider` param) + `CartLogisticsSession` token, Store API cart extension namespace `pc_logistics` (selected store), CVS without a store blocks the order (classic `$errors` / Blocks `RouteException` 400 `power_checkout_store_required`), and order meta written on `woocommerce_checkout_create_order` p20 / `woocommerce_store_api_checkout_order_processed`. Implemented by `payuni_logistics`; ECPay keeps its older dedicated integration (`BlocksLogisticsIntegration`). `CartLogisticsSession` now starts the WC session itself on plain REST requests (previously the cart-level store-selection REST answered「WC session 不可用」)
- **Status polling fallback** (`Shared/Services/ShipmentStatusPoller`, Action Scheduler hook `pc_logistics_status_poll`, group `power_checkout`, args `{order_id, provider_id}`): scheduled by `LogisticsApiService` after every successful create-shipment; each run calls the provider's `query_shipment()` (providers persist the result themselves) and reads `unified_state` — terminal `ShippingState` → stop, otherwise next interval (per-provider options `status_polling` yes/no default yes, `status_polling_intervals` minutes CSV default `5,30,120,360`, last one repeats, `status_polling_max_days` default 30). Stops on: provider disabled / no `can_query_shipment` / no `unified_state` in the result / max days / 5 consecutive query failures. A verified push calls `ShipmentStatusPoller::mark_push_received()` (meta `_pc_logistics_status_push_at`, unschedules, never re-schedules) — wired in PAYUNi status-notify and SF track-push. Order meta `_pc_logistics_poll_started_at` / `_pc_logistics_poll_round` / `_pc_logistics_poll_failures`. `ProviderRegister::resolve_enabled_provider()` falls back to the class singleton when the container is empty
- `ISupportsConnectionTest::test_connection()`: read-only API ping, **never writes data**, returns a credential-free summary; used by `POST /logistics/{provider}/ping`. Implemented by tcat_logistics / hct_logistics / sf_express / kerrytj_logistics
- `WaybillNumberAllocator` (HCT, Kerry TJ): number ranges kept in options `pc_waybill_range_{key}` / `pc_waybill_current_{key}` (autoload no). Allocation is **one atomic SQL** (`UPDATE … SET option_value = LAST_INSERT_ID(value + 1) WHERE value < end`, then `SELECT LAST_INSERT_ID()`), no read-then-write; a number once issued is never reclaimed (also after API timeout, avoiding duplicate waybills); `sync_range()` keeps the current counter if still inside the new range; number format injected via `IWaybillNumberFormat` (`Mod7CheckDigitFormat`, `PlainSerialFormat`)

---

## SLP Embedded Payment Flow (shopline_payment_embedded)

1. `before_process_payment()` only writes `_pc_slp_embedded_pending` and returns the order-received URL (no API call)
2. `before_order_received()` (order_key verified + `needs_payment()`): `EmbeddedSyncManager::sync()` active query first (30s throttle, never-throw; tradeOrderId only from server-side `_pc_payment_identity`, **never `$_GET`**); then, if still unpaid and credentials present, localizes `power_checkout_slp_embedded_data` (dispatch URL, order_key, SDK URL, `awaiting_confirmation`)
3. Frontend → dispatch **init**: returns SDK params (clientKey/merchantId/amount in cents computed server-side/env/installmentCounts); dispatch **confirm** (`pay_session` ≤ 10240 bytes, non-empty string) → `trade/payment/create` → returns `next_action` verbatim; no `nextAction` in response = creation failed (note + 500, front end must not call `pay()`)
4. Guards: confirm lock transient `pc_slp_emb_lock_{order_id}` (90s while sending — longer than the 60s request timeout — then 30s; 409 on double click; claimed inside `OrderLock::PAYMENT`); `needs_payment()` re-check (stale tab); SLP `1001`/`1006` duplicate-order → 409
4a. **Unknown result ≠ failure**: `Requester` throws `RequestException` (`$is_unknown` = timeout, unreadable body, 5xx, SLP system codes). `trade/payment/create` unknown → 424 `NETWORK`「付款確認中」, and the next confirm **reuses the same `referenceOrderId`** (`_pc_slp_embedded_attempt`); if SLP answers `1001`, the earlier trade exists but its `nextAction` was lost, so nobody can `pay()` it (inferred from the SDK docs) → one retry with a new reference in the same request. Explicit refusal → 424 `PROVIDER`, next confirm uses a new reference
4b. **Before a second trade** the previous one is queried (`assert_previous_resolved()`): paid → 409; PROCESSING / PENDING → 409; CREATED / CUSTOMER_ACTION / FAILED / EXPIRED / CANCELLED → allowed; query failure → 409 for at most 30 minutes after sending, then allowed (orders without the meta are never blocked by a query failure)
4b-1. **Changing to another gateway** (`Managers/EmbeddedPendingManager` on filter `power_checkout_pending_payment_message`, blocked by `Payment/Shared/Services/PendingPaymentGuard`; SLP redirect does not block, but choosing it counts as another gateway): only the latest `EmbeddedAttempt` matters. Trade queried on every attempt to change (`EmbeddedSyncManager::check()` settles SUCCEEDED only, other results never change the order): paid → settled and the payment method put back; FAILED / EXPIRED / CANCELLED (also from a webhook, `EmbeddedAttempt::save_status()`) and CREATED / CUSTOMER_ACTION → allowed at once; PROCESSING / PENDING / query failure / create result unknown → blocked for at most 30 minutes from the time it was sent, or until the order action `pc_pending_payment_release`
4c. The SDK's `pay()` returns **every** error (network errors too) as `error`, so the front end asks dispatch `action=check` (`done` / `failed` / `unpaid` / `waiting`) and `utils/embedded-payment.ts` decides: retry, 「付款確認中」 or redirect. No API to query by `referenceOrderId`; `idempotentKey` exists in the docs but its behaviour is not described, so it is not used
5. **Per-attempt `referenceOrderId`** (`EmbeddedReference`): `{order_id}-{attempt}-{6 hex}` (≤ 32 chars). SLP rejects reusing a `referenceOrderId` (`1001`), so each confirm generates a new one and **writes it to `_pc_slp_reference_history` before calling the API** (SLP may create the trade even if we time out). Ownership rule: a new-format reference belongs to an order only if the ID embedded equals the order ID **and** it exists in that order's history meta (server-written only; attempt numbers being guessable is harmless); legacy reference rules stay for pre-upgrade trades. `OrderResolver` and `EmbeddedSyncManager` both apply it
6. Result: shared `/power-checkout/slp/webhook` (SLP webhook rules unchanged) or the order-received active query → shared `StatusManager` (four guards). `OrderResolver` gateway check is now a whitelist (redirect + embedded)
7. Currency must be TWD; credentials = `RedirectSettingsDTO` (merchantId / apiKey / clientKey / signKey / mode) — storefront `is_available()` is false unless currency is TWD and merchantId / apiKey / clientKey are all set. `Requester` masks `apiKey` / `signKey` / `clientKey` (last 4 chars kept, recursive, case-insensitive keys) before writing WC logs
8. Refund: gateway overrides `process_refund` / `process_gateway_refund`, failure path via `fail_gateway_refund()`

[GAP: SLP sandbox PCI API (`bin/query`, `token/generate`) answers `1005 No interface access permission` even in a minimal HTML with the official SDK → card form renders and confirm succeeds, but `pay()` cannot complete; processing/refund path unverified live until SHOPLINE grants SDK permission to the sandbox merchant; mock tests cover it]

---

## Shopline Payment Flow

1. `process_payment()` → `ApiClient::create_session()` → writes `_pc_identity` (sessionId, before the EXPIRED check) → redirect to SLP hosted page
2. **Return sync (issue #18)**: customer redirected back to `order-received?key=…&tradeOrderId=…` → `before_order_received()` delegates to `Managers/ReturnSyncManager::sync()`, which queries `/trade/payment/get` **synchronously** and settles payment in the same request (the `wp` action runs before `the_content`, so the thankyou template re-reads the corrected status)
   - Gates in order: `tradeOrderId` regex whitelist `[A-Za-z0-9_-]{1,64}` → `order_key` `hash_equals` → status must be pending/failed → 30s transient throttle `pc_slp_return_sync_{order_id}` → API query (10s timeout, filter `power_checkout_slp_return_query_timeout`) → order-ownership check (issue #19): `sessionId === _pc_identity` **or** `referenceOrderId === (string) $order->get_id()`; a numeric `referenceOrderId` pointing at another order is always rejected (Session/SDK flows — installments / BNPL / bank transfer — return an `RL…` referenceOrderId, so `sessionId` is the only usable key there) → write `_pc_payment_identity` → `StatusManager`
   - **never-throw**: `sync()` returns a `ReturnSyncResult` enum instead of throwing; `before_order_received()` wraps it in a second try/catch. The thankyou page must never 500 nor skip `empty_cart()`
3. SLP sends webhook POST to `/wp-json/power-checkout/slp/webhook`
4. Webhook signature: `hash_hmac('sha256', "{timestamp}.{body}", $signKey)`
   - Response codes: signature mismatch → **401** (merchant may have mis-typed signKey; keep SLP's retry); everything else (stale timestamp / DTO parse failure / order not found / business exception / success) → **200**. Never 500 — SLP retries every 60 min forever
5. Webhook order lookup goes through `Managers/OrderResolver::resolve($tradeOrderId, $referenceOrderId, $sessionId)`: `_pc_payment_identity` first → `sessionId` ↔ `_pc_identity` (unique match; issue #19) → numeric `referenceOrderId` fallback (both fallbacks immune to "customer never returned") → gateway check (`payment_method === shopline_payment_redirect`) → consistency re-check (numeric `referenceOrderId` must equal the order ID; non-numeric reference + `sessionId` must equal `_pc_identity`) → back-fills identity on fallback hit
   - **Changed payment method**: block checkout writes the newly selected method on the order at once (PUT `/checkout`), so a customer who paid on the SLP page may have an order that already says `bacs`. Payment notices (`resolve_for_payment()`) therefore accept any payment method when the trade ID, `sessionId` or embedded reference is one **we wrote on that order**; numeric `referenceOrderId` and refund notices (`resolve()`) still require an SLP method. Placing the order again creates a new session: the replaced one is kept in `_pc_slp_session_history` (`SessionHistory`)
   - Such a payment settles only when successful and the order has not collected money another way (pending / failed / on-hold waiting for a transfer); the payment method is set back to SLP. Already collected → one「疑似重複付款」note; failure notices never touch the order. Background reconcile and return sync still only cover orders whose current method is SLP
6. `StatusManager::update_order_status($source)`: SUCCEEDED→processing (+ `set_transaction_id`), EXPIRED→cancelled, others→pending. Shared by both paths, with four guards:
   - Idempotency: `_pc_payment_processed_status` holds `"{tradeOrderId}:{status}"`
   - Terminal-state guard (SUCCEEDED only): refunded / cancelled / completed cannot be "revived" (except an order cancelled by "Hold stock", see 「Payments received after the order was cancelled」)
   - Currency guard: notified currency must equal `$order->get_currency()` (store default may be USD)
   - Amount guard: `abs(notified_cents - round(total * 100)) <= 1` (±1 cent float tolerance)
   - Runs under the shared `OrderLock::PAYMENT` (via `PendingPaymentWindow::settle()`); the lock is never a reason to drop a notice
   - `StatusSource::RETURN_SYNC` / `WEBHOOK` prefixes the order note title so support can see which path settled it
7. Refund support by payment method:

| Payment Method | Partial Refund | Full Refund |
|---|---|---|
| Credit Card | Yes | Yes |
| Apple Pay | No | Yes |
| LINE Pay | Yes | Yes |
| ZingalaCard (zero-card installment) | No | Yes |
| ATM Virtual Account | No | No |

---

## ECPay Payment Flow

### AIO Redirect (ecpay_aio)

1. `before_process_payment()` validates the checkout installment field, writes installment meta, marks `_pc_ecpay_redirect_pending`, returns order-received URL (no API call at this stage)
2. `before_order_received()` (order_key verified + `needs_payment()`) — only when redirect is pending (or no MerchantTradeNo was ever sent): generates a **new** MerchantTradeNo via `TradeNo::encode_unique()` (ECPay MerchantTradeNo is permanently unique — resend → `10300028`), appends it to `_pc_ecpay_trade_no_history`, assembles `RequestParams` (CheckMacValue SHA256) and renders auto-submit form → ECPay Cashier V5. Refresh / back / ClientBackURL do **not** auto-redirect; thank-you page shows a「前往付款」button → order-pay
3. ECPay sends server-to-server POST to `/wp-json/power-checkout/ecpay/aio/return` (ReturnURL) — CheckMacValue verified; order lookup matches current trade no **and** history (old attempts' ATM/CVS codes still settle)
4. ATM/CVS/BARCODE additionally receive `/aio/payment-info` with virtual account / store code / barcode (dedup per MerchantTradeNo). While the order still needs payment the thank-you page lists them (issue #145). The「繳費資訊」block is shared by ECPay AIO / NewebPay MPG / PAYUNi UPP: `Payment/Shared/Helpers/PaymentInfoResolver::from_order()` (reads each gateway's payment-info meta → `PaymentInfoDTO`, `null` = no code yet) + `Payment/Shared/Services/PaymentInfoView` (HTML,「複製」button, assets `inc/assets/{js,css}/payment-info*`; falls back to `execCommand`, then to selecting the text, on non-https)
5. `StatusManager::update_order_status()` maps RtnCode: `1` → processing (writes the **settled** MerchantTradeNo back to `_pc_ecpay_trade_no` so DoAction refund/capture use the paid attempt), others → pending; already-paid/refunded orders are not re-settled, a second paid attempt only adds a「疑似重複付款」note
6. Installment (`enableInstallment`, default off): ECPay hides one-time payment when `CreditInstallment` is sent, so it is **customer-selected at checkout** (classic `payment_fields()` / blocks `AioBlocksIntegration` + `onPaymentSetup`), not site-wide. Period `30` is sent as `30N` (永豐圓夢彈性分期). Choosing「不分期」clears prior installment meta; `period` variant is a developer/subscription extension point and is never touched
7. Refund support by payment method:

| Payment Method | API Refund |
|---|---|
| Credit Card (one-time/installment/period) | Yes — **smart refund** (see Smart Refund Routing below); DoAction (prod-only endpoint) response is URL-encoded (`parse_str`), not `RtnCode\|RtnMsg`; on failure: `fail_gateway_refund()` (see Refund Failure Handling) |
| ATM / WebATM / CVS / BARCODE / ApplePay | No — manual via ECPay admin |

### Late / repeated ECPay notices (AIO + ECPG, `EcpayAIO/Managers/LatePaymentManager`)

Runs after the "already paid / refunded" check and before `StatusManager`, inside `OrderLock::PAYMENT` (AIO notices use the lock too). The ack is `1|OK` except when a received payment could not be saved, see「Asking ECPay to resend」. AIO only ever settles through ReturnURL (no order-received settle, background query or manual query); ECPG through ReturnURL, `PendingManager` (order-received, changing gateway, background query).

- **Same payment again** (`_pc_ecpay_handled_trade_nos`, written after it was settled or noted) → the order is not touched whatever its status is now. Orders settled by older versions have no such meta: payment detail of the same number + `date_paid` (virtual downloadable orders have no `date_paid` in `processing`, so any non-payable status counts); `record_legacy_payment()` stores that number before any notice is processed, otherwise a second payment would create the meta without it and a resend of the first would look like an interrupted settle. `begin_handling()` creates the meta before the payment detail is stored, so an interrupted settle is recognised and finished by the resend
- **First payment** of an order on hold / pending / failed settles as before
- **Another payment** on an order that already collected money and is not waiting for payment → one「疑似重複付款」note. The merchant set it back to pending → the customer may pay again, settles
- **Cancelled order** → stays cancelled, one note per number (amount, TradeNo, MerchantTradeNo, method, where to refund). The first such payment is stored as payment detail + transaction ID, so a credit card can be refunded from the order (full refund → `refunded`); ATM / CVS / barcode and a second payment → ECPay back office. A failure notice never reopens it to pending
- **Exception: cancelled by WooCommerce "Hold stock"** (`Payment/Shared/Services/TimeoutCancelManager`, see「Payments received after the order was cancelled」) → settles as before (processing, stock / mails / status hook once) on all three paths (`LatePaymentManager::can_settle_timeout_cancelled()`). Not when the amount or currency differs, anything was refunded, or the order already collected another payment → cancelled rules above. The mark is written in the same save that sets `cancelled`, only when it is the order object WooCommerce's own loop just asked `woocommerce_cancel_unpaid_order` about (so another plugin answering "do not cancel" leaves nothing), and removed as soon as the order leaves `cancelled`. Orders cancelled before this version have no mark → stay cancelled
- **Failure notice** on a cancelled / on-hold order → one note per number (`_pc_ecpay_noted_failures`, separate from the handled numbers, so a later success of the same number is still processed)
- **Nothing is recorded as done before the database has it**: `Payment/Shared/Helpers/OrderStatusWriter` writes through a freshly read order, reads the order again and compares the status, then records the number, and only then fires WooCommerce's status hooks (stock, mails). WooCommerce itself swallows save errors, so `update_status()` returning `true` proves nothing. Not written → `\RuntimeException`, number not recorded, the next notice / background query finishes it. Notes and `PendingPaymentWindow::hold()` follow the same rule. The ack then asks ECPay to resend; ECPG is also picked up by the background query

#### Asking ECPay to resend (AIO + ECPG ReturnURL)

ECPay docs 2878 (AIO) / 9058 (ECPG): anything other than `1|OK` is resent every 5–15 minutes, four times that day; no failure format is documented. We answer HTTP 200 + plain text `0|order not saved` **only** on `Payment/Shared/Exceptions/OrderNotSavedException`: signature and order are valid, ECPay says paid, and the settlement, hold or required note is confirmed missing from our database (`OrderStatusWriter`, `EcpayMetaKeys::begin_handling()`, `LatePaymentManager`, `PendingPaymentWindow::hold()`, the duplicate-payment note). Throw it only before the number is recorded as handled, so a resend always converges. Everything else stays `1|OK`: bad signature, unknown order, failed payment, repeated notice, note-only cases, amount mismatch, another plugin failing in a hook. PaymentInfoURL (code issued) always answers `1|OK`

### Payments received after the order was cancelled (every gateway)

`Payment/Shared/Services/TimeoutCancelManager` marks an order (`_pc_timeout_cancelled`, saved together with the status) only when WooCommerce "Hold stock" cancelled it; the mark goes away as soon as the order leaves `cancelled`. Only orders with some `_pc_` meta are marked. The old name `_pc_ecpay_timeout_cancelled` is still read and cleared.

| Order | First payment, amount matches, nothing refunded | Otherwise |
|---|---|---|
| Cancelled by "Hold stock" | `processing`; stock, mails, status hooks and note once (`TimeoutCancelManager::can_settle()`) | stays cancelled + one note |
| Cancelled by the customer / merchant, or before this version (no mark) | stays cancelled + one note (amount, transaction number, method, how to refund) | same |

- PAYUNi UPP, PAYUNi subscription (first order) and NewebPay MPG share `Payment/Shared/Services/LatePaymentManager`; ECPay keeps `EcpayAIO/Managers/LatePaymentManager` (same rules, numbers = MerchantTradeNo); PayNow / 黑貓PAY / UNi Embed / SHOPLINE keep their own notes and only ask `can_settle()`
- Settling: `HandledPayments::begin()` (`_pc_handled_payments`, throws when not saved) → payment detail → `OrderStatusWriter::complete_payment()` / `write()` (reads the status back) → `HandledPayments::add()` → WooCommerce hooks. "Has a record but not this number" = interrupted → the next notice / background query / page visit finishes it. ECPay and PayNow use their own older records instead. `complete_payment()` fires the same hooks as `payment_complete()`; an exception of another plugin in those hooks only leaves a note
- Order-received page of a timeout-cancelled order still queries the platform (`AbstractPaymentGateway::before_cancelled_order_received()`, overridden by the gateways that settle on that page), and reconcile jobs keep running for it; for other cancelled orders nothing is queried there
- NewebPay notes tell whether to void (authorized, not captured) or refund; offline methods → NewebPay back office
- PAYUNi subscription: WCS cancels the subscription together with the first order and does not re-activate it; a settled first order gets a note asking the merchant to check it. Renewals are never changed by a notice once cancelled / paid: a charge that succeeded meanwhile leaves one note; a success that could not be saved stays `UNKNOWN` (locked, finished by the reconcile job, never charged again)
- LINE Pay: unchanged. `confirm()` returns before calling the API when the order is cancelled, so the customer is not charged

### ECPG Embedded (ecpay_ecpg)

1. `before_process_payment()` → `EcpgApiClient::get_token()` (GetTokenbyTrade) → token stored in `_pc_ecpay_ecpg_token`, returns order-received URL. **Every payment attempt gets a new MerchantTradeNo** (`TradeNo::encode_unique()` + `_pc_ecpay_trade_no_history`, shared with AIO): spec says「特店訂單編號均為唯一值，不可重複使用」— stage accepts re-sending GetTokenbyTrade for a number never used in CreatePayment, but a number that went through CreatePayment (card declined / 3DS abandoned) cannot be reused on retry (order-pay / block checkout reuse the same order)
2. Frontend `MountEcpgPayment()` loads ECPay JS SDK, renders embedded card form (container `#ECPayPayment`), customer enters card details → SDK returns PayToken
3. Frontend POSTs PayToken to `/wp-json/power-checkout/ecpay/ecpg/create-payment` (auth: order_key); orders that no longer `needs_payment()` → 400 (no second charge from a stale tab)
4. No explicit answer after sending (timeout, unreadable reply) → **202** `code:'pending'` (2xx here does **not** mean paid; callers must read `code`)「付款確認中」, never「建立付款失敗」; order-received queries the number (30 s throttle, `PendingManager::resolve_for_page()`) and shows the same text for at most 30 minutes. A number that was refused (`data.reload=true`), failed or timed out cannot be sent again, so the token is deleted and the page offers「前往付款」(order-pay = new number); a request that never left the server (cURL 5 / 6 / 7) can be sent again as is. Backend calls `EcpgApiClient::create_payment()` → if `ThreeDInfo.ThreeDURL` non-empty, returns `three_d_url` → frontend redirects to 3DS; otherwise waits for ReturnURL
5. ECPay sends JSON POST to `/wp-json/power-checkout/ecpay/ecpg/return` — AES-128-CBC decrypted, TransCode + RtnCode double-checked; order lookup matches current trade no **and** history; already-paid/refunded orders are not re-settled (a different paid number only adds a「疑似重複付款」note); success writes the **settled** MerchantTradeNo back to `_pc_ecpay_trade_no` (refund DoAction pairs it with the detail's TradeNo)
6. Refund: credit card only → DoAction via ecpayment domain, **smart refund** (same router as AIO); non-credit returns `WP_Error('refund_unsupported')`; on failure: `fail_gateway_refund()`

#### ATM / CVS code / CVS barcode inside ECPG (`Managers/OfflinePaymentManager`)

- Setting `offlinePayments` (`ATM` / `CVS` / `BARCODE`), **default empty for new and existing sites**. Not `allowedPayments`: its default and already-stored values contain ATM / CVS / BARCODE, so reading it would switch the methods on after an update. Empty → the GetTokenbyTrade request is the same as before
- PayToken must come from the SDK `getPayToken()` for **every** method. Sending the GetTokenbyTrade `Token` as `PayToken` always answers `5100058` (no matching token data); `EcpgApiClient::get_code()` did that and is `@deprecated`
- `ChoosePaymentList` = credit card + enabled methods. ECPay hides a method whose amount limit is exceeded, as long as another method is in the list
- create-payment response with a code → saved to `_pc_ecpay_payment_info`, order stays `pending`, response carries `code_url` (order-received), email `pc_payment_info` sent (enabled by default, only ever sent for this feature)
- ReturnURL: a code-issued notice (`RtnCode` 2 / 10100073, or `RtnCode` 1 with `TradeStatus` 0 on a code method) is never treated as paid; paid notices go through `StatusManager` as usual. `EcpgCallback` and `OfflinePaymentManager` are registered even when the gateway is disabled, so issued codes can still settle
- Overdue: the order-received page says the deadline has passed; WooCommerce hold-stock does not cancel the order before deadline + 3 days (barcode payments are reported about 2 days later), afterwards the normal WooCommerce rule applies (shared rule: `UnexpiredCodeOrderKeeper`)
- Refund: not supported by API, handled manually in the ECPay back office
- **Changing to another gateway** (`Ecpg/Managers/PendingManager` on filter `power_checkout_pending_payment_message`, blocked by `Payment/Shared/Services/PendingPaymentGuard`): `EcpgFrontendApi` records the MerchantTradeNo with `PendingPaymentWindow::open()` **before** CreatePayment; a number can be sent once (409 afterwards). Cleared by a code issued, an explicit rejection (`EcpgRejectedException`), or ReturnURL; a timeout keeps it. While recorded, another gateway is blocked for at most 30 minutes or until the order action `pc_pending_payment_release`; each attempt asks `Cashier/QueryTrade` (paid + same amount → settled; `TradeStatus` 0 also covers an unfinished 3DS, so it never means failed). A payment screen that was only opened is retired instead: the token is deleted and an old tab cannot submit. Paying again with ECPG itself is not blocked. **Paid but wrong amount** → `PendingPaymentWindow::hold()`: payment detail / method / number recorded, order `on-hold` with one note (no time limit, nothing can be paid until the merchant acts); the same payment arriving again changes nothing, unless the merchant made the order total equal → settled. If the merchant sets the order back to pending, the customer may pay again. While on hold, another successful payment only adds「疑似重複付款」

### Smart Refund Routing (ecpay_aio + ecpay_ecpg)

`EcpayAIO/Managers/CreditRefundRouter` queries the credit detail **before** refunding — ecpayment `/1.0.0/CreditDetail/QueryTrade` (AES-JSON, by MerchantTradeNo; `Http/CreditDetailClient`, used for AIO too because the AIO `/CreditDetail/QueryTrade/V2` needs CreditRefundId + CreditCheckCode we do not store). Per-request cache shared by `process_refund` (validation) and `process_gateway_refund`; never-throw (query failure → `UNKNOWN` = old direct Action=R). Status = last positive-amount `CloseData` entry (fallback top-level `Status`):

| ECPay status | Action | Amount |
|---|---|---|
| 已授權 / Authorized, 操作取消 / Operation canceled | `N` 放棄（取消授權） | **full only** (partial → `VALIDATION`, asks to capture first) |
| 要關帳 / To be captured | full → `E` 取消關帳 then `N`; partial → `R` | max = remaining refundable |
| 已關帳 / Captured | `R` 退刷 (partial OK) | max = `ClsAmt` minus refunds |
| 已取消 / Canceled, 未授權 / Unauthorized, nothing left | none (`CONFLICT`, reason) | — |
| query failure / no status | old direct `R` | — |

Each step writes an order note with the sent amount; the query-result note is written outside the DB transaction. Mock fixture filter `power_checkout_ecpay_mock_credit_detail` (API_MODE=mock). `SmartRefundMode` / `SmartRefundStateDTO` (`Payment/Shared`) are shared with UNi Embed. Known limits: ECPay auto-captures daily ~20:15–20:30 (avoid DoAction then); UnionPay「要關帳」cannot `E`. [GAP: AIO DoAction is prod-only in code; stage DoAction / credit detail are mock-tested only]

---

## Hiding Pay / Cancel While an Embedded Payment Is Being Confirmed

`Payment/Shared/Services/PendingPaymentActions`: while one of the four embedded gateways (ECPG, PayNow, SHOPLINE, PAYUNi UNi Embed) has a payment sent but not decided, `woocommerce_my_account_my_orders_actions` (p100; shared by the order list, order details and the thank-you order table) drops `pay` / `cancel`, the list gets a「付款確認中」link (outlined, no fill, text in the theme's own text color, so it does not look like a pay button; inline style handle `pc-payment-confirming`), the order page (`woocommerce_view_order` p5) and — only when the order's current method is not the one being confirmed, so there is no panel — the thank-you page explain it. Display only; the real block stays in `PendingPaymentGuard`.

- Reads order meta only (no API call, no write): `PendingPaymentWindow::get_waiting_until()` (ECPG / PayNow), `EmbeddedPendingManager::get_waiting_until()`, `AttemptManager::get_waiting_until()`. Same time limit as the server-side block, so PAYUNi「銀行處理中」is up to 24 hours and「已查到付款但未入帳」has no limit; explicit failure or the merchant's release brings the buttons back at once
- Failed orders: WooCommerce hardcodes the「pay again」button on the thank-you page (classic and block), hidden with inline CSS while confirming
- **Codes and pay links** (`PendingPaymentActions::should_hide_payment_entry( $order )`, the shared check: ask it before printing any payment code, account or pay link, and show `get_notice_html()` instead): the thank-you blocks of ECPay AIO / ECPG / NewebPay / PAYUNi UPP / PAYUNi subscription / PayNow / 黑貓PAY / LINE Pay print nothing while it is true, so a page never says "do not pay again" next to an old ATM / CVS code. It is `is_confirming()` plus one case: a 黑貓PAY card payment is unresolved (`PendingPaymentWindow`) and the order's current method is another gateway. When the current method is 黑貓PAY itself nothing is hidden (paying again with it is allowed). The order list and order details keep using `is_confirming()`
- PayNow: a code that was just issued is not "confirming". The order-received query ends the wait as soon as it finds `pending_review` with a code (`PaynowGateway::close_issued()`), otherwise the customer could not see the new account
- 黑貓PAY exception: after a verified successful card return whose result is not known yet, `should_hide_payment_entry()` is also true while the current method is 黑貓PAY (card, ATM or ibon); see Tcat Pay 5c-1. `is_confirming()` covers 黑貓PAY card payments as well, so the order list, order details, thank-you page and codes all give the same answer (`should_hide_payment_entry()` only calls it). Order changed to ECPG / PAYUNi UNi Embed meanwhile: `before_order_received()` asks `is_tcat_confirming()` and prints no card form, only the notice above (unless their own payment is being confirmed too, then their panel shows 「付款確認中」)

## Embedded Payment Background Query (ECPay ECPG + PayNow)

`Payment/Shared/Services/PendingPaymentReconcileJob` (AS hook `pc_pending_payment_reconcile`, group `power_checkout`, args `{order_id}`, one action per order covering both gateways, registered unconditionally, never-throw): when a payment notice never arrives, queries the platform for numbers that are still unresolved in `PendingPaymentWindow` (sent / released, max 3 each).

- Scheduled only when a payment is newly sent (`EcpgFrontendApi` before CreatePayment, PayNow submitted ping / first time a query shows it was sent), so an update never queries old orders. Sent again within about a minute → the action just scheduled is kept instead of cancelled and re-created. About 10 / 20 / 40 / 80 min, then 3 / 9 / 21 h after sending (7 rounds; the next round is scheduled **before** querying); stops as soon as nothing is unresolved. Filter `power_checkout_pending_payment_reconcile_delay` `( int $delay, int $order_id, int $round )`, floor 60
- ECPay `Cashier/QueryTrade` (https://developers.ecpay.com.tw/9083.md): `TradeStatus` 1 = paid; 0 = not paid **or the bank has not answered yet**, never treated as failed; 0 with an ATM / CVS / barcode type = code issued → stop. PayNow `GET /payment-intents/:id`: `success` = paid, `draft` / `canceled` = failed → stop, `pending_review` with a code → stop, others keep waiting
- Paid → same rules as the notice, inside `OrderLock::PAYMENT` (`EcpgCallback::apply()` / `PaynowCallback::apply()`), skipped when the notice settled it during the query. ECPay order cancelled / changed by the merchant / not TWD → one note with amount and trade number, detail stored for a refund, status unchanged; a later ECPay notice of that same payment does not revive the cancelled order
- Query failure, another trade's answer or an unknown status changes nothing and never releases the block; still unclear after the last round → one note asking the merchant to check the back office

## Payment Reminder Email (issue #149)

`Payment/Shared/Services/PaymentReminderJob` + `Payment/Shared/Emails/PaymentReminderEmail` (WC_Email id `pc_payment_reminder`, option `woocommerce_pc_payment_reminder_settings`, templates `inc/templates/emails/{,plain/}pc-payment-reminder.php`, theme-overridable).

- Every `*MetaKeys::update_payment_info()` of `ecpay_aio` / `ecpay_ecpg` / `newebpay_mpg` / `payuni_upp` / `tcat_pay` / `paynow` fires `power_checkout_payment_info_updated( $order )` → one AS action per order (`pc_payment_reminder`, args `{order_id}`, group `power_checkout`) at deadline − 24h; taking a new number reschedules; < 24h left or unparsable deadline → none. A new gateway with a code + confirmed deadline format: add it to `PaymentInfoResolver::from_order()` and fire the action
- Deadline = `PaymentInfoDTO::get_expire_timestamp()`: always Asia/Taipei (never the site timezone), date-only = 23:59:59, unknown format → `null` (never guess). **Not scheduled**: SHOPLINE virtual account (`dueDate` format not documented). Scheduling happens only when the code is written, so codes already stored before an upgrade get no reminder
- `run()` re-reads the order: `needs_payment()`, current payment method still has a code, not expired, due (executed early → rescheduled); at most one mail per code — `_pc_payment_reminder_sent` is written **before** sending; disabled email → nothing sent, not marked
- **A payment is still being confirmed** (`PendingPaymentActions::should_hide_payment_entry()`): the mail (it carries the code) is not sent, nothing is marked, and one action is scheduled `CONFIRMING_RETRY` (10 min) later; every run re-checks all conditions, so a failed / timed out / released payment gets the mail once, a paid one never, and it stops at the deadline. Checked only in `run()`: a direct `$email->trigger()` still sends. `PaymentInfoEmail` does not ask (it is sent the moment the code is issued)
- Default on/off: option `power_checkout_payment_reminder_default_enabled` resolved once on `init` p1 (must stay earlier than `TwoColumnLayoutService` p5, whose flag is one of the existing-site traces): existing site → `no`, new install → `yes`; missing → off. Admin-saved value always wins
- Order link: member → My Account view-order; guest → order-received with key (WC empties the cart on order-received, so members are not sent there)

## Unexpired ATM / CVS Codes vs WooCommerce "Hold stock"

`Payment/Shared/Services/UnexpiredCodeOrderKeeper` (filter `woocommerce_cancel_unpaid_order` p20, registered unconditionally, never-throw): `wc_cancel_unpaid_orders()` no longer cancels an order that still has an unexpired code. Only turns "cancel" into "keep"; WooCommerce asks again every round, so once the deadline passes the normal rule applies. `GRACE` keeps the order a little longer after the deadline, **only** for gateways whose official docs say the paid notice comes late: ECPay 3 days (developers.ecpay.com.tw 2878 / 9058: barcode notices are sent two days after payment; AIO and ECPG share the meta key, so ATM / CVS get it too). NewebPay / PAYUNi / PayNow / 黑貓PAY docs mention no delay → 0. No code / no deadline / unparsable deadline → untouched. Manual cancellation never goes through this filter.

- Looks at every payment-info meta on the order (ECPay AIO + ECPG, NewebPay, PAYUNi UPP, Tcat Pay, PayNow), not only the current payment method: a customer who switched to card but did not finish can still pay the old code. A new gateway with a code: `PaymentInfoResolver::from_order()` is enough for the current method; add its meta to `SOURCES` to cover switched orders
- Stock reservation (`wc_reserved_stock`) still ends after the hold time as before; only the order status is kept. SHOPLINE virtual account is not covered (`dueDate` format not documented)

---

## NewebPay MPG Payment Flow (newebpay_mpg)

1. `before_process_payment()` marks `_pc_newebpay_redirect_pending` and returns the order-received URL (no API call)
2. `before_order_received()` auto-submits the MPG form **only** when the redirect is pending (or no MerchantOrderNo was ever sent); each attempt gets a new number via `MpgOrderNo::encode_unique()` (NewebPay rejects resubmitting a used number with `MPG03008`, even for an unpaid ATM code) and appends it to `_pc_newebpay_order_no_history`. Plain revisits (ATM/CVS code issued, payment failed, MPG03008 bounce, refresh) never auto-submit — issue #25 infinite loop
3. thank-you page (`woocommerce_thankyou_newebpay_mpg`): shows ATM account / CVS code / barcode + expiry from `_pc_newebpay_payment_info` (CustomerURL points to our ReturnURL, so NewebPay never shows the code to the customer); pending without a code → 「前往付款」 (order-pay)
4. `TradeInfoCrypto::decrypt()` strips 1–32 PKCS#7 padding manually — NewebPay pads with a **32-byte** block (pad > 16 breaks OpenSSL's default unpad, issue #24)
5. **Credit refund routing** (`Managers/RefundRouter` + `DTOs/MpgRefundState` + `Shared/Enums/MpgRefundMode`): NewebPay rejects a refund on an uncaptured trade with `TRA10039`「退款金額已超過請款金額」(prod order 4469). `process_refund` first queries QueryTradeInfo (per-request cache, shared with `process_gateway_refund`): `TradeStatus=1` + `CloseStatus=0` → Cancel (void auth, **full amount only**, partial → `VALIDATION`); `CloseStatus=1` → Close CloseType=1 `Cancel=1` (cancel capture) then Cancel; `CloseStatus=2/3` → Close CloseType=2 (partial OK, max `BackBalance` = remaining refundable); `TradeStatus=3/6`, other status, or `BackBalance=0` → `CONFLICT`, no API; query failure / missing `CloseStatus` → `UNKNOWN` = old direct refund. Each step writes an order note (query result note is written outside the DB transaction so it survives rollback); failure notes carry the sent `Amt`. Sandbox facts (2026-12-20): capture is simulated instantly (`CloseStatus` 0 → 3, so `CloseStatus=1` is mock-tested only), cancel-capture after that → `TRA10094`, void after capture → `TRA10048`, a 2nd partial refund the same day → `TRA10030`. UI: Vue `RefundDialog` and the WC native refund area (`js/src/external/RefundState`, loads on「退款」click) relabel the button「取消授權 / 取消請款並取消授權 / 退款」or disable it with the reason (`utils/refund-state.ts`, `pnpm test:js`). `ACTION_CAPTURE` / `ACTION_CANCEL_AUTH` order actions unchanged
6. `StatusManager`: paid = `RespondCode=00` **or** (offline type + `PayTime`); code-issued = offline type + not paid → write payment info, keep pending; a re-taken code (current MerchantOrderNo, different content) overwrites the info while resends / old numbers do not; failure notices on paid / code-issued orders only add a note (never overwrite detail/info or revert status); paid writes the settled MerchantOrderNo back to `_pc_newebpay_order_no` (QueryTradeInfo); callback lookup matches current number **and** history

## Refund Failure Handling (all gateways)

Gateway refunds are sent in `process_gateway_refund()` on `woocommerce_order_refunded` — **after** `wc_create_refund()` has already flipped a full refund to `refunded`. Every gateway's catch block (SLP / AIO / ECPG / NewebPay MPG / PAYUNi UPP / UNi Embed / PayNow) calls `AbstractPaymentGateway::fail_gateway_refund()`:

1. order note `❌ {gateway} 退款失敗：{reason}`
2. delete the WC refund (no money moved → no refund record)
3. full refund: roll the order back to its **pre-refund status** (remembered by `remember_status_before_refund` on `woocommerce_order_status_changed`; fallback `processing`)
4. `record_refund_error()` → `_pc_refund_error` meta (read-once) → REST `/refund` returns it via `consume_refund_error()` (error_code + raw_code + message)

PayNow ATM refund with missing bank fields is treated as a failure (`ErrorCode::VALIDATION`) so the admin can fill them in and retry.

---

## PAYUNi UPP Payment Flow (payuni_upp)

1. `before_process_payment()` only marks `_pc_payuni_redirect_pending=yes` and returns the order-received URL — no API call, no trade number yet
2. `before_order_received()`:
   - **ReturnURL sync first**: PAYUNi returns the browser with a Form POST carrying the same signed `EncryptInfo`/`HashInfo` as NotifyURL → passed to `PayuniCallback::handle_notify()` (same verification + guards). Settles the order even when NotifyURL cannot reach the site (localhost, firewall). Forged POSTs fail HashInfo
   - auto-submits the UPP form **only** when redirect is pending (or the order never sent a number). Plain revisits (ATM/CVS code issued, failed payment, refresh, ReturnURL) never re-submit — the old behaviour re-sent the same `PCU{order_id}` (UPP01007 / second trade) and customers never saw their ATM code
   - each attempt gets a new MerTradeNo `PayuniTradeNo::encode_unique()` = `PCU{order_id}_{timestamp}` (≤25), written to `_pc_payuni_trade_no` + `_pc_payuni_trade_no_history` before rendering; `parse_order_id()` accepts both the new and the legacy `PCU{order_id}` format
3. thank-you (`woocommerce_thankyou_payuni_upp` → `render_thankyou_payment_info()`): ATM/CVS payment info (bank code / account / store / expiry) or a「前往付款」(order-pay) link for pending orders
4. PAYUNi sends server-to-server POST to `/wp-json/power-checkout/payuni/upp/notify` (NotifyURL)
5. Callback verification chain: outer `Status=SUCCESS` → `MerID` timing-safe compare → `EncryptInfo`/`HashInfo` present → `HashInfo` `hash_equals` verify → AES-256-GCM decrypt → lookup order by `_pc_payuni_trade_no` **then** `_pc_payuni_trade_no_history` → idempotency → `StatusManager`
6. `StatusManager::update_order_status()` maps `TradeStatus`: `1`(paid) → amount guard → `payment_complete()` → processing + `settle_trade_no()` (the paid MerTradeNo becomes current, so query/refund/capture target it); `0`(get code) → write `_pc_payuni_payment_info` + pending; `2`/`3`/`8` → pending + order note
7. All NotifyURL paths (including `\Throwable`) always return HTTP 200

Sandbox facts (verified 2026-11-25): `/api/trade/query` decrypts to `{Status, Message, Result:[…]}` — trade fields live in `Result[n]` and there is no `MerID`; `QueryTradeClient::query()` flattens the matching row (`flatten_result()`) and fills `MerID` (own signed request) so 查詢補單 works. Business errors (e.g. `CLOSE03001` 關帳狀態不符合, logistics `DEF05019`) return an outer error code **with** a signed EncryptInfo whose inner `Message` holds the reason — clients surface it only after HashInfo verification.

Refund support by payment method (determined by PAYUNi `PaymentType` in `_pc_payuni_payment_detail`, not frontend):

| Payment Method | API Refund |
|---|---|
| Credit Card (PaymentType=1) | Yes — routed by trade-query `CloseStatus`: `2`/unknown → Close CloseType=2 (`/api/trade/close`, partial OK); `9` (未請款) → full refund becomes `/api/trade/cancel` (void auth, `_pc_payuni_capture_status='voided'`), partial refund rejected with a「先請款」message; `1`/`7` (請款中) → rejected「請款完成後再退」. wpdb TRANSACTION + ROLLBACK + `fail_gateway_refund()` on failure |
| ATM / CVS / icash / LINE Pay / JKoPay / etc. | No — `WP_Error('refund_unsupported')`, manual via PAYUNi admin |

Admin order actions (credit card only):

| Action | API |
|---|---|
| 查詢補單 (`pc_payuni_query_trade`) | `/api/trade/query` — if TradeStatus=1 + DataSource=A + not processing → `StatusManager` |
| 請款 (`pc_payuni_capture`) | Close CloseType=1; writes `_pc_payuni_capture_status='captured'` |
| 取消授權 (`pc_payuni_cancel_auth`) | `/api/trade/cancel`; writes `_pc_payuni_capture_status='voided'` |

Encryption: **AES-256-GCM** `hex(base64(cipher):::base64(tag))`; `HashInfo = strtoupper(sha256(HashKey+EncryptInfo+HashIV))`; distinct from ECPay AES-128-CBC and ezPay AES-256-CBC. `PayuniCrypto` (Payment namespace) is a same-source copy of Logistics `PayuniCrypto`; both must stay in sync.

Environment: sandbox `https://sandbox-api.payuni.com.tw/api/upp` / prod `https://api.payuni.com.tw/api/upp`; test mode accepts real sandbox credentials (admin inputs stay editable); empty credentials fall back to the official doc test vector (mock-only, cannot reach sandbox).

---

## PAYUNi UNi Embed Payment Flow (payuni_uni_embed)

1. `before_process_payment()` and `before_order_received()` both go through `AttemptManager::prepare()` (repay decision below) → `ready` = usable SDK token stored in `_pc_payuni_uni_sdk_token`, `waiting` = previous attempt unresolved, settled = the query found it paid. Always returns the order-received URL
2. `before_order_received()` localizes `state` (`ready` / `waiting` / `error`), SDK token, `token_id`, `amount_id`, `expires_in` (`amount_id` = keyed hash of the amount: a visitor who has not logged in or verified the Email must not see the total anywhere in the page); frontend `MountPayuniUniEmbed()` renders the card form, 「付款確認中」 or the load-failure message
3. Frontend POSTs to `/wp-json/power-checkout/payuni/uni-embed/create-payment` (auth: `order_key` `hash_equals`; `token_id` / `amount_id` optional for old cached JS) → `AttemptManager::begin_send()` writes `sent_at` + amount **before** the API call; stale token / changed amount / already sent / order no longer payable → 409, nothing sent
4. Backend calls `MerchantTradeClient::execute()` (`/api/iframe/merchant_trade` V1.0, TradeAmt computed server-side) → `three_d_url` → frontend redirects to 3DS; result unknown after sending (timeout, connection reset, HTTP 5xx, unreadable reply, bank still processing) → **202** `code:'pending'` + the same「付款確認中」text a reload shows (never「授權失敗」: the card may be charged); only an explicit PAYUNi refusal → 400 with「授權失敗：{reason}」and `data.reload=true` (a token works only once). The browser failing to reach the store (or 5xx from it) → `showUnconfirmed()`
5. PAYUNi sends server-to-server POST to `/wp-json/power-checkout/payuni/uni-embed/notify` (NotifyURL)
6. Callback verification chain: outer `Status=SUCCESS` → `MerID` timing-safe compare → `EncryptInfo`/`HashInfo` present → `HashInfo` `hash_equals` verify → AES-256-GCM decrypt → lookup order by `_pc_payuni_uni_trade_no`, then by older numbers in `_pc_payuni_uni_attempts` → `StatusManager`
7. `StatusManager::update_order_status()` runs inside `OrderLock` (MySQL `GET_LOCK`, order re-read in the lock), because NotifyURL, the order-received query and the background job can settle at the same time. The lock scope is `OrderLock::PAYMENT`, shared by every gateway that settles under a lock: never give a gateway its own scope (two gateways succeeding at once would both settle; old MySQL also releases the first lock when a second one is taken). `1`(paid) → amount + Gateway=9 guard → processing; paid amount equals what was sent but the order total changed since → `on-hold` + note; an attempt is `closed` **only after** the result is confirmed in the DB (`StatusManager::finish()`; closing first would leave money taken + order pending + nobody reconciling when the process dies half-way); order already collected (incl. custom statuses) → one「疑似重複付款」note per TradeNo, order untouched, and that TradeNo never settles the order later, even after the merchant sets it back to pending (`can_settle()`); cancelled order's only payment → stays cancelled (unless "Hold stock" cancelled it, see 「Payments received after the order was cancelled」), payment detail + transaction ID stored so it can be refunded; COD order →「請不要再向顧客收款」note; fully refunded at PAYUNi (`RefundStatus`) → never settled, partial refund → `on-hold`; order switched to another gateway but still unpaid → settled and the payment method set back; `2`/`3`/`8` → pending + order note
8. All NotifyURL paths (including `\Throwable`) always return HTTP 200
9. **Back to the store after 3DS** (`PayuniUniEmbedReturn`): `merchant_trade` carries `ReturnURL` (per request, nothing to set in the PAYUNi back office; without it the customer stays on PAYUNi's result page). PAYUNi Form-POSTs the browser there → 303 to order-received. Not order-received directly: a cross-site POST carries no login cookie. The posted result is **never used**; a valid `HashInfo` for an unresolved attempt of this order only makes the server query PAYUNi (`AttemptManager::await_result()`, up to 5 s, because the query still answers `9` for about 1 s after the browser is sent back — sandbox). Paid → order page; failed → new card form with「上一次付款沒有成功」(`has_failed_before()`); undecided → 「付款確認中」. Payments without 3DS show「付款已送出」and reload once after 2 s

**Repay decision** (`Managers/AttemptManager`, records in `_pc_payuni_uni_attempts`; HTTP outside the lock, decisions inside). Previous attempt queried by its own MerTradeNo:

| PAYUNi says | Action |
|---|---|
| never sent (`sent_at` empty) | new token, same number, no query |
| `1` paid (DataSource A) | settle, no new token |
| `2` / `3` / `4` | new token + new number `PCE{order_id}_{ts}` |
| `9` unpaid (3DS not finished) | wait; released 30 min after sending, still tracked (the sandbox turns such trades into paid 2–3 min later, so `9` is **not** a failure) |
| `QUERY03001` not found | wait, unless PAYUNi explicitly rejected it or the token expired > 5 min ago |
| `8` / DataSource B / query failure / unknown | wait |

Each record keeps `mer_id` + `mode`: after the merchant switches shop or mode, old attempts are not queried and stay unresolved (the new shop always answers not-found).

**Changing to another gateway** (`Payment/Shared/Services/PendingPaymentGuard`, filter `power_checkout_pending_payment_message` `( string $message, \WC_Order $order, string $chosen )`, non-empty = blocked): order-pay page (`woocommerce_before_pay_action`), classic checkout resuming an order (`woocommerce_resume_order`), Store API `checkout` / `checkout/{id}` POST (`woocommerce_store_api_checkout_update_order_from_request` p1 → 400 `power_checkout_payment_pending`). Unlike paying again with PAYUNi (no time limit: only a result or the merchant's release unblocks it), changing to another gateway has a limit counted from `sent_at` (`AttemptManager::blocks_switch_until()`): 30 minutes when the query fails, the shop settings changed or PAYUNi is disabled; 24 hours when the last known status is `8` (PAYUNi docs /web/#/7/512 give no upper bound, only「query after 15 minutes」); never when the query already said paid but it could not be settled. After the limit the attempt stays `sent` and is still queried, so a late success is settled or noted as a duplicate. The merchant gets a note (`note_blocked()`, once per attempt and situation) saying every payment method is paused, until when, and which order action releases it. An attempt never sent does not block and is voided (`retire_unsent()`) so the old tab cannot send it. Block checkout writes the selected method on every PUT, so the order may already say `bacs` while the PAYUNi attempt is unresolved — never use the order's payment method to decide whether PAYUNi needs checking.

**Block checkout**: setting `blocks_checkout` (`yes` / `no`); while `no`, the method is not registered and WooCommerce's block editor keeps saying it does not support the block. Not saved yet → `Services/BlocksCheckoutDefault`: existing site `no`, new install `yes`. The option `power_checkout_payuni_uni_blocks_new_install` only records new / existing (resolved once on `init` p0, must stay before `InvoiceFailureDefaults` p1), so changing the two constants changes every site that never saved the setting. Same order-received page as classic (3DS, unknown result, repay). Hidden when the total is outside `get_limits()` (1–199,999 and the merchant's min / max), the currency is not TWD (`utils/block-payment.ts`, checked in the browser on every cart change) or the cart needs another capability such as subscriptions (`supports` = products + refunds only). No saved cards.

**Description**: UNi Embed has no installments (`useInst: false`); a stored description equal to the old default (which mentioned them) is replaced when read (`PayuniUniEmbedSettingsDTO::replace_old_default_description()`), the option is never rewritten.

Page-triggered queries: at most one round per 30 s per order, 8 s timeout, 3 numbers. `ReconcileJob` (`pc_payuni_uni_reconcile`) keeps querying for 3 days after every send (also scheduled when a pre-upgrade order is first adopted); when there is still no result 30 minutes after sending it leaves a note, and the order action `pc_payuni_uni_release` lets the merchant allow another payment.

**`token_get` is deterministic**: the same MerID + Timestamp + IFrameDomain returns the same SDK_TOKEN, so two customers checking out in the same second shared one token and the card of one was charged for the other's order. Never pass `time()`; `TokenTimestamp::next()` hands out a unique Timestamp atomically (option `pc_payuni_uni_token_timestamp`), the limit is inside the same SQL (`WHERE`), so a refused request never moves the counter. PAYUNi docs give no range; sandbox: up to 605 s in the past / 5 s in the future accepted, `TokenExpired` is always fetch time + 600 s. Using 300 s of the past = ~300 checkouts at once, then 1 per second, site-wide. Each order may fetch 10 tokens per 10 minutes (`_pc_payuni_uni_token_fetches`).

Refund support (determined by `PaymentType` in `_pc_payuni_uni_payment_detail`):

| Payment Method | API Refund |
|---|---|
| Credit Card (PaymentType=1) | Yes — **smart refund** (`Managers/RefundRouter`, trade query first, per-request cache, never-throw): `TradeStatus=3` → none; `CloseStatus` `9`/`3` (未請款/請款取消) → `/api/trade/cancel` (full only); `1` (請款申請中) → Close `CloseType=-1` (取消請款) then cancel (full only); `7` (處理中) → none; `2` (已請款) → Close CloseType=2 (partial OK, max `RemainAmt`, `0` → none); query failure → old direct CloseType=2. wpdb TRANSACTION + ROLLBACK + `fail_gateway_refund()` on failure. `UniQueryTradeClient` now flattens `Result[n]` (also fixes 查詢補單) |
| Others | No — `WP_Error('refund_unsupported')`, manual via PAYUNi admin |

Admin order actions (credit card only):

| Action | API |
|---|---|
| 查詢補單 (`pc_payuni_uni_query_trade`) | `/api/trade/query` — if TradeStatus=1 + DataSource=A + not processing → `StatusManager` |
| 請款 (`pc_payuni_uni_capture`) | Close CloseType=1; writes `_pc_payuni_uni_capture_status='captured'` |
| 取消授權 (`pc_payuni_uni_cancel_auth`) | `/api/trade/cancel`; writes `_pc_payuni_uni_capture_status='voided'` |
| 允許重新付款 (`pc_payuni_uni_release`) | shown only while the previous attempt blocks payment; queries once more, then releases it (still tracked) |

Encryption: same **AES-256-GCM** as UPP (`PayuniCrypto` shared, no third copy); environment: sandbox `https://sandbox-api.payuni.com.tw` / prod `https://api.payuni.com.tw`.

---

## PayNow Payment Flow (paynow)

1. `before_process_payment()` writes idempotency keys `_pc_paynow_trade_no` (format `PCN{order_id}`) + calls `PaynowRestClient::create_payment_intent()` (Bearer PrivateKey, POST `/payment-intents`) → stores `_pc_paynow_payment_intent_id` (`pp_xxx`) and `_pc_paynow_secret` (SDK secret `pp_xxx_st_xxx`) → returns order-received URL; idempotency: if `_pc_paynow_payment_intent_id` already exists, skips API call and returns URL directly
1a. **Code already issued** (ATM / CVS): the intent cannot be paid any other way and PayNow refuses a used `paymentNo` (`PaymentNo already exists`), so paying again with PayNow creates a new intent with `PCN{order_id}_{timestamp}`; the old id goes to `_pc_paynow_payment_intent_history` and still settles through the webhook (a second success only adds a「疑似重複付款」note)
1b. **Payment number already used** (two sites sharing one key, a reinstalled site): only an explicit `PaymentNo already exists` (HTTP 400, `PaynowErrorMessage::is_duplicate_no()`) makes `create_payment_intent()` retry with `PCN{order_id}_{timestamp}`, at most 2 times, one order note each; timeout / 5xx / redirect / unreadable reply never changes the number. Creation runs in its own per-order lock (`paynow_create`); an intent another request just created is reused. PayNow cannot look an intent up by payment number (sandbox: 404, no list), so a lost earlier intent cannot be adopted; its `secret` was only in the lost response, so nobody can pay it. Every number is written to `_pc_paynow_trade_no_history` before the call. A verified success for an unknown `PaymentIntentId` settles only if its `PaymentNo` is a timestamped number from this order's history and the amount matches; a plain `PCN{order_id}` may belong to another site → one note, not settled
1c. Creation failure: the customer sees `get_checkout_error_message()` (Chinese, next step); the original message stays in the order note / log
2. `before_order_received()` first queries the intent (8s timeout, 4s when a code was already issued, never-throw; `success` → settled at once through `PendingManager::settle_paid()`, the same path as the background query, only when the visitor may view the order (a visitor with the right order key who may not view it still triggers the query, but never a settlement); the order lock is waited for at most 2 s (`SHORT_LOCK_WAIT`), then it is left to the background query; the customer picks the method inside the SDK and the code is only returned to the browser): `pending_review` with `atmInfo` / `convenienceStoreInfo` → saves `_pc_paynow_payment_info`, no payment form, `woocommerce_thankyou_paynow` lists the code; other `pending_review` / `processing` / `success` → `awaiting_confirmation=yes`「付款確認中」; otherwise it localizes `public_key`/`secret`/`env`/`order_received_url` to page; frontend `MountPaynowPayment()` loads PayNow Component SDK v2 (CDN `https://js.paynow.com.tw/sdk/v2/index.js`), renders embedded iframe, customer submits payment → SDK `checkout()` directly completes authorization + 3DS with PayNow servers — **no `create-payment` POST to backend**; on SDK success, frontend redirects to order-received; payment result is determined by Webhook. `checkout()` returns network errors as `error` without `status`: only missing fields and 4xx count as failed (`isPaynowRejected()`), everything else shows「付款確認中」+ reload (the same intent cannot be charged twice). A real failure shows Chinese text from `utils/paynow-error.ts`; the original goes to `/paynow/submitted` as `reason` → masked order note (deduplicated, at most 5 per order, then log only)
3. PayNow sends server-to-server POST to `/wp-json/power-checkout/paynow/notify` (NotifyURL)
4. Callback verification chain: take `$request->get_body()` raw + `X-Payment-Center-Hmac-Sha256` header → `WebhookVerifier::verify()` (HMAC-SHA256, key=PrivateKey, `strtoupper` + `hash_equals`, against raw body — never re-encode) → decode JSON → lookup order by `_pc_paynow_payment_intent_id` (`get_order_by_payment_intent_id`) → amount guard → idempotency → `StatusManager`
5. `StatusManager::update_order_status()` maps `Status`: `Success` → amount guard (`ctype_digit` + `ceil` compare) → idempotency (already processing → skip) → by `PaymentType`: instant (Credit/Installment/LINEPay/ApplePay) → write `_pc_paynow_payment_detail` + `settle()` → processing; offline pending phase (ATM/ConvenienceStore) → write `_pc_paynow_payment_info` + maintain pending; offline `Success` → same `settle()` → processing; `Failed` → maintain pending + order note
5a. **Money received after the order was closed** (`StatusManager::note_payment_after_closed()`): a verified success on an order that is already processing (set by hand before the money arrived) / cancelled / refunded / completed leaves one note per intent (amount, transaction number, what to do; a different amount is said explicitly) and never changes the status. When the order has no earlier collection, the payment detail + transaction ID are stored so it can be refunded from the order. A payment already recorded → no note. Wrong signature → log only An order cancelled by "Hold stock" is settled instead, see 「Payments received after the order was cancelled」.
5b. **A resend never changes a status the merchant set**: a payment that was already settled (payment detail of the same intent + `date_paid`) is ignored whatever the order status is now (on-hold / pending / custom). Payment detail without `date_paid` = settling was interrupted → the resend finishes it; an on-hold order that never collected money is still settled by its first notice
6. All NotifyURL paths (including `\Throwable`) always return HTTP 200
7. **Changing to another gateway** (`PaynowGateway::get_pending_message()` on filter `power_checkout_pending_payment_message`, blocked by `Payment/Shared/Services/PendingPaymentGuard`): the SDK submits straight to PayNow, so the intent is queried every time. `draft` / `canceled` / code issued but unpaid → allowed; `success` → settled; anything else or a query failure → blocked for at most 30 minutes (`PendingPaymentWindow`, starts when first seen) or until the merchant uses the order action `pc_pending_payment_release`. PayNow has no API to cancel an intent: an old tab can still pay after the switch → the webhook settles an unpaid order and puts the payment method back, or adds one「疑似重複付款」note when the order is already paid. **Paid but wrong amount** → `PendingPaymentWindow::hold()`: payment detail / method / number recorded, order `on-hold` with one note (no time limit, nothing can be paid until the merchant acts); the same payment arriving again changes nothing, unless the merchant made the order total equal → settled. If the merchant sets the order back to pending, the customer may pay again. While on hold, another successful payment only adds「疑似重複付款」 (a held intent is not reused: paying again with PayNow creates a new one)

5a. **Settled only once the database has it** (webhook, background query, order-received and admin query share this): `StatusManager::settle()` does what `payment_complete()` + `update_status( processing )` did (same WooCommerce hooks and filters, transaction id, date paid) but writes through `OrderStatusWriter`; only after the status is read back is the intent added to `_pc_paynow_handled_intents` and the pending record closed. Not saved → exception, no stock / mail / hook, the record stays (`is_waiting` keeps the customer from paying again) and the next notification / background query / page visit finishes it, one note only. The webhook always answers 200, so PayNow never resends: `PendingManager::watch()` opens the record when there was none (ATM / CVS) and schedules the background query. An intent in `_pc_paynow_handled_intents` never changes the order again (merchant moved it to on-hold); orders settled before this meta existed fall back to payment detail + date paid. `date_paid` alone proves nothing: under HPOS it lives in another table and can be saved while the status is not
8. **Submitted ping + background query**: the SDK submits straight to PayNow, so the front end calls `POST power-checkout/paynow/submitted` (`order_id` + `order_key`, `keepalive`, never awaited) when the customer clicks pay → `Managers/PendingManager::submit()` starts the wait and schedules `PendingPaymentReconcileJob`; `rejected=yes` only makes the server query PayNow (`draft` = failed → the wait ends, unless the customer submitted again meanwhile), at most once per order every 10 s (`check_rejected()`; skipped = the wait simply goes on). The response `data.confirming` says whether the payment is still being confirmed, never a payment result. The browser's word is never used as a payment result. Order-received: query failure / unknown status after a submit → still「付款確認中」

**Refund result** (`Managers/RefundManager`, `DTOs/RefundResult`, `Shared/Helpers/PaynowErrorMessage`):

- Official response fields (docs `apidoc/payment-intent-refund`) are `result.uuid` / `result.status` / `result.rejectReason` / `createdAt`; the old code read `id` / `type` / `RejectReason`, so a real successful refund was treated as failed. Old names are still accepted (stored details, mocks). Envelope `type=success` alone never means refunded
- Each WC refund keeps its own PayNow refund: refund meta `_pc_paynow_refund_state` (`sending` / `processing` / `unknown` / `success` / `abandoned`), `_pc_paynow_refund_uuid`, `_intent_id`, `_sent_at`, `_previous_status`. `_pc_paynow_refund_detail` stays the latest response only
- **Failed** only when PayNow says so (4xx, `failed` / `rejected` / validation error) or the request was never sent (cURL 5 / 6 / 7) → `fail_gateway_refund()` with the PayNow reason; `R0xx` codes get the official text. Reasons are stripped of HTML, the PrivateKey and 9+ digit numbers; a non-JSON body is never copied into notes
- **Undecided** (`processing`, timeout, 5xx, unreadable body): the WC refund is kept, a fully refunded order goes to on-hold (a resent payment notice cannot move it back to processing), and the refund dialog shows the message. While one is `unknown` / `sending`, `process_refund()` refuses any new refund
- **After `claim()` everything that is not an explicit rejection is undecided**: an exception or Error thrown by another plugin in an HTTP hook, or a failure while writing the answer, also ends in `unknown` (the foreign message goes to the log only). Only `PaynowApiException` with `never_sent`, an explicit rejection, or an error before `claim()` counts as failed
- `claim()` registers the refund under `OrderLock::PAYMENT` before the request (two admins clicking at once send only one); HTTP stays outside the lock
- `R017` / `R037` (docs: the money will / may be refunded, no status given) are **undecided whatever the status or HTTP code says** (`PaynowErrorMessage::is_undecided()`): keep the WC refund, block another refund. In「退款查詢」only an explicit `success` confirms it; anything else stays blocked and tells the merchant to check the PayNow back office and delete the refund record if nothing was refunded
- Orders with an old「PayNow 退款失敗」note (older versions recorded successful refunds as failed and deleted them): the first new refund checks `GET /refunds` for this order. A possibly successful refund the order does not have, a failed query or an incomplete list → not sent, the message lists time + amount. Order action `pc_paynow_refund_release`「已確認 PayNow 退款，允許再次退款」releases only the refund numbers **that user** was shown (new numbers block again); after a failed query / incomplete list it allows the next send only (consumed in `claim()`, void once a query finds a new refund). A complete list without unrecorded refunds (never a release) → `_pc_paynow_legacy_refund_checked`, not queried again; released orders are queried before every refund. Orders without the note make no extra request
- **Reading the list** (`fetch_order_refunds()` / `read_list()`): the sandbox always answers `total_page` / `total_count` 0, so only a page with fewer items than the limit (or an empty page) means the list was read to the end; the two totals are used only to detect contradictions. Page limit (20) or 20 s reached, a failed page, an unreadable page, repeated pages → **incomplete**: no new refund is sent, no「再刪除」hint, a rejected match never removes the WC refund. Pages that overlap (a refund was added while paging) → read once more from page 1
- **Rejected** is really HTTP 200 + envelope `status` 400 / `type` rejected with the refund number in `result.uuid` (`PaynowApiException::$result`). `fail()` records the number in `_pc_paynow_failed_refund` and in the note; no usable number → `unnumbered:{time}`. In the list, a rejected match counts as this refund only when the list is complete, it is the only match, it was created after the request, and it is more than 5 minutes later than the last rejection without a number (failure notes of older versions included); otherwise → merchant checks the back office. Envelope says rejected but `result` says success / processing or another intent → undecided
- `list_refunds()` is strict: `result` not a list, an item without refund number or `paymentIntentId`, or an empty list with `total_count` > 0 → exception = failed query, never「no refunds」(PayNow does not document the list format)
- A failed WC refund is deleted **inside** the order lock: while a refund is being deleted, WooCommerce returns an empty refund list to other processes
- A list match (success included) counts as this refund only if it was created **after `_sent_at`**. Up to 10 seconds earlier (`CLOCK_TOLERANCE`, clock difference) is accepted only when PayNow returns the same `reason` as sent (`_sent_reason`); a `createdAt` without a time zone is never used. Otherwise the record stays, still blocked, and the merchant checks the back office
- **Interrupted before sending** (e.g. while reading the list): `mark_requested()` (`woocommerce_create_refund`) stores `_requested_at` before WooCommerce saves the refund, and `claim()` always stores `sending` before connecting, so `_requested_at` without a state = not sent. 「退款查詢」 says so; after 180 s the record becomes `abandoned` (the old process can no longer send it, it does not count as refunded) and the merchant is told to delete it and refund again. `refunded_payment` without either meta (older versions) → cannot tell, check the back office, unless the stored detail (`_pc_paynow_refund_detail`) is a confirmed success that fits exactly one such refund (amount, payment intent, created within 180 s) → recorded as `success` on that refund
- **Interrupted while waiting**: the refund request (only that one) waits up to 60 s (`REQUEST_TIMEOUT`); the PHP time limit is raised to 120 s when lower and `ignore_user_abort` is on. A time limit / fatal error during the wait → `finish_interrupted()` at shutdown records `unknown` (full refund → on-hold); a killed process leaves `sending`. Both block another refund and are cleared by「退款查詢」(for `sending`, after 180 s). Never recorded as not refunded
- **「退款送出中」note**: `claim()` writes it right after `sending`, before connecting (a killed process leaves no other trace on a full refund, whose order already shows「已退款」). Its comment ID is in refund meta `_pc_paynow_refund_sending_note`; it is deleted only after the result note exists (success / failed / undecided /「退款查詢」), and stays while a query still finds nothing. Writing or deleting it never affects the refund
- POST requests never follow redirects (`redirection => 0`); any 3xx is **undecided** whatever its body says. GET queries keep the WordPress default
- 「退款查詢」 queries **every** refund by uuid; refunds without uuid are matched in `GET /refunds` by intent + amount + time (ambiguous → not guessed; not found → nothing changed, merchant checks the back office and may delete the refund record). Confirmed failure removes the WC refund and restores the order status; confirmed success of a held order → refunded. Refunds PayNow has but the order does not are listed with「不要再送一次退款」

Refund support (determined by `PaymentType` in `_pc_paynow_payment_detail`, not frontend):

| Payment Method | API Refund |
|---|---|
| Credit Card (PaymentType=Credit/CreditCardInstallment) | Yes — REST `POST /payment-intents/:id/refunds`; wpdb TRANSACTION + ROLLBACK + `fail_gateway_refund()` on failure; writes `_pc_paynow_refund_detail` |
| ATM | Yes — REST `POST /payment-intents/:id/refunds` (requires bankCode/bankBranchCode/bankAccount); missing bank fields rejected before API call |
| ConvenienceStore / LINE Pay / Apple Pay | No — `WP_Error('refund_unsupported')`, manual via PayNow admin |

Admin order actions:

| Action | API |
|---|---|
| 補查付款意圖 (`pc_paynow_query_trade`) | `GET /payment-intents/:id` — if status=success + not processing → `StatusManager`補單 (amount guard + idempotency); `pending_review` → stores the ATM / CVS code. The paid method is `payment.paymentMethod` and the number `payment.transactionNo` (the top level has neither); an unknown method is recorded as is, never as CreditCard, and cannot be refunded from the site (order note). Settled orders are not rewritten |
| 退款查詢 (`pc_paynow_refund_query`) | `GET /refunds/:uuid` for every refund (list `GET /refunds` for those without uuid) — see「Refund result」 |
| 已確認 PayNow 退款，允許再次退款 (`pc_paynow_refund_release`) | none — shown only to a user whose refund was just blocked by an old failure note; see「Refund result」 |

Encryption/auth: **HMAC-SHA256** only; `WebhookVerifier` is standalone (does not reuse `PayuniCrypto` — PayNow 體系 1 has no symmetric encryption); API auth is **Bearer PrivateKey** (not AES envelope). Environment: sandbox `https://sandboxapi.paynow.com.tw` / prod `https://api.paynow.com.tw`.

[GAP: sandbox PublicKey/PrivateKey not yet applied for (contact PayNow with subject「申請 PayNow 串接私鑰 (PrivateKey)」); sandbox end-to-end pending]

---

## Tcat Pay Payment Flow (tcat_pay)

1. Checkout sub-method (`pc_tcat_pay_method`: `credit` / `cvs_ibon` / `atm`; classic `payment_fields()` + Blocks `TcatPayBlocksIntegration` `onPaymentSetup`) validated against enabled list (whitelist) and per-method amount limit (`TcatPayAmountLimits`: defaults credit 100000 / ibon 20000 / ATM 49999, per-site override) in `validate_fields()` and again in `before_process_payment()`. Sub-method fixes the CVS acquirer combination (ibon = payment_type 0 + acquirer 2; ATM = 1 + 3) so platform-rejected combos cannot be built
2. `before_process_payment()`: new `cust_order_no` per attempt (`PCT{order_id}-{5 chars}`, ≤25; platform keeps it unique forever → retry must use a new number; history kept in `_pc_tcat_pay_trade_no_history` for APN lookup) + charge-amount snapshot → `CocsOrderAppend` → redirect to returned card URL; or `CvsOrderAppend` → store `_pc_tcat_pay_payment_info` → order-received shows code/account, order stays pending
3. **Payment result = platform query only (R1)**: APN has a checksum but no secret, so it is a *trigger*. `settle_paid()` runs only when `CocsOrderQuery` / `CvsOrderQuery` reports paid `process_code` (explicit lists: CVS 4/7/8, COCS 15/20/21/22 — never `>=`) **and** platform amount (CVS `pay_amount`, COCS `order_amount`) equals the snapshot (and notified amount if present); platform amount mismatch → on hold (5d); only the notified amount differs → note only
4. Three confirmation paths: (a) APN (`handle_webhook` frame): checksum → order by `order_no` (current + history) → only paid-trigger statuses (CVS B/E; COCS B/O/E) query the platform (10s per-order throttle); non-paid statuses only leave an order note → ack plain-text `OK`; paid-trigger status but the platform query does **not** (yet) report paid, query failure, or throttled → `TcatPayRetryLaterException` → 503 `RETRY` so the platform resends in 15 min (the platform resends the same status only ~3 times; answering `OK` before confirmation would drop the real notice; idempotency key stays unwritten, so a forged APN only costs one RETRY); platform confirmed paid (settled or amount-mismatch note) → `OK`; checksum failure → `OK` (zenbu answers 401 here — deliberate difference, not changed); (b) COCS browser return (`chk` hash_base + `cust_order_no` owned by order → query); (c) admin action `pc_tcat_pay_query_trade`
5. Idempotency: framework key disabled (`''`); `_pc_tcat_pay_processed_status` (`"{trade_no}:{status}"`) written only when actually processed, so a forged APN cannot pre-poison it. Overdue CVS is never auto-cancelled
5a. **Auto reconcile** (`Managers/TcatPayReconcileJob`, AS hook `pc_tcat_pay_reconcile`, group `power_checkout`, args `{order_id}` only — round / consecutive-failure counters in order meta `_pc_tcat_pay_reconcile_round` / `_pc_tcat_pay_reconcile_failures`): scheduled after every successful `CocsOrderAppend` / `CvsOrderAppend` (re-payment resets it; one pending action per order). Each run queries the **current** `cust_order_no` (`CocsOrderQuery` / `CvsOrderQuery`) and settles only via `StatusManager::settle_paid()` (explicit paid process_code lists + amount snapshot; mismatch → on hold (5d), stop); processed key `"{trade_no}:RECONCILE"`. Back-off: credit `CREDIT_DELAYS` 300/300/600/1200/1800 s (checks at 5/10/20/40/70 min) then note + stop; CVS / ATM every `CVS_INTERVAL` 4 h until `_pc_tcat_pay_payment_info.expire_date` (end of that day, site timezone) + `CVS_GRACE` 1 day, cap `CVS_MAX_ROUNDS` 60 → note + stop, **never auto-cancels**. Query failure → +`RETRY_DELAY` 900 s without consuming a round; `MAX_FAILURES` 5 consecutive → note give up. No-op (no API call) unless order is still tcat_pay, unpaid, pending/failed/on-hold and has a trade no. Delay filter `power_checkout_tcat_pay_reconcile_delay` (floor 60). Hook registered unconditionally in `Payment\ProviderRegister`
5a-1. **Old code after switching to card**: each issued code is recorded in `_pc_tcat_pay_code_history` (`TcatPayMetaKeys::add_code()`); which platform query to use (`CvsOrderQuery` / `CocsOrderQuery`) is decided per trade number by `is_code_trade()`, never by the order's current sub-method. APN, reconcile and the admin query action all cover earlier codes; reconcile keeps querying them every `CVS_INTERVAL` until deadline + grace after the card rounds are used up, and one failing trade number does not count as a failure while another one answers. A payment that arrives after the order was refunded / cancelled does not change the status: `StatusManager::note_payment_after_closed()` leaves one note per trade number (amount, method, 「請確認是否需要退款給顧客」); later notices of the trade that settled the order do not. Settling an old code sets the sub-method back to `atm` / `cvs_ibon` (refund routing). Orders from older versions: number in `_pc_tcat_pay_payment_info`, else the APN `payment_code` (2 = CVS)
5b. **Nothing is marked done before the order is really paid**: `settle_paid()` throws when `payment_complete()` returned `false` and the re-read order is still unpaid (WooCommerce swallows exceptions of other plugins' hooks) → no processed key, APN answers `RETRY`. `TcatPayReconcileJob::run()` counts one failure and schedules the next run **before** querying, so a killed process or a failed settle is picked up again
5c. **Changing to another gateway** (`TcatPayGateway::get_pending_message()` on filter `power_checkout_pending_payment_message`, blocked by `Payment/Shared/Services/PendingPaymentGuard`): the current credit attempt whose card page was opened is queried every time. `process_code` 14 (payer confirmed) or a query failure → blocked for at most 30 minutes (`PendingPaymentWindow`; for 14 counted from the later of `_pc_tcat_pay_payment_url_at` (customer sent to the card page) and the platform's `process_code_update_time` (Taiwan time); on a query failure, for orders without that meta, or when the platform time is missing / malformed / in the future / earlier than the card page was opened, from the first attempt to change) or until the merchant uses the order action `pc_pending_payment_release`; paid → settled; other codes and unpaid ibon / ATM codes → allowed. With acquirer 統一金流 or「跳過刷卡確認頁」the platform sets 14 as soon as the card page opens, so such customers wait too. Paying again with 黑貓PAY itself is not blocked, except in 5c-1. APN lookup ignores the order's current payment method; a late payment settles an unpaid order and puts the method back, or adds one「疑似重複付款」note when the order was paid another way
5c-1. **Returned after a successful card payment, but the platform does not report it yet** (`Managers/ReturnedPaymentManager`): only a browser return with a correct `chk` **and** `ret=OK` for a number of this order counts. Written **before** the platform is queried (`_pc_tcat_pay_returned` + `PendingPaymentWindow`, 30 minutes from the first such return, reloading never restarts it), so a timeout or a killed process still leaves it. Until then: 「付款確認中」, no「前往付款」 / ATM / ibon code, 黑貓PAY **and** every other gateway blocked, and the reconcile job restarts at 5 minutes (also when the order was changed to ATM / ibon meanwhile; it queries unresolved card numbers too). Paid → settled once; `process_code` 5 / 6 / 16 / 17 / 27 → over at once (stored as `0`, so opening the old return URL cannot block again); any other code, a query failure or an unknown code keeps waiting; the merchant's release ends it. A number that was already settled is never recorded as waiting again (`HandledPayments`), so an order the merchant set back to pending can be paid. Order already paid with another gateway: the admin query leaves the same「疑似重複付款」note as the APN, once per number. A return without paying, `ret` other than `OK`, a wrong `chk` or another order's number → as before, the customer can pay again at once. When the order was changed to another gateway in another tab, `handle_return_after_switch()` (`wp` p5) handles the return
5d. **Paid but wrong amount** → `PendingPaymentWindow::hold()`: payment detail / method / number recorded, order `on-hold` with one note (no time limit, nothing can be paid until the merchant acts); the same payment arriving again changes nothing, unless the merchant made the order total equal → settled. If the merchant sets the order back to pending, the customer may pay again. While on hold, another successful payment only adds「疑似重複付款」. Only the platform amount counts: when just the APN amount differs (the APN can be forged) a note is left and the status is unchanged
6. Refund (credit only; CVS/ATM → `UNSUPPORTED`, no API): by platform `process_code` — `>=20` (captured) → `CocsOrderRefund` (partial OK); `15` (authorized, uncaptured) → `CocsOrderCancel` (**full amount only**); other → `UNSUPPORTED`. Failure → `fail_gateway_refund()`. `capture()` = `CocsCashRequest`, `void_auth()` = `CocsOrderCancel` (methods exist for capability declaration; only the query admin action is wired to the order screen). No continuous/recurring collection
7. Environments: sandbox `https://test.4128888card.com.tw/app` / prod `https://cocs.4128888card.com.tw`; test mode `mode=test`

[GAP: no 黑貓PAY test credentials. Live-verified only the failure path (placeholder credentials → token error note, checkout error shown, no leak to customer); credit/CVS/ATM create, APN, refund, capture, void unverified live — covered by mock tests]

---

## LINE Pay Direct Payment Flow (linepay)

1. `process_payment` → `POST /v4/payments/request` (amount from the order on the backend; `orderId` = `PCL{order_id}-{attempt}-{6 hex}`; `confirmUrl` / `cancelUrl` = REST `power-checkout/linepay/{confirm|cancel}?order_id=&key=`; param names deliberately avoid `orderId` / `transactionId` because LINE Pay appends those) → store `_pc_linepay_transaction_id` (19-digit **string**), amount snapshot, request time → schedule AS `pc_linepay_reconcile` → redirect `info.paymentUrl.web`
2. Customer authenticates → browser GET confirmUrl → `handle_webhook()` frame: `verify_callback` (order exists + `order_key` `hash_equals` + `transactionId` and `orderId` both `hash_equals` to meta; cancel path: those two optional but must match when present) → `StatusManager::confirm()` → 302 to order-received (always 302, also on failure)
3. Settle rules: confirm `0000` → `settle()` guards `orderId` + paid amount equal to snapshot (paid amount = Σ`payInfo[].amount`; falls back to Σ`packages[].amount` when payInfo carries no amount; neither → **fail closed**: note「無法確認金額」, not settled), then `payment_complete(transactionId)`; `1172` / `1198` (already confirmed) → query payment details and settle only when `transactionType=PAYMENT` **and** `payStatus=CAPTURE`; `1180` → expired note; others → failure note; already paid / refunded / cancelled orders are never re-settled and trigger no API call. Framework idempotency key disabled (GET has no body; a refresh after a timeout must still be able to confirm)
4. **No webhook**: if the customer authenticates then closes the browser, confirm is never called → `LinepayReconcileJob` (AS hook `pc_linepay_reconcile`, group `power_checkout`, delay default 300s, filter `power_checkout_linepay_reconcile_delay`, floor 60s). It **checks request status first** (never use confirm as a probe: confirming an unauthenticated request returns `1169` and voids the whole request): `0110` authenticated → confirm; `0123` completed → details → settle; `0000` not yet authenticated → re-schedule (`pending_round`+1, up to `MAX_PENDING_ROUNDS` 10 or the 1200s request expiry); `0121`/`0122` → note only, no status change, no reschedule; query failure → one retry at +600s, then give up with a note. No-op unless order is LINE Pay, still pending/failed/on-hold, and has a transactionId
5. Refund: `/v4/payments/{id}/refund` with explicit `refundAmount` (partial OK); no capture/void (auto-capture). Admin action `pc_linepay_query_trade` runs the same reconcile logic manually (non-settling states leave a note)
6. Environments: sandbox `https://sandbox-api-pay.line.me` / prod `https://api-pay.line.me`; HMAC-SHA256 request signing with Channel Secret

[GAP: real-person payment segment (customer login, authentication, confirm → processing → refund) not recorded live — requires a real LINE sandbox account (spec supports `LIVE_LINEPAY_MANUAL=1` pause); live-verified only: request success → redirect to the sandbox pay page. Mock tests cover confirm/reconcile/refund]

---

## PAYUNi Subscription Flow (payuni_subscription)

1. Gateway registered always; `is_available()` false unless WCS active, enabled, merchant set, TWD and the cart / order-pay order contains a subscription. All hooks register unconditionally and no-op without WCS
2. `before_process_payment()`: `_pc_payuni_sub_bind_pending=yes`, CreditToken snapshot (`_pc_payuni_credit_token`, woomp-compatible rule: valid email as-is else `wc_{customer_id}` else `wc_md5(email)`), 0-total → `_pc_payuni_sub_bind_amount`; order-received auto-submits `PayuniRequestParams::instance_for_token_binding()` (Credit only, `CreditToken`, `UseTokenType=3`, new MerTradeNo per attempt) — Notify/ReturnURL reuse `PayuniCallback` + `StatusManager`
3. `StatusManager` fires `power_checkout_payuni_payment_settled` after `payment_complete`; `TokenManager` (only for bind-pending orders of this gateway) saves `WC_Payment_Token_CC` (dedupe by CreditHash), writes `_pc_payuni_sub_token_id` to order + related subscriptions, voids the 0-amount bind auth (`/api/trade/cancel`). Expected amount for 0-total bind orders = bind amount (filter `power_checkout_payuni_expected_amount`). Order note masks CreditHash
4. Renewal: WCS hook → `RenewalManager::charge()` — guards (needs payment, lock: `_pc_payuni_sub_charge_unknown` or started < 15 min), resolve token (subscription/order own token → woomp legacy if enabled), write trade no history + lock **before** the API, `/api/credit`. SUCCESS (MerTradeNo must match) → `StatusManager` (amount guard); FAILED → order `failed` (WCS handles retry / on-hold); UNKNOWN (timeout / bad signature / non-JSON) → stays pending + reconcile job (query trade; paid → settle, unpaid after 3 rounds → failed, query failures → on-hold note)
5. woomp legacy (read-only): token from subscription/order `_payuni_token_id` → customer default/latest token in `payuni-credit-subscription(-v3)` / `payuni-credit-v3`; ownership + gateway checked; CreditToken from `/api/credit_bind/query` (cached in subscription `_pc_payuni_sub_legacy_credit_token`), fallback woomp email rule. Never writes woomp tokens / meta / options
6. WCS meta copying (`wc_subscriptions_object_data`): per-attempt keys (`PayuniSubscriptionMetaKeys::NOT_COPYABLE`: trade no + history, payment detail/info, capture status, bind/charge flags, credit token) never copied for this gateway; migration/legacy cache stay on the subscription
7. Refund: same as UPP credit card (uncaptured full → void auth; uncaptured partial / capturing → rejected; captured → Close CloseType=2) with `fail_gateway_refund()`

## ECPay Logistics Flow (ecpay_logistics)

### Three-phase store selection (convenience store)

1. Frontend calls `POST /logistics/{order_id}/store-selection` with `sub_type` + `payment_scenario` → `get_store_selection()` builds `RedirectToLogisticsSelection` (AES-encrypted), returns `redirect_target` HTML → browser renders RWD store picker
2. Customer selects store → ECPay POSTs `ResultData` to `/wp-json/power-checkout/ecpay/logistics/selection-callback` (ClientReplyURL) → `parse_store_selection()` decodes `ResultData`, writes `_pc_logistics_temp_id` + store meta to order
3. Admin calls `POST /logistics/{order_id}/create-shipment` → `create_shipment()` calls `CreateByTempTrade` using `TempLogisticsID` → writes `_pc_logistics_ref` (LogisticsID), returns `logistics_id`

### Home delivery (HOME)

Same store-selection step is skipped; `create_shipment()` directly calls `CreateByTempTrade` with address data.

### Status callback (ServerReplyURL — AES-JSON 3-layer)

ECPay POSTs JSON to `/wp-json/power-checkout/ecpay/logistics/status-callback`:
- Response **must** be HTTP 200 + AES-JSON `{ MerchantID, RqHeader{ Timestamp, Revision:"1.0.0" }, TransCode, Data }` where `Data = AES({"RtnCode":1|0,"RtnMsg":...})` — returning plain `1|OK` causes ECPay to retry every 60 min
- Safety: verify MerchantID → lookup order by `_pc_logistics_ref` → idempotency check via `_pc_logistics_processed_status`
- COD: `LogisticsStatus` pickup-complete sets `_pc_logistics_collection_paid = yes`
- Any `\Throwable` is caught; still returns AES-JSON with `RtnCode=0`

### Account types

| Account Type | MerchantID | Supported sub-types |
|---|---|---|
| B2C | 2000132 | FAMI, UNIMART, HILIFE, HOME |
| C2C | 2000933 | FAMI, UNIMART, HILIFE |

C2C only: `cancel_shipment()` (C2C cancel), `_pc_logistics_cvs_payment_no` / `_pc_logistics_cvs_validation_no`.

### Returns / reverse logistics (P2-B — `create_return`)

`ILogisticsProvider::create_return()` builds a reverse-logistics order from an already-shipped order. Preconditions: provider enabled → order exists → has `_pc_logistics_ref` (forward shipment created) → `server_reply_url` is public. Dispatches by the original `_pc_logistics_sub_type`:

| Original sub-type | Return endpoint | Key Data fields |
|---|---|---|
| FAMI | `/Express/v2/ReturnCVS` | `ServiceType="4"`, `SenderName`, `[SenderPhone]` |
| UNIMART | `/Express/v2/ReturnUniMartCVS` | `ServiceType="4"`, `SenderName`, `[SenderPhone]` |
| HILIFE | `/Express/v2/ReturnHilifeCVS` | `ServiceType="4"`, `SenderName`, `[SenderPhone]` |
| HOME | `/Express/v2/ReturnHome` | `Temperature`, `Distance`, `Specification` |

All carry `LogisticsID` (original), `GoodsAmount`, `ServerReplyURL` (→ status-callback, plus signed `pc_ret` / `pc_rt` query args identifying order + return record; omitted when the URL would exceed ECPay's 200 characters). REST: `POST /logistics/{id}/return`.

**Success = `RtnCode` 1, never "has a number"** (docs 10151 / 10146 / 10156 / 10161 + stage; issue #181). CVS answers `RtnMerchantTradeNo` (reverse-logistics trade no.) + `RtnOrderNo` (the code the customer keys in at the kiosk); HOME answers **only** `RtnCode` / `RtnMsg`, its number arrives later with the status notification. `return_logistics_id` / `_pc_logistics_return_ref` = first non-empty of `ReturnLogisticsID` (old format) → `RtnMerchantTradeNo` → `RtnOrderNo` → `LogisticsID`; REST adds `return_trade_no`, `return_order_no`, and `idempotent` + `notice` when an existing return is returned.

**No duplicates** (`Ecpay/Managers/ReturnOrderManager`, records in `_pc_logistics_return_records`): a `sending` record is written before the API call inside a per-order `GET_LOCK` (the lock is not held during the HTTP call).

| Outcome | State | Pressing again |
|---|---|---|
| `RtnCode` 1 | `success` | returns the stored numbers, no API call |
| `TransCode` / `RtnCode` ≠ 1, or never sent (cURL 6 / 7, blocked by WP) | record removed | sends again |
| Timeout, non-JSON, undecryptable, no `RtnCode` (`EcpayLogisticsException::$uncertain`) | `unknown` (424, note asks to check the ECPay back office) | 409, not sent |
| Still `sending` | `sending`, treated as `unknown` after 180 s | 409 |

A second return (previous one expired) or a retry after `unknown` needs the order action `pc_ecpay_return_release` first: it only lifts the block (never calls ECPay), and earlier numbers stay in the records. Return notifications carry `RtnMerchantTradeNo`: matched by the signed query args, then by `_pc_logistics_return_trade_no`; they update the matching record (an `unknown` one becomes `success`) and never touch the forward `_pc_logistics_status`. Notifications that match no record keep the old path (`get_order_by_ref()`). `ReturnOrderAdmin` shows all returns on the order screen, including old orders that only have `_pc_logistics_return_ref`, also when the provider is disabled.

---

## PAYUNi Logistics Flow (payuni_logistics)

Implements `ILogisticsProvider` (legacy-exempt from the capability 501 check). Same MerID / HashKey / HashIV as PAYUNi payment; AES-256-GCM (`Logistics\Payuni\Shared\Helpers\PayuniCrypto`, same-source copy of the payment one).

- **7-ELEVEN (sub_type `SEVEN`, `cvs_lgs_type` B2C/C2C)**: `get_store_selection()` → ship_map auto-submit form (`MapReturnURL` = setting or default `power-checkout/payuni/logistics/map-callback` + `pc_oid`/`pc_key`); map-callback merges **query + body** params (binding lives in the query string) and requires `order_key` `hash_equals`; `create_shipment()` → `/api/logistics/trade` 1.3; print → `print_label` form; return → C2B 退貨便 `/api/logistics/refund`
- **黑貓宅配 (sub_type `HOME`)**: no store picker; `create_shipment()` → `HomeTradeParams` → `/api/home_delivery/trade` 1.2 (TradeAmt 30~20000, address = shipping else billing with state code → county name, ProdDesc ≤20 width, `DeliveryTimeTag` from `home_delivery_time_tag`); print → `get_obt_number_pdf` form (ShipDate = next non-Sunday, DeliveryDate after it, `home_spec`; PAYUNi answers with a second auto-submit form to `cat_file_download` that returns the PDF); return → `/api/home_delivery/refund` (pickup D+1, **D+2 after 16:25** — HOME01128 means the shipment is not yet returnable)
- All PAYUNi dates use **Taiwan time** (`taipei_now()`), never the site timezone (UTC sites otherwise hit HOME01141 / 「不得為當日」)
- `create_shipment()` is idempotent (existing `_pc_logistics_ref` → returned as-is)
- Checkout (classic + Blocks) through the shared `CheckoutLogisticsIntegration`: rates `payuni_logistics[:instance]:SEVEN|HOME` (label = method title +（7-ELEVEN 超商取貨 / 黑貓宅配）); cart-level ship_map with `pc_st` token in `MapReturnURL`; map-callback with `pc_st` writes the session and **302s back to checkout** (order-bound path 302s to the admin order edit page). `MapReturnURL` no longer has to be public (it is the shopper's browser POST); default notify / map URLs use `rest_url()` (site scheme — forcing https broke http sites with `ERR_SSL_PROTOCOL_ERROR`). Live-verified on the sandbox with the real 7-ELEVEN e-map (store 273927) in both Blocks and classic checkout
- `query_shipment()` writes a changed `ShipStatus` back to `_pc_logistics_status` (+ order note, COD `11` → `collection_paid`), so `ShipmentStatusPoller` keeps the order current without a push URL; status `81`（門市關轉）maps to `in_transit` (not terminal)
- `query_shipment()` returns raw `status` (`-` → empty), `status_desc` and `unified_state` (`PayuniShipStatus::to_unified_state()`; 32/11 differ for CVS vs HOME). Sandbox may answer 「查無…訂單資料」 for a few seconds right after creation
- Status Notify `power-checkout/payuni/logistics/status-notify`: HashInfo → decrypt → `ApiType=ShipStatus` → MerID → order by ShipTradeNo/RefundODNO → idempotency → COD pickup `11` → `collection_paid`; always plain-text `OK` 200. `notify_url` / `map_return_url` default to the site's REST endpoints when empty (settings page shows the notify URL to paste into the PAYUNi back office)
- Sandbox store id: the doc example `916712` was renumbered to `273927` (DEF05019 tells you the new id)



---

## PayNow Logistics Flow (paynow_logistics)

### Store selection (convenience store — SEVEN/FAMI/HILIFE)

1. Frontend calls `POST /logistics/{order_id}/store-selection` with `sub_type` + `payment_scenario` → `get_store_selection()` encrypts `apicode` (TripleDES ECB + space→plus), builds form-POST to `{api_url}/Member/Order/Choselogistics`, returns `redirect_target` HTML
2. Customer selects store → PayNow POSTs store data to `/wp-json/power-checkout/paynow/logistics/selection-callback` (returnUrl, carries `orderid` + `cid`=order_key) → `parse_store_selection()` requires both and `hash_equals(order_key, cid)`, then writes `_pc_paynow_logistics_store_*` + `_pc_paynow_logistics_order_no` meta
3. Admin calls `POST /logistics/{order_id}/create-shipment` → validates amount limit (CVS ≤20000 / home ≤100000) → if existing valid shipment (status≠1) → ReNewOrder; otherwise Add_Order (`JsonOrder=base64(TripleDES(JSON))`) → writes `_pc_paynow_logistics_ref` (LogisticNumber) + paymentno + validationno

### Home delivery (TCAT)

Store-selection step skipped; `create_shipment()` calls Add_Order directly with delivery address.

### Encryption (R2 — DES-EDE3 ECB, not CBC)

Two distinct modes; **not interchangeable**:
- `encrypt_order_json()` — `DES-EDE3` without `-CBC` suffix (OpenSSL defaults to ECB when no IV given), `OPENSSL_NO_PADDING` + manual `\0` zero-pad to 8-byte boundary + base64
- `encrypt_apicode()` — `DES-EDE3-ECB`, `OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING` + manual `\0` pad + base64 + `str_replace(' ', '+', ...)`
- Fixed key=`123456789070828783123456` / iv=`12345678`; [GAP: prod換鑰待 PayNow 官方確認]

### Status callback (貨態推送 — always HTTP 200)

PayNow POSTs to `/wp-json/power-checkout/paynow/logistics/status-callback` (Form POST, `permission_callback: __return_true`):
- **Push is a trigger only — its content is never trusted** (PayNow logistics push has no signature; anyone can forge it). Only `orderno` is read
- Lookup order by `_pc_paynow_logistics_order_no` (OrderNo = `$order->get_order_number()`); no `_pc_paynow_logistics_ref` (shipment not created) → ignore
- Throttle: transient `pc_paynow_logistics_sync_{order_id}`, one query per order per 10s (forged pushes can't flood PayNow API)
- Source of truth: `query_shipment()` (GET /api/Orderapi/Get_Order_Info, authenticated with merchant apicode) writes status / delivery_status / logistic_code; COD + **queried** pickup-complete (8000 / 取貨完成) → `_pc_paynow_logistics_collection_paid=yes`
- Idempotency (order note dedup only): `"{OrderNo}:{queried LogisticCode}"` in `_pc_paynow_logistics_processed_status` — keyed on the queried code, never the pushed one (a forged push must not be able to pre-mark a code)
- All paths (including `\Throwable`) always return HTTP 200

### Operations

| Operation | API | Notes |
|---|---|---|
| 建單 (`create_shipment`) | POST Add_Order | idempotent ReNewOrder if valid shipment exists |
| 查詢 (`query_shipment`) | GET Get_Order_Info | supplemental reconciliation |
| 列印 (`print_document`) | SEVEN: GET /api/Order711; TCAT: POST PrintBlackCatLabel | RenewOrderNo preferred |
| 取消 (`cancel_shipment`) | DELETE CancelOrder | not C2C-only (unlike ECPay) |
| 逆物流 (`create_return`) | throw `\Exception('尚未實作')` | [GAP: no woomp evidence] |

[GAP: sandbox user_account/apicode not yet applied; prod key/IV to confirm with PayNow; official logistics API document pending verification]

---

## Direct Logistics Providers (tcat_logistics / hct_logistics / sf_express / kerrytj_logistics)

Shared traits of the 4 new providers: HOME delivery only (`has_cvs_map=false`; `get_store_selection` / `parse_store_selection` → `UNSUPPORTED`, REST layer returns 501 from the capability check); each has its own meta prefix `_pc_{provider_id}_*` (never `_pc_logistics_*`); each registers a `WC_*Shipping` classic shipping method (`METHOD_ID` = provider id) and writes checkout meta only when its method is the chosen one; every failure `throw`s a provider exception carrying a normalized `ErrorCode` + raw provider code (create/cancel/return failures also leave an order note); `query_shipment()` returns raw status + `unified_state` (`ShippingState`); no background polling (ASM-7); `test_connection()` is read-only. Capability matrix:

| Provider | create | query | print | cancel | return | status push |
|---|---|---|---|---|---|---|
| `tcat_logistics` | PrintOBT | OBTStatus | PDF (DownloadOBT) | no | ReserveAdd | none (callback = 200 no-op) |
| `hct_logistics` | TransData_Json | searchGoods | stored label image → HTML | yes | R_TransData_Json | none |
| `sf_express` | IUOP_CREATE_ORDER | IUOP_QUERY_TRACK | PDF (server-side fetch) | yes (pre-pickup) | no | signed `track-push` |
| `kerrytj_logistics` | ShipmentDelivery | BLNListTracing / ColdBLNListTracing | label PDF | no | PickupV2 | none |

### tcat_logistics (統一速達 黑貓宅急便標準印單 API)
- `create_shipment`: system allocates the waybill; existing `_pc_tcat_logistics_ref` → idempotent return (no re-allocation); stores FileNo (valid 24h → `print_document` DownloadOBT, `application/pdf` via REST `%PDF` detection)
- `query_shipment`: same waybill may be queried only once per 2h (`E087`) → 2h transient cache (`pc_tcat_logistics_status_*`, response `cached=true`); `E077` (not collected yet) → pending; raw `StatusId` → `ShippingState`
- `create_return` = ReserveAdd: recipient = store (sender settings), sender = customer; TakeDate D+1..D+7, 16:30 cutoff. Fields validated by `TcatFieldRules`; no 7-11 B2S / map (needs 黑貓PAY token)
- `test_connection` uses ParsingAddress (read-only) which **does not validate customer id / token**; response carries `credentials_verified:false` and the settings page tells the admin so
- Environments: test `https://egs.suda.com.tw:8443/api/Egs` / prod `https://api.suda.com.tw/api/Egs`
- [GAP: no test customer token → create / print / return live-unverified (mock tests only)]

### hct_logistics (新竹物流 EDI WebServices V15, SOAP)
- `HctSoapClient` hand-builds SOAP 1.1 (`.asmx`; JSON string in `<json>`, params company / password / json; SOAPAction without trailing slash); do not use `\SoapClient`
- `create_shipment`: if waybill range configured → `WaybillNumberAllocator` (key `hct_logistics`, `Mod7CheckDigitFormat`) allocates `edelno` atomically, else HCT assigns; ref/arrival station/label image (hex → base64) stored; existing ref → idempotent; numbers never reclaimed. Range options synced on settings save (`update_option_woocommerce_hct_logistics_settings`, registered even when disabled)
- `print_document` returns the **stored** label (re-calling TransData would be an "amend" write); `query_shipment` degrades to `pending` (no API call) when track parameters are not set, else searchGoods (DES-CBC via `HctTrackCrypto`), 10-min cache (HCT maintenance window 03:40–04:30 daily)
- Environments: test `https://hctrt.hct.com.tw/edi_webservice2_test/service1.asmx` / prod `.../edi_webservice2/service1.asmx`; `test_connection` = QueryEDELNO_Json on a non-existent order number
- [GAP: no HCT test account / test range. The credentials in HCT's official document are actually **production** ones (test endpoint rejects them with "請勿使用正式公司名稱或密碼"). Live-verified only read-only QueryEDELNO on prod; create / cancel / return / track unverified]

### sf_express (順豐 IUOP)
- Auth: token via `SfAccessTokenStore` (cached); dispatch payload AES-256-CBC with self-implemented PKCS7 **block=32** (key from `encoding_aes_key`, IV = key[0:16], ciphertext tail must equal appKey else treated as tampering) + sha256 signature; push `sign` is a separate scheme (`SfCrypto`); environments SIT `https://api-ifsp-sit.sf.global` / prod `https://api-ifsp.sf.global`
- `create_shipment`: `ref` = `sfWaybillNo` (push lookup key); existing ref → idempotent; error `123052` (duplicate customer order no, possibly a timed-out earlier success) → `IUOP_QUERY_ORDER`, adopt only if the **recipient mobile matches** (fail-closed). `print_document` fetches the PDF server-side (label URL is unauthenticated and contains PII → never stored, never sent to the browser)
- `cancel_shipment`: IUOP_CANCEL_ORDER only before SF accepts; locally known accepted-or-later state → `CONFLICT` without an API call; success clears ref (SF renames the cancelled order `{no}_CANCEL_{ts}`, so re-create is possible); kept in `_pc_sf_express_cancelled_ref`
- **Track push** `POST power-checkout/sf-express/track-push` (registered unconditionally so in-flight parcels keep updating after the provider is switched off): no push key set → whole batch rejected (fail-closed); verify `sign` on the **raw body** before parsing anything; events applied in event-time order (older "in transit" must not overwrite newer "signed"); per-event dedupe by `trackUniqueId` (fallback `{sfWaybillNo}:{opCode}:{localTm}`, 50 kept); unknown order/opCode/missing waybill → per-event `0` (resending cannot change it); our transient `\Throwable` → per-event `1` (SF resends); HTTP always 200 with SF-format ack
- `test_connection`: token + encryption + signature + `IUOP_QUERY_TRACK` on a non-existent waybill (read-only), returns `customer_code_verified:false`, `push_key_configured`
- Settings page warns **TW→TW production eligibility / product code must be confirmed with SF Taiwan account manager** (R12) and shows the push URL to hand to SF
- Live status: fully verified on the public SIT sandbox (credentials are the official public test set, parsed at run time, never copied into the repo). [GAP: production TW→TW eligibility; push needs SF-side enablement + SF push IP allowlist; SIT test waybills cannot be cancelled once pushed]

### kerrytj_logistics (嘉里大榮 EDIEntrance)
- Auth: HTTP Basic (`username` / `password` / `customer_no`); test `https://api.kerrytj.com/EDIEntranceTest` / prod `.../EDIEntrance`; tracing `https://KerryTracingEDI.kerrytj.com/api/Tracing`
- Waybill (BLN) ranges: ambient 11-digit / cold 9-digit serial or 10-digit with check digit (`KerrytjBln`; validated on save with specific messages); allocator key `kerrytj_logistics_{mode}_{ambient|cold}` (test machine progress does not eat the prod range); ranges synced on settings save (registered even when disabled)
- `create_shipment`: temperature (checkout meta → setting default) selects the range; the allocated BLN is **stored on the order as pending BEFORE the API call** so a retry reuses it; a "duplicate waybill" reply for a reused pending BLN is treated as success (the earlier, probably timed-out call had succeeded); stores ref, 34-field snapshot (basis for label/update), station
- Kerry-specific: `update_shipment` (UpdateShipmentDelivery; same BLN/date/temperature rebuilt from current order address; refused with `CONFLICT` once status is no longer pending) and `print_detail` (GetDetailPdf) via admin REST `logistics/{id}/kerrytj/update|detail`; return = PickupV2 (ambient range, same pending-BLN reuse)
- No cancel API (spec and Help Page have none), **no COD** (wrong collection amount = over/under-charging the customer). `test_connection` = UpdateShipmentDelivery with an empty array (validates Basic Auth, writes nothing)
- [GAP: no test account / BLN ranges from Kerry → create / label / pickup / track live-unverified; live-verified only range validation, range remaining-count display, and AUTH-failure ping (424 `AUTH` / raw `401`)]

---

## Invoice Params Validation (shared by all invoice providers)

Three layers, same rules (blank or wrong company UBN never reaches a provider; issue #143):

1. **Form** (`js/src/utils/invoice-form.ts`, pure logic in `pnpm test:js`): used by `InvoiceApp/Steps` (classic checkout dialog, admin「開立發票」dialog) and by the Blocks form `pc_invoice.tsx`. Only the fields of the selected invoice type are checked; hidden fields never block. Keep in sync with `InvoiceParamsValidator::validate()`
2. **Checkout submit**: Blocks → the checkout request carries what is on screen (`extensions.pc_invoice`, set by `pc_invoice.tsx` through `wc/store/checkout`), `BlocksInvoiceIntegration::handle_checkout_request()` validates it (POST only — WC also fires the hook for PUT draft updates) and it replaces the session copy; invalid → `RouteException` 400 `power_checkout_invalid_invoice`; `clear` = not requested. WC fills missing extension keys with `null`, all-null = old cached JS → session behaviour kept (`handle_update_callback()`); classic → `ClassicCheckoutInvoiceValidation` (`woocommerce_after_checkout_validation`, error code `power_checkout_invalid_invoice`). Empty field / no `invoiceType` = customer did not set an invoice → not checked, provider default applies
3. **Dispatch** (`InvoiceParamsValidator::validate_for_dispatch()`, first step of every `issue()`): `invoiceType = company` with a blank UBN → `VALIDATION`, no API request; plus UBN checksum, carrier/donation mutex, amount conservation

Citizen certificate (`moica`): MOF format is 2 uppercase letters + 14 digits; **Amego only accepts `^TP[0-9]{14}$`** (https://invoice.amego.tw/info_detail?mid=74), so all three layers use the stricter rule when the provider is `amego`. Other providers follow the MOF format. `IssueInvoiceParamsDTO::__construct()` re-runs `validate()`: the parent (wp-utils) DTO constructor only logs validation errors and leaves `SalesAmount = 0`, which used to be sent

Amego cloud invoice (`CarrierType=amego`): `CarrierId1/2` = billing email, else `a` + Taiwan mobile (https://invoice.amego.tw/api_doc/ `CarrierType`), neither → `VALIDATION` + order note, no request (issue #183). The mobile goes into the carrier even with「只傳開立發票必要欄位」on, because the carrier id is mandatory; Amego sends no notification mail in that case (no `BuyerEmailAddress`)

`InvoiceParams::create()` treats `''` for `invoiceType` / `individual` as "not specified" (Blocks checkout stores every key, unused ones as `''`).

## Invoice Issue Failure (shared by all invoice providers; issue #150)

`Invoice/Shared/Services/InvoiceIssueFailureService` is the only place that calls a provider's `issue()` (REST manual issue → `issue()`; `ProviderRegister::run_auto_action()` → `try_issue()` per provider, then one `record()` only if **no** provider succeeded). Never-throw: a failure must not break payment or order status changes.

- **Record**: `_pc_invoice_issue_failed` = `1` (exists only while failed) + `_pc_invoice_issue_failure`. Exceptions become `ErrorCode::UNKNOWN` (REST message stays generic; the original text is only in the stored reason). Cleared on success, also inside `MetaKeys::update_issued_data()`
- **Email** `InvoiceIssueFailedEmail` (`WC_Email`, id `pc_invoice_issue_failed`, templates `inc/templates/emails/`): same order + same reason (digits ignored) is sent once; the signature is stored only when actually sent; reset on success
- **Order list** `InvoiceOrderList` (HPOS + legacy): column `pc_invoice_status`, filter `pc_invoice_filter=failed` shown only when a failed order exists. Orders that need no invoice (`cancelled` / `failed` / `refunded` / trash) are excluded by status at query time (result, count, filter visibility); the failure meta is kept, so the order re-appears when it becomes active again. Partially refunded orders stay listed
- **New vs existing site** `InvoiceFailureDefaults` (`init` p1, once; must run before `TwoColumnLayoutService` p5): option `power_checkout_invoice_failure_new_install` = `yes` (email on, column visible) / `no` (email off, column hidden, also added to users' saved hidden-column preferences)
- `cancel()` idempotency: `cancelled_data` counts only when there is no `issued_data` (issue → cancel → re-issue → cancel must really send the second void)

---

## ECPay Company Invoice (ecpay)

- Company invoices go through `/B2CInvoice/Issue` + `CustomerIdentifier`, **not** `/B2BInvoice/Issue`. ECPay docs (7809 / 24230) say so explicitly; the B2B API wants tax-excluded amounts + `TaxAmount` / `TotalAmount`, every buyer pre-registered (`6000015`), and returns no invoice date (needed to void). Sending the B2C payload to it always failed (`6000028` / `6000014`)
- Amounts are tax-inclusive, `SalesAmount` = order total; ECPay computes the tax from `TaxType`. Company-only handling lives in `IssueParams::resolve_company_args()`; individual / carrier / donation payloads must stay byte-identical (`EcpayCompanyInvoiceTest`)
- `TaxType` from item `_pc_tax_type`: all exempt → `3` + `SpecialTaxType` 8; all zero-rated → `2`; taxable + one other → `9` (merchant needs ECPay approval; three types in one invoice are rejected). Coupons are split per tax type; rounding / added tax goes to the last taxable item; `ItemPrice` keeps up to 7 decimals; empty address → 「未提供」(Print=1 requires one)
- Zero-rated items need `ClearanceMark` (+ `ZeroTaxRateReason`): never guessed, supplied through filter `power_checkout_ecpay_company_invoice_params` `( array $args, \WC_Order $order )`; otherwise ECPay answers `5000007`
- `pc_issued_data` of company invoices carries `api=b2c` + `tax_type`; void / allowance follow it. Company data without the mark (old versions) still uses the B2B endpoints. Mixed-tax (`9`) invoices cannot get an automatic allowance (`VALIDATION`)
- `CustomerPhone` (all invoice types) accepts only 1–20 digits; `-` / `()` / full-width digits / extensions are rejected with `2001009` (spaces and `+` are ignored by ECPay). `IssueParams::normalize_phone()` cleans the value at send time only (order phone untouched, country code kept as digits, extension dropped); an unusable phone is sent as `''` so the invoice still goes out by Email; neither phone nor Email → `VALIDATION`, no API request

### Phone rules differ per ECPay API (`Shared\Utils\PhoneNumber`)

`PhoneNumber` only cleans strings (`strip()` keeps the country code, `to_local()` turns 886 into a leading 0, `to_tw_mobile()` = `09` + 8 digits or `''`); each caller validates its own field. Orders / settings are never modified, and values the API already accepts are sent unchanged:

| Field | Rule (docs + stage) | Unusable value |
|---|---|---|
| Invoice `CustomerPhone` | 1–20 digits, country code kept | sent as `''` |
| Charity receipt `CellPhone` (DonorType 1) | ≤ 10 digits; required | not sent to ECPay, reason in order note (`ReceiptIssueParams::check_phone()`) |
| Charity receipt `Phone` (DonorType 2) | ≤ 15 characters, format not checked; required | same |
| CVS return `SenderPhone` (setting `sender_phone`) | `09` + 8 digits; HILIFE required, FAMI / UNIMART optional | HILIFE → exception before the API call; others → field omitted + order note |

`js/src/utils/tw-phone.ts` mirrors `to_tw_mobile()` for the non-blocking hint on the ECPay logistics settings page.

## Item Tax Type (`invoice_tax`, shared by all invoice providers)

Virtual provider id `invoice_tax` (no provider class, not in the container): option `woocommerce_invoice_tax_settings`, `GET/POST /settings/invoice_tax` (special case in `SettingApiService`, per-key validation), Vue route `/invoices/tax`「商品課稅別」(entry on the invoice list). **Default `no` for both existing and new sites.**

- **Off = byte-identical payloads** for all four providers, including sites whose developers write `_pc_tax_type` themselves. Locked by `InvoiceTaxSwitchOffTest` + `fixtures/invoice-tax-off.json` (generated from the code **before** this feature; never regenerate it with newer code)
- `ItemTaxTypeService`: product / variation field `_pc_invoice_tax_type` (`1` taxable / `2` zero-rated / `3` exempt; unset = taxable, unset variation = parent). A new key on purpose: `_pc_tax_type` already affects ECPay company + Amego invoices while the switch is off. The product's WooCommerce tax status is never read. The value is copied to the order item when the item is first saved, so later product edits do not touch old orders; orders placed before enabling stay taxable. Resolve order: item `_pc_tax_type` → recorded value → taxable, filter `power_checkout_invoice_item_tax_type`
- `InvoiceTaxBreakdown`: the only calculator (extracted from the ECPay company invoice). `for_item_tax_setting()` returns `null` when off, when everything is taxable or total is 0 → the provider keeps its original assembly; `from_item_meta()` = ECPay company invoice path. Fees are always taxable (use the filter to change); shipping follows WooCommerce, see next bullet; negative fees / coupons without item discount are split by product amount; rounding goes to the last taxable item
- Shipping: WooCommerce only knows taxed / not taxed (never exempt vs zero-rated), and `WC_Order_Item_Shipping::get_tax_status()` / `get_tax_class()` read the **current** settings, not the order's. So `record_order_item()` stores `_pc_invoice_shipping_follows_items = yes` on the new shipping item when taxes are enabled, its tax is 0 and (method tax status `none` or shipping tax class `inherit`). `resolve()` then uses the product type **only if every paid product has the same one**; everything else (taxes disabled, shipping tax > 0, fixed shipping tax class, mixed products, old orders) = taxable
- `InvoiceTaxGuard`: blocks with `VALIDATION` + reason instead of silently issuing a taxable invoice — exempt + zero-rated together, a tax type with a negative sum, ezPay company + mixed, zero-rated without clearance mark / reason (ezPay needs only the clearance mark; per-order filter `power_checkout_invoice_zero_tax_params`). Mixed invoices get no automatic allowance; single-type invoices follow `pc_issued_data.tax_type`
- ECPay mixed (`TaxType=9`) needs prior approval from ECPay; the failure message says so

## ezPay Invoice Flow (ezpay)

1. `issue()` → `InvoiceApiClient::issue()` → POST `invoice_issue` v1.5 (AES-256-CBC encrypted + CheckCode verified) → `Status=1` means immediate issuance → writes `pc_issued_data` (includes `invoice_trans_no` + `random_num`). Cloud invoice (also the default when the customer gave no invoice info) = `CarrierType=2` + `CarrierNum` **and** `BuyerEmail`, both the order's billing email; missing either → `INV10013` (a phone number as carrier does not help). No billing email → blocked with `VALIDATION`, nothing sent (`IssueParams::is_cloud_without_email()`)
2. `cancel()` → POST `invoice_invalid` v1.0 → writes `pc_cancelled_data`
3. **Allowance (open)**: triggered by WC refund hook → `allowance()` → POST `allowance_issue` v1.3 → writes `allowance_data` (includes `allowance_no`) to `pc_issued_data`
4. **Allowance (void)**: `allowance_invalid()` → POST `allowanceInvalid` v1.0
5. **Query**: `query()` → POST `invoice_search` v1.3 → `UploadStatus` indicates upload to Ministry of Finance
6. Encryption differs from ECPay: **AES-256-CBC** with PKCS#7 blocksize=32 + `OPENSSL_ZERO_PADDING` + `bin2hex` lowercase; **not** interchangeable with ECPay's AES-128-CBC + base64
7. CheckCode: SHA256 of 5 fields ksort + HashIV/HashKey wrap → uppercase → `hash_equals` comparison

---

## PayNow Invoice Flow (paynow_invoice)

Provider ID `paynow_invoice` (R5: distinct from payment gateway `paynow`); WC option `woocommerce_paynow_invoice_settings` (no collision with `woocommerce_paynow_settings`). Parallel with Amego / `ecpay` / `ezpay`, switchable from admin.

1. `issue()` → `InvoiceApiClient::issue()` → POST `/api/invoices/issue` (Bearer JWT-Token, JSON body) → `type==='success'` → client writes `pc_issued_data` (`invoice_number`, `invoice_date`, `order_no`, `total_amount`) + `pc_provider_id='paynow_invoice'` meta
2. `cancel()` → POST `/api/invoices/cancel` (带 `invoice_number`) → success → provider writes `pc_cancelled_data` + clears `pc_issued_data`; **client does not write meta for cancel** (meta responsibility split differs from ezPay)
3. **Allowance (open)**: triggered by WC refund hook → `issue_allowance()` → POST `/api/invoices/allowance` → writes `allowance_data` (`allowance_number`, `allowance_amount`, `invoice_number`, `remain_amount`) to order meta; key `allowance_number` (not ezPay's `allowance_no`)
4. **Allowance (void)**: `invalid_allowance()` → POST `/api/invoices/cancel-allowance` (带 `allowance_number`) → success → clears `allowance_data`; guard: existing allowance required before cancel
5. **Query**: `query_invoice()` → GET `/api/invoices?InvoiceNumber=...` (Bearer) → read-only, no meta/status changes
6. Auth: **Bearer JWT-Token** only — no AES envelope, no CheckCode; `Authorization: Bearer {jwt_token}` + `Content-Type: application/json`
7. Full refund → `cancel()` (void invoice, not allowance); partial refund → `issue_allowance()` (triggered by `woocommerce_order_refunded` hook via provider-agnostic layer)

Tax rules (IssueParams):
- B2C: `tax_amount=0` (government calculates); B2B (has buyer identifier): `tax_amount` = actual tax
- `tax_type=ZeroTax` requires `is_pass_customs` + `zero_tax_rate_reason` (e.g. `ExportGoods`)
- Carrier and donation are mutually exclusive (throw on conflict)

Environment: dev `https://invoiceapi-dev.paynow.com.tw` / prod `https://invoiceapi-prod.paynow.com.tw`

[GAP: sandbox jwt_token not yet applied; sandbox end-to-end pending]

---

## Checkout Enhancement Flow (checkout_enhancement)

Domain `Domains/Checkout/`; virtual provider id `checkout_enhancement` (no gateway class, not in `ProviderUtils::$container`); option `woocommerce_checkout_enhancement_settings`; admin page = Vue route `/checkout` (sidebar「結帳」). All hooks are registered unconditionally by `Checkout\ProviderRegister`; each callback checks `CheckoutEnhancementSettingsDTO::is_on($key)` at runtime and is never-throw (`\Throwable` → `Plugin::logger()`, return original value).

### Settings REST (special case in `SettingApiService`)

- Reuses `GET/POST /power-checkout/v1/settings/{provider_id}`; branch detected by `is_checkout_enhancement_route()`. **All** `/settings/{provider_id}` callbacks (GET / POST / toggle) resolve the target via `route_provider_id()` = URL params only (`get_url_params()`), never `$request['provider_id']` (JSON body / query string outrank URL params and could redirect writes to another `woocommerce_{x}_settings`); POST also drops `provider_id` from the saved params
- GET: `get_all()` = `DEFAULTS` merged with stored values (corrupt/missing option → all defaults)
- POST: `merge_valid()` validates per key — toggles `yes`/`no`, colors `#RRGGBB`, texts non-empty after sanitize (`free_shipping_text_left` must contain `{price}`); an invalid key keeps its stored value, valid keys are still saved; unknown keys and `provider_id` are never written
- DTO deliberately does not extend wp-utils `DTO`/`BaseSettingsDTO` (required_properties typo issue)

### Classic vs Blocks support

| Feature (toggle) | Classic | Blocks |
|---|---|---|
| County dropdown (`tw_address`) | Yes (`woocommerce_states` TW) | Yes (same filter) |
| District dropdown + postcode auto-fill (`tw_address`) | Yes (`classic-tw-address.js`, jQuery) | **No** |
| Last name first (`last_name_first`) | Yes | Yes (TW locale priority) |
| Mobile format check (`tw_phone_validation`) | Yes | Yes (server-side) |
| Hide address for all-virtual cart (`virtual_hide_address`) | Yes | Yes (evaluated at page load; removing physical items mid-page does not re-hide) |
| Auto-complete virtual orders (`virtual_auto_complete`) | Order status hook, checkout-agnostic | Same |
| Free-shipping hint (`free_shipping_hint`) | Yes (cart totals + review-order table row) | Yes (Store API extension + slot fill) |
| Two-column checkout (`checkout_two_column`, new install **yes** / existing site **no**) | Yes | **No** — Blocks checkout is already two-column natively; untouched |

Existing TW display format (`DefaultSetting::modify_tw_address_formats`) stays always-on; there is no toggle for it. Name order / hidden fields apply only when country = TW (D3); "virtual" = **all** items `is_virtual()` (mixed cart = physical).

### Virtual cart address hiding (S2 / D15)

- Classic: `woocommerce_checkout_fields` (p1000) unsets billing `country/state/city/postcode/address_1/address_2`
- Blocks: `woocommerce_get_country_locale` (p1000) sets `hidden=true, required=false` on `state/city/postcode/address_1/address_2` **under the explicit `TW` key** — WC's default locale array has no TW (looping existing keys does nothing) and the `default` key is overwritten by WC after the filter
- Blocks **country must not be `hidden` in locale**: it empties the country value, un-hides the other fields and blocks the order. Hidden by CSS instead (`print_block_country_css` on `wp_head`: only on block checkout + toggle on + all-virtual cart); country stays in the DOM with value TW
- Locale cache: `WC()->countries->locale` is cached per request, so `reset_country_locale()` runs at `woocommerce_cart_loaded_from_session` (p1) and before Store API order validation (`woocommerce_store_api_checkout_update_order_from_request` p1) so the cart-dependent filter is re-evaluated

### Phone validation

- Rule: strip spaces/hyphens, then `^09\d{8}$`; input value is never rewritten; empty values skipped (required is WC's job); only when country (shipping, else billing, else store base country) = TW
- Classic: `woocommerce_after_checkout_validation` adds to `$errors` (all invalid fields reported); shipping phone read from `$_POST['shipping_phone']` **only when `ship_to_different_address`** is checked (WC classic has no shipping_phone in posted data)
- Blocks: `woocommerce_store_api_checkout_update_order_from_request` throws `RouteException` (HTTP 400, code `power_checkout_invalid_phone`) — only the **first** invalid field is reported

### Virtual order auto-complete (R1)

- `woocommerce_order_status_changed` (p20): `to === processing` + toggle on → order id queued (de-duplicated by key), `shutdown` hook added once; any path to processing triggers (webhook, admin manual change)
- `flush_queue()` at `shutdown`: re-reads the order and completes only if **still processing** and all items virtual (and filter `power_checkout_virtual_auto_complete_should_complete` allows) → `completed`
- Why deferred: PAYUNi / PayNow / NewebPay call `payment_complete()` then `update_status('processing')`, firing the hook twice; completing inline would send two emails. The 4 invoice providers already skip when an invoice exists, so only one invoice is issued

### Free-shipping hint

- `FreeShippingCalculator` follows WC `free_shipping` method semantics: reads the enabled `free_shipping` methods of the first package's shipping zone; `min_amount` read from the raw option (empty/non-numeric → not a candidate); base = displayed subtotal minus discount (+ discount tax when prices include tax) **only if `ignore_discounts` ≠ yes**, rounded to store decimals; `requires=coupon` skipped, `both` only with a free-shipping coupon, `either` with coupon = achieved; multiple candidates → smallest positive diff; null when cart empty / no shipping / no candidate
- Classic: `woocommerce_cart_totals_before_shipping` + `woocommerce_review_order_before_shipping` print a `<tr class="pc-free-shipping-hint">` (colors from settings, `{price}` replaced)
- Blocks: Store API cart extension, namespace `power-checkout`, key `free_shipping_hint` (`null` or `{achieved, diff, text, bg_color, text_color}`), registered on `woocommerce_blocks_loaded`; frontend `inc/assets/blocks/pc_free_shipping_hint.tsx` renders via `registerPlugin` + `ExperimentalOrderMeta` slot fill (covers both Cart and Checkout blocks; text is `decodeEntities`-ed, no `dangerouslySetInnerHTML`)
- Block script enqueued on `wp_enqueue_scripts` p20 only when toggle on + page has cart/checkout block + build file exists; must be registered as an ES module via `Plugin::instance()->add_module_handle($handle)`

### Two-column classic checkout (`checkout_two_column`)

- **Default depends on the site** (`CheckoutEnhancementSettingsDTO::get_defaults()`): option `woocommerce_checkout_enhancement_settings` missing → `yes` (new install); option exists without the key → `no` (existing site keeps the old layout); an explicitly stored value always wins. `merge_valid()` writes the current effective default on the first save so a new site saving other keys is not mistaken for an existing one. One-time `TwoColumnLayoutService::resolve_default_for_existing_site()` (`init` p5, flag option `power_checkout_two_column_default_resolved`): a site that already has any power-checkout provider option (`woocommerce_{id}_settings`) but never saved checkout-enhancement settings gets `checkout_two_column = no` written
- Look follows zenbu-site-2.0 `CheckoutClient.tsx` tokens (left white section cards 1px `#e5e7eb` / 8px / 24px, 18px/600 headings, inputs 1px `#d1d5db` / 6px with focus `#1a1a1a` + `0 0 0 3px rgba(26,26,26,.12)`, payment / shipping options as separate 6px cards — selected `#1a1a1a` border + `#f9fafb` — with an 18px radio drawn on `label::before` (real input visually hidden, theme-independent), right `#f5f5f5` summary with 56px thumbnails + `#52525b` badge, 24px/700 total, black CTA). Applies only when toggle on + classic checkout + not an order-pay / order-received endpoint + no CheckoutWC / Fluid Checkout / woomp one-page or two-page checkout (`wc_woomp_setting_mode` = `onepage`|`twopage`: woomp-checkout.js moves `#payment` / `#place_order` itself — verified on staging) (`TwoColumnLayoutService::should_apply()`, filter `power_checkout_two_column_should_apply`); toggle off = nothing enqueued, no body class, no thumbnails (old layout byte-for-byte)
- JS also bails inside the Elementor Pro checkout widget (`.elementor-widget-woocommerce-checkout-page`) and Fluid Checkout / CheckoutWC containers / body classes
- Two columns are decided by the **checkout block's own width** (`.pc-tc-shell` is an inline-size container, `@container pc-tc (min-width: 860px)`), not the viewport — themes with a sidebar (Storefront) get the single-column layout. Themes that make `form.checkout` shrink-to-fit (`display: table`, Twenty Twenty-One) get `pc-tc-form--block`
- Specificity: class-based; theme layout rules written with IDs (Astra `.woocommerce.woocommerce-checkout form #customer_details.col2-set`, TT1 `.woocommerce-checkout form #order_review`) and theme form-control rules are beaten with `:not(#pc-tc-scope)` boosts (no `!important`); verified on Blocksy / Astra / Storefront / Hello Elementor / Twenty Twenty-One
- **No WC template override, no field rename, no hook removal**: `classic-two-column.js` moves existing nodes at DOM ready. Split point = lowest common ancestor of `#customer_details` and `#order_review` inside `form.checkout` (form itself in the stock template; theme wrappers such as Blocksy `.ct-customer-details` / `.ct-order-review` are handled). Left `.pc-tc-main` = everything before the review branch + `#payment` (in `.pc-tc-payment-section`); right `.pc-tc-aside` = heading + `#order_review` + `.pc-tc-place-order-slot`
- `update_order_review` replaces fragments in place by selector, so `#payment` / review table keep their new positions; the fresh `.place-order` inside the replaced `#payment` is moved to the slot on `updated_checkout` (same synchronous callback → exactly one `#place_order` in the DOM)
- Structure not found → JS bails, all CSS is scoped under `.pc-tc-layout` so nothing applies; `body.pc-tc-pending` hides the form only until JS runs (CSS animation reveals it after 0.8s even if JS fails)
- Narrow (< 860px container): single column via `display: contents`; order = fields → summary → payment methods → place-order (slot moved to the end of the layout by JS)
- Desktop sticky summary only when it fits the viewport (`pc-tc-sticky`), otherwise it scrolls
- Review-order thumbnails: `woocommerce_cart_item_name` filter added only between `woocommerce_review_order_before/after_cart_contents` (cart page / mini cart unaffected); hidden by CSS outside `.pc-tc-layout`

---

## Order Meta Keys

| Key | Purpose |
|---|---|
| `_pc_identity` | Third-party session identifier — SLP `sessionId`; written by `before_process_payment()` before the EXPIRED check; also the order-ownership key for Session/SDK payments in return sync + webhook (issue #19) |
| `_pc_slp_session_history` | Replaced SLP `sessionId`s (multi-row); payment notice lookup only, so an earlier SLP page that is paid late still settles |
| `_pc_payment_identity` | tradeOrderId (idempotency guard) — SLP; written **only after** `order_key` + `sessionId`/`referenceOrderId` verification (return sync) or by `OrderResolver` back-fill (webhook) |
| `_pc_payment_detail` | Payment details (admin display) — SLP |
| `_pc_refund_detail` | Refund details — SLP |
| `_pc_payment_processed_status` | Idempotency guard array — elements: `"{tradeOrderId}:{status}"`; shared by return sync and webhook — SLP |
| `_pc_slp_reference_history` | SLP embedded: every `referenceOrderId` sent to `trade/payment/create` (format `{order_id}-{attempt}-{6 hex}`, written **before** the API call; SLP rejects duplicates with 1001). A new-format reference belongs to an order **only** if it is in that order's history (webhook `OrderResolver`, `EmbeddedSyncManager`, redirect return sync). Previous-attempt notices: SUCCEEDED settles only while the order still needs payment (identity re-pointed to the settled trade), otherwise note only (疑似重複付款 / 非目前交易) |
| `pc_issued_data` | Invoice issuance response (ezPay: includes `invoice_trans_no` + `random_num`; allowance_data includes `allowance_no`) |
| `pc_cancelled_data` | Invoice void response |
| `_pc_invoice_issue_failed` / `_pc_invoice_issue_failure` / `_pc_invoice_issue_failure_notified` | Invoice issue failure: flag `1` (order list filter) / detail (reason, error_code, raw_code, provider_id, failed_at) / notified reason signatures; all deleted on success |
| `pc_provider_id` | Which invoice provider was used |
| `pc_issue_params` | Checkout-submitted invoice info |
| `_pc_tax_type` | Order item tax type written by site developers (ECPay company + Amego invoices; wins over `_pc_invoice_tax_type`) |
| `_pc_invoice_shipping_follows_items` | Shipping order item: `yes` = WooCommerce did not tax shipping at checkout, invoice tax type follows the products (used only while `invoice_tax` is enabled) |
| `_pc_invoice_tax_type` | Product / variation / order item: invoice tax type `1` / `2` / `3` (used only while `invoice_tax` is enabled) |
| `_pc_ecpay_trade_no` | ECPay MerchantTradeNo — AIO / ECPG: latest attempt, overwritten with the settled attempt on payment success |
| `_pc_ecpay_trade_no_history` | AIO / ECPG: every MerchantTradeNo ever sent for the order (callback lookup fallback; retry payments generate new numbers) |
| `_pc_ecpay_handled_trade_nos` | AIO / ECPG: MerchantTradeNos already settled or noted (array); a repeated notice never changes the order again |
| `_pc_ecpay_noted_failures` | AIO / ECPG: MerchantTradeNos whose failure notice already got a note on a cancelled / on-hold order (array) |
| `_pc_timeout_cancelled` | Every gateway: `yes` = WooCommerce "Hold stock" cancelled the order (a late payment still settles); removed when the order leaves `cancelled` (`_pc_ecpay_timeout_cancelled` = old name, read only) |
| `_pc_handled_payments` | Transaction numbers already settled or noted (array), PAYUNi UPP / subscription, NewebPay, 黑貓PAY, UNi Embed, SHOPLINE; missing = older version or never paid, present without the number = settling was interrupted |
| `_pc_ecpay_redirect_pending` | AIO: `process_payment` ran and the order-received page should auto-redirect to ECPay once |
| `_pc_ecpay_payment_detail` | ECPay payment result detail (ReturnURL / CreatePayment response) |
| `_pc_ecpay_payment_info` | ATM/CVS/BARCODE payment info (BankCode, vAccount, PaymentNo, Barcode, ExpireDate) |
| `_pc_ecpay_ecpg_token` | ECPG GetTokenbyTrade token (stored for frontend SDK; deleted once an ATM / CVS code is issued) |
| `_pc_ecpay_ecpg_payment_chosen` | ECPG: `yes` = the method in `_pc_ecpay_ecpg_payment` was picked by the customer inside the SDK (a retry lists every method again), not preset by custom code |
| `_pc_ecpay_credit_variant` | Credit card variant: `''` / `'installment'` / `'period'` |
| `_pc_ecpay_installment` | Credit card installment count (e.g. `'6'`) |
| `_pc_logistics_provider_id` | Which logistics provider was used (e.g. `ecpay_logistics`) |
| `_pc_logistics_sub_type` | Logistics sub-type chosen at checkout (FAMI/UNIMART/HILIFE/HOME) |
| `_pc_logistics_payment_scenario` | Payment scenario at checkout (`online` / `cod`) |
| `_pc_logistics_temp_id` | TempLogisticsID from store selection callback (required for CreateByTempTrade) |
| `_pc_logistics_ref` | Unified logistics ID (ECPay LogisticsID); primary key for callback order lookup |
| `_pc_logistics_store_id` | Selected CVS store code |
| `_pc_logistics_store_name` | Selected CVS store name |
| `_pc_logistics_store_addr` | Selected CVS store address |
| `_pc_logistics_status` | Logistics status (raw ECPay LogisticsStatus string) |
| `_pc_logistics_cvs_payment_no` | C2C CVSPaymentNo (required for cancel shipment) |
| `_pc_logistics_cvs_validation_no` | C2C CVSValidationNo (required for cancel shipment) |
| `_pc_logistics_collection_paid` | COD collection completion flag (`yes`) |
| `_pc_logistics_processed_status` | Idempotency guard array — elements: `"{LogisticsID}:{LogisticsStatus}"` |
| `_pc_logistics_return_records` | ECPay returns, old → new (`status` sending / success / unknown, `trade_no`, `order_no`, `booking_no`, `released`, latest notification); managed only by `ReturnOrderManager` |
| `_pc_logistics_return_trade_no` | Multi-row: every reverse-logistics trade no. of the order (notification lookup, including earlier returns) |
| `_pc_logistics_return_ref` | Reverse-logistics (return) ID (ECPay `ReturnLogisticsID` / `RtnMerchantTradeNo`; empty for a HOME return until its first notification); written by `create_return`; also indexed by `get_order_by_ref` for reverse-logistics status callbacks |
| `_pc_payuni_trade_no` | Current MerTradeNo (`PCU{order_id}_{ts}`; legacy `PCU{order_id}`); written when the UPP form is rendered, overwritten with the **paid** attempt on settle; query / refund / capture use it |
| `_pc_payuni_trade_no_history` | Every MerTradeNo ever sent (multi-row meta); NotifyURL / ReturnURL lookup fallback so old attempts' ATM/CVS notices still settle |
| `_pc_payment_reminder_sent` | Payment reminder email: md5 of gateway + code + deadline already reminded (at most one mail per code) |
| `_pc_logistics_status_push_at` / `_pc_logistics_poll_started_at` / `_pc_logistics_poll_round` / `_pc_logistics_poll_failures` | `ShipmentStatusPoller`: push received (polling off for this order) / first schedule time / completed queries / consecutive failures |
| `_pc_payuni_redirect_pending` | `yes` after `process_payment`; order-received auto-submits UPP once, then cleared |
| `_pc_payuni_payment_detail` | PAYUNi payment result detail from NotifyURL decrypted inner payload (includes `TradeNo`, `PaymentType` — used for refund routing) |
| `_pc_payuni_payment_info` | ATM/CVS get-code info (BankType, PayNo, Store, ExpireDate etc.); written on TradeStatus=0 |
| `_pc_payuni_capture_status` | Credit card capture/void status (`''` / `'captured'` / `'voided'`) |
| `_pc_payuni_uni_trade_no` | Current MerTradeNo (`PCE{order_id}`, repay `PCE{order_id}_{ts}`); overwritten with the **paid** attempt on settle; query / refund / capture use it — UNi Embed |
| `_pc_payuni_uni_sdk_token` | SDK iframe token from token_get; stored for frontend use |
| `_pc_payuni_uni_attempts` | Every payment attempt, old → new (`no`, `token_id`, `token_at`, `sent_at`, `amount`, `state` ready / sent / rejected / released / closed, `mer_id`, `mode`, `legacy`, `last_status` = last queried TradeStatus, `noted`); managed only by `AttemptManager`; older numbers stay valid for NotifyURL lookup |
| `_pc_payuni_uni_checked_at` / `_pc_payuni_uni_reconcile_round` / `_pc_payuni_uni_noted_trades` | Last page-triggered query time (30 s throttle) / finished background rounds / TradeNos that already got a warning note |
| `_pc_payuni_uni_token_fetches` | Times of recent token_get calls (per-order rate limit) |
| `_pc_payuni_uni_payment_detail` | Payment result detail from NotifyURL decrypted inner payload (includes `TradeNo`, `PaymentType` — used for refund routing) — UNi Embed |
| `_pc_payuni_uni_capture_status` | Credit card capture/void status (`''` / `'captured'` / `'voided'`) — UNi Embed |
| `_pc_payuni_uni_credit_hash` | Buyer token (buyer credit card hash); **not** card number or CVC |
| `_pc_payuni_uni_credit_life` | Buyer credit card expiry (MMYY format) |
| `_pc_pending_payments` | Payments sent but not decided, per gateway-side number (`gateway`, `since`, `state` sent / released / retired / held); managed only by `PendingPaymentWindow`, blocks changing to another gateway. `held` = the platform confirmed the payment but the amount differs (order put on hold once, see `PendingPaymentWindow::hold()`) |
| `_pc_pending_payment_reconcile_round` | Finished background query rounds of ECPG / PayNow (`PendingPaymentReconcileJob`) |
| `_pc_paynow_trade_no` | MerTradeNo idempotency key (format `PCN{order_id}`); written by `before_process_payment`; auxiliary for reconciliation (not Webhook lookup key) |
| `_pc_paynow_payment_intent_id` | PaymentIntentId (`pp_xxx`); written by `before_process_payment`; **primary key for Webhook order lookup** (`get_order_by_payment_intent_id`) |
| `_pc_paynow_trade_no_history` | PayNow: every `paymentNo` sent (multi-row, written before the API call); lets the webhook recognise a payment whose create response was lost |
| `_pc_paynow_payment_intent_history` | PayNow: replaced PaymentIntentIds (multi-row); webhook lookup fallback so an earlier ATM / CVS code still settles |
| `_pc_paynow_secret` | Component SDK secret (`pp_xxx_st_xxx`); stored for frontend SDK rendering; never card number or CVC |
| `_pc_paynow_handled_intents` | PayNow: PaymentIntentIds whose payment was confirmed as saved (settled, or noted on a closed order); array, `[]` = settling started but not finished, missing = settled by an older version or never paid |
| `_pc_paynow_payment_detail` | Payment result detail from Webhook decrypted payload (includes `PaymentType` — used for refund routing) |
| `_pc_paynow_payment_info` | Offline payment pending info (ATM vAccount / convenience store payment code / ExpireDate etc.); written on offline pending phase |
| `_pc_paynow_refund_state` / `_uuid` / `_intent_id` / `_sent_at` / `_sent_reason` / `_requested_at` / `_previous_status` | On the WC **refund** object: state and PayNow refund number of that refund (see PayNow「Refund result」) |
| `_pc_paynow_failed_refund` | PayNow refund numbers confirmed failed (multi-row; their WC refunds are deleted), excluded when matching the refund list |
| `_pc_paynow_legacy_refund_checked` | `yes`: old「PayNow 退款失敗」notes were checked against PayNow (or the order had none when this version sent its first refund) |
| `_pc_paynow_legacy_refund_release` | Release of the old-note check: `shown` (per user: what the blocked refund listed), `uuids` (released refund numbers), `once` (one-time release after a failed query) |
| `_pc_paynow_refund_detail` | Refund result detail; written on successful refund or refund query |
| `_pc_paynow_logistics_provider_id` | `paynow_logistics`; written by create_shipment |
| `_pc_paynow_logistics_service_id` | Logistic_serviceID (01=SEVEN/03=FAMI/05=HILIFE/06=TCAT); written at checkout |
| `_pc_paynow_logistics_order_no` | PayNow OrderNo (=`$order->get_order_number()`); **primary key for status-callback order lookup** |
| `_pc_paynow_logistics_store_id` | Selected CVS store code (selection-callback) |
| `_pc_paynow_logistics_store_name` | Selected CVS store name |
| `_pc_paynow_logistics_store_addr` | Selected CVS store address |
| `_pc_paynow_logistics_ref` | LogisticNumber (PayNow shipment ID; auxiliary lookup key) |
| `_pc_paynow_logistics_sno` | Shipment sequence number (default "1") |
| `_pc_paynow_logistics_payment_no` | Carrier paymentno (物流商託運單號) |
| `_pc_paynow_logistics_validation_no` | Carrier validationno |
| `_pc_paynow_logistics_renew_order_no` | OrderNo after ReNewOrder (used for print) |
| `_pc_paynow_logistics_status` | Shipment status (0=成立中 / 1=無效) |
| `_pc_paynow_logistics_delivery_status` | Delivery status description (Detail_Status_Description) |
| `_pc_paynow_logistics_logistic_code` | Delivery status code (PayNowLogisticCode, e.g. 5000/8000) |
| `_pc_paynow_logistics_delivery_type` | TCAT temperature tier (DeliveryType) |
| `_pc_paynow_logistics_collection_paid` | COD pickup-complete flag (`yes`) |
| `_pc_paynow_logistics_processed_status` | Idempotency guard array — elements: `"{OrderNo}:{LogisticCode}"` |
| `_pc_callback_processed` | Unified webhook frame idempotency keys (array, latest 50; written only after handler success) — `tcat_pay` / `linepay` path |
| `_pc_slp_embedded_pending` | SLP embedded: `process_payment` ran, order-received should mount the SDK |
| `_pc_slp_reference_history` | SLP embedded: every per-attempt `referenceOrderId` sent (`{order_id}-{attempt}-{6 hex}`), written **before** the API call; ownership key for webhook / sync (server-written only) |
| `_pc_slp_embedded_attempt` | SLP embedded: latest attempt (`ref`, `trade` empty = create result unknown, `at`, `status` last queried); managed only by `EmbeddedAttempt` |
| `_pc_tcat_pay_trade_no` | 黑貓PAY `cust_order_no` of the latest attempt (`PCT{order_id}-{5 chars}`) |
| `_pc_tcat_pay_trade_no_history` | Every `cust_order_no` ever sent (APN / return lookup; platform numbers are permanently unique) |
| `_pc_tcat_pay_method` | Sub-method: `credit` / `cvs_ibon` / `atm` (refund routing: CVS-type has no refund API) |
| `_pc_tcat_pay_charge_amount` | Amount snapshot sent to the platform (amount guard baseline; refund/capture amounts) |
| `_pc_tcat_pay_payment_url` | COCS card page short URL |
| `_pc_tcat_pay_payment_url_at` | When the customer was sent to the card page (current attempt only; the 30-minute limit for changing to another gateway starts here or at the platform's status time, whichever is later) |
| `_pc_tcat_pay_returned` | Card numbers that came back with a verified successful return: `1` undecided / `0` confirmed failed; managed only by `ReturnedPaymentManager` |
| `_pc_tcat_pay_payment_info` | CVS/ATM get-code info for the thank-you page and the admin order (Chinese labels via `PaymentInfoView` + `TcatPayAdminView`; hidden once the customer switched to credit) |
| `_pc_tcat_pay_code_history` | Every issued code, multi-row (`trade_no` / `method` / `expire_date`); decides the query type of earlier numbers and which ones reconcile still checks |
| `_pc_tcat_pay_payment_detail` | Platform-confirmed payment detail |
| `_pc_tcat_pay_processed_status` | Idempotency array — `"{trade_no}:{status}"`, written only when actually processed |
| `_pc_tcat_pay_reconcile_round` / `_pc_tcat_pay_reconcile_failures` | `TcatPayReconcileJob` state: completed query rounds (back-off index / cap) and consecutive query failures; reset on every new append |
| `_pc_linepay_transaction_id` | LINE Pay transactionId (19-digit string — never cast to int) |
| `_pc_linepay_order_id` | LINE Pay orderId of the latest attempt (`PCL{order_id}-{attempt}-{6 hex}`) |
| `_pc_linepay_attempt` | Attempt counter |
| `_pc_linepay_charge_amount` | Amount snapshot used by confirm and the amount guard |
| `_pc_linepay_payment_url` | `paymentUrl.web` |
| `_pc_linepay_requested_at` | Payment request time (reconcile stops at the 1200s request expiry) |
| `_pc_linepay_payment_detail` | Payment detail after settle |
| `_pc_linepay_refund_detail` | Refund detail |
| `_pc_payuni_sub_token_id` | PAYUNi subscription: bound `WC_Payment_Token_CC` id (order + subscription) |
| `_pc_payuni_credit_token` | PAYUNi subscription: CreditToken used for binding (order meta and token meta) |
| `_pc_payuni_sub_bind_pending` / `_pc_payuni_sub_bind_amount` | First-payment binding in progress / 0-amount bind auth amount |
| `_pc_payuni_sub_charge_started_at` / `_pc_payuni_sub_charge_unknown` / `_pc_payuni_sub_reconcile_round` | Renewal lock (anti double charge) / result unknown / reconcile rounds |
| `_pc_payuni_sub_legacy_credit_token` / `_pc_payuni_sub_migrated_from` | Subscription: cached woomp token CreditToken / previous woomp payment method |
| `_pc_tcat_logistics_provider_id` / `_thermosphere` / `_ref` / `_file_no` / `_file_no_created_at` / `_status` / `_status_name` / `_unified_state` / `_return_ref` | 黑貓宅急便 (waybill ref, 24h FileNo for DownloadOBT, raw + unified state, ReserveAdd return ref); prefix `_pc_tcat_logistics_` |
| `_pc_hct_logistics_provider_id` / `_product_type` / `_ref` (edelno) / `_epino` / `_esdate` / `_arrival_station` / `_label` / `_status` / `_status_name` / `_unified_state` / `_status_time` / `_return_ref` | 新竹物流; prefix `_pc_hct_logistics_`; `_label` = stored label image used by print |
| `_pc_sf_express_provider_id` / `_ref` (sfWaybillNo) / `_customer_order_no` / `_cancelled_ref` / `_status` / `_status_name` / `_unified_state` / `_status_time` / `_status_ts` / `_processed_tracks` | 順豐; prefix `_pc_sf_express_`; `_status_ts` = latest applied event time (out-of-order guard); `_processed_tracks` = `trackUniqueId` dedupe (latest 50) |
| `_pc_kerrytj_logistics_provider_id` / `_temperature` / `_pending_bln` / `_ref` (BLN) / `_mode` / `_shipment` / `_station` / `_status` / `_status_name` / `_unified_state` / `_status_time` / `_return_pending_bln` / `_return_ref` | 嘉里大榮; prefix `_pc_kerrytj_logistics_`; `_pending_bln` = BLN allocated and stored before the API call (retry reuses it); `_shipment` = 34-field create snapshot |

---

## Key WordPress Hooks

| Hook | Purpose |
|---|---|
| `woocommerce_payment_gateways` | Inject SLP (redirect + embedded) / ECPay AIO / ECPay ECPG / NewebPay MPG / PAYUNi UPP / PAYUNi UNi Embed / PayNow / 黑貓PAY / LINE Pay / PAYUNi 定期定額 gateways |
| `before_woocommerce_init` | Declare HPOS + Blocks compatibility |
| `wc_payment_gateways_initialized` | Populate ProviderUtils::$container |
| `woocommerce_order_status_{status}` | Auto issue/void invoices |
| `woocommerce_email_classes` | Invoice issue failure email (`PC_Email_Invoice_Issue_Failed`) |
| `woocommerce_shop_order_list_table_*` / `manage_edit-shop_order_columns` / `restrict_manage_posts` / `request` / `default_hidden_columns` | Order list invoice column + failed filter (HPOS / legacy) |
| `woocommerce_checkout_fields` | Classic checkout invoice fields; (p1000) strip billing address fields for all-virtual cart (`virtual_hide_address`) |
| `woocommerce_get_country_locale` | Checkout Enhancement: `NameOrderService` (p20, TW last/first name order) + `VirtualCartAddressService` (p1000, TW hidden address fields); always write the explicit `TW` key |
| `woocommerce_states` | Checkout Enhancement: TW → 22 counties dropdown (`tw_address`) |
| `woocommerce_cart_loaded_from_session` / `woocommerce_store_api_checkout_update_order_from_request` (p1) | Reset `WC()->countries->locale` cache so cart-dependent locale filters re-run |
| `woocommerce_after_checkout_validation` | Classic TW mobile format check |
| `woocommerce_store_api_checkout_update_order_from_request` (p10) | Blocks TW mobile format check (throws `RouteException` 400) |
| `woocommerce_order_status_changed` (p20) + `shutdown` | Queue →processing orders; flush at `shutdown` and auto-complete all-virtual orders |
| `woocommerce_cart_totals_before_shipping` / `woocommerce_review_order_before_shipping` | Classic free-shipping hint row |
| `woocommerce_blocks_loaded` | Register Store API cart extension `power-checkout.free_shipping_hint` |
| `wp_head` (p1000) | Print CSS hiding the Blocks country field for all-virtual carts |
| `woocommerce_shipping_methods` | Register all logistics `WC_*Shipping` classes (ECPay / PAYUNi / PayNow / Tcat / HCT / SF Express / Kerry TJ; classic checkout shipping methods) |
| `woocommerce_checkout_create_order` | Write logistics sub_type + payment_scenario meta from checkout |
| `rest_api_init` | Register logistics status-callback + selection-callback endpoints; `PaymentDispatchApiService` (`/pay/{id}/dispatch`); `LogisticsPingApiService` (`/logistics/{provider}/ping`); unconditional `tcat-pay/apn`, `linepay/confirm` + `linepay/cancel`, `sf-express/track-push`; Kerry admin REST when enabled |
| `pc_linepay_reconcile` (Action Scheduler action, group `power_checkout`) | `LinepayReconcileJob::run( order_id, attempt, pending_round )` — LINE Pay reconcile (no webhook); scheduled at payment request, re-scheduled while customer not yet authenticated |
| filter `power_checkout_linepay_reconcile_delay` | Reconcile delay seconds `( int $default 300, int $order_id )`; floor 60 |
| `woocommerce_scheduled_subscription_payment_payuni_subscription` | `RenewalManager::charge()` — PAYUNi subscription renewal via `/api/credit` |
| `pc_payuni_sub_reconcile` (Action Scheduler, group `power_checkout`) | `RenewalReconcileJob::run( order_id )` — renewal result unknown → query trade; filter `power_checkout_payuni_subscription_reconcile_delay` (default 600, floor 60) |
| action `power_checkout_payuni_payment_settled` / filter `power_checkout_payuni_expected_amount` | PAYUNi UPP `StatusManager` extension points (token save / bind-amount guard) |
| filter `power_checkout_payuni_subscription_related_subscriptions` | Subscriptions related to an order (tests / other subscription plugins) |
| filter `wc_subscriptions_object_data` | Exclude PAYUNi per-attempt meta from WCS copying (payuni_subscription only) |
| `pc_logistics_status_poll` (Action Scheduler action, group `power_checkout`) | `ShipmentStatusPoller::run( order_id, provider_id )` — logistics status polling fallback (no push URL configured); scheduled after create-shipment, back-off per provider settings, cancelled by a verified push |
| action `power_checkout_payment_info_updated` | `( \WC_Order $order )` — ATM / CVS / barcode payment info written to the order; schedules the payment reminder |
| `pc_payment_reminder` (Action Scheduler action, group `power_checkout`) | `PaymentReminderJob::run( order_id )` — reminder email 24h before the payment deadline |
| `woocommerce_email_classes` | Register `PaymentReminderEmail` (`pc_payment_reminder`) |
| `pc_tcat_pay_reconcile` (Action Scheduler action, group `power_checkout`) | `TcatPayReconcileJob::run( order_id )` — 黑貓PAY reconcile safety net for missed APNs; scheduled after append, re-scheduled per method back-off; never cancels |
| `pc_payuni_uni_reconcile` (Action Scheduler action, group `power_checkout`) | `PayuniUniEmbed\Managers\ReconcileJob::run( order_id )` — queries unresolved attempts 5 / 15 / 35 / 65 / 125 / 305 min, then about 17 / 25 / 49 / 73 h after sending; filter `power_checkout_payuni_uni_reconcile_delay` `( int $delay, int $order_id, int $round )`, floor 60 |
| `pc_pending_payment_reconcile` (Action Scheduler action, group `power_checkout`) | `PendingPaymentReconcileJob::run( order_id )` — queries unresolved ECPG / PayNow payments; see「Embedded Payment Background Query」 |
| filter `power_checkout_pending_payment_message` | `( string $message, \WC_Order $order, string $chosen )` — a gateway reports that its previous payment is unresolved, `PendingPaymentGuard` blocks paying with another method |
| filter `woocommerce_cancel_unpaid_order` / `woocommerce_before_order_object_save` (PHP_INT_MAX), `woocommerce_order_status_changed` (PHP_INT_MIN) | `TimeoutCancelManager` — mark / unmark orders cancelled by "Hold stock" (all gateways; the filter value is never changed) |
| filter `power_checkout_tcat_pay_reconcile_delay` | Reconcile delay seconds `( int $default, int $order_id, string $method, int $round )` (default credit 300→1800 back-off / CVS-ATM 14400); floor 60 |
| filter `power_checkout_logistics_provider_ids` | Extend `LogisticsApiService::PROVIDER_IDS` (new providers / test doubles) |
| `update_option_woocommerce_hct_logistics_settings` / `…kerrytj_logistics_settings` (+ `add_option_…`) | Sync waybill ranges into `WaybillNumberAllocator` on settings save (registered without requiring the provider to be enabled) |
| `woocommerce_order_actions` + `woocommerce_order_action_{pc_tcat_pay_query_trade\|pc_linepay_query_trade}` | Admin「重新查詢付款狀態（補單）」 for 黑貓PAY / LINE Pay |
| `admin_enqueue_scripts` | Load Vue app bundle (admin pages) |
| `wp_enqueue_scripts` | Load Vue app bundle (frontend checkout for invoice form); `classic-tw-address.js` (classic checkout, `tw_address`); `pc_free_shipping_hint` block script (p20, ES module) |

---

## HPOS Compatibility

- `OrderUtils::is_order_detail($hook)` supports both HPOS and legacy order screens
- MetaBox registered on both `shop_order` and `woocommerce_page_wc-orders`
- `custom_order_tables` compatibility declared in `before_woocommerce_init`

---

## Release Pipeline

Release (`pnpm release`) runs: build Vue → build blocks → bump version → sync version to plugin.php → composer install --no-dev → create zip → GitHub release with zip asset. Requires `.env` file with `GITHUB_TOKEN`.
