<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Health;

use Capell\AgentBridge\Data\CapabilityData;
use Capell\AgentBridge\Enums\AgentBridgeTokenLifecycleStatus;
use Capell\AgentBridge\Enums\CapabilityRiskEnum;
use Capell\AgentBridge\Enums\CapabilityServerEnum;
use Capell\AgentBridge\Models\CapellAgentBridgeToken;
use Capell\AgentBridge\Support\CapellAgentBridgeCapabilityRegistry;
use Capell\Core\Contracts\Extensions\ChecksExtensionHealth;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Support\TableName;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Mcp\Facades\Mcp;
use Throwable;

final class AgentBridgeHealthCheck implements ChecksExtensionHealth
{
    /** The columns every request with an agent key reads. */
    private const array TOKEN_COLUMNS = [
        'name',
        'token_hash',
        'user_type',
        'user_id',
        'scopes',
        'site_ids',
        'capability_keys',
        'requests_per_minute',
        'is_enabled',
        'revoked_at',
        'rotated_at',
        'created_from_ip',
        'last_used_at',
        'expires_at',
    ];

    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    /**
     * @return Collection<int, DoctorCheckResultData>
     */
    public static function runDiagnostics(): Collection
    {
        return collect([
            self::checkMcpPackage(),
            self::checkTables(),
            self::checkCapabilityRegistry(),
            self::checkServerPolicyCoverage(),
            self::checkRoutes(),
            self::checkConnectivity(),
        ])->merge(AgentBridgePublishingHealthCheck::runDiagnostics());
    }

    public static function passed(): bool
    {
        return self::runDiagnostics()->every(
            fn (DoctorCheckResultData $check): bool => $check->passed,
        );
    }

    /**
     * Whether a coding agent could connect over HTTP right now: the site server route is
     * registered, audit hashing has a secret, rate limits are on and the token table is
     * readable. capell:agent:connect refuses to issue a key until this passes.
     */
    public static function checkConnectivity(): DoctorCheckResultData
    {
        $label = 'Agent Bridge: agents can connect';
        $id = 'agent.bridge.connectivity';
        $problems = [];
        $siteRoute = config('capell-agent-bridge.routes.site');

        if (! is_string($siteRoute) || trim($siteRoute, '/') === '') {
            $problems[] = 'the site MCP route is disabled (set capell-agent-bridge.routes.site)';
        } elseif (! class_exists(Mcp::class) || ! self::routeRegistered(trim($siteRoute, '/'))) {
            $problems[] = 'the site MCP route is not registered (install laravel/mcp and clear the route cache)';
        }

        if (! self::filled(config('capell-agent-bridge.audit_hash_secret')) && ! self::filled(config('app.key'))) {
            $problems[] = 'no audit hash secret is set (set CAPELL_AGENT_BRIDGE_AUDIT_HASH_SECRET or APP_KEY)';
        }

        if (! (bool) config('capell-agent-bridge.rate_limit_enabled', true)) {
            $problems[] = 'request rate limits are off (set CAPELL_AGENT_BRIDGE_RATE_LIMIT_ENABLED=true)';
        }

        $activeTokens = null;
        $tokenProblem = null;

        try {
            // Before the query: SQLite reads the name of a missing column as text and answers without an error.
            $tokenProblem = self::tokenTableProblem();
            $activeTokens = CapellAgentBridgeToken::query()
                ->withLifecycleStatus(AgentBridgeTokenLifecycleStatus::Active)
                ->count();
        } catch (Throwable $throwable) {
            report($throwable);
            $tokenProblem ??= 'the error is in the application log';
        }

        if ($tokenProblem !== null) {
            $problems[] = sprintf('agent keys cannot be read (%s)', $tokenProblem);
        }

        if ($problems !== []) {
            return new DoctorCheckResultData(
                label: $label,
                passed: false,
                message: 'Coding agents cannot connect yet: ' . implode('; ', $problems) . '.',
                remediation: 'Fix each item, then run capell:doctor again before issuing an agent key.',
                id: $id,
            );
        }

        return new DoctorCheckResultData(
            label: $label,
            passed: true,
            message: sprintf('The site MCP route /%s is registered with rate limits on; %d active agent key(s).', trim(is_string($siteRoute) ? $siteRoute : '', '/'), $activeTokens),
            id: $id,
        );
    }

