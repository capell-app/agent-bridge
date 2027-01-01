<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\AgentBridge\Actions\CreateAgentBridgeTokenAction;
use Capell\AgentBridge\Actions\Pages\PreviewPageRollbackCapabilityAction;
use Capell\AgentBridge\Support\AgentBridgePageRevertPoints;
use Capell\AgentBridge\Tests\Fixtures\SiteAssignedUser;
use Capell\AgentBridge\Tests\Support\PageCopyInWorkspace;
use Capell\AgentBridge\Tests\TestCase;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\EventSourcing\Aggregates\PageAggregate;
use Capell\Core\EventSourcing\Rollback\RollbackPreviewData;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\EventSourcing\Serializers\PageStateSerializer;
use Capell\Core\EventSourcing\Support\EventSourcedRegistry;
use Capell\Core\Models\BlueprintPropertySet;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\PropertyDefinition;
use Capell\Core\Models\PropertySet;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Illuminate\Auth\Access\Gate as AccessGate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

beforeEach(function (): void {
    config()->set('activitylog', require dirname(__DIR__, 4) . '/vendor/spatie/laravel-activitylog/config/activitylog.php');
    // Who saved a version is read through the host's user model.
    config()->set('auth.providers.users.model', SiteAssignedUser::class);

    resolve(EventSourcedRegistry::class)->register(Page::class, PageAggregate::class, PageStateSerializer::class);
    Gate::before(static fn (): bool => true);
});

/** Whether this Core keeps the address of now on a restore. An older one brings the old address back. */
function pageHistoryKeepsAddress(): bool
{
    return property_exists(RollbackPreviewData::class, 'oldAddresses');
}

/**
 * A page on the given site saved three times by an editor: its title goes from First to
 * Second to Third, between the first and second save its URL moves from history-one to
 * history-moved, and the third save also changes an editor setting.
 *
 * @return array{0: Page, 1: Translation}
 */
function pageHistoryPage(int $siteId = 1, string $content = 'Opening copy'): array
{
    $site = Site::query()->find($siteId) ?? Site::factory()->withTranslations()->create(['id' => $siteId]);
    $language = Language::query()->first() ?? Language::factory()->create();
    $editor = SiteAssignedUser::query()->firstOrCreate(['email' => 'history-editor@example.test'], ['name' => 'Rosa Editor', 'password' => 'secret']);
    $created = Page::factory()->create(['site_id' => $site->getKey(), 'name' => 'History page']);
    $page = Page::query()->whereKey($created instanceof Page ? $created->getKey() : null)->sole();

    $translation = Model::withoutEvents(static fn (): Translation => Translation::factory()
        ->translatable($page)
        ->language($language)
        ->slug('history-one')
        ->createOne(['title' => 'First title', 'content' => $content]));
    $pageUrl = Model::withoutEvents(static fn (): PageUrl => PageUrl::factory()->createOne([
        'pageable_type' => $page->getMorphClass(),
        'pageable_id' => $page->getKey(),
        'site_id' => $site->getKey(),
        'language_id' => $language->getKey(),
        'url' => 'history-one',
    ]));

    test()->actingAs($editor);
    pageHistorySave($page);

    Model::withoutEvents(static function () use ($translation, $pageUrl): void {
        $translation->forceFill(['title' => 'Second title'])->save();
        $pageUrl->forceFill(['url' => 'history-moved'])->save();
    });
    pageHistorySave($page);

    Model::withoutEvents(static fn (): bool => $translation->forceFill(['title' => 'Third title'])->save());
    // An editor setting, which describes how the page is edited rather than what it says.
    $page->forceFill(['admin' => ['editor_note' => 'Internal editor note']]);
    pageHistorySave($page);
    Auth::forgetGuards();

    expect(AgentBridgePageRevertPoints::currentVersion($page))->toBe(3);

    return [$page->refresh(), $translation];
}

/** Saves the page as the editor does, so Core records a version of its whole state. */
function pageHistorySave(Page $page): void
{
    $page->load(['translations', 'pageUrls']);
    $page->save();
}

/**
 * @param  list<string>  $scopes
 * @param  list<int>|null  $siteIds
 */
