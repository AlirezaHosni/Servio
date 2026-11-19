<?php

namespace App\Policies;

use App\Models\Conversation;
use App\Models\User;

/**
 * A conversation belongs to the person who started it, like servers and SSH keys.
 *
 * `update` also covers approving or rejecting its commands: only the owner decides what
 * runs on THEIR servers. A teammate can't approve someone else's command (decided with
 * the team on 2026-11-19; changing it later = changing this one file).
 */
class ConversationPolicy
{
    public function view(User $user, Conversation $conversation): bool
    {
        return $conversation->user_id === $user->id;
    }

    public function update(User $user, Conversation $conversation): bool
    {
        return $conversation->user_id === $user->id;
    }

    public function delete(User $user, Conversation $conversation): bool
    {
        return $conversation->user_id === $user->id;
    }
}
