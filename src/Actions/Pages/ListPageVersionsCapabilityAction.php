<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Actions\Pages;

use Capell\AgentBridge\Contracts\CapellAgentBridgeCapabilityAction;
use Capell\AgentBridge\Data\Capabilities\PageVersionsCapabilityInputData;
use Capell\AgentBridge\Data\CapabilityInvocationData;
use Capell\AgentBridge\Data\CapabilityResultData;
use Capell\AgentBridge\Support\AgentBridgePageHistory;
use Capell\AgentBridge\Support\AgentBridgeRecordResolver;
use Capell\Core\Models\PageRevision;
use Illuminate\Database\Eloquent\Model;

/**
 * Lists a page's saved versions, newest first, as Page History shows them: when each was
 * saved, where it came from and who saved it, and which is current and which is live.
 * Versions saved for a copy of the page in a workspace are not among them. It reads the
 * history only.
 */
final class ListPageVersionsCapabilityAction implements CapellAgentBridgeCapabilityAction
{
    public function preview(CapabilityInvocationData $invocation): CapabilityResultData
    {
        return $this->execute($invocation);
    }

    public function execute(CapabilityInvocationData $invocation): CapabilityResultData
    {
        validator($invocation->payload, [
            'page' => ['required_without:page_id'],
            'page_id' => ['required_without:page', 'integer'],
            'site' => ['sometimes', 'nullable'],
            'site_id' => ['sometimes', 'nullable', 'integer'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:' . PageVersionsCapabilityInputData::MAX_LIMIT],
        ])->validate();

        $payload = PageVersionsCapabilityInputData::fromPayload($invocation->payload);
        $page = resolve(AgentBridgeRecordResolver::class)->page(
            user: $invocation->user,
            reference: $payload->page_id ?? $payload->page ?? '',
            siteReference: $payload->site_id ?? $payload->site,
        );
        $history = resolve(AgentBridgePageHistory::class);
        $currentVersion = $history->currentVersion($page);
        $liveVersion = $history->liveVersion($page);

        $revisions = $history->versions($page)
            ->with('actor')
            ->limit($payload->limit + 1)
            ->get();
        $hasMore = $revisions->count() > $payload->limit;

        $versions = $revisions
            ->take($payload->limit)
            ->map(static fn (PageRevision $revision): array => [
                'version' => $revision->version,
                'recorded_at' => $revision->occurred_at->toIso8601String(),
                'source' => $revision->versionSource()->value,
                'editor' => self::editorName($revision),
                'is_current' => $revision->version === $currentVersion,
                'is_live' => $revision->version === $liveVersion,
            ])
            ->values()
            ->all();

        return new CapabilityResultData(
            ok: true,
            message: $versions === []
                ? (string) __('capell-agent-bridge::admin.result_page_versions_none')
                : (string) __('capell-agent-bridge::admin.result_page_versions_listed'),
            data: [
                'page' => $history->pageSummary($page),
                'current_version' => $currentVersion,
                'live_version' => $liveVersion,
                'count' => count($versions),
                'has_more' => $hasMore,
                'versions' => $versions,
            ],
        );
    }

    /**
     * The name of the person who saved the version, or null for a save made by the system
     * or by someone whose account no longer exists.
     */
    private static function editorName(PageRevision $revision): ?string
    {
        $actor = $revision->getRelationValue('actor');
        $name = $actor instanceof Model ? $actor->getAttribute('name') : null;

        return is_string($name) && $name !== '' ? $name : null;
    }
}
