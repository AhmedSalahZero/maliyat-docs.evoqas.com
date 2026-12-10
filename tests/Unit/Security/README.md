# Maliyat Docs — Security tests

Run them:

    php artisan test --group=security

A red test starts with an id such as `[SEC-CFG-DEBUG · HIGH]`, then says where, why it matters and how to fix it.

| File | What it proves (reads files only, no database) |
|---|---|
| `ForeignIdRulesSecurityTest` | every `_id` field in every form is limited to the user's own company; every form request checks who is asking; two reviewed exceptions |
| `ConfigurationSecurityTest` | debug off by default, cookie flags, https-only cookie in production, session length, bcrypt cost, `.gitignore`, no developer tools in production, security headers registered, CSRF not relaxed |
| `SourceCodeSecurityTest` | no command/eval calls, no debug output, no SQL from request text, a ratchet on the reviewed dynamic-SQL places, no mass assignment, no unescaped HTML (Blade and Vue, with a reviewed list), no secrets in code, user passwords hashed and hidden, self-service cannot set role/company, uploads have type and size limits, nothing on the public disk |

## Reviewed lists (ratchets)
- `RAW_SQL_BASELINE`: SQL built from variables, per file, with the reason each is safe. Numbers may go down, never up.
- `REVIEWED_HTML_SINKS`: the only browser places allowed to turn text into live HTML.

## Live tests (need the test database) — `tests/Feature/Security`

| File | What it proves |
|---|---|
| `SecurityHeadersTest` | the browser protection headers arrive on real pages, error pages included; the https-only header only on https |
| `AuthenticationSecurityTest` | lock-out after 5 wrong passwords, same answer for unknown email, blocked accounts, reset links single-use, sign-up cannot choose its role or company |
| `AllRoutesCrossCompanyTest` | every page/action that works on one record, attacked by a user of another company in every method: only 403/404, and the record is unchanged |
| `RoleAccessTest` | every page needs sign-in (reviewed public list), company users are refused in /admin, employees cannot manage team / business types / opening balances / promote themselves |
| `ForeignIdInBodyTest` | another company's customer / supplier / item / category / channel / owner / sale put into any form field is refused and nothing is saved; paying another company's bill and deleting its draft are refused |
| `BadUploadsTest` | the Excel import refuses programs, disguised programs, double extensions, web pages, CSV, PDF, oversized and empty uploads, unknown list names and signed-out visitors; a real workbook is accepted and kept in the company's private folder |
