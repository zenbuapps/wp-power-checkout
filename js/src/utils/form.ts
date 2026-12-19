/**
 * 後台設定表單共用的標籤欄寬（issue #78）
 *
 * 不用 Element Plus 的 label-width="auto"：auto 會依「目前最寬的標籤」計算，
 * 但 `:required="!isTestMode"` 讓必填星號出現／消失時，各欄位記住的寬度不會一起更新，
 * 同一張表單的輸入框左緣就會一進一出（差約 11px），切換測試模式也會左右位移。
 *
 * 改成固定寬度：所有設定頁共用同一個值，輸入框左緣一致、切換不位移。
 * 數值 ≥ 目前最長的標籤（「發票串接金鑰（JWT-Token）」含必填星號約 226px），長標籤不換行。
 * 寬度 < 810px 時 App.vue 會改成標籤在上方，這個值不影響手機版面。
 */
export const SETTINGS_FORM_LABEL_WIDTH = '15rem'
