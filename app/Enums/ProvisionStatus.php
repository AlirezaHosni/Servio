<?php

namespace App\Enums;

/**
 * servers.provision_status:   (null) → provisioning → provisioned | failed
 *
 * Separate from ServerStatus on purpose: "can we connect?" and "is the software
 * installed?" are different questions. A provisioned server can be unreachable today.
 */
enum ProvisionStatus: string
{
    case Provisioning = 'provisioning'; // the provisioning task is queued or running
    case Provisioned = 'provisioned';   // the last run finished with exit code 0
    case Failed = 'failed';             // the last run failed or timed out (see its task log)
}
