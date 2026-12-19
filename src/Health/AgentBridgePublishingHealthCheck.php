<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Health;

use Capell\AgentBridge\Capabilities\PublishingAgentBridgeCapabilityProvider;
use Capell\AgentBridge\Support\AdminTools\AdminAgentToolCapabilities;
use Capell\AgentBridge\Support\CapellAgentBridgeCapabilityRegistry;
use Capell\Core\Contracts\Extensions\ChecksExtensionHealth;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Illuminate\Support\Collection;
use Override;

final class AgentBridgePublishingHealthCheck implements ChecksExtensionHealth
{
    #[Override]
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    /** @return Collection<int, DoctorCheckResultData> */
    public static function runDiagnostics(): Collection
    {
        $registry = resolve(CapellAgentBridgeCapabilityRegistry::class);
        $expected = [...PublishingAgentBridgeCapabilityProvider::CAPABILITY_KEYS, ...AdminAgentToolCapabilities::proKeys()];
        $missing = array_values(array_filter(
            $expected,
            static fn (string $key): bool => ! $registry->has($key),
        ));
        $passed = $missing === [];

        return collect([new DoctorCheckResultData(
            label: (string) __('capell-agent-bridge::health.capabilities.label'),
            passed: $passed,
            message: $passed
                ? (string) __('capell-agent-bridge::health.capabilities.passed', ['count' => count($expected)])
                : (string) __('capell-agent-bridge::health.capabilities.failed', ['count' => count($missing)]),
            remediation: $passed ? null : (string) __('capell-agent-bridge::health.capabilities.remediation'),
            id: 'agent-bridge.publishing-capabilities',
            evidence: [
                'expected' => count($expected),
                'missing' => $missing,
            ],
        )]);
    }

    public static function passed(): bool
    {
        return self::runDiagnostics()
            ->every(static fn (DoctorCheckResultData $result): bool => $result->passed);
    }
}
