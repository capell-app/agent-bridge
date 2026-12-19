<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Tests\Support;

final class UpdateOnlyPagePolicy
{
    public function view(): bool
    {
        return true;
    }

    public function update(): bool
    {
        return true;
    }

    public function publish(): bool
    {
        return false;
    }
}
