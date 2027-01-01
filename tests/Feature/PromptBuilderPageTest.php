<?php

declare(strict_types=1);

use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Livewire\Header\AdminTools;
use Capell\AgentBridge\Actions\BuildAgentBridgePromptAction;
use Capell\AgentBridge\Actions\Fixtures\PrepareAgentBridgeScreenshotAction;
use Capell\AgentBridge\Actions\InterpretAgentBridgeCommandAction;
use Capell\AgentBridge\Actions\SaveAgentBridgePromptAction;
use Capell\AgentBridge\Data\AgentBridgePromptData;
use Capell\AgentBridge\Data\CapabilityAccessData;
use Capell\AgentBridge\Data\CapabilityCommandPatternData;
use Capell\AgentBridge\Data\CapabilityData;
use Capell\AgentBridge\Enums\CapabilityRiskEnum;
use Capell\AgentBridge\Enums\CapabilityServerEnum;
use Capell\AgentBridge\Enums\CommandInterpretationOutcomeEnum;
use Capell\AgentBridge\Filament\Pages\CapellAgentBridgePromptBuilderPage;
use Capell\AgentBridge\Filament\Resources\Users\RelationManagers\AgentBridgeAuditEntriesRelationManager;
use Capell\AgentBridge\Filament\Resources\Users\RelationManagers\AgentBridgeConfirmationsRelationManager;
use Capell\AgentBridge\Filament\Resources\Users\RelationManagers\AgentBridgeTokensRelationManager;
use Capell\AgentBridge\Livewire\PromptBuilderToolbarAction;
use Capell\AgentBridge\Models\CapellAgentBridgeAuditEntry;
use Capell\AgentBridge\Models\CapellAgentBridgeConfirmation;
use Capell\AgentBridge\Models\CapellAgentBridgeSavedPrompt;
use Capell\AgentBridge\Models\CapellAgentBridgeToken;
use Capell\AgentBridge\Support\AdminTools\PromptBuilderAdminTool;
use Capell\AgentBridge\Support\CapellAgentBridgeCapabilityRegistry;
use Capell\AgentBridge\Tests\Fixtures\FakeCapabilityAction;
use Capell\AgentBridge\Tests\Fixtures\User;
use Capell\Core\Models\Page;
use Capell\Tests\Support\ScreenshotManifest;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Sinnbeck\DomAssertions\Support\DomParser;
use Workbench\App\Actions\AssertScreenshotFixtureEnvironmentAction;

beforeEach(function (): void {
    // The people in these tests may work with every kind of record; which roles may open the page is tested with the real ones.
    Gate::before(static fn (User $user, string $ability): ?bool => in_array($ability, ['viewAny', 'create'], true) ? $user->name !== 'No rights' : null);

    $panel = Panel::make()
        ->id('admin')
        ->path('admin')
        ->default();
    Filament::registerPanel($panel);
    Filament::setCurrentPanel($panel);
    Filament::bootCurrentPanel();
    Filament::setServingStatus();
});

/** This package's test application registers no admin panel, so stand in a panel that carries the Capell admin plugin. */
function capellAdminPanelFixture(): Panel
{
    $panel = Mockery::mock(Panel::class)->makePartial();
    $panel->id('capell-admin-fixture');
    $panel->shouldReceive('hasPlugin')->with(CapellAdminPlugin::ID)->andReturnTrue();
    $panel->shouldReceive('getAuthGuard')->andReturn('web');

    return $panel;
}

