<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\AgentBridge\Actions\ConfirmAgentBridgeAdminCapabilityAction;
use Capell\AgentBridge\Actions\Pages\ApplyPageRollbackCapabilityAction;
use Capell\AgentBridge\Actions\PreviewAgentBridgeAdminCapabilityAction;
use Capell\AgentBridge\Actions\RevertAgentBridgeAuditEntryAction;
use Capell\AgentBridge\Data\CapabilityInvocationData;
use Capell\AgentBridge\Exceptions\AgentBridgeMcpV1ContentLockedException;
use Capell\AgentBridge\Models\CapellAgentBridgeAuditEntry;
use Capell\AgentBridge\Support\AgentBridgeMcpV1Policy;
use Capell\AgentBridge\Support\AgentBridgePageHistory;
use Capell\AgentBridge\Support\AgentBridgePageRevertPoints;
use Capell\AgentBridge\Support\CapellAgentBridgeCapabilityRegistry;
use Capell\AgentBridge\Tests\Fixtures\SiteAssignedUser;
use Capell\AgentBridge\Tests\Support\PageCopyInWorkspace;
use Capell\Core\Actions\ContentLocks\AcquireContentLockAction;
use Capell\Core\EventSourcing\Aggregates\PageAggregate;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\EventSourcing\Serializers\PageStateSerializer;
use Capell\Core\EventSourcing\Support\EventSourcedRegistry;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Gate as AccessGate;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    Cache::clear();
    config()->set('activitylog', require dirname(__DIR__, 4) . '/vendor/spatie/laravel-activitylog/config/activitylog.php');
    resolve(EventSourcedRegistry::class)->register(Page::class, PageAggregate::class, PageStateSerializer::class);
    pageRollbackGate(rollback: true);
});

/**
 * A gate that allows everything, except the page rollback permission when $rollback is false.
 */
function pageRollbackGate(bool $rollback): void
{
    $gate = new AccessGate(app(), static fn (): mixed => null);
    $gate->before(static fn (mixed $user, string $ability): bool => $rollback || $ability !== CapellPermission::RollbackPage->name());
    Gate::swap($gate);
}

/**
 * A page on site 1 saved as 'Original title', then as 'Later title'.
 *
 * @return array{0: Page, 1: int}
 */
function pageRollbackFixture(int $siteId = 1, string $later = 'Later title'): array
{
    $page = pageRollbackPage($siteId);
    $page->forceFill(['name' => 'Original title'])->save();
    $originalVersion = AgentBridgePageRevertPoints::currentVersion($page);
    $page->forceFill(['name' => $later])->save();

    expect($originalVersion)->toBeGreaterThan(0)
        ->and(AgentBridgePageRevertPoints::currentVersion($page))->toBeGreaterThan($originalVersion);

    return [$page->refresh(), $originalVersion];
}

/**
 * A page on the given site, loaded again as the editor loads it: a page's first save records
 * no version until it has translations.
 */
function pageRollbackPage(int $siteId): Page
{
    $site = Site::query()->find($siteId) ?? Site::factory()->withTranslations()->create(['id' => $siteId]);
    $created = Page::factory()->create(['site_id' => $site->getKey(), 'name' => 'Original title']);

    return Page::query()->whereKey($created instanceof Page ? $created->getKey() : null)->sole();
}

function pageRollbackAdmin(string $email = 'rollback-admin@example.test'): SiteAssignedUser
{
    return SiteAssignedUser::query()->create(['name' => 'Rollback Admin', 'email' => $email, 'password' => 'secret']);
}

/** @return array<string, mixed> */
function previewPageRollback(Page $page, int $version, SiteAssignedUser $user): array
{
    test()->actingAs($user);

    return PreviewAgentBridgeAdminCapabilityAction::run(
        capabilityKey: 'capell.pages.rollback',
        payload: ['page_id' => $page->getKey(), 'version' => $version],
        user: $user,
    );
}

/** @param array<string, mixed> $preview */
function pageRollbackToken(array $preview): string
{
    $token = $preview['confirmationToken'] ?? null;

    expect($token)->toBeString();

    return is_string($token) ? $token : '';
}

