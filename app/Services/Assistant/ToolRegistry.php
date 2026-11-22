<?php

namespace App\Services\Assistant;

use App\Services\Assistant\Tools\CreateSiteTool;
use App\Services\Assistant\Tools\DeleteSiteTool;
use App\Services\Assistant\Tools\DeploySiteTool;
use App\Services\Assistant\Tools\GetSiteVersionsTool;
use App\Services\Assistant\Tools\GetTaskOutputTool;
use App\Services\Assistant\Tools\IssueCertificateTool;
use App\Services\Assistant\Tools\ListServersTool;
use App\Services\Assistant\Tools\ListSitesTool;
use App\Services\Assistant\Tools\ProvisionServerTool;
use App\Services\Assistant\Tools\RunCommandTool;
use App\Services\Assistant\Tools\Tool;

/**
 * The list of tools Claude may use. Adding a tool = write the class and add it here.
 *
 * Step 4 features each became a specific tool (part E): the button and the tool call the same
 * ServerActions method, and the approval card can say exactly what will happen ("Delete site
 * shop.example.com") instead of showing a script. run_command stays as the escape hatch.
 *
 * The ORDER and TEXT of the definitions must stay stable between requests: they're part of
 * the cached prompt prefix, and any change invalidates the cache.
 */
final class ToolRegistry
{
    /** @var array<string, Tool> */
    private array $tools = [];

    public function __construct(
        ListServersTool $listServers,
        GetTaskOutputTool $getTaskOutput,
        RunCommandTool $runCommand,
        ListSitesTool $listSites,
        GetSiteVersionsTool $getSiteVersions,
        ProvisionServerTool $provisionServer,
        CreateSiteTool $createSite,
        DeploySiteTool $deploySite,
        IssueCertificateTool $issueCertificate,
        DeleteSiteTool $deleteSite,
    ) {
        foreach (func_get_args() as $tool) {
            $this->tools[$tool->name()] = $tool;
        }
    }

    /** @return list<array<string, mixed>> */
    public function definitions(): array
    {
        return array_values(array_map(fn (Tool $tool) => $tool->definition(), $this->tools));
    }

    public function find(string $name): ?Tool
    {
        return $this->tools[$name] ?? null;
    }

    /** @return array<string, Tool> */
    public function all(): array
    {
        return $this->tools;
    }
}
