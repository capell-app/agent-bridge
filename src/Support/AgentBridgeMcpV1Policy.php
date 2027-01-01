<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Support;

use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\AgentBridge\Actions\Media\UploadMediaCapabilityAction;
use Capell\AgentBridge\Actions\Pages\ComparePageVersionsCapabilityAction;
use Capell\AgentBridge\Actions\Pages\CreateDraftPageCapabilityAction;
use Capell\AgentBridge\Actions\Pages\InspectPageCapabilityAction;
use Capell\AgentBridge\Actions\Pages\ListPageAuthoringOptionsCapabilityAction;
use Capell\AgentBridge\Actions\Pages\ListPageVersionsCapabilityAction;
use Capell\AgentBridge\Actions\Pages\PreviewPageRollbackCapabilityAction;
use Capell\AgentBridge\Actions\Pages\SearchPagesCapabilityAction;
use Capell\AgentBridge\Actions\Pages\UpdateDraftPageCapabilityAction;
use Capell\AgentBridge\Actions\Sites\InspectSiteCapabilityAction;
use Capell\AgentBridge\Actions\Sites\InspectSiteStructureCapabilityAction;
use Capell\AgentBridge\Actions\Sites\SearchSitesCapabilityAction;
use Capell\AgentBridge\Contracts\CapellAgentBridgeCapabilityAction;
use Capell\AgentBridge\Contracts\McpV1OutputProjector;
use Capell\AgentBridge\Data\AuthenticatedAgentBridgeClientData;
use Capell\AgentBridge\Data\Capabilities\ComparePageVersionsCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\CreateDraftPageCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\PageAuthoringOptionsCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\PageReferenceCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\PageVersionsCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\PreviewPageRollbackCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\SearchPagesCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\SearchSitesCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\SiteReferenceCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\UpdateDraftPageCapabilityInputData;
use Capell\AgentBridge\Data\Capabilities\UploadMediaCapabilityInputData;
use Capell\AgentBridge\Data\CapabilityData;
use Capell\AgentBridge\Data\CapabilityResultData;
use Capell\AgentBridge\Data\McpV1ReadDefinitionData;
use Capell\AgentBridge\Enums\CapabilityRiskEnum;
use Capell\AgentBridge\Enums\CapabilityServerEnum;
use Capell\AgentBridge\Models\CapellAgentBridgeToken;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use JsonException;
use Spatie\LaravelData\Data;

/**
 * @phpstan-type McpV1CapabilityDefinition array{
 *     scope: string,
 *     action: class-string<CapellAgentBridgeCapabilityAction>,
 *     required_package: string,
 *     policy_ability: string|null,
 *     input_data_class: class-string<Data>,
 *     output_data_class: class-string<CapabilityResultData>,
 *     risk: CapabilityRiskEnum,
 *     supports_preview: bool,
 *     requires_confirmation: bool,
 *     input_schema: array<string, mixed>,
 *     output_schema: array<string, mixed>,
 *     audit_event: string,
 *     public: bool
 * }
 */
final class AgentBridgeMcpV1Policy
{
    public const int MAX_PAYLOAD_BYTES = 2_900_000;

    public const int MAX_PAYLOAD_DEPTH = 12;

    public const int MAX_PAYLOAD_NODES = 2_000;

    public const int MAX_STRING_BYTES = 2_800_000;

    public const int MAX_KEY_BYTES = 128;

    public const int MAX_OUTPUT_BYTES = 262_144;

    public const int MAX_OUTPUT_STRING_BYTES = 16_384;

    /** @var list<string> */
    private const array PROHIBITED_INPUT_KEYS = [
        'admin',
        'adminurl',
        'editurl',
        'editorurl',
        'publish',
        'published',
        'publishingstate',
        'signedurl',
        'visiblefrom',
        'visibleuntil',
    ];

    public function allows(string $capabilityKey): bool
    {
        return array_key_exists($capabilityKey, $this->definitions());
    }

    /**
     * @param  Collection<int, CapabilityData>  $capabilities
     * @return Collection<int, CapabilityData>
     */
    public function allowedCapabilities(Collection $capabilities): Collection
    {
        return $capabilities
            ->filter(fn (CapabilityData $capability): bool => $this->isExactCapability($capability))
            ->values();
    }

    public function resolveCapability(
        CapellAgentBridgeCapabilityRegistry $registry,
        string $capabilityKey,
    ): CapabilityData {
        if (! $this->allows($capabilityKey)) {
            throw new AuthorizationException($this->deniedMessage());
        }

        try {
            $capability = $registry->get($capabilityKey);
        } catch (InvalidArgumentException) {
            throw new AuthorizationException($this->deniedMessage());
        }

        throw_unless($this->isExactCapability($capability), AuthorizationException::class, $this->deniedMessage());
        // A contributed read stays closed while its package is uninstalled or a writer shares its action.
        throw_if(
            $this->isContributed($capabilityKey)
                && ($this->nonReadCapabilityUsingAction($registry, $capability->actionClass) !== null
                    || $registry->visibleFor(CapabilityServerEnum::Site)->doesntContain('key', $capabilityKey)),
            AuthorizationException::class,
            $this->deniedMessage(),
        );

        return $capability;
    }

