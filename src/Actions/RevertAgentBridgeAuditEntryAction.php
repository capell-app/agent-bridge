<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Actions;

use Capell\Admin\Enums\CapellPermission;
use Capell\AgentBridge\Data\AgentBridgeRevertPointData;
use Capell\AgentBridge\Enums\AgentBridgeRevertKindEnum;
use Capell\AgentBridge\Exceptions\AgentBridgeRevertRefusedException;
use Capell\AgentBridge\Models\CapellAgentBridgeAuditEntry;
use Capell\AgentBridge\Support\AgentBridgePageAccess;
use Capell\AgentBridge\Support\AgentBridgePageHistory;
use Capell\AgentBridge\Support\AgentBridgePageRevertPoints;
use Capell\AgentBridge\Support\AgentBridgePolicyAuthorizer;
use Capell\Core\Actions\ContentLocks\FindConflictingContentLockAction;
use Capell\Core\Actions\PageDeletedAction;
use Capell\Core\EventSourcing\Exceptions\EventSourcingException;
use Capell\Core\EventSourcing\Exceptions\RollbackBlocked;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\EventSourcing\Rollback\RollbackPreviewData;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\Models\Page;
use Capell\Core\Support\PageTree\PageTreeLock;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Undoes a change a connected assistant made, from its entry in the audit log. Only a
 * person in the admin can do this, never the assistant. They need the same access the
 * undo itself needs: the page's site, and permission to roll the page back or delete it.
 * The undo is refused once anyone has changed the page since, because it would also undo
 * their work; the page history in the editor is the place for that. It is also refused for
 * someone whose changes to the page need review while the page is live, as restoring a
 * version in the editor is.
 *
 * @method static CapellAgentBridgeAuditEntry run(CapellAgentBridgeAuditEntry $entry, Authenticatable $actor)
 */
final class RevertAgentBridgeAuditEntryAction
{
    use AsFake;
    use AsObject;

    /**
     * Whether the actor could revert this entry now. Used to offer the action; the
     * revert itself checks everything again under a lock.
     */
    public static function allows(CapellAgentBridgeAuditEntry $entry, ?Authenticatable $actor): bool
    {
        $point = $entry->pendingRevertPoint();

        if (! $point instanceof AgentBridgeRevertPointData || ! $actor instanceof Model) {
            return false;
        }

        try {
            self::authorizedPage($point, $actor);
        } catch (AgentBridgeRevertRefusedException) {
            return false;
        }

        return true;
    }

    public function handle(CapellAgentBridgeAuditEntry $entry, Authenticatable $actor): CapellAgentBridgeAuditEntry
    {
        throw_unless($actor instanceof Model, AgentBridgeRevertRefusedException::class, __('capell-agent-bridge::admin.revert_forbidden'));

        DB::transaction(function () use ($entry, $actor): void {
            // Before the page is locked: asked for later, the turn could wait for somebody who waits for this page.
            if (class_exists(PageTreeLock::class)) {
                PageTreeLock::run(DB::connection(), static fn (): bool => true);
            }

            $locked = CapellAgentBridgeAuditEntry::query()->whereKey($entry->getKey())->lockForUpdate()->first();
            $point = $locked?->pendingRevertPoint();

            throw_unless($locked instanceof CapellAgentBridgeAuditEntry && $point instanceof AgentBridgeRevertPointData, AgentBridgeRevertRefusedException::class, __('capell-agent-bridge::admin.revert_unavailable'));

            // Lock the page before reading its version, so an edit saved between this check
            // and the undo cannot be undone with it.
            $page = Page::query()->whereKey(self::authorizedPage($point, $actor)->getKey())->lockForUpdate()->first();

            throw_unless($page instanceof Page, AgentBridgeRevertRefusedException::class, __('capell-agent-bridge::admin.revert_unavailable'));

            throw_if(
                AgentBridgePageRevertPoints::currentVersion($page) !== $point->versionAfter,
                AgentBridgeRevertRefusedException::class,
                __('capell-agent-bridge::admin.revert_page_changed_since'),
            );

            // Someone else has the page open in the editor: undoing now would change it under them.
            // Refused before anything is written, so the change can still be undone later.
            $this->refuseWhileSomeoneElseIsEditing($page, $actor);

            match ($point->kind) {
                AgentBridgeRevertKindEnum::RollbackPage => $this->rollBack($page, $point, $actor),
                AgentBridgeRevertKindEnum::DeletePage => $this->deleteDraft($page),
            };

            $locked->forceFill([
                'reverted_by_type' => $actor->getMorphClass(),
                'reverted_by_id' => $actor->getKey(),
                'reverted_at' => now(),
            ])->save();

            AuditAgentBridgeCapabilityAction::run(
                event: 'capell_agent-bridge.capability.reverted',
                capabilityKey: $locked->capability_key,
                scope: $locked->scope,
                payload: ['audit_entry_id' => $locked->getKey()],
                token: $locked->agentBridgeToken()->first(),
                user: $actor,
            );
        });

        return $entry->refresh();
    }

