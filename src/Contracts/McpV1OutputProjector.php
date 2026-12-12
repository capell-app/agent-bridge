<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Contracts;

/**
 * Turns a package read capability's raw result data into the fields an MCP v1
 * client may see. Anything the projector does not return never leaves the site.
 */
interface McpV1OutputProjector
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function project(array $data): array;
}
