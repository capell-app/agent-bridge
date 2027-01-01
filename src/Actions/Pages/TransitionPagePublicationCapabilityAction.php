<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Actions\Pages;

use Capell\Admin\Actions\Publishing\BuildPublishReadinessAction;
use Capell\Admin\Data\Publishing\PublishReadinessData;
use Capell\Admin\Support\Publishing\ScheduleTime;
use Capell\AgentBridge\Contracts\CapellAgentBridgeCapabilityAction;
use Capell\AgentBridge\Data\Capabilities\TransitionPagePublicationCapabilityInputData;
use Capell\AgentBridge\Data\CapabilityInvocationData;
use Capell\AgentBridge\Data\CapabilityResultData;
use Capell\AgentBridge\Support\AgentBridgeContentLock;
use Capell\AgentBridge\Support\AgentBridgePolicyAuthorizer;
use Capell\AgentBridge\Support\AgentBridgeRecordResolver;
use Capell\AgentBridge\Support\AgentBridgeTypedMoment;
use Capell\AgentBridge\Support\AgentBridgeValue;
use Capell\Core\Actions\Publishing\EvaluatePublicationTransitionAction;
use Capell\Core\Actions\Publishing\TransitionPublicationAction;
use Capell\Core\Data\Publishing\PublicationTransitionRequestData;
use Capell\Core\Data\Publishing\PublicationTransitionResultData;
use Capell\Core\Enums\Publishing\PublicationTransition;
use Capell\Core\Enums\Publishing\PublicationTransitionOutcome;
use Capell\Core\Models\Page;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class TransitionPagePublicationCapabilityAction implements CapellAgentBridgeCapabilityAction
{
    public function preview(CapabilityInvocationData $invocation): CapabilityResultData
    {
        [$page, $request] = $this->context($invocation);
        resolve(AgentBridgeContentLock::class)->assertUnlocked($page, $invocation->user);
        $result = $this->evaluateTransition($request);

        return new CapabilityResultData(
            ok: $this->isSuccessful($result),
            message: $this->withMoment($page, $request, (string) __('capell-agent-bridge::admin.result_page_publication_preview', [
                'transition' => $request->transition->value,
            ])),
            data: $this->resultPayload($page, $result, $request),
            warnings: $this->readinessWarnings($page, $request->transition),
        );
    }

    public function execute(CapabilityInvocationData $invocation): CapabilityResultData
    {
        [$page, $request] = $this->context($invocation);
        $result = resolve(AgentBridgeContentLock::class)->hold($page, $invocation->user, fn (): PublicationTransitionResultData => $this->executeTransition($request));

        return new CapabilityResultData(
            ok: $this->isSuccessful($result),
            message: $this->withMoment($page, $request, (string) __('capell-agent-bridge::admin.result_page_publication_executed', [
                'transition' => $request->transition->value,
                'outcome' => $result->outcome->value,
            ])),
            data: $this->resultPayload($page->fresh() ?? $page, $result, $request),
            warnings: $this->readinessWarnings($page, $request->transition),
        );
    }

    /** @return array{Page, PublicationTransitionRequestData} */
    private function context(CapabilityInvocationData $invocation): array
    {
        $transition = $this->transition($invocation->capability->key);
        $rules = [
            'page' => ['required_without:page_id'],
            'page_id' => ['required_without:page', 'integer'],
            'site' => ['sometimes', 'nullable'],
            'site_id' => ['sometimes', 'nullable', 'integer'],
            'publish_at' => [$transition === PublicationTransition::SchedulePublish ? 'required' : 'prohibited', 'string'],
            'unpublish_at' => [$transition === PublicationTransition::ScheduleUnpublish ? 'required' : 'prohibited', 'string'],
        ];
        validator($invocation->payload, $rules)->validate();
        $payload = TransitionPagePublicationCapabilityInputData::fromPayload($invocation->payload);
        $page = resolve(AgentBridgeRecordResolver::class)->page(
            user: $invocation->user,
            reference: $payload->page_id ?? $payload->page ?? '',
            siteReference: $payload->site_id ?? $payload->site,
            with: ['site', 'blueprint', 'layout', 'translations', 'pageUrls'],
        );
        $actor = resolve(AgentBridgePolicyAuthorizer::class)->authorize($invocation->user, 'update', $page);
        $requestedTime = match ($transition) {
            PublicationTransition::SchedulePublish => $this->moment($page, 'publish_at', (string) $payload->publish_at),
            PublicationTransition::ScheduleUnpublish => $this->moment($page, 'unpublish_at', (string) $payload->unpublish_at),
            default => null,
        };

        return [$page, new PublicationTransitionRequestData(
            record: $page,
            transition: $transition,
            actor: $actor,
            now: CarbonImmutable::now(),
            requestedTime: $requestedTime,
        )];
    }

    /**
     * A time without a zone of its own is meant in the zone of the page's site, as in the page editor.
     * Dates are stored in the application's zone, and saving one does not convert it.
     */
    private function moment(Page $page, string $field, string $typed): CarbonImmutable
    {
        $moment = AgentBridgeTypedMoment::read($typed, ScheduleTime::zoneFor($page))?->setTimezone(config()->string('app.timezone'));
        throw_unless($moment instanceof CarbonImmutable, ValidationException::withMessages([
            $field => (string) __('validation.date', ['attribute' => str_replace('_', ' ', $field)]),
        ]));
        validator([$field => $moment->toIso8601String()], [$field => ['after:now']])->validate();

        return $moment;
    }

    /** The preview is what somebody agrees to, so it says the day, the time and the zone. */
    private function withMoment(Page $page, PublicationTransitionRequestData $request, string $message): string
    {
        return $request->requestedTime instanceof CarbonImmutable
            ? $message . ' ' . ScheduleTime::confirm($request->requestedTime, ScheduleTime::zoneFor($page))
            : $message;
    }

    private function transition(string $capabilityKey): PublicationTransition
    {
        return match ($capabilityKey) {
            'capell.pages.publish_now' => PublicationTransition::PublishNow,
            'capell.pages.schedule_publish' => PublicationTransition::SchedulePublish,
            'capell.pages.schedule_unpublish' => PublicationTransition::ScheduleUnpublish,
            'capell.pages.unpublish' => PublicationTransition::Unpublish,
            'capell.pages.revert_to_draft' => PublicationTransition::RevertToDraft,
            default => throw new InvalidArgumentException(sprintf(
                'Capability [%s] is not a supported page publication transition.',
                $capabilityKey,
            )),
        };
    }

    /** @return array<string, mixed> */
    private function resultPayload(
        Page $page,
        PublicationTransitionResultData $result,
        PublicationTransitionRequestData $request,
    ): array {
        $readiness = $this->publishReadiness($page, $request);

        return [
            'page_id' => AgentBridgeValue::integer($page->getKey(), 'Page key'),
            'name' => AgentBridgeValue::string($page->name, 'Page name'),
            'transition' => $request->transition->value,
            'outcome' => $result->outcome->value,
            'before_state' => $result->beforeState->value,
            'after_state' => $result->afterState->value,
            'visible_from' => $result->visibleFrom?->toIso8601String(),
            'visible_until' => $result->visibleUntil?->toIso8601String(),
            'reason' => $result->reasonKey,
            'blocking_checks' => $readiness->blockingCheckIds,
            'allowed_transitions' => $readiness->allowedTransitions,
        ];
    }

    /** @return list<string> */
    private function readinessWarnings(Page $page, PublicationTransition $transition): array
    {
        if (! in_array($transition, [PublicationTransition::PublishNow, PublicationTransition::SchedulePublish], true)) {
            return [];
        }

        $blockingChecks = $this->publishReadiness($page)->blockingCheckIds;

        return $blockingChecks === []
            ? []
            : [(string) __('capell-agent-bridge::admin.warning_page_readiness_blockers', [
                'checks' => implode(', ', $blockingChecks),
            ])];
    }

    private function isSuccessful(PublicationTransitionResultData $result): bool
    {
        return in_array($result->outcome, [
            PublicationTransitionOutcome::Changed,
            PublicationTransitionOutcome::AlreadyCorrect,
        ], true);
    }

    private function evaluateTransition(PublicationTransitionRequestData $request): PublicationTransitionResultData
    {
        return EvaluatePublicationTransitionAction::run($request);
    }

    private function executeTransition(PublicationTransitionRequestData $request): PublicationTransitionResultData
    {
        return TransitionPublicationAction::run($request);
    }

    private function publishReadiness(
        Page $page,
        ?PublicationTransitionRequestData $request = null,
    ): PublishReadinessData {
        return BuildPublishReadinessAction::run($page, $request);
    }
}
