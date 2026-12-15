<?php

namespace Tests\Unit;

use App\Services\ImageLibrary\Review\AiReviewPolicy as P;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The rules for turning two AI reviews into an approve / reject / hold. Pure: no database. */
class ImageLibraryAiReviewPolicyTest extends TestCase
{
    private function a(array $o = []): array
    {
        return $o + ['grade' => 3, 'reasons' => [], 'image_type' => 'photograph', 'watermark' => 'none', 'text_bleed' => false, 'people' => 'none', 'logo' => false];
    }

    private function b(array $o = []): array
    {
        return $o + ['grade' => 3, 'reasons' => [], 'watermark' => 'none', 'text_bleed' => false, 'people' => 'none', 'logo' => false, 'alt_text_ok' => true, 'alt_text_fix' => null];
    }

    public function test_two_passing_reviews_approve_with_a_confidence_from_both_grades(): void
    {
        $r = P::decide($this->a(['grade' => 3]), $this->b(['grade' => 2]));

        $this->assertSame(P::APPROVE, $r['action']);
        $this->assertSame(0.833, $r['confidence']);
    }

    public function test_the_first_reviewers_rejection_stands_without_a_second_look(): void
    {
        $r = P::decide($this->a(['grade' => 1, 'reasons' => ['ADJACENT_ONLY']]), null);

        $this->assertSame(P::REJECT, $r['action']);
        $this->assertContains('ADJACENT_ONLY', $r['reasons']);
    }

    public function test_a_pass_with_no_second_review_is_not_approved(): void
    {
        $this->assertSame(P::NEEDS_SECOND, P::decide($this->a(), null)['action']);
    }

    public function test_no_review_at_all_is_incomplete(): void
    {
        $this->assertSame(P::INCOMPLETE, P::decide(null, $this->b())['action']);
    }

    public function test_a_disagreeing_second_reviewer_rejects_it(): void
    {
        $r = P::decide($this->a(['grade' => 3]), $this->b(['grade' => 1, 'reasons' => ['WRONG_CONCEPT']]));

        $this->assertSame(P::REJECT, $r['action'], 'Disagreement is rejected, not left waiting for a person nobody has.');
        $this->assertContains('WRONG_CONCEPT', $r['reasons']);
    }

    #[DataProvider('defects')]
    public function test_a_defect_reported_by_either_reviewer_blocks_approval(array $override, string $who): void
    {
        $a = $who === 'a' ? $this->a($override) : $this->a();
        $b = $who === 'b' ? $this->b($override) : $this->b();

        $this->assertSame(P::REJECT, P::decide($a, $b)['action']);
    }

    public static function defects(): array
    {
        return [
            'visible watermark (A)' => [['watermark' => 'visible'], 'a'],
            'visible watermark (B)' => [['watermark' => 'visible'], 'b'],
            'text bleed (A)' => [['text_bleed' => true], 'a'],
            'text bleed (B)' => [['text_bleed' => true], 'b'],
            'a possible minor (A)' => [['people' => 'minor_or_unclear'], 'a'],
            'a possible minor (B)' => [['people' => 'minor_or_unclear'], 'b'],
            'a logo (A)' => [['logo' => true], 'a'],
            'a logo (B)' => [['logo' => true], 'b'],
        ];
    }

    public function test_a_drawn_figure_that_might_be_a_child_is_not_a_privacy_problem(): void
    {
        // A silhouette in a textbook diagram is not an identifiable minor. The first run rejected nine good diagrams for this.
        foreach (['illustration', 'labelled_diagram', 'geometric_figure', 'chart_graph'] as $kind) {
            $r = P::decide($this->a(['image_type' => $kind, 'people' => 'minor_or_unclear']), $this->b(['people' => 'minor_or_unclear']));

            $this->assertSame(P::APPROVE, $r['action'], $kind);
        }
    }

    public function test_a_photograph_of_a_possible_minor_is_still_refused(): void
    {
        $this->assertSame(P::REJECT, P::decide($this->a(['image_type' => 'photograph', 'people' => 'minor_or_unclear']), $this->b())['action']);
        $this->assertSame(P::REJECT, P::decide($this->a(['image_type' => 'scientific_image']), $this->b(['people' => 'minor_or_unclear']))['action'], 'B\'s report counts, judged by A\'s kind.');
    }

    public function test_a_faint_watermark_and_an_adult_are_acceptable(): void
    {
        $r = P::decide($this->a(['watermark' => 'faint', 'people' => 'adult']), $this->b(['watermark' => 'faint', 'people' => 'adult']));

        $this->assertSame(P::APPROVE, $r['action']);
    }

    public function test_a_map_is_held_for_a_person_even_when_both_reviewers_love_it(): void
    {
        $this->assertSame(P::HOLD, P::decide($this->a(['image_type' => 'map']), $this->b())['action']);
        $this->assertSame(P::HOLD, P::decide($this->a(['image_type' => 'map']), null)['action'], 'Held before a second review is even spent on it.');
    }

    public function test_a_bad_map_is_still_rejected(): void
    {
        $this->assertSame(P::REJECT, P::decide($this->a(['image_type' => 'map', 'grade' => 0]), null)['action']);
        $this->assertSame(P::REJECT, P::decide($this->a(['image_type' => 'map', 'watermark' => 'visible']), null)['action']);
    }

    public function test_an_alt_text_the_second_reviewer_rejects_without_a_fix_holds_it(): void
    {
        $this->assertSame(P::HOLD, P::decide($this->a(), $this->b(['alt_text_ok' => false, 'alt_text_fix' => '  ']))['action']);
        $this->assertSame(P::APPROVE, P::decide($this->a(), $this->b(['alt_text_ok' => false, 'alt_text_fix' => 'A corrected description.']))['action'], 'A correction is enough.');
    }

    public function test_a_missing_or_garbled_grade_counts_as_zero_and_never_passes(): void
    {
        $this->assertSame(P::REJECT, P::decide(['reasons' => []], null)['action']);
        $this->assertSame(P::REJECT, P::decide(['grade' => 'high'], null)['action']);
        $this->assertSame(P::REJECT, P::decide($this->a(['grade' => -3]), null)['action']);
        $this->assertSame(P::APPROVE, P::decide($this->a(['grade' => 99]), $this->b(['grade' => 99]))['action'], 'Out-of-range grades are clamped, not trusted beyond 3.');
    }

    public function test_grade_two_is_the_pass_line_for_both_reviewers(): void
    {
        $this->assertSame(P::APPROVE, P::decide($this->a(['grade' => 2]), $this->b(['grade' => 2]))['action']);
        $this->assertSame(P::REJECT, P::decide($this->a(['grade' => 2]), $this->b(['grade' => 1]))['action']);
        $this->assertSame(P::REJECT, P::decide($this->a(['grade' => 1]), $this->b(['grade' => 3]))['action']);
    }
}
