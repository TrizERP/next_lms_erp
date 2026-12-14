<?php

namespace App\Services\lms\H5P;

/**
 * Cross-field checks for the interactions of an H5P interactive video.
 *
 * The per-field rules (time is numeric, type is one of three, question length)
 * stay in the controller's validator. What a validator rule cannot say is
 * "this correct answer must be one of this question's options", and a question
 * saved without that can never be answered correctly by a student.
 *
 * Pure PHP: no database, no framework, so it can be unit tested on its own.
 */
class InteractiveVideoInteractionCheck
{
    /**
     * @param  array<int, array<string, mixed>>  $interactions  as posted by the create / edit forms
     * @return array<int, string>  human readable problems; empty when the set is usable
     */
    public static function problems(array $interactions): array
    {
        $problems = [];

        foreach (array_values($interactions) as $index => $interaction) {
            $label = 'Interaction ' . ($index + 1);
            $type = $interaction['interaction_type'] ?? null;

            if ($type === 'multiple_choice') {
                $options = self::filledOptions($interaction['options'] ?? []);
                if (count($options) < 2) {
                    $problems[] = "$label: a multiple choice question needs at least two options.";
                    continue;
                }
                $correct = $interaction['correct_answer'] ?? null;
                // Options are stored 1-based ("1".."n"), so the correct answer is that same number.
                if ($correct === null || $correct === '' || !ctype_digit((string) $correct)
                    || (int) $correct < 1 || (int) $correct > count($interaction['options'] ?? [])) {
                    $problems[] = "$label: choose which option is correct.";
                }
            } elseif (in_array($type, InteractiveVideoContent::KINDS, true)) {
                $problem = InteractiveVideoContent::problem($interaction);
                if ($problem !== null) {
                    $problems[] = "$label: $problem";
                }
            } elseif ($type === 'true_false') {
                $correct = (string) ($interaction['correct_answer'] ?? '');
                if (!in_array($correct, ['1', '2'], true)) {
                    $problems[] = "$label: choose True or False as the correct answer.";
                }
            }
        }

        return $problems;
    }

    /**
     * @param  mixed  $options
     * @return array<int, string>
     */
    private static function filledOptions($options): array
    {
        if (!is_array($options)) {
            return [];
        }

        return array_values(array_filter($options, static fn ($option) => is_string($option) && trim($option) !== ''));
    }
}
