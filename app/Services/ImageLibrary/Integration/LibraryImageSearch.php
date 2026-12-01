<?php

namespace App\Services\ImageLibrary\Integration;

use App\Services\ImageLibrary\ImagePresenter;
use App\Services\ImageLibrary\ImageSearchService;
use App\Services\ImageLibrary\LicenseGate;
use App\Services\StudyDeck\ImagePlanner;

/**
 * The Image Library as one more picture source for deck generation: a provider for ImagePlanner::withProviders().
 *
 * WHAT IT OFFERS. Only pictures a person has approved (status `active`), only ones whose licence allows decks, and only pictures
 * every school may see (the platform's). They are offered in the planner's own candidate shape, so they pass through exactly the
 * checks a web picture does (licence, a title that says what it shows, evidence that it matches the scene). The planner puts them
 * AHEAD of web candidates, so an approved library picture that fits is chosen over a random one that merely fits.
 *
 * OFF BY DEFAULT (`image_library.use_in_decks`). With nothing approved it would offer nothing anyway; the switch makes turning the
 * library on for decks a decision, not a side effect of deploying this code.
 *
 * LICENCE LABELS ARE TRANSLATED, NOT PASSED THROUGH. The planner recognises Openverse-style labels ("BY 4.0", "BY-SA 3.0", "CC0",
 * "PDM"); the library stores "CC BY 4.0" and "Public domain". Passed through unchanged, every library picture would be refused as
 * "licence not accepted". A label this class cannot translate cleanly is not offered at all, never guessed (a "CC BY-NC 4.0" must
 * not become "BY").
 */
final class LibraryImageSearch
{
    public function __construct(
        private readonly ImageSearchService $search,
        private readonly ImagePresenter $presenter,
    ) {
    }

    /** Whether the library is switched on as a deck source. */
    public static function enabled(): bool
    {
        return (bool) config('image_library.use_in_decks', false);
    }

    /**
     * @return array<int,array<string,mixed>> candidates in ImagePlanner's shape, best first; [] when switched off or nothing fits
     */
    public function search(string $query, int $limit = 6): array
    {
        if (!self::enabled() || trim($query) === '') {
            return [];
        }

        $tenant = (int) config('image_library.platform_tenant', 1);
        $page = $this->search->search([
            'q' => $query, 'use' => 'deck', 'status' => 'active', 'scope' => 'all', 'sort' => 'relevance', 'per_page' => max(1, min(20, $limit)),
        ], $tenant);

        $out = [];
        foreach ($this->presenter->cards($page->items(), $tenant) as $card) {
            $candidate = self::candidate($card);
            if ($candidate !== null && self::covers($query, $candidate)) {
                $out[] = $candidate;
            }
        }

        return $out;
    }

    /** Words too common to show a picture is about anything. */
    private const STOP = ['a', 'an', 'the', 'of', 'in', 'on', 'at', 'to', 'for', 'and', 'or', 'with', 'by', 'is', 'are', 'as', 'its', 'from', 'into', 'how', 'what'];

    /** Share of the asked-for words a picture's own description must contain: the same 60% the harvester asks of a Commons file. */
    private const COVERAGE = 0.6;

