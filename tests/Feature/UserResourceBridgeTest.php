<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Bridges\UserResourceBridge;
use Capell\Admin\Data\Bridges\AdminBridgeContextData;
use Capell\Admin\Data\Schemas\UserSchemaContextData;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Support\Bridges\AdminBridgeRegistrar;
use Capell\Admin\Support\CapellAdminManager;
use Capell\Admin\Support\Extensions\ExtensionManagementSurfaceRegistry;
use Capell\Admin\Support\Extensions\ExtensionPageRegistry;
use Capell\AgentBridge\Bridges\AgentBridgeAdminBridge;
use Capell\AgentBridge\Extenders\AgentBridgeUserSchemaExtender;
use Capell\AgentBridge\Filament\Pages\CapellAgentBridgePromptBuilderPage;
use Capell\AgentBridge\Filament\Resources\Users\RelationManagers\AgentBridgeAuditEntriesRelationManager;
use Capell\AgentBridge\Filament\Resources\Users\RelationManagers\AgentBridgeConfirmationsRelationManager;
use Capell\AgentBridge\Filament\Resources\Users\RelationManagers\AgentBridgeTokensRelationManager;
use Capell\AgentBridge\Models\CapellAgentBridgeAuditEntry;
use Capell\AgentBridge\Models\CapellAgentBridgeConfirmation;
use Capell\AgentBridge\Models\CapellAgentBridgeToken;
use Capell\AgentBridge\Providers\AgentBridgeServiceProvider;
use Capell\AgentBridge\Tests\Fixtures\LegacyAgentBridgeAdminHost;
use Capell\AgentBridge\Tests\Fixtures\User;
use Capell\Core\Actions\RuntimeRefresh\RefreshInstalledPackageRuntimeAction;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Settings\SettingsSchemaRegistry;
use Capell\Tests\Support\InstalledRuntimeParity;
use Capell\Tests\Support\InstalledRuntimeState;
use Capell\Tests\Support\InstalledRuntimeTestCase;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Spatie\LaravelSettings\Migrations\SettingsMigrator;

function createAgentBridgeUser(string $email): User
{
    return User::query()->create([
        'name' => 'Agent Bridge User',
        'email' => $email,
        'password' => 'secret',
    ]);
}

function resetAgentBridgeAdminBridgeState(): void
{
    app()->forgetInstance(CapellAdminManager::class);
    app()->forgetInstance(ExtensionPageRegistry::class);
    app()->singleton(ExtensionPageRegistry::class, fn (): ExtensionPageRegistry => new ExtensionPageRegistry);
    CapellAdmin::clearResolvedInstance(CapellAdminManager::class);
    CapellAdmin::clearAdminSurfaceContributions();
}

function createAgentBridgeTokenFor(Model $user, string $name, string $plainTextToken, ?DateTimeInterface $expiresAt = null): CapellAgentBridgeToken
{
    $token = new CapellAgentBridgeToken([
        'name' => $name,
        'token_hash' => CapellAgentBridgeToken::hashPlainTextToken($plainTextToken),
        'scopes' => ['capell.pages.read'],
        'expires_at' => $expiresAt,
    ]);

    $token->user()->associate($user);
    $token->save();

    return $token;
}

it('supports every user context even when an old install stored the bridge as off', function (): void {
    resolve(SettingsMigrator::class)->add('agent_bridge.enable_user_resource_bridge', false);

    expect((new AgentBridgeUserSchemaExtender)->supports(UserSchemaContextData::forCreate()))->toBeTrue();
});

it('no longer ships an agent bridge settings group', function (): void {
    $surfaces = resolve(ExtensionManagementSurfaceRegistry::class)
        ->surfacesForPackage(AgentBridgeServiceProvider::$packageName);

    expect(resolve(SettingsSchemaRegistry::class)->getSettingsClass('agent_bridge'))->toBeNull()
        ->and(collect($surfaces)->pluck('settingsGroup')->filter()->all())->toBe([]);
});

