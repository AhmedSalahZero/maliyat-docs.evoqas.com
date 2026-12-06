<?php

namespace App\Support\Imports\Importers;

use App\Http\Requests\App\StoreCustomerRequest;
use App\Models\Company;
use App\Models\Customer;
use App\Support\Imports\EntityImporter;
use App\Support\Imports\ImportColumn;

class CustomerImporter extends EntityImporter
{
    public function modelClass(): string
    {
        return Customer::class;
    }

    protected function formRequestClass(): string
    {
        return StoreCustomerRequest::class;
    }

    public function columns(Company $company): array
    {
        return [
            new ImportColumn('name', required: true),
            new ImportColumn('phone'),
        ];
    }

    public function duplicateMessageKey(): string
    {
        return 'errors.duplicate_customer';
    }

    /** Customer::cashCustomer() */
    public function reservedNames(): array
    {
        return ['Cash Customer'];
    }
}
