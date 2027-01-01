<?php

declare(strict_types=1);

use Capell\AgentBridge\Actions\CreateAgentBridgeTokenAction;
use Capell\AgentBridge\Actions\HashAgentBridgeIpAddressAction;
use Capell\AgentBridge\Actions\PruneAgentBridgeAuditEntriesAction;
use Capell\AgentBridge\Actions\QueryAgentBridgeAuditEntriesAction;
use Capell\AgentBridge\Actions\RevokeAgentBridgeTokenAction;
use Capell\AgentBridge\Actions\RotateAgentBridgeTokenAction;
use Capell\AgentBridge\Capabilities\BuiltInAgentBridgeCapabilityProvider;
use Capell\AgentBridge\Enums\AgentBridgeTokenLifecycleStatus;
use Capell\AgentBridge\Filament\Resources\Users\RelationManagers\AgentBridgeAuditEntriesRelationManager;
use Capell\AgentBridge\Filament\Resources\Users\RelationManagers\AgentBridgeTokensRelationManager;
use Capell\AgentBridge\Http\Middleware\RequireAgentBridgeScope;
use Capell\AgentBridge\Models\CapellAgentBridgeAuditEntry;
use Capell\AgentBridge\Models\CapellAgentBridgeConfirmation;
use Capell\AgentBridge\Models\CapellAgentBridgeSavedPrompt;
use Capell\AgentBridge\Models\CapellAgentBridgeToken;
use Capell\AgentBridge\Support\AgentBridgeMcpV1Policy;
use Capell\AgentBridge\Support\CapellAgentBridgeCapabilityRegistry;
use Capell\AgentBridge\Tests\Fixtures\User;
use Capell\Core\Facades\CapellCore;
use Capell\Tests\Support\InstalledRuntimeParity;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;

it('creates rotates and revokes tokens through lifecycle actions', function (): void {
    $user = User::query()->create([
        'name' => 'Lifecycle User',
        'email' => 'lifecycle@example.test',
        'password' => 'secret',
    ]);

    $created = CreateAgentBridgeTokenAction::run($user, 'Lifecycle client', ['capell.pages.read'], null, '127.0.0.1');
    $token = $created['token'];
    $originalHash = $token->token_hash;

    $rotated = RotateAgentBridgeTokenAction::run($token);
    $token->refresh();

    expect($created['plainTextToken'])->toStartWith('cagent-bridge_')
        ->and($token->created_from_ip)->toBe(HashAgentBridgeIpAddressAction::run('127.0.0.1'))
        ->and($token->created_from_ip)->not->toContain('127.0.0.1')
        ->and($rotated['plainTextToken'])->toStartWith('cagent-bridge_')
        ->and($token->token_hash)->not->toBe($originalHash)
        ->and($token->rotated_at)->not->toBeNull()
        ->and($token->isUsable())->toBeTrue();

    RevokeAgentBridgeTokenAction::run($token);
    $token->refresh();

    expect($token->is_enabled)->toBeFalse()
        ->and($token->revoked_at)->not->toBeNull()
        ->and($token->isUsable())->toBeFalse();
});

it('exposes scope options for admin token creation', function (): void {
    expect(AgentBridgeTokensRelationManager::scopeOptions())->toHaveKeys([
        '*',
        'capell.pages.read',
        'capell.pages.write',
    ]);
});

it('classifies and filters token lifecycle states for admin review', function (): void {
    $user = User::query()->create([
        'name' => 'Token Lifecycle Filter User',
        'email' => 'token-lifecycle-filter@example.test',
        'password' => 'secret',
    ]);

    $activeToken = createLifecycleToken($user, 'Active token', 'active-token', true, null, CarbonImmutable::now()->addDay());
    $nonExpiringToken = createLifecycleToken($user, 'Non-expiring token', 'non-expiring-token');
    $expiredToken = createLifecycleToken($user, 'Expired token', 'expired-token', true, null, CarbonImmutable::now()->subDay());
    $disabledToken = createLifecycleToken($user, 'Disabled token', 'disabled-token', false);
    $revokedToken = createLifecycleToken($user, 'Revoked token', 'revoked-token', true, CarbonImmutable::now());

    expect($activeToken->lifecycleStatus())->toBe(AgentBridgeTokenLifecycleStatus::Active)
        ->and($nonExpiringToken->lifecycleStatus())->toBe(AgentBridgeTokenLifecycleStatus::Active)
        ->and($expiredToken->lifecycleStatus())->toBe(AgentBridgeTokenLifecycleStatus::Expired)
        ->and($disabledToken->lifecycleStatus())->toBe(AgentBridgeTokenLifecycleStatus::Revoked)
        ->and($revokedToken->lifecycleStatus())->toBe(AgentBridgeTokenLifecycleStatus::Revoked);

    $baseQuery = AgentBridgeTokensRelationManager::scopedQueryForUser(CapellAgentBridgeToken::query(), $user);

    expect(AgentBridgeTokensRelationManager::applyLifecycleStatusFilter(clone $baseQuery, 'active')->pluck('name')->all())
        ->toEqualCanonicalizing(['Active token', 'Non-expiring token'])
        ->and(AgentBridgeTokensRelationManager::applyLifecycleStatusFilter(clone $baseQuery, 'expired')->pluck('name')->all())
        ->toBe(['Expired token'])
        ->and(AgentBridgeTokensRelationManager::applyLifecycleStatusFilter(clone $baseQuery, 'revoked')->pluck('name')->all())
        ->toEqualCanonicalizing(['Disabled token', 'Revoked token'])
        ->and(AgentBridgeTokensRelationManager::applyLifecycleStatusFilter(clone $baseQuery, 'unknown')->count())
        ->toBe(5);
});