    /**
     * Whether a picture's own description mentions enough of what was asked for.
     *
     * The database's full-text search returns any row that shares ONE word with the query ("photosynthesis in a leaf" finds a pH
     * indicator strip because both say "leaf"), so the source applies a floor of its own instead of leaving every weak match to the
     * planner. With two real words both must appear; with three, two; with four, three.
     *
     * Words match as WHOLE words, with an optional plural: "pH" must not match "phase", nor "cat" "catalogue". Two-letter words count
     * (the "pH" in "pH scale"); the common ones in STOP do not. A query with no usable word matches nothing: the library would rather
     * offer no picture than a guess.
     *
     * @param array<string,mixed> $candidate
     */
    public static function covers(string $query, array $candidate): bool
    {
        $words = array_values(array_unique(array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($query)) ?: [],
            fn ($w) => mb_strlen($w) >= 2 && !in_array($w, self::STOP, true),
        )));
        if ($words === []) {
            return false;
        }

        $haystack = mb_strtolower(trim((string) ($candidate['title'] ?? '') . ' ' . implode(' ', (array) ($candidate['tags'] ?? []))));
        $hit = count(array_filter($words, fn ($w) => preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?:e?s)?(?![\p{L}\p{N}])/u', $haystack) === 1));

        return $hit >= (int) ceil(self::COVERAGE * count($words));
    }

    /**
     * One presented picture as a deck candidate, or null when it must not be offered.
     *
     * @param array<string,mixed> $card an ImagePresenter card
     *
     * @return array<string,mixed>|null
     */
    public static function candidate(array $card): ?array
    {
        $licence = self::plannerLicence($card['license_label'] ?? null, $card['license_tier'] ?? null);
        $url = (string) ($card['hd_url'] ?? $card['url'] ?? '');

        // Defence in depth: the search already asks for active, deck-allowed pictures; a card that says otherwise is not offered.
        if ($licence === null || $url === '' || empty($card['allow_deck']) || ($card['status'] ?? null) !== 'active') {
            return null;
        }

        // What the curators wrote about the picture is what the planner's "does it match this scene" check should read: the file
        // name alone ("Stomata 2.jpg") is a much weaker signal than the alt text and the topics it teaches.
        $tags = [];
        foreach ([$card['alt_text'] ?? null, $card['teaches'] ?? null, $card['caption'] ?? null] as $text) {
            if (is_string($text) && trim($text) !== '') {
                $tags[] = trim($text);
            }
        }
        foreach ((array) ($card['curriculum'] ?? []) as $link) {
            foreach (['topic', 'chapter'] as $key) {
                if (!empty($link[$key]) && is_string($link[$key])) {
                    $tags[] = $link[$key];
                }
            }
        }
        $title = trim((string) ($card['alt_text'] ?? '')) !== '' ? trim((string) $card['alt_text']) : trim((string) ($card['title'] ?? ''));

        return [
            'url' => $url,
            'title' => $title,
            'tags' => array_values(array_unique($tags)),
            'license' => $licence,
            'creator' => null,
            'attribution' => trim((string) ($card['attribution'] ?? '')) !== '' ? trim((string) $card['attribution']) : null,
            'provider' => 'library',
            'width' => (int) ($card['width'] ?? 0),
            'height' => (int) ($card['height'] ?? 0),
            // Lineage: which library picture this became, so a takedown can find every deck that used it.
            'library_asset_id' => (int) ($card['id'] ?? 0),
            'accuracy_status' => $card['accuracy_status'] ?? null,
        ];
    }

    /**
     * The licence label as the deck planner spells it, or null when the picture must not be offered to a deck.
     *
     * CC BY-NC, CC BY-ND, GFDL, "all rights reserved" and anything unrecognised return null.
     */
    public static function plannerLicence(?string $label, ?string $tier): ?string
    {
        if ($tier === LicenseGate::TIER_PUBLISHER) {
            return ImagePlanner::TEXTBOOK_LICENCE;
        }

        $label = trim((string) $label);
        if (preg_match('/^CC0(\s+1\.0)?$/i', $label) === 1) {
            return 'CC0';
        }
        if (preg_match('/^(public domain|pdm)(\s+mark)?(\s+1\.0)?$/i', $label) === 1) {
            return 'PDM';
        }
        if (preg_match('/^CC\s+(BY-SA|BY)(?:\s+(\d+(?:\.\d+)?))?$/i', $label, $m) === 1) {
            return strtoupper($m[1]) . (isset($m[2]) && $m[2] !== '' ? ' ' . $m[2] : '');
        }

        return null;
    }
}
