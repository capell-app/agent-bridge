<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Tests\Support;

use Capell\Core\EventSourcing\Aggregates\CapellAggregateRoot;
use Capell\Core\EventSourcing\Aggregates\PageAggregate;
use Capell\Core\EventSourcing\Models\StoredEvent;
use Capell\Core\EventSourcing\Support\PageVersionContext;
use Capell\Core\Models\Page;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A page and its copies in workspaces have the same uuid, so what is saved for a copy is numbered in the page's
 * own line of versions. The copies themselves are Publishing Studio's, which these tests run without.
 */
final class PageCopyInWorkspace
{
    /** Pages can have copies from now on: Publishing Studio adds this column, and it stays when the package goes. */
    public static function becomesPossible(): void
    {
        Schema::table('pages', static function (Blueprint $table): void {
            $table->unsignedBigInteger('workspace_id')->default(0);
        });
    }

    /** These versions no longer say whether the page or a copy of it was saved, like all from before Core 1.0.100. */
    public static function forgetWhoseVersionsAre(Page $page, int ...$versions): void
    {
        foreach (StoredEvent::query()->where('aggregate_uuid', $page->uuid)->whereIn('aggregate_version', $versions)->get() as $event) {
            $event->meta_data->forget(CapellAggregateRoot::META_WORKSPACE_ID);
            $event->save();
        }
    }

    /** Records a version of a copy with that name, as Core does when the copy is saved. */
    public static function save(Page $page, string $name): void
    {
        $copy = $page->newInstance(exists: true)->setRawAttributes([...$page->getAttributes(), 'workspace_id' => 7]);
        $state = $page->eventSourcedSerializer()->capture($page);

        resolve(PageVersionContext::class)->recordingFor($copy, static fn (): PageAggregate => PageAggregate::retrieve($page->aggregateUuid())
            ->recordRevision(array_replace_recursive($state, ['attributes' => ['name' => $name]]))
            ->persist());
    }

    /** Sends the copy to review, which is numbered in the same line as well but holds nothing of the page. */
    public static function sendToReview(Page $page): void
    {
        PageAggregate::retrieve($page->aggregateUuid())->submitForReview()->persist();
    }
}