it('queries and prunes audit entries with retention boundaries', function (): void {
    $user = User::query()->create([
        'name' => 'Audit Lifecycle User',
        'email' => 'audit-lifecycle@example.test',
        'password' => 'secret',
    ]);
    $token = new CapellAgentBridgeToken([
        'name' => 'Audit lifecycle client',
        'token_hash' => CapellAgentBridgeToken::hashPlainTextToken('audit-lifecycle-token'),
        'scopes' => ['*'],
    ]);
    $token->user()->associate($user);
    $token->save();

    $oldEntry = createLifecycleAuditEntry($user, $token, 'capell.old', CarbonImmutable::now()->subDays(120));
    $newEntry = createLifecycleAuditEntry($user, $token, 'capell.new', CarbonImmutable::now()->subDay());

    $entries = QueryAgentBridgeAuditEntriesAction::run($token, null, null, 10);

    expect($entries->pluck('event')->all())->toContain('capell.old', 'capell.new')
        ->and(AgentBridgeAuditEntriesRelationManager::scopedQueryForUser(CapellAgentBridgeAuditEntry::query(), $user)->count())->toBe(2);

    expect(PruneAgentBridgeAuditEntriesAction::run(90)->auditEntries)->toBe(1)
        ->and(CapellAgentBridgeAuditEntry::query()->whereKey($oldEntry->getKey())->exists())->toBeFalse()
        ->and(CapellAgentBridgeAuditEntry::query()->whereKey($newEntry->getKey())->exists())->toBeTrue();
});

it('registers agent bridge models with core discovery', function (): void {
    expect(array_values(CapellCore::getModels()))->toContain(
        CapellAgentBridgeToken::class,
        CapellAgentBridgeConfirmation::class,
        CapellAgentBridgeAuditEntry::class,
        CapellAgentBridgeSavedPrompt::class,
    );
});

it('exposes installed package outcomes only after installation and keeps them on refresh', function (): void {
    InstalledRuntimeParity::assertPackage('agent-bridge');
});
function createLifecycleAuditEntry(User $user, CapellAgentBridgeToken $token, string $event, CarbonImmutable $createdAt): CapellAgentBridgeAuditEntry
{
    $entry = new CapellAgentBridgeAuditEntry([
        'agent_bridge_token_id' => $token->getKey(),
        'event' => $event,
        'capability_key' => 'capell.lifecycle',
        'scope' => 'capell.lifecycle',
        'payload' => ['event' => $event],
        'result' => ['ok' => true],
    ]);
    $entry->forceFill([
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
    ]);
    $entry->user()->associate($user);
    $entry->save();

    return $entry;
}

function createLifecycleToken(
    User $user,
    string $name,
    string $plainTextToken,
    bool $isEnabled = true,
    ?CarbonImmutable $revokedAt = null,
    ?CarbonImmutable $expiresAt = null,
): CapellAgentBridgeToken {
    $token = new CapellAgentBridgeToken([
        'name' => $name,
        'token_hash' => CapellAgentBridgeToken::hashPlainTextToken($plainTextToken),
        'scopes' => ['*'],
        'is_enabled' => $isEnabled,
        'expires_at' => $expiresAt,
    ]);
    $token->forceFill([
        'revoked_at' => $revokedAt,
    ]);
    $token->user()->associate($user);
    $token->save();

    return $token;
}

