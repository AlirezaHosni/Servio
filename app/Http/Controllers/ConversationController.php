<?php

namespace App\Http\Controllers;

use App\Enums\ConversationStatus;
use App\Http\Requests\SendMessageRequest;
use App\Models\Conversation;
use App\Services\Assistant\ConversationLoop;
use App\Services\Assistant\ConversationPresenter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The assistant's pages: the list of chats, one chat, start a chat, delete a chat.
 */
class ConversationController extends Controller
{
    public function __construct(private readonly ConversationPresenter $presenter) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Assistant/Index', [
            'conversations' => $request->user()->conversations()
                ->latest('updated_at')
                ->limit(50)
                ->get()
                ->map(fn (Conversation $conversation) => $this->presenter->conversation($conversation)),
        ]);
    }

    /** First message = a new conversation. */
    public function store(SendMessageRequest $request, ConversationLoop $loop): RedirectResponse
    {
        $conversation = $request->user()->conversations()->create();

        $loop->sendUserMessage($conversation, $request->validated('message'));

        return redirect()->route('assistant.show', $conversation);
    }

    public function show(Conversation $conversation): Response
    {
        Gate::authorize('view', $conversation);

        // Closures: a poll that asks `only: ['conversation', 'items']` skips nothing it needs,
        // and nothing else is computed.
        return Inertia::render('Assistant/Show', [
            'conversation' => fn () => $this->presenter->conversation($conversation->refresh()),
            'items' => fn () => $this->presenter->items($conversation),
        ]);
    }

    public function destroy(Conversation $conversation): RedirectResponse
    {
        Gate::authorize('delete', $conversation);

        // A job is calling Claude right now and would write into a deleted conversation.
        // (Waiting for approval is fine: the pending commands just disappear with it.)
        if ($conversation->status === ConversationStatus::Thinking) {
            Inertia::flash('error', 'The assistant is working on this conversation. Delete it when it has finished.');

            return back();
        }

        $conversation->delete();
        Inertia::flash('success', 'Conversation deleted.');

        return redirect()->route('assistant.index');
    }
}