it('renders distinct seeded token confirmation and audit relation tables', function (): void {
    $user = User::query()->create(['name' => 'Screenshot operator', 'email' => 'screenshot@example.test', 'password' => 'password']);
    $this->actingAs($user);
    $previousEmail = getenv('CAPELL_SCREENSHOT_ADMIN_EMAIL');
    putenv('CAPELL_SCREENSHOT_ADMIN_EMAIL=screenshot@example.test');
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());

    try {
        (new PrepareAgentBridgeScreenshotAction)->handle($user);
        $parameters = ['ownerRecord' => $user, 'pageClass' => EditUser::class];
        Livewire::test(AgentBridgeTokensRelationManager::class, $parameters)
            ->assertSee('Screenshot review token')->assertDontSee('screenshot.previewed');
        Livewire::test(AgentBridgeConfirmationsRelationManager::class, $parameters)
            ->assertSee('capell.pages.inspect')->assertSee(__('capell-agent-bridge::admin.expires_at'))->assertDontSee('screenshot.previewed');
        Livewire::test(AgentBridgeAuditEntriesRelationManager::class, $parameters)
            ->assertSee('screenshot.previewed')->assertDontSee('Screenshot review token');
        expect(CapellAgentBridgeToken::query()->where('user_id', $user->getKey())->count())->toBe(4)
            ->and(CapellAgentBridgeToken::query()->where('user_id', $user->getKey())->where('is_enabled', true)->whereNull('revoked_at')->count())->toBe(3)
            ->and(CapellAgentBridgeToken::query()->where('user_id', $user->getKey())->whereNotNull('revoked_at')->count())->toBe(1)
            ->and(CapellAgentBridgeToken::query()->where('user_id', $user->getKey())->whereNull('expires_at')->count())->toBe(0);
        $entry = ScreenshotManifest::entry(__DIR__ . '/../../docs/screenshots.json', 'token-management-or-setup-surface');
        expect($entry['beforeWait'] ?? [])->toContain(
            ['type' => 'click', 'selector' => '.fi-tabs-item:has-text("Tokens")'],
            ['type' => 'scrollIntoView', 'selector' => '.fi-ta:has-text("Tokens") tbody tr:has-text("Screenshot review token")', 'block' => 'start'],
        )->and($entry['fullPage'] ?? null)->toBeFalse();
    } finally {
        putenv('CAPELL_SCREENSHOT_FIXTURE');
        putenv('CAPELL_SCREENSHOT_APP_PATH');
        putenv($previousEmail === false ? 'CAPELL_SCREENSHOT_ADMIN_EMAIL' : 'CAPELL_SCREENSHOT_ADMIN_EMAIL=' . $previousEmail);
    }
});

it('rejects direct Agent Bridge fixture writes outside the selected checkout', function (): void {
    $user = User::query()->create(['name' => 'Fixture operator', 'email' => 'fixture@example.test', 'password' => 'password']);
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . __DIR__);
    try {
        expect(fn () => (new PrepareAgentBridgeScreenshotAction)->handle($user))
            ->toThrow(RuntimeException::class, 'explicit disposable screenshot environment');
        expect(CapellAgentBridgeToken::query()->where('user_id', $user->getKey())->count())->toBe(0);
    } finally {
        putenv('CAPELL_SCREENSHOT_FIXTURE');
        putenv('CAPELL_SCREENSHOT_APP_PATH');
    }
});

it('builds an agent bridge prompt from the submitted intent', function (): void {
    $prompt = BuildAgentBridgePromptAction::run(AgentBridgePromptData::fromArray([
        'goal' => 'create a draft landing page',
        'area' => 'pages',
        'operation' => 'create',
        'safety' => 'preview_first',
        'target' => 'Spring campaign page',
        'constraints' => 'Use the default campaign layout',
        'success_criteria' => 'A draft exists but is not published',
    ]));

    expect($prompt)
        ->toContain('create a draft landing page')
        ->toContain('Area: pages')
        ->toContain('Operation: create')
        ->toContain('Safety mode: preview_first')
        ->toContain('Spring campaign page')
        ->toContain('Use the default campaign layout')
        ->toContain('A draft exists but is not published');
});

it('uses safe defaults when optional prompt context is omitted', function (): void {
    $prompt = BuildAgentBridgePromptAction::run(AgentBridgePromptData::fromArray([
        'goal' => 'inspect stale cache state',
        'area' => 'cache',
        'operation' => 'inspect',
        'safety' => 'read_only',
        'target' => '',
        'constraints' => '',
        'success_criteria' => '',
    ]));

    expect($prompt)
        ->toContain('Target/context:')
        ->toContain('Not provided.')
        ->toContain('Use Capell package boundaries, policies, and preview-first workflow.')
        ->toContain('Explain what changed or why no change is needed.');
});

it('limits prompt builder options to backed Agent Bridge operations', function (): void {
    expect(CapellAgentBridgePromptBuilderPage::areaOptions())->toHaveKeys([
        'pages',
        'cache',
        'packages',
    ])
        ->not->toHaveKeys([
            'seo',
            'redirects',
            'navigation',
            'other',
        ])
        ->and(CapellAgentBridgePromptBuilderPage::operationOptions())->toHaveKeys([
            'inspect',
            'create',
            'update',
            'clear',
            'recommend',
        ])
        ->not->toHaveKey('regenerate');
});

it('renders the AI command centre while retaining the reusable prompt builder', function (): void {
    $user = User::query()->create([
        'name' => 'Command Centre Admin',
        'email' => 'command-centre-admin@example.com',
        'password' => 'password',
    ]);

    $this->actingAs($user);

    Livewire::test(CapellAgentBridgePromptBuilderPage::class)
        ->assertSee(__('capell-agent-bridge::admin.command_heading'))
        ->assertSee(__('capell-agent-bridge::admin.command_suggestions_heading'))
        ->assertSee(__('capell-agent-bridge::admin.prompt_builder_title'))
        // Without a column of its own on a phone, the form grows to its longest sentence, past the edge of the screen.
        ->assertSeeHtml('class="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1.4fr)')
        ->assertSeeHtml('id="capell-ai-command"')
        ->assertSeeHtml('window.SpeechRecognition');
});

