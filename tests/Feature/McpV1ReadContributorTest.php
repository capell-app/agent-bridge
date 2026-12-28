<?php

declare(strict_types=1);

use Capell\AgentBridge\Actions\CreateAgentBridgeTokenAction;
use Capell\AgentBridge\Actions\Pages\CreateDraftPageCapabilityAction;
use Capell\AgentBridge\Contracts\McpV1ReadCapabilityContributor;
use Capell\AgentBridge\Data\CapabilityAccessData;
use Capell\AgentBridge\Data\CapabilityData;
use Capell\AgentBridge\Data\CapabilityResultData;
use Capell\AgentBridge\Data\McpV1ReadDefinitionData;
use Capell\AgentBridge\Enums\CapabilityRiskEnum;
use Capell\AgentBridge\Enums\CapabilityServerEnum;
use Capell\AgentBridge\Support\AgentBridgeMcpV1ReadCapabilities;
use Capell\AgentBridge\Support\CapabilitySchemas;
use Capell\AgentBridge\Support\CapellAgentBridgeCapabilityRegistry;
use Capell\AgentBridge\Tests\Fixtures\McpV1\FakeReadCapabilityAction;
use Capell\AgentBridge\Tests\Fixtures\McpV1\FakeReadContributor;
use Capell\AgentBridge\Tests\Fixtures\McpV1\FakeReadExtendingWriteAction;
use Capell\AgentBridge\Tests\Fixtures\McpV1\FakeReadInputData;
use Capell\AgentBridge\Tests\Fixtures\McpV1\FakeReadProjector;
use Capell\AgentBridge\Tests\Fixtures\McpV1\FakeWriteCapabilityAction;
use Capell\AgentBridge\Tests\Fixtures\User;
use Capell\AgentBridge\Tests\TestCase;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Illuminate\Support\Facades\File;

const MCP_V1_READ_KEY = 'capell.reviews.summary';
const MCP_V1_READ_SCOPE = 'capell.reviews.read';
const MCP_V1_READ_PACKAGE = 'capell-app/fake-reviews';

beforeEach(function (): void {
    FakeReadCapabilityAction::$executions = 0;
    CapellCore::forcePackageInstalled(MCP_V1_READ_PACKAGE);
});

/** @return array<string, mixed> */
function mcpV1ReadInputSchema(): array
{
    return [
        'type' => 'object',
        'properties' => ['query' => ['type' => ['string', 'null']]],
        'additionalProperties' => false,
    ];
}

function mcpV1ReadDefinition(
    string $key = MCP_V1_READ_KEY,
    string $scope = MCP_V1_READ_SCOPE,
    CapabilityRiskEnum $risk = CapabilityRiskEnum::Read,
    string $action = FakeReadCapabilityAction::class,
    string $projector = FakeReadProjector::class,
    string $package = MCP_V1_READ_PACKAGE,
): McpV1ReadDefinitionData {
    return new McpV1ReadDefinitionData(
        key: $key,
        scope: $scope,
        risk: $risk,
        action: $action, // @phpstan-ignore argument.type
        requiredPackage: $package,
        inputDataClass: FakeReadInputData::class,
        inputSchema: mcpV1ReadInputSchema(),
        auditEvent: 'capell_fake-reviews.summary',
        projector: $projector, // @phpstan-ignore argument.type
    );
}

/** What a package registers through its own CapellAgentBridgeCapabilityProvider. */
function mcpV1ReadPackageCapability(
    string $key = MCP_V1_READ_KEY,
    string $scope = MCP_V1_READ_SCOPE,
    CapabilityRiskEnum $risk = CapabilityRiskEnum::Read,
    string $package = MCP_V1_READ_PACKAGE,
    string $action = FakeReadCapabilityAction::class,
): CapabilityData {
    return new CapabilityData(
        key: $key,
        name: 'Reviews summary',
        description: 'Summarises product reviews.',
        scope: $scope,
        server: CapabilityServerEnum::Site,
        risk: $risk,
        actionClass: $action, // @phpstan-ignore argument.type
        requiredPackage: $package,
        inputDataClass: FakeReadInputData::class,
        outputDataClass: CapabilityResultData::class,
        inputSchema: mcpV1ReadInputSchema(),
        outputSchema: CapabilitySchemas::capabilityResultOutput(),
        requiresConfirmation: $risk !== CapabilityRiskEnum::Read,
        auditEvent: 'capell_fake-reviews.summary',
        access: CapabilityAccessData::eachRecord(Page::class, 'view'),
    );
}

