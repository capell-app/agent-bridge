<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Capabilities;

use Capell\AgentBridge\Actions\Media\UploadMediaCapabilityAction;
use Capell\AgentBridge\Actions\Packages\InspectPackageCapabilityAction;
use Capell\AgentBridge\Actions\Packages\SearchPackagesCapabilityAction;
use Capell\AgentBridge\Actions\Pages\ComparePageVersionsCapabilityAction;
use Capell\AgentBridge\Actions\Pages\CreateDraftPageCapabilityAction;
use Capell\AgentBridge\Actions\Pages\InspectPageCapabilityAction;
use Capell\AgentBridge\Actions\Pages\InspectPagePublishingReadinessCapabilityAction;
use Capell\AgentBridge\Actions\Pages\ListPageAuthoringOptionsCapabilityAction;
use Capell\AgentBridge\Actions\Pages\ListPageVersionsCapabilityAction;
use Capell\AgentBridge\Actions\Pages\OpenPageEditorCapabilityAction;
use Capell\AgentBridge\Actions\Pages\PreviewPageRollbackCapabilityAction;
use Capell\AgentBridge\Actions\Pages\SearchPagesCapabilityAction;
use Capell\AgentBridge\Actions\Pages\UpdateDraftPageCapabilityAction;
use Capell\AgentBridge\Actions\Sites\InspectSiteCapabilityAction;
use Capell\AgentBridge\Actions\Sites\InspectSiteStructureCapabilityAction;
use Capell\AgentBridge\Actions\Sites\OpenSiteEditorCapabilityAction;
use Capell\AgentBridge\Actions\Sites\SearchSitesCapabilityAction;
use Capell\AgentBridge\Contracts\CapellAgentBridgeCapabilityProvider;
use Capell\AgentBridge\Data\Capabilities\ComparePageVersionsCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\CreateDraftPageCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\PackageReferenceCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\PageAuthoringOptionsCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\PageReferenceCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\PageVersionsCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\PreviewPageRollbackCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\SearchPackagesCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\SearchPagesCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\SearchSitesCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\SiteReferenceCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\UpdateDraftPageCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\UploadMediaCapabilityInputData;
use Capell\AgentBridge\Data\CapabilityAccessData;
use Capell\AgentBridge\Data\CapabilityCommandPatternData;
use Capell\AgentBridge\Data\CapabilityData;
use Capell\AgentBridge\Data\CapabilityResultData;
use Capell\AgentBridge\Enums\CapabilityRiskEnum;
use Capell\AgentBridge\Enums\CapabilityServerEnum;
use Capell\AgentBridge\Support\AdminTools\AdminAgentToolCapabilities;
use Capell\AgentBridge\Support\CapabilitySchemas;
use Capell\AgentBridge\Support\CapellAgentBridgeCapabilityRegistry;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;

final class BuiltInAgentBridgeCapabilityProvider implements CapellAgentBridgeCapabilityProvider
{
    /** ExtensionsPage::MANAGE_PERMISSION, written out: naming that class here would load the admin's page at every start. */
    public const string EXTENSIONS_PAGE_PERMISSION = 'Manage:ExtensionsPage';

    public function registerCapabilities(CapellAgentBridgeCapabilityRegistry $registry): void
    {
        $this->registerReadPageCapabilities($registry);
        $this->registerPageHistoryCapabilities($registry);
        $this->registerWritePageCapabilities($registry);
        $this->registerPackageCapabilities($registry);
        $this->registerSiteCapabilities($registry);
        $this->registerMediaCapabilities($registry);
        AdminAgentToolCapabilities::registerFree($registry);
    }

