<?php

declare(strict_types=1);

use Capell\AgentBridge\Console\Commands\AgentConnectCommand;
use Capell\AgentBridge\Console\Commands\PruneAgentBridgeAuditEntriesCommand;
use Capell\AgentBridge\Extenders\AgentBridgeUserSchemaExtender;
use Capell\AgentBridge\Filament\Pages\CapellAgentBridgePromptBuilderPage;
use Capell\AgentBridge\Filament\Settings\AgentBridgeSettingsSchema;
use Capell\AgentBridge\Health\AgentBridgeHealthCheck;
use Capell\AgentBridge\Manifest\AgentBridgeAdminPageContribution;
use Capell\AgentBridge\Manifest\AgentBridgeAuditPruneScheduleContribution;
use Capell\AgentBridge\Manifest\AgentBridgeBuiltInCapabilitiesContribution;
use Capell\AgentBridge\Manifest\AgentBridgeConsoleCommandsContribution;
use Capell\AgentBridge\Manifest\AgentBridgeMigrationsContribution;
use Capell\AgentBridge\Manifest\AgentBridgeModelsContribution;
use Capell\AgentBridge\Manifest\AgentBridgeRoutesContribution;
use Capell\AgentBridge\Manifest\AgentBridgeSettingsContribution;
use Capell\AgentBridge\Manifest\AgentBridgeUserSchemaExtenderContribution;
use Capell\AgentBridge\Models\CapellAgentBridgeAuditEntry;
use Capell\AgentBridge\Models\CapellAgentBridgeConfirmation;
use Capell\AgentBridge\Models\CapellAgentBridgeMediaUpload;
use Capell\AgentBridge\Models\CapellAgentBridgeSavedPrompt;
use Capell\AgentBridge\Models\CapellAgentBridgeToken;
use Capell\AgentBridge\Settings\AgentBridgeSettings;
use Capell\Core\Contracts\Extensions\ChecksExtensionHealth;
use Capell\Core\Contracts\Extensions\ExtensionContribution;
use Capell\Core\Contracts\Extensions\RegistersExtensionRoute;
use Capell\Core\Contracts\Extensions\RegistersExtensionSetting;
use Capell\Core\Contracts\Extensions\RunsExtensionMigration;
use Capell\Core\Contracts\Extensions\RunsScheduledExtensionJob;
use Capell\Core\Support\Manifest\ManifestValidator;
use Illuminate\Support\Facades\File;

