<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Tests\Fixtures\McpV1;

use Capell\AgentBridge\Contracts\McpV1ReadCapabilityContributor;
use Capell\AgentBridge\Data\McpV1ReadDefinitionData;
use Override;

final readonly class FakeReadContributor implements McpV1ReadCapabilityContributor
{
    public function __construct(private McpV1ReadDefinitionData $definition) {}

    #[Override]
    public function definition(): McpV1ReadDefinitionData
    {
        return $this->definition;
    }
}