/** Tags contributors and runs the same registration Agent Bridge runs once the app has booted. */
function mcpV1ReadRegisterContributors(McpV1ReadDefinitionData ...$definitions): void
{
    foreach ($definitions as $index => $definition) {
        $abstract = 'tests.mcp-v1-read-contributor.' . $index;
        app()->instance($abstract, new FakeReadContributor($definition));
        app()->tag([$abstract], McpV1ReadCapabilityContributor::class);
    }

    resolve(AgentBridgeMcpV1ReadCapabilities::class)->registerContributors(
        app()->tagged(McpV1ReadCapabilityContributor::class),
        resolve(CapellAgentBridgeCapabilityRegistry::class),
    );
}

/** @param list<string> $scopes */
function mcpV1ReadToken(array $scopes): string
{
    $user = User::query()->create([
        'name' => 'Reviews client',
        'email' => 'reviews-client-' . count(User::query()->get()) . '@example.test',
        'password' => 'secret',
    ]);

    return CreateAgentBridgeTokenAction::run($user, 'Reviews client', $scopes)['plainTextToken'];
}

/**
 * Calls an MCP v1 site tool through the real authenticated HTTP route.
 *
 * @param  array<string, mixed>  $arguments
 * @return array<string, mixed>
 */
function mcpV1ReadCall(TestCase $test, string $token, string $tool, array $arguments = []): array
{
    $content = $test->withHeaders([
        'Authorization' => 'Bearer ' . $token,
        'Accept' => 'application/json, text/event-stream',
    ])->postJson('/agent-bridge/capell', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => $tool, 'arguments' => (object) $arguments],
    ])->assertOk()->json('result.structuredContent');

    if (! is_array($content)) {
        throw new RuntimeException('Expected structured MCP tool content.');
    }

    $structured = [];

    foreach ($content as $key => $value) {
        $structured[(string) $key] = $value;
    }

    return $structured;
}

/**
 * @param  array<string, mixed>  $listed
 * @return list<string>
 */
function mcpV1ReadListedKeys(array $listed): array
{
    return array_column(mcpV1ReadContracts($listed), 'key');
}

/**
 * The fields the frozen fixture records for each listed capability.
 *
 * @param  array<string, mixed>  $listed
 * @return list<array{key: string, scope: mixed, risk: mixed, requiresConfirmation: mixed, inputSchemaSha256: string, outputSchemaSha256: string}>
 */
function mcpV1ReadContracts(array $listed): array
{
    $contracts = [];

    foreach (is_array($listed['capabilities'] ?? null) ? $listed['capabilities'] : [] as $capability) {
        if (! is_array($capability) || ! is_string($capability['key'] ?? null)) {
            throw new RuntimeException('Expected each listed capability to carry a key.');
        }

        $contracts[] = [
            'key' => $capability['key'],
            'scope' => $capability['scope'] ?? null,
            'risk' => $capability['risk'] ?? null,
            'requiresConfirmation' => $capability['requiresConfirmation'] ?? null,
            'inputSchemaSha256' => hash('sha256', json_encode($capability['inputSchema'] ?? null, JSON_THROW_ON_ERROR)),
            'outputSchemaSha256' => hash('sha256', json_encode($capability['outputSchema'] ?? null, JSON_THROW_ON_ERROR)),
        ];
    }

    return $contracts;
}

it('lets a personal key list and run a package read capability over HTTP and returns only projected fields', function (): void {
    resolve(CapellAgentBridgeCapabilityRegistry::class)->register(mcpV1ReadPackageCapability());
    mcpV1ReadRegisterContributors(mcpV1ReadDefinition());
    $token = mcpV1ReadToken([MCP_V1_READ_SCOPE]);

    $listed = mcpV1ReadCall($this, $token, 'capell-site-list-capabilities');
    $run = mcpV1ReadCall($this, $token, 'capell-site-run-capability', [
        'capability' => MCP_V1_READ_KEY,
        'payload' => ['query' => 'all'],
    ]);

    expect(mcpV1ReadListedKeys($listed))->toBe([MCP_V1_READ_KEY])
        ->and(data_get($listed, 'capabilities.0'))->toMatchArray([
            'scope' => MCP_V1_READ_SCOPE,
            'risk' => 'read',
            'requiresConfirmation' => false,
        ])
        ->and($run['ok'] ?? null)->toBeTrue()
        ->and($run['mode'] ?? null)->toBe('executed')
        ->and(data_get($run, 'result.data'))->toBe(['title' => 'Reviews summary', 'count' => 3])
        ->and(json_encode($run, JSON_THROW_ON_ERROR))->not->toContain('raw-review-secret')
        ->and(json_encode($run, JSON_THROW_ON_ERROR))->not->toContain('/admin/reviews')
        ->and(FakeReadCapabilityAction::$executions)->toBe(1);
});