describe('agent-bridge capell.json manifest', function (): void {
    $packagePath = dirname(__DIR__, 2);

    $manifest = fn (): array => manifestJsonFileArray($packagePath . '/capell.json');

    $composer = fn (): array => manifestJsonFileArray($packagePath . '/composer.json');

    $screenshotsContract = fn (): array => manifestJsonFileArray($packagePath . '/docs/screenshots.json');

    it('uses buyer-facing app extension content', function () use ($manifest, $composer): void {
        $manifestData = $manifest();
        $composerData = $composer();

        $marketplace = manifestMarketplace($manifestData);
        $marketplaceSummary = manifestString($marketplace, 'summary');

        expect($manifestData['description'])->toContain('personal keys')
            ->and($manifestData['description'])->toContain('preview')
            ->and($marketplaceSummary)->toContain('personal keys')
            ->and($marketplaceSummary)->toContain('record of every action')
            ->and($composerData['description'])->toContain('audit log')
            ->and($composerData['keywords'])->toContain('model-context-protocol')
            ->and($composerData['keywords'])->toContain('scoped-access');
    });

    it('declares only buyer-facing generated screenshots for marketplace display', function () use ($manifest): void {
        $manifestData = $manifest();
        $screenshots = manifestScreenshots($manifestData);

        $screenshotPaths = collect($screenshots)
            ->pluck('path')
            ->values()
            ->all();

        expect($screenshotPaths)->toBe([
            'docs/screenshots/agent-bridge-prompt-builder-page.png',
            'docs/screenshots/agent-bridge-prompt-builder-page-dark.png',
        ]);
    });

    it('keeps duplicated runner captures out of required marketplace screenshot slots', function () use ($screenshotsContract): void {
        $contractData = $screenshotsContract();
        $entries = collect(manifestEntries($contractData))->keyBy('id');

        foreach ([
            'capability-preview-and-confirmation-flow',
            'audit-entry-review',
        ] as $blockedEntryId) {
            $entry = $entries->get($blockedEntryId);

            throw_unless(is_array($entry), RuntimeException::class, sprintf('Missing Agent Bridge screenshot entry [%s].', $blockedEntryId));

            expect($entry['required'] ?? null)->toBeFalse()
                ->and($entry['notes'] ?? '')->toContain('Blocked from marketplace promotion')
                ->and($entry['notes'] ?? '')->toContain('duplicates the prompt builder');
        }
    });

    it('keeps the native settings capture optional, outside the marketplace catalogue and on the extension management surface', function () use ($screenshotsContract, $manifest): void {
        $entries = collect(manifestEntries($screenshotsContract()))->keyBy('id');
        $entry = $entries->get('agent-bridge-server-health-output');
        throw_unless(is_array($entry), RuntimeException::class, 'Missing Agent Bridge settings capture.');

        expect($entry['required'] ?? null)->toBeFalse()
            ->and($entry['url'] ?? '')->toContain('/admin/extensions?manage=capell-app%2Fagent-bridge&surface=agent_bridge')
            ->and($entry['colorSchemes'] ?? [])->toBe(['light', 'dark'])
            ->and($entry['notes'] ?? '')->not->toContain('Blocked from marketplace promotion');

        $marketplacePaths = collect(manifestScreenshots($manifest()))->pluck('path')->all();
        expect($marketplacePaths)->not->toContain('docs/screenshots/agent-bridge-server-health-output.png', 'docs/screenshots/agent-bridge-server-health-output-dark.png');
    });

    it('keeps the accepted token capture optional and outside the marketplace catalogue', function () use ($screenshotsContract, $manifest, $packagePath): void {
        $entries = collect(manifestEntries($screenshotsContract()))->keyBy('id');
        $entry = $entries->get('token-management-or-setup-surface');
        throw_unless(is_array($entry), RuntimeException::class, 'Missing Agent Bridge token capture.');

        expect($entry['required'] ?? null)->toBeFalse()
            ->and($entry['fullPage'] ?? null)->toBeFalse()
            ->and($entry['notes'] ?? '')->not->toContain('Blocked from marketplace promotion');
        $marketplacePaths = collect(manifestScreenshots($manifest()))->pluck('path')->all();
        expect($marketplacePaths)->not->toContain('docs/screenshots/token-management-or-setup-surface.png', 'docs/screenshots/token-management-or-setup-surface-dark.png');

        $receipt = manifestJsonFileArray(dirname($packagePath, 2) . '/docs/screenshot-receipts/recapture-2026-10-06/agent-bridge--token-management-or-setup-surface.json');
        $provenance = $receipt['provenance'] ?? null;
        throw_unless(is_array($provenance), RuntimeException::class, 'Missing token capture provenance.');
        $captures = $provenance['receipts'] ?? null;
        throw_unless(is_array($captures), RuntimeException::class, 'Missing token capture receipts.');
        expect($captures)->toHaveCount(2);
        foreach ($captures as $capture) {
            throw_unless(is_array($capture), RuntimeException::class, 'Invalid token capture receipt.');
            $output = $capture['output'] ?? null;
            $settings = $capture['capture'] ?? null;
            throw_unless(is_array($output) && is_array($settings), RuntimeException::class, 'Missing token capture output or settings.');
            $path = $output['path'] ?? null;
            $sha256 = $output['sha256'] ?? null;
            throw_unless(is_string($path) && is_string($sha256), RuntimeException::class, 'Invalid token capture output path or hash.');
            expect($capture['acceptance'] ?? null)->toBe('accepted')
                ->and($settings['fullPage'] ?? null)->toBeFalse()
                ->and(File::exists(dirname($packagePath, 2) . '/' . $path))->toBeTrue()
                ->and(hash_file('sha256', dirname($packagePath, 2) . '/' . $path))->toBe($sha256);
        }
    });

    it('keeps marketplace screenshots readable and backed by files', function () use ($manifest, $packagePath): void {
        $manifestData = $manifest();

        foreach (manifestScreenshots($manifestData) as $screenshot) {
            $path = manifestString($screenshot, 'path');
            $alt = manifestString($screenshot, 'alt');
            $caption = manifestString($screenshot, 'caption');

            expect($path)->toStartWith('docs/screenshots/')
                ->and(File::exists($packagePath . '/' . $path))->toBeTrue()
                ->and(strlen(trim($alt)))->toBeGreaterThanOrEqual(12)
                ->and(strlen(trim($caption)))->toBeGreaterThanOrEqual(12);
        }
    });

    it('declares shipped extension contributions', function () use ($packagePath): void {
        $manifestData = capell_json_file_array($packagePath . '/capell.json');
        $composerData = capell_json_file_array($packagePath . '/composer.json');
        $contributions = data_get($manifestData, 'contributes');

        throw_unless(is_array($contributions), RuntimeException::class, 'Expected Agent Bridge manifest contributions.');

        (new ManifestValidator)->validate($manifestData, $composerData, 'capell-app/agent-bridge', $packagePath . '/capell.json');

        expect($manifestData)
            ->toHaveKey('manifest-version', 3)
            ->toHaveKey('name', 'capell-app/agent-bridge')
            ->toHaveKey('namespace', 'Capell\\AgentBridge')
            ->and(data_get($manifestData, 'database.requiredTables', []))->toBe([
                'capell_agent_bridge_tokens',
                'capell_agent_bridge_confirmations',
                'capell_agent_bridge_audit_entries',
                'capell_agent_bridge_saved_prompts',
                'capell_agent_bridge_media_uploads',
            ])
            ->and(data_get($manifestData, 'commands.pruneAudit'))->toBe('capell:agent-bridge-prune-audit')
            ->and(data_get($manifestData, 'commands.connect'))->toBe('capell:agent:connect')
            ->and(data_get($manifestData, 'capabilities', []))->toBe(['agent-bridge', 'agent-bridge-admin'])
            ->and(data_get($manifestData, 'settings'))->toBe([AgentBridgeSettings::class])
            ->and(data_get($manifestData, 'security.publicSurface.tokenizedRoutes', []))->toContain('POST /agent-bridge/capell')
            ->and(data_get($manifestData, 'security.publicSurface.throttledRoutes', []))->toContain('POST /agent-bridge/capell')
            ->and(data_get($manifestData, 'security.sensitiveData.hashedTokenFields', []))->toContain('capell_agent_bridge_confirmations.token')
            ->and(data_get($manifestData, 'security.sensitiveData.plaintextJustifications', []))->toBe([])
            ->and(data_get($manifestData, 'healthChecks.0.class'))->toBe(AgentBridgeHealthCheck::class)
            ->and(data_get($manifestData, 'contributionTraceability.deferredContributions'))->toBe([]);

        expect($contributions)
            ->toContain([
                'type' => 'admin-page',
                'label' => 'Capell Agent Bridge Prompt Builder',
                'class' => AgentBridgeAdminPageContribution::class,
                'pageClass' => CapellAgentBridgePromptBuilderPage::class,
                'labelKey' => 'capell-agent-bridge::admin.prompt_builder_title',
            ])
            ->toContain([
                'type' => 'schema-extender',
                'class' => AgentBridgeUserSchemaExtenderContribution::class,
                'extenderClass' => AgentBridgeUserSchemaExtender::class,
                'tag' => 'capell-admin:user-schema-extenders',
            ])
            ->toContain([
                'type' => 'model',
                'class' => AgentBridgeModelsContribution::class,
                'modelClasses' => [
                    CapellAgentBridgeToken::class,
                    CapellAgentBridgeConfirmation::class,
                    CapellAgentBridgeAuditEntry::class,
                    CapellAgentBridgeSavedPrompt::class,
                    CapellAgentBridgeMediaUpload::class,
                ],
            ])
            ->toContain([
                'type' => 'route',
                'class' => AgentBridgeRoutesContribution::class,
                'routes' => [
                    'capell-agent-bridge.home',
                    'agent-bridge/capell/knowledge',
                    'agent-bridge/capell',
                ],
                'defaultEnabledRoutes' => ['agent-bridge/capell'],
            ])
            ->toContain([
                'type' => 'setting',
                'class' => AgentBridgeSettingsContribution::class,
                'settingsClass' => AgentBridgeSettings::class,
                'settingsGroup' => 'agent_bridge',
                'settingsSchema' => AgentBridgeSettingsSchema::class,
            ])
            ->toContain([
                'type' => 'migration',
                'class' => AgentBridgeMigrationsContribution::class,
                'tables' => [
                    'capell_agent_bridge_tokens',
                    'capell_agent_bridge_confirmations',
                    'capell_agent_bridge_audit_entries',
                    'capell_agent_bridge_saved_prompts',
                    'capell_agent_bridge_media_uploads',
                ],
                'migrationFiles' => [
                    '2026_05_10_190840_01_create_capell_agent-bridge_tokens_table',
                    '2026_05_10_190840_02_create_capell_agent-bridge_confirmations_table',
                    '2026_05_10_190840_03_create_capell_agent-bridge_audit_entries_table',
                    '2026_05_27_000001_create_capell_agent-bridge_saved_prompts_table',
                    '2026_07_09_000001_add_ip_address_hash_to_agent_bridge_audit_entries_table',
                    '2026_07_10_000001_drop_plaintext_ip_from_agent_bridge_audit_entries_table',
                    '2026_07_20_000001_create_capell_agent_bridge_media_uploads_table',
                    '2026_09_29_120000_remove_implicit_timestamp_updates_from_agent_bridge',
                    '2026_11_12_000001_hash_created_from_ip_on_agent_bridge_tokens_table',
                    '2026_11_12_000002_bound_agent_bridge_tokens_without_expiry',
                    '2026_11_13_000001_add_human_approval_to_agent_bridge_confirmations_table',
                    '2026_11_13_000002_add_limits_to_agent_bridge_tokens_table',
                    '2026_11_13_000003_add_revert_points_to_agent_bridge_audit_entries_table',
                    '2026_12_06_000001_shorten_prefixed_agent_bridge_index_names',
                ],
            ])
            ->toContain([
                'type' => 'console-command',
                'class' => AgentBridgeConsoleCommandsContribution::class,
                'commands' => ['capell:agent-bridge-prune-audit', 'capell:agent:connect'],
                'commandClasses' => [PruneAgentBridgeAuditEntriesCommand::class, AgentConnectCommand::class],
            ])
            ->toContain([
                'type' => 'scheduled-job',
                'class' => AgentBridgeAuditPruneScheduleContribution::class,
                'command' => 'capell:agent-bridge-prune-audit',
                'name' => 'capell-agent-bridge-prune-audit',
                'frequency' => 'daily',
                'retentionDaysConfig' => 'capell-agent-bridge.audit_retention_days',
            ])
            ->toContain([
                'type' => 'agent-capability',
                'class' => AgentBridgeBuiltInCapabilitiesContribution::class,
                'capabilities' => [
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
                    'capell.sites.structure',
                    'capell.sites.open_editor',
                    'capell.media.upload',
                    'capell.admin.page_properties.read',
                    'capell.admin.term_properties.read',
                    'capell.admin.page_agent_readiness.read',
                    'capell.admin.site_agent_readiness.read',
                    'capell.admin.blueprints.read',
                    'capell.admin.page_draft.save',
                ],
                'requiresPreviewConfirmation' => true,
            ])
            ->toContain([
                'type' => 'health-check',
                'class' => AgentBridgeHealthCheck::class,
            ]);

        expect(class_implements(AgentBridgeRoutesContribution::class))->toContain(RegistersExtensionRoute::class)
            ->and(class_implements(AgentBridgeSettingsContribution::class))->toContain(RegistersExtensionSetting::class)
            ->and(class_implements(AgentBridgeMigrationsContribution::class))->toContain(RunsExtensionMigration::class)
            ->and(class_implements(AgentBridgeAdminPageContribution::class))->toContain(ExtensionContribution::class)
            ->and(class_implements(AgentBridgeBuiltInCapabilitiesContribution::class))->toContain(ExtensionContribution::class)
            ->and(class_implements(AgentBridgeConsoleCommandsContribution::class))->toContain(ExtensionContribution::class)
            ->and(class_implements(AgentBridgeAuditPruneScheduleContribution::class))->toContain(RunsScheduledExtensionJob::class)
            ->and(class_implements(AgentBridgeModelsContribution::class))->toContain(ExtensionContribution::class)
            ->and(class_implements(AgentBridgeUserSchemaExtenderContribution::class))->toContain(ExtensionContribution::class)
            ->and(class_implements(AgentBridgeHealthCheck::class))->toContain(ChecksExtensionHealth::class);
    });

    it('documents audit retention and package-safe setup guidance', function () use ($packagePath): void {
        $readme = File::get($packagePath . '/README.md');
        $overview = File::get($packagePath . '/docs/overview.md');
        $capabilities = File::get($packagePath . '/docs/capabilities.md');

        foreach ([$readme, $overview] as $document) {
            expect($document)
                ->toContain('capell:agent-bridge-prune-audit')
                ->not->toContain('Deletion/retention behaviour: Docs gap');
        }

        // The buyer-first README states the migration step in its own words; the exact operator sentence lives in the overview.
        expect($readme)
            ->toContain('Run migrations before opening package resources or public routes.')
            ->toContain('Database changes: package migrations are declared.');
        expect($overview)
            ->toContain('Migration impact: run host migrations through the package install flow before opening package surfaces');

        expect($capabilities)
            ->toContain('capell-agent-bridge.audit_retention_days')
            ->toContain('capell-agent-bridge.routes.home')
            ->toContain('capell-agent-bridge.routes.knowledge')
            ->toContain('capell-agent-bridge.routes.site')
            ->not->toContain('capell-agent-bridge.home')
            ->not->toContain('capell-agent-bridge.knowledge');
    });
});