it('deletes the stored user bridge setting', function (): void {
    $settingsMigrator = resolve(SettingsMigrator::class);
    $settingsMigrator->add('agent_bridge.enable_user_resource_bridge', false);

    $migration = require dirname(__DIR__, 2) . '/database/settings/2026_12_10_000001_delete_agent_bridge_single_value_settings.php';
    $migration->up();
    $migration->up();

    expect($settingsMigrator->exists('agent_bridge.enable_user_resource_bridge'))->toBeFalse();
});

it('tags the user resource bridge when the admin bridge host exists', function (): void {
    $taggedBridges = iterator_to_array(app()->tagged(UserResourceBridge::TAG));

    expect(collect($taggedBridges)->contains(fn (object $bridge): bool => $bridge instanceof AgentBridgeUserSchemaExtender))->toBeTrue();
});

it('registers the current agent bridge admin surface', function (): void {
    resetAgentBridgeAdminBridgeState();

    (new AgentBridgeAdminBridge)->register(
        resolve(AdminBridgeRegistrar::class),
        AdminBridgeContextData::forPackage(AgentBridgeServiceProvider::$packageName),
    );

    expect(resolve(ExtensionPageRegistry::class)->get(AgentBridgeServiceProvider::$packageName))
        ->toBe(CapellAgentBridgePromptBuilderPage::class)
        ->and(collect(app()->tagged(UserResourceBridge::TAG))->contains(
            fn (object $bridge): bool => $bridge instanceof AgentBridgeUserSchemaExtender,
        ))->toBeTrue();
});

it('keeps the legacy admin fallback when the bridge host is unavailable', function (): void {
    InstalledRuntimeState::run(function (): void {
        $application = InstalledRuntimeTestCase::boot(
            InstalledRuntimeParity::manifest('agent-bridge'),
            false,
            sourceRoot: dirname(__DIR__, 2),
        );
        $host = new LegacyAgentBridgeAdminHost(resolve(CapellAdminManager::class));
        CapellAdmin::swap($host);
        InstalledRuntimeTestCase::prepareLateInstallMigrations($application);
        CapellCore::markPackageInstalled(AgentBridgeServiceProvider::$packageName);
        RefreshInstalledPackageRuntimeAction::run(
            CapellCore::getPackage(AgentBridgeServiceProvider::$packageName),
        );

        expect($host->legacy->extensionPages[AgentBridgeServiceProvider::$packageName] ?? [])
            ->toContain(CapellAgentBridgePromptBuilderPage::class)
            ->and(collect($application->tagged(UserResourceBridge::TAG))->contains(
                fn (object $bridge): bool => $bridge instanceof AgentBridgeUserSchemaExtender,
            ))->toBeTrue();
    });
});

it('scopes tokens confirmations and audit entries to the edited user', function (): void {
    $editedUser = createAgentBridgeUser('edited@example.test');
    $otherUser = createAgentBridgeUser('other@example.test');
    $editedToken = createAgentBridgeTokenFor($editedUser, 'Edited token', 'edited-token');
    $otherToken = createAgentBridgeTokenFor($otherUser, 'Other token', 'other-token');

    $editedConfirmation = new CapellAgentBridgeConfirmation;
    $editedConfirmation->forceFill([
        'token' => str_repeat('a', 64),
        'agent_bridge_token_id' => $editedToken->getKey(),
        'capability_key' => 'capell.pages.update_draft',
        'scope' => 'capell.pages.write',
        'payload_hash' => str_repeat('b', 64),
        'payload' => ['page' => 1],
        'preview' => ['ok' => true],
        'expires_at' => now()->addMinutes(10),
    ]);
    $editedConfirmation->user()->associate($editedUser);
    $editedConfirmation->save();

    $otherConfirmation = new CapellAgentBridgeConfirmation;
    $otherConfirmation->forceFill([
        'token' => str_repeat('c', 64),
        'agent_bridge_token_id' => $otherToken->getKey(),
        'capability_key' => 'capell.pages.update_draft',
        'scope' => 'capell.pages.write',
        'payload_hash' => str_repeat('d', 64),
        'payload' => ['page' => 2],
        'preview' => ['ok' => true],
        'expires_at' => now()->addMinutes(10),
    ]);
    $otherConfirmation->user()->associate($otherUser);
    $otherConfirmation->save();

    $editedAuditEntry = new CapellAgentBridgeAuditEntry;
    $editedAuditEntry->forceFill([
        'agent_bridge_token_id' => $editedToken->getKey(),
        'event' => 'capell_agent-bridge.pages.updated',
    ]);
    $editedAuditEntry->user()->associate($editedUser);
    $editedAuditEntry->save();

    $otherAuditEntry = new CapellAgentBridgeAuditEntry;
    $otherAuditEntry->forceFill([
        'agent_bridge_token_id' => $otherToken->getKey(),
        'event' => 'capell_agent-bridge.pages.updated',
    ]);
    $otherAuditEntry->user()->associate($otherUser);
    $otherAuditEntry->save();

    expect(AgentBridgeTokensRelationManager::scopedQueryForUser(CapellAgentBridgeToken::query(), $editedUser)->pluck('name')->all())->toBe(['Edited token'])
        ->and(count(AgentBridgeConfirmationsRelationManager::scopedQueryForUser(CapellAgentBridgeConfirmation::query(), $editedUser)->pluck('id')->all()))->toBe(1)
        ->and(count(AgentBridgeAuditEntriesRelationManager::scopedQueryForUser(CapellAgentBridgeAuditEntry::query(), $editedUser)->pluck('id')->all()))->toBe(1);
});

