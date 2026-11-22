<?php

namespace App\Services\Actions;

use RuntimeException;

/**
 * An action can't start right now, for a reason a person (or Claude) can act on:
 * "Test the connection first", "A task is already running for this site", …
 *
 * The message is shown as-is: in a flash message for the UI, in the tool result for Claude.
 */
final class ActionRefused extends RuntimeException {}
