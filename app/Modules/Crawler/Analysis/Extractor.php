<?php

namespace App\Modules\Crawler\Analysis;

use DOMDocument;
use DOMXPath;
use Symfony\Component\CssSelector\CssSelectorConverter;
use Throwable;

/**
 * Custom search and extraction: the project's own rules, run on each page's HTML.
 * A rule: ['name' => 'Price', 'type' => contains|regex|css|xpath, 'value' => '…', 'output' => count|text].
 *  - contains: how many times the text appears in the page source (case-insensitive)
 *  - regex:    matches in the source (the first group when there is one)
 *  - css/xpath: matching elements' text, or how many there are
 */
final class Extractor
{
    public const MAX_VALUES = 10;
    public const MAX_LENGTH = 300;

    /** @return array<string, int|list<string>> rule name => result */
    public static function run(array $rules, string $html): array
    {
        $out = [];
        $xpath = null;
        foreach ($rules as $rule) {
            $name = (string) $rule['name'];
            try {
                $out[$name] = match ($rule['type']) {
                    'contains' => mb_substr_count(mb_strtolower($html), mb_strtolower((string) $rule['value'])),
                    'regex' => self::regex((string) $rule['value'], $html, ($rule['output'] ?? 'text') === 'count'),
                    'css', 'xpath' => self::dom($xpath ??= self::xpath($html), $rule['type'] === 'css' ? self::cssToXpath((string) $rule['value']) : (string) $rule['value'], ($rule['output'] ?? 'text') === 'count'),
                    default => null,
                };
            } catch (Throwable) {
                $out[$name] = null; // a bad rule never breaks the crawl
            }
        }

        return $out;
    }

    /** Null when the rule can run, otherwise why not (shown when saving settings). */
    public static function problem(array $rule): ?string
    {
        $value = (string) ($rule['value'] ?? '');
        try {
            return match ($rule['type'] ?? '') {
                'contains' => $value === '' ? 'Enter the text to look for.' : null,
                'regex' => @preg_match($value, '') === false ? "\"{$value}\" is not a valid regex. Write it with delimiters, e.g. /price: (\\d+)/i." : null,
                'css' => self::cssToXpath($value) ? null : 'Not a valid CSS selector.',
                'xpath' => @(new DOMXPath(new DOMDocument))->query($value) === false ? 'Not a valid XPath expression.' : null,
                default => 'Unknown rule type.',
            };
        } catch (Throwable) {
            return 'Not a valid '.strtoupper((string) $rule['type']).' selector.';
        }
    }

    private static function regex(string $pattern, string $html, bool $count): int|array
    {
        $n = preg_match_all($pattern, $html, $m);
        if ($n === false) {
            return [];
        }
        if ($count) {
            return $n;
        }
        $values = $m[1] ?? $m[0];

        return self::clean($values);
    }

    private static function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument;
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_NONET);
        libxml_clear_errors();

        return new DOMXPath($doc);
    }

    private static function dom(DOMXPath $xpath, string $query, bool $count): int|array
    {
        $nodes = $xpath->query($query);
        if ($nodes === false) {
            return $count ? 0 : [];
        }
        if ($count) {
            return $nodes->length;
        }
        $values = [];
        foreach ($nodes as $node) {
            $values[] = $node->nodeType === XML_ATTRIBUTE_NODE ? $node->nodeValue : $node->textContent;
            if (count($values) >= self::MAX_VALUES) {
                break;
            }
        }

        return self::clean($values);
    }

    private static function cssToXpath(string $css): string
    {
        // An attribute at the end (img::attr(alt)) is read like XPath's /@alt.
        $attr = null;
        if (preg_match('/::attr\(([\w:-]+)\)\s*$/', $css, $m)) {
            $attr = $m[1];
            $css = substr($css, 0, -strlen($m[0]));
        }

        return (new CssSelectorConverter)->toXPath($css).($attr ? '/@'.$attr : '');
    }

    private static function clean(array $values): array
    {
        $out = [];
        foreach ($values as $v) {
            $v = trim(preg_replace('/\s+/u', ' ', (string) $v));
            if ($v !== '') {
                $out[] = mb_substr($v, 0, self::MAX_LENGTH);
            }
            if (count($out) >= self::MAX_VALUES) {
                break;
            }
        }

        return $out;
    }
}
