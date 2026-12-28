<?php

declare(strict_types=1);

use Capell\AgentBridge\Actions\InvokeAgentBridgeCapabilityPreviewAction;
use Capell\AgentBridge\Actions\PreviewAgentBridgeAdminCapabilityAction;
use Capell\AgentBridge\Data\AuthenticatedAgentBridgeClientData;
use Capell\AgentBridge\Data\CapabilityAccessData;
use Capell\AgentBridge\Data\CapabilityData;
use Capell\AgentBridge\Enums\CapabilityRiskEnum;
use Capell\AgentBridge\Enums\CapabilityServerEnum;
use Capell\AgentBridge\Support\AgentBridgeCapabilityPolicy;
use Capell\AgentBridge\Support\CapellAgentBridgeCapabilityRegistry;
use Capell\AgentBridge\Tests\Fixtures\RecordingCapabilityAction;
use Capell\AgentBridge\Tests\Fixtures\User;
use Capell\AgentBridge\Tools\Boost\PreviewBoostCapabilityTool;
use Capell\Core\Models\Page;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Mcp\Request;

beforeEach(fn () => RecordingCapabilityAction::reset());

function capability_with_access(?CapabilityAccessData $access, bool $public = false): CapabilityData
{
    $capability = new CapabilityData(
        key: 'capell.fake.unchecked',
        name: 'Fake',
        description: 'Fake.',
        scope: 'capell.fake.read',
        server: CapabilityServerEnum::Site,
        risk: CapabilityRiskEnum::Read,
        actionClass: RecordingCapabilityAction::class,
        requiresConfirmation: false,
        public: $public,
        access: $access,
    );
    $registry = new CapellAgentBridgeCapabilityRegistry;
    $registry->register($capability);
    app()->instance(CapellAgentBridgeCapabilityRegistry::class, $registry);

    return $capability;
}

it('refuses a command that does not state its permission and record check, whoever asks and however it is reached', function (?CapabilityAccessData $access): void {
    $capability = capability_with_access($access);
    $user = User::query()->create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'password']);
    $user->globalAdmin = true;
    $this->actingAs($user);
    $refusal = (string) __('capell-agent-bridge::admin.capability_access_not_stated', ['capability' => 'capell.fake.unchecked']);

    expect(fn (): mixed => PreviewAgentBridgeAdminCapabilityAction::run($capability->key, [], $user))->toThrow(AuthorizationException::class, $refusal)
        ->and(fn (): mixed => InvokeAgentBridgeCapabilityPreviewAction::run($capability->key, [], new AuthenticatedAgentBridgeClientData(0, 'Internal', ['capell.fake.read']), null, $user))->toThrow(AuthorizationException::class, $refusal)
        ->and(fn (): mixed => (new PreviewBoostCapabilityTool)->handle(new Request(['capability' => $capability->key, 'payload' => ['name' => 'Example']]), resolve(CapellAgentBridgeCapabilityRegistry::class)))->toThrow(AuthorizationException::class, $refusal)
        ->and(AgentBridgeCapabilityPolicy::canUseAny($user, collect([$capability])))->toBeFalse()
        ->and(RecordingCapabilityAction::$previews)->toBe(0)
        ->and(RecordingCapabilityAction::$executions)->toBe(0);
})->with([
    'nothing stated' => [null],
    'says it touches no records, but names no permission' => [CapabilityAccessData::noRecords()],
]);

it('runs a command that states its check for a signed-in person, and for a visitor only when it is a public read', function (): void {
    $capability = capability_with_access(CapabilityAccessData::eachRecord(Page::class, 'view'));
    $client = new AuthenticatedAgentBridgeClientData(0, 'Internal', ['capell.fake.read']);
    $user = User::query()->create(['name' => 'Person', 'email' => 'person@example.test', 'password' => 'password']);

    expect(PreviewAgentBridgeAdminCapabilityAction::run($capability->key, [], $user)['mode'])->toBe('executed')
        ->and(fn (): mixed => InvokeAgentBridgeCapabilityPreviewAction::run($capability->key, [], $client))->toThrow(AuthorizationException::class);

    capability_with_access(CapabilityAccessData::eachRecord(Page::class, 'view'), public: true);

    expect(InvokeAgentBridgeCapabilityPreviewAction::run($capability->key, [], $client)['mode'])->toBe('executed');
});