function pageHistoryToken(array $scopes = ['capell.pages.read'], ?array $siteIds = null): string
{
    $owner = SiteAssignedUser::query()->create([
        'name' => 'History client',
        'email' => 'history-client-' . SiteAssignedUser::query()->count() . '@example.test',
        'password' => 'secret',
    ]);

    return CreateAgentBridgeTokenAction::run($owner, 'History client', $scopes, null, null, $siteIds)['plainTextToken'];
}

/**
 * Runs a capability through the real authenticated MCP v1 HTTP route.
 *
 * @param  array<string, mixed>  $payload
 * @return array<string, mixed>
 */
function pageHistoryRun(TestCase $test, string $token, string $capability, array $payload): array
{
    $content = $test->withHeaders([
        'Authorization' => 'Bearer ' . $token,
        'Accept' => 'application/json, text/event-stream',
    ])->postJson('/agent-bridge/capell', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'capell-site-run-capability', 'arguments' => ['capability' => $capability, 'payload' => (object) $payload]],
    ])->assertOk()->json('result.structuredContent');

    throw_unless(is_array($content), RuntimeException::class, 'Expected structured MCP tool content.');

    /** @var array<string, mixed> $content */
    return $content;
}

/**
 * The list of records at a path of a structured MCP result.
 *
 * @param  array<string, mixed>  $run
 * @return list<array<string, mixed>>
 */
function pageHistoryItems(array $run, string $path): array
{
    $items = data_get($run, $path);

    throw_unless(is_array($items) && array_is_list($items), RuntimeException::class, sprintf('Expected a list at %s.', $path));

    $records = [];

    foreach ($items as $item) {
        throw_unless(is_array($item), RuntimeException::class, sprintf('Expected records at %s.', $path));

        /** @var array<string, mixed> $item */
        $records[] = $item;
    }

    return $records;
}

/** The code of the language the history pages are written in, as paths name it. */
function pageHistoryLanguage(): string
{
    $code = Language::query()->value('code');

    return is_string($code) ? $code : '';
}

/** The title of the page's one translation, as stored now. */
function pageHistoryTitle(Page $page): string
{
    $translation = $page->translations()->sole();

    return $translation instanceof Translation && is_string($translation->title) ? $translation->title : '';
}

it('lists a page with three saves as three versions, newest first, with who saved each and which is current', function (): void {
    [$page] = pageHistoryPage();

    $run = pageHistoryRun($this, pageHistoryToken(), 'capell.pages.versions', ['page_id' => $page->getKey()]);

    expect($run['mode'] ?? null)->toBe('executed')
        ->and(data_get($run, 'result.data.page'))->toBe(['id' => $page->getKey(), 'name' => 'History page'])
        ->and(data_get($run, 'result.data.current_version'))->toBe(3)
        ->and(data_get($run, 'result.data.live_version'))->toBe(3)
        ->and(data_get($run, 'result.data.count'))->toBe(3)
        ->and(data_get($run, 'result.data.has_more'))->toBeFalse()
        ->and(array_column(pageHistoryItems($run, 'result.data.versions'), 'version'))->toBe([3, 2, 1])
        ->and(data_get($run, 'result.data.versions.0'))->toMatchArray([
            'source' => 'edit',
            'editor' => 'Rosa Editor',
            'is_current' => true,
            'is_live' => true,
        ])
        ->and(data_get($run, 'result.data.versions.2.is_current'))->toBeFalse()
        ->and(data_get($run, 'result.data.versions.0.recorded_at'))->toBeString()->not->toBe('')
        // The page name and the editor's name are written by people, so the client is told to treat them as data.
        ->and(data_get($run, 'contentTrust.untrustedFields'))->toContain('result.data');
});

it('lists only as many versions as asked for, and refuses a limit above 100', function (): void {
    [$page] = pageHistoryPage();
    $token = pageHistoryToken();

    $limited = pageHistoryRun($this, $token, 'capell.pages.versions', ['page_id' => $page->getKey(), 'limit' => 2]);
    $tooMany = pageHistoryRun($this, $token, 'capell.pages.versions', ['page_id' => $page->getKey(), 'limit' => 101]);

    expect(array_column(pageHistoryItems($limited, 'result.data.versions'), 'version'))->toBe([3, 2])
        ->and(data_get($limited, 'result.data.has_more'))->toBeTrue()
        ->and(data_get($tooMany, 'error.code'))->toBe('invalid_request')
        ->and(data_get($tooMany, 'result'))->toBeNull();
});

