<?php

namespace Tests\Unit;

use App\Services\ImageLibrary\LicenseGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Image Library's licence policy, as a table. Plain PHPUnit TestCase on purpose: phpunit.xml points at the live
 * shared database, and LicenseGate needs neither the framework nor a connection, so nothing here may boot the app.
 */
class ImageLibraryLicenseGateTest extends TestCase
{
    /** @return array<string,array{0:string,1:string,2:string,3:bool,4:bool}> */
    public static function licences(): array
    {
        $A = LicenseGate::TIER_A;
        $B = LicenseGate::TIER_B;
        $SA = LicenseGate::TIER_B_SA;
        $deny = LicenseGate::TIER_DENIED;

        // label => [label, decision, tier, deck, video]
        return [
            'CC0'                      => ['CC0 1.0', LicenseGate::ALLOW, $A, true, true],
            'CC0 universal'            => ['CC0 1.0 Universal', LicenseGate::ALLOW, $A, true, true],
            'public domain'            => ['Public domain', LicenseGate::ALLOW, $A, true, true],
            'public domain mark'       => ['Public Domain Mark 1.0', LicenseGate::ALLOW, $A, true, true],
            'PDM'                      => ['PDM', LicenseGate::ALLOW, $A, true, true],
            'PD US gov'                => ['PD-USGov-NASA', LicenseGate::ALLOW, $A, true, true],
            'NASA'                     => ['NASA media usage guidelines', LicenseGate::ALLOW, $A, true, true],
            'own work'                 => ['own work', LicenseGate::ALLOW, $A, true, true],
            'CC BY'                    => ['CC BY 4.0', LicenseGate::ALLOW, $B, true, true],
            'cc-by slug'               => ['cc-by-2.0', LicenseGate::ALLOW, $B, true, true],
            'openverse BY'             => ['BY 3.0', LicenseGate::ALLOW, $B, true, true],
            'long-hand attribution'    => ['Creative Commons Attribution 4.0 International', LicenseGate::ALLOW, $B, true, true],
            'CC BY-SA decks only'      => ['CC BY-SA 4.0', LicenseGate::ALLOW, $SA, true, false],
            'openverse BY-SA'          => ['BY-SA 2.0', LicenseGate::ALLOW, $SA, true, false],
            'long-hand share-alike'    => ['Attribution-ShareAlike 3.0 Unported', LicenseGate::ALLOW, $SA, true, false],
            'NC'                       => ['CC BY-NC 2.0', LicenseGate::DENY, $deny, false, false],
            'NC-SA'                    => ['CC BY-NC-SA 4.0', LicenseGate::DENY, $deny, false, false],
            'ND'                       => ['CC BY-ND 4.0', LicenseGate::DENY, $deny, false, false],
            'long-hand noncommercial'  => ['Attribution-NonCommercial 4.0', LicenseGate::DENY, $deny, false, false],
            'GFDL alone'               => ['GFDL', LicenseGate::DENY, $deny, false, false],
            'all rights reserved'      => ['All rights reserved', LicenseGate::DENY, $deny, false, false],
            'copyright sign'           => ['© Some Publisher', LicenseGate::DENY, $deny, false, false],
        ];
    }

    #[DataProvider('licences')]
    public function test_licence_table(string $label, string $decision, string $tier, bool $deck, bool $video): void
    {
        $r = (new LicenseGate())->evaluate($label);

        $this->assertSame($decision, $r['decision'], "$label: {$r['reason']}");
        $this->assertSame($tier, $r['tier'], $label);
        $this->assertSame($deck, $r['allowed_uses']['deck'], "$label deck");
        $this->assertSame($video, $r['allowed_uses']['video'], "$label video");
    }

    public function test_share_alike_is_unmodified_and_credited_and_cc_by_is_credited(): void
    {
        $sa = (new LicenseGate())->evaluate('CC BY-SA 4.0');
        $this->assertTrue($sa['unmodified_only']);
        $this->assertTrue($sa['credit_required']);

        $by = (new LicenseGate())->evaluate('CC BY 4.0');
        $this->assertFalse($by['unmodified_only']);
        $this->assertTrue($by['credit_required']);

        $this->assertFalse((new LicenseGate())->evaluate('CC0 1.0')['credit_required']);
    }

    /** The substring trap: ImagePlanner's stripos('NC') would have refused any label containing the word "licence". */
    public function test_words_that_contain_nc_or_nd_are_not_mistaken_for_noncommercial(): void
    {
        $r = (new LicenseGate())->evaluate('CC BY 4.0 International licence Sunday upload second edition');

        $this->assertSame(LicenseGate::ALLOW, $r['decision']);
        $this->assertSame(LicenseGate::TIER_B, $r['tier']);
    }

