<?php

namespace Tests\Unit\Security;

// ══════════════════════════════════════════════════════════════════
//  SourceCodeSecurityTest
//
//  Security audit of the SOURCE CODE. Ported from the FinVero NBFS
//  security suite and calibrated against Maliyat Docs (Dec 2026 review).
//
//  Reads the code (files only: no database, no web server) and looks for
//  the few patterns behind most real breaches. GREEN = looked for, not
//  found. RED = a finding; the message starts with "[SEC-xx · SEVERITY]"
//  and says where, why it matters and how to fix it.
//
//  "Ratchet" checks record today's reviewed count and fail only if it
//  goes UP — exactly like WithoutScopeRegisterTest.
//
//  Findings of the first run: the old super-admin password was still
//  quoted in a seeder comment (reworded). 10 places build SQL from
//  variables; every one was traced (see RAW_SQL_BASELINE).
//
//  Run only this file:  php artisan test --filter=SourceCodeSecurityTest
//
//  @layer    Test (security)
//  @depends  SourceScanner, Finding
// ══════════════════════════════════════════════════════════════════

use PHPUnit\Framework\Attributes\Group;
use Tests\Unit\Security\Support\Finding;
use Tests\Unit\Security\Support\StaticSecurityTestCase;

#[Group('security')]
class SourceCodeSecurityTest extends StaticSecurityTestCase
{
    /**
     * RATCHET. SQL built from variables, per file. All 64 were traced
     * (Nov 2026): each variable is either
     *   - a fixed string chosen by a match() on a name the report offers
     *     (dimension / period / metric) with a safe default arm, or
     *   - a class constant, a literal chosen by the code, or an integer, or
     *   - a table / column name from a hard-coded list inside the app.
     * User-typed values are always bound parameters (?).
     * If a number goes UP: read the new line, confirm the same, then raise
     * it here with the reason. Numbers may go down freely.
     */
    private const RAW_SQL_BASELINE = [
        'app/Http/Controllers/App/DashboardController.php' => [5, 'table names come from a hard-coded list; the unpaid condition is built from class constants, a PDO-quoted class name and FinancialRules::AMOUNT_TOLERANCE; the volume subquery is a fixed string; every user value is a bound ? parameter'],
        'app/Http/Controllers/App/ExpenseController.php'   => [2, 'the unpaid condition is a fixed string with a PDO-quoted class name and a numeric constant'],
        'app/Http/Controllers/App/PaymentController.php'   => [2, '$table is one of three hard-coded table names from the $sources list; the rest is a fixed string with bound ? parameters'],
        'app/Models/Expense.php'                           => [1, 'bookedSql() uses a table name passed by the code and today\'s date produced by Carbon, never request text'],
    ];


    /**
     * Browser code that may put a string on the page as live HTML. Reviewed
     * (Dec 2026). AppIcon draws SVG markup from a fixed icon list written in
     * our own code (never from a user, a record or a request).
     */
    private const REVIEWED_HTML_SINKS = [
        'resources/js/Components/App/AppIcon.vue' => ['ALL_ICONS[props.name] || \'\''],
    ];


    public function test_no_code_turns_text_into_commands_or_code(): void
    {
        $evidence = [];
        foreach (['app', 'routes', 'config', 'database'] as $dir) {
            foreach ($this->scan->files($dir, 'php') as $file) {
                foreach ($this->scan->dangerousCalls($file) as $hit) {
                    $evidence[] = $this->scan->relative($file).":{$hit['line']}  {$hit['call']}()";
                }
            }
        }

        $this->assertSame([], $evidence, Finding::message(
            'SEC-04', 'HIGH', 'Code that runs text as PHP or as operating-system commands', $evidence,
            'If text a visitor can influence ever reaches exec()/eval()/unserialize(), the attacker runs their own commands on the server.',
            'Remove it. Use json_decode() instead of unserialize()/eval().'
        ));
    }

    public function test_no_debugging_output_is_left_in_the_code(): void
    {
        $evidence = [];
        foreach (['app', 'routes'] as $dir) {
            foreach ($this->scan->files($dir, 'php') as $file) {
                foreach ($this->scan->debugCalls($file) as $hit) {
                    $evidence[] = $this->scan->relative($file).":{$hit['line']}  {$hit['call']}()";
                }
            }
        }

        $this->assertSame([], $evidence, Finding::message(
            'SEC-DEBUG', 'LOW', 'Debugging calls left in the code (dd / dump / var_dump / phpinfo)', $evidence,
            'They print internal variables and file paths into the page a visitor sees.', 'Remove them.'
        ));
    }