it('builds user bridge relation manager tables with scoped queries', function (): void {
    $editedUser = createAgentBridgeUser('relation-manager-edited@example.test');
    $otherUser = createAgentBridgeUser('relation-manager-other@example.test');
    $editedToken = createAgentBridgeTokenFor($editedUser, 'Edited token', 'edited-token');
    createAgentBridgeTokenFor($otherUser, 'Other token', 'other-token');

    $confirmation = new CapellAgentBridgeConfirmation;
    $confirmation->forceFill([
        'token' => str_repeat('a', 64),
        'agent_bridge_token_id' => $editedToken->getKey(),
        'capability_key' => 'capell.pages.update_draft',
        'scope' => 'capell.pages.write',
        'payload_hash' => str_repeat('b', 64),
        'payload' => ['page' => 1],
        'preview' => ['ok' => true],
        'expires_at' => now()->addMinutes(10),
    ]);
    $confirmation->user()->associate($editedUser);
    $confirmation->save();

    $auditEntry = new CapellAgentBridgeAuditEntry;
    $auditEntry->forceFill([
        'agent_bridge_token_id' => $editedToken->getKey(),
        'event' => 'capell_agent-bridge.pages.updated',
    ]);
    $auditEntry->user()->associate($editedUser);
    $auditEntry->save();

    expect(agentBridgeRelationManagerQuery(new AgentBridgeTokensRelationManager, $editedUser)->pluck('name')->all())
        ->toBe(['Edited token'])
        ->and(agentBridgeRelationManagerQuery(new AgentBridgeConfirmationsRelationManager, $editedUser)->pluck('capability_key')->all())
        ->toBe(['capell.pages.update_draft'])
        ->and(agentBridgeRelationManagerQuery(new AgentBridgeAuditEntriesRelationManager, $editedUser)->pluck('event')->all())
        ->toBe(['capell_agent-bridge.pages.updated']);
});

/**
 * @return Builder<Model>
 */
function agentBridgeRelationManagerQuery(RelationManager $relationManager, Model $ownerRecord): Builder
{
    $relationManager->ownerRecord = $ownerRecord;

    $query = $relationManager->table(Table::make($relationManager))->getQuery();

    throw_unless($query instanceof Builder, RuntimeException::class, 'Expected relation manager table to expose an Eloquent query.');

    return $query;
}

