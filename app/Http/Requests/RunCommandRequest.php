<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RunCommandRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Running anything as root = the same power as changing the server.
        return $this->user()->can('update', $this->route('server'));
    }

    public function rules(): array
    {
        return [
            // No filtering of WHAT can be run (see "Command Allowlists vs Layered Protection"):
            // the protection is who may do it (authorize above) + every run is recorded.
            'command' => ['required', 'string', 'max:65535'],
        ];
    }
}
