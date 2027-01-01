<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Actions;

use Capell\AgentBridge\Models\CapellAgentBridgeToken;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static CapellAgentBridgeToken run(CapellAgentBridgeToken $token, ?Authenticatable $actor = null)
 */
final class RevokeAgentBridgeTokenAction
{
    use AsFake;
    use AsObject;

    public function handle(CapellAgentBridgeToken $token, ?Authenticatable $actor = null): CapellAgentBridgeToken
    {
        $isNew = $token->revoked_at === null;

        DB::transaction(static function () use ($token, $actor, $isNew): void {
            $token->forceFill([
                'is_enabled' => false,
                'revoked_at' => $token->revoked_at ?? now(),
            ])->save();

            if ($isNew) {
                AuditAgentBridgeCapabilityAction::run(
                    event: 'capell_agent-bridge.token.revoked',
                    token: $token,
                    user: $actor ?? auth()->user(),
                );
            }
        });

        return $token;
    }
}
