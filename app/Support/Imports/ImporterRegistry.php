<?php

namespace App\Support\Imports;

use App\Support\Imports\Importers\CategoryImporter;
use App\Support\Imports\Importers\CustomerImporter;
use App\Support\Imports\Importers\ItemImporter;
use App\Support\Imports\Importers\OwnerImporter;
use App\Support\Imports\Importers\VendorImporter;

/**
 * The settings lists that can be imported from Excel, by the name
 * used in the URL. Opening balances are left out on purpose: they
 * post journal entries and are handled by OpeningBalanceService.
 */
final class ImporterRegistry
{
    private const IMPORTERS = [
        'customers' => CustomerImporter::class,
        'vendors'   => VendorImporter::class,
        'owners'    => OwnerImporter::class,
        'items'      => ItemImporter::class,
        'categories' => CategoryImporter::class,
    ];

    public function has(string $entity): bool
    {
        return isset(self::IMPORTERS[$entity]);
    }

    public function get(string $entity): EntityImporter
    {
        return app(self::IMPORTERS[$entity]);
    }
}