it('refuses at registration a read declaration whose action is a built-in write', function (): void {
    expect(fn () => mcpV1ReadRegisterContributors(mcpV1ReadDefinition(action: CreateDraftPageCapabilityAction::class)))
        ->toThrow(InvalidArgumentException::class, 'reuses a built-in capability action')
        ->and(resolve(AgentBridgeMcpV1ReadCapabilities::class)->all())->toBe([]);
});

it('refuses at registration a read declaration whose action a package write capability also runs', function (): void {
    resolve(CapellAgentBridgeCapabilityRegistry::class)->register(mcpV1ReadPackageCapability());
    resolve(CapellAgentBridgeCapabilityRegistry::class)->register(
        mcpV1ReadPackageCapability(key: 'capell.reviews.reply', scope: 'capell.reviews.write', risk: CapabilityRiskEnum::High),
    );

    expect(fn () => mcpV1ReadRegisterContributors(mcpV1ReadDefinition()))
        ->toThrow(InvalidArgumentException::class, 'shares its action with capability [capell.reviews.reply]');
});

it('refuses at registration a read whose action is the action of a writer under another case or a subclass of it', function (string $readAction): void {
    // Once the writer's class is loaded, PHP resolves the other spelling to it.
    expect(class_exists(FakeWriteCapabilityAction::class))->toBeTrue();
    resolve(CapellAgentBridgeCapabilityRegistry::class)->register(
        mcpV1ReadPackageCapability(key: 'capell.reviews.reply', scope: 'capell.reviews.write', risk: CapabilityRiskEnum::High, action: FakeWriteCapabilityAction::class),
    );

    expect(fn () => mcpV1ReadRegisterContributors(mcpV1ReadDefinition(action: $readAction)))
        ->toThrow(InvalidArgumentException::class, 'shares its action with capability [capell.reviews.reply]')
        ->and(resolve(AgentBridgeMcpV1ReadCapabilities::class)->all())->toBe([]);
})->with([
    'lower-case class name' => [strtolower(FakeWriteCapabilityAction::class)],
    'subclass' => [FakeReadExtendingWriteAction::class],
]);

it('refuses a read declaration the package registered as a write, at registration and over HTTP', function (): void {
    resolve(CapellAgentBridgeCapabilityRegistry::class)->register(mcpV1ReadPackageCapability(risk: CapabilityRiskEnum::High));

    expect(fn () => mcpV1ReadRegisterContributors(mcpV1ReadDefinition()))
        ->toThrow(InvalidArgumentException::class, 'shares its action with capability [capell.reviews.summary]');

    $token = mcpV1ReadToken([MCP_V1_READ_SCOPE]);
    $listed = mcpV1ReadCall($this, $token, 'capell-site-list-capabilities');
    $run = mcpV1ReadCall($this, $token, 'capell-site-run-capability', [
        'capability' => MCP_V1_READ_KEY,
        'payload' => ['query' => 'all'],
    ]);

    expect(resolve(AgentBridgeMcpV1ReadCapabilities::class)->all())->toBe([])
        ->and(mcpV1ReadListedKeys($listed))->toBe([])
        ->and(data_get($run, 'error.code'))->toBe('forbidden')
        ->and(FakeReadCapabilityAction::$executions)->toBe(0);
});

it('refuses over HTTP a read whose action a write capability registered later also runs', function (): void {
    $registry = resolve(CapellAgentBridgeCapabilityRegistry::class);
    $registry->register(mcpV1ReadPackageCapability());
    mcpV1ReadRegisterContributors(mcpV1ReadDefinition());
    $registry->register(mcpV1ReadPackageCapability(key: 'capell.reviews.reply', scope: MCP_V1_READ_SCOPE, risk: CapabilityRiskEnum::High));
    $token = mcpV1ReadToken([MCP_V1_READ_SCOPE]);

    $listed = mcpV1ReadCall($this, $token, 'capell-site-list-capabilities');
    $run = mcpV1ReadCall($this, $token, 'capell-site-run-capability', [
        'capability' => MCP_V1_READ_KEY,
        'payload' => ['query' => 'all'],
    ]);

    expect(mcpV1ReadListedKeys($listed))->toBe([])
        ->and(data_get($run, 'error.code'))->toBe('forbidden')
        ->and(FakeReadCapabilityAction::$executions)->toBe(0);
});

