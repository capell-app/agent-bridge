<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Actions;

use Capell\AgentBridge\Data\CapabilityInvocationData;
use Capell\AgentBridge\Data\CapabilityResultData;
use Capell\AgentBridge\Support\AgentBridgeAdminCapabilityResolver;
use Capell\AgentBridge\Support\AgentBridgeAdminConfirmationStore;
use Capell\AgentBridge\Support\AgentBridgeValue;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/** @method static array<string, mixed> run(string $confirmationToken, Authenticatable $user) */
final class ConfirmAgentBridgeAdminCapabilityAction
{
    use AsFake;
    use AsObject;

    /** @return array<string, mixed> */
    public function handle(string $confirmationToken, Authenticatable $user): array
    {
        $record = resolve(AgentBridgeAdminConfirmationStore::class)->pull($user, $confirmationToken);
        $capability = resolve(AgentBridgeAdminCapabilityResolver::class)->resolve($record['capability_key'], $user, $record['payload']);

        $action = resolve($capability->actionClass);
        $invocation = new CapabilityInvocationData($capability, $record['payload'], user: $user, meta: [
            CapabilityInvocationData::CONFIRMED_PREVIEW_META => $record['preview'],
        ]);

        // Whatever stops a confirmed change is in the history, also when it is the fresh look before it.
        try {
            $currentPreview = $action->preview($invocation);

            if (! $currentPreview->ok) {
                throw ValidationException::withMessages([
                    'confirmation' => __('capell-agent-bridge::admin.command_confirmation_no_longer_valid'),
                ]);
            }

            $result = $action->execute($invocation);
        } catch (Throwable $throwable) {
            AuditAgentBridgeCapabilityAction::run(
                event: 'capell_agent-bridge.admin.failed',
                capabilityKey: $capability->key,
                scope: $capability->scope,
                payload: $record['payload'],
                result: new CapabilityResultData(
                    ok: false,
                    message: AgentBridgeValue::string(__('capell-agent-bridge::messages.confirmation.failed'), 'Agent Bridge failed change message'),
                    data: ['error' => class_basename($throwable)],
                ),
                user: $user,
            );

            throw $throwable;
        }

        AuditAgentBridgeCapabilityAction::run(
            event: $capability->auditEvent ?? 'capell_agent-bridge.admin.confirmed',
            capabilityKey: $capability->key,
            scope: $capability->scope,
            payload: $record['payload'],
            result: $result,
            user: $user,
        );

        return [
            'mode' => 'confirmed',
            'capability' => $capability->key,
            'result' => $result->toPayload(),
        ];
    }
}
