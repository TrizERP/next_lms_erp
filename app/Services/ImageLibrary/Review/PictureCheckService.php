<?php

namespace App\Services\ImageLibrary\Review;

use App\Models\ImageLibrary\ImageAsset;
use App\Models\ImageLibrary\ImagePictureCheck;
use App\Models\ImageLibrary\ImageReviewLogEntry;
use App\Models\ImageLibrary\ImageTopicBrief;
use Illuminate\Support\Facades\DB;

/**
 * Asks the picture check about a picture for a topic, remembers the answer, and writes it onto a stored picture.
 *
 * A PRE-FILTER, NOT AN APPROVER
 * A pass (grade 2 or 3) can mark a picture `ai_checked` and nothing more: it does not list it, and it never overrides a person's
 * decision on it. A fail stops a picture being stored at all (when run in the harvester) or, on request, rejects a stored candidate;
 * either way the verdict stays in image_library_picture_checks so the dropped pictures can be looked at.
 *
 * ONE PAID CALL PER (PICTURE, TOPIC, PROMPT)
 * `earlier()` answers from the record, so a re-run, or the same file met again for the same topic, costs nothing. `asked` counts the
 * calls this service made, so a run can cap its own spend.
 */
final class PictureCheckService
{
    /** What gate() tells the caller to do with a picture. */
    public const PROCEED = 'proceed';          // graded 2-3: store it, for a teacher to look at
    public const DROP = 'drop';                // graded 0-1: do not store it
    public const UNREADABLE = 'unreadable';    // this one picture got no usable answer: leave it out, ask again next run
    public const OUTAGE = 'outage';            // the check cannot answer at all: end the run
    public const BUDGET = 'budget';            // this run's allowance of paid calls is spent: end the run

    /** Paid calls attempted by this instance (a failed attempt counts: it is what a spending cap must see). */
    public int $asked = 0;

    /** @var array<int,string> */
    private array $subjects = [];

    /** @var array<int,string> */
    private array $standards = [];

    public function __construct(private readonly JudgesPictures $judge)
    {
    }

    public function judge(): JudgesPictures
    {
        return $this->judge;
    }

    /** 0-3 as 0-1, so the existing `ai_confidence` column and sorts work. An ordinal scale, NOT a calibrated probability. */
    public static function confidence(int $grade): float
    {
        return round(max(0, min(3, $grade)) / 3, 3);
    }

    /** The main reason a picture was graded down, for a one-line report. */
    public static function mainReason(PictureVerdict $verdict): string
    {
        return $verdict->reasons[0] ?? 'OTHER';
    }

    /**
     * What the model is told about the topic. "10" becomes "Class 10": the standard table stores the bare number.
     *
     * @return array{standard:string,board:string,subject:string,topic:string,concepts:string}
     */
    public static function context(string $subject, string $topic, string $concepts, string $standardName = '10', string $board = 'CBSE'): array
    {
        $standardName = trim($standardName);

        return [
            'standard' => ctype_digit($standardName) ? 'Class ' . $standardName : ($standardName !== '' ? $standardName : 'Class 10'),
            'board' => $board,
            'subject' => $subject,
            'topic' => $topic,
            'concepts' => $concepts,
        ];
    }

    /** @return array{standard:string,board:string,subject:string,topic:string,concepts:string} */
    public function briefContext(ImageTopicBrief $brief): array
    {
        $subject = (int) $brief->subject_id;
        $standard = (int) $brief->standard_id;

        $this->subjects[$subject] ??= (string) DB::table('subject')->where('id', $subject)->value('subject_name');
        $this->standards[$standard] ??= (string) DB::table('standard')->where('id', $standard)->value('name');

        return self::context($this->subjects[$subject], (string) $brief->topic_name, (string) $brief->concept_names, $this->standards[$standard]);
    }

    /** The verdict already on record for this file and topic under the current prompt, or null. */
    public function earlier(string $source, string $sourceId, int $topicId): ?PictureVerdict
    {
        $row = ImagePictureCheck::where('source_system', $source)
            ->where('source_asset_id', mb_substr($sourceId, 0, 191))
            ->where('topic_id', $topicId)
            ->where('prompt_version', PictureJudge::PROMPT_VERSION)
            ->first();

        return $row === null ? null : PictureVerdict::fromArray([
            'grade' => $row->grade, 'reasons' => $row->reasons, 'kind' => $row->kind, 'labels_read' => $row->labels_read,
            'note' => $row->note, 'model' => $row->model, 'prompt_version' => $row->prompt_version,
        ]);
    }