    /** The missing table or columns. The message never repeats a database error, which can hold host and user names. */
    private static function tokenTableProblem(): ?string
    {
        $token = new CapellAgentBridgeToken;
        $schema = $token->getConnection()->getSchemaBuilder();
        $table = $token->getTable();

        if (! $schema->hasTable($table)) {
            return sprintf('the table %s is missing; run the Agent Bridge migrations', $table);
        }

        $missingColumns = array_diff(self::TOKEN_COLUMNS, $schema->getColumnListing($table));

        if ($missingColumns === []) {
            return null;
        }

        return sprintf(
            'the table %s has no %s; run the Agent Bridge migrations, and if they have run, compare your copies in database/migrations with the ones in the package',
            $table,
            implode(', ', $missingColumns),
        );
    }

    private static function checkMcpPackage(): DoctorCheckResultData
    {
        $available = class_exists(Mcp::class);

        return new DoctorCheckResultData(
            label: 'Agent Bridge: Laravel MCP installed',
            passed: $available,
            message: $available
                ? 'The laravel/mcp package is installed and available.'
                : 'The laravel/mcp package is not installed.',
            remediation: $available ? null : 'Run: composer require laravel/mcp',
            id: 'legacy.laravel.mcp.package',
        );
    }

    private static function checkTables(): DoctorCheckResultData
    {
        $requiredTables = [
            TableName::resolve('capell_agent_bridge_tokens'),
            TableName::resolve('capell_agent_bridge_confirmations'),
            TableName::resolve('capell_agent_bridge_audit_entries'),
            TableName::resolve('capell_agent_bridge_saved_prompts'),
            TableName::resolve('capell_agent_bridge_media_uploads'),
        ];

        try {
            $missingTables = collect($requiredTables)
                ->reject(fn (string $table): bool => Schema::hasTable($table));
        } catch (Throwable $throwable) {
            return new DoctorCheckResultData(
                label: 'Agent Bridge: database tables present',
                passed: false,
                message: 'Unable to check database tables.',
                remediation: $throwable->getMessage(),
                id: 'legacy.agent.bridge.database.tables',
            );
        }

        if ($missingTables->isNotEmpty()) {
            return new DoctorCheckResultData(
                label: 'Agent Bridge: database tables present',
                passed: false,
                message: 'Missing tables: ' . $missingTables->implode(', ') . '.',
                remediation: 'Install or migrate the Agent Bridge package so its token, confirmation, audit, and saved prompt tables exist.',
                id: 'legacy.agent.bridge.database.tables',
            );
        }

        return new DoctorCheckResultData(
            label: 'Agent Bridge: database tables present',
            passed: true,
            message: 'All required Agent Bridge tables are present.',
            id: 'legacy.agent.bridge.database.tables',
        );
    }

    private static function checkCapabilityRegistry(): DoctorCheckResultData
    {
        try {
            $registry = resolve(CapellAgentBridgeCapabilityRegistry::class);
            $capabilityCount = $registry->all()->count();
        } catch (Throwable $throwable) {
            return new DoctorCheckResultData(
                label: 'Agent Bridge: agent capabilities registered',
                passed: false,
                message: 'Unable to resolve the capability registry.',
                remediation: $throwable->getMessage(),
                id: 'legacy.agent.bridge.capability.registry',
            );
        }

        if ($capabilityCount === 0) {
            return new DoctorCheckResultData(
                label: 'Agent Bridge: agent capabilities registered',
                passed: false,
                message: 'The capability registry is resolvable but contains no capabilities.',
                remediation: 'Ensure AgentBridgeServiceProvider is booted and registers built-in capabilities.',
                id: 'legacy.agent.bridge.capability.registry',
            );
        }

        return new DoctorCheckResultData(
            label: 'Agent Bridge: agent capabilities registered',
            passed: true,
            message: sprintf('Capability registry is resolvable with %d capability(ies) registered.', $capabilityCount),
            id: 'legacy.agent.bridge.capability.registry',
        );
    }

