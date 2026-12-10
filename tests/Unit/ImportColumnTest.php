<?php

namespace Tests\Unit;

use App\Support\Imports\ImportColumn;
use PHPUnit\Framework\TestCase;

class ImportColumnTest extends TestCase
{
    public function test_defaults_are_optional_free_text(): void
    {
        $c = new ImportColumn('name');

        $this->assertSame('name', $c->key);
        $this->assertFalse($c->required);
        $this->assertSame([], $c->options);
        $this->assertFalse($c->numeric);
        $this->assertTrue($c->isText());
    }

    public function test_a_number_column_is_not_text(): void
    {
        $this->assertFalse((new ImportColumn('amount', true, [], true))->isText());
    }

    public function test_a_pick_from_a_list_column_is_not_text(): void
    {
        $this->assertFalse((new ImportColumn('type', false, ['cash' => 'Cash']))->isText());
    }

    public function test_a_required_text_column_is_still_text(): void
    {
        $c = new ImportColumn('name', true);

        $this->assertTrue($c->required);
        $this->assertTrue($c->isText());
    }
}
