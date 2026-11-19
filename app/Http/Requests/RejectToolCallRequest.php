<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Reject a command, optionally saying why (Claude reads the note and adapts). */
class RejectToolCallRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('conversation'));
    }

    public function rules(): array
    {
        return ['note' => ['nullable', 'string', 'max:1000']];
    }
}
