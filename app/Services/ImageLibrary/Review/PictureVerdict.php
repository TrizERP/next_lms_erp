<?php

namespace App\Services\ImageLibrary\Review;

use InvalidArgumentException;

/**
 * What the picture check concluded about one picture for one topic.
 *
 * Built only from the model's reply, and strictly: a reply that is not a 0-3 grade is refused rather than guessed at, an unknown
 * reason code is dropped, and a grade that contradicts its own reasons is lowered (the rubric says "a wrong label is always grade
 * 1 or 0"). So a muddled reply can make a picture look worse than it is, never better.
 *
 * A pass (grade 2 or 3) only means "worth a teacher's time". It never lists anything: the evaluation (docs/image-library/eval/
 * DECISION.md) found that no method is accurate enough to list a picture unseen.
 */
final class PictureVerdict
{
    /** What kind of picture the checker saw. Same list the evaluation used, so its numbers carry over. */
    public const KINDS = ['photograph', 'diagram', 'map', 'chart', 'apparatus_or_circuit', 'artwork', 'other'];

    /** Kinds whose printed labels state facts; a teacher must read these whatever the grade. */
    public const LABEL_KINDS = ['diagram', 'map', 'chart', 'apparatus_or_circuit'];

    /** A grade of 2 or 3 passes the pre-filter. */
    public const PASS_GRADE = 2;

    /** A reason that makes "usable" a contradiction: the grade is lowered to 1. */
    private const DISQUALIFYING = ['LABEL_WRONG', 'WRONG_SUBJECT', 'UNSUITABLE_CONTENT'];

    /**
     * @param array<int,string> $reasons   rubric codes, main reason first
     * @param array<int,string> $labelsRead printed labels the checker transcribed
     */
    public function __construct(
        public readonly int $grade,
        public readonly array $reasons,
        public readonly string $kind,
        public readonly array $labelsRead,
        public readonly string $note,
        public readonly string $model,
        public readonly string $promptVersion,
    ) {
    }

    public function passes(): bool
    {
        return $this->grade >= self::PASS_GRADE;
    }

    /** True for pictures whose labels a person must verify, whatever the grade. */
    public function bearsLabels(): bool
    {
        return in_array($this->kind, self::LABEL_KINDS, true);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'grade' => $this->grade,
            'reasons' => $this->reasons,
            'kind' => $this->kind,
            'labels_read' => $this->labelsRead,
            'note' => $this->note,
            'model' => $this->model,
            'prompt_version' => $this->promptVersion,
        ];
    }

    /** @param array<string,mixed> $data  the shape written by toArray() */
    public static function fromArray(array $data): self
    {
        return new self(
            (int) ($data['grade'] ?? 0),
            array_values((array) ($data['reasons'] ?? [])),
            (string) ($data['kind'] ?? 'other'),
            array_values((array) ($data['labels_read'] ?? [])),
            (string) ($data['note'] ?? ''),
            (string) ($data['model'] ?? ''),
            (string) ($data['prompt_version'] ?? ''),
        );
    }

    /**
     * Read a model reply.
     *
     * @throws InvalidArgumentException when the reply carries no usable grade
     */
    public static function fromReply(string $reply, string $model, string $promptVersion): self
    {
        $data = self::decode($reply);

        $grade = $data['grade'] ?? null;
        if (is_string($grade) && preg_match('/^\s*[0-3]\s*$/', $grade) === 1) {
            $grade = (int) $grade;
        }
        if (is_float($grade) && $grade === floor($grade)) {
            $grade = (int) $grade;
        }
        if (!is_int($grade) || $grade < 0 || $grade > 3) {
            throw new InvalidArgumentException('The reply has no grade from 0 to 3.');
        }

        $reasons = [];
        foreach ((array) ($data['reasons'] ?? []) as $code) {
            $code = strtoupper(trim((string) $code));
            if (isset(PictureJudgePrompt::REASONS[$code]) && !in_array($code, $reasons, true)) {
                $reasons[] = $code;
            }
        }

        // A picture that contradicts itself is not "usable": lower it, so a confused reply can only cost a picture, never admit one.
        if ($grade >= self::PASS_GRADE && array_intersect($reasons, self::DISQUALIFYING) !== []) {
            $grade = 1;
        }

        // The rubric asks for a reason on any grade of 2 or below; a missing one is recorded as OTHER rather than left blank.
        if ($grade <= 2 && $reasons === []) {
            $reasons = ['OTHER'];
        }
        if ($grade === 3) {
            $reasons = [];
        }

        $kind = strtolower(trim((string) ($data['kind'] ?? '')));
        if (!in_array($kind, self::KINDS, true)) {
            $kind = 'other';
        }

        $labels = [];
        foreach ((array) ($data['labels_read'] ?? []) as $label) {
            $label = trim((string) (is_scalar($label) ? $label : ''));
            if ($label !== '') {
                $labels[] = mb_substr($label, 0, 80);
            }
            if (count($labels) >= 40) {
                break;
            }
        }

        return new self($grade, $reasons, $kind, $labels, mb_substr(trim((string) ($data['note'] ?? '')), 0, 240), $model, $promptVersion);
    }

    /** @return array<string,mixed> */
    private static function decode(string $reply): array
    {
        $text = trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($reply)));

        $data = json_decode($text, true);
        if (!is_array($data)) {
            $start = strpos($text, '{');
            $end = strrpos($text, '}');
            $data = $start !== false && $end !== false && $end > $start ? json_decode(substr($text, $start, $end - $start + 1), true) : null;
        }
        // Some models wrap the one answer in a list.
        if (is_array($data) && array_is_list($data) && isset($data[0]) && is_array($data[0])) {
            $data = $data[0];
        }
        if (!is_array($data)) {
            throw new InvalidArgumentException('The reply is not JSON.');
        }

        return $data;
    }
}
