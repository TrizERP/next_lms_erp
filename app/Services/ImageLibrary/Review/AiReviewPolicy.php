<?php

namespace App\Services\ImageLibrary\Review;

/**
 * What to do with a picture, given two independent AI reviews of it. Pure rules, so they can be read and tested.
 *
 * WHY THESE RULES. There are no teachers and no paid key, so AI reviewers decide, and the evaluation (docs/image-library/eval/
 * DECISION.md) measured that a single AI judge lets a wrong picture through roughly one time in three. So:
 *   - a picture is approved only when TWO reviewers, who each looked at it, both grade it 2 or 3;
 *   - the first reviewer's rejection stands (a missed good picture costs far less than a wrong one on a slide);
 *   - any defect either reviewer reports blocks it: a visible watermark, text from the page bleeding into the crop, a person who
 *     might be a minor, a brand logo;
 *   - a map is never approved: whether India's boundary follows Survey of India cannot be certified by looking at a picture;
 *   - when the second reviewer disagrees with the first, the picture is rejected, not left waiting: nobody is queued to settle it.
 *
 * Reviewer A describes and grades; reviewer B grades again without seeing A's grade, and checks A's alt text.
 */
final class AiReviewPolicy
{
    public const APPROVE = 'approve';
    public const REJECT = 'reject';
    public const HOLD = 'hold';                // not approved, not rejected: waits for a person (maps, an alt text nobody can vouch for)
    public const NEEDS_SECOND = 'needs_second'; // reviewer A passed it and no second review exists yet
    public const INCOMPLETE = 'incomplete';    // no review at all

    /** Grade at which a picture is usable, as in the rubric. */
    private const PASS = 2;

    /** Picture kinds in which a person can be a real, identifiable individual. */
    private const PHOTO_KINDS = ['photograph', 'scientific_image'];

    /**
     * @param array<string,mixed>|null $a reviewer A's answer for the picture
     * @param array<string,mixed>|null $b reviewer B's answer for the picture
     *
     * @return array{action:string,reasons:array<int,string>,confidence:float}
     */
    public static function decide(?array $a, ?array $b): array
    {
        if ($a === null) {
            return self::result(self::INCOMPLETE, ['no review']);
        }

        // The privacy concern is a real, identifiable child in a PHOTOGRAPH. A drawn silhouette in a textbook figure is not one: the first run
        // rejected nine good diagrams for a stick figure that "might be a minor". The kind of picture is reviewer A's; B does not state one.
        $photo = in_array($a['image_type'] ?? null, self::PHOTO_KINDS, true);

        $gradeA = self::grade($a);
        if ($gradeA < self::PASS) {
            return self::result(self::REJECT, self::why($a, 'reviewer A graded it ' . $gradeA, $photo));
        }
        if (($defects = self::defects($a, $photo)) !== []) {
            return self::result(self::REJECT, $defects);
        }
        // A map waits for a person whatever else is true of it. Rejections above still stand: a bad map is still a bad picture.
        if (($a['image_type'] ?? null) === 'map') {
            return self::result(self::HOLD, ['a map: India\'s boundary needs a person to check it against Survey of India']);
        }

        if ($b === null) {
            return self::result(self::NEEDS_SECOND, ['reviewer A passed it; no second review yet']);
        }
        $gradeB = self::grade($b);
        if ($gradeB < self::PASS) {
            return self::result(self::REJECT, self::why($b, 'reviewer B graded it ' . $gradeB . ' (reviewer A: ' . $gradeA . ')', $photo));
        }
        if (($defects = self::defects($b, $photo)) !== []) {
            return self::result(self::REJECT, $defects);
        }
        // Reviewer B says the description is wrong and offers no correction: nobody can vouch for the alt text, so a person must.
        if (($b['alt_text_ok'] ?? true) === false && trim((string) ($b['alt_text_fix'] ?? '')) === '') {
            return self::result(self::HOLD, ['reviewer B says the alt text is wrong and gave no correction']);
        }

        return self::result(self::APPROVE, [], round(($gradeA + $gradeB) / 6, 3));
    }

    private static function grade(array $r): int
    {
        $g = $r['grade'] ?? null;

        return is_numeric($g) ? max(0, min(3, (int) $g)) : 0;
    }

    /** @return array<int,string> */
    private static function defects(array $r, bool $photo): array
    {
        $out = [];
        if (($r['watermark'] ?? 'none') === 'visible') {
            $out[] = 'a visible watermark';
        }
        if (!empty($r['text_bleed'])) {
            $out[] = 'text from the page bleeds into the crop';
        }
        if ($photo && ($r['people'] ?? 'none') === 'minor_or_unclear') {
            $out[] = 'a person who may be a minor';
        }
        if (!empty($r['logo'])) {
            $out[] = 'a brand logo';
        }

        return $out;
    }

    /** @return array<int,string> */
    private static function why(array $r, string $lead, bool $photo): array
    {
        $codes = array_values(array_filter(array_map('strval', (array) ($r['reasons'] ?? []))));

        return array_merge([$lead], $codes, self::defects($r, $photo));
    }

    /** @param array<int,string> $reasons */
    private static function result(string $action, array $reasons, float $confidence = 0.0): array
    {
        return ['action' => $action, 'reasons' => $reasons, 'confidence' => $confidence];
    }
}
