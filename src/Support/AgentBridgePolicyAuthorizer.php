<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Support;

use Capell\Admin\Support\SiteScope;
use Capell\Core\Contracts\Permissions\UserAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

final class AgentBridgePolicyAuthorizer
{
    public const string CLEAR_CACHE_ABILITY = 'capell-agent-bridge.clear-cache';

    /** Held by a global administrator, for commands that change the whole installation. */
    public const string GLOBAL_ADMIN_ABILITY = 'capell-agent-bridge.global-admin';

    public function authorize(
        ?Authenticatable $actor,
        string $ability,
        mixed $arguments = [],
    ): Authenticatable {
        throw_unless(
            $actor instanceof Authenticatable,
            AuthorizationException::class,
            __('capell-agent-bridge::admin.capability_authenticated_actor_required'),
        );

        Gate::forUser($actor)->authorize($ability, $arguments);

        return $actor;
    }

    public function allows(
        ?Authenticatable $actor,
        string $ability,
        mixed $arguments = [],
    ): bool {
        return $actor instanceof Authenticatable
            && Gate::forUser($actor)->allows($ability, $arguments);
    }

    public function authorizeGlobalAdmin(?Authenticatable $actor): Authenticatable
    {
        throw_unless(
            $actor instanceof Authenticatable,
            AuthorizationException::class,
            __('capell-agent-bridge::admin.capability_authenticated_actor_required'),
        );

        throw_unless(
            $this->isGlobalAdmin($actor),
            AuthorizationException::class,
            __('capell-agent-bridge::admin.capability_global_admin_required'),
        );

        return $actor;
    }

    public function isGlobalAdmin(Authenticatable $actor): bool
    {
        config('capell.roles.super_admin', config('filament-shield.super_admin.name', 'super_admin'));

        if (SiteScope::isGlobalActor($actor)) {
            return true;
        }

        return resolve(UserAccess::class)->isGlobalAdministrator($actor);
    }
}
