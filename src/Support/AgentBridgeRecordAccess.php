<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Support;

use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Checks a person's permission on one record, in the permission team of the record's own
 * site and within the sites the running token is limited to. A capability that reads or
 * changes a site's records uses this for each of them, so a token never reaches more than
 * the person it acts as, or more than its own limit.
 */
final class AgentBridgeRecordAccess
{
    public static function actor(?Authenticatable $user): Authenticatable
    {
        throw_unless(
            $user instanceof Authenticatable,
            AuthorizationException::class,
            (string) __('capell-agent-bridge::admin.capability_authenticated_actor_required'),
        );

        return $user;
    }

    public static function allows(?Authenticatable $user, string $ability, Model $record, string $siteColumn = 'site_id'): bool
    {
        if (! $user instanceof Authenticatable) {
            return false;
        }

        $siteId = $record->getAttribute($siteColumn);
        $siteId = is_numeric($siteId) ? (int) $siteId : null;
        $tokenSiteIds = AgentBridgeTokenSiteRestriction::current();

        if ($tokenSiteIds !== null && ! in_array($siteId, $tokenSiteIds, true)) {
            return false;
        }

        return (bool) PermissionTeamContext::run(
            $siteId,
            static fn (): bool => Gate::forUser($user)->allows($ability, $record),
            $user instanceof Model ? $user : null,
        );
    }

    public static function authorize(?Authenticatable $user, string $ability, Model $record, string $siteColumn = 'site_id'): Authenticatable
    {
        $actor = self::actor($user);

        throw_unless(
            self::allows($actor, $ability, $record, $siteColumn),
            AuthorizationException::class,
            (string) __('capell-agent-bridge::admin.capability_record_forbidden'),
        );

        return $actor;
    }

    /**
     * Narrows a query to the sites the person works on and the running token is limited to.
     * It keeps a list from filling up with records the person would be refused; each record
     * still needs {@see self::allows()}.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    public static function constrainToReachableSites(Builder $query, ?Authenticatable $user, string $siteColumn = 'site_id'): void
    {
        $siteIds = AgentBridgeTokenSiteRestriction::narrow(self::reachableSiteIds(self::actor($user)));

        if ($siteIds !== null) {
            $query->whereIn($query->getModel()->qualifyColumn($siteColumn), $siteIds);
        }
    }

    /**
     * Every site the person has a role on, whichever one is active, or null for all of them.
     *
     * @return list<int>|null
     */
    public static function reachableSiteIds(Authenticatable $user): ?array
    {
        if (AgentBridgePageAccess::isGlobalAdmin($user)) {
            return null;
        }

        return array_values(resolve(UserAccess::class)->assignedSiteIds($user, acrossAllSites: true)->unique()->all());
    }
}
