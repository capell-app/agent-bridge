<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Tests\Fixtures\McpV1;

use Spatie\LaravelData\Data;

final class FakeReadInputData extends Data
{
    public function __construct(
        public readonly ?string $query = null,
    ) {}
}
