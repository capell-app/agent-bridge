<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Tests\Fixtures;

use BezhanSalleh\FilamentShield\Traits\HasPanelShield;
use Filament\Models\Contracts\FilamentUser;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Spatie\Permission\Traits\HasRoles;

/** A person who signs in to the admin through a role, as Capell sets it up. */
final class RoleUser extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    use HasPanelShield;
    use HasRoles;

    protected $table = 'users';

    protected $guarded = [];

    public function guardName(): string
    {
        return 'web';
    }
}
