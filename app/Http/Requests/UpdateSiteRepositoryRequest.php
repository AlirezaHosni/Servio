<?php

namespace App\Http\Requests;

use App\Recipes\DeploySite;
use Illuminate\Foundation\Http\FormRequest;

class UpdateSiteRepositoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('server'));
    }

    /** Trim; an empty deploy script, or one identical to the default, means "use the default". */
    protected function prepareForValidation(): void
    {
        $script = rtrim(str_replace(["\r\n", "\r"], "\n", (string) $this->input('deploy_script')));

        $this->merge([
            'repository' => trim((string) $this->input('repository')),
            'branch' => trim((string) $this->input('branch')) ?: 'main',
            'deploy_script' => $script === '' || $script === DeploySite::DEFAULT_SCRIPT ? null : $script,
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'repository' => ['required', 'string', 'max:255', 'regex:'.DeploySite::REPOSITORY_PATTERN],
            'branch' => ['required', 'string', 'max:100', 'regex:'.DeploySite::BRANCH_PATTERN],
            'deploy_script' => ['nullable', 'string', 'max:20000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'repository.regex' => 'Use an SSH URL like git@github.com:owner/repo.git (or https://… for a public repository).',
            'branch.regex' => 'Enter a branch name like main or release/2026 (no spaces or "..").',
        ];
    }
}
