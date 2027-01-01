<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\AgentBridge\Actions\ConfirmAgentBridgeAdminCapabilityAction;
use Capell\AgentBridge\Actions\PreviewAgentBridgeAdminCapabilityAction;
use Capell\AgentBridge\Data\CapabilityData;
use Capell\AgentBridge\Data\CapabilityInvocationData;
use Capell\AgentBridge\Support\AgentBridgeCapabilityPolicy;
use Capell\AgentBridge\Support\AgentBridgePolicyAuthorizer;
use Capell\AgentBridge\Support\CapellAgentBridgeCapabilityRegistry;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Models\Site;
use Capell\Core\Support\CapellCoreManager;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\PermissionServiceProvider;

beforeEach(function (): void {
    config()->set('activitylog', require dirname(__DIR__, 4) . '/vendor/spatie/laravel-activitylog/config/activitylog.php');
    Relation::morphMap(['user' => User::class]);
    config(['permission.teams' => true, 'auth.providers.users.model' => User::class]);
    app()->register(PermissionServiceProvider::class);
    // The admin panel lets a super admin do everything; this test application has no panel.
    Gate::before(static fn (User $user): ?bool => $user->isGlobalAdmin() ? true : null);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    $manager = resolve(CapellCoreManager::class);
    $manager->registerPackage(
        name: 'vendor/agent-installable',
        type: PackageTypeEnum::Plugin,
        path: __DIR__ . '/../Fixtures/installable-package',
    );
    $manager->forcePackageInstalled('vendor/agent-installable', false);

    $this->sites = Site::factory()->count(2)->create()->all();
});

afterEach(function (): void {
    auth()->forgetUser();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
});

/**
 * Somebody who holds the right of the Extensions page, or another one, on the given sites and works on the first of them now.
 *
 * @param  list<Site>  $sites
 */
function personManagingExtensionsOn(array $sites, string $right = ExtensionsPage::MANAGE_PERMISSION): User
{
    $user = User::factory()->createOne();
    $role = Role::query()->create(['name' => fake()->unique()->slug(), 'guard_name' => 'web', 'team_id' => null]);
    $role->givePermissionTo(Permission::findOrCreate($right, 'web'));

    foreach ($sites as $site) {
        $user->assignRoleForSite($site, $role);
    }

    auth()->setUser($user);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId($sites[0]->id);

    return $user;
}

function packageCapabilityFor(string $key): CapabilityData
{
    return resolve(CapellAgentBridgeCapabilityRegistry::class)->get($key);
}

/**
 * Whether the capability itself lets the person in, without the check that stands before it.
 *
 * @param  array<string, mixed>  $payload
 */
function packageActionLetsIn(User $user, string $key, array $payload): bool
{
    $capability = packageCapabilityFor($key);

    try {
        return resolve($capability->actionClass)->preview(new CapabilityInvocationData($capability, $payload, null, $user))->ok;
    } catch (AuthorizationException) {
        return false;
    }
}

it('asks for the same right as the Extensions page when installing through the bridge', function (string $key, array $payload): void {
    $capabilities = collect([packageCapabilityFor($key)]);

    $user = personManagingExtensionsOn([$this->sites[0]]);
    expect(ExtensionsPage::canManageExtensions())->toBeFalse()
        ->and(fn (): array => PreviewAgentBridgeAdminCapabilityAction::run($key, $payload, $user))->toThrow(AuthorizationException::class)
        ->and(packageActionLetsIn($user, $key, $payload))->toBeFalse()
        ->and(AgentBridgeCapabilityPolicy::usableBy($user, $capabilities))->toBeEmpty()
        ->and(AgentBridgeCapabilityPolicy::canUseAny($user, $capabilities))->toBeFalse();

    $user = personManagingExtensionsOn($this->sites);
    expect(ExtensionsPage::canManageExtensions())->toBeTrue()
        ->and(PreviewAgentBridgeAdminCapabilityAction::run($key, $payload, $user)['capability'])->toBe($key)
        ->and(packageActionLetsIn($user, $key, $payload))->toBeTrue()
        ->and(AgentBridgeCapabilityPolicy::usableBy($user, $capabilities))->toHaveCount(1);

    $superAdmin = User::factory()->createOne();
    $superAdmin->assignGlobalRole('super_admin');

    auth()->setUser($superAdmin);
    expect(PreviewAgentBridgeAdminCapabilityAction::run($key, $payload, $superAdmin)['capability'])->toBe($key)
        ->and(packageActionLetsIn($superAdmin, $key, $payload))->toBeTrue();
})->with([
    'search' => ['capell.packages.search', []],
    'inspect' => ['capell.packages.inspect', ['package' => 'vendor/agent-installable']],
    'install' => ['capell.packages.install', ['package' => 'vendor/agent-installable']],
]);

it('asks for the same right as the Extensions page again when an install is confirmed', function (): void {
    $user = personManagingExtensionsOn($this->sites);
    $preview = PreviewAgentBridgeAdminCapabilityAction::run('capell.packages.install', ['package' => 'vendor/agent-installable'], $user);

    $confirmationToken = $preview['confirmationToken'] ?? null;
    $this->assertIsString($confirmationToken);

    $user->removeRoleForSite($this->sites[1], $user->getRolesForSite($this->sites[1])->sole());

    expect(fn (): array => ConfirmAgentBridgeAdminCapabilityAction::run($confirmationToken, $user))->toThrow(AuthorizationException::class)
        ->and(resolve(CapellCoreManager::class)->isPackageInstalled('vendor/agent-installable'))->toBeFalse();
});

it('asks for the right to run upgrades as the Upgrade page does, of somebody who looks after every site', function (): void {
    $right = CapellPermission::RunUpgrades->name();
    $authorizer = resolve(AgentBridgePolicyAuthorizer::class);

    $user = personManagingExtensionsOn([$this->sites[0]], $right);
    expect($authorizer->allows($user, $right))->toBeFalse()
        ->and(fn () => $authorizer->authorize($user, $right))->toThrow(AuthorizationException::class);

    $user = personManagingExtensionsOn($this->sites, $right);
    expect($authorizer->allows($user, $right))->toBeTrue()
        ->and($authorizer->authorize($user, $right))->toBe($user);
});
