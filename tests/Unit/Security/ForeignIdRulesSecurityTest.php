<?php

namespace Tests\Unit\Security;

// ══════════════════════════════════════════════════════════════════
//  ForeignIdRulesSecurityTest
//
//  Reads every form-request class and checks that each field ending in
//  "_id" (customer_id, vendor_id, lines.*.item_id …) is validated with
//  Rule::exists(...) AND limited to the user's own company (or to the
//  record the screen already belongs to). Without that limit, a
//  hand-made request could attach another company's customer, supplier
//  or item to your own books.
//
//  A new "_id" field added without the limit turns this test red.
//
//  Needs no database.   Run:  php artisan test --group=security
// ══════════════════════════════════════════════════════════════════

use PHPUnit\Framework\Attributes\Group;
use Tests\Unit\Security\Support\Finding;
use Tests\Unit\Security\Support\StaticSecurityTestCase;

#[Group('security')]
class ForeignIdRulesSecurityTest extends StaticSecurityTestCase
{
    /**
     * Reviewed fields that are NOT limited by an exists() rule, with the reason.
     * file => [field => reason]
     */
    private const REVIEWED = [
        'StorePaymentOutRequest.php' => [
            'payable_id' => 'the bill is looked up through the company-scoped model (find / findOrFail), so another company\'s bill is "not found"; attack-tested in ForeignIdInBodyTest',
        ],
        'StoreSaleRequest.php' => [
            'draft_id' => 'only used to delete the matching draft through the company-scoped SaleDraft model; attack-tested in ForeignIdInBodyTest',
        ],
    ];

    /** The limits that count: the user's company, or the parent record already chosen by the route. */
    private const SCOPES = ['company_id', 'sale_id', 'inventory_purchase_id'];

    public function test_every_id_field_in_a_form_is_limited_to_the_users_own_company(): void
    {
        $unlimited = [];
        $checked = 0;

        foreach ($this->files('app/Http/Requests') as $file) {
            $code = preg_replace('#^\s*//.*$#m', '', (string) file_get_contents($file));
            $name = basename($file);

            if (! preg_match_all("/'([\\w.*]*_id)'\\s*=>\\s*(\\[(?:[^\\[\\]]++|(?2))*\\])/s", $code, $matches, PREG_SET_ORDER)) {
                continue;
            }

            foreach ($matches as $m) {
                [, $field, $rules] = $m;
                $checked++;

                if (isset(self::REVIEWED[$name][$field])) {
                    continue;
                }

                $hasExists = str_contains($rules, 'Rule::exists(');
                $scoped = (bool) preg_match("/->where\\('(".implode('|', self::SCOPES).")'/", $rules);

                if (! $hasExists || ! $scoped) {
                    $unlimited[] = $this->relative($file)."  '{$field}'  ".(! $hasExists ? 'has no exists() rule' : 'exists() is not limited to the company');
                }
            }
        }

        $this->assertGreaterThan(30, $checked, 'The scan found almost no id fields, so this check proved nothing; the request files may have changed shape.');

        $this->assertSame([], $unlimited, Finding::message(
            'SEC-FOREIGN-ID', 'HIGH', 'A form accepts a record number that may belong to another company', $unlimited,
            'A hand-made request could attach another company\'s customer, supplier, item or account to your books.',
            "Use Rule::exists('table', 'id')->where('company_id', \$companyId), or add the field to REVIEWED with the reason it is safe."
        ));
    }

    public function test_every_reviewed_exception_still_exists(): void
    {
        $stale = [];
        foreach (self::REVIEWED as $file => $fields) {
            $path = 'app/Http/Requests/App/'.$file;
            $code = is_file($this->root.'/'.$path) ? (string) file_get_contents($this->root.'/'.$path) : '';
            foreach (array_keys($fields) as $field) {
                if (! str_contains($code, "'{$field}'")) {
                    $stale[] = "{$file}: '{$field}' is listed as reviewed but is no longer in the file";
                }
            }
        }

        $this->assertSame([], $stale, implode('; ', $stale));
    }

    public function test_every_form_request_checks_who_is_asking(): void
    {
        $open = [];
        foreach ($this->files('app/Http/Requests/App') as $file) {
            $code = (string) file_get_contents($file);
            if (! preg_match('/function\s+authorize\s*\(\s*\)\s*:\s*bool\s*\{(.*?)\n    \}/s', $code, $m)) {
                $open[] = $this->relative($file).'  has no authorize() method';

                continue;
            }

            $body = preg_replace('#//.*$#m', '', $m[1]);
            // Open to everyone, or never looks at who is asking.
            if (preg_match('/^\s*return\s+true\s*;\s*$/', $body) || ! preg_match('/user\(\)|auth\(\)|\$user/', $body)) {
                $open[] = $this->relative($file).'  authorize() does not look at who is asking';
            }
        }

        $this->assertSame([], $open, Finding::message(
            'SEC-AUTHZ', 'MEDIUM', 'A form request lets everyone through', $open,
            'The request class is the first place a company check can be made.',
            'Return (bool) $this->user()?->company_id (or the role check that fits).'
        ));
    }
}
