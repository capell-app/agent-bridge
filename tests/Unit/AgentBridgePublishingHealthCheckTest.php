<?php

declare(strict_types=1);

use Capell\AgentBridge\Capabilities\PublishingAgentBridgeCapabilityProvider;
use Capell\AgentBridge\Health\AgentBridgeHealthCheck;
use Capell\AgentBridge\Health\AgentBridgePublishingHealthCheck;
use Capell\AgentBridge\Support\AdminTools\AdminAgentToolCapabilities;
use Capell\AgentBridge\Support\CapellAgentBridgeCapabilityRegistry;

it('passes with Agent Bridge alone because every publishing capability is registered', function (): void {
    $result = AgentBridgePublishingHealthCheck::runDiagnostics()->sole();

    expect(AgentBridgePublishingHealthCheck::passed())->toBeTrue()
        ->and($result->id)->toBe('agent-bridge.publishing-capabilities')
        ->and($result->evidence['missing'])->toBe([]);
});

it('fails and lists the missing capabilities when one is not registered', function (): void {
    $this->app->singleton(CapellAgentBridgeCapabilityRegistry::class, fn (): CapellAgentBridgeCapabilityRegistry => new CapellAgentBridgeCapabilityRegistry);

    $result = AgentBridgePublishingHealthCheck::runDiagnostics()->sole();
    $expected = [...PublishingAgentBridgeCapabilityProvider::CAPABILITY_KEYS, ...AdminAgentToolCapabilities::proKeys()];

    expect(AgentBridgePublishingHealthCheck::passed())->toBeFalse()
        ->and($result->evidence['missing'])->toBe($expected);
});

it('shows the publishing check in the Agent Bridge health report', function (): void {
    expect(AgentBridgeHealthCheck::runDiagnostics()->pluck('id'))->toContain('agent-bridge.publishing-capabilities');
});
