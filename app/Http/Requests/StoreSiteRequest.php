<?php

namespace App\Http\Requests;

use App\Recipes\CreateSite;
use App\Rules\Domain;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSiteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('server'));
    }

    /** Normalize before validating: "  Example.COM " → "example.com", " /public/ " → "public". */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'domain' => strtolower(trim((string) $this->input('domain'))),
            'web_directory' => trim(trim((string) $this->input('web_directory', 'public')), '/') ?: 'public',
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'domain' => [
                'required', 'string', new Domain,
                // The DB has a unique index too (the real guard against two requests at once);
                // this gives a friendly message in the normal case.
                Rule::unique('sites')->where('server_id', $this->route('server')->id),
            ],
            'web_directory' => ['required', 'string', 'max:100', 'regex:'.CreateSite::WEB_DIRECTORY_PATTERN],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'domain.unique' => 'This server already has a site with this domain.',
            'web_directory.regex' => 'Use a folder inside the site, like public or dist/public (no .. or spaces).',
        ];
    }
}