it('keeps voice runtime translations outside the Alpine component expression', function (): void {
    $user = User::query()->create([
        'name' => 'Voice Runtime Admin',
        'email' => 'voice-runtime-admin@example.com',
        'password' => 'password',
    ]);

    $this->actingAs($user);

    Livewire::test(CapellAgentBridgePromptBuilderPage::class)
        ->assertSeeHtml('data-voice-unavailable="' . __('capell-agent-bridge::admin.command_voice_unavailable') . '"')
        ->assertSeeHtml('data-voice-error="' . __('capell-agent-bridge::admin.command_voice_error') . '"')
        ->assertSeeHtml('this.$root.dataset.voiceUnavailable')
        ->assertSeeHtml('this.$root.dataset.voiceError');
});

it('plans commands and executes read and confirmed write capabilities from the admin page', function (): void {
    $registry = new CapellAgentBridgeCapabilityRegistry;
    $registry->register(new CapabilityData(
        key: 'capell.fake.read',
        name: 'Read fake state',
        description: 'Read a fake record.',
        scope: 'capell.fake.read',
        server: CapabilityServerEnum::Site,
        risk: CapabilityRiskEnum::Read,
        actionClass: FakeCapabilityAction::class,
        requiresConfirmation: false,
        category: 'general',
        intents: ['read fake state'],
        access: CapabilityAccessData::eachRecord(Page::class, 'view'),
    ));
    $registry->register(new CapabilityData(
        key: 'capell.fake.write',
        name: 'Write fake state',
        description: 'Change a fake record.',
        scope: 'capell.fake.write',
        server: CapabilityServerEnum::Site,
        risk: CapabilityRiskEnum::High,
        actionClass: FakeCapabilityAction::class,
        category: 'general',
        intents: ['write fake state'],
        access: CapabilityAccessData::eachRecord(Page::class, 'view'),
    ));
    $registry->register(new CapabilityData(
        key: 'capell.fake.open_page',
        name: 'Open fake page',
        description: 'Open a fake page record.',
        scope: 'capell.fake.read',
        server: CapabilityServerEnum::Site,
        risk: CapabilityRiskEnum::Read,
        actionClass: FakeCapabilityAction::class,
        inputSchema: [
            'type' => 'object',
            'required' => ['page'],
            'properties' => ['page' => ['type' => 'string']],
            'additionalProperties' => false,
        ],
        requiresConfirmation: false,
        category: 'general',
        intents: ['open fake page'],
        commandPatterns: [
            new CapabilityCommandPatternData(
                expression: '/^(?:open|edit)\s+(?:the\s+)?(?<page>.+?)\s+page$/i',
                phrase: 'Open the {page} page',
                fields: ['page' => ['page']],
                required: ['page'],
            ),
        ],
        access: CapabilityAccessData::eachRecord(Page::class, 'view'),
    ));
    app()->instance(CapellAgentBridgeCapabilityRegistry::class, $registry);

    $user = User::query()->create([
        'name' => 'Command Runner',
        'email' => 'command-runner@example.com',
        'password' => 'password',
    ]);
    $this->actingAs($user);

    Livewire::test(CapellAgentBridgePromptBuilderPage::class)
        ->set('command', 'Open the About page')
        ->call('planCommand')
        ->assertSet('commandPlan.outcome', 'exact')
        ->assertSet('commandPlan.capabilityKey', 'capell.fake.open_page')
        ->assertSet('commandPlan.payload.page', 'About')
        ->call('chooseCapability', 'capell.fake.read')
        ->set('payloadJson', '{"query":"About"}')
        ->call('previewSelectedCapability')
        ->assertSet('commandResponse.mode', 'executed')
        ->assertSet('pendingConfirmationToken', null)
        ->call('chooseCapability', 'capell.fake.write')
        ->set('payloadJson', '{"name":"Example"}')
        ->call('previewSelectedCapability')
        ->assertSet('commandResponse.mode', 'preview')
        ->assertSet('pendingConfirmationToken', fn (?string $token): bool => is_string($token) && strlen($token) === 64)
        ->call('confirmPendingCapability')
        ->assertSet('commandResponse.mode', 'confirmed')
        ->assertSet('pendingConfirmationToken', null);

    expect(CapellAgentBridgeAuditEntry::query()->count())->toBe(3);
});