    public function test_a_choice_of_licences_takes_the_best_allowed_one(): void
    {
        // Wikimedia dual licences: one allowed alternative is enough, and the better tier wins.
        $this->assertSame(LicenseGate::TIER_B_SA, (new LicenseGate())->evaluate('GFDL, CC BY-SA 3.0')['tier']);
        $this->assertSame(LicenseGate::TIER_B, (new LicenseGate())->evaluate('CC BY-NC 2.0 / CC BY 2.0')['tier']);
        $this->assertSame(LicenseGate::TIER_B, (new LicenseGate())->evaluate('CC BY-SA 3.0 or CC BY 3.0')['tier']);
        $this->assertSame(LicenseGate::TIER_A, (new LicenseGate())->evaluate('CC BY 4.0, CC0 1.0')['tier']);

        // Every alternative refused: still refused.
        $this->assertSame(LicenseGate::DENY, (new LicenseGate())->evaluate('CC BY-NC 2.0 / CC BY-ND 2.0')['decision']);
    }

    #[DataProvider('unreadable')]
    public function test_an_unreadable_licence_is_quarantined_not_allowed(string $label): void
    {
        $r = (new LicenseGate())->evaluate($label);

        $this->assertSame(LicenseGate::QUARANTINE, $r['decision']);
        $this->assertFalse($r['allowed_uses']['deck']);
        $this->assertFalse($r['allowed_uses']['video']);
    }

    /** @return array<string,array{0:string}> */
    public static function unreadable(): array
    {
        return [
            'empty'                        => [''],
            'whitespace'                   => ["  \n "],
            'free text'                    => ['Custom permission from the author'],
            'flickr commons'               => ['No known copyright restrictions'],
        ];
    }

    #[DataProvider('stock')]
    public function test_stock_site_licences_are_never_mirrored_into_the_library(string $label): void
    {
        $r = (new LicenseGate())->evaluate($label);

        $this->assertSame(LicenseGate::DENY, $r['decision']);
        $this->assertSame(LicenseGate::TIER_STOCK, $r['tier']);
    }

    /** @return array<string,array{0:string}> */
    public static function stock(): array
    {
        return ['pexels' => ['Pexels License'], 'unsplash' => ['Unsplash License'], 'pixabay' => ['Pixabay Content License']];
    }

    public function test_publisher_textbook_pictures_are_deck_only_and_switchable(): void
    {
        $on = (new LicenseGate(includePublisherTextbook: true))->evaluate(LicenseGate::PUBLISHER_TEXTBOOK_LABEL);
        $this->assertSame(LicenseGate::ALLOW, $on['decision']);
        $this->assertSame(LicenseGate::TIER_PUBLISHER, $on['tier']);
        $this->assertTrue($on['allowed_uses']['deck']);
        $this->assertFalse($on['allowed_uses']['video']);
        $this->assertTrue($on['credit_required']);

        $off = (new LicenseGate(includePublisherTextbook: false))->evaluate(LicenseGate::PUBLISHER_TEXTBOOK_LABEL);
        $this->assertSame(LicenseGate::DENY, $off['decision']);
        $this->assertFalse($off['allowed_uses']['deck']);
    }

    #[DataProvider('denyingFlags')]
    public function test_a_flag_can_deny_a_picture_whatever_its_licence(string $flag): void
    {
        $r = (new LicenseGate())->evaluate('CC0 1.0', [$flag => true]);

        $this->assertSame(LicenseGate::DENY, $r['decision']);
        $this->assertFalse($r['allowed_uses']['deck']);
    }

    /** @return array<string,array{0:string}> */
    public static function denyingFlags(): array
    {
        return ['minor' => ['minor_person'], 'logo' => ['brand_logo'], 'watermark' => ['copyright_mark']];
    }

    #[DataProvider('reviewFlags')]
    public function test_a_flag_can_hold_a_picture_for_review_without_denying_it(string $flag): void
    {
        $r = (new LicenseGate())->evaluate('CC BY 4.0', [$flag => true]);

        $this->assertSame(LicenseGate::QUARANTINE, $r['decision']);
        // The tier survives, so the reviewer can see what the picture would be once cleared.
        $this->assertSame(LicenseGate::TIER_B, $r['tier']);
    }

    /** @return array<string,array{0:string}> */
    public static function reviewFlags(): array
    {
        return ['person' => ['identifiable_person'], 'ai' => ['ai_generated']];
    }

    public function test_a_map_waits_for_the_india_boundary_check(): void
    {
        $gate = new LicenseGate();

        $this->assertSame(LicenseGate::QUARANTINE, $gate->evaluate('CC BY-SA 4.0', ['image_type' => 'map'])['decision']);
        $this->assertSame(LicenseGate::ALLOW, $gate->evaluate('CC BY-SA 4.0', ['image_type' => 'map', 'map_boundary_verified' => true])['decision']);
        // Only maps are held: a diagram is not.
        $this->assertSame(LicenseGate::ALLOW, $gate->evaluate('CC BY-SA 4.0', ['image_type' => 'labelled_diagram'])['decision']);
    }

    public function test_a_flag_cannot_rescue_a_refused_licence(): void
    {
        $r = (new LicenseGate())->evaluate('CC BY-NC 4.0', ['map_boundary_verified' => true, 'image_type' => 'map']);

        $this->assertSame(LicenseGate::DENY, $r['decision']);
    }

    public function test_every_decision_carries_a_reason(): void
    {
        foreach (['CC0 1.0', 'CC BY-NC 2.0', '', 'Pexels License'] as $label) {
            $this->assertNotSame('', (new LicenseGate())->evaluate($label)['reason'], $label);
        }
    }
}
