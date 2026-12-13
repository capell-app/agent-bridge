<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Support;

use Capell\Core\EventSourcing\Exceptions\EventSourcingException;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\Models\Page;
use Illuminate\Validation\ValidationException;

/**
 * Reads a page's saved versions from Core's event-sourced history without changing them.
 * A version the page does not have is a request error, never a server failure.
 */
final readonly class AgentBridgePageHistory
{
    public function __construct(
        private RollbackService $rollbackService,
    ) {}

    /**
     * The version the page's latest save recorded, or 0 when it has no history yet.
     */
    public function currentVersion(Page $page): int
    {
        $uuid = $this->uuid($page);

        return $uuid === null ? 0 : $this->rollbackService->currentVersion($uuid);
    }

    /**
     * The version whose content the page shows now. After a restore that is the version it
     * restored, not the restore itself.
     */
    public function liveVersion(Page $page): int
    {
        $uuid = $this->uuid($page);

        return $uuid === null ? 0 : $this->rollbackService->activeContentVersion($uuid);
    }

    /**
     * The page's full saved state at a version it has.
     *
     * @return array<string, mixed>
     */
    public function stateAt(Page $page, int $version, string $field): array
    {
        $uuid = $this->uuid($page);
        $current = $uuid === null ? 0 : $this->rollbackService->currentVersion($uuid);

        throw_if($uuid === null || $version < 1 || $version > $current, $this->unknownVersion($field, $version, $current));

        try {
            return $this->rollbackService->targetStateAt($uuid, $version);
        } catch (EventSourcingException) {
            throw $this->unknownVersion($field, $version, $current);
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

    private function uuid(Page $page): ?string
    {
        $uuid = $page->uuid;

        return is_string($uuid) && $uuid !== '' ? $uuid : null;
    }

    private function unknownVersion(string $field, int $version, int $current): ValidationException
    {
        return ValidationException::withMessages([
            $field => $current === 0
                ? __('capell-agent-bridge::admin.page_versions_none')
                : __('capell-agent-bridge::admin.page_version_unknown', ['version' => $version, 'current' => $current]),
        ]);
    }
}
