<?php

namespace App\Services\ImageLibrary;

/**
 * The one place that decides whether a picture's licence lets it into the Image Library, and where it may be used.
 *
 * WHY THIS EXISTS
 * Licence rules were scattered. ImagePlanner::licenceAccepted() accepts a licence label per deck; nothing recorded the
 * answer, and a stored picture carried no licence at all. A library that decks, videos and agents all draw from needs
 * the rule written ONCE, in code that can be tested without a database, so a picture is either verified or it is not.
 *
 * WHAT IT DECIDES
 *   decision        allow | quarantine | deny
 *   tier            A (CC0 / public domain / US-government / our own work)
 *                   B (CC BY), B-SA (CC BY-SA), PUBLISHER (a publisher textbook), STOCK (Pexels / Unsplash / Pixabay),
 *                   DENIED, UNKNOWN
 *   allowed_uses    {deck, video}. CC BY-SA is deck-only: CC's own guidance says share-alike spreads only to
 *                   ADAPTATIONS, a deck that includes the picture unmodified is a collection, but whether a timed video
 *                   is an adaptation is untested, so video stays off until counsel says otherwise.
 *   credit_required the picture must be credited on the slide / in the end-card
 *   unmodified_only the picture may not be cropped, recoloured or annotated (CC BY-SA)
 *
 * QUARANTINE IS NOT DENY. A picture whose licence is unreadable, or whose licence is fine but which carries a flag a
 * human has to look at (an unverified map, an identifiable person, AI-generated), is kept out of search until a
 * reviewer decides. Deny is for what can never be listed: NonCommercial, NoDerivatives, all rights reserved, GFDL-only,
 * identifiable minors, third-party logos.
 *
 * LICENCE LABELS ARE UNTRUSTED. They come from Wikimedia's `LicenseShortName`, Openverse, NASA and hand-typed fields,
 * so the same licence arrives as "CC BY-SA 4.0", "cc-by-sa-4.0", "BY-SA 2.0" or "Attribution-ShareAlike". Labels are
 * tokenised, never substring-matched: stripos('NC') would deny the word "Licence".
 *
 * NOT LEGAL ADVICE. This encodes the working policy in docs/image-library; counsel signs it off before launch.
 */
final class LicenseGate
{
    public const ALLOW = 'allow';
    public const QUARANTINE = 'quarantine';
    public const DENY = 'deny';

    public const TIER_A = 'A';
    public const TIER_B = 'B';
    public const TIER_B_SA = 'B-SA';
    public const TIER_PUBLISHER = 'PUBLISHER';
    public const TIER_STOCK = 'STOCK';
    public const TIER_DENIED = 'DENIED';
    public const TIER_UNKNOWN = 'UNKNOWN';

    /** The label ImagePlanner::TEXTBOOK_LICENCE already uses for a picture taken from the chapter's own textbook. */
    public const PUBLISHER_TEXTBOOK_LABEL = 'Publisher textbook (permitted for this project)';

    /** Exact labels (lower case) whose terms are not Creative Commons wording. */
    private const NASA_LABEL = 'nasa media usage guidelines';
    private const OWN_LABELS = ['own', 'own work', 'our own work'];

    /** Stock sites: usable per deck, never mirrored into a browsable library (their terms ban bulk copying or require hotlinking). */
    private const STOCK_LABELS = ['pexels license', 'unsplash license', 'pixabay license', 'pixabay content license'];

    /** Best first: when a label offers several licences ("GFDL / CC BY-SA 3.0") the most permissive allowed one wins. */
    private const TIER_RANK = [
        self::TIER_A => 0,
        self::TIER_B => 1,
        self::TIER_B_SA => 2,
        self::TIER_PUBLISHER => 3,
    ];

    /** Flags that make a picture unlistable whatever its licence. */
    private const DENY_FLAGS = [
        'minor_person' => 'shows an identifiable child',
        'brand_logo' => 'carries a third-party logo or trademark',
        'copyright_mark' => 'carries a copyright mark or watermark',
    ];

    /** Flags that make a picture wait for a human whatever its licence. */
    private const REVIEW_FLAGS = [
        'identifiable_person' => 'shows an identifiable person',
        'ai_generated' => 'is AI-generated',
    ];

    public function __construct(private readonly bool $includePublisherTextbook = true)
    {
    }

    /**
     * @param array{
     *     image_type?: string,
     *     map_boundary_verified?: bool,
     *     minor_person?: bool,
     *     brand_logo?: bool,
     *     copyright_mark?: bool,
     *     identifiable_person?: bool,
     *     ai_generated?: bool
     * } $context what is known about the picture besides its licence
     *
     * @return array{decision:string,tier:string,allowed_uses:array{deck:bool,video:bool},credit_required:bool,unmodified_only:bool,reason:string}
     */
    public function evaluate(string $license, array $context = []): array
    {
        $verdict = $this->classify($license);

        // A licence that can never be listed is final: a flag cannot make it listable.
        if ($verdict['decision'] !== self::ALLOW) {
            return $verdict;
        }

        foreach (self::DENY_FLAGS as $flag => $why) {
            if (!empty($context[$flag])) {
                return $this->result(self::DENY, self::TIER_DENIED, "picture {$why}");
            }
        }

        foreach (self::REVIEW_FLAGS as $flag => $why) {
            if (!empty($context[$flag])) {
                return $this->withDecision($verdict, self::QUARANTINE, "licence is fine but the picture {$why}: a reviewer must decide");
            }
        }

        // Survey of India: a map showing India's external boundary must be verified before it is listed.
        if (($context['image_type'] ?? null) === 'map' && empty($context['map_boundary_verified'])) {
            return $this->withDecision($verdict, self::QUARANTINE, 'map: India\'s external boundary must be verified against Survey of India');
        }

        return $verdict;
    }

