<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Upgrade;

use Capell\Core\Contracts\UpgradeTaskContract;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Models\CapellExtension;
use Override;

/**
 * Composer swaps Agent Bridge Pro for Agent Bridge, but a site's installed record still names Agent Bridge Pro, and a
 * record with no package behind it shows as drift on the extensions screen. This clears that record. Agent Bridge Pro
 * needed Agent Bridge, so Agent Bridge is already installed and its abilities follow the tool's permissions.
 */
final class RetireAgentBridgeProRecordUpgradeTask implements UpgradeTaskContract
{
    public const string TAG = 'capell.upgrade-tasks';

    /** @var list<string> */
    public const array FORMER_PACKAGES = ['capell-app/agent-bridge-pro'];

    #[Override]
    public function label(): string
    {
        return (string) __('capell-agent-bridge::admin.upgrade_retire_agent_bridge_pro');
    }

    #[Override]
    public function run(UpgradeContext $context): bool
    {
        CapellExtension::query()
            ->whereIn('composer_name', self::FORMER_PACKAGES)
            ->get()
            ->each(static fn (CapellExtension $extension): ?bool => $extension->delete());

        return true;
    }
}
