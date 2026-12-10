<?php

namespace Tests\Unit\Security;

// ══════════════════════════════════════════════════════════════════
//  ConfigurationSecurityTest
//
//  Security audit: configuration and hardening. Ported from the
//  FinVero NBFS security suite and adapted to Maliyat Docs.
//
//  Reads the configuration FILES (what a fresh install does), not your
//  machine's .env. What the live server's .env says is a deployment
//  check — see the checklist in tests/Unit/Security/README.md.
//
//  Needs no database. Run:  php artisan test --group=security
//
//  @layer    Test (security)
// ══════════════════════════════════════════════════════════════════

use PHPUnit\Framework\Attributes\Group;
use Tests\Unit\Security\Support\Finding;
use Tests\Unit\Security\Support\StaticSecurityTestCase;

#[Group('security')]
class ConfigurationSecurityTest extends StaticSecurityTestCase
{
    private const DEVELOPER_ONLY_PACKAGES = [
        'barryvdh/laravel-debugbar', 'spatie/laravel-ignition', 'barryvdh/laravel-ide-helper',
        'beyondcode/laravel-query-detector', 'laravel/sail', 'nunomaduro/collision', 'laravel/telescope',
        'laravel/pail', 'laravel/breeze',
    ];

    public function test_debug_mode_is_off_unless_explicitly_switched_on(): void
    {
        $this->assertMatchesRegularExpression(
            '/[\'"]debug[\'"]\s*=>\s*\(bool\)\s*env\(\s*[\'"]APP_DEBUG[\'"]\s*,\s*false\s*\)/',
            $this->read('config/app.php'),
            Finding::message('SEC-CFG-DEBUG', 'HIGH', 'Debug mode is on by default', ["config/app.php: 'debug' must default to false"],
                'In debug mode every error page prints file paths, SQL and environment values to whoever triggers the error.',
                "Use 'debug' => (bool) env('APP_DEBUG', false).")
        );
    }

    public function test_a_fresh_install_does_not_start_in_debug_mode(): void
    {
        $this->assertDoesNotMatchRegularExpression('/^APP_DEBUG=true\s*$/mi', $this->read('.env.example'),
            Finding::message('SEC-CFG-DEBUG2', 'HIGH', '.env.example switches debug mode ON', ['.env.example APP_DEBUG=true'],
                'Whoever copies .env.example to a server without reading it publishes error pages full of internals.',
                'Set APP_DEBUG=false in .env.example; developers switch it on in their own local .env.'));
    }

    public function test_session_cookie_is_protected(): void
    {
        $session = $this->read('config/session.php');

        $this->assertMatchesRegularExpression('/[\'"]http_only[\'"]\s*=>\s*env\([^,]+,\s*true\s*\)/', $session,
            Finding::message('SEC-CFG-COOKIE', 'MEDIUM', 'The session cookie can be read by page scripts', ['config/session.php http_only'],
                'A script injected into a page could steal the cookie and sign in as the user.', "Keep 'http_only' => env('SESSION_HTTP_ONLY', true)."));

        $this->assertMatchesRegularExpression('/[\'"]same_site[\'"]\s*=>\s*env\([^,]+,\s*[\'"](lax|strict)[\'"]\s*\)/', $session,
            Finding::message('SEC-CFG-SAMESITE', 'MEDIUM', 'The session cookie is sent with cross-site requests', ['config/session.php same_site'],
                'Another website could trigger actions in a signed-in user\'s account (CSRF).', "Use 'lax' or 'strict'."));
    }

    public function test_the_session_cookie_is_https_only_on_a_production_server_by_default(): void
    {
        $this->assertMatchesRegularExpression(
            '/[\'"]secure[\'"]\s*=>\s*env\(\s*[\'"]SESSION_SECURE_COOKIE[\'"]\s*,\s*env\(\s*[\'"]APP_ENV[\'"]\s*\)\s*===\s*[\'"]production[\'"]\s*\)/',
            $this->read('config/session.php'),
            Finding::message('SEC-CFG-SECURE', 'MEDIUM', 'The session cookie has no https-only default for production', ['config/session.php secure'],
                'A server whose .env forgets SESSION_SECURE_COOKIE would send the login cookie over plain http, where anyone on the network can read it.',
                "Use 'secure' => env('SESSION_SECURE_COOKIE', env('APP_ENV') === 'production').")
        );
    }

    public function test_sessions_expire_in_a_reasonable_time(): void
    {
        preg_match('/[\'"]lifetime[\'"]\s*=>\s*\(int\)\s*env\(\s*[\'"]SESSION_LIFETIME[\'"]\s*,\s*(\d+)\s*\)/', $this->read('config/session.php'), $m);

        $this->assertNotEmpty($m, 'config/session.php lifetime changed shape; update this test.');
        $this->assertLessThanOrEqual(480, (int) $m[1], Finding::message(
            'SEC-CFG-LIFETIME', 'LOW', 'Sessions stay open for more than 8 hours of inactivity', ["config/session.php lifetime = {$m[1]}"],
            'A forgotten signed-in computer stays usable.', 'Use 120 minutes or less for a finance platform.'));

        preg_match('/^SESSION_LIFETIME=(\d+)/m', $this->read('.env.example'), $e);
        $this->assertNotEmpty($e, '.env.example has no SESSION_LIFETIME line.');
        $this->assertLessThanOrEqual(480, (int) $e[1], '.env.example SESSION_LIFETIME is above 8 hours.');
    }