    /** Licence only, no context. */
    private function classify(string $license): array
    {
        $label = trim(preg_replace('/\s+/', ' ', $license) ?? '');
        $lower = mb_strtolower($label);

        if ($lower === '') {
            return $this->result(self::QUARANTINE, self::TIER_UNKNOWN, 'no licence recorded');
        }

        if ($lower === mb_strtolower(self::PUBLISHER_TEXTBOOK_LABEL)) {
            if (!$this->includePublisherTextbook) {
                return $this->result(self::DENY, self::TIER_PUBLISHER, 'publisher-textbook pictures are switched off (image_library.include_publisher_textbook)');
            }

            // Deck only: the product decision covered the library and decks, not video.
            return $this->result(self::ALLOW, self::TIER_PUBLISHER, 'publisher textbook picture, included by product decision', deck: true, video: false, credit: true);
        }

        if (in_array($lower, self::STOCK_LABELS, true)) {
            return $this->result(self::DENY, self::TIER_STOCK, 'stock-site licence: usable per deck, never mirrored into the library');
        }

        // "GFDL / CC BY-SA 3.0" and "CC BY-NC 2.0 / CC BY 2.0" offer a choice: take the best licence that is allowed.
        $best = null;
        $firstDenial = null;
        foreach (preg_split('/\s*(?:[,;\/]|\bor\b)\s*/i', $label) ?: [$label] as $alternative) {
            $one = $this->classifyOne(trim($alternative));
            if ($one['decision'] === self::ALLOW) {
                if ($best === null || self::TIER_RANK[$one['tier']] < self::TIER_RANK[$best['tier']]) {
                    $best = $one;
                }
            } else {
                $firstDenial ??= $one;
            }
        }

        return $best ?? $firstDenial ?? $this->result(self::QUARANTINE, self::TIER_UNKNOWN, 'licence not recognised: ' . $label);
    }

    private function classifyOne(string $label): array
    {
        $lower = mb_strtolower($label);

        if ($lower === self::NASA_LABEL) {
            return $this->result(self::ALLOW, self::TIER_A, 'US-government work (NASA); logos, insignia, third-party items and identifiable people excluded', deck: true, video: true, credit: true);
        }
        if (in_array($lower, self::OWN_LABELS, true)) {
            return $this->result(self::ALLOW, self::TIER_A, 'our own work', deck: true, video: true, credit: false);
        }

        // Not a bare "copyright": Flickr Commons' "No known copyright restrictions" is an unverified claim (quarantine), not a reservation.
        if (preg_match('/all rights reserved|©|\(c\)\s/iu', $label)) {
            return $this->result(self::DENY, self::TIER_DENIED, 'all rights reserved');
        }

        $tokens = preg_split('/[^a-z0-9]+/', $lower, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $has = fn (string $t): bool => in_array($t, $tokens, true);

        // Long-hand names that Openverse and older Wikimedia labels use.
        $joined = ' ' . implode(' ', $tokens) . ' ';
        $nonCommercial = $has('nc') || str_contains($joined, ' noncommercial ') || str_contains($joined, ' non commercial ');
        $noDerivs = $has('nd') || str_contains($joined, ' noderivs ') || str_contains($joined, ' noderivatives ') || str_contains($joined, ' no derivatives ');
        if ($nonCommercial || $noDerivs) {
            return $this->result(self::DENY, self::TIER_DENIED, $nonCommercial ? 'NonCommercial licence' : 'NoDerivatives licence');
        }

        if ($has('cc0') || $has('pdm') || $has('pd') || str_contains($joined, ' public domain ') || str_contains($joined, ' publicdomain ')) {
            return $this->result(self::ALLOW, self::TIER_A, 'public domain / CC0', deck: true, video: true, credit: false);
        }

        $by = $has('by') || str_contains($joined, ' attribution ');
        $sa = $has('sa') || str_contains($joined, ' sharealike ') || str_contains($joined, ' share alike ');
        if ($by && $sa) {
            return $this->result(self::ALLOW, self::TIER_B_SA, 'CC BY-SA: decks only, unmodified', deck: true, video: false, credit: true, unmodified: true);
        }
        if ($by) {
            return $this->result(self::ALLOW, self::TIER_B, 'CC BY', deck: true, video: true, credit: true);
        }

        if ($has('gfdl')) {
            return $this->result(self::DENY, self::TIER_DENIED, 'GFDL on its own is not accepted for pictures');
        }

        return $this->result(self::QUARANTINE, self::TIER_UNKNOWN, 'licence not recognised: ' . $label);
    }

    private function withDecision(array $verdict, string $decision, string $reason): array
    {
        $verdict['decision'] = $decision;
        $verdict['reason'] = $reason;

        return $verdict;
    }

    private function result(string $decision, string $tier, string $reason, bool $deck = false, bool $video = false, bool $credit = false, bool $unmodified = false): array
    {
        return [
            'decision' => $decision,
            'tier' => $tier,
            'allowed_uses' => ['deck' => $deck, 'video' => $video],
            'credit_required' => $credit,
            'unmodified_only' => $unmodified,
            'reason' => $reason,
        ];
    }
}
