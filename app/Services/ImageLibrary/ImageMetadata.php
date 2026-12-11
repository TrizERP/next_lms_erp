<?php

namespace App\Services\ImageLibrary;

/**
 * Small pure builders for the text and tier fields of a library picture. No framework, no database, so each is a table test.
 */
final class ImageMetadata
{
    /**
     * The one block of words FULLTEXT search and (later) the embedding read.
     *
     * Everything a person or an agent might search a picture by goes in, once, in plain words: the title and descriptions,
     * the keywords and synonyms, what it depicts, the NAMES of the topics it teaches (not their ids), and the picture's
     * kind spelled out ("labelled diagram", "cartoon") - so "cartoon heart" and "heart diagram class 10" both find it.
     *
     * @param array{
     *     title?:string, caption?:?string, alt_text?:?string, teaches?:?string, long_description?:?string,
     *     keywords_en?:array, synonyms?:array, keywords_i18n?:array, depicts?:array,
     *     image_type_label?:?string, style_label?:?string, topic_names?:array
     * } $fields
     */
    public static function retrievalText(array $fields): string
    {
        $parts = [
            $fields['title'] ?? '',
            $fields['caption'] ?? '',
            $fields['alt_text'] ?? '',
            $fields['teaches'] ?? '',
            $fields['image_type_label'] ?? '',
            $fields['style_label'] ?? '',
            implode(' ', self::strings($fields['keywords_en'] ?? [])),
            implode(' ', self::strings($fields['synonyms'] ?? [])),
            implode(' ', array_map(fn ($d) => is_array($d) ? (string) ($d['label'] ?? '') : (string) $d, (array) ($fields['depicts'] ?? []))),
            implode(' ', self::strings($fields['topic_names'] ?? [])),
        ];

        // Hindi / Gujarati keywords: searchable, kept after the English so they never outrank it.
        foreach ((array) ($fields['keywords_i18n'] ?? []) as $words) {
            $parts[] = implode(' ', self::strings((array) $words));
        }

        // The long description is last and capped: it is the longest field and would otherwise drown the short, exact ones.
        $parts[] = mb_substr((string) ($fields['long_description'] ?? ''), 0, 1500);

        $text = trim(preg_replace('/[ \t]+/', ' ', implode("\n", array_filter(array_map('trim', $parts), 'strlen'))) ?? '');

        return $text;
    }

    /**
     * The credit line, ready to paste on a credits slide or video end-card: "Title" by Creator, Source, Licence.
     *
     * Creator names arrive as HTML (Wikimedia's `Artist` is an <a> tag), so tags and entities are stripped.
     */
    public static function attribution(array $p): string
    {
        $clean = fn ($v): string => trim(html_entity_decode(strip_tags((string) $v), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        $title = $clean($p['title'] ?? '');
        $creator = $clean($p['creator'] ?? '');
        $source = $clean($p['source_url'] ?? '');
        $license = $clean($p['license_code'] ?? '');

        $line = $title !== '' ? '"' . $title . '"' : 'Image';
        if ($creator !== '') {
            $line .= ' by ' . $creator;
        }
        if ($source !== '') {
            $line .= ', ' . $source;
        }
        if ($license !== '' && !in_array(mb_strtolower($license), ['own', 'own work', 'our own work'], true)) {
            $line .= ', ' . $license;
        }

        return $line . '.';
    }

    /**
     * How well a picture fills a slide or frame, from its longest edge.
     *
     * @param array{floor_px:int,hd_px:int,uhd_px:int} $cfg config('image_library.resolution')
     */
    public static function resolutionTier(int $width, int $height, bool $isVector, array $cfg): string
    {
        if ($isVector) {
            return 'vector';
        }

        $edge = max($width, $height);

        return match (true) {
            $edge < $cfg['floor_px'] => 'below_floor',
            $edge < $cfg['hd_px'] => 'standard',
            $edge < $cfg['uhd_px'] => 'hd',
            default => 'uhd',
        };
    }

    /** @return array<int,string> non-empty trimmed strings from a list that may hold anything */
    private static function strings(array $items): array
    {
        return array_values(array_filter(array_map(fn ($i) => is_scalar($i) ? trim((string) $i) : '', $items), 'strlen'));
    }
}
