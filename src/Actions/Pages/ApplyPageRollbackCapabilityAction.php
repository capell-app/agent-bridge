<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Actions\Pages;

use Capell\Admin\Support\EventSourcing\EventSourcedRestoreAccess;
use Capell\AgentBridge\Contracts\CapellAgentBridgeCapabilityAction;
use Capell\AgentBridge\Data\Capabilities\PageRollbackCapabilityInputData;
use Capell\AgentBridge\Data\CapabilityInvocationData;
use Capell\AgentBridge\Data\CapabilityResultData;
use Capell\AgentBridge\Support\AgentBridgeContentLock;
use Capell\AgentBridge\Support\AgentBridgePageAccess;
use Capell\AgentBridge\Support\AgentBridgePageRevertPoints;
use Capell\AgentBridge\Support\AgentBridgeRecordResolver;
use Capell\AgentBridge\Support\AgentBridgeValue;
use Capell\Core\EventSourcing\Exceptions\EventSourcingException;
use Capell\Core\EventSourcing\Exceptions\RollbackBlocked;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\EventSourcing\Rollback\Actions\BuildRollbackPreviewAction;
use Capell\Core\EventSourcing\Rollback\RollbackChangeType;
use Capell\Core\EventSourcing\Rollback\RollbackFieldChangeData;
use Capell\Core\EventSourcing\Rollback\RollbackIssueData;
use Capell\Core\EventSourcing\Rollback\RollbackPreviewData;
use Capell\Core\Models\Page;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Restores a page to an earlier version from the Command Centre, as Page History does in
 * the editor. Only the signed-in person may run it, with the same restore access Page
 * History asks for, checked at preview and again at confirm. The confirm is refused when
 * anyone has saved the page since the preview, so it never restores over work the person
 * did not see. The change is recorded with a revert point, so it can be undone from the
 * audit log.
 */
final class ApplyPageRollbackCapabilityAction implements CapellAgentBridgeCapabilityAction
{
    public function preview(CapabilityInvocationData $invocation): CapabilityResultData
    {
        [$page, $payload] = $this->context($invocation);
        resolve(AgentBridgeContentLock::class)->assertUnlocked($page, $invocation->user);
        $currentVersion = $this->assertEarlierVersion($page, $payload->version);
        $preview = $this->buildPreview($page, $payload->version, $invocation->user);

        return new CapabilityResultData(
            ok: ! $preview->isBlocked(),
            message: (string) __('capell-agent-bridge::admin.result_page_rollback_preview', ['version' => $payload->version]),
            data: [
                'page_id' => AgentBridgeValue::integer($page->getKey(), 'Page key'),
                'name' => AgentBridgeValue::string($page->name, 'Page name'),
                'current_version' => $currentVersion,
                'version' => $payload->version,
                'changes' => $this->changes($preview),
                'blocked_by' => $this->issueMessages($preview->blockingIssues()),
            ],
            warnings: $this->issueMessages($preview->warnings()),
        );
    }

    public function execute(CapabilityInvocationData $invocation): CapabilityResultData
    {
        [$page, $payload] = $this->context($invocation);
        [$confirmedPageId, $confirmedVersion] = $this->confirmedPreview($invocation);

        return DB::transaction(function () use ($invocation, $page, $payload, $confirmedPageId, $confirmedVersion): CapabilityResultData {
            // Lock the page before reading its version, so a save made after this check
            // cannot be overwritten by the restore.
            $locked = Page::query()->whereKey($page->getKey())->lockForUpdate()->first();

            throw_unless($locked instanceof Page, ValidationException::withMessages([
                'page_id' => __('capell-agent-bridge::admin.page_rollback_unavailable'),
            ]));

            $versionBefore = $this->assertEarlierVersion($locked, $payload->version);

            // A page named by title or slug is looked up again here, so a rename since the preview
            // could point the reference at another page: restore only the page that was previewed.
            throw_if(AgentBridgeValue::integer($locked->getKey(), 'Page key') !== $confirmedPageId || $versionBefore !== $confirmedVersion, ValidationException::withMessages([
                'confirmation' => __('capell-agent-bridge::admin.page_rollback_changed_since_preview'),
            ]));

            // Checks again that the earlier version keeps the page on a site the person can reach.
            $this->buildPreview($locked, $payload->version, $invocation->user);

            resolve(AgentBridgeContentLock::class)->hold($locked, $invocation->user, function () use ($locked, $payload): void {
                try {
                    ApplyRollbackAction::run($locked, $payload->version);
                } catch (RollbackBlocked $rollbackBlocked) {
                    throw ValidationException::withMessages([
                        'version' => $this->issueMessages($rollbackBlocked->issues) ?: [__('capell-agent-bridge::admin.page_rollback_unavailable')],
                    ]);
                } catch (EventSourcingException) {
                    throw ValidationException::withMessages([
                        'version' => __('capell-agent-bridge::admin.page_rollback_unavailable'),
                    ]);
                }
            });

            $restored = $locked->refresh();

            return new CapabilityResultData(
                ok: true,
                message: (string) __('capell-agent-bridge::admin.result_page_rolled_back', ['version' => $payload->version]),
                data: [
                    'page_id' => AgentBridgeValue::integer($restored->getKey(), 'Page key'),
                    'name' => AgentBridgeValue::string($restored->name, 'Page name'),
                    'restored_version' => $payload->version,
                    'current_version' => AgentBridgePageRevertPoints::currentVersion($restored),
                ],
                revertPoint: AgentBridgePageRevertPoints::afterUpdate($restored, $versionBefore),
            );
        });
    }

