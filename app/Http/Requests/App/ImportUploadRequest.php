<?php

namespace App\Http\Requests\App;

use Illuminate\Foundation\Http\FormRequest;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — ImportUploadRequest
//  Location: app/Http/Requests/App/ImportUploadRequest.php
//  Used by App\Http\Controllers\App\ImportController::store()
//
//  Excel files only. CSV is left out on purpose: Excel's default
//  "CSV" save writes Arabic in a Windows code page, so names would
//  arrive garbled while still passing every check.
// ══════════════════════════════════════════════════════════════════
class ImportUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->company_id;
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'extensions:xlsx,xls', 'max:5120'],
        ];
    }

    public function attributes(): array
    {
        return ['file' => __('imports.file')];
    }
}
