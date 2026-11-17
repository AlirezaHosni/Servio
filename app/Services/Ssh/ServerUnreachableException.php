<?php

namespace App\Services\Ssh;

/**
 * We couldn't even talk to the SSH server: TCP connect failed or timed out, or no SSH
 * banner arrived. Often TEMPORARY (a VPN tunnel warming up, a network blip), so
 * ServerConnector retries these once.
 *
 * Everything else stays a plain SshException and is NOT retried: a rejected key or a
 * changed host key won't fix itself, and retrying would only hide the real problem.
 */
class ServerUnreachableException extends SshException {}
