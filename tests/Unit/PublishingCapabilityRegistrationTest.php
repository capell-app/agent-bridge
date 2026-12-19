<?php

declare(strict_types=1);

use Capell\AgentBridge\Capabilities\PublishingAgentBridgeCapabilityProvider;
use Capell\AgentBridge\Data\CapabilityData;
use Capell\AgentBridge\Enums\CapabilityRiskEnum;
use Capell\AgentBridge\Enums\CapabilityServerEnum;
use Capell\AgentBridge\Filament\Resources\Users\RelationManagers\AgentBridgeTokensRelationManager;
use Capell\AgentBridge\Support\AdminTools\AdminAgentToolCapabilities;
use Capell\AgentBridge\Support\AgentBridgeMcpV1Policy;
use Capell\AgentBridge\Support\CapellAgentBridgeCapabilityRegistry;

const FREE_AGENT_BRIDGE_KEYS = [
    'capell.pages.search',
    'capell.pages.inspect',
    'capell.pages.open_editor',
    'capell.pages.authoring_options',
    'capell.pages.inspect_readiness',
    'capell.pages.create_draft',
    'capell.pages.update_draft',
    'capell.packages.search',
    'capell.packages.inspect',
    'capell.sites.search',
    'capell.sites.inspect',
    'capell.sites.open_editor',
    'capell.media.upload',
    'capell.admin.page_properties.read',
    'capell.admin.term_properties.read',
    'capell.admin.page_agent_readiness.read',
    'capell.admin.site_agent_readiness.read',
    'capell.admin.blueprints.read',
    'capell.admin.page_draft.save',
];

/** @return list<string> */
function proAgentBridgeKeys(): array
{
    return [...PublishingAgentBridgeCapabilityProvider::CAPABILITY_KEYS, ...AdminAgentToolCapabilities::proKeys()];
}

/** @return array<int, string> */
function registeredAgentBridgeKeys(): array
{
    return resolve(CapellAgentBridgeCapabilityRegistry::class)->all()
        ->map(fn (CapabilityData $capability): string => $capability->key)
        ->values()
        ->all();
}

it('registers every publishing and site capability with Agent Bridge alone, with no licence or extra package', function (): void {
    $keys = registeredAgentBridgeKeys();

    expect($keys)->toContain(...FREE_AGENT_BRIDGE_KEYS, ...proAgentBridgeKeys())
        ->and(proAgentBridgeKeys())->toContain('capell.pages.publish_now', 'capell.pages.schedule_publish', 'capell.packages.install', 'capell.cache.clear');
});

it('keeps every publishing capability scoped, site-only and behind preview confirmation', function (): void {
    $registry = resolve(CapellAgentBridgeCapabilityRegistry::class);
    $policy = resolve(AgentBridgeMcpV1Policy::class);

    foreach (proAgentBridgeKeys() as $key) {
        $capability = $registry->get($key);

        expect($capability->server)->toBe(CapabilityServerEnum::Site)
            ->and($capability->risk)->not->toBe(CapabilityRiskEnum::Read)
            ->and($capability->needsConfirmation())->toBeTrue()
            ->and(trim($capability->scope))->not->toBe('')
            ->and($policy->allows($key))->toBeFalse();
    }
});

it('offers a token scope for every publishing capability, so none needs an all-scopes token', function (): void {
    $registry = new CapellAgentBridgeCapabilityRegistry;
    new PublishingAgentBridgeCapabilityProvider()->registerCapabilities($registry);

    expect($registry->all()->pluck('scope')->unique()->diff(array_keys(AgentBridgeTokensRelationManager::scopeOptions()))->values()->all())->toBe([]);
});
