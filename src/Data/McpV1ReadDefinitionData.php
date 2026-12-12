<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Data;

use Capell\AgentBridge\Contracts\CapellAgentBridgeCapabilityAction;
use Capell\AgentBridge\Contracts\McpV1OutputProjector;
use Capell\AgentBridge\Enums\CapabilityRiskEnum;
use Spatie\LaravelData\Data;

/**
 * The exact shape a package read capability must have to be reachable with a
 * personal key over MCP v1. The registered capability must match every field.
 */
final class McpV1ReadDefinitionData extends Data
{
    /**
     * @param  class-string<CapellAgentBridgeCapabilityAction>  $action
     * @param  class-string<Data>  $inputDataClass
     * @param  array<string, mixed>  $inputSchema
     * @param  class-string<McpV1OutputProjector>  $projector
     */
    public function __construct(
        public readonly string $key,
        public readonly string $scope,
        public readonly CapabilityRiskEnum $risk,
        public readonly string $action,
        public readonly string $requiredPackage,
        public readonly string $inputDataClass,
        public readonly array $inputSchema,
        public readonly string $auditEvent,
        public readonly string $projector,
        public readonly ?string $policyAbility = null,
    ) {}
}
