<?php

namespace App\Services\Assistant;

use RuntimeException;

/** The user sent a message while Claude is still working (or waiting for an approval). */
class ConversationBusyException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The assistant is still working on this conversation. Wait for it, or approve or reject the pending command.');
    }
}