    private function registerReadPageCapabilities(CapellAgentBridgeCapabilityRegistry $registry): void
    {
        $registry->register(new CapabilityData(
            key: 'capell.pages.search',
            name: $this->translation('capability_pages_search_name'),
            description: $this->translation('capability_pages_search_description'),
            scope: 'capell.pages.read',
            server: CapabilityServerEnum::Site,
            risk: CapabilityRiskEnum::Read,
            actionClass: SearchPagesCapabilityAction::class,
            requiredPackage: 'capell-app/core',
            inputDataClass: SearchPagesCapabilityInputData::class,
            outputDataClass: CapabilityResultData::class,
            inputSchema: CapabilitySchemas::searchPagesInput(),
            outputSchema: CapabilitySchemas::capabilityResultOutput(),
            requiresConfirmation: false,
            auditEvent: 'capell_agent-bridge.pages.search',
            category: 'pages',
            intents: $this->translationList('capability_intents.pages_search'),
            examples: $this->translationList('capability_examples.pages_search'),
            discoveryPriority: 100,
            commandPatterns: [
                new CapabilityCommandPatternData(
                    expression: '/^(?:find|search|look\s+up)\s+(?:the\s+)?(?<query>.+?)\s+page$/i',
                    phrase: (string) __('capell-agent-bridge::admin.command_pattern_pages_search'),
                    fields: ['query' => ['query']],
                    required: ['query'],
                ),
            ],
            access: CapabilityAccessData::eachRecord(Page::class, 'view'),
        ));

        $registry->register(new CapabilityData(
            key: 'capell.pages.inspect',
            name: $this->translation('capability_pages_inspect_name'),
            description: $this->translation('capability_pages_inspect_description'),
            scope: 'capell.pages.read',
            server: CapabilityServerEnum::Site,
            risk: CapabilityRiskEnum::Read,
            actionClass: InspectPageCapabilityAction::class,
            requiredPackage: 'capell-app/core',
            inputDataClass: PageReferenceCapabilityInputData::class,
            outputDataClass: CapabilityResultData::class,
            inputSchema: CapabilitySchemas::pageReferenceInput(includeContent: true),
            outputSchema: CapabilitySchemas::capabilityResultOutput(),
            requiresConfirmation: false,
            auditEvent: 'capell_agent-bridge.pages.inspect',
            category: 'pages',
            intents: $this->translationList('capability_intents.pages_inspect'),
            examples: $this->translationList('capability_examples.pages_inspect'),
            discoveryPriority: 90,
            commandPatterns: [
                new CapabilityCommandPatternData(
                    expression: '/^(?:inspect|show)\s+(?:the\s+)?(?<page>.+?)\s+page(?:\s+details)?$/i',
                    phrase: (string) __('capell-agent-bridge::admin.command_pattern_pages_inspect'),
                    fields: ['page' => ['page']],
                    required: ['page'],
                ),
            ],
            access: CapabilityAccessData::eachRecord(Page::class, 'view'),
        ));

        $registry->register(new CapabilityData(
            key: 'capell.pages.open_editor',
            name: $this->translation('capability_pages_open_editor_name'),
            description: $this->translation('capability_pages_open_editor_description'),
            scope: 'capell.pages.read',
            server: CapabilityServerEnum::Site,
            risk: CapabilityRiskEnum::Read,
            actionClass: OpenPageEditorCapabilityAction::class,
            requiredPackage: 'capell-app/core',
            inputDataClass: PageReferenceCapabilityInputData::class,
            outputDataClass: CapabilityResultData::class,
            inputSchema: CapabilitySchemas::pageReferenceInput(),
            outputSchema: CapabilitySchemas::capabilityResultOutput(),
            requiresConfirmation: false,
            auditEvent: 'capell_agent-bridge.pages.open_editor',
            category: 'pages',
            intents: $this->translationList('capability_intents.pages_open_editor'),
            examples: $this->translationList('capability_examples.pages_open_editor'),
            discoveryPriority: 95,
            commandPatterns: [
                new CapabilityCommandPatternData(
                    expression: '/^(?:open|edit)\s+(?:the\s+)?(?:page\s+)?(?<page>.+?)\s+page(?:\s+(?:record|editor))?$/i',
                    phrase: (string) __('capell-agent-bridge::admin.command_pattern_pages_open_editor'),
                    fields: ['page' => ['page']],
                    required: ['page'],
                ),
                new CapabilityCommandPatternData(
                    expression: '/^(?:open|edit)\s+(?:the\s+)?page\s+(?<page>.+?)(?:\s+(?:record|editor))?$/i',
                    phrase: (string) __('capell-agent-bridge::admin.command_pattern_pages_open_editor_prefixed'),
                    fields: ['page' => ['page']],
                    required: ['page'],
                ),
            ],
            access: CapabilityAccessData::eachRecord(Page::class, 'view'),
        ));

        $registry->register(new CapabilityData(
            key: 'capell.pages.authoring_options',
            name: $this->translation('capability_pages_authoring_options_name'),
            description: $this->translation('capability_pages_authoring_options_description'),
            scope: 'capell.pages.read',
            server: CapabilityServerEnum::Site,
            risk: CapabilityRiskEnum::Read,
            actionClass: ListPageAuthoringOptionsCapabilityAction::class,
            requiredPackage: 'capell-app/core',
            inputDataClass: PageAuthoringOptionsCapabilityInputData::class,
            outputDataClass: CapabilityResultData::class,
            inputSchema: CapabilitySchemas::pageAuthoringOptionsInput(),
            outputSchema: CapabilitySchemas::capabilityResultOutput(),
            requiresConfirmation: false,
            auditEvent: 'capell_agent-bridge.pages.authoring_options',
            category: 'pages',
            intents: $this->translationList('capability_intents.pages_authoring_options'),
            examples: $this->translationList('capability_examples.pages_authoring_options'),
            discoveryPriority: 75,
            access: CapabilityAccessData::eachRecord(Page::class, 'create'),
        ));

        $registry->register(new CapabilityData(
            key: 'capell.pages.inspect_readiness',
            name: $this->translation('capability_pages_inspect_readiness_name'),
            description: $this->translation('capability_pages_inspect_readiness_description'),
            scope: 'capell.pages.read',
            server: CapabilityServerEnum::Site,
            risk: CapabilityRiskEnum::Read,
            actionClass: InspectPagePublishingReadinessCapabilityAction::class,
            requiredPackage: 'capell-app/core',
            inputDataClass: PageReferenceCapabilityInputData::class,
            outputDataClass: CapabilityResultData::class,
            inputSchema: CapabilitySchemas::pageReferenceInput(),
            outputSchema: CapabilitySchemas::capabilityResultOutput(),
            requiresConfirmation: false,
            auditEvent: 'capell_agent-bridge.pages.inspect_readiness',
            category: 'pages',
            intents: $this->translationList('capability_intents.pages_inspect_readiness'),
            examples: $this->translationList('capability_examples.pages_inspect_readiness'),
            discoveryPriority: 65,
            commandPatterns: [
                new CapabilityCommandPatternData(
                    expression: '/^(?:check|inspect|show)\s+(?:the\s+)?(?<page>.+?)\s+page\s+(?:publishing\s+)?readiness$/i',
                    phrase: (string) __('capell-agent-bridge::admin.command_pattern_pages_inspect_readiness'),
                    fields: ['page' => ['page']],
                    required: ['page'],
                ),
            ],
            access: CapabilityAccessData::eachRecord(Page::class, 'view'),
        ));
    }

