<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Actions\Pages;

use Capell\Admin\Support\EventSourcing\EventSourcedRestoreAccess;
use Capell\AgentBridge\Contracts\CapellAgentBridgeCapabilityAction;
use Capell\AgentBridge\Data\Capabilities\ComparePageVersionsCapabilityInputData;
use Capell\AgentBridge\Data\CapabilityInvocationData;
use Capell\AgentBridge\Data\CapabilityResultData;
use Capell\AgentBridge\Support\AgentBridgePageAccess;
use Capell\AgentBridge\Support\AgentBridgePageHistory;
use Capell\AgentBridge\Support\AgentBridgePageVisibleState;
use Capell\AgentBridge\Support\AgentBridgeRecordResolver;
use Capell\Core\EventSourcing\Rollback\RollbackChangeType;
use Capell\Core\Models\Page;
use Illuminate\Validation\ValidationException;

/**
 * Compares two saved versions of a page field by field: each readable field that differs,
 * with its value in the earlier and the later version. Only the fields an assistant may read
 * are compared (see AgentBridgePageVisibleState); text is reduced to plain text and a long
 * value is cut to its first 2 KB. It reads the history only.
 */
final class ComparePageVersionsCapabilityAction implements CapellAgentBridgeCapabilityAction
{
    public const int MAX_VALUE_BYTES = 2_048;

    public const int MAX_CHANGES = 50;

    /**
     * The encoded size the listed changes may reach, well inside the bridge's response limit.
     */
    private const int MAX_CHANGES_BYTES = 160_000;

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
            'from' => ['required', 'integer', 'min:1'],
            'to' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ])->validate();

        $payload = ComparePageVersionsCapabilityInputData::fromPayload($invocation->payload);
        $page = resolve(AgentBridgeRecordResolver::class)->page(
            user: $invocation->user,
            reference: $payload->page_id ?? $payload->page ?? '',
            siteReference: $payload->site_id ?? $payload->site,
        );
        $history = resolve(AgentBridgePageHistory::class);
        $to = $payload->to ?? $history->currentVersion($page);

        throw_if($payload->from >= $to, ValidationException::withMessages([
            'from' => __('capell-agent-bridge::admin.page_versions_from_not_earlier', ['to' => $to]),
        ]));

        if (! $this->mayRestore($invocation, $page)) {
            $history->assertSaysWhoseItIs($page, $payload->from, 'from');
            $history->assertSaysWhoseItIs($page, $to, 'to');
        }

        $fromState = $history->stateAt($page, $payload->from, 'from');
        $toState = $history->stateAt($page, $to, 'to');

        $visible = AgentBridgePageVisibleState::for($page);
        $changes = $this->fieldChanges($visible->fields($fromState), $visible->fields($toState));

        $listed = $this->within($changes);

        return new CapabilityResultData(
            ok: true,
            message: $changes === []
                ? (string) __('capell-agent-bridge::admin.result_page_versions_same', ['from' => $payload->from, 'to' => $to])
                : (string) __('capell-agent-bridge::admin.result_page_versions_compared', ['from' => $payload->from, 'to' => $to]),
            data: [
                'page' => $history->pageSummary($page),
                'from' => $payload->from,
                'to' => $to,
                'count' => count($changes),
                'has_more' => count($listed) < count($changes),
                'changes' => $listed,
            ],
        );
    }

    /**
     * Page History's rule for showing what a version holds. A token also needs the scope to edit pages.
     */
    private function mayRestore(CapabilityInvocationData $invocation, Page $page): bool
    {
        // capell-permission-scan: token-ability scope of the assistant's key, not a role permission; the person's own right is asked below
        return ($invocation->client?->can('capell.pages.write') ?? true)
            && AgentBridgePageAccess::isSignedIn($invocation->user)
            && resolve(EventSourcedRestoreAccess::class)->allows($page);
    }

    /**
     * The first changes that fit the response, at most 50.
     *
     * @param  list<array{path: string, change: string, before: string|int|float|bool|null, after: string|int|float|bool|null, truncated: bool}>  $changes
     * @return list<array{path: string, change: string, before: string|int|float|bool|null, after: string|int|float|bool|null, truncated: bool}>
     */
    private function within(array $changes): array
    {
        $listed = [];
        $bytes = 0;

        foreach (array_slice($changes, 0, self::MAX_CHANGES) as $change) {
            $bytes += strlen((string) json_encode($change, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

            if ($bytes > self::MAX_CHANGES_BYTES) {
                break;
            }

            $listed[] = $change;
        }

        return $listed;
    }

    /**
     * The readable fields that differ between the two versions, by path, such as
     * translations.en.title.
     *
     * @param  array<string, array{label: string, value: string|int|float|bool|null}>  $before
     * @param  array<string, array{label: string, value: string|int|float|bool|null}>  $after
     * @return list<array{path: string, change: string, before: string|int|float|bool|null, after: string|int|float|bool|null, truncated: bool}>
     */
    private function fieldChanges(array $before, array $after): array
    {
        $changes = [];

        foreach (array_values(array_unique([...array_keys($before), ...array_keys($after)])) as $path) {
            $path = (string) $path;
            $beforeValue = $before[$path]['value'] ?? null;
            $afterValue = $after[$path]['value'] ?? null;

            if ($beforeValue === $afterValue) {
                continue;
            }

            $truncated = false;
            $changes[] = [
                'path' => $path,
                'change' => match (true) {
                    $beforeValue === null => RollbackChangeType::Added->value,
                    $afterValue === null => RollbackChangeType::Removed->value,
                    default => RollbackChangeType::Modified->value,
                },
                'before' => $this->bounded($beforeValue, $truncated),
                'after' => $this->bounded($afterValue, $truncated),
                'truncated' => $truncated,
            ];
        }

        return $changes;
    }

    private function bounded(string|int|float|bool|null $value, bool &$truncated): string|int|float|bool|null
    {
        if (! is_string($value) || strlen($value) <= self::MAX_VALUE_BYTES) {
            return $value;
        }

        $truncated = true;

        return mb_strcut($value, 0, self::MAX_VALUE_BYTES);
    }
}
