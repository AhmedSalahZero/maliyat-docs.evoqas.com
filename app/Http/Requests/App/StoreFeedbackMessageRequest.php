<?php

namespace App\Http\Requests\App;

use Illuminate\Foundation\Http\FormRequest;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — StoreFeedbackMessageRequest
//  Location: app/Http/Requests/App/StoreFeedbackMessageRequest.php
//
//  The email is NOT accepted from the form: it is always the signed-in
//  user's own, so nobody can send a message in somebody else's name.
// ══════════════════════════════════════════════════════════════════
class StoreFeedbackMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->company_id;
    }

    public function rules(): array
    {
        return [
            // Digits, spaces, + - ( ) only; optional.
            'mobile'  => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\-\s()]{6,30}$/'],
            'message' => ['required', 'string', 'min:5', 'max:2000'],
        ];
    }
}