it('restores the chosen version once an admin previews and confirms it, and records it for undo', function (): void {
    [$page, $originalVersion] = pageRollbackFixture();
    $admin = pageRollbackAdmin();
    $versionBefore = AgentBridgePageRevertPoints::currentVersion($page);

    $preview = previewPageRollback($page, $originalVersion, $admin);

    // The preview changes nothing.
    expect($preview['mode'])->toBe('preview')
        ->and(data_get($preview, 'preview.data.current_version'))->toBe($versionBefore)
        ->and(data_get($preview, 'preview.data.version'))->toBe($originalVersion)
        ->and(data_get($preview, 'preview.data.changes'))->not->toBe([])
        ->and($page->refresh()->name)->toBe('Later title')
        ->and(AgentBridgePageRevertPoints::currentVersion($page))->toBe($versionBefore);

    $touched = [];
    DB::listen(static function (QueryExecuted $query) use (&$touched): void {
        if (preg_match('/site_domain_claim_locks|(?:update|delete from) ["`]pages["`]/', $query->sql, $found) === 1) {
            $touched[] = $found[0];
        }
    });

    $confirmed = ConfirmAgentBridgeAdminCapabilityAction::run(pageRollbackToken($preview), $admin);

    // The turn in the page tree comes before the page is held, or the two could wait for each other.
    expect($touched[0] ?? null)->toBe('site_domain_claim_locks');
    expect($confirmed['mode'])->toBe('confirmed')
        ->and($page->refresh()->name)->toBe('Original title')
        ->and(AgentBridgePageRevertPoints::currentVersion($page))->toBe($versionBefore + 1);

    $entry = CapellAgentBridgeAuditEntry::query()->where('event', 'capell_agent-bridge.pages.rollback')->sole();

    expect($entry->capability_key)->toBe('capell.pages.rollback')
        ->and($entry->revert_point)->toMatchArray(['kind' => 'page_rollback', 'page_id' => $page->getKey(), 'version_before' => $versionBefore])
        ->and(json_encode($entry->result, JSON_THROW_ON_ERROR))->not->toContain('version_before');

    // The restore can itself be undone from the audit log.
    RevertAgentBridgeAuditEntryAction::run($entry, $admin);

    expect($page->refresh()->name)->toBe('Later title');
});

it('refuses a person without the rollback permission at preview, and issues no confirmation', function (): void {
    [$page, $originalVersion] = pageRollbackFixture();
    $editor = pageRollbackAdmin('rollback-editor@example.test');
    pageRollbackGate(rollback: false);

    expect(fn (): array => previewPageRollback($page, $originalVersion, $editor))
        ->toThrow(AuthorizationException::class, __('capell-agent-bridge::admin.page_rollback_forbidden'))
        ->and($page->refresh()->name)->toBe('Later title')
        ->and(CapellAgentBridgeAuditEntry::query()->count())->toBe(0);
});

it('refuses at confirm when the rollback permission is withdrawn after the preview', function (): void {
    [$page, $originalVersion] = pageRollbackFixture();
    $admin = pageRollbackAdmin();
    $versionBefore = AgentBridgePageRevertPoints::currentVersion($page);
    $token = pageRollbackToken(previewPageRollback($page, $originalVersion, $admin));

    pageRollbackGate(rollback: false);

    expect(fn (): array => ConfirmAgentBridgeAdminCapabilityAction::run($token, $admin))
        ->toThrow(AuthorizationException::class, __('capell-agent-bridge::admin.page_rollback_forbidden'))
        ->and($page->refresh()->name)->toBe('Later title')
        ->and(AgentBridgePageRevertPoints::currentVersion($page))->toBe($versionBefore);
});

it('refuses a confirmation for someone other than the signed-in person', function (): void {
    [$page, $originalVersion] = pageRollbackFixture();
    $admin = pageRollbackAdmin();
    $preview = previewPageRollback($page, $originalVersion, $admin);
    $other = pageRollbackAdmin('rollback-other@example.test');
    test()->actingAs($other);

    // The token is bound to the person who previewed it.
    expect(fn (): array => ConfirmAgentBridgeAdminCapabilityAction::run(pageRollbackToken($preview), $other))
        ->toThrow(AuthorizationException::class)
        ->and($page->refresh()->name)->toBe('Later title');
});

