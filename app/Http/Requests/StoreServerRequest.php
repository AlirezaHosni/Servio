<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreServerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'ip_address' => [
                'required', 'string', 'max:253',
                // An IP (v4/v6) or a hostname like "web1.example.com". Strict validation matters:
                // this value will end up in SSH commands and config files later.
                function (string $attribute, mixed $value, Closure $fail) {
                    $isIp = filter_var($value, FILTER_VALIDATE_IP) !== false;
                    $isHost = filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
                        && str_contains($value, '.');

                    if (! $isIp && ! $isHost) {
                        $fail('Enter an IP address or a hostname.');
                    }
                },
                Rule::unique('servers')
                    ->where('user_id', $this->user()->id)
                    ->where('ssh_port', $this->integer('ssh_port', 22)),
            ],
            'ssh_port' => ['required', 'integer', 'between:1,65535'],
            // Linux usernames: lowercase letter or _, then letters/digits/_/-, max 32 chars.
            'ssh_user' => ['required', 'string', 'max:32', 'regex:/^[a-z_][a-z0-9_-]*$/'],
            'ssh_key_id' => [
                'required', 'integer',
                // Must be one of MY keys: otherwise I could pass another user's key ID.
                Rule::exists('ssh_keys', 'id')->where('user_id', $this->user()->id),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'ip_address.unique' => 'You already added a server with this address and port.',
            'ssh_user.regex' => 'Not a valid Linux username.',
        ];
    }
}
