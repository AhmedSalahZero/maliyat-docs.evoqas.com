# JavaScript tests

First time only (installs the test tools):  `npm install`

Run all of them:  `npm test`

Run one file:  `npx vitest run tests/js/salesPage.test.js`

## What is covered

### Building blocks
| File | What it proves |
|---|---|
| `dates.test.js` | today's date follows the user's own calendar (not UTC); due-date arithmetic, month/year/leap-year rollover |
| `csrf.test.js` | the anti-forgery token is read, refreshed and sent on every fetch() call |
| `money.test.js` | every amount shows two decimals, the company currency, Arabic digits in Arabic |
| `i18n.test.js` | English and Arabic files match (keys, placeholders); every label a screen asks for exists |
| `authStore.test.js` | theme and language: page direction, saved choice wins, sign-out clears |
| `composables.test.js` | translations, permissions (who may delete) and business-type gating |
| `appHelpers.test.js` | sign-out clean-up of saved pages, where the installed app opens, scrolling, the "install the app" offer |
| `sharedComponents.test.js` | ConfirmDialog, RenameModal, ComboSelect, FormInstructions, PasswordInput, AppIcon |
| `paymentComponents.test.js` | payment method field, payments panel on a saved record, goods-return window |
| `sheets.test.js` | Menu, Quick-record (+) and Settings slide-up panels |
| `importExcelDialog.test.js` | Excel import window: template download in screen language, upload, progress, errors |
| `reportToolbar.test.js` | Print / Excel / PDF buttons, phone sharing and its fallbacks |
| `visualComponents.test.js` | donut chart, sign-in frame, install banner |
| `feedbackModal.test.js` | the Questions & Recommendations pop-up |

### Screens (every button and form)
| File | Screen |
|---|---|
| `salesPage.test.js` | Sales: totals, VAT, withholding, instalments, drafts, returns, delete |
| `expensesPage.test.js` | Expenses: one-time, recurring, cash, payment modes, corrections |
| `inventoryPurchasesPage.test.js` | Inventory purchases: lines, tax, units, returns |
| `equipmentPurchasesPage.test.js` | Equipment purchases |
| `productionOrdersPage.test.js` | Production |
| `custodiesPage.test.js` | Custodies and their settlement |
| `ownerTransactionsPage.test.js` | Owner money in / out |
| `internalTransferPage.test.js` | Internal money transfer |
| `paymentsPage.test.js` | Receive / Pay money, customer credit, search |
| `lookupsPage.test.js` | Customers, suppliers, owners, items, categories |
| `openingBalancePage.test.js` | Opening balance |
| `dashboardPage.test.js` | Home dashboard |
| `reportPages.test.js` | All reports and the auditor's views |
| `teamPage.test.js`, `profilePage.test.js` | Team and My profile |
| `authPages.test.js` | Login, register, forgot / reset password, verify email |
| `adminPages.test.js`, `adminFeedbackPage.test.js` | Platform owner: overview, activity, companies, inbox |
| `appLayout.test.js` | Top bar, menus, subscription countdown, pop-up messages |
| `pagesRender.test.js` | every screen opens in English and Arabic with no warnings |
| `vuePages.test.js` | every Vue file compiles, every import resolves, every page a controller names exists, layout rules, no debug output left |

`_helpers.js`, `_pageHelpers.js` and `_pageFixtures.js` are shared support code, not tests.