it('refuses a replayed confirmation and does not restore twice', function (): void {
    [$page, $originalVersion] = pageRollbackFixture();
    $admin = pageRollbackAdmin();
    $token = pageRollbackToken(previewPageRollback($page, $originalVersion, $admin));

    ConfirmAgentBridgeAdminCapabilityAction::run($token, $admin);
    $page->refresh()->forceFill(['name' => 'Edited after restore'])->save();
    $version = AgentBridgePageRevertPoints::currentVersion($page);

    expect(fn (): array => ConfirmAgentBridgeAdminCapabilityAction::run($token, $admin))
        ->toThrow(AuthorizationException::class, __('capell-agent-bridge::admin.command_confirmation_invalid'))
        ->and($page->refresh()->name)->toBe('Edited after restore')
        ->and(AgentBridgePageRevertPoints::currentVersion($page))->toBe($version);
});

it('refuses an expired confirmation', function (): void {
    [$page, $originalVersion] = pageRollbackFixture();
    $admin = pageRollbackAdmin();
    $token = pageRollbackToken(previewPageRollback($page, $originalVersion, $admin));

    $this->travel(11)->minutes();

    expect(fn (): array => ConfirmAgentBridgeAdminCapabilityAction::run($token, $admin))
        ->toThrow(AuthorizationException::class)
        ->and($page->refresh()->name)->toBe('Later title');
});

it('refuses a stale confirmation once the page has been saved since the preview', function (): void {
    [$page, $originalVersion] = pageRollbackFixture();
    $admin = pageRollbackAdmin();
    $token = pageRollbackToken(previewPageRollback($page, $originalVersion, $admin));

    $page->refresh()->forceFill(['name' => 'Saved by a colleague'])->save();
    $version = AgentBridgePageRevertPoints::currentVersion($page);

    expect(fn (): array => ConfirmAgentBridgeAdminCapabilityAction::run($token, $admin))
        ->toThrow(ValidationException::class, __('capell-agent-bridge::admin.page_rollback_changed_since_preview'))
        ->and($page->refresh()->name)->toBe('Saved by a colleague')
        ->and(AgentBridgePageRevertPoints::currentVersion($page))->toBe($version);
});

it('does nothing when run without a confirmed preview', function (): void {
    [$page, $originalVersion] = pageRollbackFixture();
    $admin = pageRollbackAdmin();
    $this->actingAs($admin);
    $capability = resolve(CapellAgentBridgeCapabilityRegistry::class)->get('capell.pages.rollback');

    expect(fn (): mixed => (new ApplyPageRollbackCapabilityAction)->execute(new CapabilityInvocationData(
        $capability,
        ['page_id' => $page->getKey(), 'version' => $originalVersion],
        user: $admin,
    )))->toThrow(ValidationException::class, __('capell-agent-bridge::admin.page_rollback_changed_since_preview'))
        ->and($page->refresh()->name)->toBe('Later title');
});

it('refuses while another editor has the page open', function (): void {
    [$page, $originalVersion] = pageRollbackFixture();
    $admin = pageRollbackAdmin();
    $token = pageRollbackToken(previewPageRollback($page, $originalVersion, $admin));
    AcquireContentLockAction::run($page, pageRollbackAdmin('rollback-colleague@example.test'));

    expect(fn (): array => ConfirmAgentBridgeAdminCapabilityAction::run($token, $admin))
        ->toThrow(AgentBridgeMcpV1ContentLockedException::class)
        ->and($page->refresh()->name)->toBe('Later title')
        // The history says that the approved change did not happen.
        ->and(CapellAgentBridgeAuditEntry::query()->where('event', 'capell_agent-bridge.admin.failed')->sole()->getAttribute('user_id'))->toEqual($admin->getKey());
});

it('refuses a version that is not earlier than the current one', function (): void {
    [$page] = pageRollbackFixture();
    $admin = pageRollbackAdmin();

    expect(fn (): array => previewPageRollback($page, AgentBridgePageRevertPoints::currentVersion($page), $admin))
        ->toThrow(ValidationException::class);
});

