<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Contracts;

use Capell\AgentBridge\Data\McpV1ReadDefinitionData;

/**
 * Lets a package add one read-only capability to the MCP v1 personal-key allowlist.
 *
 * Tag the implementation with this interface's class name. Agent Bridge refuses,
 * at boot, any definition that is not read risk, uses a scope outside
 * `capell.*.read`, reuses a built-in key or action, or shares its action with a
 * capability that writes.
 */
interface McpV1ReadCapabilityContributor
{
    public function definition(): McpV1ReadDefinitionData;
}