it('communicates each interpretation outcome in translated copy without preselecting anything', function (
    string $command,
    string $outcome,
    string $translationKey,
): void {
    $registry = new CapellAgentBridgeCapabilityRegistry;
    $registry->register(new CapabilityData(
        key: 'capell.fake.clone_page',
        name: 'Clone page',
        description: 'Create a disabled copy of an existing page.',
        scope: 'capell.fake.write',
        server: CapabilityServerEnum::Site,
        risk: CapabilityRiskEnum::High,
        actionClass: FakeCapabilityAction::class,
        category: 'general',
        intents: ['duplicate an existing page'],
        access: CapabilityAccessData::eachRecord(Page::class, 'view'),
    ));
    $registry->register(new CapabilityData(
        key: 'capell.fake.alpha',
        name: 'Alpha',
        description: 'Alpha.',
        scope: 'capell.fake.write',
        server: CapabilityServerEnum::Site,
        risk: CapabilityRiskEnum::High,
        actionClass: FakeCapabilityAction::class,
        category: 'general',
        intents: ['archive stale media'],
        access: CapabilityAccessData::eachRecord(Page::class, 'view'),
    ));
    $registry->register(new CapabilityData(
        key: 'capell.fake.beta',
        name: 'Beta',
        description: 'Beta.',
        scope: 'capell.fake.write',
        server: CapabilityServerEnum::Site,
        risk: CapabilityRiskEnum::High,
        actionClass: FakeCapabilityAction::class,
        category: 'general',
        intents: ['archive stale media'],
        access: CapabilityAccessData::eachRecord(Page::class, 'view'),
    ));
    app()->instance(CapellAgentBridgeCapabilityRegistry::class, $registry);

    $user = User::query()->create([
        'name' => 'Outcome Reader',
        'email' => 'outcome-reader@example.com',
        'password' => 'password',
    ]);
    $this->actingAs($user);

    Livewire::test(CapellAgentBridgePromptBuilderPage::class)
        ->set('command', $command)
        ->call('planCommand')
        ->assertSet('commandOutcome', $outcome)
        ->assertSet('selectedCapabilityKey', '')
        ->assertSet('commandPlan.capabilityKey', null)
        ->assertSet('commandError', fn (string $error): bool => $error !== '')
        ->assertSee(__($translationKey));
})->with([
    'suggested' => [
        'duplicate an existing page',
        'suggested',
        'capell-agent-bridge::admin.command_plan_suggested_heading',
    ],
    'ambiguous' => [
        'archive stale media',
        'ambiguous',
        'capell-agent-bridge::admin.command_plan_ambiguous_heading',
    ],
    'unmatched' => [
        'reconcile quarterly invoices',
        'unmatched',
        'capell-agent-bridge::admin.command_suggestions_heading',
    ],
]);

it('keeps invalid advanced payloads client safe and makes no change', function (): void {
    $registry = new CapellAgentBridgeCapabilityRegistry;
    $registry->register(new CapabilityData(
        key: 'capell.fake.write',
        name: 'Write fake state',
        description: 'Change a fake record.',
        scope: 'capell.fake.write',
        server: CapabilityServerEnum::Site,
        risk: CapabilityRiskEnum::High,
        actionClass: FakeCapabilityAction::class,
        access: CapabilityAccessData::eachRecord(Page::class, 'view'),
    ));
    app()->instance(CapellAgentBridgeCapabilityRegistry::class, $registry);

    $user = User::query()->create([
        'name' => 'Payload Reviewer',
        'email' => 'payload-reviewer@example.com',
        'password' => 'password',
    ]);
    $this->actingAs($user);

    Livewire::test(CapellAgentBridgePromptBuilderPage::class)
        ->call('chooseCapability', 'capell.fake.write')
        ->set('payloadJson', '{not valid json}')
        ->call('previewSelectedCapability')
        ->assertSet('commandError', __('capell-agent-bridge::admin.command_payload_invalid_json'))
        ->assertSet('commandResponse', [])
        ->assertSet('pendingConfirmationToken', null);

    expect(CapellAgentBridgeAuditEntry::query()->count())->toBe(0);
});

