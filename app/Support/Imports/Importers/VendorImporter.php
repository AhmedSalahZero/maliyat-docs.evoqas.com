<?php

namespace App\Support\Imports\Importers;

use App\Http\Requests\App\StoreVendorRequest;
use App\Models\Company;
use App\Models\Vendor;
use App\Support\Imports\EntityImporter;
use App\Support\Imports\ImportColumn;

class VendorImporter extends EntityImporter
{
    public function modelClass(): string
    {
        return Vendor::class;
    }

    protected function formRequestClass(): string
    {
        return StoreVendorRequest::class;
    }

    public function columns(Company $company): array
    {
        return [
            new ImportColumn('name', required: true),
            new ImportColumn('type', required: true, options: [
                'vendor'   => 'imports.options.vendor',
                'employee' => 'imports.options.employee',
            ]),
        ];
    }

    public function duplicateMessageKey(): string
    {
        return 'errors.duplicate_vendor';
    }

    /** Vendor::cashVendor() and OpeningBalanceService::SYSTEM_VENDOR_NAME */
    public function reservedNames(): array
    {
        return ['Cash Vendor', 'Opening Balance'];
    }
}
