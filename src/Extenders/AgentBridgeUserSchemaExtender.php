<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Extenders;

use Capell\Admin\Data\Schemas\UserSchemaContextData;
use Capell\Admin\Support\Bridges\AbstractUserResourceBridge;
use Capell\AgentBridge\Enums\AgentBridgeTokenLifecycleStatus;
use Capell\AgentBridge\Filament\Resources\Users\RelationManagers\AgentBridgeAuditEntriesRelationManager;
use Capell\AgentBridge\Filament\Resources\Users\RelationManagers\AgentBridgeConfirmationsRelationManager;
use Capell\AgentBridge\Filament\Resources\Users\RelationManagers\AgentBridgeTokensRelationManager;
use Capell\AgentBridge\Models\CapellAgentBridgeAuditEntry;
use Capell\AgentBridge\Models\CapellAgentBridgeConfirmation;
use Capell\AgentBridge\Models\CapellAgentBridgeToken;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Override;

final class AgentBridgeUserSchemaExtender extends AbstractUserResourceBridge
{
    /** The activity figures shown on the user edit page, each under its own label. */
    private const array SUMMARY_FIELDS = ['tokens', 'confirmations', 'approved', 'audit_entries', 'active', 'expired', 'last_used', 'next_expiry'];

    #[Override]
    public function extendSidebarComponents(Schema $schema, UserSchemaContextData $context): array
    {
        if (! $context->record instanceof Model) {
            return [];
        }

        $record = $context->record;
        $summary = null;
        $entries = [];

        foreach (self::SUMMARY_FIELDS as $field) {
            $entries[] = TextEntry::make('agent_bridge_activity_' . $field)
                ->label(__('capell-agent-bridge::admin.user_agent_activity_fields.' . $field))
                ->inlineLabel()
                ->state(function () use (&$summary, $record, $field): string {
                    $summary ??= $this->summarizeUserActivity($record);

                    return (string) $summary[$field];
                });
        }

        return [
            Section::make(__('capell-agent-bridge::admin.user_agent_activity'))
                ->compact()
                ->schema($entries),
        ];
    }

    #[Override]
    public function extendRelationManagers(Model $record, array $relationManagers, UserSchemaContextData $context): array
    {
        return [
            ...$relationManagers,
            AgentBridgeTokensRelationManager::class,
            AgentBridgeConfirmationsRelationManager::class,
            AgentBridgeAuditEntriesRelationManager::class,
        ];
    }

    /**
     * @return array{
     *     tokens: int,
     *     confirmations: int,
     *     approved: int,
     *     audit_entries: int,
     *     active: int,
     *     expired: int,
     *     last_used: string,
     *     next_expiry: string
     * }
     */
    public function summarizeUserActivity(Model $user): array
    {
        $tokens = AgentBridgeTokensRelationManager::scopedQueryForUser(CapellAgentBridgeToken::query(), $user)->get();
        $activeTokens = $tokens->filter(fn (CapellAgentBridgeToken $token): bool => $token->lifecycleStatus() === AgentBridgeTokenLifecycleStatus::Active);
        $lastUsedAt = $tokens
            ->pluck('last_used_at')
            ->filter()
            ->max();
        $nextExpiryAt = $activeTokens
            ->pluck('expires_at')
            ->filter()
            ->min();

        return [
            'tokens' => $tokens->count(),
            'confirmations' => AgentBridgeConfirmationsRelationManager::scopedQueryForUser(CapellAgentBridgeConfirmation::query(), $user)->count(),
            'approved' => AgentBridgeConfirmationsRelationManager::scopedQueryForUser(CapellAgentBridgeConfirmation::query(), $user)->whereNotNull('used_at')->count(),
            'audit_entries' => AgentBridgeAuditEntriesRelationManager::scopedQueryForUser(CapellAgentBridgeAuditEntry::query(), $user)->count(),
            'active' => $activeTokens->count(),
            'expired' => $tokens->filter(fn (CapellAgentBridgeToken $token): bool => $token->lifecycleStatus() === AgentBridgeTokenLifecycleStatus::Expired)->count(),
            'last_used' => $this->formatDate($lastUsedAt),
            'next_expiry' => $this->formatDate($nextExpiryAt),
        ];
    }

    private function formatDate(mixed $date): string
    {
        if ($date === null || $date === '') {
            return '-';
        }

        return $this->parseDate($date)?->diffForHumans() ?? '-';
    }

    private function parseDate(mixed $date): ?CarbonInterface
    {
        if ($date instanceof DateTimeInterface || is_int($date) || is_float($date) || is_string($date) && $date !== '') {
            return Date::parse($date);
        }

        return null;
    }
}