    /**
     * Reads of a page's saved versions, so an assistant can propose a restore that a person
     * then runs from Page History. None of them changes the page.
     */
    private function registerPageHistoryCapabilities(CapellAgentBridgeCapabilityRegistry $registry): void
    {
        $registry->register(new CapabilityData(
            key: 'capell.pages.versions',
            name: $this->translation('capability_pages_versions_name'),
            description: $this->translation('capability_pages_versions_description'),
            scope: 'capell.pages.read',
            server: CapabilityServerEnum::Site,
            risk: CapabilityRiskEnum::Read,
            actionClass: ListPageVersionsCapabilityAction::class,
            requiredPackage: 'capell-app/core',
            inputDataClass: PageVersionsCapabilityInputData::class,
            outputDataClass: CapabilityResultData::class,
            inputSchema: CapabilitySchemas::pageVersionsInput(),
            outputSchema: CapabilitySchemas::capabilityResultOutput(),
            requiresConfirmation: false,
            auditEvent: 'capell_agent-bridge.pages.versions',
            category: 'pages',
            intents: $this->translationList('capability_intents.pages_versions'),
            examples: $this->translationList('capability_examples.pages_versions'),
            discoveryPriority: 60,
            access: CapabilityAccessData::eachRecord(Page::class, 'view'),
        ));

        $registry->register(new CapabilityData(
            key: 'capell.pages.compare_versions',
            name: $this->translation('capability_pages_compare_versions_name'),
            description: $this->translation('capability_pages_compare_versions_description'),
            scope: 'capell.pages.read',
            server: CapabilityServerEnum::Site,
            risk: CapabilityRiskEnum::Read,
            actionClass: ComparePageVersionsCapabilityAction::class,
            requiredPackage: 'capell-app/core',
            inputDataClass: ComparePageVersionsCapabilityInputData::class,
            outputDataClass: CapabilityResultData::class,
            inputSchema: CapabilitySchemas::comparePageVersionsInput(),
            outputSchema: CapabilitySchemas::capabilityResultOutput(),
            requiresConfirmation: false,
            auditEvent: 'capell_agent-bridge.pages.compare_versions',
            category: 'pages',
            intents: $this->translationList('capability_intents.pages_compare_versions'),
            examples: $this->translationList('capability_examples.pages_compare_versions'),
            discoveryPriority: 58,
            access: CapabilityAccessData::eachRecord(Page::class, 'view'),
        ));

        $registry->register(new CapabilityData(
            key: 'capell.pages.preview_rollback',
            name: $this->translation('capability_pages_preview_rollback_name'),
            description: $this->translation('capability_pages_preview_rollback_description'),
            scope: 'capell.pages.read',
            server: CapabilityServerEnum::Site,
            risk: CapabilityRiskEnum::Read,
            actionClass: PreviewPageRollbackCapabilityAction::class,
            requiredPackage: 'capell-app/core',
            inputDataClass: PreviewPageRollbackCapabilityInputData::class,
            outputDataClass: CapabilityResultData::class,
            inputSchema: CapabilitySchemas::previewPageRollbackInput(),
            outputSchema: CapabilitySchemas::capabilityResultOutput(),
            requiresConfirmation: false,
            auditEvent: 'capell_agent-bridge.pages.preview_rollback',
            category: 'pages',
            intents: $this->translationList('capability_intents.pages_preview_rollback'),
            examples: $this->translationList('capability_examples.pages_preview_rollback'),
            discoveryPriority: 56,
            access: CapabilityAccessData::eachRecord(Page::class, 'view'),
        ));
    }

