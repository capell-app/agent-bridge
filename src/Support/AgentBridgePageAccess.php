<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Support;

use Capell\Admin\Support\SiteScope;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

final class AgentBridgePageAccess
{
    public static function authorizeSite(?Authenticatable $user, int $siteId, string $field = 'site_id'): void
    {
        $assignedSiteIds = self::authorizedSiteIds($user, $field);

        if ($assignedSiteIds === null) {
            return;
        }

        foreach ($assignedSiteIds as $assignedSiteId) {
            if ((int) $assignedSiteId === $siteId) {
                return;
            }
        }

        throw ValidationException::withMessages([
            $field => __('capell-agent-bridge::admin.capability_site_forbidden'),
        ]);
    }

    /**
     * Refuses restoring a page to a saved state that would put it on a site the person or
     * the running token cannot reach, so a restore never moves a page out of their reach.
     *
     * @param  array<string, mixed>  $targetState  the page state the restore would write
     */
    public static function authorizeRollbackTarget(?Authenticatable $user, array $targetState): void
    {
        $siteId = data_get($targetState, 'attributes.site_id');

        try {
            if (is_int($siteId)) {
                self::authorizeSite($user, $siteId, 'version');
            }
        } catch (ValidationException) {
            throw new AuthorizationException((string) __('capell-agent-bridge::admin.page_rollback_forbidden'));
        }
    }

    /**
     * @param  list<string>  $with
     */
    public static function authorizedPage(?Authenticatable $user, int $pageId, array $with = []): Page
    {
        $query = Page::query()->whereKey($pageId);

        if ($with !== []) {
            $query->with($with);
        }

        /** @var Page $page */
        $page = $query->firstOrFail();
        $siteId = $page->getAttribute('site_id');

        if ($siteId === null) {
            self::authorizeGlobalPage($user);

            return $page;
        }

        if (! is_int($siteId)) {
            throw ValidationException::withMessages([
                'page_id' => __('capell-agent-bridge::admin.capability_site_forbidden'),
            ]);
        }

        self::authorizeSite($user, $siteId, 'page_id');

        return $page;
    }

    /**
     * Return null when every site is reachable, otherwise the exact site IDs the
     * authenticated actor may address through Agent Bridge, narrowed to the sites the
     * running token is limited to.
     *
     * @return list<int>|null
     */
    public static function authorizedSiteIds(?Authenticatable $user, string $field = 'site'): ?array
    {
        return AgentBridgeTokenSiteRestriction::narrow(self::ownerSiteIds(self::requireUser($user, $field), $field));
    }

    /** @param Builder<Page> $query */
    public static function constrainPageQuery(Builder $query, ?Authenticatable $user): void
    {
        $siteIds = self::authorizedSiteIds($user, 'page');

        if ($siteIds !== null) {
            $query->whereIn($query->getModel()->qualifyColumn('site_id'), $siteIds);
        }
    }

    /** @param Builder<Site> $query */
    public static function constrainSiteQuery(Builder $query, ?Authenticatable $user): void
    {
        $siteIds = self::authorizedSiteIds($user);

        if ($siteIds !== null) {
            $query->whereKey($siteIds);
        }
    }

    /** Whether this is the person signed in, or the owner of the token in use: the one whose rights Core's own checks read. */
    public static function isSignedIn(?Authenticatable $user): bool
    {
        $signedIn = auth()->user();

        return $user instanceof Authenticatable
            && $signedIn instanceof Authenticatable
            && $signedIn::class === $user::class
            && AgentBridgeValue::identifier($signedIn->getAuthIdentifier(), 'Signed-in user') === AgentBridgeValue::identifier($user->getAuthIdentifier(), 'User auth identifier');
    }

    public static function isGlobalAdmin(Authenticatable $user): bool
    {
        return resolve(UserAccess::class)->isGlobalAdministrator($user)
            || SiteScope::isGlobalActor($user);
    }

    /** @return list<int>|null */
    private static function ownerSiteIds(Authenticatable $user, string $field): ?array
    {
        if (self::isGlobalAdmin($user)) {
            return null;
        }

        $siteIds = resolve(UserAccess::class)->assignedSiteIds($user)->unique()->values()->all();

        // An account Capell can give no sites to is refused; one that merely has none yet gets an empty list.
        if ($siteIds === [] && (InstallMode::isEmbedded() || ! method_exists($user, 'getAssignedSiteIds'))) {
            throw ValidationException::withMessages([
                $field => __('capell-agent-bridge::admin.capability_site_forbidden'),
            ]);
        }

        return array_values($siteIds);
    }

    private static function authorizeGlobalPage(?Authenticatable $user): void
    {
        // A page outside every site is reachable only by a global administrator, and never
        // by a token limited to particular sites.
        if ($user instanceof Authenticatable && self::isGlobalAdmin($user) && AgentBridgeTokenSiteRestriction::current() === null) {
            return;
        }

        throw ValidationException::withMessages([
            'page_id' => __('capell-agent-bridge::admin.capability_site_forbidden'),
        ]);
    }

    private static function requireUser(?Authenticatable $user, string $field): Authenticatable
    {
        if ($user instanceof Authenticatable) {
            return $user;
        }

        throw ValidationException::withMessages([
            $field => __('capell-agent-bridge::admin.capability_site_requires_user'),
        ]);
    }
}
