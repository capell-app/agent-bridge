<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Tests\Fixtures;

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use RuntimeException;

/** A person whose admin sign-in can be taken away. */
final class PanelUser extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    protected $table = 'users';

    protected $guarded = [];

    public function canAccessPanel(Panel $panel): bool
    {
        throw_if($this->getAttribute('name') === 'Cannot be read', RuntimeException::class, 'The roles cannot be read.');

        return $this->getAttribute('name') !== 'Left the team';
    }
}
