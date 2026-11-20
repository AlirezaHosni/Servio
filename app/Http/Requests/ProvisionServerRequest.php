<?php

namespace App\Http\Requests;

use App\Recipes\ProvisionServer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProvisionServerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('server'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // The same allow-list the recipe enforces: a nice error here, a hard stop there.
            'php_version' => ['required', 'string', Rule::in(ProvisionServer::PHP_VERSIONS)],
        ];
    }
}