it('compares the first and third versions field by field and shows the changed title and URL', function (): void {
    [$page] = pageHistoryPage();

    $run = pageHistoryRun($this, pageHistoryToken(), 'capell.pages.compare_versions', ['page_id' => $page->getKey(), 'from' => 1, 'to' => 3]);
    $changes = collect(pageHistoryItems($run, 'result.data.changes'))->keyBy('path');
    $language = pageHistoryLanguage();

    expect(data_get($run, 'result.data.from'))->toBe(1)
        ->and(data_get($run, 'result.data.to'))->toBe(3)
        ->and($changes->get('translations.' . $language . '.title'))->toBe([
            'path' => 'translations.' . $language . '.title',
            'change' => 'modified',
            'before' => 'First title',
            'after' => 'Third title',
            'truncated' => false,
        ])
        ->and($changes->get('urls.' . $language))->toMatchArray(['before' => 'history-one', 'after' => 'history-moved'])
        // Fields that did not change, and the page's admin settings, are left out.
        ->and($changes->keys()->all())->toBe(['translations.' . $language . '.title', 'urls.' . $language])
        ->and($changes->keys()->filter(static fn (string $path): bool => str_contains($path, 'admin'))->all())->toBe([])
        ->and(json_encode($run, JSON_THROW_ON_ERROR))->not->toContain('Internal editor note')
        ->and(data_get($run, 'contentTrust.untrustedFields'))->toContain('result.data');
});

it('compares with the current version when no later version is named', function (): void {
    [$page] = pageHistoryPage();

    $run = pageHistoryRun($this, pageHistoryToken(), 'capell.pages.compare_versions', ['page_id' => $page->getKey(), 'from' => 2]);

    expect(data_get($run, 'result.data.to'))->toBe(3)
        ->and(collect(pageHistoryItems($run, 'result.data.changes'))->pluck('path')->all())->toBe(['translations.' . pageHistoryLanguage() . '.title']);
});

it('refuses a comparison whose from version is not earlier than its to version', function (array $versions): void {
    [$page] = pageHistoryPage();

    $run = pageHistoryRun($this, pageHistoryToken(), 'capell.pages.compare_versions', ['page_id' => $page->getKey(), ...$versions]);

    expect(data_get($run, 'error.code'))->toBe('invalid_request')
        ->and(data_get($run, 'result'))->toBeNull();
})->with([
    'later from' => [['from' => 3, 'to' => 2]],
    'same version' => [['from' => 2, 'to' => 2]],
    'from the current version' => [['from' => 3]],
]);

it('cuts a compared value over 2 KB to its first 2 KB and says so', function (): void {
    [$page, $translation] = pageHistoryPage();
    Model::withoutEvents(static fn (): bool => $translation->forceFill(['content' => str_repeat('Long copy. ', 400)])->save());
    pageHistorySave($page);

    $run = pageHistoryRun($this, pageHistoryToken(), 'capell.pages.compare_versions', ['page_id' => $page->getKey(), 'from' => 3, 'to' => 4]);
    $content = collect(pageHistoryItems($run, 'result.data.changes'))->firstWhere('path', 'translations.' . pageHistoryLanguage() . '.content') ?? [];
    $after = is_string($content['after'] ?? null) ? $content['after'] : '';

    expect($content['truncated'] ?? null)->toBeTrue()
        ->and($content['before'] ?? null)->toBe('Opening copy')
        ->and(strlen($after))->toBe(2_048)
        ->and($after)->toStartWith('Long copy. Long copy.');
});

it('refuses a version the page does not have as a request error, not a server failure', function (): void {
    [$page] = pageHistoryPage();

    $run = pageHistoryRun($this, pageHistoryToken(), 'capell.pages.compare_versions', ['page_id' => $page->getKey(), 'from' => 9]);

    expect(data_get($run, 'error.code'))->toBe('invalid_request');
});