it('saves loads lists and deletes prompts scoped to the authenticated admin user', function (): void {
    $user = User::query()->create([
        'name' => 'Admin One',
        'email' => 'admin-one@example.com',
        'password' => 'password',
    ]);
    $otherUser = User::query()->create([
        'name' => 'Admin Two',
        'email' => 'admin-two@example.com',
        'password' => 'password',
    ]);

    $data = AgentBridgePromptData::fromArray([
        'goal' => 'inspect page readiness',
        'area' => 'pages',
        'operation' => 'inspect',
        'safety' => 'read_only',
        'target' => 'Homepage',
    ]);

    $savedPrompt = SaveAgentBridgePromptAction::run($user, 'Readiness check', 'Homepage review', $data);
    SaveAgentBridgePromptAction::run($otherUser, 'Other admin prompt', null, $data);

    expect(CapellAgentBridgeSavedPrompt::query()->forUser($user)->pluck('name')->all())
        ->toBe(['Readiness check'])
        ->and($savedPrompt->prompt)
        ->toContain('inspect page readiness')
        ->and($savedPrompt->form_state)
        ->toMatchArray(['target' => 'Homepage']);

    $this->actingAs($user);

    Livewire::test(PromptBuilderToolbarAction::class)
        ->set('selectedSavedPromptId', $savedPrompt->id)
        ->call('loadSavedPrompt')
        ->assertSet('templateName', 'Readiness check')
        ->assertSet('data.target', 'Homepage')
        ->call('deleteSavedPrompt');

    expect(CapellAgentBridgeSavedPrompt::query()->whereKey($savedPrompt->id)->exists())->toBeFalse()
        ->and(CapellAgentBridgeSavedPrompt::query()->forUser($otherUser)->count())->toBe(1);
});

it('rejects direct saved prompt updates for another admin user', function (): void {
    $user = User::query()->create([
        'name' => 'Admin One',
        'email' => 'direct-admin-one@example.com',
        'password' => 'password',
    ]);
    $otherUser = User::query()->create([
        'name' => 'Admin Two',
        'email' => 'direct-admin-two@example.com',
        'password' => 'password',
    ]);

    $data = AgentBridgePromptData::fromArray([
        'goal' => 'inspect page readiness',
        'area' => 'pages',
        'operation' => 'inspect',
        'safety' => 'read_only',
    ]);
    $otherPrompt = SaveAgentBridgePromptAction::run($otherUser, 'Other admin prompt', null, $data);

    expect(fn (): CapellAgentBridgeSavedPrompt => SaveAgentBridgePromptAction::run(
        user: $user,
        name: 'Hijacked prompt',
        description: null,
        data: $data,
        savedPrompt: $otherPrompt,
    ))->toThrow(AuthorizationException::class);

    expect($otherPrompt->refresh()->name)->toBe('Other admin prompt');
});

it('puts Ask Capell AI in the admin header Tools menu and mounts the prompt builder once at the end of the page', function (): void {
    $user = User::query()->create([
        'name' => 'Tools Admin',
        'email' => 'tools-admin@example.com',
        'password' => 'password',
    ]);

    $this->actingAs($user);

    // The Tools menu as the admin header renders it.
    $tools = Livewire::test(AdminTools::class)->assertSuccessful()->html();
    $xpath = new DOMXPath(DomParser::new($tools)->getDocument());
    $rows = $xpath->query('//*[@data-capell-header-menu]//button[@data-capell-agent-bridge-ask-ai]');
    assert($rows instanceof DOMNodeList);
    $row = $rows->item(0);
    assert($row instanceof DOMElement);

    expect($rows->length)->toBe(1)
        ->and($row->textContent)->toContain(__('capell-agent-bridge::admin.prompt_builder_tool'))
        ->and($row->getAttribute('x-on:click'))->toContain("\$dispatch('capell-agent-bridge-open-prompt-builder')");

    // No header button of its own any more, and the dialog sits at the end of the page, outside the menu panel.
    Filament::setCurrentPanel(capellAdminPanelFixture());
    $searchBefore = FilamentView::renderHook(PanelsRenderHook::GLOBAL_SEARCH_BEFORE)->toHtml();
    $bodyEnd = FilamentView::renderHook(PanelsRenderHook::BODY_END)->toHtml();

    expect($searchBefore)->not->toContain(__('capell-agent-bridge::admin.prompt_builder_tool'))
        ->and($bodyEnd)->toContain('wire:name="capell-agent-bridge.prompt-builder-toolbar-action"')
        ->and($bodyEnd)->not->toContain('agent-bridge-prompt-builder-title');
});

it('mounts the prompt builder only for a signed-in user on a Capell admin panel', function (): void {
    $bodyEnd = static fn (): string => FilamentView::renderHook(PanelsRenderHook::BODY_END)->toHtml();
    Filament::setCurrentPanel(capellAdminPanelFixture());

    // Signed out: nothing to mount.
    expect($bodyEnd())->not->toContain('capell-agent-bridge.prompt-builder-toolbar-action');

    $this->actingAs(User::query()->create([
        'name' => 'Header Admin',
        'email' => 'header-admin@example.com',
        'password' => 'password',
    ]));
    Filament::setCurrentPanel(Panel::make()->id('other-panel'));

    // A panel without the Capell admin plugin.
    expect($bodyEnd())->not->toContain('capell-agent-bridge.prompt-builder-toolbar-action');

    Filament::setCurrentPanel(capellAdminPanelFixture());

    expect($bodyEnd())->toContain('capell-agent-bridge.prompt-builder-toolbar-action');
});

