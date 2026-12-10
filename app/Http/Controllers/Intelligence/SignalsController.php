<?php

namespace App\Http\Controllers\Intelligence;

use App\Domain\AI\Signals\SignalStore;
use App\Domain\Intelligence\Gateway\EngineScope;
use App\Domain\Intelligence\Gateway\Envelope;
use App\Domain\Intelligence\Gateway\GatewayException;
use App\Domain\Intelligence\Gateway\GatewayResponder;
use App\Domain\Intelligence\Gateway\ResultData;
use App\Domain\Intelligence\Gateway\StaffOnly;
use App\Domain\Intelligence\Read\ReadInputRules;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * POST /v1/signals
 *
 * Lists the open signals SignalStore already holds for the tenant (the same rows the case screens read). Nothing is
 * detected, scored or written here; a POST only because the envelope travels in the body.
 *
 * A signal names a person and a risk, so this is staff-only exactly like /recommend. The raw `components` and
 * `context` the engine keeps for its own explanations are not returned: their shape is the detector's, not a contract.
 */
final class SignalsController extends Controller
{
    public function __construct(
        private readonly SignalStore $signals,
        private readonly ReadInputRules $rules,
    ) {
    }

    public function signals(Request $request): JsonResponse
    {
        $envelope = $request->attributes->get('intelligence.envelope');
        $tenant = $request->attributes->get('intelligence.tenant');

        if (! $envelope instanceof Envelope || ! is_int($tenant)) {
            throw GatewayException::internal();
        }

        $scope = EngineScope::from($request, $tenant);
        StaffOnly::assert($envelope, $scope, 'Signals');

        if ($envelope->options['async']) {
            throw GatewayException::validationFailed(['options.async' => ['Asynchronous signal queries are not available. This call answers immediately.']]);
        }

        $query = $this->rules->signals($envelope->input);

        $startedAt = microtime(true);
        try {
            // One more than asked, so "there is more" is known without a second query.
            $rows = $this->signals->open($scope, $query->signalKey, $query->minSeverity, $query->limit + 1, $query->subjectEntity, $query->subjectId);
        } catch (Throwable $exception) {
            report($exception);

            throw GatewayException::engineUnavailable();
        }

        $hasMore = count($rows) > $query->limit;
        $rows = array_slice($rows, 0, $query->limit);

        $signals = array_map(static fn (array $row): array => [
            'id' => 'signal:' . $row['id'],
            'signal_key' => (string) $row['signal_key'],
            'subject' => [
                'entity' => (string) $row['subject_entity_key'],
                'id' => (string) $row['subject_id'],
                'label' => $row['subject_label'] === null ? null : (string) $row['subject_label'],
            ],
            'severity' => (string) $row['severity'],
            'score' => $row['score'],
            'confidence' => $row['confidence'],
            'status' => (string) $row['status'],
            'detected_at' => $row['detected_at'],
        ], $rows);

        $sources = [];
        if ($envelope->options['include_sources']) {
            foreach ($signals as $signal) {
                $source = ['type' => 'signal', 'ref' => $signal['id'], 'label' => $signal['signal_key']];
                if ($signal['confidence'] !== null) {
                    $source['score'] = max(0.0, min(1.0, (float) $signal['confidence']));
                }
                $sources[] = $source;
            }
        }

        return GatewayResponder::success(
            $signals === [] ? 'No open signals.' : 'Signals loaded.',
            ResultData::make(['signals' => $signals, 'count' => count($signals), 'has_more' => $hasMore], $sources, $startedAt),
            $envelope->traceId
        );
    }
}
