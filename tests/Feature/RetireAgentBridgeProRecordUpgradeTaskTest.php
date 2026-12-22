<?php

declare(strict_types=1);

use Capell\AgentBridge\Upgrade\RetireAgentBridgeProRecordUpgradeTask;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Models\CapellExtension;

function recordAgentBridgeExtension(string $name, ExtensionStatusEnum $status): void
{
    CapellExtension::query()->updateOrCreate(['composer_name' => $name], ['name' => $name, 'status' => $status, 'installed_at' => now()]);
}

function runRetireAgentBridgeProTask(): bool
{
    return resolve(RetireAgentBridgeProRecordUpgradeTask::class)->run(new UpgradeContext(composerVersions: [], ledgerVersions: [], appliedStepIds: []));
}

it('is run by capell:upgrade', function (): void {
    $tasks = array_map(static fn (object $task): string => $task::class, iterator_to_array(app()->tagged('capell.upgrade-tasks')));

    expect($tasks)->toContain(RetireAgentBridgeProRecordUpgradeTask::class)
        ->and(resolve(RetireAgentBridgeProRecordUpgradeTask::class)->label())->not->toContain('::');
});

it('clears the old Agent Bridge Pro record and leaves Agent Bridge as it was', function (ExtensionStatusEnum $former, ExtensionStatusEnum $current): void {
    recordAgentBridgeExtension('capell-app/agent-bridge-pro', $former);
    recordAgentBridgeExtension('capell-app/agent-bridge', $current);
    recordAgentBridgeExtension('capell-app/unrelated', ExtensionStatusEnum::Enabled);

    expect(runRetireAgentBridgeProTask())->toBeTrue()
        ->and(CapellExtension::query()->where('composer_name', 'capell-app/agent-bridge-pro')->exists())->toBeFalse()
        ->and(CapellExtension::query()->where('composer_name', 'capell-app/agent-bridge')->value('status'))->toBe($current)
        ->and(CapellExtension::query()->where('composer_name', 'capell-app/unrelated')->exists())->toBeTrue();
})->with([
    'both on' => [ExtensionStatusEnum::Enabled, ExtensionStatusEnum::Enabled],
    'Pro off' => [ExtensionStatusEnum::Disabled, ExtensionStatusEnum::Enabled],
    'Agent Bridge off' => [ExtensionStatusEnum::Enabled, ExtensionStatusEnum::Disabled],
]);

it('does nothing on a site that never had Agent Bridge Pro', function (): void {
    recordAgentBridgeExtension('capell-app/agent-bridge', ExtensionStatusEnum::Enabled);
    $before = CapellExtension::query()->orderBy('composer_name')->get(['composer_name', 'status'])->toArray();

    expect(runRetireAgentBridgeProTask())->toBeTrue()
        ->and(CapellExtension::query()->orderBy('composer_name')->get(['composer_name', 'status'])->toArray())->toBe($before);
});

it('covers every package that Composer replaces', function (): void {
    $composer = capell_json_file_array(dirname(__DIR__, 2) . '/composer.json');
    $replaced = data_get($composer, 'replace');
    assert(is_array($replaced));

    expect(RetireAgentBridgeProRecordUpgradeTask::FORMER_PACKAGES)->toEqualCanonicalizing(array_keys($replaced));
});
