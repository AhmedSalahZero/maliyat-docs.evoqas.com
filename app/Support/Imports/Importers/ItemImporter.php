<?php

namespace App\Support\Imports\Importers;

use App\Http\Requests\App\StoreItemRequest;
use App\Models\Company;
use App\Models\Item;
use App\Support\Imports\EntityImporter;
use App\Support\Imports\ImportColumn;

// ══════════════════════════════════════════════════════════════════
//  Items. The Type column exists only for a company with Production
//  on, the same as the Type picker on the Items screen
//  (Lookups/Index.vue). For any other company every item is
//  trading: raw materials and products could never be bought or
//  made there, and the screen would not show their type to fix it.
// ══════════════════════════════════════════════════════════════════
class ItemImporter extends EntityImporter
{
    public function modelClass(): string
    {
        return Item::class;
    }

    protected function formRequestClass(): string
    {
        return StoreItemRequest::class;
    }

    public function columns(Company $company): array
    {
        $columns = [new ImportColumn('name', required: true)];

        if ($company->hasBusinessType('production')) {
            $columns[] = new ImportColumn('type', options: [
                'trading'      => 'imports.options.trading',
                'raw_material' => 'imports.options.raw_material',
                'product'      => 'imports.options.product',
            ]);
        }

        $columns[] = new ImportColumn('uom');
        $columns[] = new ImportColumn('qty_per_uom', numeric: true);
        $columns[] = new ImportColumn('base_unit_name');

        return $columns;
    }

    public function duplicateMessageKey(): string
    {
        return 'imports.errors.duplicate_item';
    }

    /**
     * Blank cells get the same defaults as the add form
     * (StoreItemRequest::prepareForValidation).
     */
    public function prepare(array $cells, Company $company): array
    {
        $row = parent::prepare($cells, $company);

        return array_merge($row, [
            'type'           => ($row['type'] ?? null) ?: 'trading',
            'uom'            => ($row['uom'] ?? null) ?: 'Carton',
            'qty_per_uom'    => ($row['qty_per_uom'] ?? null) ?: 1,
            'base_unit_name' => ($row['base_unit_name'] ?? null) ?: 'unit',
        ]);
    }
}
