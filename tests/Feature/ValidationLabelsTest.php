<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

// ══════════════════════════════════════════════════════════════════
//  Validation messages name fields in words, not database columns.
//
//  Without a label Laravel prints the raw field name, e.g. "The
//  materials.0.qty must be at least 0.01" or, in Arabic, a sentence
//  with "materials.0.qty" in the middle of it.
//
//  Every field a form sends needs a label in BOTH languages. When you
//  add a field to a form request, add its label to lang/en/validation.php
//  and lang/ar/validation.php — this test fails until you do, and lists
//  exactly which fields are missing.
// ══════════════════════════════════════════════════════════════════
class ValidationLabelsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Fields the person never types or sees, so they never appear in
     * a message: hidden switches, honeypots and internal references.
     */
    private const INTERNAL = [
        '_hp', 'confirm_unit_change', 'data', 'data.lines', 'data.lines.*', 'draft_id',
        'keep_extra_as_credit', 'locale', 'payable_id', 'payable_type', 'unlimited', 'use_credit',
    ];

    /** @return list<string> every field named in a form request's rules() */
    private function fieldsInFormRequests(): array
    {
        $keys = [];

        foreach (glob(app_path('Http/Requests').'/{,*/}*.php', GLOB_BRACE) as $file) {
            if (! preg_match('/function rules\(\)[^{]*\{(.*?)\n    \}\n/s', (string) file_get_contents($file), $body)) {
                continue;
            }
            preg_match_all("/^\s*'([a-z_][a-z0-9_.*]*)'\s*=>\s*(\[|Rule::|'|\\$|\.\.\.)/m", $body[1], $found);
            array_push($keys, ...$found[1]);
        }

        return array_values(array_unique($keys));
    }

    public function test_every_form_field_has_a_label_in_both_languages(): void
    {
        $fields = $this->fieldsInFormRequests();
        $this->assertGreaterThan(60, count($fields), 'The scan found almost no fields, so it proved nothing.');

        foreach (['en', 'ar'] as $locale) {
            $labels = (require lang_path("$locale/validation.php"))['attributes'];
            $missing = array_values(array_filter($fields, fn ($f) => ! in_array($f, self::INTERNAL, true) && empty($labels[$f])));

            $this->assertSame([], $missing, "[$locale] Fields with no label in lang/$locale/validation.php (an error would show the raw name):\n   • ".implode("\n   • ", $missing));
        }
    }

    public function test_a_production_error_names_the_field_in_plain_english(): void
    {
        App::setLocale('en');

        $v = Validator::make(
            ['materials' => [['item_id' => 1, 'qty' => 0]], 'qty_produced' => 0],
            ['materials.*.qty' => ['required', 'numeric', 'min:0.01'], 'qty_produced' => ['required', 'numeric', 'min:0.01']],
        );

        $message = $v->errors()->first('materials.0.qty');
        $this->assertStringNotContainsString('materials', $message);
        $this->assertStringContainsString('material quantity', $message);
    }

    public function test_a_production_error_names_the_field_in_arabic(): void
    {
        App::setLocale('ar');

        $v = Validator::make(
            ['materials' => []],
            ['materials' => ['required', 'array', 'min:1']],
        );

        $message = $v->errors()->first('materials');
        $this->assertStringNotContainsString('materials', $message);
        $this->assertStringContainsString('الخامات', $message);
    }

    /**
     * The screen tells the server which language it is showing
     * (stores/useAuthStore.js), and the very next error is worded in it.
     */
    public function test_after_the_screen_language_is_sent_the_next_error_is_in_that_language(): void
    {
        $admin = User::factory()->companyAdmin(Company::factory()->create())->create(['language' => 'ar']);

        $arabic = $this->actingAs($admin)->post('/app/expenses', [])->assertSessionHasErrors('category_id');
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', session('errors')->first('category_id'));

        $this->actingAs($admin)->patch('/app/preferences/locale', ['locale' => 'en'])->assertRedirect();
        $this->assertSame('en', $admin->fresh()->language);

        // The same empty form twice in a row is stopped by the duplicate-submission
        // guard before validation runs; clear it, as the other tests do between steps.
        \Illuminate\Support\Facades\Cache::flush();

        $this->actingAs($admin->fresh())->post('/app/expenses', [])->assertSessionHasErrors('category_id');
        $message = session('errors')->first('category_id');
        $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', $message);
        $this->assertStringContainsString('category', $message);
    }
}
