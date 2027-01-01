<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Support;

use Capell\AgentBridge\Contracts\ResolvesCapabilityPolicySite;
use Capell\AgentBridge\Data\CapabilityData;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The one check every way of running a capability goes through, for people and for tokens.
 *
 * A capability is refused when its registration does not state which permission it needs
 * and how it checks each record, or when nobody is signed in. Its policy ability is then
 * checked for the person, in the permission team of the site the capability's action says
 * the payload reaches (see ResolvesCapabilityPolicySite), or in the current team when it
 * names no site. The capability itself checks each record it reads or changes.
 */
final class AgentBridgeCapabilityPolicy
{
    /**
     * @param  array<array-key, mixed>  $payload
     */
    public static function authorize(CapabilityData $capability, ?Authenticatable $user, array $payload): void
    {
        self::assertStatesAccess($capability);

        throw_unless(
            $user instanceof Authenticatable,
            AuthorizationException::class,
            (string) __('capell-agent-bridge::admin.capability_authenticated_actor_required'),
        );

        if ($capability->policyAbility === null) {
            return;
        }

        $ability = $capability->policyAbility;

        self::withinSiteTeam($capability, $user, $payload, static function () use ($user, $ability): void {
            resolve(AgentBridgePolicyAuthorizer::class)->authorize($user, $ability);
        });
    }

    /**
     * Allows a capability offered to visitors to run with nobody signed in. Only a read that
     * was registered as public qualifies.
     */
    public static function authorizePublicRead(CapabilityData $capability): void
    {
        self::assertStatesAccess($capability);

        throw_unless(
            $capability->isPublicRead(),
            AuthorizationException::class,
            (string) __('capell-agent-bridge::admin.capability_authenticated_actor_required'),
        );
    }

    /**
     * The capabilities this person could use on at least one of their sites. A capability that
     * works on records is listed when the person may see that kind of record at all, or the
     * site it is about; which records they reach is still decided one by one when it runs.
     *
     * @param  Collection<int, CapabilityData>  $capabilities
     * @return Collection<int, CapabilityData>
     */
    public static function usableBy(Authenticatable $user, Collection $capabilities): Collection
    {
        $usable = [];
        $check = static function () use ($capabilities, $user, &$usable): void {
            foreach ($capabilities as $index => $capability) {
                $usable[$index] ??= self::isUsableInCurrentTeam($user, $capability) ? true : null;
            }
        };

        $check();

        foreach (AgentBridgeRecordAccess::reachableSiteIds($user) ?? [] as $siteId) {
            PermissionTeamContext::run($siteId, $check, $user instanceof Model ? $user : null);
        }

        return $capabilities
            ->filter(static fn (CapabilityData $capability, int $index): bool => ($usable[$index] ?? null) === true)
            ->values();
    }

    /**
     * Whether the person has a permission that at least one of these capabilities needs.
     * Being given a role on a site shows somebody that site, and is not enough on its own.
     *
     * @param  Collection<int, CapabilityData>  $capabilities
     */
    public static function canUseAny(Authenticatable $user, Collection $capabilities): bool
    {
        $check = static fn (): bool => $capabilities->contains(
            static fn (CapabilityData $capability): bool => self::isPermittedInCurrentTeam($user, $capability),
        );

        if ($check()) {
            return true;
        }

        return array_any(
            AgentBridgeRecordAccess::reachableSiteIds($user) ?? [],
            static fn (int $siteId): bool => PermissionTeamContext::run($siteId, $check, $user instanceof Model ? $user : null),
        );
    }

    private static function isUsableInCurrentTeam(Authenticatable $user, CapabilityData $capability): bool
    {
        if (self::isPermittedInCurrentTeam($user, $capability)) {
            return true;
        }

        // Core shows people the sites they work on without a permission for the Sites screen.
        $access = $capability->access;

        if ($capability->policyAbility !== null || $access?->recordModel !== Site::class || $access->recordAbility !== 'view') {
            return false;
        }

        $site = Site::query()->find(PermissionTeamContext::activeTeamId());

        return $site instanceof Site && Gate::forUser($user)->allows('view', $site);
    }

    private static function isPermittedInCurrentTeam(Authenticatable $user, CapabilityData $capability): bool
    {
        if (! $capability->statesAccess()) {
            return false;
        }

        if ($capability->policyAbility !== null) {
            return resolve(AgentBridgePolicyAuthorizer::class)->allows($user, $capability->policyAbility);
        }

        return Gate::forUser($user)->allows($capability->access?->recordAbility === 'create' ? 'create' : 'viewAny', $capability->access?->recordModel);
    }

    private static function assertStatesAccess(CapabilityData $capability): void
    {
        throw_unless(
            $capability->statesAccess(),
            AuthorizationException::class,
            (string) __('capell-agent-bridge::admin.capability_access_not_stated', ['capability' => $capability->key]),
        );
    }

    /**
     * @template TResult
     *
     * @param  array<array-key, mixed>  $payload
     * @param  callable(): TResult  $operation
     * @return TResult
     */
    private static function withinSiteTeam(CapabilityData $capability, Authenticatable $user, array $payload, callable $operation): mixed
    {
        $action = $capability->actionClass;

        if (! is_a($action, ResolvesCapabilityPolicySite::class, true)) {
            return $operation();
        }

        return PermissionTeamContext::run(
            $action::policySiteId($payload),
            $operation(...),
            $user instanceof Model ? $user : null,
        );
    }
}