it('opens the prompt builder when the Tools row dispatches its event', function (): void {
    Livewire::test(PromptBuilderToolbarAction::class)
        ->assertSet('isOpen', false)
        ->dispatch('capell-agent-bridge-open-prompt-builder')
        ->assertSet('isOpen', true)
        ->assertSeeHtml('id="agent-bridge-prompt-builder-title"');
});

it('renders the toolbar slide-over only after click and refreshes prompt text on edits', function (): void {
    Livewire::test(PromptBuilderToolbarAction::class)
        ->assertSet('isOpen', false)
        ->assertDontSeeHtml('id="agent-bridge-prompt-builder-title"')
        ->call('openBuilder')
        ->assertSet('isOpen', true)
        ->assertSeeHtml('id="agent-bridge-prompt-builder-title"')
        ->set('data.goal', 'inspect updated draft state')
        ->assertSet('preparedPrompt', fn (string $prompt): bool => str_contains($prompt, 'inspect updated draft state'));
});

it('applies prompt starters through the toolbar component and rebuilds the prepared prompt', function (string $starter, string $area, string $operation, string $safety): void {
    Livewire::test(PromptBuilderToolbarAction::class)
        ->call('applyStarter', $starter)
        ->assertSet('data.area', $area)
        ->assertSet('data.operation', $operation)
        ->assertSet('data.safety', $safety)
        ->assertSet('preparedPrompt', fn (string $prompt): bool => str_contains($prompt, 'Area: ' . $area)
            && str_contains($prompt, 'Operation: ' . $operation)
            && str_contains($prompt, 'Safety mode: ' . $safety));
})->with([
    'disabled draft page' => ['create_disabled_draft_page', 'pages', 'create', 'preview_first'],
    'update draft content' => ['update_draft_content', 'pages', 'update', 'preview_first'],
    'clear cache' => ['clear_cache', 'cache', 'clear', 'prepare_confirmation'],
    'recommend packages' => ['recommend_packages', 'packages', 'recommend', 'read_only'],
    'fallback readiness' => ['unknown_starter', 'pages', 'inspect', 'read_only'],
]);

it('saves a prompt from the toolbar component for the authenticated admin', function (): void {
    $user = User::query()->create([
        'name' => 'Prompt Admin',
        'email' => 'prompt-admin@example.com',
        'password' => 'password',
    ]);

    $this->actingAs($user);

    Livewire::test(PromptBuilderToolbarAction::class)
        ->set('templateName', 'Launch checklist')
        ->set('templateDescription', 'Reusable launch review')
        ->set('data.goal', 'inspect launch readiness')
        ->set('data.area', 'pages')
        ->set('data.operation', 'inspect')
        ->set('data.safety', 'read_only')
        ->set('data.target', 'Homepage')
        ->call('savePrompt')
        ->assertSet('selectedSavedPromptId', fn (?int $id): bool => $id !== null)
        ->assertSet('preparedPrompt', fn (string $prompt): bool => str_contains($prompt, 'inspect launch readiness'));

    $savedPrompt = CapellAgentBridgeSavedPrompt::query()->where('name', 'Launch checklist')->firstOrFail();

    expect($savedPrompt->user_id)->toBe($user->getKey())
        ->and($savedPrompt->description)->toBe('Reusable launch review')
        ->and($savedPrompt->form_state)->toMatchArray([
            'goal' => 'inspect launch readiness',
            'target' => 'Homepage',
        ]);
});

it('refuses an authenticated actor other than the selected capture identity before writes', function (): void {
    $previous = [];
    foreach (['CAPELL_SCREENSHOT_FIXTURE', 'CAPELL_SCREENSHOT_APP_PATH', 'CAPELL_SCREENSHOT_ADMIN_EMAIL'] as $key) {
        $previous[$key] = getenv($key);
    }

    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());
    putenv('CAPELL_SCREENSHOT_ADMIN_EMAIL=selected-capture@example.test');
    $actor = new Illuminate\Foundation\Auth\User;
    $actor->forceFill(['id' => 987654, 'email' => 'another-actor@example.test']);
    $this->actingAs($actor);
    $before = CapellAgentBridgeToken::query()->count();

    try {
        expect(fn () => (new PrepareAgentBridgeScreenshotAction)->handle($actor))->toThrow(RuntimeException::class, 'selected capture actor');
        expect(CapellAgentBridgeToken::query()->count())->toBe($before);
    } finally {
        foreach ($previous as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }
});