    private function registerWritePageCapabilities(CapellAgentBridgeCapabilityRegistry $registry): void
    {
        $registry->register(new CapabilityData(
            key: 'capell.pages.create_draft',
            name: $this->translation('capability_pages_create_draft_name'),
            description: $this->translation('capability_pages_create_draft_description'),
            scope: 'capell.pages.write',
            server: CapabilityServerEnum::Site,
            risk: CapabilityRiskEnum::High,
            actionClass: CreateDraftPageCapabilityAction::class,
            requiredPackage: 'capell-app/core',
            inputDataClass: CreateDraftPageCapabilityInputData::class,
            outputDataClass: CapabilityResultData::class,
            inputSchema: CapabilitySchemas::createDraftPageInput(),
            outputSchema: CapabilitySchemas::capabilityResultOutput(),
            auditEvent: 'capell_agent-bridge.pages.create_draft',
            category: 'pages',
            intents: $this->translationList('capability_intents.pages_create_draft'),
            examples: $this->translationList('capability_examples.pages_create_draft'),
            discoveryPriority: 100,
            commandPatterns: [
                new CapabilityCommandPatternData(
                    expression: '/^create\s+(?:a\s+|the\s+)?(?:new\s+)?(?:disabled\s+|draft\s+)?page(?:\s+(?:called|named))?\s+(?<name>.+)$/i',
                    phrase: (string) __('capell-agent-bridge::admin.command_pattern_pages_create_draft'),
                    fields: ['name' => ['name', 'title']],
                    required: ['name'],
                ),
            ],
            access: CapabilityAccessData::eachRecord(Page::class, 'create'),
        ));

        $registry->register(new CapabilityData(
            key: 'capell.pages.update_draft',
            name: $this->translation('capability_pages_update_draft_name'),
            description: $this->translation('capability_pages_update_draft_description'),
            scope: 'capell.pages.write',
            server: CapabilityServerEnum::Site,
            risk: CapabilityRiskEnum::High,
            actionClass: UpdateDraftPageCapabilityAction::class,
            requiredPackage: 'capell-app/core',
            inputDataClass: UpdateDraftPageCapabilityInputData::class,
            outputDataClass: CapabilityResultData::class,
            inputSchema: CapabilitySchemas::updateDraftPageInput(),
            outputSchema: CapabilitySchemas::capabilityResultOutput(),
            auditEvent: 'capell_agent-bridge.pages.update_draft',
            category: 'pages',
            intents: $this->translationList('capability_intents.pages_update'),
            examples: $this->translationList('capability_examples.pages_update'),
            discoveryPriority: 85,
            commandPatterns: $this->pageFieldUpdatePatterns(),
            access: CapabilityAccessData::eachRecord(Page::class, 'update'),
        ));
    }