it('is a confirmed high-risk Pro write that no connected assistant key can call', function (): void {
    $capability = resolve(CapellAgentBridgeCapabilityRegistry::class)->get('capell.pages.rollback');

    expect($capability->needsConfirmation())->toBeTrue()
        ->and($capability->risk->value)->toBe('high')
        ->and($capability->category)->toBe('publishing')
        ->and(resolve(AgentBridgeMcpV1Policy::class)->allows('capell.pages.rollback'))->toBeFalse();
});

it('refuses to restore a version that puts the page on a site the person cannot reach', function (): void {
    // The page was saved on site 3, then moved to site 1, which the person can reach.
    $page = pageRollbackPage(3);
    $page->forceFill(['name' => 'Site three title'])->save();
    $siteThreeVersion = AgentBridgePageRevertPoints::currentVersion($page);
    Site::factory()->withTranslations()->create(['id' => 1]);
    $page->forceFill(['site_id' => 1, 'name' => 'Site one title'])->save();
    $version = AgentBridgePageRevertPoints::currentVersion($page);
    $admin = pageRollbackAdmin();

    expect($siteThreeVersion)->toBeGreaterThan(0)
        ->and(fn (): array => previewPageRollback($page, $siteThreeVersion, $admin))
        ->toThrow(AuthorizationException::class, __('capell-agent-bridge::admin.page_rollback_forbidden'))
        ->and($page->refresh()->site_id)->toBe(1)
        ->and($page->name)->toBe('Site one title')
        ->and(AgentBridgePageRevertPoints::currentVersion($page))->toBe($version)
        ->and(CapellAgentBridgeAuditEntry::query()->count())->toBe(0);
});

it('refuses at preview a page on a site the person cannot reach', function (): void {
    [$page, $originalVersion] = pageRollbackFixture(siteId: 3);
    $admin = pageRollbackAdmin();

    expect(fn (): array => previewPageRollback($page, $originalVersion, $admin))
        ->toThrow(ValidationException::class)
        ->and($page->refresh()->name)->toBe('Later title')
        ->and(CapellAgentBridgeAuditEntry::query()->count())->toBe(0);
});

it('restores only the previewed page when a rename points its reference at another page', function (): void {
    [$previewed, $previewedOriginal] = pageRollbackFixture(later: 'Pricing');
    // One save fewer than the previewed page, so the rename below brings it level.
    $other = pageRollbackPage(1);
    $other->forceFill(['name' => 'Other page'])->save();
    $admin = pageRollbackAdmin();

    test()->actingAs($admin);
    $preview = PreviewAgentBridgeAdminCapabilityAction::run(
        capabilityKey: 'capell.pages.rollback',
        payload: ['page' => 'Pricing', 'site_id' => 1, 'version' => $previewedOriginal],
        user: $admin,
    );

    // Within the confirmation window the name moves to the other page, which then has the
    // same version the preview showed, so only the page check tells the two apart.
    $previewed->refresh()->forceFill(['name' => 'Old pricing'])->save();
    $other->refresh()->forceFill(['name' => 'Pricing'])->save();
    $otherVersion = AgentBridgePageRevertPoints::currentVersion($other);

    expect(data_get($preview, 'preview.data.page_id'))->toBe($previewed->getKey())
        ->and($otherVersion)->toBe(data_get($preview, 'preview.data.current_version'))
        ->and(fn (): array => ConfirmAgentBridgeAdminCapabilityAction::run(pageRollbackToken($preview), $admin))
        ->toThrow(ValidationException::class, __('capell-agent-bridge::admin.page_rollback_changed_since_preview'))
        ->and($other->refresh()->name)->toBe('Pricing')
        ->and(AgentBridgePageRevertPoints::currentVersion($other))->toBe($otherVersion);
});

it('refuses to restore the page to a version of its copy in a workspace', function (): void {
    [$page] = pageRollbackFixture();
    PageCopyInWorkspace::save($page, 'Copy in a workspace');
    $copyVersion = resolve(RollbackService::class)->currentVersion($page->aggregateUuid());
    $page->forceFill(['name' => 'Latest title'])->save();

    expect(fn (): array => previewPageRollback($page, $copyVersion, pageRollbackAdmin()))
        ->toThrow(ValidationException::class, sprintf('Version %d of this page is not available', $copyVersion))
        ->and($page->refresh()->name)->toBe('Latest title');
});

