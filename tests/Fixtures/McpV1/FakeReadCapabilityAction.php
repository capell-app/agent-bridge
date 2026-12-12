<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Tests\Fixtures\McpV1;

use Capell\AgentBridge\Contracts\CapellAgentBridgeCapabilityAction;
use Capell\AgentBridge\Data\CapabilityInvocationData;
use Capell\AgentBridge\Data\CapabilityResultData;

final class FakeReadCapabilityAction implements CapellAgentBridgeCapabilityAction
{
    public static int $executions = 0;

    public function preview(CapabilityInvocationData $invocation): CapabilityResultData
    {
        return $this->result();
    }

    public function execute(CapabilityInvocationData $invocation): CapabilityResultData
    {
        self::$executions++;

        return $this->result();
    }

    private function result(): CapabilityResultData
    {
        return new CapabilityResultData(
            ok: true,
            message: 'Read the reviews summary.',
            data: [
                'title' => 'Reviews summary',
                'count' => 3,
                'admin_url' => 'https://example.test/admin/reviews',
                'internal' => ['token' => 'raw-review-secret'],
            ],
        );
    }
}
