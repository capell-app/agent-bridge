<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Providers;

use Capell\Admin\Contracts\AdminTools\HeaderMenuItem;
use Capell\Admin\Contracts\Bridges\UserResourceBridge;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Capell\Admin\Support\Bridges\AdminBridgeRegistrar;
use Capell\AgentBridge\Bridges\AgentBridgeAdminBridge;
use Capell\AgentBridge\Capabilities\BuiltInAgentBridgeCapabilityProvider;
use Capell\AgentBridge\Capabilities\PublishingAgentBridgeCapabilityProvider;
use Capell\AgentBridge\Console\Commands\AgentConnectCommand;
use Capell\AgentBridge\Console\Commands\PruneAgentBridgeAuditEntriesCommand;
use Capell\AgentBridge\Contracts\CapellAgentBridgeCapabilityProvider;
use Capell\AgentBridge\Contracts\McpV1ReadCapabilityContributor;
use Capell\AgentBridge\Extenders\AgentBridgeUserSchemaExtender;
use Capell\AgentBridge\Filament\Header\AskCapellAiHeaderMenuItem;
use Capell\AgentBridge\Filament\Pages\CapellAgentBridgePromptBuilderPage;
use Capell\AgentBridge\Health\AgentBridgeConnectivityDoctorCheck;
use Capell\AgentBridge\Livewire\PromptBuilderToolbarAction;
use Capell\AgentBridge\Models\CapellAgentBridgeAuditEntry;
use Capell\AgentBridge\Models\CapellAgentBridgeConfirmation;
use Capell\AgentBridge\Models\CapellAgentBridgeMediaUpload;
use Capell\AgentBridge\Models\CapellAgentBridgeSavedPrompt;
use Capell\AgentBridge\Models\CapellAgentBridgeToken;
use Capell\AgentBridge\Support\AgentBridgeMcpV1ReadCapabilities;
use Capell\AgentBridge\Support\AgentBridgePolicyAuthorizer;
use Capell\AgentBridge\Support\AgentBridgeValue;
use Capell\AgentBridge\Support\CapellAgentBridgeCapabilityRegistry;
use Capell\AgentBridge\Support\Privacy\AgentBridgePrivacyContributor;
use Capell\AgentBridge\Tools\Boost\ListBoostCapabilitiesToolAdapter;
use Capell\AgentBridge\Tools\Boost\PreviewBoostCapabilityToolAdapter;
use Capell\AgentBridge\Upgrade\RetireAgentBridgeProRecordUpgradeTask;
use Capell\Core\Actions\Install\RegisterProviderCommandsInCurrentProcessAction;
use Capell\Core\Contracts\DoctorCheck;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Packages\RegistersInstalledRuntime;
use Capell\Core\Support\Packages\RouteGroupIsolation;
use Capell\Core\Support\Privacy\PrivacySubjectRegistry;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Laravel\Boost\Mcp\Boost;
use Livewire\Livewire;
use Override;
use Throwable;

final class AgentBridgeServiceProvider extends ServiceProvider
{
    use RegistersInstalledRuntime;

    public static string $packageName = 'capell-app/agent-bridge';

    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/capell-agent-bridge.php', 'capell-agent-bridge');
        $this->loadTranslationsFrom(__DIR__ . '/../../resources/lang', 'capell-agent-bridge');