    /**
     * What to do with a downloaded picture: reuse an earlier ruling or ask the model, then decide.
     *
     * The order of the checks is the policy. An earlier ruling costs nothing and is used first; only without one does the run's
     * budget matter; a model that cannot answer at all ends the run (OUTAGE) instead of letting later pictures through unchecked,
     * while one unreadable reply costs only that picture (UNREADABLE, not recorded, so the next run asks again). A graded 0-1
     * picture is settled as dropped here, so the record says what became of it.
     *
     * @param int $budget  paid calls this service may make in total
     *
     * @return array{action:string,verdict:?PictureVerdict,reason:?string}
     */
    public function gate(string $source, string $sourceId, ImageTopicBrief $brief, string $bytes, ?PictureVerdict $earlier, int $budget): array
    {
        $verdict = $earlier;

        if ($verdict === null) {
            if ($this->asked >= $budget) {
                return ['action' => self::BUDGET, 'verdict' => null, 'reason' => null];
            }
            try {
                $verdict = $this->check($source, $sourceId, $brief, $bytes);
            } catch (PictureJudgeException $e) {
                return ['action' => $e->outage ? self::OUTAGE : self::UNREADABLE, 'verdict' => null, 'reason' => $e->getMessage()];
            }
        }

        if (!$verdict->passes()) {
            $this->settle($source, $sourceId, (int) $brief->topic_id, ImagePictureCheck::OUTCOME_DROPPED);

            return ['action' => self::DROP, 'verdict' => $verdict, 'reason' => self::mainReason($verdict)];
        }

        return ['action' => self::PROCEED, 'verdict' => $verdict, 'reason' => null];
    }

    /**
     * Ask the model, and record what it said.
     *
     * @throws PictureJudgeException
     */
    public function check(string $source, string $sourceId, ImageTopicBrief $brief, string $bytes): PictureVerdict
    {
        // Counted before the call: an unreadable reply, or an answer that errors late, still used the provider's time and quota.
        $this->asked++;
        $verdict = $this->judge->judge($bytes, $this->briefContext($brief));
        $this->record($verdict, $source, $sourceId, (int) $brief->topic_id, ImagePictureCheck::OUTCOME_CHECKED);

        return $verdict;
    }

    public function record(PictureVerdict $verdict, string $source, string $sourceId, int $topicId, string $outcome, ?int $assetId = null): ImagePictureCheck
    {
        return ImagePictureCheck::updateOrCreate(
            [
                'source_system' => $source,
                'source_asset_id' => mb_substr($sourceId, 0, 191),
                'topic_id' => $topicId,
                'prompt_version' => $verdict->promptVersion,
            ],
            [
                'asset_id' => $assetId,
                'grade' => $verdict->grade,
                'passed' => $verdict->passes(),
                'kind' => $verdict->kind,
                'reasons' => $verdict->reasons,
                'labels_read' => $verdict->labelsRead,
                'note' => mb_substr($verdict->note, 0, 255),
                'model' => mb_substr($verdict->model, 0, 64),
                'outcome' => $outcome,
            ],
        );
    }

    /** Record what became of a checked picture: stored (with its asset) or dropped. */
    public function settle(string $source, string $sourceId, int $topicId, string $outcome, ?int $assetId = null): void
    {
        ImagePictureCheck::where('source_system', $source)
            ->where('source_asset_id', mb_substr($sourceId, 0, 191))
            ->where('topic_id', $topicId)
            ->where('prompt_version', PictureJudge::PROMPT_VERSION)
            ->update(['outcome' => $outcome, 'asset_id' => $assetId]);
    }

    /**
     * Write a verdict onto a stored picture.
     *
     * Only an UNREVIEWED picture is lifted to `ai_checked`, and only by a pass. A picture a person has already verified, sent back
     * for a fix or rejected keeps that status: a model's opinion never overwrites a human decision. The model, prompt version and
     * grade are always written, so the review queue can sort by them. The history gets an `ai_check` entry with no user.
     */
    public function annotate(ImageAsset $asset, PictureVerdict $verdict): void
    {
        DB::transaction(function () use ($asset, $verdict) {
            $fill = [
                'ai_model' => mb_substr($verdict->model, 0, 64),
                'prompt_version' => mb_substr($verdict->promptVersion, 0, 32),
                'ai_confidence' => self::confidence($verdict->grade),
            ];
            if ($verdict->passes() && $asset->accuracy_status === 'unreviewed') {
                $fill['accuracy_status'] = 'ai_checked';
            }
            $asset->forceFill($fill)->save();

            ImageReviewLogEntry::create([
                'asset_id' => $asset->id,
                'user_id' => null,
                'action' => 'ai_check',
                'from_status' => $asset->status,
                'to_status' => $asset->status,
                'note' => mb_substr(sprintf(
                    'Picture check: grade %d%s. Not a review: a person still decides.',
                    $verdict->grade,
                    $verdict->reasons === [] ? '' : ' (' . implode(', ', $verdict->reasons) . ')',
                ), 0, 1000),
                'changes' => $verdict->toArray(),
            ]);
        });
    }
}
