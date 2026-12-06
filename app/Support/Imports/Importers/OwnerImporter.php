<?php

namespace App\Support\Imports\Importers;

use App\Http\Requests\App\StoreOwnerRequest;
use App\Models\Company;
use App\Models\Owner;
use App\Support\Imports\EntityImporter;
use App\Support\Imports\ImportColumn;

class OwnerImporter extends EntityImporter
{
    public function modelClass(): string
    {
        return Owner::class;
    }

    protected function formRequestClass(): string
    {
        return StoreOwnerRequest::class;
    }

    public function columns(Company $company): array
    {
        return [new ImportColumn('name', required: true)];
    }

    public function duplicateMessageKey(): string
    {
        return 'imports.errors.duplicate_owner';
    }
}