it('compares a version that does not say whose it is for the person signed in, when they may restore it', function (): void {
    [$page, $originalVersion] = pageRollbackFixture();
    PageCopyInWorkspace::becomesPossible();
    PageCopyInWorkspace::forgetWhoseVersionsAre($page, $originalVersion);
    $admin = pageRollbackAdmin();
    $compare = static fn (SiteAssignedUser $user): array => PreviewAgentBridgeAdminCapabilityAction::run(
        capabilityKey: 'capell.pages.compare_versions',
        payload: ['page_id' => $page->getKey(), 'from' => $originalVersion],
        user: $user,
    );
    $refusal = sprintf('Version %d of this page is not available', $originalVersion);
    test()->actingAs($admin);

    expect(data_get($compare($admin), 'result.data.changes.0'))->toMatchArray(['path' => 'name', 'before' => 'Original title', 'after' => 'Later title'])
        // Core reads the rights of whoever is signed in, and those are not this person's.
        ->and(fn (): array => $compare(pageRollbackAdmin('somebody-else@example.test')))->toThrow(ValidationException::class, $refusal);

    pageRollbackGate(rollback: false);

    expect(fn (): array => $compare($admin))->toThrow(ValidationException::class, $refusal);
});

it('undoes a restore although a copy of the page was saved before it and after it', function (bool $recordedEarlier): void {
    // Bug caught: the undo went back to the version of the copy, or was refused because the copy had been saved since.
    [$page, $originalVersion] = pageRollbackFixture();
    $admin = pageRollbackAdmin();
    $own = AgentBridgePageRevertPoints::currentVersion($page);
    PageCopyInWorkspace::save($page, 'Copy in a workspace');
    $copyVersion = resolve(RollbackService::class)->currentVersion($page->aggregateUuid());

    ConfirmAgentBridgeAdminCapabilityAction::run(pageRollbackToken(previewPageRollback($page, $originalVersion, $admin)), $admin);
    $entry = CapellAgentBridgeAuditEntry::query()->where('event', 'capell_agent-bridge.pages.rollback')->sole();
    expect($page->refresh()->name)->toBe('Original title')
        ->and($entry->revert_point)->toMatchArray(['version_before' => $own, 'version_after' => $copyVersion + 1]);

    if ($recordedEarlier) {
        $entry->forceFill(['revert_point' => array_replace((array) $entry->revert_point, ['version_before' => $copyVersion])])->save();
    }

    PageCopyInWorkspace::save($page, 'Copy saved again');
    RevertAgentBridgeAuditEntryAction::run($entry->refresh(), $admin);

    expect($page->refresh()->name)->toBe('Later title');
})->with(['recorded now' => false, 'recorded by an earlier release' => true]);

it('restores a version without words once the person has seen that the words stay', function (): void {
    [$page] = pageRollbackFixture();
    $state = resolve(RollbackService::class)->targetStateAt($page->aggregateUuid(), AgentBridgePageRevertPoints::currentVersion($page));
    $translation = Translation::factory()->translatable($page)->language(Language::query()->firstOrFail())->createOne(['title' => 'Words that stay']);
    PageAggregate::retrieve($page->aggregateUuid())->recordRevision(array_replace_recursive($state, ['attributes' => ['name' => 'Without words']]))->persist();
    $version = AgentBridgePageRevertPoints::currentVersion($page);
    $page->refresh()->forceFill(['name' => 'Latest title'])->save();
    $admin = pageRollbackAdmin();

    $preview = previewPageRollback($page, $version, $admin);
    ConfirmAgentBridgeAdminCapabilityAction::run(pageRollbackToken($preview), $admin);

    expect(data_get($preview, 'preview.warnings'))->toBe([__('capell::message.version_without_words')])
        ->and($page->refresh()->name)->toBe('Without words')
        ->and($page->translations()->sole()->is($translation))->toBeTrue()
        ->and($translation->refresh()->title)->toBe('Words that stay')
        // Its words are not those of the version it went back to, so what it shows now is the restore itself.
        ->and(resolve(AgentBridgePageHistory::class)->liveVersion($page))->toBe(AgentBridgePageRevertPoints::currentVersion($page));
});
