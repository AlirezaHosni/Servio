<?php

namespace App\Http\Controllers;

use App\Http\Requests\SendMessageRequest;
use App\Models\Conversation;
use App\Services\Assistant\ConversationBusyException;
use App\Services\Assistant\ConversationLoop;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/** POST /assistant/{conversation}/messages: the next message in a chat. */
class ConversationMessageController extends Controller
{
    public function __invoke(SendMessageRequest $request, Conversation $conversation, ConversationLoop $loop): RedirectResponse
    {
        try {
            $loop->sendUserMessage($conversation, $request->validated('message'));
        } catch (ConversationBusyException $e) {
            Inertia::flash('error', $e->getMessage());
        }

        return back();
    }
}
