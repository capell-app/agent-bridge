<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Data\Capabilities;

use Capell\AgentBridge\Support\AgentBridgeValue;
use Spatie\LaravelData\Data;

final class ComparePageVersionsCapabilityInputData extends Data
{
    /**
     * @param  int|null  $to  the later version; the page's current version when null
     */
    public function __construct(
        public readonly int $from,
        public readonly ?int $to = null,
        public readonly int|string|null $page = null,
        public readonly ?int $page_id = null,
        public readonly int|string|null $site = null,
        public readonly ?int $site_id = null,
    ) {}

    /** @param array<string, mixed> $payload */
    public static function fromPayload(array $payload): self
    {
        return new self(
            from: AgentBridgeValue::integer($payload['from'] ?? null, 'Version to compare from'),
            to: AgentBridgeValue::nullableInteger($payload['to'] ?? null, 'Version to compare to'),
            page: AgentBridgeValue::reference($payload['page'] ?? null, 'Page reference'),
            page_id: AgentBridgeValue::nullableInteger($payload['page_id'] ?? null, 'Page ID'),
            site: AgentBridgeValue::reference($payload['site'] ?? null, 'Site reference'),
            site_id: AgentBridgeValue::nullableInteger($payload['site_id'] ?? null, 'Site ID'),
        );
    }
}
