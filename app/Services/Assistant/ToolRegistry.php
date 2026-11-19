<?php

namespace App\Services\Assistant;

use App\Services\Assistant\Tools\GetTaskOutputTool;
use App\Services\Assistant\Tools\ListServersTool;
use App\Services\Assistant\Tools\RunCommandTool;
use App\Services\Assistant\Tools\Tool;

/**
 * The list of tools Claude may use. Adding a tool later (create_site, deploy_site…) = write
 * the class and add it here.
 *
 * The ORDER and TEXT of the definitions must stay stable between requests: they're part of
 * the cached prompt prefix, and any change invalidates the cache.
 */
final class ToolRegistry
{
    /** @var array<string, Tool> */
    private array $tools = [];

    public function __construct(ListServersTool $listServers, GetTaskOutputTool $getTaskOutput, RunCommandTool $runCommand)
    {
        foreach ([$listServers, $getTaskOutput, $runCommand] as $tool) {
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
}
