<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** A message to the assistant (a new chat, or the next message in one). */
class SendMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        // New chat: any logged-in user. Existing chat: only its owner.
        $conversation = $this->route('conversation');

        return $conversation === null || $this->user()->can('update', $conversation);
    }

    public function rules(): array
    {
        // A cap keeps one paste from costing a fortune (every later round re-sends it).
        return ['message' => ['required', 'string', 'max:20000']];
    }
}