    /**
     * @return array{0: Page, 1: PageRollbackCapabilityInputData}
     */
    private function context(CapabilityInvocationData $invocation): array
    {
        validator($invocation->payload, [
            'page' => ['required_without:page_id'],
            'page_id' => ['required_without:page', 'integer'],
            'site' => ['sometimes', 'nullable'],
            'site_id' => ['sometimes', 'nullable', 'integer'],
            'version' => ['required', 'integer', 'min:1'],
        ])->validate();

        $payload = PageRollbackCapabilityInputData::fromPayload($invocation->payload);
        $page = resolve(AgentBridgeRecordResolver::class)->page(
            user: $invocation->user,
            reference: $payload->page_id ?? $payload->page ?? '',
            siteReference: $payload->site_id ?? $payload->site,
        );

        $this->authorizeRestore($invocation->user, $page);

        return [$page, $payload];
    }

    /**
     * Page History's own rule: the rollback permission and the page's update ability, in the
     * page's site team, and the publish ability when changes to a live page go to review. It
     * reads the signed-in user, so the invocation must be theirs.
     */
    private function authorizeRestore(?Authenticatable $user, Page $page): void
    {
        $signedIn = auth()->user();

        $allowed = $user instanceof Authenticatable
            && $signedIn instanceof Authenticatable
            && $signedIn::class === $user::class
            && AgentBridgeValue::identifier($signedIn->getAuthIdentifier(), 'Signed-in user') === AgentBridgeValue::identifier($user->getAuthIdentifier(), 'User auth identifier')
            && resolve(EventSourcedRestoreAccess::class)->allowsRestore($page);

        throw_unless($allowed, AuthorizationException::class, (string) __('capell-agent-bridge::admin.page_rollback_forbidden'));
    }

    private function assertEarlierVersion(Page $page, int $version): int
    {
        $currentVersion = AgentBridgePageRevertPoints::currentVersion($page);

        throw_if($version >= $currentVersion, ValidationException::withMessages([
            'version' => __('capell-agent-bridge::admin.page_rollback_version_not_earlier', ['current' => $currentVersion]),
        ]));

        return $currentVersion;
    }

    private function buildPreview(Page $page, int $version, ?Authenticatable $user): RollbackPreviewData
    {
        try {
            $preview = BuildRollbackPreviewAction::run($page, $version);
        } catch (EventSourcingException) {
            throw ValidationException::withMessages([
                'version' => __('capell-agent-bridge::admin.page_rollback_unavailable'),
            ]);
        }

        $this->authorizeSiteOf($preview->targetState, $user);

        return $preview;
    }

    /**
     * The earlier version must not move the page onto a site the person cannot reach.
     *
     * @param  array<string, mixed>  $targetState
     */
    private function authorizeSiteOf(array $targetState, ?Authenticatable $user): void
    {
        $siteId = data_get($targetState, 'attributes.site_id');

        try {
            if (is_int($siteId)) {
                AgentBridgePageAccess::authorizeSite($user, $siteId, 'version');
            }
        } catch (ValidationException) {
            throw new AuthorizationException((string) __('capell-agent-bridge::admin.page_rollback_forbidden'));
        }
    }

    /**
     * The page and its version as the person saw them when they previewed. Without them the
     * restore cannot prove it is the same page and nobody has saved it since, so it is refused.
     *
     * @return array{0: int, 1: int}
     */
    private function confirmedPreview(CapabilityInvocationData $invocation): array
    {
        $data = data_get($invocation->meta, CapabilityInvocationData::CONFIRMED_PREVIEW_META . '.data');
        $pageId = data_get($data, 'page_id');
        $version = data_get($data, 'current_version');

        throw_unless(is_int($pageId) && is_int($version), ValidationException::withMessages([
            'confirmation' => __('capell-agent-bridge::admin.page_rollback_changed_since_preview'),
        ]));

        return [$pageId, $version];
    }

    /**
     * What would change, without the values themselves: they can hold content the audit
     * log should not keep a second copy of.
     *
     * @return list<array{path: string, label: string, change: string}>
     */
    private function changes(RollbackPreviewData $preview): array
    {
        return array_values(array_map(
            static fn (RollbackFieldChangeData $field): array => [
                'path' => $field->path,
                'label' => $field->label,
                'change' => $field->changeType->value,
            ],
            array_filter($preview->fields, static fn (RollbackFieldChangeData $field): bool => $field->changeType !== RollbackChangeType::Unchanged),
        ));
    }

    /**
     * @param  array<array-key, RollbackIssueData>  $issues
     * @return list<string>
     */
    private function issueMessages(array $issues): array
    {
        return array_values(array_map(static fn (RollbackIssueData $issue): string => $issue->message, $issues));
    }
}