    private function registerPackageCapabilities(CapellAgentBridgeCapabilityRegistry $registry): void
    {
        $registry->register(new CapabilityData(
            key: 'capell.packages.search',
            name: $this->translation('capability_packages_search_name'),
            description: $this->translation('capability_packages_search_description'),
            scope: 'capell.packages.read',
            server: CapabilityServerEnum::Site,
            risk: CapabilityRiskEnum::Read,
            actionClass: SearchPackagesCapabilityAction::class,
            requiredPackage: 'capell-app/core',
            policyAbility: self::EXTENSIONS_PAGE_PERMISSION,
            inputDataClass: SearchPackagesCapabilityInputData::class,
            outputDataClass: CapabilityResultData::class,
            inputSchema: CapabilitySchemas::searchPackagesInput(),
            outputSchema: CapabilitySchemas::capabilityResultOutput(),
            requiresConfirmation: false,
            auditEvent: 'capell_agent-bridge.packages.search',
            category: 'packages',
            intents: $this->translationList('capability_intents.packages_search'),
            examples: $this->translationList('capability_examples.packages_search'),
            discoveryPriority: 70,
            commandPatterns: [
                new CapabilityCommandPatternData(
                    expression: '/^(?:find|search|list|show)\s+(?<query>.*?)\s*(?:packages|extensions)$/i',
                    phrase: (string) __('capell-agent-bridge::admin.command_pattern_packages_search'),
                    fields: ['query' => ['query']],
                ),
            ],
            access: CapabilityAccessData::noRecords(),
        ));

        $registry->register(new CapabilityData(
            key: 'capell.packages.inspect',
            name: $this->translation('capability_packages_inspect_name'),
            description: $this->translation('capability_packages_inspect_description'),
            scope: 'capell.packages.read',
            server: CapabilityServerEnum::Site,
            risk: CapabilityRiskEnum::Read,
            actionClass: InspectPackageCapabilityAction::class,
            requiredPackage: 'capell-app/core',
            policyAbility: self::EXTENSIONS_PAGE_PERMISSION,
            inputDataClass: PackageReferenceCapabilityInputData::class,
            outputDataClass: CapabilityResultData::class,
            inputSchema: CapabilitySchemas::packageReferenceInput(),
            outputSchema: CapabilitySchemas::capabilityResultOutput(),
            requiresConfirmation: false,
            auditEvent: 'capell_agent-bridge.packages.inspect',
            category: 'packages',
            intents: $this->translationList('capability_intents.packages_inspect'),
            examples: $this->translationList('capability_examples.packages_inspect'),
            discoveryPriority: 65,
            commandPatterns: [
                new CapabilityCommandPatternData(
                    expression: '/^(?:inspect|show|review)\s+(?:the\s+)?(?:package|extension)\s+(?<package>.+)$/i',
                    phrase: (string) __('capell-agent-bridge::admin.command_pattern_packages_inspect'),
                    fields: ['package' => ['package']],
                    required: ['package'],
                ),
            ],
            access: CapabilityAccessData::noRecords(),
        ));
    }

