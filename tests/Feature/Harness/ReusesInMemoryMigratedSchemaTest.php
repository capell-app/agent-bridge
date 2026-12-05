<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

// These tests run in order in one process: each checks what the previous test left for the harness to reuse.

it('migrates the in-memory schema for the first test of the file', function (): void {
    $GLOBALS['agentBridgeSchemaPdo'] = DB::connection()->getPdo();

    DB::table('migrations')->insert(['migration' => 'reuse_marker', 'batch' => 99]);

    expect(DB::table('migrations')->where('migration', 'reuse_marker')->exists())->toBeTrue();
});

it('reuses the migrated database and rolls back the previous test', function (): void {
    expect(DB::connection()->getPdo())->toBe($GLOBALS['agentBridgeSchemaPdo'])
        ->and(DB::table('migrations')->where('migration', 'reuse_marker')->exists())->toBeFalse()
        ->and(DB::table('migrations')->count())->toBeGreaterThan(0);
});

it('commits its transaction so the next test cannot reuse the database', function (): void {
    DB::table('migrations')->insert(['migration' => 'committed_marker', 'batch' => 99]);
    DB::commit();

    expect(DB::connection()->transactionLevel())->toBe(0);
});

it('migrates a fresh database after a test committed', function (): void {
    expect(DB::connection()->getPdo())->not->toBe($GLOBALS['agentBridgeSchemaPdo'])
        ->and(DB::table('migrations')->where('migration', 'committed_marker')->exists())->toBeFalse();

    unset($GLOBALS['agentBridgeSchemaPdo']);
});
