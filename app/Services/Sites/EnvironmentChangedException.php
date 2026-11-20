<?php

namespace App\Services\Sites;

use RuntimeException;

/**
 * The .env on the server changed after the editor loaded it (someone else saved, or it was
 * edited by hand). Saving would silently overwrite their change, so we refuse instead.
 */
class EnvironmentChangedException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The .env file changed on the server since you opened it. Reload it to see the current version, then make your change again.');
    }
}
