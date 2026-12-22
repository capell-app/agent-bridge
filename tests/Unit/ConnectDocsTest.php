<?php

declare(strict_types=1);

$docs = static fn (string $name): string => (string) file_get_contents(dirname(__DIR__, 2) . '/docs/' . $name);

it('tells the connecting operator about the admin approval step', function () use ($docs): void {
    $page = $docs('connect-claude-code.md');

    expect($page)
        ->toContain('approval_required')
        ->toContain('Approve change')
        ->toContain('confirmationToken');
});
