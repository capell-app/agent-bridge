<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Support;

use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Whether the owner of a key may still sign in to the admin. A node that serves visitors only has no admin
 * loaded, and the answer there comes from the same place: the person's own account and roles.
 */
final class AgentBridgeOwnerSignIn
{
    /** Null when it cannot be answered here. */
    public static function allowed(object $user): ?bool
    {
        if (! $user instanceof FilamentUser) {
            return true;
        }

        try {
            $panel = self::panel();
            $admitted = static fn (): bool => $user->canAccessPanel($panel);

            // A role may let a person in on one of their sites only, and a key has no site selected yet.
            return $admitted() || ($user instanceof Model && $user instanceof Authenticatable && array_any(
                AgentBridgeRecordAccess::reachableSiteIds($user) ?? [],
                static fn (int $siteId): bool => PermissionTeamContext::run($siteId, $admitted, $user),
            ));
        } catch (Throwable $throwable) {
            report($throwable);

            return null;
        }
    }

    /** The role names the account is asked for. They come with the admin's own packages, which such a node leaves out. */
    public static function nameSignInRoles(): void
    {
        if (is_array(config('filament-shield'))) {
            return;
        }

        config()->set('filament-shield', [
            'super_admin' => ['name' => config('capell.roles.super_admin', 'super_admin')],
            'panel_user' => ['enabled' => false, 'name' => 'panel_user'],
        ]);
    }

    /** The admin panel, or without one a bare panel of the same name for the account to answer about. */
    private static function panel(): Panel
    {
        $id = AdminPanelEntrypoint::panel();
        $panels = app()->bound('filament') ? Filament::getPanels() : [];

        return $panels[$id] ?? Panel::make()->id($id);
    }
}
