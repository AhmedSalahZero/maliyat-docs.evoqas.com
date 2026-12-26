# Browser trials

Real-browser runs of a screen, on a local server with its own test database.

1. `tests/Browser/start.sh` empties the test database, adds one company and serves the app on http://127.0.0.1:8123. Stop it with Ctrl+C.
2. `PLAYWRIGHT_DIR=/path/to/node_modules/playwright node tests/Browser/review-report.mjs /path/for/screenshots`

The script prints PASS or FAIL per check and exits with 1 if any failed. Run `tests/Browser/start.sh reset` before every run (the server can stay up), so the data starts from the same point.

- `seed.php` holds the test users.
- `kit.mjs` holds the shared steps: sign in, open a page in a language and size, post a record, take a screenshot, check for sideways scroll.
- The database name must contain `_test`. Mail goes to the log.
