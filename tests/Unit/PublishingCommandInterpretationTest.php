<?php

declare(strict_types=1);

use Capell\AgentBridge\Actions\InterpretAgentBridgeCommandAction;
use Capell\AgentBridge\Enums\CommandInterpretationOutcomeEnum;

it('turns publishing voice and text requests into exact capability plans', function (
    string $command,
    string $capabilityKey,
    array $payload,
): void {
    $plan = InterpretAgentBridgeCommandAction::run($command);

    expect($plan->outcome)->toBe(CommandInterpretationOutcomeEnum::Exact)
        ->and($plan->capabilityKey)->toBe($capabilityKey)
        ->and($plan->payload)->toBe($payload);
})->with([
    'clone an internal page' => [
        'Clone the Services page as Consulting',
        'capell.pages.clone',
        ['page' => 'Services', 'name' => 'Consulting', 'title' => 'Consulting'],
    ],
    'publish a page' => [
        'Publish the Launch page now',
        'capell.pages.publish_now',
        ['page' => 'Launch'],
    ],
    'schedule publication' => [
        'Schedule the Launch page to publish at 2026-08-01 09:00',
        'capell.pages.schedule_publish',
        ['page' => 'Launch', 'publish_at' => '2026-08-01 09:00'],
    ],
    'disable a page' => [
        'Disable the Launch page',
        'capell.pages.unpublish',
        ['page' => 'Launch'],
    ],
    'take a page down' => [
        'Take down the Launch page',
        'capell.pages.unpublish',
        ['page' => 'Launch'],
    ],
    'schedule unpublication' => [
        'Schedule the Launch page to unpublish at 2026-09-01 09:00',
        'capell.pages.schedule_unpublish',
        ['page' => 'Launch', 'unpublish_at' => '2026-09-01 09:00'],
    ],
    'schedule a page to come offline' => [
        'Schedule the Launch page to come offline at 18:00 next Friday.',
        'capell.pages.schedule_unpublish',
        ['page' => 'Launch', 'unpublish_at' => '18:00 next Friday'],
    ],
    'revert a page to draft' => [
        'Revert the Launch page back to draft',
        'capell.pages.revert_to_draft',
        ['page' => 'Launch'],
    ],
    'install a package' => [
        'Install the package SEO Checks',
        'capell.packages.install',
        ['package' => 'SEO Checks'],
    ],
    'clear caches' => [
        'Refresh the Capell cache',
        'capell.cache.clear',
        [],
    ], ]);