it('rejects a different physical checkout and production even when fixture mode is selected', function (): void {
    $previous = [getenv('CAPELL_SCREENSHOT_FIXTURE'), getenv('CAPELL_SCREENSHOT_APP_PATH')];
    $environment = config('app.env');
    $runtimeEnvironment = app()->environment();
    $actor = new Illuminate\Foundation\Auth\User;
    $before = CapellAgentBridgeToken::query()->count();
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    try {
        foreach (['foreign-checkout', 'production'] as $state) {
            putenv('CAPELL_SCREENSHOT_APP_PATH=' . ($state === 'foreign-checkout' ? __DIR__ : base_path()));
            config()->set('app.env', $state === 'production' ? 'production' : 'testing');
            app()->instance('env', $state === 'production' ? 'production' : 'testing');
            expect(fn () => (new PrepareAgentBridgeScreenshotAction)->handle($actor))->toThrow(RuntimeException::class, 'explicit disposable screenshot environment');
            expect(CapellAgentBridgeToken::query()->count())->toBe($before);
        }
    } finally {
        config()->set('app.env', $environment);
        app()->instance('env', $runtimeEnvironment);
        foreach (['CAPELL_SCREENSHOT_FIXTURE', 'CAPELL_SCREENSHOT_APP_PATH'] as $index => $key) {
            putenv($previous[$index] === false ? $key : $key . '=' . $previous[$index]);
        }
    }
});

it('refuses to rotate a foreign same-name token belonging to the selected actor', function (): void {
    $actor = User::query()->create(['name' => 'Capture operator', 'email' => 'admin@example.com', 'password' => 'password']);
    $token = CapellAgentBridgeToken::query()->forceCreate([
        'name' => 'Screenshot API token', 'user_type' => $actor->getMorphClass(), 'user_id' => $actor->getKey(),
        'token_hash' => CapellAgentBridgeToken::hashPlainTextToken('customer-owned-secret'), 'scopes' => ['capell.pages.read'],
    ]);
    $before = $token->fresh()?->getRawOriginal();
    $previous = [getenv('CAPELL_SCREENSHOT_FIXTURE'), getenv('CAPELL_SCREENSHOT_APP_PATH'), getenv('CAPELL_SCREENSHOT_ADMIN_EMAIL')];
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());
    putenv('CAPELL_SCREENSHOT_ADMIN_EMAIL=admin@example.com');
    config()->set('auth.providers.users.model', User::class);
    try {
        expect(fn () => (new PrepareAgentBridgeScreenshotAction)->handle($actor))->toThrow(RuntimeException::class, 'token name is already in use');
        expect($token->fresh()?->getRawOriginal())->toBe($before)
            ->and(CapellAgentBridgeToken::query()->count())->toBe(1)
            ->and(CapellAgentBridgeConfirmation::query()->count())->toBe(0)
            ->and(CapellAgentBridgeAuditEntry::query()->count())->toBe(0);
    } finally {
        foreach (['CAPELL_SCREENSHOT_FIXTURE', 'CAPELL_SCREENSHOT_APP_PATH', 'CAPELL_SCREENSHOT_ADMIN_EMAIL'] as $index => $key) {
            putenv($previous[$index] === false ? $key : $key . '=' . $previous[$index]);
        }
    }
});

it('preserves a foreign child on an owned screenshot token and rolls back token rotations', function (string $child): void {
    $actor = User::query()->create(['name' => 'Capture operator', 'email' => 'admin@example.com', 'password' => 'password']);
    $foreignActor = User::query()->create(['name' => 'Other operator', 'email' => 'foreign@example.test', 'password' => 'password']);
    $previous = [getenv('CAPELL_SCREENSHOT_FIXTURE'), getenv('CAPELL_SCREENSHOT_APP_PATH'), getenv('CAPELL_SCREENSHOT_ADMIN_EMAIL')];
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());
    putenv('CAPELL_SCREENSHOT_ADMIN_EMAIL=admin@example.com');
    try {
        $action = new PrepareAgentBridgeScreenshotAction;
        $action->handle($actor);
        $token = CapellAgentBridgeToken::query()->where('name', 'Screenshot review token')->sole();
        $record = $child === 'confirmation'
            ? CapellAgentBridgeConfirmation::query()->sole()
            : CapellAgentBridgeAuditEntry::query()->where('event', 'screenshot.previewed')->sole();
        $record->forceFill(['user_type' => $foreignActor->getMorphClass(), 'user_id' => $foreignActor->getKey()])->save();
        $before = $record->fresh()?->getRawOriginal();
        $tokenBefore = $token->fresh()?->getRawOriginal();
        expect(fn () => $action->handle($actor))->toThrow(RuntimeException::class, 'belongs to another record');
        expect($record->fresh()?->getRawOriginal())->toBe($before)
            ->and($token->fresh()?->getRawOriginal())->toBe($tokenBefore);
    } finally {
        foreach (['CAPELL_SCREENSHOT_FIXTURE', 'CAPELL_SCREENSHOT_APP_PATH', 'CAPELL_SCREENSHOT_ADMIN_EMAIL'] as $index => $key) {
            putenv($previous[$index] === false ? $key : $key . '=' . $previous[$index]);
        }
    }
})->with(['confirmation', 'audit']);