    private function registerSiteCapabilities(CapellAgentBridgeCapabilityRegistry $registry): void
    {
        $registry->register(new CapabilityData(
            key: 'capell.sites.search',
            name: $this->translation('capability_sites_search_name'),
            description: $this->translation('capability_sites_search_description'),
            scope: 'capell.sites.read',
            server: CapabilityServerEnum::Site,
            risk: CapabilityRiskEnum::Read,
            actionClass: SearchSitesCapabilityAction::class,
            requiredPackage: 'capell-app/core',
            inputDataClass: SearchSitesCapabilityInputData::class,
            outputDataClass: CapabilityResultData::class,
            inputSchema: CapabilitySchemas::searchSitesInput(),
            outputSchema: CapabilitySchemas::capabilityResultOutput(),
            requiresConfirmation: false,
            auditEvent: 'capell_agent-bridge.sites.search',
            category: 'sites',
            intents: $this->translationList('capability_intents.sites_search'),
            examples: $this->translationList('capability_examples.sites_search'),
            discoveryPriority: 75,
            commandPatterns: [
                new CapabilityCommandPatternData(
                    expression: '/^(?:find|search|list|show)\s+(?<query>.*?)\s*(?:sites|websites)$/i',
                    phrase: (string) __('capell-agent-bridge::admin.command_pattern_sites_search'),
                    fields: ['query' => ['query']],
                ),
            ],
            access: CapabilityAccessData::eachRecord(Site::class, 'view'),
        ));

        $registry->register(new CapabilityData(
            key: 'capell.sites.inspect',
            name: $this->translation('capability_sites_inspect_name'),
            description: $this->translation('capability_sites_inspect_description'),
            scope: 'capell.sites.read',
            server: CapabilityServerEnum::Site,
            risk: CapabilityRiskEnum::Read,
            actionClass: InspectSiteCapabilityAction::class,
            requiredPackage: 'capell-app/core',
            inputDataClass: SiteReferenceCapabilityInputData::class,
            outputDataClass: CapabilityResultData::class,
            inputSchema: CapabilitySchemas::siteReferenceInput(),
            outputSchema: CapabilitySchemas::capabilityResultOutput(),
            requiresConfirmation: false,
            auditEvent: 'capell_agent-bridge.sites.inspect',
            category: 'sites',
            intents: $this->translationList('capability_intents.sites_inspect'),
            examples: $this->translationList('capability_examples.sites_inspect'),
            discoveryPriority: 70,
            commandPatterns: [
                new CapabilityCommandPatternData(
                    expression: '/^(?:inspect|show)\s+(?:the\s+)?(?:site|website)\s+(?<site>.+)$/i',
                    phrase: (string) __('capell-agent-bridge::admin.command_pattern_sites_inspect'),
                    fields: ['site' => ['site']],
                    required: ['site'],
                ),
            ],
            access: CapabilityAccessData::eachRecord(Site::class, 'view'),
        ));

        $registry->register(new CapabilityData(
            key: 'capell.sites.structure',
            name: $this->translation('capability_sites_structure_name'),
            description: $this->translation('capability_sites_structure_description'),
            scope: 'capell.sites.read',
            server: CapabilityServerEnum::Site,
            risk: CapabilityRiskEnum::Read,
            actionClass: InspectSiteStructureCapabilityAction::class,
            requiredPackage: 'capell-app/core',
            inputDataClass: SiteReferenceCapabilityInputData::class,
            outputDataClass: CapabilityResultData::class,
            inputSchema: CapabilitySchemas::siteReferenceInput(),
            outputSchema: CapabilitySchemas::capabilityResultOutput(),
            requiresConfirmation: false,
            auditEvent: 'capell_agent-bridge.sites.structure',
            category: 'sites',
            intents: $this->translationList('capability_intents.sites_structure'),
            examples: $this->translationList('capability_examples.sites_structure'),
            discoveryPriority: 72,
            access: CapabilityAccessData::eachRecord(Site::class, 'view'),
        ));

        $registry->register(new CapabilityData(
            key: 'capell.sites.open_editor',
            name: $this->translation('capability_sites_open_editor_name'),
            description: $this->translation('capability_sites_open_editor_description'),
            scope: 'capell.sites.read',
            server: CapabilityServerEnum::Site,
            risk: CapabilityRiskEnum::Read,
            actionClass: OpenSiteEditorCapabilityAction::class,
            requiredPackage: 'capell-app/core',
            inputDataClass: SiteReferenceCapabilityInputData::class,
            outputDataClass: CapabilityResultData::class,
            inputSchema: CapabilitySchemas::siteReferenceInput(),
            outputSchema: CapabilitySchemas::capabilityResultOutput(),
            requiresConfirmation: false,
            auditEvent: 'capell_agent-bridge.sites.open_editor',
            category: 'sites',
            intents: $this->translationList('capability_intents.sites_open_editor'),
            examples: $this->translationList('capability_examples.sites_open_editor'),
            discoveryPriority: 85,
            commandPatterns: [
                new CapabilityCommandPatternData(
                    expression: '/^(?:open|edit|manage)\s+(?:the\s+)?(?:site|website)(?:\s+record)?\s+(?<site>.+?)(?:\s+editor)?$/i',
                    phrase: (string) __('capell-agent-bridge::admin.command_pattern_sites_open_editor'),
                    fields: ['site' => ['site']],
                    required: ['site'],
                ),
                new CapabilityCommandPatternData(
                    expression: '/^(?:open|edit|manage)\s+(?:the\s+)?(?<site>.+?)\s+(?:site|website)(?:\s+(?:record|editor))?$/i',
                    phrase: (string) __('capell-agent-bridge::admin.command_pattern_sites_open_editor_suffixed'),
                    fields: ['site' => ['site']],
                    required: ['site'],
                ),
            ],
            access: CapabilityAccessData::eachRecord(Site::class, 'view'),
        ));
    }