it('refuses to rotate a revoked token and leaves it revoked', function (): void {
    $user = User::query()->create([
        'name' => 'Revoked Rotation User',
        'email' => 'revoked-rotation@example.test',
        'password' => 'secret',
    ]);

    $token = CreateAgentBridgeTokenAction::run($user, 'Revoked client', ['capell.pages.read'])['token'];
    RevokeAgentBridgeTokenAction::run($token);
    $revokedHash = $token->fresh()?->token_hash;

    expect(fn (): array => RotateAgentBridgeTokenAction::run($token))
        ->toThrow(AuthorizationException::class);

    $token->refresh();

    expect($token->is_enabled)->toBeFalse()
        ->and($token->revoked_at)->not->toBeNull()
        ->and($token->token_hash)->toBe($revokedHash)
        ->and($token->isUsable())->toBeFalse()
        ->and(CapellAgentBridgeAuditEntry::query()->where('event', 'capell_agent-bridge.token.rotated')->count())->toBe(0);
});

it('refuses to rotate a stale copy of a token that was revoked elsewhere', function (): void {
    $user = User::query()->create([
        'name' => 'Stale Rotation User',
        'email' => 'stale-rotation@example.test',
        'password' => 'secret',
    ]);

    $token = CreateAgentBridgeTokenAction::run($user, 'Stale client', ['capell.pages.read'])['token'];
    $staleCopy = $token->replicate()->setRawAttributes($token->getAttributes(), true);
    RevokeAgentBridgeTokenAction::run($token);

    expect(fn (): array => RotateAgentBridgeTokenAction::run($staleCopy))
        ->toThrow(AuthorizationException::class);

    expect($token->fresh()?->isUsable())->toBeFalse();
});

it('refuses to rotate an expired token', function (): void {
    $user = User::query()->create([
        'name' => 'Expired Rotation User',
        'email' => 'expired-rotation@example.test',
        'password' => 'secret',
    ]);

    $token = CreateAgentBridgeTokenAction::run($user, 'Expired client', ['capell.pages.read'])['token'];
    $token->forceFill(['expires_at' => CarbonImmutable::now()->subMinute()])->save();

    expect(fn (): array => RotateAgentBridgeTokenAction::run($token))
        ->toThrow(AuthorizationException::class);
});

it('records every rotation in the audit trail without the new secret', function (): void {
    $user = User::query()->create([
        'name' => 'Audited Rotation User',
        'email' => 'audited-rotation@example.test',
        'password' => 'secret',
    ]);

    $token = CreateAgentBridgeTokenAction::run($user, 'Audited client', ['capell.pages.read'])['token'];
    $rotated = RotateAgentBridgeTokenAction::run($token, $user);

    $entry = CapellAgentBridgeAuditEntry::query()->where('event', 'capell_agent-bridge.token.rotated')->sole();

    expect($entry->agent_bridge_token_id)->toBe($token->getKey())
        ->and($entry->getAttribute('user_id'))->toEqual($user->getKey())
        ->and(json_encode($entry->getAttributes(), JSON_THROW_ON_ERROR))->not->toContain($rotated['plainTextToken']);
});

it('offers a permission for every built-in command a key can run, and none that opens nothing', function (): void {
    $registry = new CapellAgentBridgeCapabilityRegistry;
    (new BuiltInAgentBridgeCapabilityProvider)->registerCapabilities($registry);
    $needed = resolve(AgentBridgeMcpV1Policy::class)->allowedCapabilities($registry->all())->pluck('scope')->unique()->sort()->values()->all();
    // Everything, and reading the knowledge base, are not tied to one command.
    $offered = collect(array_keys(AgentBridgeTokensRelationManager::scopeOptions()))
        ->reject(fn (string $scope): bool => in_array($scope, ['*', RequireAgentBridgeScope::KNOWLEDGE_READ], true))
        ->sort()->values()->all();

    expect($needed)->not->toBe([])->and($offered)->toBe($needed);
});

it('names who made and who withdrew a key in the history, once and without its secret', function (): void {
    $owner = User::query()->create(['name' => 'Key Owner', 'email' => 'key-owner@example.test', 'password' => 'secret']);
    $administrator = User::query()->create(['name' => 'Key Administrator', 'email' => 'key-administrator@example.test', 'password' => 'secret']);
    $this->actingAs($administrator);

    $created = CreateAgentBridgeTokenAction::run($owner, 'Office client', ['capell.pages.read']);
    RevokeAgentBridgeTokenAction::run($created['token']);
    RevokeAgentBridgeTokenAction::run($created['token']->refresh());

    $entries = CapellAgentBridgeAuditEntry::query()->orderBy('id')->get();

    expect($entries->pluck('event')->all())->toBe(['capell_agent-bridge.token.created', 'capell_agent-bridge.token.revoked'])
        ->and($entries->pluck('agent_bridge_token_id')->unique()->all())->toBe([$created['token']->getKey()])
        ->and($entries->pluck('user_id')->unique()->all())->toEqual([$administrator->getKey()])
        ->and($entries->toJson())->not->toContain($created['plainTextToken']);
});
