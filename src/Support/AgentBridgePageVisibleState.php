<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Support;

use Capell\Core\Actions\Properties\ResolveAgentPropertyDefinitionsAction;
use Capell\Core\Data\Properties\EffectivePropertyDefinitionData;
use Capell\Core\Enums\PropertyType;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use JsonException;

/**
 * The parts of a saved page version an assistant may read: the page name, each
 * translation's title, slug and content, the page's public URL paths, and the values of
 * properties that are visible to assistants. Everything else in the saved state, such as
 * editor notes, redirect targets, layout settings and hidden properties, is left out, so
 * a field Core adds to the saved state later stays hidden until it is listed here.
 */
final readonly class AgentBridgePageVisibleState
{
    /**
     * @param  array<int, EffectivePropertyDefinitionData>  $definitions  Agent-visible definitions by ID.
     * @param  array<int, string>  $languageCodes  Language codes by language ID.
     * @param  array<int, int>  $translationLanguages  Language IDs by translation ID.
     */
    private function __construct(
        private array $definitions,
        private array $languageCodes,
        private array $translationLanguages,
    ) {}

    public static function for(Page $page): self
    {
        $definitions = [];

        foreach (ResolveAgentPropertyDefinitionsAction::run($page) as $definition) {
            if ($definition->agentVisible) {
                $definitions[$definition->definitionId] = $definition;
            }
        }

        /** @var array<int, string> $languageCodes */
        $languageCodes = Language::query()->pluck('code', 'id')->all();

        /** @var array<int, int> $translationLanguages */
        $translationLanguages = $page->translations()
            ->withTrashed()
            ->pluck('language_id', 'id')
            ->all();

        return new self($definitions, $languageCodes, $translationLanguages);
    }

    /**
     * The readable fields of one saved state, by path, such as translations.en.title.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, array{label: string, value: string|int|float|bool|null}>
     */
    public function fields(array $state): array
    {
        $fields = [];
        $attributes = is_array($state['attributes'] ?? null) ? $state['attributes'] : [];

        if (array_key_exists('name', $attributes)) {
            $fields['name'] = $this->field(__('capell-agent-bridge::admin.page_history_field_name'), $this->text($attributes['name']));
        }

        foreach ($this->rows($state['translations'] ?? null) as $translation) {
            $language = $this->language($translation['language_id'] ?? null);
            $meta = is_array($translation['meta'] ?? null) ? $translation['meta'] : [];

            $fields['translations.' . $language . '.title'] = $this->field(__('capell-agent-bridge::admin.page_history_field_title', ['language' => $language]), $this->text($translation['title'] ?? null));
            $fields['translations.' . $language . '.slug'] = $this->field(__('capell-agent-bridge::admin.page_history_field_slug', ['language' => $language]), $this->text($meta['slug'] ?? null));
            $fields['translations.' . $language . '.content'] = $this->field(__('capell-agent-bridge::admin.page_history_field_content', ['language' => $language]), $this->content($translation['content'] ?? null));
        }

        foreach ($this->publicUrls($state['pageUrls'] ?? null) as $language => $urls) {
            $fields['urls.' . $language] = $this->field(__('capell-agent-bridge::admin.page_history_field_urls', ['language' => $language]), implode("\n", $urls));
        }

        foreach ($this->rows($state['propertyValues'] ?? null) as $value) {
            $definition = $this->definitions[$this->integer($value['property_definition_id'] ?? null) ?? 0] ?? null;

            // A value is readable only when its property is visible to assistants now.
            if (! $definition instanceof EffectivePropertyDefinitionData) {
                continue;
            }

            $path = 'properties.' . $definition->qualifiedKey();
            $translationId = $this->integer($value['translation_id'] ?? null);

            if ($translationId !== null) {
                $path .= '.' . $this->language($this->translationLanguages[$translationId] ?? null);
            }

            if ($definition->multiple) {
                $path .= '.' . ($this->integer($value['position'] ?? null) ?? 0);
            }

            $label = __('capell-agent-bridge::admin.page_history_field_property', ['property' => $definition->qualifiedKey()]);
            $fields[$path] = $this->field($label, $this->propertyValue($definition, $value));

            foreach (['currency', 'unit'] as $qualifier) {
                if (is_string($value[$qualifier] ?? null)) {
                    $fields[$path . '.' . $qualifier] = $this->field($label, $this->text($value[$qualifier]));
                }
            }
        }

        return $fields;
    }

    /**
     * The URLs a public visitor can open, by language: enabled and not redirects.
     *
     * @return array<string, list<string>>
     */
    public function publicUrls(mixed $pageUrls): array
    {
        $urls = [];

        foreach ($this->rows($pageUrls) as $pageUrl) {
            $url = $pageUrl['url'] ?? null;

            if (! is_string($url) || $url === '' || ($pageUrl['status'] ?? false) !== true || ($pageUrl['type'] ?? null) === UrlTypeEnum::Redirect->value) {
                continue;
            }

            $urls[$this->language($pageUrl['language_id'] ?? null)][] = $url;
        }

        foreach ($urls as $language => $list) {
            $list = array_values(array_unique($list));
            sort($list);
            $urls[$language] = $list;
        }

        ksort($urls);

        return $urls;
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function propertyValue(EffectivePropertyDefinitionData $definition, array $value): string|int|float|bool|null
    {
        $type = $definition->type;

        return match (true) {
            $type->isReference() => $this->integer(match ($type) {
                PropertyType::TermReference => $value['term_id'] ?? null,
                PropertyType::Media => $value['media_id'] ?? null,
                default => $value['referenced_page_id'] ?? null,
            }),
            $type->isNumeric() => is_numeric($value['value_number'] ?? null) ? (float) $value['value_number'] : null,
            $type->isBoolean() => is_bool($value['value_boolean'] ?? null) ? $value['value_boolean'] : null,
            $type->isTemporal() => is_string($value['value_datetime'] ?? null) ? $value['value_datetime'] : null,
            default => $this->text($value['value_text'] ?? null),
        };
    }

    /**
     * @return array{label: string, value: string|int|float|bool|null}
     */
    private function field(mixed $label, string|int|float|bool|null $value): array
    {
        return ['label' => is_string($label) ? $label : '', 'value' => $value];
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) ? AgentBridgePortableText::fromString($value) : null;
    }

    /**
     * Saved content is HTML, or blocks stored as JSON; both are reduced to plain text.
     */
    private function content(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        try {
            $decoded = json_decode($value, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return AgentBridgePortableText::fromString($value);
        }

        return match (true) {
            is_array($decoded) => AgentBridgePortableText::fromValue($decoded),
            is_string($decoded) => AgentBridgePortableText::fromString($decoded),
            default => AgentBridgePortableText::fromString($value),
        };
    }

    private function language(mixed $languageId): string
    {
        $id = $this->integer($languageId);

        if ($id === null) {
            return 'default';
        }

        return $this->languageCodes[$id] ?? (string) $id;
    }

    private function integer(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }

        $records = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $record = [];

            foreach ($row as $key => $value) {
                if (is_string($key)) {
                    $record[$key] = $value;
                }
            }

            $records[] = $record;
        }

        return $records;
    }
}
