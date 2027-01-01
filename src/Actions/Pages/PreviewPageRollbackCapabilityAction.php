<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Actions\Pages;

use Capell\AgentBridge\Contracts\CapellAgentBridgeCapabilityAction;
use Capell\AgentBridge\Data\Capabilities\PreviewPageRollbackCapabilityInputData;
use Capell\AgentBridge\Data\CapabilityInvocationData;
use Capell\AgentBridge\Data\CapabilityResultData;
use Capell\AgentBridge\Support\AgentBridgePageAccess;
use Capell\AgentBridge\Support\AgentBridgePageHistory;
use Capell\AgentBridge\Support\AgentBridgePageVisibleState;
use Capell\AgentBridge\Support\AgentBridgeRecordResolver;
use Capell\Core\EventSourcing\Exceptions\EventSourcingException;
use Capell\Core\EventSourcing\Rollback\Actions\BuildRollbackPreviewAction;
use Capell\Core\EventSourcing\Rollback\RollbackChangeType;
use Capell\Core\EventSourcing\Rollback\RollbackIssueData;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Illuminate\Validation\ValidationException;

/**
 * Checks what restoring a page to an earlier version would do, so an assistant can propose
 * the restore for a person to run from Page History. It reports which readable fields
 * would change (the fields compare_versions shows) and anything that would stop the
 * restore, such as a URL another page now uses. It changes nothing, and it shows no field
 * values.
 */
final class PreviewPageRollbackCapabilityAction implements CapellAgentBridgeCapabilityAction
{
    /**
     * Core's checks whose messages and paths name only records an assistant may know about.
     *
     * @var list<string>
     */
    private const array DESCRIBED_ISSUES = [
        'needs_review',
        'missing_blueprint',
        'missing_layout',
        'missing_parent',
        'missing_terms',
        'version_of_unknown_copy',
        'version_without_words',
        'version_without_addresses',
        'version_property_values_stay',
    ];

    /** Names the way to History with the words the page editor itself shows. */
    public static function historyMessage(string $key): string
    {
        return (string) __('capell-agent-bridge::admin.' . $key, [
            'panel' => (string) __('capell-admin::publish_panel.title'),
            'history' => (string) __('capell-admin::event-sourcing.version_history'),
        ]);
    }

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
            'to_version' => ['required', 'integer', 'min:1'],
        ])->validate();

        $payload = PreviewPageRollbackCapabilityInputData::fromPayload($invocation->payload);
        $page = resolve(AgentBridgeRecordResolver::class)->page(
            user: $invocation->user,
            reference: $payload->page_id ?? $payload->page ?? '',
            siteReference: $payload->site_id ?? $payload->site,
        );
        $history = resolve(AgentBridgePageHistory::class);
        $currentVersion = $history->currentVersion($page);

        throw_if($payload->to_version >= $currentVersion, ValidationException::withMessages([
            'to_version' => __('capell-agent-bridge::admin.page_rollback_version_not_earlier', ['current' => $currentVersion]),
        ]));

        $history->assertHasVersion($page, $payload->to_version, 'to_version');

        try {
            $preview = BuildRollbackPreviewAction::run($page, $payload->to_version);
        } catch (EventSourcingException) {
            throw ValidationException::withMessages([
                'to_version' => __('capell-agent-bridge::admin.page_rollback_unavailable'),
            ]);
        }

        // The earlier version must keep the page on a site the person and the token can reach.
        AgentBridgePageAccess::authorizeRollbackTarget($invocation->user, resolve(RollbackService::class)->targetStateAt((string) $page->uuid, $payload->to_version));

        $blocked = $preview->isBlocked();
        $visible = AgentBridgePageVisibleState::for($page);
        $publicUrls = array_merge(...array_values($visible->publicUrls($preview->targetState['pageUrls'] ?? null)));
        $currentState = $history->stateAt($page, $currentVersion, 'to_version');

        return new CapabilityResultData(
            ok: true,
            message: $blocked
                ? (string) __('capell-agent-bridge::admin.result_page_rollback_check_blocked', ['version' => $payload->to_version])
                : (string) __('capell-agent-bridge::admin.result_page_rollback_check_ready', ['version' => $payload->to_version]),
            data: [
                'page' => $history->pageSummary($page),
                'current_version' => $currentVersion,
                'to_version' => $payload->to_version,
                'blocked' => $blocked,
                'changes' => $this->changes(
                    $visible->fields($currentState),
                    // What the version does not bring back stays as it is, so it is not a change.
                    $visible->fields([...$currentState, ...$preview->targetState]),
                ),
                'blocking_issues' => $this->issues($preview->blockingIssues(), $publicUrls),
                'warnings' => $this->issues($preview->warnings(), $publicUrls),
            ],
        );
    }

    /**
     * Which readable fields would change, without the values themselves.
     *
     * @param  array<string, array{label: string, value: string|int|float|bool|null}>  $current
     * @param  array<string, array{label: string, value: string|int|float|bool|null}>  $target
     * @return list<array{path: string, label: string, change: string}>
     */
    private function changes(array $current, array $target): array
    {
        $changes = [];

        foreach (array_values(array_unique([...array_keys($current), ...array_keys($target)])) as $path) {
            $path = (string) $path;
            $now = $current[$path]['value'] ?? null;
            $then = $target[$path]['value'] ?? null;

            if ($now === $then) {
                continue;
            }

            $changes[] = [
                'path' => $path,
                'label' => $target[$path]['label'] ?? $current[$path]['label'] ?? $path,
                'change' => match (true) {
                    $now === null => RollbackChangeType::Added->value,
                    $then === null => RollbackChangeType::Removed->value,
                    default => RollbackChangeType::Modified->value,
                },
            ];
        }

        return $changes;
    }

    /**
     * What stops or affects the restore. Core's own checks name page records the assistant
     * may know about; a URL conflict is named only for a public URL, and anything else is
     * described in general terms, so a check never reveals a field the assistant cannot read.
     *
     * @param  list<RollbackIssueData>  $issues
     * @param  list<string>  $publicUrls
     * @return list<array{code: string, message: string, path: string|null}>
     */
    private function issues(array $issues, array $publicUrls): array
    {
        return array_map(static function (RollbackIssueData $issue) use ($publicUrls): array {
            if (in_array($issue->code, self::DESCRIBED_ISSUES, true)) {
                return ['code' => $issue->code, 'message' => $issue->message, 'path' => $issue->path];
            }

            if ($issue->code === 'page_url_conflict') {
                $url = is_string($issue->path) && str_starts_with($issue->path, 'pageUrls.') ? substr($issue->path, strlen('pageUrls.')) : null;

                return in_array($url, $publicUrls, true)
                    ? ['code' => $issue->code, 'message' => $issue->message, 'path' => $issue->path]
                    : ['code' => $issue->code, 'message' => self::historyMessage('page_rollback_issue_url_conflict'), 'path' => null];
            }

            return ['code' => $issue->code, 'message' => self::historyMessage('page_rollback_issue_other'), 'path' => null];
        }, $issues);
    }
}
