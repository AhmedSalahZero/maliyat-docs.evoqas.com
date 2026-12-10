<?php

namespace Tests\Unit;

use App\Rules\ContainsUppercaseLetter;
use App\Rules\HalfStepQuantity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The two custom form rules, run directly without a web request.
 */
class ValidationRulesTest extends TestCase
{
    /** @var list<string> messages the rule complained with */
    private array $failures = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->failures = [];
    }

    /** Stand-in for Laravel's $fail(): records the message; ->translate() is accepted. */
    private function failCallback(): \Closure
    {
        return function (string $message) {
            $this->failures[] = $message;

            return new class {
                public function translate(): static
                {
                    return $this;
                }
            };
        };
    }

    private function runRule(object $rule, mixed $value): bool
    {
        $this->failures = [];
        $rule->validate('field', $value, $this->failCallback());

        return $this->failures === [];
    }

    // ── Password: at least one capital letter ───────────────────

    public static function goodPasswords(): array
    {
        return [
            'capital first'   => ['Secret123!'],
            'capital last'    => ['secret123!A'],
            'capital middle'  => ['secReT'],
            'accented capital'=> ['élan É1'],
            'arabic + capital'=> ['كلمة السر A'],
        ];
    }

    #[DataProvider('goodPasswords')]
    public function test_password_with_a_capital_passes(string $password): void
    {
        $this->assertTrue($this->runRule(new ContainsUppercaseLetter, $password));
    }

    public static function badPasswords(): array
    {
        return [
            'all small'      => ['secret123!'],
            'digits only'    => ['12345678'],
            'arabic only'    => ['كلمة السر'],
            'empty'          => [''],
        ];
    }

    #[DataProvider('badPasswords')]
    public function test_password_without_a_capital_fails(string $password): void
    {
        $this->assertFalse($this->runRule(new ContainsUppercaseLetter, $password));
        $this->assertSame(['validation.password.uppercase'], $this->failures);
    }

    public function test_a_non_text_password_fails(): void
    {
        $this->assertFalse($this->runRule(new ContainsUppercaseLetter, 12345678));
        $this->assertFalse($this->runRule(new ContainsUppercaseLetter, null));
        $this->assertFalse($this->runRule(new ContainsUppercaseLetter, ['Abc']));
    }

    // ── Inventory purchase quantity: whole or half only ─────────

    public static function goodQuantities(): array
    {
        return [
            'one'            => [1],
            'one and a half' => [1.5],
            'string half'    => ['2.5'],
            'many'           => [250],
            'zero'           => [0],
            'float noise'    => [1.4999999999],
            'sum noise'      => [0.1 + 0.4],
        ];
    }

    #[DataProvider('goodQuantities')]
    public function test_whole_and_half_quantities_pass(mixed $qty): void
    {
        $this->assertTrue($this->runRule(new HalfStepQuantity, $qty));
    }

    public static function badQuantities(): array
    {
        return [
            'quarter'      => [1.25],
            'tenth'        => [1.3],
            'three quarter'=> ['2.75'],
            'tiny'         => [0.01],
            'just over'    => [1.51],
        ];
    }

    #[DataProvider('badQuantities')]
    public function test_other_fractions_fail(mixed $qty): void
    {
        $this->assertFalse($this->runRule(new HalfStepQuantity, $qty));
        $this->assertSame(['validation.half_step_qty'], $this->failures);
    }

    public function test_non_numbers_are_left_to_the_numeric_rule(): void
    {
        $this->assertTrue($this->runRule(new HalfStepQuantity, 'abc'));
        $this->assertTrue($this->runRule(new HalfStepQuantity, ''));
        $this->assertTrue($this->runRule(new HalfStepQuantity, null));
    }
}