it('refuses unresolved physical paths before any fixture work', function (): void {
    $base = base_path();
    $path = getenv('CAPELL_SCREENSHOT_APP_PATH');
    $fixture = getenv('CAPELL_SCREENSHOT_FIXTURE');
    $missing = $base . '/missing-screenshot-checkout';
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . $missing);
    app()->setBasePath($missing);
    try {
        expect(fn () => (new PrepareAgentBridgeScreenshotAction)->handle(new Illuminate\Foundation\Auth\User))->toThrow(RuntimeException::class, 'explicit disposable screenshot environment');
    } finally {
        app()->setBasePath($base);
        putenv($path === false ? 'CAPELL_SCREENSHOT_APP_PATH' : 'CAPELL_SCREENSHOT_APP_PATH=' . $path);
        putenv($fixture === false ? 'CAPELL_SCREENSHOT_FIXTURE' : 'CAPELL_SCREENSHOT_FIXTURE=' . $fixture);
    }
});

it('refuses unresolved physical paths in the shared workbench assertion', function (): void {
    require_once dirname(__DIR__, 4) . '/workbench/app/Actions/AssertScreenshotFixtureEnvironmentAction.php';
    $base = base_path();
    $path = getenv('CAPELL_SCREENSHOT_APP_PATH');
    $fixture = getenv('CAPELL_SCREENSHOT_FIXTURE');
    $missing = $base . '/missing-screenshot-checkout';
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . $missing);
    app()->setBasePath($missing);
    try {
        expect(fn () => (new AssertScreenshotFixtureEnvironmentAction)->handle())
            ->toThrow(RuntimeException::class, 'explicitly selected disposable application');
    } finally {
        app()->setBasePath($base);
        putenv($path === false ? 'CAPELL_SCREENSHOT_APP_PATH' : 'CAPELL_SCREENSHOT_APP_PATH=' . $path);
        putenv($fixture === false ? 'CAPELL_SCREENSHOT_FIXTURE' : 'CAPELL_SCREENSHOT_FIXTURE=' . $fixture);
    }
});

it('offers the page only to people who may use a command, and hides the links to it from everybody else', function (): void {
    $permitted = User::query()->create(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'password']);
    $noRights = User::query()->create(['name' => 'No rights', 'email' => 'no-rights@example.test', 'password' => 'password']);

    // The stand-in panel has no page routes, so give the link somewhere to point.
    Route::get('/prompt-builder', static fn (): string => '')->name('filament.admin.pages.agent-bridge.capell-agent-bridge.prompt-builder');
    Route::getRoutes()->refreshNameLookups();

    $this->actingAs($permitted);
    expect(CapellAgentBridgePromptBuilderPage::canAccess())->toBeTrue()
        ->and(Livewire::test(PromptBuilderToolbarAction::class)->call('openBuilder')->html())->toContain(__('capell-agent-bridge::admin.open_full_page'))
        ->and((new PromptBuilderAdminTool)->render())->not->toBe('');

    $this->actingAs($noRights);
    expect(CapellAgentBridgePromptBuilderPage::canAccess())->toBeFalse()
        ->and(Livewire::test(PromptBuilderToolbarAction::class)->call('openBuilder')->html())->not->toContain(__('capell-agent-bridge::admin.open_full_page'))
        ->and((new PromptBuilderAdminTool)->render())->toBe('');
    Livewire::test(CapellAgentBridgePromptBuilderPage::class)->assertForbidden();
});

it('offers example commands that are understood in every language', function (string $locale, bool $explained): void {
    app()->setLocale($locale);
    $user = User::query()->create(['name' => 'Example Reader', 'email' => 'example-reader@example.com', 'password' => 'password']);
    $this->actingAs($user);

    foreach (['open', 'create', 'clone', 'publish', 'package'] as $example) {
        $command = (string) __('capell-agent-bridge::admin.command_example_' . $example);

        expect(InterpretAgentBridgeCommandAction::run($command)->outcome)->toBe(CommandInterpretationOutcomeEnum::Exact, $command);
    }

    $page = Livewire::test(CapellAgentBridgePromptBuilderPage::class);
    $explained
        ? $page->assertSee(__('capell-agent-bridge::admin.command_language_note'))
        : $page->assertDontSee(__('capell-agent-bridge::admin.command_language_note'));
})->with(['English' => ['en', false], 'German' => ['de', true]]);
