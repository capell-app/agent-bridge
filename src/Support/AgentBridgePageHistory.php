<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Support;

use Capell\Admin\Support\Pages\RecordSaves;
use Capell\Core\EventSourcing\Aggregates\CapellAggregateRoot;
use Capell\Core\EventSourcing\Contracts\CarriesRollbackOrigin;
use Capell\Core\EventSourcing\Exceptions\EventSourcingException;
use Capell\Core\EventSourcing\Models\StoredEvent;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Reads a page's saved versions from Core's event-sourced history without changing them.
 * A version the page does not have is a request error, never a server failure.
 *
 * A page and its copies in workspaces share one line of versions. Only the page's own count
 * here: a copy's version is not one of this page, and the page did not change with it.
 */
final readonly class AgentBridgePageHistory
{
    public function __construct(
        private RollbackService $rollbackService,
    ) {}

    /**
     * The page's own versions, newest first. A step of a review is numbered in the same line
     * but saves nothing of the page, so it is not among them.
     *
     * @return HasMany<PageRevision, Page>
     */
    public function versions(Page $page): HasMany
    {
        return $page->pageRevisions()->whereIn('version', RecordSaves::versionsAfter($page, 0)->select('aggregate_version'));
    }

    /**
     * The page's newest own version at or before the given one, or 0 when there is none.
     */
    public function versionUpTo(Page $page, int $version): int
    {
        return AgentBridgeValue::integer($this->versions($page)->where('version', '<=', $version)->value('version') ?? 0, 'Page version');
    }

    /**
     * The version the page's latest save recorded, or 0 when it has no history yet.
     */
    public function currentVersion(Page $page): int
    {
        return AgentBridgeValue::integer($this->versions($page)->value('version') ?? 0, 'Page version');
    }

    /**
     * The version whose content the page shows now. After a restore that is the version it
     * restored, not the restore itself.
     */
    public function liveVersion(Page $page): int
    {
        $current = $this->currentVersion($page);

        try {
            $event = StoredEvent::query()->where('aggregate_uuid', $page->uuid)->where('aggregate_version', $current)->first()?->toStoredEvent()->event;
        } catch (Throwable) {
            // A version that can no longer be read cannot say that it was a restore.
            return $current;
        }

        if (! $event instanceof CarriesRollbackOrigin) {
            return $current;
        }

        $restored = $event->rolledBackToVersion();

        // A copy's version brings back only part of it, and one without words leaves the page the words it has.
        // The page then shows what the restore saved.
        return $this->versions($page)->where('version', $restored)->exists() && ! $this->keptItsWords($page, $restored, $current) ? $restored : $current;
    }

    /**
     * The page's full saved state at a version it has.
     *
     * @return array<string, mixed>
     */
    public function stateAt(Page $page, int $version, string $field): array
    {
        $this->assertHasVersion($page, $version, $field);

        try {
            return $this->rollbackService->targetStateAt($page->aggregateUuid(), $version);
        } catch (EventSourcingException) {
            throw $this->unknownVersion($page, $version, $field);
        }
    }

    /**
     * Refuses a version the page does not have. A copy of the page in a workspace has versions of its
     * own, and one of those is refused like a number that does not exist.
     */
    public function assertHasVersion(Page $page, int $version, string $field): void
    {
        if ($this->versions($page)->where('version', $version)->doesntExist()) {
            throw $this->unknownVersion($page, $version, $field);
        }
    }

    /**
     * Refuses a version that does not say whether it was saved for the page or for a copy of it, like one the page does
     * not have. Every version says so since Core 1.0.100. Where pages have no copies, all of them are the page's own.
     */
    public function assertSaysWhoseItIs(Page $page, int $version, string $field): void
    {
        if (! array_key_exists('workspace_id', $page->getAttributes())) {
            return;
        }

        $doesNotSay = StoredEvent::query()
            ->where('aggregate_uuid', $page->uuid)
            ->where('aggregate_version', $version)
            ->whereNull('meta_data->' . CapellAggregateRoot::META_WORKSPACE_ID)
            ->exists();

        if ($doesNotSay) {
            throw $this->unknownVersion($page, $version, $field);
        }
    }

    /**
     * Which page the versions belong to. The name is the page's own, written by people.
     *
     * @return array{id: int, name: string}
     */
    public function pageSummary(Page $page): array
    {
        return [
            'id' => AgentBridgeValue::integer($page->getKey(), 'Page key'),
            'name' => AgentBridgeValue::string($page->name, 'Page name'),
        ];
    }

    /**
     * Whether the page went back to a version that holds no words, and so still has the ones it had.
     */
    private function keptItsWords(Page $page, int $version, int $restore): bool
    {
        $hasWords = fn (int $number): bool => ($this->rollbackService->targetStateAt($page->aggregateUuid(), $number)['translations'] ?? []) !== [];

        try {
            return ! $hasWords($version) && $hasWords($restore);
        } catch (EventSourcingException) {
            // A version that can no longer be read cannot say that the page shows its words.
            return true;
        }
    }

    private function unknownVersion(Page $page, int $version, string $field): ValidationException
    {
        $current = $this->currentVersion($page);

        return ValidationException::withMessages([
            $field => $current === 0
                ? __('capell-agent-bridge::admin.page_versions_none')
                : __('capell-agent-bridge::admin.page_version_unknown', ['version' => $version, 'current' => $current]),
        ]);
    }
}