    public function test_no_raw_sql_is_built_from_request_input(): void
    {
        $evidence = [];
        foreach ($this->scan->files('app', 'php') as $file) {
            foreach ($this->scan->dynamicRawSql($file) as $hit) {
                if ($hit['tainted']) {
                    $evidence[] = $this->scan->relative($file).":{$hit['line']}  {$hit['call']}  {$hit['snippet']}";
                }
            }
        }

        $this->assertSame([], $evidence, Finding::message(
            'SEC-SQL', 'CRITICAL', 'Raw SQL contains text taken straight from the request (SQL injection)', $evidence,
            'SQL injection lets a visitor read or destroy every table by typing a crafted value.',
            'Pass values as bound parameters (?). For column names chosen by the user, match them against a fixed list first.'
        ));
    }

    /** RATCHET */
    public function test_the_amount_of_dynamically_built_sql_does_not_grow(): void
    {
        $grew = [];
        foreach ($this->scan->files('app', 'php') as $file) {
            $count = count($this->scan->dynamicRawSql($file));
            $rel = $this->scan->relative($file);
            $allowed = self::RAW_SQL_BASELINE[$rel][0] ?? 0;
            if ($count > $allowed) {
                $grew[] = "{$rel}: {$count} found, {$allowed} reviewed";
            }
        }

        $this->assertSame([], $grew, Finding::message(
            'SEC-SQL-RATCHET', 'REVIEW', 'New SQL built from variables since the last review', $grew,
            'Every SQL string assembled from variables is a place where a later change could let user input in.',
            'Open each line. If the variable is a constant, a literal, an integer or a name picked by match()/a fixed list, raise RAW_SQL_BASELINE with the reason. If it can hold user text, use bound parameters.'
        ));
    }

    public function test_every_baseline_file_still_exists_so_the_register_cannot_rot(): void
    {
        $gone = [];
        foreach (array_keys(self::RAW_SQL_BASELINE) as $rel) {
            if (! is_file($this->root.'/'.$rel)) {
                $gone[] = $rel;
            }
        }

        $this->assertSame([], $gone, 'These files in RAW_SQL_BASELINE no longer exist (renamed or deleted). Update the register so a renamed file does not silently escape review: '.implode(', ', $gone));
    }

    public function test_models_are_never_written_with_the_whole_request(): void
    {
        $evidence = [];
        foreach (['app/Http', 'app/Services', 'app/Jobs', 'app/Console', 'app/Imports'] as $dir) {
            foreach ($this->scan->files($dir, 'php') as $file) {
                foreach ($this->scan->massAssignmentFromRequest($file) as $hit) {
                    $evidence[] = $this->scan->relative($file).":{$hit['line']}  {$hit['call']}( {$hit['snippet']} )";
                }
            }
        }

        $this->assertSame([], $evidence, Finding::message(
            'SEC-05', 'MEDIUM', 'A whole request is handed to a model (mass assignment)', $evidence,
            'Fields the form never showed (role, company_id) can be added by a hand-made request and get saved.',
            'Use $request->only([...]) or $request->validated().'
        ));
    }

    public function test_no_model_accepts_every_column(): void
    {
        $list = [];
        foreach ($this->scan->files('app/Models', 'php') as $file) {
            if ($this->scan->hasEmptyGuard($file)) {
                $list[] = $this->scan->relative($file);
            }
        }

        $this->assertSame([], $list, Finding::message(
            'SEC-05b', 'MEDIUM', 'Models declare $guarded = [] (every column may be mass-assigned)', $list,
            'Any column, including the company_id ownership column, can be written from a request that reaches create()/update().',
            'Give the model a $fillable list.'
        ));
    }

    public function test_unescaped_html_output_is_not_used_in_blade(): void
    {
        $evidence = [];
        foreach ($this->scan->files('resources/views', 'php') as $file) {
            $rel = $this->scan->relative($file);
            foreach ($this->scan->unescapedBladeOutput($file) as $hit) {
                // A comment that merely mentions the tag is not output.
                if ($hit['expression'] === '') {
                    continue;
                }
                // Reviewed: e-mail templates print inline-CSS strings from
                // EmailStyles::for($locale) — fixed text chosen by the code
                // (only the language code goes in), never user data.
                if (str_starts_with($rel, 'resources/views/emails/') && preg_match('/^\$s\[\'[a-zA-Z0-9]+\'\]$/', $hit['expression'])) {
                    continue;
                }
                $evidence[] = $this->scan->relative($file).":{$hit['line']}  {!! {$hit['expression']} !!}";
            }
        }

        $this->assertSame([], $evidence, Finding::message(
            'SEC-XSS-BLADE', 'HIGH', 'Blade prints unescaped HTML', $evidence,
            'Text a user typed would run as script in other people\'s browsers (stored XSS).', 'Use {{ }}, which escapes.'
        ));
    }

