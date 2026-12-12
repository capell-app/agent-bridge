<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Support;

use Capell\AgentBridge\Contracts\McpV1ReadCapabilityContributor;
use Capell\AgentBridge\Data\McpV1ReadDefinitionData;
use InvalidArgumentException;

/**
 * Read capabilities packages have added to the MCP v1 personal-key allowlist.
 * Tagged contributors are the only way in, and every definition passes the
 * policy's checks before it is kept.
 */
final class AgentBridgeMcpV1ReadCapabilities
{
    /** @var array<string, McpV1ReadDefinitionData> */
    private array $definitions = [];

    /**
     * Registers the tagged contributors once the capability registry is full.
     * A read executes without confirmation, so a definition whose action any
     * capability that is not read risk also runs is refused before it is kept.
     */
    /** @param iterable<mixed> $contributors */
    public function registerContributors(iterable $contributors, CapellAgentBridgeCapabilityRegistry $capabilities): void
    {
        $policy = new AgentBridgeMcpV1Policy;

        foreach ($contributors as $contributor) {
            throw_unless(
                $contributor instanceof McpV1ReadCapabilityContributor,
                InvalidArgumentException::class,
                sprintf('MCP v1 read contributors must implement [%s].', McpV1ReadCapabilityContributor::class),
            );

            $definition = $contributor->definition();
            $policy->assertContributable($definition, array_keys($this->definitions));
            $writer = $policy->nonReadCapabilityUsingAction($capabilities, $definition->action);

            throw_if(
                $writer !== null,
                InvalidArgumentException::class,
                sprintf('MCP v1 read capability [%s] shares its action with capability [%s], which is not read risk.', $definition->key, $writer),
            );

            $this->definitions[$definition->key] = $definition;
        }
    }

    /** @return array<string, McpV1ReadDefinitionData> */
    public function all(): array
    {
        return $this->definitions;
    }
}
