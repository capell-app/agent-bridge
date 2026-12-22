<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Health;

use Capell\Core\Contracts\DoctorCheck;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Override;

/**
 * Puts the readiness check that capell:agent:connect refuses on into capell:doctor,
 * so the two read one result and cannot disagree.
 */
final class AgentBridgeConnectivityDoctorCheck implements DoctorCheck
{
    #[Override]
    public function check(bool $installSummary = false): DoctorCheckResultData
    {
        return AgentBridgeHealthCheck::checkConnectivity();
    }
}