    private static function authorizedPage(AgentBridgeRevertPointData $point, Authenticatable $actor): Page
    {
        try {
            $page = AgentBridgePageAccess::authorizedPage($actor, $point->pageId);
        } catch (ModelNotFoundException|ValidationException) {
            throw new AgentBridgeRevertRefusedException(__('capell-agent-bridge::admin.revert_forbidden'));
        }

        // The id is only trusted together with the page it was recorded for.
        throw_if($page->uuid !== $point->pageUuid, AgentBridgeRevertRefusedException::class, __('capell-agent-bridge::admin.revert_unavailable'));

        $authorizer = resolve(AgentBridgePolicyAuthorizer::class);
        $allowed = match ($point->kind) {
            AgentBridgeRevertKindEnum::RollbackPage => $authorizer->allows($actor, 'update', $page)
                && $authorizer->allows($actor, CapellPermission::RollbackPage->name()),
            AgentBridgeRevertKindEnum::DeletePage => $authorizer->allows($actor, 'delete', $page),
        };

        throw_unless($allowed, AgentBridgeRevertRefusedException::class, __('capell-agent-bridge::admin.revert_forbidden'));

        // Restoring an earlier version rewrites what visitors see. The earlier version may be a draft, so
        // judge the page as it is now, as the page history in the editor does: someone whose changes to a
        // live page need review must not take it off the web from here.
        throw_if(
            $point->kind === AgentBridgeRevertKindEnum::RollbackPage && PageReviewGuard::refusesPublicationChange($actor, $page),
            AgentBridgeRevertRefusedException::class,
            __('capell-agent-bridge::admin.revert_needs_review'),
        );

        return $page;
    }

    /**
     * The holder's name, else their email, so a bare user id is never shown.
     */
    private function lockHolderName(mixed $user): string
    {
        if ($user instanceof Model) {
            foreach (['name', 'email'] as $attribute) {
                $value = $user->getAttribute($attribute);

                if (is_string($value) && trim($value) !== '') {
                    return $value;
                }
            }
        }

        return (string) __('capell-agent-bridge::admin.revert_locked_holder');
    }

    private function refuseWhileSomeoneElseIsEditing(Page $page, Authenticatable $actor): void
    {
        $lock = FindConflictingContentLockAction::run($page, $actor);

        if ($lock === null) {
            return;
        }

        throw new AgentBridgeRevertRefusedException(__('capell-agent-bridge::admin.revert_locked', [
            'name' => $this->lockHolderName($lock->user),
        ]));
    }

    private function rollBack(Page $page, AgentBridgeRevertPointData $point, Authenticatable $actor): void
    {
        // The version recorded before the change can be one of a copy of the page in a workspace, which holds other words.
        $versionBefore = resolve(AgentBridgePageHistory::class)->versionUpTo($page, $point->versionBefore ?? 0);

        try {
            $targetSiteId = data_get(resolve(RollbackService::class)->targetStateAt($point->pageUuid, $versionBefore), 'attributes.site_id');
        } catch (EventSourcingException) {
            // The earlier version is no longer stored, so there is nothing to return to.
            throw new AgentBridgeRevertRefusedException(__('capell-agent-bridge::admin.revert_unavailable'));
        }

        // The earlier version must not put the page on a site the actor cannot reach.
        try {
            if (is_int($targetSiteId)) {
                AgentBridgePageAccess::authorizeSite($actor, $targetSiteId, 'page_id');
            }
        } catch (ValidationException) {
            throw new AgentBridgeRevertRefusedException(__('capell-agent-bridge::admin.revert_forbidden'));
        }

        try {
            // Nobody has changed the page since, so everything goes back as it was, its address with a redirect. An
            // older Core does that without being asked, and does not know the choices.
            $asItWas = property_exists(RollbackPreviewData::class, 'oldAddresses')
                ? ['restoreAddress' => true, 'removeAddedLanguages' => true, 'restoreDates' => true]
                : [];

            ApplyRollbackAction::run($page, $versionBefore, ...$asItWas);
        } catch (RollbackBlocked) {
            throw new AgentBridgeRevertRefusedException(__('capell-agent-bridge::admin.revert_blocked'));
        } catch (EventSourcingException) {
            throw new AgentBridgeRevertRefusedException(__('capell-agent-bridge::admin.revert_unavailable'));
        }
    }

    private function deleteDraft(Page $page): void
    {
        throw_unless(
            $page->publishVisibilityState()->value === 'draft',
            AgentBridgeRevertRefusedException::class,
            __('capell-agent-bridge::admin.revert_page_changed_since'),
        );

        // Deleting a page deletes the pages under it. A page added under the draft since
        // leaves the draft's own version unchanged, so it must refuse the undo here, or
        // the undo would take that page offline too.
        throw_if(
            $page->children()->withTrashed()->exists(),
            AgentBridgeRevertRefusedException::class,
            __('capell-agent-bridge::admin.revert_page_changed_since'),
        );

        // A copy of the page in a workspace is somebody's work on it. A new one has saved no version
        // yet, so the version cannot tell, and without the page there would be nothing to publish it to.
        throw_if(
            Page::query()->withoutGlobalScopes()->where('uuid', $page->uuid)->whereKeyNot($page->getKey())->whereNull('deleted_at')->exists(),
            AgentBridgeRevertRefusedException::class,
            __('capell-agent-bridge::admin.revert_page_changed_since'),
        );

        PageDeletedAction::run($page);
    }
}