    public function test_the_email_style_strings_are_built_from_the_language_code_only(): void
    {
        // The e-mail templates print these strings unescaped (see the Blade check above).
        // That is only safe while the builder accepts nothing but a locale code.
        $code = $this->read('app/Support/EmailStyles.php');

        $this->assertMatchesRegularExpression('/function\s+for\s*\(\s*string\s+\$locale\s*\)\s*:\s*array/', $code,
            Finding::message('SEC-XSS-MAIL', 'HIGH', 'EmailStyles::for() takes more than a language code',
                ['app/Support/EmailStyles.php'], 'E-mail templates print its output without escaping; any user text passed in would become live HTML.',
                'Keep for(string $locale): array as the only input.'));
    }

    public function test_browser_code_turns_text_into_live_html_only_in_reviewed_places(): void
    {
        $evidence = [];
        foreach (['vue', 'js'] as $ext) {
            foreach ($this->scan->files('resources/js', $ext) as $file) {
                $rel = $this->scan->relative($file);
                foreach ($this->scan->htmlSinks($file) as $hit) {
                    $expr = trim($hit['expression']);

                    // A comment that merely MENTIONS eval() is not a call.
                    if (preg_match('#^(//|\*|/\*|<!--)#', $expr)) {
                        continue;
                    }

                    $reviewed = self::REVIEWED_HTML_SINKS[$rel] ?? [];
                    if (! in_array($expr, $reviewed, true) && ! in_array($hit['kind'], $reviewed, true)) {
                        $evidence[] = "{$rel}:{$hit['line']}  {$hit['kind']}  ".substr($expr, 0, 80);
                    }
                }
            }
        }

        $this->assertSame([], $evidence, Finding::message(
            'SEC-XSS-VUE', 'HIGH', 'Front-end code turns text into live HTML or code in a place nobody has reviewed', $evidence,
            'A note or name containing <img onerror=...> would run in the next person\'s browser.',
            'Use {{ }} interpolation. If live HTML is really needed, make sure the text comes from a fixed list or is cleaned on the server, then add the place to REVIEWED_HTML_SINKS with the reason.'
        ));
    }

    public function test_the_reviewed_sink_register_has_no_stale_entries(): void
    {
        $stale = [];
        foreach (self::REVIEWED_HTML_SINKS as $rel => $allowed) {
            if (! is_file($this->root.'/'.$rel)) {
                $stale[] = "{$rel} no longer exists";
                continue;
            }
            $found = [];
            foreach ($this->scan->htmlSinks($this->root.'/'.$rel) as $hit) {
                $found[] = trim($hit['expression']);
                $found[] = $hit['kind'];
            }
            foreach ($allowed as $entry) {
                if (! in_array($entry, $found, true)) {
                    $stale[] = "{$rel}: '{$entry}' is listed as reviewed but is no longer in the file";
                }
            }
        }

        $this->assertSame([], $stale, 'The reviewed list should shrink when a risky place is removed, so it keeps meaning what it says: '.implode('; ', $stale));
    }

    public function test_no_credentials_are_committed_to_the_repository(): void
    {
        $evidence = [];
        foreach (['app', 'config', 'routes', 'database', 'resources/js'] as $dir) {
            foreach (['php', 'js', 'vue', 'json'] as $ext) {
                foreach ($this->scan->files($dir, $ext, ['database/factories/']) as $file) {
                    foreach ($this->scan->secrets($file) as $hit) {
                        $evidence[] = $this->scan->relative($file).":{$hit['line']}  {$hit['kind']}  (value hidden)";
                    }
                }
            }
        }

        $this->assertSame([], $evidence, Finding::message(
            'SEC-01', 'HIGH', 'Passwords, hashes or tokens are stored in the source code', $evidence,
            'Anyone who ever receives a copy of the project gets them.',
            'Treat them as compromised, change them, and keep real data out of the repository.'
        ));
    }

    public function test_the_user_model_hashes_passwords_itself_and_hides_them(): void
    {
        $user = $this->read('app/Models/User.php');

        $this->assertMatchesRegularExpression('/[\'"]password[\'"]\s*=>\s*[\'"]hashed[\'"]/', $user,
            Finding::message('SEC-06', 'MEDIUM', 'User model does not hash passwords on its own',
                ['app/Models/User.php has no hashed cast'], 'One forgotten Hash::make() leaves a password readable in the database.',
                "Add 'password' => 'hashed' to casts()."));

        $this->assertMatchesRegularExpression('/\$hidden\s*=\s*\[[^\]]*password[^\]]*remember_token|\$hidden\s*=\s*\[[^\]]*remember_token[^\]]*password/s', $user,
            Finding::message('SEC-06c', 'MEDIUM', 'password / remember_token are not hidden', ['app/Models/User.php $hidden'],
                'A user model sent to the browser as JSON would carry the password hash.', "Keep both in \$hidden."));
    }

