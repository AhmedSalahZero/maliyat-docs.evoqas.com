<?php

namespace App\Support\Imports;

use App\Models\Company;
use App\Models\User;
use App\Rules\UniqueNameInCompany;
use App\Support\NameNormalizer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — EntityImporter
//  Location: app/Support/Imports/EntityImporter.php
//
//  What one settings list needs for an Excel import: its columns,
//  the validation rules, how a row is tidied before it is checked,
//  and how it is saved.
//
//  The rules come from the list's own Store*Request, so the limits
//  (lengths, allowed types, quantity range) have one source. The one
//  rule taken out is UniqueNameInCompany: it loads every name of the
//  company for each row it checks. ProcessImportJob checks names
//  against the company once for the whole file instead, and also
//  inside the file itself.
// ══════════════════════════════════════════════════════════════════
abstract class EntityImporter
{
    /** @return class-string<Model> */
    abstract public function modelClass(): string;

    /** @return class-string<FormRequest> */
    abstract protected function formRequestClass(): string;

    /** @return list<ImportColumn> */
    abstract public function columns(Company $company): array;

    /** Translation key of the message for a name already in use. */
    abstract public function duplicateMessageKey(): string;

    /**
     * Names the app creates by itself later (the cash customer on the
     * first cash sale, for example). Taking one in an import would
     * leave the company with two rows of that name.
     *
     * @return list<string>
     */
    public function reservedNames(): array
    {
        return [];
    }

    /**
     * What makes two rows the same entry: the name, compared the way
     * NameNormalizer compares names.
     *
     * @param  array<string, mixed>  $row  a prepared row
     */
    public function rowKey(array $row): string
    {
        return NameNormalizer::key($row['name'] ?? null);
    }

    /**
     * The keys of every row the company already has in this list.
     *
     * @return array<string, true>
     */
    public function takenKeys(int $companyId): array
    {
        return ($this->modelClass())::query()
            ->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->pluck('name')
            ->mapWithKeys(fn ($name) => [$this->rowKey(['name' => $name]) => true])
            ->all();
    }

    /**
     * @return array<string, true>
     */
    public function reservedKeys(): array
    {
        return collect($this->reservedNames())
            ->mapWithKeys(fn ($name) => [NameNormalizer::key($name) => true])
            ->all();
    }

    /**
     * Validation messages for the dropdown columns: the allowed
     * values, in the uploader's language.
     *
     * @return array<string, string>
     */
    public function messages(Company $company): array
    {
        $messages = [];

        foreach ($this->columns($company) as $column) {
            if ($column->options) {
                $labels = array_map(fn ($value) => $column->optionLabel($value), array_keys($column->options));
                $messages["{$column->key}.in"] = __('imports.errors.pick_option', ['options' => implode(' / ', $labels)]);
            }
        }

        return $messages;
    }

    public function rules(User $user, Company $company): array
    {
        $request = new ($this->formRequestClass());
        $request->setUserResolver(fn () => $user);

        $keys = array_map(fn (ImportColumn $column) => $column->key, $this->columns($company));

        return collect($request->rules())
            ->only($keys)
            ->map(fn ($rules) => array_values(array_filter(
                is_array($rules) ? $rules : explode('|', $rules),
                fn ($rule) => ! $rule instanceof UniqueNameInCompany,
            )))
            ->all();
    }

    /**
     * Turn the cells of one row into the values to validate and save.
     *
     * @param  array<string, ?string>  $cells  column key => cell text
     * @return array<string, mixed>
     */
    public function prepare(array $cells, Company $company): array
    {
        $row = [];

        foreach ($this->columns($company) as $column) {
            $value = $cells[$column->key] ?? null;

            if ($column->options && $value !== null) {
                $value = $this->optionValue($column, $value);
            }

            $row[$column->key] = $value;
        }

        $name = NameNormalizer::clean($row['name'] ?? null);
        $row['name'] = $name === '' ? null : $name;

        return $row;
    }

    /**
     * @param  array<string, mixed>  $row  a prepared, validated row
     */
    public function persist(array $row, int $companyId): Model
    {
        return ($this->modelClass())::query()->create(['company_id' => $companyId] + $row);
    }

    /**
     * The stored value for a dropdown cell: the value itself, or its
     * label in either language. Anything else is returned as typed so
     * the "in" rule reports it.
     */
    protected function optionValue(ImportColumn $column, string $cell): string
    {
        $typed = HeaderKey::of($cell);

        foreach (array_keys($column->options) as $value) {
            $accepted = [$value, $column->optionLabel($value, 'en'), $column->optionLabel($value, 'ar')];

            foreach ($accepted as $text) {
                if (HeaderKey::of($text) === $typed) {
                    return $value;
                }
            }
        }

        return $cell;
    }
}
