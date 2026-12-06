<?php

namespace App\Support\Imports\Importers;

use App\Http\Requests\App\StoreCategoryRequest;
use App\Models\Category;
use App\Models\Company;
use App\Support\Imports\EntityImporter;
use App\Support\Imports\ImportColumn;
use App\Support\NameNormalizer;
use Illuminate\Database\Eloquent\Model;

/**
 * Expense and equipment categories (the second list on the items
 * tab). A name may be used once per kind: the starter list already
 * has "Other" as both an expense and an equipment category.
 */
class CategoryImporter extends EntityImporter
{
    public function modelClass(): string
    {
        return Category::class;
    }

    protected function formRequestClass(): string
    {
        return StoreCategoryRequest::class;
    }

    public function columns(Company $company): array
    {
        return [
            new ImportColumn('name', required: true),
            new ImportColumn('kind', required: true, options: [
                'expense'   => 'imports.options.expense',
                'equipment' => 'imports.options.equipment',
            ]),
        ];
    }

    public function duplicateMessageKey(): string
    {
        return 'imports.errors.duplicate_category';
    }

    public function rowKey(array $row): string
    {
        return ($row['kind'] ?? '').'|'.NameNormalizer::key($row['name'] ?? null);
    }

    public function takenKeys(int $companyId): array
    {
        return Category::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->get(['name', 'kind'])
            ->mapWithKeys(fn (Category $category) => [$this->rowKey($category->only('name', 'kind')) => true])
            ->all();
    }

    /**
     * Same as CategoryController::store: an equipment category the
     * user adds gets the default useful life for depreciation.
     */
    public function persist(array $row, int $companyId): Model
    {
        if ($row['kind'] === 'equipment') {
            $row['default_useful_life_years'] = Category::DEFAULT_EQUIPMENT_USEFUL_LIFE_YEARS;
        }

        return parent::persist($row, $companyId);
    }
}