    public function test_self_service_screens_cannot_set_role_company_or_active_status(): void
    {
        // role and company_id are fillable (the user-management screens need them), so the
        // self-service profile code must never name them.
        foreach (['app/Http/Controllers/App/ProfileController.php', 'app/Http/Controllers/Auth/RegisteredUserController.php', 'app/Http/Controllers/Auth/PasswordController.php'] as $rel) {
            $this->assertDoesNotMatchRegularExpression('/[\'"](role|company_id|is_active)[\'"]\s*=>/', $this->read($rel),
                Finding::message('SEC-PRIV', 'CRITICAL', "{$rel} touches role, company or active status", [$rel],
                    'Self-service screens must never set who is an administrator or which company a user belongs to.', 'Remove the field.'));
        }
    }

    public function test_every_upload_rule_has_a_type_and_a_size_limit(): void
    {
        $evidence = [];
        foreach ($this->scan->files('app/Http/Requests', 'php') as $file) {
            $code = (string) file_get_contents($file);
            if (preg_match_all('/[\'"](\w*file\w*)[\'"]\s*=>\s*\[([^\]]*)\]/i', $code, $m, PREG_SET_ORDER)) {
                foreach ($m as $rule) {
                    if (! str_contains($rule[2], "'file'")) {
                        continue; // not an upload field
                    }
                    foreach (['mimes:' => 'a type list (mimes:)', 'max:' => 'a size limit (max:)'] as $needle => $what) {
                        if (! str_contains($rule[2], $needle)) {
                            $evidence[] = $this->scan->relative($file).'  upload "'.$rule[1].'" has no '.$what;
                        }
                    }
                }
            }
        }

        $this->assertSame([], $evidence, Finding::message(
            'SEC-07', 'MEDIUM', 'Uploaded files without a type list or size limit', $evidence,
            'A huge or disguised file can fill the disk, exhaust memory in the spreadsheet reader, or smuggle in a script.',
            "Validate 'file' => ['required','file','mimes:xlsx,xls,csv','max:5120']."
        ));
    }

    public function test_a_controller_that_reads_an_upload_uses_a_validating_request_class(): void
    {
        $evidence = [];
        foreach ($this->scan->files('app/Http/Controllers', 'php') as $file) {
            $code = (string) file_get_contents($file);
            if (preg_match('/->(file|hasFile)\(/', $code) && ! preg_match('/use App\\\\Http\\\\Requests\\\\[\w\\\\]*Import\w*Request;|Import\w*Request\s+\$/', $code)) {
                $evidence[] = $this->scan->relative($file).'  reads an uploaded file without an Import…Request class';
            }
        }

        $this->assertSame([], $evidence, Finding::message(
            'SEC-07a', 'MEDIUM', 'An upload is read without validation', $evidence,
            'The size and type checks live in the request class; reading the file around it skips them.',
            'Type-hint the Import…Request class in the controller method.'
        ));
    }

    public function test_nothing_is_stored_where_the_web_can_reach_it(): void
    {
        $evidence = [];
        foreach (['app', 'config'] as $dir) {
            foreach ($this->scan->files($dir, 'php') as $file) {
                foreach (preg_split('/\r?\n/', (string) file_get_contents($file)) as $i => $line) {
                    if (preg_match("/disk\(\s*['\"]public['\"]\s*\)|->storePublicly\(|->storePubliclyAs\(|->store(?:As)?\([^;]*['\"]public['\"]/", $line)) {
                        $evidence[] = $this->scan->relative($file).':'.($i + 1).'  '.trim($line);
                    }
                }
            }
        }

        $this->assertSame([], $evidence, Finding::message(
            'SEC-07b', 'HIGH', 'A file is stored on the public disk', $evidence,
            'The "public" disk is served directly: a company\'s uploaded or exported file would be downloadable by anyone who guesses the name.',
            "Store on the private 'local' disk."
        ));
    }

    public function test_download_file_names_never_contain_raw_user_text(): void
    {
        $evidence = [];
        foreach (['app/Http/Controllers', 'app/Exports'] as $dir) {
            foreach ($this->scan->files($dir, 'php') as $file) {
                foreach (preg_split('/\r?\n/', (string) file_get_contents($file)) as $i => $line) {
                    if (preg_match('/Content-Disposition.*\$(?!fileName|filename)\w+/', $line)) {
                        $evidence[] = $this->scan->relative($file).':'.($i + 1).'  '.trim($line);
                    }
                }
            }
        }

        $this->assertSame([], $evidence, Finding::message(
            'SEC-HDR-INJ', 'LOW', 'A download header uses a variable other than the cleaned file name', $evidence,
            'A quote or line break in a company or partner name could split the header.',
            'Clean the name first: preg_replace(\'/[^a-zA-Z0-9_\\-]/\', \'_\', $name).'
        ));
    }
}