it('reports a restore blocked by a URL another page now uses, and changes nothing', function (): void {
    [$page] = pageHistoryPage();
    $other = Page::factory()->site(1)->create(['name' => 'Newer page']);
    PageUrl::factory()->create([
        'pageable_type' => $other->getMorphClass(),
        'pageable_id' => $other->getKey(),
        'site_id' => 1,
        'language_id' => Language::query()->value('id'),
        'url' => 'history-one',
    ]);
    $updatedAt = $page->refresh()->updated_at?->toIso8601String();
    $revisions = PageRevision::query()->where('page_uuid', $page->uuid)->count();

    $run = pageHistoryRun($this, pageHistoryToken(), 'capell.pages.preview_rollback', ['page_id' => $page->getKey(), 'to_version' => 1]);

    expect(data_get($run, 'result.ok'))->toBeTrue()
        ->and(data_get($run, 'result.data.blocked'))->toBe(! pageHistoryKeepsAddress())
        ->and(data_get($run, 'result.data.current_version'))->toBe(3)
        ->and(data_get($run, 'result.data.to_version'))->toBe(1)
        ->and(array_column(pageHistoryItems($run, 'result.data.blocking_issues'), 'code'))->toBe(pageHistoryKeepsAddress() ? [] : ['page_url_conflict'])
        ->and(collect(pageHistoryItems($run, 'result.data.changes'))->pluck('path')->all())->toContain('translations.' . pageHistoryLanguage() . '.title')
        ->and(in_array('urls.' . pageHistoryLanguage(), array_column(pageHistoryItems($run, 'result.data.changes'), 'path'), true))->toBe(! pageHistoryKeepsAddress())
        ->and(data_get($run, 'result.data.blocking_issues.0.path'))->toBe(pageHistoryKeepsAddress() ? null : 'pageUrls.history-one')
        // The check names what would change but carries no field values.
        ->and(json_encode(data_get($run, 'result.data.changes'), JSON_THROW_ON_ERROR))->not->toContain('First title')
        ->and(data_get($run, 'contentTrust.untrustedFields'))->toContain('result.data')
        ->and($page->refresh()->updated_at?->toIso8601String())->toBe($updatedAt)
        ->and(PageRevision::query()->where('page_uuid', $page->uuid)->count())->toBe($revisions)
        ->and(AgentBridgePageRevertPoints::currentVersion($page))->toBe(3)
        ->and(pageHistoryTitle($page))->toBe('Third title');
});

it('reports a restore that nothing blocks as ready, and refuses one that is not to an earlier version', function (): void {
    [$page] = pageHistoryPage();
    $token = pageHistoryToken();

    $ready = pageHistoryRun($this, $token, 'capell.pages.preview_rollback', ['page_id' => $page->getKey(), 'to_version' => 2]);
    $current = pageHistoryRun($this, $token, 'capell.pages.preview_rollback', ['page_id' => $page->getKey(), 'to_version' => 3]);

    expect(data_get($ready, 'result.data.blocked'))->toBeFalse()
        ->and(data_get($ready, 'result.data.blocking_issues'))->toBe([])
        // The editor setting changed too, but only fields an assistant may read are listed.
        ->and(data_get($ready, 'result.data.changes'))->toBe([
            ['path' => 'translations.' . pageHistoryLanguage() . '.title', 'label' => 'Title (' . pageHistoryLanguage() . ')', 'change' => 'modified'],
        ])
        ->and(data_get($current, 'error.code'))->toBe('invalid_request')
        ->and(pageHistoryTitle($page))->toBe('Third title');
});

it('refuses all three to a token without page read access', function (string $capability, array $payload): void {
    [$page] = pageHistoryPage();

    $run = pageHistoryRun($this, pageHistoryToken(['capell.sites.read']), $capability, ['page_id' => $page->getKey(), ...$payload]);

    expect(data_get($run, 'error.code'))->toBe('forbidden')
        ->and(json_encode($run, JSON_THROW_ON_ERROR))->not->toContain('History page');
})->with([
    'versions' => ['capell.pages.versions', []],
    'compare' => ['capell.pages.compare_versions', ['from' => 1]],
    'restore check' => ['capell.pages.preview_rollback', ['to_version' => 1]],
]);

it('keeps a token limited to one site from reading the history of a page on another', function (string $capability, array $payload): void {
    [$page] = pageHistoryPage(siteId: 2);
    Site::factory()->withTranslations()->create(['id' => 1]);

    $run = pageHistoryRun($this, pageHistoryToken(siteIds: [1]), $capability, ['page_id' => $page->getKey(), ...$payload]);

    expect(data_get($run, 'error.code'))->toBe('invalid_request')
        ->and(json_encode($run, JSON_THROW_ON_ERROR))->not->toContain('History page')->not->toContain('First title');
})->with([
    'versions' => ['capell.pages.versions', []],
    'compare' => ['capell.pages.compare_versions', ['from' => 1]],
    'restore check' => ['capell.pages.preview_rollback', ['to_version' => 1]],
]);