it('refuses over HTTP a package read whose package is not installed', function (): void {
    resolve(CapellAgentBridgeCapabilityRegistry::class)->register(mcpV1ReadPackageCapability(package: 'capell-app/absent-reviews'));
    mcpV1ReadRegisterContributors(mcpV1ReadDefinition(package: 'capell-app/absent-reviews'));
    $token = mcpV1ReadToken([MCP_V1_READ_SCOPE]);

    $listed = mcpV1ReadCall($this, $token, 'capell-site-list-capabilities');
    $run = mcpV1ReadCall($this, $token, 'capell-site-run-capability', [
        'capability' => MCP_V1_READ_KEY,
        'payload' => ['query' => 'all'],
    ]);

    expect(mcpV1ReadListedKeys($listed))->toBe([])
        ->and(data_get($run, 'error.code'))->toBe('forbidden')
        ->and(FakeReadCapabilityAction::$executions)->toBe(0);
});

it('leaves the frozen built-in catalogue and its draft writes unchanged when a package adds a read', function (): void {
    resolve(CapellAgentBridgeCapabilityRegistry::class)->register(mcpV1ReadPackageCapability());
    mcpV1ReadRegisterContributors(mcpV1ReadDefinition());
    $fixture = json_decode(File::get(__DIR__ . '/../Fixtures/mcp-v1-external-client.json'), true, 512, JSON_THROW_ON_ERROR);
    $frozen = is_array($fixture) && is_array($fixture['capabilities'] ?? null) ? $fixture['capabilities'] : [];
    $frozenKeys = array_column($frozen, 'key');

    $listed = mcpV1ReadCall($this, mcpV1ReadToken(['*']), 'capell-site-list-capabilities');
    $contracts = collect(mcpV1ReadContracts($listed));
    $writeRun = mcpV1ReadCall($this, mcpV1ReadToken([MCP_V1_READ_SCOPE]), 'capell-site-run-capability', [
        'capability' => 'capell.pages.create_draft',
        'payload' => ['site' => 1, 'title' => 'Widened'],
    ]);

    expect($contracts->filter(fn (array $contract): bool => in_array($contract['key'], $frozenKeys, true))->values()->all())->toBe($frozen)
        ->and($contracts->reject(fn (array $contract): bool => in_array($contract['key'], $frozenKeys, true))->pluck('key')->all())->toBe([MCP_V1_READ_KEY])
        ->and(data_get($writeRun, 'error.code'))->toBe('forbidden')
        ->and(fn () => mcpV1ReadRegisterContributors(mcpV1ReadDefinition(key: 'capell.pages.create_draft', scope: 'capell.pages.read')))
        ->toThrow(InvalidArgumentException::class, 'is already in the MCP v1 allowlist');
});

it('refuses at registration a package definition that is not read risk', function (CapabilityRiskEnum $risk): void {
    expect(fn () => mcpV1ReadRegisterContributors(mcpV1ReadDefinition(risk: $risk)))
        ->toThrow(InvalidArgumentException::class, sprintf('is [%s] risk; packages may add only read capabilities', $risk->value))
        ->and(resolve(AgentBridgeMcpV1ReadCapabilities::class)->all())->toBe([]);

    resolve(CapellAgentBridgeCapabilityRegistry::class)->register(mcpV1ReadPackageCapability(risk: $risk));
    $listed = mcpV1ReadCall($this, mcpV1ReadToken(['*']), 'capell-site-list-capabilities');

    expect(mcpV1ReadListedKeys($listed))->not->toContain(MCP_V1_READ_KEY);
})->with([
    'low' => [CapabilityRiskEnum::Low],
    'medium' => [CapabilityRiskEnum::Medium],
    'high' => [CapabilityRiskEnum::High],
    'destructive' => [CapabilityRiskEnum::Destructive],
]);

it('refuses at registration a package definition outside a capell read scope or without a projector', function (McpV1ReadDefinitionData $definition, string $reason): void {
    expect(fn () => mcpV1ReadRegisterContributors($definition))
        ->toThrow(InvalidArgumentException::class, $reason)
        ->and(resolve(AgentBridgeMcpV1ReadCapabilities::class)->all())->toBe([]);
})->with([
    'write scope' => fn (): array => [mcpV1ReadDefinition(scope: 'capell.reviews.write'), 'packages may use only capell.*.read scopes'],
    'wildcard scope' => fn (): array => [mcpV1ReadDefinition(scope: '*'), 'packages may use only capell.*.read scopes'],
    'non-capell scope' => fn (): array => [mcpV1ReadDefinition(scope: 'reviews.read'), 'packages may use only capell.*.read scopes'],
    'missing projector' => fn (): array => [mcpV1ReadDefinition(projector: 'Capell\\AgentBridge\\Tests\\Fixtures\\McpV1\\MissingProjector'), 'needs a projector implementing'],
    'projector of the wrong type' => fn (): array => [mcpV1ReadDefinition(projector: FakeReadInputData::class), 'needs a projector implementing'],
    'key the run tool rejects' => fn (): array => [mcpV1ReadDefinition(key: 'reviews.summary'), 'needs a key of at most 64 characters'],
]);
