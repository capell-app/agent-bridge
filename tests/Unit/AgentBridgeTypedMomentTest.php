<?php

declare(strict_types=1);

use Capell\AgentBridge\Actions\InterpretAgentBridgeCommandAction;
use Capell\AgentBridge\Support\AgentBridgeTypedMoment;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-11 12:00:00', 'UTC'));
});

it('reads a day and a time in the order people type them', function (string $typed, string $moment): void {
    // Bug caught: PHP reads "09:00 tomorrow" as midnight, nine hours too early.
    expect(AgentBridgeTypedMoment::read($typed, 'America/New_York')?->toIso8601String())->toBe($moment);
})->with([
    ['09:00 tomorrow', '2027-01-12T09:00:00-05:00'],
    ['tomorrow at 09:00', '2027-01-12T09:00:00-05:00'],
    ['9:30 pm tomorrow', '2027-01-12T21:30:00-05:00'],
    ['midnight on 1 September 2027', '2027-09-01T00:00:00-04:00'],
    ['1 September 2027 at 09:00', '2027-09-01T09:00:00-04:00'],
    ['2027-01-12 09:00', '2027-01-12T09:00:00-05:00'],
    ['2027-01-12T09:00:00+01:00', '2027-01-12T09:00:00+01:00'],
]);

it('reads no time in words that hold none', function (string $typed): void {
    expect(AgentBridgeTypedMoment::read($typed, 'UTC'))->toBeNull();
})->with(['soon', 'when Anna is back', '25:00 tomorrow', '09:75 tomorrow', '13pm tomorrow']);

it('understands the examples it gives for scheduling a page', function (string $example, string $capability, string $field): void {
    $sentence = (string) __('capell-agent-bridge::admin.capability_examples.' . $example . '.0', locale: 'en');
    $plan = InterpretAgentBridgeCommandAction::run($sentence);
    $typed = $plan->payload[$field] ?? null;

    expect($plan->capabilityKey)->toBe($capability)
        ->and(AgentBridgeTypedMoment::read(is_string($typed) ? $typed : '', 'UTC')?->isFuture())->toBeTrue();
})->with([
    ['pages_schedule_publish', 'capell.pages.schedule_publish', 'publish_at'],
    ['pages_schedule_unpublish', 'capell.pages.schedule_unpublish', 'unpublish_at'],
]);
