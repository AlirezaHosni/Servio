<?php

namespace App\Http\Requests;

use App\Services\Ssh\SshException;
use App\Services\Ssh\SshKeyParser;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreSshKeyRequest extends FormRequest
{
    /** @var array{private_key: string, public_key: string, fingerprint: string}|null filled by after() */
    public ?array $parsedKey = null;

    public function authorize(): bool
    {
        return true; // any logged-in user may add their own keys (route has `auth`)
    }

    public function rules(): array
    {
        return [
            'name' => [
                'required', 'string', 'max:100',
                // Unique per user, not globally: two users may both have a key called "laptop".
                Rule::unique('ssh_keys')->where('user_id', $this->user()->id),
            ],
            'private_key' => ['required', 'string', 'max:20000'],
            'passphrase' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * Runs after rules() pass: the "expensive" check (actually parsing the key).
     * Errors added here show up under the field in the Vue form like any other error.
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                try {
                    $this->parsedKey = app(SshKeyParser::class)->parse(
                        $this->input('private_key'),
                        $this->input('passphrase'),
                    );
                } catch (SshException $e) {
                    $field = str_contains($e->getMessage(), 'passphrase') ? 'passphrase' : 'private_key';
                    $validator->errors()->add($field, $e->getMessage());
                }
            },
        ];
    }
}
