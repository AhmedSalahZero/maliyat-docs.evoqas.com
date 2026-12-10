<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// ══════════════════════════════════════════════════════════════════
//  "Units inside" on an item (qty_per_uom).
//
//  An EMPTY box quietly means 1 (one unit per pack). A typed 0 or a
//  negative number is a mistake and must be refused with an error —
//  it used to be silently turned into 1, which hid the typo.
// ══════════════════════════════════════════════════════════════════
class ItemUnitsInsideTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->companyAdmin(Company::factory()->create())->create(['language' => 'en']);
    }

    private function create(array $extra = [])
    {
        return $this->actingAs($this->admin)->post(route('app.items.store'), array_merge([
            'name' => 'Test item '.uniqid(),
        ], $extra));
    }

    public function test_an_empty_box_quietly_means_one(): void
    {
        foreach ([null, ''] as $empty) {
            $name = 'Empty '.uniqid();
            $this->create(['name' => $name, 'qty_per_uom' => $empty])->assertSessionHasNoErrors();

            $this->assertEquals(1, Item::where('name', $name)->firstOrFail()->qty_per_uom);
        }
    }

    public function test_zero_and_negative_numbers_are_refused_on_a_new_item(): void
    {
        foreach ([0, '0', -1, '-5', 0.001] as $bad) {
            $name = 'Bad '.uniqid();
            $this->create(['name' => $name, 'qty_per_uom' => $bad])->assertSessionHasErrors('qty_per_uom');

            $this->assertDatabaseMissing('items', ['name' => $name]);
        }
    }

    public function test_a_real_number_is_kept(): void
    {
        $name = 'Carton '.uniqid();
        $this->create(['name' => $name, 'qty_per_uom' => 12])->assertSessionHasNoErrors();

        $this->assertEquals(12, Item::where('name', $name)->firstOrFail()->qty_per_uom);
    }

    public function test_zero_and_negative_numbers_are_refused_when_editing_an_item(): void
    {
        $name = 'Edit '.uniqid();
        $this->create(['name' => $name, 'qty_per_uom' => 6]);
        $item = Item::where('name', $name)->firstOrFail();

        foreach ([0, '0', -2] as $bad) {
            $this->actingAs($this->admin)
                ->patch(route('app.items.update', $item), ['name' => $name, 'qty_per_uom' => $bad])
                ->assertSessionHasErrors('qty_per_uom');
        }

        $this->assertEquals(6, $item->fresh()->qty_per_uom);
    }
}
