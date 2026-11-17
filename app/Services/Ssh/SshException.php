<?php

namespace App\Services\Ssh;

use RuntimeException;

/**
 * Every SSH problem becomes this exception with a human-readable message.
 * The rest of the app catches ONE exception type and can show its message to the user,
 * instead of knowing about phpseclib's 30 exception classes.
 */
class SshException extends RuntimeException {}
