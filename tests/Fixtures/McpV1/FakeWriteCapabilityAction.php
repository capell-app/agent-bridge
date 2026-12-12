<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Tests\Fixtures\McpV1;

use Capell\AgentBridge\Contracts\CapellAgentBridgeCapabilityAction;
use Capell\AgentBridge\Data\CapabilityInvocationData;
use Capell\AgentBridge\Data\CapabilityResultData;

/** A package's own write action, left open so a careless read can extend it. */
class FakeWriteCapabilityAction implements CapellAgentBridgeCapabilityAction
{
    public function preview(CapabilityInvocationData $invocation): CapabilityResultData
    {
        return new CapabilityResultData(ok: true, message: 'Previewed a reply.', data: []);
    }

    public function execute(CapabilityInvocationData $invocation): CapabilityResultData
    {
        return new CapabilityResultData(ok: true, message: 'Posted a reply.', data: []);
    }
}