it('summarizes token status without exposing token secrets', function (): void {
    $user = createAgentBridgeUser('safe@example.test');
    $plainTextToken = 'cagent-bridge_plain-secret';
    $token = createAgentBridgeTokenFor($user, 'Safe token', $plainTextToken, now()->addDay());
    $token->forceFill(['last_used_at' => now()->subHour()])->save();

    $summary = (new AgentBridgeUserSchemaExtender)->summarizeUserActivity($user);
    $summaryText = implode(' ', array_map(strval(...), $summary));

    expect($summary)->toMatchArray([
        'tokens' => 1,
        'active' => 1,
        'expired' => 0,
    ])->and($summaryText)->not->toContain($plainTextToken)
        ->and($summaryText)->not->toContain($token->token_hash);
});

it('does not count a withdrawn token as active or as the next to expire', function (): void {
    $user = createAgentBridgeUser('withdrawn@example.test');
    $token = createAgentBridgeTokenFor($user, 'Withdrawn token', 'withdrawn-token', now()->addDay());
    $token->forceFill(['is_enabled' => false, 'revoked_at' => now()])->save();

    expect((new AgentBridgeUserSchemaExtender)->summarizeUserActivity($user))->toMatchArray([
        'tokens' => 1,
        'active' => 0,
        'expired' => 0,
        'next_expiry' => '-',
    ]);
});

it('extends user sidebar components and relation managers for persisted users', function (): void {
    $user = createAgentBridgeUser('sidebar@example.test');
    $expiredToken = createAgentBridgeTokenFor($user, 'Expired token', 'expired-token', now()->subDay());

    $usedConfirmation = new CapellAgentBridgeConfirmation;
    $usedConfirmation->forceFill([
        'token' => str_repeat('e', 64),
        'agent_bridge_token_id' => $expiredToken->getKey(),
        'capability_key' => 'capell.pages.update_draft',
        'scope' => 'capell.pages.write',
        'payload_hash' => str_repeat('f', 64),
        'payload' => ['page' => 3],
        'preview' => ['ok' => true],
        'expires_at' => now()->addMinutes(10),
        'used_at' => now(),
    ]);
    $usedConfirmation->user()->associate($user);
    $usedConfirmation->save();

    $extender = new AgentBridgeUserSchemaExtender;
    $context = UserSchemaContextData::forEdit($user, [], 'default');

    expect($extender->extendSidebarComponents(resolve(Schema::class), $context))->toHaveCount(1)
        ->and($extender->extendRelationManagers($user, [], $context))->toContain(
            AgentBridgeTokensRelationManager::class,
            AgentBridgeConfirmationsRelationManager::class,
            AgentBridgeAuditEntriesRelationManager::class,
        )
        ->and($extender->summarizeUserActivity($user))->toMatchArray([
            'tokens' => 1,
            'confirmations' => 1,
            'approved' => 1,
            'active' => 0,
            'expired' => 1,
        ]);
});

it('shows each agent activity figure under its own label on the user edit page', function (): void {
    $user = createAgentBridgeUser('labelled@example.test');
    createAgentBridgeTokenFor($user, 'Active token', 'active-token', now()->addDay());

    $components = (new AgentBridgeUserSchemaExtender)->extendSidebarComponents(
        resolve(Schema::class),
        UserSchemaContextData::forEdit($user, [], 'default'),
    );
    $section = $components[0] ?? null;
    throw_unless($section instanceof Section, RuntimeException::class, 'Expected the agent activity section.');
    $entries = $section->getDefaultChildComponents();
    throw_unless(is_array($entries), RuntimeException::class, 'Expected the agent activity entries as a list.');
    $labels = [];

    foreach ($entries as $entry) {
        throw_unless($entry instanceof TextEntry, RuntimeException::class, 'Expected each agent activity figure to be a text entry.');
        $label = $entry->getLabel();
        $labels[] = $label instanceof Htmlable ? $label->toHtml() : (string) $label;
    }

    expect($labels)
        ->toBe(['Tokens', 'Confirmations', 'Applied', 'Audit entries', 'Active', 'Expired', 'Last used', 'Next expiry']);
});

it('does not extend sidebar components without a persisted user record', function (): void {
    $extender = new AgentBridgeUserSchemaExtender;

    expect($extender->extendSidebarComponents(resolve(Schema::class), UserSchemaContextData::forCreate()))
        ->toBe([]);
});
