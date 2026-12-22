<?php

declare(strict_types=1);

use Capell\AgentBridge\Health\AgentBridgeHealthCheck;
use Illuminate\Support\Facades\Artisan;

/**
 * @param  array<string, bool>  $options
 * @return array{label?: string, passed: bool, id: string, message: string, remediation: ?string}
 */
function agentBridgeDoctorCheck(array $options = []): array
{
    $path = tempnam(sys_get_temp_dir(), 'doctor');

    try {
        Artisan::call('capell:doctor', ['--json' => true, '--report-json' => $path, ...$options]);
        /** @var array{checks?: list<array{label?: string, passed: bool, id: string, message: string, remediation: ?string}>} $report */
        $report = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    } finally {
        @unlink($path);
    }

    foreach ($report['checks'] ?? [] as $check) {
        if (($check['label'] ?? null) === 'Agent Bridge: agents can connect') {
            return $check;
        }
    }

    throw new RuntimeException('capell:doctor did not list "Agent Bridge: agents can connect".');
}

beforeEach(function (): void {
    config()->set('capell-agent-bridge.audit_hash_secret', 'audit-secret');
});

it('lists the agent connectivity check in capell:doctor --json', function (): void {
    $check = agentBridgeDoctorCheck();

    expect($check['passed'])->toBeTrue()
        ->and($check['id'])->toBe('agent.bridge.connectivity');
});

it('lists the agent connectivity check in the install summary', function (): void {
    expect(agentBridgeDoctorCheck(['--install-summary' => true])['id'])->toBe('agent.bridge.connectivity');
});

it('fails the doctor check with a fix hint when the site MCP route is missing', function (): void {
    config()->set('capell-agent-bridge.routes.site', 'agent-bridge/elsewhere');

    $check = agentBridgeDoctorCheck();

    expect($check['passed'])->toBeFalse()
        ->and($check['message'])->toContain('site MCP route is not registered')
        ->and($check['remediation'])->toContain('capell:doctor');
});

it('reports exactly what capell:agent:connect checks', function (): void {
    $doctor = agentBridgeDoctorCheck();
    $connect = AgentBridgeHealthCheck::checkConnectivity();

    expect($doctor['passed'])->toBe($connect->passed)
        ->and($doctor['message'])->toBe($connect->message)
        ->and($doctor['remediation'])->toBe($connect->remediation);

    config()->set('capell-agent-bridge.routes.site', 'agent-bridge/elsewhere');
    $doctor = agentBridgeDoctorCheck();
    $connect = AgentBridgeHealthCheck::checkConnectivity();

    expect($doctor['passed'])->toBeFalse()
        ->and($doctor['message'])->toBe($connect->message)
        ->and($doctor['remediation'])->toBe($connect->remediation);
});
