<?php

namespace App\Enums;

/**
 * deployments.status:   running → finished | failed
 */
enum DeploymentStatus: string
{
    case Running = 'running';   // the deploy task is queued or running
    case Finished = 'finished'; // code updated and the deploy script exited 0
    case Failed = 'failed';     // something failed (see the task log); the site keeps running
}