    /**
     * Refuses a package definition that could widen what a personal key reaches.
     * Only built-in capabilities may write; a package may add reads alone.
     *
     * @param  list<string>  $alreadyContributed
     */
    public function assertContributable(McpV1ReadDefinitionData $definition, array $alreadyContributed = []): void
    {
        $key = $definition->key;
        $builtIn = $this->builtInDefinitions();
        $builtInActions = array_column($builtIn, 'action');

        $this->refuseContribution(
            $definition->risk !== CapabilityRiskEnum::Read,
            $key,
            sprintf('is [%s] risk; packages may add only read capabilities', $definition->risk->value),
        );
        $this->refuseContribution(
            strlen($key) > 64 || preg_match('/^capell\.[a-z0-9_.]+$/', $key) !== 1,
            $key,
            'needs a key of at most 64 characters matching capell.[a-z0-9_.]+',
        );
        $this->refuseContribution(
            preg_match('/^capell\.[a-z0-9_-]+\.read$/', $definition->scope) !== 1,
            $key,
            sprintf('uses scope [%s]; packages may use only capell.*.read scopes', $definition->scope),
        );
        $this->refuseContribution(
            array_key_exists($key, $builtIn) || in_array($key, $alreadyContributed, true),
            $key,
            'is already in the MCP v1 allowlist',
        );
        $this->refuseContribution(
            ! is_a($definition->action, CapellAgentBridgeCapabilityAction::class, true),
            $key,
            sprintf('needs an action implementing [%s]', CapellAgentBridgeCapabilityAction::class),
        );
        $this->refuseContribution(
            array_filter($builtInActions, fn (string $builtInAction): bool => $this->runsAction($definition->action, $builtInAction)) !== [],
            $key,
            'reuses a built-in capability action',
        );
        $this->refuseContribution(
            ! is_a($definition->inputDataClass, Data::class, true),
            $key,
            sprintf('needs an input data class extending [%s]', Data::class),
        );
        $this->refuseContribution(
            ! is_a($definition->projector, McpV1OutputProjector::class, true),
            $key,
            sprintf('needs a projector implementing [%s]', McpV1OutputProjector::class),
        );
        $this->refuseContribution(
            trim($definition->requiredPackage) === '' || trim($definition->auditEvent) === '',
            $key,
            'needs a required package and an audit event',
        );
    }

