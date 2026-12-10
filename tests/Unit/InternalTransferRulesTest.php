<?php

namespace Tests\Unit;

use App\Models\Account;
use App\Models\InternalTransfer;
use PHPUnit\Framework\TestCase;

/**
 * Moving money between the cash box, bank and wallet: every direction must
 * exist, must leave one place and enter a different one, and must be named
 * in plain words on screen.
 */
class InternalTransferRulesTest extends TestCase
{
    public function test_there_are_exactly_six_directions(): void
    {
        $this->assertSame(
            ['bank_to_cash', 'cash_to_bank', 'bank_to_wallet', 'wallet_to_bank', 'cash_to_wallet', 'wallet_to_cash'],
            array_keys(InternalTransfer::TYPES)
        );
    }

    public function test_every_direction_leaves_one_place_and_enters_another(): void
    {
        foreach (InternalTransfer::TYPES as $type => [$from, $to]) {
            $this->assertNotSame($from, $to, "{$type} moves money to the same place");
        }
    }

    public function test_only_cash_bank_and_wallet_are_involved(): void
    {
        $allowed = [Account::CASH, Account::BANK, Account::WALLET];

        foreach (InternalTransfer::TYPES as $type => $pair) {
            $this->assertCount(2, $pair);
            $this->assertContains($pair[0], $allowed, "{$type}: bad source");
            $this->assertContains($pair[1], $allowed, "{$type}: bad destination");
        }
    }

    public function test_all_six_pairings_between_the_three_places_are_covered(): void
    {
        $pairs = array_values(InternalTransfer::TYPES);
        $places = [Account::CASH, Account::BANK, Account::WALLET];

        foreach ($places as $a) {
            foreach ($places as $b) {
                if ($a === $b) {
                    continue;
                }
                $this->assertContains([$a, $b], $pairs, "No direction for {$a} to {$b}");
            }
        }
    }

    public function test_names_match_the_accounts(): void
    {
        $word = [Account::CASH => 'cash', Account::BANK => 'bank', Account::WALLET => 'wallet'];

        foreach (InternalTransfer::TYPES as $type => [$from, $to]) {
            $this->assertSame($word[$from].'_to_'.$word[$to], $type);
        }
    }

    public function test_accounts_for_returns_from_then_to(): void
    {
        $this->assertSame([Account::BANK, Account::CASH], InternalTransfer::accountsFor('bank_to_cash'));
        $this->assertSame([Account::WALLET, Account::BANK], InternalTransfer::accountsFor('wallet_to_bank'));
    }

    public function test_an_unknown_direction_is_an_error_not_a_silent_default(): void
    {
        // PHP reports a missing array key as a warning; PHPUnit/Laravel turn it into an exception.
        set_error_handler(function (int $no, string $msg) {
            throw new \ErrorException($msg, 0, $no);
        });

        try {
            InternalTransfer::accountsFor('cash_to_moon');
            $this->assertTrue(false, 'An unknown transfer type was accepted');
        } catch (\ErrorException $e) {
            $this->assertStringContainsString('cash_to_moon', $e->getMessage());
        } finally {
            restore_error_handler();
        }
    }

    public function test_each_place_has_its_own_screen_label(): void
    {
        $this->assertSame('transfer_place_cash', InternalTransfer::accountLabelKey(Account::CASH));
        $this->assertSame('transfer_place_bank', InternalTransfer::accountLabelKey(Account::BANK));
        $this->assertSame('transfer_place_wallet', InternalTransfer::accountLabelKey(Account::WALLET));
    }

    public function test_unknown_account_falls_back_to_bank_label(): void
    {
        $this->assertSame('transfer_place_bank', InternalTransfer::accountLabelKey('9999'));
    }

    public function test_the_money_accounts_have_the_agreed_codes(): void
    {
        $this->assertSame('1000', Account::CASH);
        $this->assertSame('1010', Account::BANK);
        $this->assertSame('1020', Account::WALLET);
    }

    public function test_every_standard_account_code_is_unique(): void
    {
        $codes = array_filter(
            (new \ReflectionClass(Account::class))->getConstants(),
            fn ($v, $k) => is_string($v) && preg_match('/^\d{4}$/', $v) && $k !== 'STANDARD_CODES',
            ARRAY_FILTER_USE_BOTH
        );

        $this->assertSame(count($codes), count(array_unique($codes)), 'Two accounts share the same code');
    }
}