it('refuses to check a restore that would move the page back onto a site the token cannot reach', function (): void {
    // Saved on site 2, then moved to site 1, the only site the token may use.
    [$page] = pageHistoryPage(siteId: 2);
    Site::factory()->withTranslations()->create(['id' => 1]);
    $page->forceFill(['site_id' => 1])->save();

    $run = pageHistoryRun($this, pageHistoryToken(siteIds: [1]), 'capell.pages.preview_rollback', ['page_id' => $page->getKey(), 'to_version' => 3]);

    expect(data_get($run, 'error.code'))->toBe('forbidden')
        ->and($page->refresh()->site_id)->toBe(1);
});

it('compares and checks a restore without showing hidden property values, URL notes, redirect targets or disabled URLs', function (): void {
    $site = Site::factory()->withTranslations()->create(['id' => 1]);
    $language = Language::query()->first() ?? Language::factory()->create();
    $editor = SiteAssignedUser::query()->create(['email' => 'hidden-editor@example.test', 'name' => 'Rosa Editor', 'password' => 'secret']);
    $page = Page::factory()->create(['site_id' => $site->getKey(), 'name' => 'Product page']);
    $page = Page::query()->whereKey($page instanceof Page ? $page->getKey() : null)->sole();

    $set = PropertySet::factory()->create(['key' => 'product']);
    BlueprintPropertySet::factory()->create(['blueprint_id' => $page->blueprint_id, 'property_set_id' => $set->getKey()]);
    $visible = PropertyDefinition::factory()->create(['property_set_id' => $set->getKey(), 'key' => 'tagline', 'agent_visible' => true]);
    $hidden = PropertyDefinition::factory()->create(['property_set_id' => $set->getKey(), 'key' => 'cost_price', 'agent_visible' => false]);

    $translation = Model::withoutEvents(static fn (): Translation => Translation::factory()
        ->translatable($page)
        ->language($language)
        ->slug('product-one')
        ->createOne(['title' => 'First title', 'content' => 'Product copy']));
    $url = static fn (array $attributes): PageUrl => Model::withoutEvents(static fn (): PageUrl => PageUrl::factory()->createOne([
        'pageable_type' => $page->getMorphClass(),
        'pageable_id' => $page->getKey(),
        'site_id' => $site->getKey(),
        'language_id' => $language->getKey(),
        ...$attributes,
    ]));
    $public = $url(['url' => 'product-one', 'notes' => 'Editor URL note one']);
    $redirect = $url(['url' => 'old-product', 'type' => UrlTypeEnum::Redirect, 'status_code' => 301, 'target_url' => 'https://hidden-target.test/one']);
    $disabled = $url(['url' => 'disabled-product-one', 'status' => false]);
    $value = static fn (PropertyDefinition $definition, string $text): PagePropertyValue => Model::withoutEvents(static fn (): PagePropertyValue => PagePropertyValue::factory()->createOne([
        'site_id' => $site->getKey(),
        'page_id' => $page->getKey(),
        'property_definition_id' => $definition->getKey(),
        'value_text' => $text,
    ]));
    $tagline = $value($visible, 'Old tagline');
    $cost = $value($hidden, 'Secret cost eleven');

    test()->actingAs($editor);
    pageHistorySave($page);

    Model::withoutEvents(static function () use ($translation, $public, $redirect, $disabled, $tagline, $cost): void {
        $translation->forceFill(['title' => 'Second title'])->save();
        $public->forceFill(['notes' => 'Editor URL note two'])->save();
        $redirect->forceFill(['target_url' => 'https://hidden-target.test/two'])->save();
        $disabled->forceFill(['url' => 'disabled-product-two'])->save();
        $tagline->forceFill(['value_text' => 'New tagline'])->save();
        $cost->forceFill(['value_text' => 'Secret cost twelve'])->save();
    });
    pageHistorySave($page);
    Auth::forgetGuards();

    // Another page now uses the URL the first version had disabled, which blocks the restore.
    $other = Page::factory()->site(1)->create(['name' => 'Other page']);
    PageUrl::factory()->create([
        'pageable_type' => $other->getMorphClass(),
        'pageable_id' => $other->getKey(),
        'site_id' => 1,
        'language_id' => $language->getKey(),
        'url' => 'disabled-product-one',
    ]);

    $token = pageHistoryToken();
    $compare = pageHistoryRun($this, $token, 'capell.pages.compare_versions', ['page_id' => $page->getKey(), 'from' => 1, 'to' => 2]);
    $restore = pageHistoryRun($this, $token, 'capell.pages.preview_rollback', ['page_id' => $page->getKey(), 'to_version' => 1]);
    $code = pageHistoryLanguage();
    $hiddenText = ['Secret cost', 'cost_price', 'Editor URL note', 'hidden-target.test', 'disabled-product', 'notes', 'target_url'];

    expect(collect(pageHistoryItems($compare, 'result.data.changes'))->keyBy('path')->map(static fn (array $change): array => [$change['before'] ?? null, $change['after'] ?? null])->all())->toBe([
        'translations.' . $code . '.title' => ['First title', 'Second title'],
        'properties.product.tagline' => ['Old tagline', 'New tagline'],
    ])
        ->and(collect(pageHistoryItems($restore, 'result.data.changes'))->pluck('path')->all())->toBe([
            'translations.' . $code . '.title',
            'properties.product.tagline',
        ])
        // The restore keeps the addresses of now, so the one another page took is not in its way.
        ->and(data_get($restore, 'result.data.blocked'))->toBe(! pageHistoryKeepsAddress())
        ->and(pageHistoryItems($restore, 'result.data.blocking_issues'))->toBe(pageHistoryKeepsAddress() ? [] : [[
            'code' => 'page_url_conflict',
            'message' => 'A URL this version used is now in use by another page. Open the page, then History in the Publish panel to see which.',
            'path' => null,
        ]]);

    foreach ([$compare, $restore] as $run) {
        $result = json_encode(data_get($run, 'result'), JSON_THROW_ON_ERROR);

        foreach ($hiddenText as $text) {
            expect($result)->not->toContain($text);
        }
    }
});