    private static function checkServerPolicyCoverage(): DoctorCheckResultData
    {
        try {
            $capabilities = resolve(CapellAgentBridgeCapabilityRegistry::class)->all();
        } catch (Throwable $throwable) {
            return new DoctorCheckResultData(
                label: 'Agent Bridge: server access policies configured',
                passed: false,
                message: 'Unable to inspect registered capability policies.',
                remediation: $throwable->getMessage(),
                id: 'legacy.agent.bridge.server.policy.coverage',
            );
        }

        $siteCapabilities = $capabilities
            ->filter(fn (CapabilityData $capability): bool => $capability->server->isVisibleOn(CapabilityServerEnum::Site));

        $missingScopes = $siteCapabilities
            ->filter(fn (CapabilityData $capability): bool => trim($capability->scope) === '')
            ->pluck('key');

        $mutatingWithoutConfirmation = $siteCapabilities
            ->filter(fn (CapabilityData $capability): bool => $capability->risk !== CapabilityRiskEnum::Read && ! $capability->needsConfirmation())
            ->pluck('key');

        if ($missingScopes->isNotEmpty() || $mutatingWithoutConfirmation->isNotEmpty()) {
            return new DoctorCheckResultData(
                label: 'Agent Bridge: server access policies configured',
                passed: false,
                message: sprintf(
                    'Capability policy coverage is incomplete. Missing scopes: %s. Mutating without confirmation: %s.',
                    $missingScopes->isEmpty() ? 'none' : $missingScopes->implode(', '),
                    $mutatingWithoutConfirmation->isEmpty() ? 'none' : $mutatingWithoutConfirmation->implode(', '),
                ),
                remediation: 'Ensure every site capability has a token scope and every mutating capability requires confirmation or a risk level that forces confirmation.',
                id: 'legacy.agent.bridge.server.policy.coverage',
            );
        }

        $withPolicyAbility = $siteCapabilities
            ->filter(fn (CapabilityData $capability): bool => $capability->policyAbility !== null && $capability->policyAbility !== '')
            ->count();

        return new DoctorCheckResultData(
            label: 'Agent Bridge: server access policies configured',
            passed: true,
            message: sprintf(
                'Site server policy coverage is valid for %d capability(ies): scopes and confirmation gates are present; %d declare host policy abilities.',
                $siteCapabilities->count(),
                $withPolicyAbility,
            ),
            id: 'legacy.agent.bridge.server.policy.coverage',
        );
    }

    private static function checkRoutes(): DoctorCheckResultData
    {
        $siteRoute = config('capell-agent-bridge.routes.site');
        $knowledgeRoute = config('capell-agent-bridge.routes.knowledge');

        $enabledServers = [];
        $disabledServers = [];

        if (is_string($siteRoute) && $siteRoute !== '') {
            $enabledServers[] = 'site';
        } else {
            $disabledServers[] = 'site';
        }

        if (is_string($knowledgeRoute) && $knowledgeRoute !== '') {
            $enabledServers[] = 'knowledge';
        } else {
            $disabledServers[] = 'knowledge';
        }

        if ($enabledServers === []) {
            return new DoctorCheckResultData(
                label: 'Agent Bridge: agent routes registered',
                passed: false,
                message: 'No MCP server routes are enabled. Both site and knowledge routes are disabled.',
                remediation: 'Enable at least one route in config/capell-agent-bridge.php under routes.',
                id: 'legacy.agent.bridge.mcp.routes',
            );
        }

        $message = 'Enabled MCP servers: ' . implode(', ', $enabledServers) . '.';

        if ($disabledServers !== []) {
            $message .= ' Disabled: ' . implode(', ', $disabledServers) . '.';
        }

        return new DoctorCheckResultData(
            label: 'Agent Bridge: agent routes registered',
            passed: true,
            message: $message,
            id: 'legacy.agent.bridge.mcp.routes',
        );
    }

    private static function routeRegistered(string $uri): bool
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ($route->uri() === $uri && in_array('POST', $route->methods(), true)) {
                return true;
            }
        }

        return false;
    }

    private static function filled(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }
}
