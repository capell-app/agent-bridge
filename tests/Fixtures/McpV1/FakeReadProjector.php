<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Tests\Fixtures\McpV1;

use Capell\AgentBridge\Contracts\McpV1OutputProjector;
use Override;

final class FakeReadProjector implements McpV1OutputProjector
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    #[Override]
    public function project(array $data): array
    {
        return [
            'title' => is_string($data['title'] ?? null) ? $data['title'] : '',
            'count' => is_int($data['count'] ?? null) ? $data['count'] : 0,
        ];
    }
}