it('counts only the versions of the page itself, not those of its copy in a workspace', function (): void {
    // Bug caught: a save of the copy was listed as the page's current version and could be compared and restored.
    [$page] = pageHistoryPage();
    PageCopyInWorkspace::save($page, 'Copy in a workspace');
    PageCopyInWorkspace::sendToReview($page);
    $token = pageHistoryToken();

    $listed = pageHistoryRun($this, $token, 'capell.pages.versions', ['page_id' => $page->getKey()]);
    $compared = pageHistoryRun($this, $token, 'capell.pages.compare_versions', ['page_id' => $page->getKey(), 'from' => 2]);

    expect(resolve(RollbackService::class)->currentVersion($page->aggregateUuid()))->toBe(5)
        ->and(array_column(pageHistoryItems($listed, 'result.data.versions'), 'version'))->toBe([3, 2, 1])
        ->and(data_get($listed, 'result.data.current_version'))->toBe(3)
        ->and(data_get($listed, 'result.data.live_version'))->toBe(3)
        ->and(data_get($listed, 'result.data.versions.0.is_current'))->toBeTrue()
        ->and(data_get($listed, 'result.data.versions.0.is_live'))->toBeTrue()
        ->and(data_get($compared, 'result.data.to'))->toBe(3)
        ->and(collect(pageHistoryItems($compared, 'result.data.changes'))->pluck('path')->all())->toBe(['translations.' . pageHistoryLanguage() . '.title']);
});

it('refuses a version of a copy like one the page does not have', function (string $capability, array $payload): void {
    [$page] = pageHistoryPage();
    PageCopyInWorkspace::save($page, 'Copy in a workspace');
    PageCopyInWorkspace::sendToReview($page);
    pageHistorySave($page->refresh());

    $run = pageHistoryRun($this, pageHistoryToken(), $capability, ['page_id' => $page->getKey(), ...$payload]);

    expect(data_get($run, 'error.code'))->toBe('invalid_request')
        ->and(json_encode($run, JSON_THROW_ON_ERROR))->not->toContain('Copy in a workspace');
})->with([
    'compared from' => ['capell.pages.compare_versions', ['from' => 4]],
    'compared to' => ['capell.pages.compare_versions', ['from' => 1, 'to' => 4]],
    'a step of its review' => ['capell.pages.compare_versions', ['from' => 5]],
    'restored' => ['capell.pages.preview_rollback', ['to_version' => 4]],
]);