    private function registerMediaCapabilities(CapellAgentBridgeCapabilityRegistry $registry): void
    {
        $registry->register(new CapabilityData(
            key: 'capell.media.upload',
            name: $this->translation('capability_media_upload_name'),
            description: $this->translation('capability_media_upload_description'),
            scope: 'capell.media.write',
            server: CapabilityServerEnum::Site,
            risk: CapabilityRiskEnum::High,
            actionClass: UploadMediaCapabilityAction::class,
            requiredPackage: 'capell-app/core',
            inputDataClass: UploadMediaCapabilityInputData::class,
            outputDataClass: CapabilityResultData::class,
            inputSchema: CapabilitySchemas::uploadMediaInput(),
            outputSchema: CapabilitySchemas::capabilityResultOutput(),
            auditEvent: 'capell_agent-bridge.media.upload',
            category: 'media',
            discoveryPriority: 80,
            access: CapabilityAccessData::eachRecord(Media::class, 'create'),
        ));
    }

    /**
     * One pattern per updatable field rather than a single pattern that captures
     * the field name: an anchored literal keeps the emitted payload key
     * verifiable against the input schema at registration time.
     *
     * @return list<CapabilityCommandPatternData>
     */
    private function pageFieldUpdatePatterns(): array
    {
        /** @var list<array{field: string, phrase: string}> $fields */
        $fields = [
            ['field' => 'title', 'phrase' => (string) __('capell-agent-bridge::admin.command_pattern_pages_update_title')],
            ['field' => 'slug', 'phrase' => (string) __('capell-agent-bridge::admin.command_pattern_pages_update_slug')],
            ['field' => 'name', 'phrase' => (string) __('capell-agent-bridge::admin.command_pattern_pages_update_name')],
        ];

        return array_map(
            static fn (array $definition): CapabilityCommandPatternData => new CapabilityCommandPatternData(
                expression: sprintf(
                    '/^(?:update|change|rename)\s+(?:the\s+)?(?<page>.+?)\s+page\s+%s\s+(?:to|as)\s+(?<%s>.+)$/i',
                    $definition['field'],
                    $definition['field'],
                ),
                phrase: $definition['phrase'],
                fields: ['page' => ['page'], $definition['field'] => [$definition['field']]],
                required: ['page', $definition['field']],
            ),
            $fields,
        );
    }

    private function translation(string $key): string
    {
        $value = __('capell-agent-bridge::admin.' . $key);

        return is_string($value) ? $value : $key;
    }

    /** @return list<string> */
    private function translationList(string $key): array
    {
        $value = __('capell-agent-bridge::admin.' . $key);

        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn (mixed $item): bool => is_string($item) && $item !== ''));
    }
}
