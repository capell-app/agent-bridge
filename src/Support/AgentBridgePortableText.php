<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Support;

/**
 * Turns stored page content into plain text an assistant may read: markup, scripts and
 * styles are removed, and so are admin and signed URLs, editor attributes, class names and
 * package names, which describe how the site is built rather than what it says.
 */
final class AgentBridgePortableText
{
    private const int MAX_DEPTH = 12;

    /**
     * The text of a value and everything inside it, one fragment per line. Keys that name
     * admin, editor or implementation details are skipped with their values.
     */
    public static function fromValue(mixed $value): string
    {
        $fragments = [];
        self::collect($value, $fragments, 0);

        return trim(implode("\n", array_filter($fragments)));
    }

    public static function fromString(string $value): string
    {
        $withoutExecutableMarkup = preg_replace('~<(script|style)\b[^>]*>.*?</\1>~is', '', $value);
        $text = html_entity_decode(strip_tags(is_string($withoutExecutableMarkup) ? $withoutExecutableMarkup : ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace([
            '~(?:https?://[^\s]+|/[^\s]+)\?(?:[^\s]*(?:signature|expires|token|signed)[^\s]*)~i',
            '~(?:^|\s)/(?:admin|filament|editor)(?:/[^\s]*)?~i',
            '~\b(?:data-[\w:-]+|wire:[\w.-]+|x-[\w:-]+|contenteditable|data-capell-[\w:-]+)\s*=\s*[^\s>]+~i',
            '~\b(?:[A-Z][A-Za-z0-9_]+\\\\){2,}[A-Za-z0-9_]+\b~',
            '~\b(?:capell-app|vendor|packages?)/[a-z0-9_.-]+\b~i',
        ], '', $text);
        $text = preg_replace('/\s+/u', ' ', is_string($text) ? $text : '');

        return is_string($text) ? trim($text) : '';
    }

    /**
     * A key that names admin, editor or implementation details rather than content.
     */
    public static function isInternalKey(string $key): bool
    {
        return preg_match('/(?:admin|editor|selector|attribute|permission|package|class|implementation|signed|signature|token|field[_-]?path)/i', $key) === 1;
    }

    /** @param list<string> $fragments */
    private static function collect(mixed $value, array &$fragments, int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            return;
        }

        if (is_string($value)) {
            $text = self::fromString($value);

            if ($text !== '') {
                $fragments[] = $text;
            }

            return;
        }

        if (! is_array($value)) {
            return;
        }

        foreach ($value as $key => $child) {
            if (is_string($key) && self::isInternalKey($key)) {
                continue;
            }

            self::collect($child, $fragments, $depth + 1);
        }
    }
}
