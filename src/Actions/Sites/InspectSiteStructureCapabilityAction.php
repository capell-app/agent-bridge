<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Actions\Sites;

use Capell\AgentBridge\Contracts\CapellAgentBridgeCapabilityAction;
use Capell\AgentBridge\Data\CapabilityInvocationData;
use Capell\AgentBridge\Data\CapabilityResultData;
use Capell\AgentBridge\Support\AgentBridgeRecordResolver;
use Capell\AgentBridge\Support\AgentBridgeValue;
use Capell\Core\Models\BlockTemplate;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Theme;
use Illuminate\Database\Eloquent\Builder;
use Override;

/**
 * Lists the building blocks an agent can use on one allowed site: the themes, the
 * layouts and page types it can choose, and the reusable block templates.
 *
 * Only names, machine keys and flags are returned. Theme CSS, settings and block
 * contents stay out, so the catalogue is safe to hand to an external client.
 */
final class InspectSiteStructureCapabilityAction implements CapellAgentBridgeCapabilityAction
{
    #[Override]
    public function preview(CapabilityInvocationData $invocation): CapabilityResultData
    {
        return $this->execute($invocation);
    }

    #[Override]
    public function execute(CapabilityInvocationData $invocation): CapabilityResultData
    {
        $payload = validator($invocation->payload, [
            'site' => ['sometimes', 'nullable'],
            'site_id' => ['sometimes', 'nullable', 'integer'],
        ])->validate();
        $site = resolve(AgentBridgeRecordResolver::class)->site(
            $invocation->user,
            $payload['site_id'] ?? $payload['site'] ?? null,
        );
        $siteId = AgentBridgeValue::integer($site->getKey(), 'Site key');
        $activeThemeId = is_numeric($site->theme_id) ? (int) $site->theme_id : null;

        $themes = Theme::query()->where('status', true)->ordered()->get();
        $layouts = Layout::query()
            ->enabled()
            ->where(fn (Builder $query): Builder => $query->whereNull('site_id')->orWhere('site_id', $siteId))
            ->orderByDesc('default')
            ->orderBy('order')
            ->get();
        $pageTypes = Blueprint::query()->pageType()->enabled()->orderByDesc('default')->orderBy('order')->get();
        $blocks = BlockTemplate::query()->enabled()->orderBy('name')->get();

        return new CapabilityResultData(
            ok: true,
            message: (string) __('capell-agent-bridge::admin.result_site_structure_inspected'),
            data: [
                'site' => [
                    'id' => $siteId,
                    'name' => AgentBridgeValue::string($site->name, 'Site name'),
                ],
                'themes' => $themes->map(fn (Theme $theme): array => [
                    'id' => AgentBridgeValue::integer($theme->getKey(), 'Theme key'),
                    'name' => AgentBridgeValue::string($theme->name, 'Theme name'),
                    'key' => AgentBridgeValue::string($theme->key, 'Theme machine key'),
                    'default' => (bool) $theme->default,
                    'active' => $activeThemeId !== null && $theme->getKey() === $activeThemeId,
                ])->values()->all(),
                'layouts' => $layouts->map(fn (Layout $layout): array => [
                    'id' => AgentBridgeValue::integer($layout->getKey(), 'Layout key'),
                    'name' => AgentBridgeValue::string($layout->name, 'Layout name'),
                    'key' => AgentBridgeValue::string($layout->key, 'Layout machine key'),
                    'default' => (bool) $layout->default,
                ])->values()->all(),
                'page_types' => $pageTypes->map(fn (Blueprint $pageType): array => [
                    'id' => AgentBridgeValue::integer($pageType->getKey(), 'Page type key'),
                    'name' => AgentBridgeValue::string($pageType->name, 'Page type name'),
                    'key' => AgentBridgeValue::string($pageType->key, 'Page type machine key'),
                    'default' => (bool) $pageType->default,
                ])->values()->all(),
                'blocks' => $blocks->map(fn (BlockTemplate $block): array => [
                    'id' => AgentBridgeValue::integer($block->getKey(), 'Block template key'),
                    'name' => AgentBridgeValue::string($block->name, 'Block template name'),
                    'key' => AgentBridgeValue::string($block->key, 'Block template machine key'),
                    'description' => is_string($block->description) ? $block->description : '',
                    'block_count' => is_array($block->blocks) ? count($block->blocks) : 0,
                ])->values()->all(),
            ],
        );
    }
}
