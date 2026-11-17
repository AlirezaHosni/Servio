<?php

namespace App\Policies;

use App\Models\SshKey;
use App\Models\User;

class SshKeyPolicy
{
    public function delete(User $user, SshKey $sshKey): bool
    {
        return $sshKey->user_id === $user->id;
    }
}