/**
 * @return array<string, mixed>
 */
function manifestJsonFileArray(string $path): array
{
    $decoded = json_decode(
        File::get($path),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );

    throw_unless(is_array($decoded), RuntimeException::class, sprintf('Expected [%s] to decode to an array.', $path));

    $normalized = [];

    foreach ($decoded as $key => $value) {
        if (is_string($key)) {
            $normalized[$key] = $value;
        }
    }

    return $normalized;
}

/**
 * @param  array<string, mixed>  $manifest
 * @return list<array<string, mixed>>
 */
function manifestEntries(array $manifest): array
{
    $entries = $manifest['entries'] ?? null;

    throw_unless(is_array($entries), RuntimeException::class, 'Expected manifest entries array.');

    return array_values(array_map(
        static fn (array $entry): array => $entry,
        array_filter($entries, is_array(...)),
    ));
}

/**
 * @param  array<string, mixed>  $manifest
 * @return array<string, mixed>
 */
function manifestMarketplace(array $manifest): array
{
    $marketplace = $manifest['marketplace'] ?? null;

    throw_unless(is_array($marketplace), RuntimeException::class, 'Expected marketplace manifest array.');

    $normalized = [];

    foreach ($marketplace as $key => $value) {
        if (is_string($key)) {
            $normalized[$key] = $value;
        }
    }

    return $normalized;
}

/**
 * @param  array<string, mixed>  $manifest
 * @return list<array<string, mixed>>
 */
function manifestScreenshots(array $manifest): array
{
    $screenshots = manifestMarketplace($manifest)['screenshots'] ?? null;

    throw_unless(is_array($screenshots), RuntimeException::class, 'Expected marketplace screenshots array.');

    return array_values(array_map(
        static fn (array $screenshot): array => $screenshot,
        array_filter($screenshots, is_array(...)),
    ));
}

/**
 * @param  array<string, mixed>  $values
 */
function manifestString(array $values, string $key): string
{
    $value = $values[$key] ?? null;

    return is_string($value) ? $value : '';
}