        $this->registerInstalledRuntime(self::$packageName);
        $this->app->tag([RetireAgentBridgeProRecordUpgradeTask::class], RetireAgentBridgeProRecordUpgradeTask::TAG);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__ . '/../../resources/views', 'capell-agent-bridge');
        Livewire::component('capell-agent-bridge.prompt-builder-toolbar-action', PromptBuilderToolbarAction::class);
    }

    protected function bootInstalledRuntime(): void
    {
        $this->app->singleton(CapellAgentBridgeCapabilityRegistry::class, fn (): CapellAgentBridgeCapabilityRegistry => new CapellAgentBridgeCapabilityRegistry);
        $this->app->singleton(AgentBridgeMcpV1ReadCapabilities::class, fn (): AgentBridgeMcpV1ReadCapabilities => new AgentBridgeMcpV1ReadCapabilities);

        $this->publishes([
            __DIR__ . '/../../config/capell-agent-bridge.php' => config_path('capell-agent-bridge.php'),
        ], 'capell-agent-bridge-config');

        RouteGroupIsolation::run($this->app->make(Router::class), function (): void {
            $this->loadRoutesFrom(__DIR__ . '/../../routes/agent-bridge.php');
        });

        $this->registerModels();
        $this->registerAdminIntegration();
        $this->registerPolicyAbilities();
        $this->registerBoostIntegration();
        $this->registerBuiltInCapabilities();
        $this->registerTaggedCapabilityProviders();
        $this->registerCommands();
        $this->registerPruneSchedule();
        $this->registerPrivacyContributors();
        $this->app->tag([AgentBridgeConnectivityDoctorCheck::class], DoctorCheck::TAG);
    }

    /**
     * Staff tokens and their audit trail hold addresses and browser fingerprints, so
     * they join Core's privacy exports and erasures.
     */
    private function registerPrivacyContributors(): void
    {
        $this->app->tag([AgentBridgePrivacyContributor::class], PrivacySubjectRegistry::EXPORTER_TAG);
        $this->app->tag([AgentBridgePrivacyContributor::class], PrivacySubjectRegistry::ERASER_TAG);
    }

    private function registerBoostIntegration(): void
    {
        if (! class_exists(Boost::class)) {
            return;
        }

        $includedTools = AgentBridgeValue::stringList(
            config('boost.mcp.tools.include', []),
            'Boost Agent Bridge tools',
        );

        config([
            'boost.mcp.tools.include' => array_values(array_unique([
                ...$includedTools,
                ListBoostCapabilitiesToolAdapter::class,
                PreviewBoostCapabilityToolAdapter::class,
            ])),
        ]);
    }

    private function registerPolicyAbilities(): void
    {
        foreach ([AgentBridgePolicyAuthorizer::CLEAR_CACHE_ABILITY, AgentBridgePolicyAuthorizer::GLOBAL_ADMIN_ABILITY] as $ability) {
            Gate::define(
                $ability,
                static fn (mixed $user): bool => $user instanceof Authenticatable
                    && resolve(AgentBridgePolicyAuthorizer::class)->isGlobalAdmin($user),
            );
        }
    }

    private function registerModels(): void
    {
        CapellCore::registerModels([
            CapellAgentBridgeToken::class,
            CapellAgentBridgeConfirmation::class,
            CapellAgentBridgeMediaUpload::class,
            CapellAgentBridgeAuditEntry::class,
            CapellAgentBridgeSavedPrompt::class,
        ]);
    }

    private function registerAdminIntegration(): void
    {
        $adminFacade = CapellAdmin::class;
        $filamentPage = Page::class;
        $promptBuilderPage = CapellAgentBridgePromptBuilderPage::class;

        if (! class_exists($adminFacade) || ! class_exists($filamentPage)) {
            return;
        }

        if (! class_exists($promptBuilderPage)) {
            return;
        }

        if ($this->supportsAdminBridges()) {
            CapellAdmin::registerAdminBridge(self::$packageName, AgentBridgeAdminBridge::class);
            CapellAdmin::bootAdminBridges(self::$packageName);
        } else {
            $adminFacade::registerExtensionPage(self::$packageName, $promptBuilderPage);
            $this->registerUserResourceBridgeFallback();
        }

        if (! class_exists(FilamentView::class) || ! class_exists(PanelsRenderHook::class)) {
            return;
        }

        // "Ask Capell AI" is a row in the admin header's Tools menu; the prompt builder it opens is mounted once,
        // at the end of the page, so the dialog is not inside the menu panel.
        $this->app->tag([AskCapellAiHeaderMenuItem::class], HeaderMenuItem::TAG);

        FilamentView::registerRenderHook(
            PanelsRenderHook::BODY_END,
            fn (): string => Filament::auth()->check() && Filament::getCurrentPanel()?->hasPlugin(CapellAdminPlugin::ID) === true
                ? Blade::render('@livewire($component)', ['component' => 'capell-agent-bridge.prompt-builder-toolbar-action'])
                : '',
        );
    }

    private function registerUserResourceBridgeFallback(): void
    {
        if (! interface_exists(UserResourceBridge::class)) {
            return;
        }

        $this->app->scoped(AgentBridgeUserSchemaExtender::class);
        $this->app->tag([AgentBridgeUserSchemaExtender::class], UserResourceBridge::TAG);
    }

    private function supportsAdminBridges(): bool
    {
        try {
            $admin = CapellAdmin::getFacadeRoot();
        } catch (Throwable) {
            return false;
        }

        return is_object($admin)
            && method_exists($admin, 'registerAdminBridge')
            && method_exists($admin, 'bootAdminBridges')
            && class_exists(AgentBridgeAdminBridge::class)
            && class_exists(AdminBridgeRegistrar::class);

    }

    private function registerBuiltInCapabilities(): void
    {
        $registry = $this->app->make(CapellAgentBridgeCapabilityRegistry::class);

        resolve(BuiltInAgentBridgeCapabilityProvider::class)->registerCapabilities($registry);
        resolve(PublishingAgentBridgeCapabilityProvider::class)->registerCapabilities($registry);
    }

    private function registerCommands(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        RegisterProviderCommandsInCurrentProcessAction::run(function (): void {
            $this->commands([PruneAgentBridgeAuditEntriesCommand::class, AgentConnectCommand::class]);
        });
    }

    private function registerPruneSchedule(): void
    {
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('capell:agent-bridge-prune-audit')->daily()->withoutOverlapping()->onOneServer();
        });
    }

    private function registerTaggedCapabilityProviders(): void
    {
        // Tagged providers can translate metadata from packages whose namespaces
        // are not loaded until their own providers boot.
        $this->app->booted(function (): void {
            $registry = $this->app->make(CapellAgentBridgeCapabilityRegistry::class);

            foreach ($this->app->tagged(CapellAgentBridgeCapabilityProvider::class) as $provider) {
                if ($provider instanceof CapellAgentBridgeCapabilityProvider) {
                    $provider->registerCapabilities($registry);
                }
            }

            // Read contributions are checked against the full registry, so they come last.
            $this->app->make(AgentBridgeMcpV1ReadCapabilities::class)->registerContributors(
                $this->app->tagged(McpV1ReadCapabilityContributor::class),
                $registry,
            );
        });
    }
}
