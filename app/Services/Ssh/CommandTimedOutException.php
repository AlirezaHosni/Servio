<?php

namespace App\Services\Ssh;

/** The command was still running when its time limit ran out, so we stopped waiting. */
class CommandTimedOutException extends SshException {}