    /**
     * Finds a capability that is not read risk but runs the given action. A read
     * executes without confirmation, so sharing an action would bypass it.
     */
    public function nonReadCapabilityUsingAction(CapellAgentBridgeCapabilityRegistry $registry, string $action): ?string
    {
        foreach ($registry->all() as $capability) {
            if ($capability->risk !== CapabilityRiskEnum::Read && $this->runsAction($action, $capability->actionClass)) {
                return $capability->key;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function capabilityPayload(CapabilityData $capability): array
    {
        throw_unless($this->isExactCapability($capability), AuthorizationException::class, $this->deniedMessage());

        return [
            'key' => $capability->key,
            'name' => $capability->name,
            'description' => $capability->description,
            'scope' => $capability->scope,
            'risk' => $capability->risk->value,
            'inputSchema' => $capability->inputSchema,
            'outputSchema' => $capability->outputSchema,
            'requiresConfirmation' => $capability->needsConfirmation(),
        ];
    }

    /** @param array<string, mixed> $payload */
    public function authorizeExecution(
        CapabilityData $capability,
        array $payload,
        AuthenticatedAgentBridgeClientData $client,
        CapellAgentBridgeToken $token,
        ?Authenticatable $actor,
    ): void {
        throw_unless($this->isExactCapability($capability), AuthorizationException::class, $this->deniedMessage());

        $currentToken = CapellAgentBridgeToken::query()->find($token->getKey());
        $requiredScope = $this->definitions()[$capability->key]['scope'];

        throw_unless(
            $currentToken instanceof CapellAgentBridgeToken
                && $currentToken->isUsable()
                && $currentToken->getKey() === $client->tokenId
                && $currentToken->canUseScope($requiredScope)
                && $currentToken->canUseCapability($capability->key)
                && $client->can($requiredScope)
                && $client->canUseCapability($capability->key)
                && $actor instanceof Model
                && $this->tokenBelongsToActor($currentToken, $actor),
            AuthorizationException::class,
            $this->deniedMessage(),
        );

        $this->validatePayload($payload);
    }

    /** @param array<string, mixed> $payload */
    public function validatePayload(array $payload): void
    {
        try {
            $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException) {
            throw new InvalidArgumentException($this->invalidPayloadMessage());
        }

        throw_if(strlen($encoded) > self::MAX_PAYLOAD_BYTES, InvalidArgumentException::class, $this->invalidPayloadMessage());

        $nodes = 0;
        $this->validateValue($payload, 1, $nodes);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function projectOutput(CapabilityData $capability, array $payload): array
    {
        throw_unless($this->isExactCapability($capability), AuthorizationException::class, $this->deniedMessage());

        $mode = $this->string($payload['mode'] ?? null);
        $resultKey = $mode === 'preview' ? 'preview' : 'result';
        $result = is_array($payload[$resultKey] ?? null) ? $payload[$resultKey] : [];
        $projected = [
            'ok' => true,
            'mode' => $mode,
            'capability' => $capability->key,
            $resultKey => $this->projectCapabilityResult($capability->key, $result),
        ];

        $projected['contentTrust'] = AgentBridgeContentTrust::forCapabilityResult($resultKey);

        if ($mode === 'preview') {
            $projected['confirmationToken'] = $this->string($payload['confirmationToken'] ?? null);
            $projected['expiresAt'] = $this->string($payload['expiresAt'] ?? null);
            $projected['approvalRequired'] = ($payload['approvalRequired'] ?? false) === true;
            $projected['nextStep'] = $this->string($payload['nextStep'] ?? null);
        }

        $this->validateOutput($projected);

        return $projected;
    }

    /** @param array<string, mixed> $payload */
    public function validateOutput(array $payload): void
    {
        try {
            $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException) {
            throw new InvalidArgumentException($this->invalidOutputMessage());
        }

        throw_if(strlen($encoded) > self::MAX_OUTPUT_BYTES, InvalidArgumentException::class, $this->invalidOutputMessage());
        $nodes = 0;
        $this->validateOutputValue($payload, 1, $nodes);
    }

    /**
     * Class names ignore case and a subclass inherits its parent's execute(),
     * so either form runs the other action.
     */
    private function runsAction(string $action, string $other): bool
    {
        return is_a($action, $other, true);
    }

    private function isExactCapability(CapabilityData $capability): bool
    {
        $definition = $this->definitions()[$capability->key] ?? null;

        return $definition !== null
            && $capability->server === CapabilityServerEnum::Site
            && $capability->scope === $definition['scope']
            && $capability->actionClass === $definition['action']
            && $capability->requiredPackage === $definition['required_package']
            && $capability->policyAbility === $definition['policy_ability']
            && $capability->inputDataClass === $definition['input_data_class']
            && $capability->outputDataClass === $definition['output_data_class']
            && $capability->risk === $definition['risk']
            && $capability->supportsPreview === $definition['supports_preview']
            && $capability->requiresConfirmation === $definition['requires_confirmation']
            && $capability->inputSchema === $definition['input_schema']
            && $capability->outputSchema === $definition['output_schema']
            && $capability->auditEvent === $definition['audit_event']
            && $capability->public === $definition['public']
            && ! $this->contributedActionIsSharedWithWriter($capability);
    }

    private function contributedActionIsSharedWithWriter(CapabilityData $capability): bool
    {
        if (! $this->isContributed($capability->key) || ! app()->bound(CapellAgentBridgeCapabilityRegistry::class)) {
            return false;
        }

        return $this->nonReadCapabilityUsingAction(resolve(CapellAgentBridgeCapabilityRegistry::class), $capability->actionClass) !== null;
    }

    private function isContributed(string $capabilityKey): bool
    {
        return ! array_key_exists($capabilityKey, $this->builtInDefinitions())
            && array_key_exists($capabilityKey, $this->contributedDefinitions());
    }

    private function refuseContribution(bool $refused, string $key, string $reason): void
    {
        throw_if($refused, InvalidArgumentException::class, sprintf('MCP v1 read capability [%s] %s.', $key, $reason));
    }

    /**
     * Built-in definitions come first, so a contributed key can never replace one.
     *
     * @return array<string, McpV1CapabilityDefinition>
     */
    private function definitions(): array
    {
        return $this->builtInDefinitions() + $this->contributedDefinitions();
    }

    /**
     * @return array<string, McpV1CapabilityDefinition>
     */
    private function contributedDefinitions(): array
    {
        if (! app()->bound(AgentBridgeMcpV1ReadCapabilities::class)) {
            return [];
        }

        $definitions = [];

        foreach (resolve(AgentBridgeMcpV1ReadCapabilities::class)->all() as $key => $contributed) {
            $definitions[$key] = $this->definition(
                $contributed->scope,
                $contributed->action,
                $contributed->inputDataClass,
                $contributed->inputSchema,
                $contributed->auditEvent,
                CapabilityRiskEnum::Read,
                false,
                $contributed->requiredPackage,
                $contributed->policyAbility,
            );
        }

        return $definitions;
    }

    /**
     * @return array<string, McpV1CapabilityDefinition>
     */
    private function builtInDefinitions(): array
    {
        return [
            'capell.sites.search' => $this->readDefinition('capell.sites.read', SearchSitesCapabilityAction::class, SearchSitesCapabilityInputData::class, CapabilitySchemas::searchSitesInput(), 'capell_agent-bridge.sites.search'),
            'capell.sites.inspect' => $this->readDefinition('capell.sites.read', InspectSiteCapabilityAction::class, SiteReferenceCapabilityInputData::class, CapabilitySchemas::siteReferenceInput(), 'capell_agent-bridge.sites.inspect'),
            'capell.sites.structure' => $this->readDefinition('capell.sites.read', InspectSiteStructureCapabilityAction::class, SiteReferenceCapabilityInputData::class, CapabilitySchemas::siteReferenceInput(), 'capell_agent-bridge.sites.structure'),
            'capell.pages.search' => $this->readDefinition('capell.pages.read', SearchPagesCapabilityAction::class, SearchPagesCapabilityInputData::class, CapabilitySchemas::searchPagesInput(), 'capell_agent-bridge.pages.search'),
            'capell.pages.inspect' => $this->readDefinition('capell.pages.read', InspectPageCapabilityAction::class, PageReferenceCapabilityInputData::class, CapabilitySchemas::pageReferenceInput(includeContent: true), 'capell_agent-bridge.pages.inspect'),
            'capell.pages.authoring_options' => $this->readDefinition('capell.pages.read', ListPageAuthoringOptionsCapabilityAction::class, PageAuthoringOptionsCapabilityInputData::class, CapabilitySchemas::pageAuthoringOptionsInput(), 'capell_agent-bridge.pages.authoring_options'),
            'capell.pages.versions' => $this->readDefinition('capell.pages.read', ListPageVersionsCapabilityAction::class, PageVersionsCapabilityInputData::class, CapabilitySchemas::pageVersionsInput(), 'capell_agent-bridge.pages.versions'),
            'capell.pages.compare_versions' => $this->readDefinition('capell.pages.read', ComparePageVersionsCapabilityAction::class, ComparePageVersionsCapabilityInputData::class, CapabilitySchemas::comparePageVersionsInput(), 'capell_agent-bridge.pages.compare_versions'),
            'capell.pages.preview_rollback' => $this->readDefinition('capell.pages.read', PreviewPageRollbackCapabilityAction::class, PreviewPageRollbackCapabilityInputData::class, CapabilitySchemas::previewPageRollbackInput(), 'capell_agent-bridge.pages.preview_rollback'),
            'capell.pages.create_draft' => $this->writeDefinition('capell.pages.write', CreateDraftPageCapabilityAction::class, CreateDraftPageCapabilityInputData::class, CapabilitySchemas::createDraftPageInput(), 'capell_agent-bridge.pages.create_draft'),
            'capell.pages.update_draft' => $this->writeDefinition('capell.pages.write', UpdateDraftPageCapabilityAction::class, UpdateDraftPageCapabilityInputData::class, CapabilitySchemas::updateDraftPageInput(), 'capell_agent-bridge.pages.update_draft'),
            'capell.media.upload' => $this->writeDefinition('capell.media.write', UploadMediaCapabilityAction::class, UploadMediaCapabilityInputData::class, CapabilitySchemas::uploadMediaInput(), 'capell_agent-bridge.media.upload'),
        ];
    }

    /**
     * @param  class-string<CapellAgentBridgeCapabilityAction>  $action
     * @param  class-string<Data>  $inputDataClass
     * @param  array<string, mixed>  $inputSchema
     * @return McpV1CapabilityDefinition
     */
    private function readDefinition(string $scope, string $action, string $inputDataClass, array $inputSchema, string $auditEvent): array
    {
        return $this->definition($scope, $action, $inputDataClass, $inputSchema, $auditEvent, CapabilityRiskEnum::Read, false);
    }

    /**
     * @param  class-string<CapellAgentBridgeCapabilityAction>  $action
     * @param  class-string<Data>  $inputDataClass
     * @param  array<string, mixed>  $inputSchema
     * @return McpV1CapabilityDefinition
     */
    private function writeDefinition(string $scope, string $action, string $inputDataClass, array $inputSchema, string $auditEvent): array
    {
        return $this->definition($scope, $action, $inputDataClass, $inputSchema, $auditEvent, CapabilityRiskEnum::High, true);
    }

    /**
     * @param  class-string<CapellAgentBridgeCapabilityAction>  $action
     * @param  class-string<Data>  $inputDataClass
     * @param  array<string, mixed>  $inputSchema
     * @return McpV1CapabilityDefinition
     */
    private function definition(string $scope, string $action, string $inputDataClass, array $inputSchema, string $auditEvent, CapabilityRiskEnum $risk, bool $requiresConfirmation, string $requiredPackage = 'capell-app/core', ?string $policyAbility = null): array
    {
        return [
            'scope' => $scope,
            'action' => $action,
            'required_package' => $requiredPackage,
            'policy_ability' => $policyAbility,
            'input_data_class' => $inputDataClass,
            'output_data_class' => CapabilityResultData::class,
            'risk' => $risk,
            'supports_preview' => true,
            'requires_confirmation' => $requiresConfirmation,
            'input_schema' => $inputSchema,
            'output_schema' => CapabilitySchemas::capabilityResultOutput(),
            'audit_event' => $auditEvent,
            'public' => false,
        ];
    }

    private function tokenBelongsToActor(CapellAgentBridgeToken $token, Model&Authenticatable $actor): bool
    {
        $actorIdentifier = $actor->getAuthIdentifier();

        return $token->user_type === $actor->getMorphClass()
            && (is_int($actorIdentifier) || is_string($actorIdentifier))
            && (string) $token->user_id === (string) $actorIdentifier;
    }

    private function validateValue(mixed $value, int $depth, int &$nodes): void
    {
        $nodes++;

        throw_if(
            $depth > self::MAX_PAYLOAD_DEPTH || $nodes > self::MAX_PAYLOAD_NODES,
            InvalidArgumentException::class,
            $this->invalidPayloadMessage(),
        );

        if (is_string($value)) {
            throw_if(strlen($value) > self::MAX_STRING_BYTES, InvalidArgumentException::class, $this->invalidPayloadMessage());

            return;
        }

        if (! is_array($value)) {
            throw_unless(
                $value === null || is_int($value) || is_float($value) || is_bool($value),
                InvalidArgumentException::class,
                $this->invalidPayloadMessage(),
            );

            return;
        }

        foreach ($value as $key => $child) {
            if (is_string($key)) {
                throw_if(
                    strlen($key) > self::MAX_KEY_BYTES || $this->isProhibitedInputKey($key),
                    InvalidArgumentException::class,
                    $this->invalidPayloadMessage(),
                );
            }

            $this->validateValue($child, $depth + 1, $nodes);
        }
    }

    private function isProhibitedInputKey(string $key): bool
    {
        $normalizedKey = strtolower(str_replace(['-', '_'], '', $key));

        return in_array($normalizedKey, self::PROHIBITED_INPUT_KEYS, true);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function projectCapabilityResult(string $capabilityKey, array $result): array
    {
        $data = is_array($result['data'] ?? null) ? $result['data'] : [];

        return [
            'ok' => (bool) ($result['ok'] ?? false),
            'message' => $this->string($result['message'] ?? null),
            'data' => match ($capabilityKey) {
                'capell.sites.search' => [
                    'count' => $this->integerValue($data['count'] ?? null),
                    'sites' => $this->arrayItems($data['sites'] ?? null, fn (array $site): array => $this->site($site)),
                    'has_more' => (bool) ($data['has_more'] ?? false),
                    'next_cursor' => $this->nullableIntegerValue($data['next_cursor'] ?? null),
                ],
                'capell.sites.inspect' => ['site' => $this->site($this->array($data['site'] ?? null))],
                'capell.sites.structure' => $this->siteStructure($data),
                'capell.pages.search' => [
                    'query' => $this->string($data['query'] ?? null),
                    'count' => $this->integerValue($data['count'] ?? null),
                    'matches' => $this->arrayItems($data['matches'] ?? null, fn (array $page): array => $this->page($page)),
                    'has_more' => (bool) ($data['has_more'] ?? false),
                    'next_cursor' => $this->nullableIntegerValue($data['next_cursor'] ?? null),
                ],
                'capell.pages.inspect' => ['page' => $this->page($this->array($data['page'] ?? null))],
                'capell.pages.authoring_options' => $this->authoringOptions($data),
                'capell.pages.versions' => $this->pageVersions($data),
                'capell.pages.compare_versions' => $this->pageVersionComparison($data),
                'capell.pages.preview_rollback' => $this->pageRollbackPreview($data),
                'capell.pages.create_draft' => $this->createDraftResult($data),
                'capell.pages.update_draft' => $this->updateDraftResult($data),
                'capell.media.upload' => $this->mediaUploadResult($data),
                default => $this->contributedResult($capabilityKey, $data),
            },
            'warnings' => $this->stringItems($result['warnings'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function contributedResult(string $capabilityKey, array $data): array
    {
        throw_unless($this->isContributed($capabilityKey), AuthorizationException::class, $this->deniedMessage());

        $projector = resolve(AgentBridgeMcpV1ReadCapabilities::class)->all()[$capabilityKey]->projector;
        $projected = resolve($projector)->project($data);

        // Objects could serialise fields the projector never meant to expose.
        $this->assertPlainOutput($projected, 1);

        return $projected;
    }

    private function assertPlainOutput(mixed $value, int $depth): void
    {
        throw_if($depth > self::MAX_PAYLOAD_DEPTH, InvalidArgumentException::class, $this->invalidOutputMessage());

        if (is_array($value)) {
            foreach ($value as $child) {
                $this->assertPlainOutput($child, $depth + 1);
            }

            return;
        }

        throw_unless(
            $value === null || is_string($value) || is_int($value) || is_float($value) || is_bool($value),
            InvalidArgumentException::class,
            $this->invalidOutputMessage(),
        );
    }

    /**
     * @param  array<string, mixed>  $site
     * @return array<string, mixed>
     */
    private function site(array $site): array
    {
        return [
            'id' => $this->integerValue($site['id'] ?? null),
            'name' => $this->string($site['name'] ?? null),
            'default' => (bool) ($site['default'] ?? false),
            'language' => $this->namedKey($site['language'] ?? null, includeCode: true),
            'theme' => $this->namedKey($site['theme'] ?? null),
            'domains' => $this->arrayItems($site['domains'] ?? null, fn (array $domain): array => [
                'domain' => $this->string($domain['domain'] ?? null),
                'url' => $this->publicUrl($domain['url'] ?? null),
                'language' => $this->string($domain['language'] ?? null),
            ]),
            'updated_at' => $this->string($site['updated_at'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>
     */
    private function page(array $page): array
    {
        return [
            'id' => $this->integerValue($page['id'] ?? null),
            'name' => $this->string($page['name'] ?? null),
            'site' => $this->namedKey($page['site'] ?? null),
            'page_type' => $this->namedKey($page['page_type'] ?? null),
            'layout' => $this->namedKey($page['layout'] ?? null),
            'parent_id' => $this->nullableIntegerValue($page['parent_id'] ?? null),
            'publishing_state' => $this->string($page['publishing_state'] ?? null),
            'urls' => array_values(array_filter(array_map($this->pageAddress(...), $this->list($page['urls'] ?? null)))),
            'translations' => $this->arrayItems($page['translations'] ?? null, fn (array $translation): array => [
                'language' => $this->namedKey($translation['language'] ?? null, includeCode: true),
                'title' => $this->string($translation['title'] ?? null),
                'slug' => $this->string($translation['slug'] ?? null),
                'content' => $this->portableContent($translation['content'] ?? null),
            ]),
            'updated_at' => $this->string($page['updated_at'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function siteStructure(array $data): array
    {
        $option = fn (array $item): array => [
            'id' => $this->integerValue($item['id'] ?? null),
            'name' => $this->string($item['name'] ?? null),
            'key' => $this->string($item['key'] ?? null),
            'default' => (bool) ($item['default'] ?? false),
        ];

        return [
            'site' => $this->namedKey($data['site'] ?? null),
            'themes' => $this->arrayItems($data['themes'] ?? null, fn (array $theme): array => [
                ...$option($theme),
                'active' => (bool) ($theme['active'] ?? false),
            ]),
            'layouts' => $this->arrayItems($data['layouts'] ?? null, $option),
            'page_types' => $this->arrayItems($data['page_types'] ?? null, $option),
            'blocks' => $this->arrayItems($data['blocks'] ?? null, fn (array $block): array => [
                'id' => $this->integerValue($block['id'] ?? null),
                'name' => $this->string($block['name'] ?? null),
                'key' => $this->string($block['key'] ?? null),
                'description' => $this->string($block['description'] ?? null),
                'block_count' => $this->integerValue($block['block_count'] ?? null),
            ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function authoringOptions(array $data): array
    {
        $option = fn (array $item): array => [
            'id' => $this->integerValue($item['id'] ?? null),
            'name' => $this->string($item['name'] ?? null),
            'key' => $this->string($item['key'] ?? null),
            'code' => $this->string($item['code'] ?? null),
            'default' => (bool) ($item['default'] ?? false),
        ];

        return [
            'site' => $this->namedKey($data['site'] ?? null),
            'languages' => $this->arrayItems($data['languages'] ?? null, $option),
            'page_types' => $this->arrayItems($data['page_types'] ?? null, $option),
            'layouts' => $this->arrayItems($data['layouts'] ?? null, $option),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function pageVersions(array $data): array
    {
        return [
            'page' => $this->pageSummary($data['page'] ?? null),
            'current_version' => $this->integerValue($data['current_version'] ?? null),
            'live_version' => $this->integerValue($data['live_version'] ?? null),
            'count' => $this->integerValue($data['count'] ?? null),
            'has_more' => (bool) ($data['has_more'] ?? false),
            // A page may list up to 100 versions, more than the 50 other lists allow.
            'versions' => $this->arrayItems($data['versions'] ?? null, fn (array $version): array => [
                'version' => $this->integerValue($version['version'] ?? null),
                'recorded_at' => $this->string($version['recorded_at'] ?? null),
                'source' => $this->string($version['source'] ?? null),
                'editor' => is_string($version['editor'] ?? null) ? $this->string($version['editor']) : null,
                'is_current' => ($version['is_current'] ?? false) === true,
                'is_live' => ($version['is_live'] ?? false) === true,
            ], PageVersionsCapabilityInputData::MAX_LIMIT),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function pageVersionComparison(array $data): array
    {
        return [
            'page' => $this->pageSummary($data['page'] ?? null),
            'from' => $this->integerValue($data['from'] ?? null),
            'to' => $this->integerValue($data['to'] ?? null),
            'count' => $this->integerValue($data['count'] ?? null),
            'has_more' => (bool) ($data['has_more'] ?? false),
            'changes' => $this->arrayItems($data['changes'] ?? null, fn (array $change): array => [
                'path' => $this->string($change['path'] ?? null),
                'change' => $this->string($change['change'] ?? null),
                'before' => $this->comparedValue($change['before'] ?? null),
                'after' => $this->comparedValue($change['after'] ?? null),
                'truncated' => ($change['truncated'] ?? false) === true,
            ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function pageRollbackPreview(array $data): array
    {
        $issue = fn (array $item): array => [
            'code' => $this->string($item['code'] ?? null),
            'message' => $this->string($item['message'] ?? null),
            'path' => is_string($item['path'] ?? null) ? $this->string($item['path']) : null,
        ];

        return [
            'page' => $this->pageSummary($data['page'] ?? null),
            'current_version' => $this->integerValue($data['current_version'] ?? null),
            'to_version' => $this->integerValue($data['to_version'] ?? null),
            'blocked' => ($data['blocked'] ?? false) === true,
            'changes' => $this->arrayItems($data['changes'] ?? null, fn (array $change): array => [
                'path' => $this->string($change['path'] ?? null),
                'label' => $this->string($change['label'] ?? null),
                'change' => $this->string($change['change'] ?? null),
            ]),
            'blocking_issues' => $this->arrayItems($data['blocking_issues'] ?? null, $issue),
            'warnings' => $this->arrayItems($data['warnings'] ?? null, $issue),
        ];
    }

    /** @return array{id: int, name: string} */
    private function pageSummary(mixed $page): array
    {
        $page = $this->array($page);

        return [
            'id' => $this->integerValue($page['id'] ?? null),
            'name' => $this->string($page['name'] ?? null),
        ];
    }

    /**
     * One side of a compared field: a plain value, with a string held to the compare limit.
     */
    private function comparedValue(mixed $value): string|int|float|bool|null
    {
        return match (true) {
            is_string($value) => mb_strcut($value, 0, ComparePageVersionsCapabilityAction::MAX_VALUE_BYTES),
            is_int($value), is_float($value), is_bool($value) => $value,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function createDraftResult(array $data): array
    {
        return [
            'page_id' => $this->nullableIntegerValue($data['page_id'] ?? null),
            'name' => $this->string($data['name'] ?? null),
            'title' => $this->string($data['title'] ?? null),
            'slug' => $this->string($data['slug'] ?? null),
            'publishing_state' => $this->string($data['publishing_state'] ?? null),
            'urls' => array_values(array_filter(array_map($this->pageAddress(...), $this->list($data['urls'] ?? null)))),
            'resolved' => [
                'site' => $this->namedKey(data_get($data, 'resolved.site')),
                'page_type' => $this->namedKey(data_get($data, 'resolved.page_type')),
                'layout' => $this->namedKey(data_get($data, 'resolved.layout')),
                'language' => $this->namedKey(data_get($data, 'resolved.language'), includeCode: true),
                'publishing_state' => $this->string(data_get($data, 'resolved.publishing_state')),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function updateDraftResult(array $data): array
    {
        return [
            'page_id' => $this->nullableIntegerValue($data['page_id'] ?? null),
            'name' => $this->string($data['name'] ?? null),
            'revision' => $this->nullableIntegerValue($data['revision'] ?? null),
            'changed_fields' => $this->stringItems($data['changed_fields'] ?? $data['updated'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function mediaUploadResult(array $data): array
    {
        return [
            'media_id' => $this->nullableIntegerValue($data['media_id'] ?? null),
            'site_id' => $this->nullableIntegerValue($data['site_id'] ?? null),
            'file_name' => $this->string($data['file_name'] ?? null),
            'mime_type' => $this->string($data['mime_type'] ?? null),
            'size' => $this->integerValue($data['size'] ?? null),
            'sha256' => $this->string($data['sha256'] ?? null),
            'replayed' => (bool) ($data['replayed'] ?? false),
        ];
    }

    /** @return array<string, mixed>|null */
    private function namedKey(mixed $value, bool $includeCode = false): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $projected = [
            'id' => $this->nullableIntegerValue($value['id'] ?? null),
            'name' => $this->string($value['name'] ?? null),
            'key' => $this->string($value['key'] ?? null),
        ];

        if ($includeCode) {
            $projected['code'] = $this->string($value['code'] ?? null);
        }

        return $projected;
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $projector
     * @return list<array<string, mixed>>
     */
    private function arrayItems(mixed $value, callable $projector, int $limit = 50): array
    {
        $items = [];

        foreach ($this->list($value) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $items[] = $projector($this->array($item));

            if (count($items) === $limit) {
                break;
            }
        }

        return $items;
    }

    /** @return list<mixed> */
    private function list(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    /** @return array<string, mixed> */
    private function array(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /** @return list<string> */
    private function stringItems(mixed $value): array
    {
        return array_values(array_slice(array_filter($this->list($value), is_string(...)), 0, 50));
    }

    private function string(mixed $value): string
    {
        return is_string($value) ? mb_strcut($value, 0, self::MAX_OUTPUT_STRING_BYTES) : '';
    }

    private function integerValue(mixed $value): int
    {
        return AgentBridgeValue::integer($value, 'MCP v1 integer output value');
    }

    private function nullableIntegerValue(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        return $this->integerValue($value);
    }

    /** Pages store their address as a path on their site, such as /about. */
    private function pageAddress(mixed $value): ?string
    {
        if (! is_string($value) || str_contains($value, '://')) {
            return $this->publicUrl($value);
        }

        if ($value === '' || str_starts_with($value, '//') || preg_match('/[?#:\\\\\s]/', $value) === 1) {
            return null;
        }

        return $this->isAuthoringPath('/' . ltrim($value, '/')) ? null : $value;
    }

    private function publicUrl(mixed $value): ?string
    {
        if (! is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $parts = parse_url($value);

        if (! is_array($parts) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        return $this->isAuthoringPath((string) ($parts['path'] ?? '/')) ? null : $value;
    }

    private function isAuthoringPath(string $path): bool
    {
        $path = strtolower($path);

        return str_starts_with($path, '/admin')
            || str_starts_with($path . '/', '/' . strtolower(AdminPanelEntrypoint::panelPath()) . '/')
            || str_starts_with($path, '/filament')
            || str_starts_with($path, '/editor')
            || str_contains($path, '/edit');
    }

    /** @return array{format: 'plain_text', text: string}|null */
    private function portableContent(mixed $content): ?array
    {
        $text = AgentBridgePortableText::fromValue($content);

        return $text === '' ? null : [
            'format' => 'plain_text',
            'text' => mb_strcut($text, 0, self::MAX_OUTPUT_STRING_BYTES),
        ];
    }

    private function validateOutputValue(mixed $value, int $depth, int &$nodes): void
    {
        $nodes++;
        throw_if($depth > self::MAX_PAYLOAD_DEPTH || $nodes > self::MAX_PAYLOAD_NODES, InvalidArgumentException::class, $this->invalidOutputMessage());

        if (is_string($value)) {
            throw_if(strlen($value) > self::MAX_OUTPUT_STRING_BYTES, InvalidArgumentException::class, $this->invalidOutputMessage());
        }

        if (is_array($value)) {
            foreach ($value as $child) {
                $this->validateOutputValue($child, $depth + 1, $nodes);
            }
        }
    }

    private function deniedMessage(): string
    {
        return AgentBridgeValue::string(
            __('capell-agent-bridge::messages.mcp_v1.denied'),
            'MCP v1 denial message',
        );
    }

    private function invalidPayloadMessage(): string
    {
        return AgentBridgeValue::string(
            __('capell-agent-bridge::messages.mcp_v1.invalid_payload'),
            'MCP v1 invalid payload message',
        );
    }

    private function invalidOutputMessage(): string
    {
        return AgentBridgeValue::string(
            __('capell-agent-bridge::messages.mcp_v1.invalid_output'),
            'MCP v1 invalid output message',
        );
    }
}