    public function test_the_session_is_kept_on_the_server_not_in_the_cookie(): void
    {
        $this->assertMatchesRegularExpression('/[\'"]driver[\'"]\s*=>\s*env\(\s*[\'"]SESSION_DRIVER[\'"]\s*,\s*[\'"](database|redis|file)[\'"]/', $this->read('config/session.php'),
            'The session driver must be database, redis or file — never "cookie".');
        $this->assertDoesNotMatchRegularExpression('/^SESSION_DRIVER=cookie\s*$/m', $this->read('.env.example'));
    }

    public function test_passwords_are_hashed_with_a_slow_algorithm(): void
    {
        $env = $this->read('.env.example');

        $this->assertMatchesRegularExpression('/^BCRYPT_ROUNDS=(\d+)/m', $env);
        preg_match('/^BCRYPT_ROUNDS=(\d+)/m', $env, $m);
        $this->assertGreaterThan(9, (int) $m[1], Finding::message(
            'SEC-CFG-HASH', 'MEDIUM', 'Bcrypt cost is too low', [".env.example BCRYPT_ROUNDS={$m[1]}"],
            'Cheap hashing lets a stolen database be cracked quickly.', 'Use 12.'));
    }

    public function test_secret_files_are_kept_out_of_the_repository(): void
    {
        $ignore = $this->read('.gitignore');

        foreach (['.env', '/vendor', '/node_modules'] as $entry) {
            $this->assertMatchesRegularExpression('/^'.preg_quote($entry, '/').'\s*$/m', $ignore,
                Finding::message('SEC-CFG-GITIGNORE', 'HIGH', "{$entry} is not in .gitignore", ['.gitignore'],
                    'The .env file holds the database password and the application key.', "Add '{$entry}' to .gitignore."));
        }
    }

    public function test_no_real_secrets_in_env_example(): void
    {
        $env = $this->read('.env.example');

        $this->assertDoesNotMatchRegularExpression('/^APP_KEY=base64:/m', $env, 'APP_KEY in .env.example must be empty.');
        $this->assertDoesNotMatchRegularExpression('/^DB_PASSWORD=\S+/m', $env, 'DB_PASSWORD in .env.example must be empty or commented out.');
        $this->assertDoesNotMatchRegularExpression('/^MAIL_PASSWORD=(?!null\s*$)\S+/m', $env, 'MAIL_PASSWORD in .env.example must be empty.');
    }

    public function test_developer_only_packages_are_not_installed_for_production(): void
    {
        $composer = json_decode($this->read('composer.json'), true);
        $require = array_keys($composer['require'] ?? []);
        $found = array_values(array_intersect(self::DEVELOPER_ONLY_PACKAGES, $require));

        $this->assertSame([], $found, Finding::message(
            'SEC-CFG-DEVPKG', 'HIGH', 'Developer tools are in "require" (they are installed on the live server)', $found,
            'Debug bars and error pages expose code and data on a production site.', 'Move them to "require-dev".'));
    }

    public function test_the_security_headers_middleware_exists_and_is_registered(): void
    {
        $middleware = $this->read('app/Http/Middleware/SecurityHeaders.php');

        foreach (['X-Content-Type-Options', 'X-Frame-Options', 'Referrer-Policy', 'Strict-Transport-Security'] as $header) {
            $this->assertStringContainsString($header, $middleware,
                Finding::message('SEC-CFG-HEADERS', 'MEDIUM', "{$header} is not sent", ['app/Http/Middleware/SecurityHeaders.php'],
                    'Browser protections against click-jacking, content sniffing and downgrade attacks are off.', 'Add the header.'));
        }

        $this->assertStringContainsString('SecurityHeaders::class', $this->read('bootstrap/app.php'),
            Finding::message('SEC-CFG-HEADERS', 'MEDIUM', 'SecurityHeaders is not registered', ['bootstrap/app.php'],
                'The middleware exists but never runs.', 'Add it to $middleware->web(append: [...]).'));
    }

    public function test_csrf_protection_is_not_switched_off(): void
    {
        $evidence = [];
        foreach (['bootstrap/app.php', 'app/Http/Middleware'] as $path) {
            foreach ($this->files($path) as $file) {
                if (preg_match('/validateCsrfTokens\s*\(\s*except|VerifyCsrfToken|withoutMiddleware[^;]*Csrf/i', (string) file_get_contents($file))) {
                    $evidence[] = $this->relative($file);
                }
            }
        }

        $routes = $this->read('routes/web.php').$this->read('routes/auth.php');
        if (preg_match('/withoutMiddleware[^;]*(Csrf|VerifyCsrfToken)/i', $routes)) {
            $evidence[] = 'routes: withoutMiddleware(Csrf)';
        }

        $this->assertSame([], $evidence, Finding::message(
            'SEC-CFG-CSRF', 'HIGH', 'Cross-site request protection is relaxed', $evidence,
            'Another website could make a signed-in user\'s browser save or delete data.', 'Remove the exception.'));
    }

    public function test_the_application_key_is_not_in_the_code(): void
    {
        $this->assertDoesNotMatchRegularExpression('/base64:[A-Za-z0-9+\/]{40,}={0,2}/', $this->read('config/app.php'));
    }
}
