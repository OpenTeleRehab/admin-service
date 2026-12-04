<?php

namespace App\Helpers;

use HTMLPurifier;
use HTMLPurifier_Config;
use Illuminate\Support\Facades\Cache;

/**
 * Sanitizes rich text (TinyMCE) HTML so it can be stored and rendered safely.
 *
 * Removes scripts, event handler attributes (onclick, onerror, ...), javascript: URLs
 * and any element/attribute that is not on HTMLPurifier's safe allow-list, while keeping
 * the formatting TinyMCE produces (headings, lists, tables, images, links, inline styles).
 *
 * @package App\Helpers
 */
class HtmlSanitizer
{
    /**
     * Bump when the HTML definition below changes so the serialized cache is rebuilt.
     */
    private const DEFINITION_REV = 3;

    /**
     * How long rendered (read-time) sanitization results are cached, in seconds.
     */
    private const CACHE_TTL = 86400;

    private static ?HTMLPurifier $purifier = null;

    /**
     * @param string|null $html
     *
     * @return string|null
     */
    public static function clean(?string $html): ?string
    {
        if ($html === null || $html === '') {
            return $html;
        }

        return self::purifier()->purify($html);
    }

    /**
     * Same as clean(), but caches the result by content hash. Meant for read paths
     * (e.g. Blade views) that would otherwise re-purify the same HTML on every request.
     *
     * @param string|null $html
     *
     * @return string|null
     */
    public static function cleanCached(?string $html): ?string
    {
        if ($html === null || $html === '') {
            return $html;
        }

        $key = 'html-sanitizer:' . self::DEFINITION_REV . ':' . sha1($html);

        return Cache::remember($key, self::CACHE_TTL, fn () => self::clean($html));
    }

    /**
     * Sanitize every string value of a translations array (locale => html).
     *
     * @param array $translations
     *
     * @return array
     */
    public static function cleanTranslations(array $translations): array
    {
        return array_map(
            fn ($value) => is_string($value) ? self::clean($value) : $value,
            $translations
        );
    }

    /**
     * @return \HTMLPurifier
     */
    private static function purifier(): HTMLPurifier
    {
        if (self::$purifier) {
            return self::$purifier;
        }

        $cachePath = storage_path('framework/cache/htmlpurifier');
        if (!is_dir($cachePath)) {
            @mkdir($cachePath, 0755, true);
        }

        $config = HTMLPurifier_Config::createDefault();
        $config->set('Cache.SerializerPath', $cachePath);
        $config->set('Core.Encoding', 'UTF-8');
        $config->set('URI.AllowedSchemes', [
            'http' => true,
            'https' => true,
            'mailto' => true,
            'tel' => true,
            // HTMLPurifier only accepts image/png, image/gif and image/jpeg data URIs.
            'data' => true,
        ]);
        $config->set('Attr.AllowedFrameTargets', ['_blank', '_self']);
        $config->set('HTML.TargetNoopener', true);
        $config->set('HTML.TargetNoreferrer', true);
        // Allow embedded videos from trusted providers (TinyMCE media plugin).
        $config->set('HTML.SafeIframe', true);
        $config->set('URI.SafeIframeRegexp', '%^https://(www\.youtube(-nocookie)?\.com/embed/|player\.vimeo\.com/video/)%');
        // Allow `display` (an HTMLPurifier "tricky" property, limited to an enum of values):
        // TinyMCE centers images with `display: block; margin-left: auto; margin-right: auto`.
        $config->set('CSS.AllowTricky', true);
        $config->set('HTML.DefinitionID', 'tinymce-content');
        $config->set('HTML.DefinitionRev', self::DEFINITION_REV);

        if ($def = $config->maybeGetRawHTMLDefinition()) {
            // HTML5 elements TinyMCE emits for captioned images.
            $def->addElement('figure', 'Block', 'Optional: (figcaption, Flow) | (Flow, figcaption) | Flow', 'Common');
            $def->addElement('figcaption', 'Inline', 'Flow', 'Common');
            $def->addAttribute('iframe', 'allowfullscreen', 'Bool');

            // HTML5 media TinyMCE's media plugin emits for direct video/audio URLs.
            // src/poster are URI attributes, so they are limited to URI.AllowedSchemes.
            $mediaAttributes = [
                'src' => 'URI',
                'controls' => 'Bool',
                'loop' => 'Bool',
                'muted' => 'Bool',
                'preload' => 'Enum#auto,metadata,none',
            ];
            $def->addElement('video', 'Block', 'Optional: (source, Flow) | (Flow, source) | Flow', 'Common', $mediaAttributes + [
                'poster' => 'URI',
                'width' => 'Length',
                'height' => 'Length',
            ]);
            $def->addElement('audio', 'Block', 'Optional: (source, Flow) | (Flow, source) | Flow', 'Common', $mediaAttributes);
            $def->addElement('source', 'Block', 'Empty', 'Common', [
                'src*' => 'URI',
                'type' => 'Text',
            ]);
        }

        return self::$purifier = new HTMLPurifier($config);
    }
}
