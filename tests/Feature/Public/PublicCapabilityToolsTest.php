<?php

declare(strict_types=1);

use Capell\AgentBridge\Actions\InvokeAgentBridgeCapabilityPreviewAction;
use Capell\AgentBridge\Data\CapabilityAccessData;
use Capell\AgentBridge\Data\CapabilityData;
use Capell\AgentBridge\Data\CapabilityResultData;
use Capell\AgentBridge\Enums\CapabilityRiskEnum;
use Capell\AgentBridge\Enums\CapabilityServerEnum;
use Capell\AgentBridge\Support\CapellAgentBridgeCapabilityRegistry;
use Capell\AgentBridge\Tests\Fixtures\FakeCapabilityAction;
use Capell\AgentBridge\Tools\Public\ListPublicCapabilitiesTool;
use Capell\AgentBridge\Tools\Public\RunPublicCapabilityTool;
use Capell\Core\Models\Page;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Mcp\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Build a CapabilityData with sane defaults. Leaves requiredPackage null so the
 * registry's package-availability filter does not hide it in the test env.
 */
function makeCapability(
    string $key,
    CapabilityRiskEnum $risk = CapabilityRiskEnum::Read,
    bool $public = false,
): CapabilityData {
    return new CapabilityData(
        key: $key,
        name: $key,
        description: $key,
        scope: $key,
        server: CapabilityServerEnum::Site,
        risk: $risk,
        actionClass: FakeCapabilityAction::class,
        requiresConfirmation: false,
        public: $public,
        access: CapabilityAccessData::eachRecord(Page::class, 'view'),
    );
}

it('defaults public to false and serialises it in the payload', function (): void {
    $capability = makeCapability('discovery.list_themes');

    expect($capability->public)->toBeFalse();
    expect($capability->toPayload())->toHaveKey('public');
});

it('publiclyReadable returns only public Read caps whose package is available', function (): void {
    $registry = new CapellAgentBridgeCapabilityRegistry;
    $registry->register(makeCapability('pub.read', risk: CapabilityRiskEnum::Read, public: true));
    $registry->register(makeCapability('pub.write', risk: CapabilityRiskEnum::High, public: true));
    $registry->register(makeCapability('priv.read', risk: CapabilityRiskEnum::Read, public: false));

    $keys = $registry->publiclyReadable()->map->key->all();

    expect($keys)->toContain('pub.read')
        ->and($keys)->not->toContain('pub.write')   // write excluded even if flagged public
        ->and($keys)->not->toContain('priv.read');  // non-public excluded
});

it('lists only publicly readable capability payloads', function (): void {
    $registry = new CapellAgentBridgeCapabilityRegistry;
    $registry->register(makeCapability('pub.read', risk: CapabilityRiskEnum::Read, public: true));
    $registry->register(makeCapability('priv.read', risk: CapabilityRiskEnum::Read, public: false));
    app()->instance(CapellAgentBridgeCapabilityRegistry::class, $registry);

    $response = (new ListPublicCapabilitiesTool)->handle($registry);
    $capabilities = $response->getStructuredContent()['capabilities'] ?? null;

    throw_unless(is_array($capabilities), RuntimeException::class, 'Expected public capabilities list.');

    $keys = array_column($capabilities, 'key');
    expect($keys)->toContain('pub.read')->and($keys)->not->toContain('priv.read');
});

it('runs a public Read capability through the separately authorized public gateway', function (): void {
    $registry = new CapellAgentBridgeCapabilityRegistry;
    $registry->register(makeCapability('pub.read', risk: CapabilityRiskEnum::Read, public: true));
    app()->instance(CapellAgentBridgeCapabilityRegistry::class, $registry);

    $response = (new RunPublicCapabilityTool)->handle(
        new Request(['capability' => 'pub.read', 'payload' => ['name' => 'Example']]),
        $registry,
    );

    $structured = $response->getStructuredContent();

    throw_unless(is_array($structured), RuntimeException::class, 'Expected a structured run response.');

    expect($structured['mode'])->toBe('executed')           // executed, no auth required
        ->and($structured['capability'])->toBe('pub.read');
});

it('denies direct capability action calls without client context', function (): void {
    $registry = new CapellAgentBridgeCapabilityRegistry;
    $registry->register(makeCapability('scoped.read', risk: CapabilityRiskEnum::Read));
    app()->instance(CapellAgentBridgeCapabilityRegistry::class, $registry);

    InvokeAgentBridgeCapabilityPreviewAction::run('scoped.read', []);
})->throws(AuthorizationException::class, 'client context is required');

it('REFUSES a non-public capability even though the action would tolerate a null client', function (): void {
    $registry = new CapellAgentBridgeCapabilityRegistry;
    // A genuinely registered, executable write cap — only the allowlist gate stops it.
    $registry->register(makeCapability('build_preview', risk: CapabilityRiskEnum::High, public: false));
    app()->instance(CapellAgentBridgeCapabilityRegistry::class, $registry);

    (new RunPublicCapabilityTool)->handle(
        new Request(['capability' => 'build_preview', 'payload' => []]),
        $registry,
    );
})->throws(HttpException::class);

it('omits internal metadata from publicly listed capability payloads', function (): void {
    // A public Read cap carrying every field the safety rule forbids leaking.
    $registry = new CapellAgentBridgeCapabilityRegistry;
    $registry->register(new CapabilityData(
        key: 'discovery.list_themes',
        name: 'List themes',
        description: 'List installed themes.',
        scope: 'capell.ai-creator.read',
        server: CapabilityServerEnum::Site,
        risk: CapabilityRiskEnum::Read,
        actionClass: FakeCapabilityAction::class,
        policyAbility: 'capell.ai-creator.manage',
        outputDataClass: CapabilityResultData::class,
        inputSchema: ['type' => 'object', 'properties' => ['secret_field' => ['type' => 'string']]],
        outputSchema: ['type' => 'object'],
        requiresConfirmation: false,
        auditEvent: 'ai-creator.discovery.list_themes',
        public: true,
        access: CapabilityAccessData::eachRecord(Page::class, 'view'),
    ));
    app()->instance(CapellAgentBridgeCapabilityRegistry::class, $registry);

    $response = (new ListPublicCapabilitiesTool)->handle($registry);
    $capabilities = $response->getStructuredContent()['capabilities'] ?? [];

    throw_unless(
        is_array($capabilities) && $capabilities !== [],
        RuntimeException::class,
        'Expected at least one public capability.',
    );

    /** @var array<string, mixed> $payload */
    $payload = $capabilities[0];

    $keys = array_keys($payload);
    sort($keys);

    // Anonymous callers receive only safe, public-facing fields — nothing else.
    expect($keys)->toBe(['description', 'key', 'name', 'risk']);

    // No scope, policy ability, class-string, audit event, or schema field path leaks.
    $serialised = json_encode($payload, JSON_THROW_ON_ERROR);
    expect($serialised)
        ->not->toContain('capell.ai-creator.read')
        ->not->toContain('capell.ai-creator.manage')
        ->not->toContain('ai-creator.discovery.list_themes')
        ->not->toContain('secret_field')
        ->not->toContain('Capell\\');
});