it('compares a version that does not say whose it is only for those who may restore it', function (bool $keyCanEdit, array $lacks, int $version, bool $isCompared): void {
    [$page] = pageHistoryPage();
    PageCopyInWorkspace::becomesPossible();
    PageCopyInWorkspace::forgetWhoseVersionsAre($page, $version);
    $gate = new AccessGate(app(), static fn (): mixed => null);
    $gate->before(static fn (mixed $user, string $ability): bool => ! in_array($ability, $lacks, true));
    Gate::swap($gate);
    $token = pageHistoryToken($keyCanEdit ? ['capell.pages.read', 'capell.pages.write'] : ['capell.pages.read']);

    $run = pageHistoryRun($this, $token, 'capell.pages.compare_versions', ['page_id' => $page->getKey(), 'from' => 1, 'to' => 2]);

    if ($isCompared) {
        expect(data_get($run, 'error'))->toBeNull()
            ->and(collect(pageHistoryItems($run, 'result.data.changes'))->pluck('path')->all())->toContain('translations.' . pageHistoryLanguage() . '.title');

        return;
    }

    // Just what is answered for a number the page does not have.
    expect(data_get($run, 'error.code'))->toBe('invalid_request')
        ->and($run)->toBe(pageHistoryRun($this, $token, 'capell.pages.compare_versions', ['page_id' => $page->getKey(), 'from' => 3, 'to' => 99]));
})->with([
    'a key that can edit, of somebody who can only look at the page' => [true, ['update', CapellPermission::RollbackPage->name()], 1, false],
    'a key that can edit, of somebody who can edit the page but not restore it' => [true, [CapellPermission::RollbackPage->name()], 1, false],
    'a key that can edit, of somebody who can restore other pages only' => [true, ['update'], 1, false],
    'a key that can edit, of somebody who may restore the page' => [true, [], 1, true],
    'a key that can only read, of somebody who may restore the page' => [false, [], 1, false],
    'a key that can only read, when the later version does not say it' => [false, [], 2, false],
    'a key that can only read, when both versions say it' => [false, ['update', CapellPermission::RollbackPage->name()], 3, true],
]);

it('compares every version for a reader where pages have no copies', function (): void {
    [$page] = pageHistoryPage();
    PageCopyInWorkspace::forgetWhoseVersionsAre($page, 1, 2, 3);

    $run = pageHistoryRun($this, pageHistoryToken(), 'capell.pages.compare_versions', ['page_id' => $page->getKey(), 'from' => 1]);

    expect(data_get($run, 'result.data.to'))->toBe(3)
        ->and(pageHistoryItems($run, 'result.data.changes'))->not->toBe([]);
});

it('says what stays when a version holds no words, instead of listing them as removed', function (): void {
    [$page] = pageHistoryPage();
    $state = resolve(RollbackService::class)->targetStateAt($page->aggregateUuid(), 1);
    PageAggregate::retrieve($page->aggregateUuid())
        ->recordRevision([...array_replace_recursive($state, ['attributes' => ['name' => 'Earlier name']]), 'translations' => [], 'pageUrls' => []])
        ->persist();
    pageHistorySave($page->refresh());

    $run = pageHistoryRun($this, pageHistoryToken(), 'capell.pages.preview_rollback', ['page_id' => $page->getKey(), 'to_version' => 4]);

    expect(data_get($run, 'result.data.changes'))->toBe([['path' => 'name', 'label' => 'Page name', 'change' => 'modified']])
        ->and(data_get($run, 'result.data.warnings'))->toBe([
            ['code' => 'version_without_words', 'message' => __('capell::message.version_without_words'), 'path' => 'translations'],
        ]);
});

it('names the way to History as the page editor shows it, in every language', function (string $locale): void {
    app()->setLocale($locale);

    foreach (['page_rollback_issue_other', 'page_rollback_issue_url_conflict'] as $key) {
        expect(PreviewPageRollbackCapabilityAction::historyMessage($key))
            ->toContain((string) __('capell-admin::publish_panel.title'))
            ->toContain((string) __('capell-admin::event-sourcing.version_history'));
    }
})->with(['en', 'de']);
