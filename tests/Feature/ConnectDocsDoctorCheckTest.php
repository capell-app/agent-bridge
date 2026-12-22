<?php

declare(strict_types=1);

use Capell\AgentBridge\Health\AgentBridgeHealthCheck;

$docs = static fn (string $name): string => (string) file_get_contents(dirname(__DIR__, 2) . '/docs/' . $name);

it('sends the connecting operator to the doctor check by the name capell:doctor lists it under', function () use ($docs): void {
    $page = $docs('connect-claude-code.md');

    expect($page)
        ->toContain('capell:doctor')
        ->toContain('"' . AgentBridgeHealthCheck::checkConnectivity()->label . '"');
});

it('names no Agent Bridge doctor check that capell:doctor does not list', function () use ($docs): void {
    $label = AgentBridgeHealthCheck::checkConnectivity()->label;

    foreach (['connect-claude-code.md', 'connect-cursor.md'] as $name) {
        preg_match_all('/"(Agent Bridge:[^"]+)"/', $docs($name), $named);

        expect(array_values(array_diff($named[1], [$label])))->toBe([]);
    }
});
