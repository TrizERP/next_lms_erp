<?php

declare(strict_types=1);

namespace App\Domain\Graph\Sync;

use App\Domain\Graph\GraphVocabulary;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * The producer half of the SQL-to-Neo4j outbox (hpbrain_kg_graph_outbox).
 *
 * SAME SHAPE AS EventPublisher (App\Domain\Events), DELIBERATELY. That class
 * already solved "write a durable, idempotent, replayable record of a fact"
 * for hpbrain_event_store; this is the same solution applied to graph facts
 * instead of loop events, not a second design for the same problem.
 *
 * CALL THIS INSIDE THE SAME TRANSACTION AS THE DOMAIN WRITE. An outbox row
 * can only exist because a genuine hpbrain_* row was committed alongside it
 * — there is no entry point here that enqueues a graph fact independent of a
 * real write. That is this project's anti-fabrication guarantee for the
 * graph: nothing reaches Neo4j (once active) that did not first exist as a
 * real MySQL row, in the same commit.
 *
 * EVERY LABEL AND RELATIONSHIP TYPE IS VALIDATED AGAINST GraphVocabulary
 * before it is queued — the same discipline GraphProjection and
 * Neo4jGraphAdapter already enforce for reads, now enforced for writes too.
 * An unknown label/type throws rather than being queued silently wrong.
 *
 * IDEMPOTENT BY DESIGN, NOT BY LUCK. The key is derived only from WHAT the
 * fact identifies (tenant + label + id, or tenant + type + both endpoints),
 * never from its properties — so re-enqueuing the same entity after its
 * properties changed (e.g. a Decision's status) updates the existing
 * PENDING-or-already-SENT row back to PENDING with the new properties,
 * rather than creating a duplicate. GraphDrain only ever needs the latest
 * row per fact.
 */
final class GraphOutbox
{
    public function node(string $tenantId, string $label, string $id, array $properties = []): void
    {
        if (! GraphVocabulary::isKnownLabel($label)) {
            throw new InvalidArgumentException("GraphOutbox::node() given unknown label \"{$label}\".");
        }

        $this->enqueue([
            'kind'      => 'node',
            'label'     => $label,
            'entity_id' => $id,
        ], $properties, $this->nodeKey($tenantId, $label, $id), $tenantId);
    }

    /**
     * Same fact as node(), but returned as a row rather than written —
     * for a caller doing its own bulk insertOrIgnore() instead of one
     * enqueue() per fact (see IngestionService's chunked commit, which
     * exists specifically to replace N round trips with one per chunk).
     * The idempotency key is the same nodeKey() node() itself uses, so a
     * row built here and one enqueued through node() for the same fact
     * are interchangeable to the drain side.
     *
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    public function nodeRow(string $tenantId, string $label, string $id, array $properties = []): array
    {
        if (! GraphVocabulary::isKnownLabel($label)) {
            throw new InvalidArgumentException("GraphOutbox::nodeRow() given unknown label \"{$label}\".");
        }

        return $this->row([
            'kind'      => 'node',
            'label'     => $label,
            'entity_id' => $id,
        ], $properties, $this->nodeKey($tenantId, $label, $id), $tenantId);
    }

    public function relationship(
        string $tenantId,
        string $type,
        string $fromLabel,
        string $fromId,
        string $toLabel,
        string $toId,
        array $properties = [],
    ): void {
        if (! array_key_exists($type, GraphVocabulary::RELATIONSHIPS)) {
            throw new InvalidArgumentException("GraphOutbox::relationship() given unknown type \"{$type}\".");
        }

        foreach (['fromLabel' => $fromLabel, 'toLabel' => $toLabel] as $arg => $label) {
            if (! GraphVocabulary::isKnownLabel($label)) {
                throw new InvalidArgumentException("GraphOutbox::relationship() given unknown {$arg} \"{$label}\".");
            }
        }

        $this->enqueue([
            'kind'       => 'relationship',
            'rel_type'   => $type,
            'from_label' => $fromLabel,
            'from_id'    => $fromId,
            'to_label'   => $toLabel,
            'to_id'      => $toId,
        ], $properties, $this->relationshipKey($tenantId, $type, $fromLabel, $fromId, $toLabel, $toId), $tenantId);
    }

    /** Row-building sibling of relationship() — see nodeRow()'s docblock. */
    public function relationshipRow(
        string $tenantId,
        string $type,
        string $fromLabel,
        string $fromId,
        string $toLabel,
        string $toId,
        array $properties = [],
    ): array {
        if (! array_key_exists($type, GraphVocabulary::RELATIONSHIPS)) {
            throw new InvalidArgumentException("GraphOutbox::relationshipRow() given unknown type \"{$type}\".");
        }

        foreach (['fromLabel' => $fromLabel, 'toLabel' => $toLabel] as $arg => $label) {
            if (! GraphVocabulary::isKnownLabel($label)) {
                throw new InvalidArgumentException("GraphOutbox::relationshipRow() given unknown {$arg} \"{$label}\".");
            }
        }

        return $this->row([
            'kind'       => 'relationship',
            'rel_type'   => $type,
            'from_label' => $fromLabel,
            'from_id'    => $fromId,
            'to_label'   => $toLabel,
            'to_id'      => $toId,
        ], $properties, $this->relationshipKey($tenantId, $type, $fromLabel, $fromId, $toLabel, $toId), $tenantId);
    }

    /**
     * The row enqueue() would write, for a caller doing its own bulk
     * insertOrIgnore(). A fresh id/created_date every call, same as a real
     * insert — a bulk caller is building new facts, not resending one it
     * already built, and insertOrIgnore()'s UNIQUE(idempotency_key) is what
     * makes a resubmission of the same batch collapse onto the first row
     * rather than double it.
     *
     * @param  array<string, mixed>  $identity
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    private function row(array $identity, array $properties, string $idempotencyKey, string $tenantId): array
    {
        // A fixed column order, identical for every row regardless of kind.
        // Laravel's bulk insert()/insertOrIgnore() takes its column list from
        // the FIRST row and then binds every row's values by POSITION, not by
        // key name — so a node row and a relationship row built with
        // different key orders (e.g. via `$identity + $extras`, where which
        // keys already exist in $identity changes what order the rest fall
        // in) would silently bind values to the wrong columns the moment the
        // two kinds are mixed in one insertOrIgnore() call. array_merge()
        // onto this fixed template keeps $template's order and only
        // overwrites values, so every row this method returns has the exact
        // same key order no matter which kind it is.
        $template = [
            'kind'             => null,
            'label'            => null,
            'entity_id'        => null,
            'rel_type'         => null,
            'from_label'       => null,
            'from_id'          => null,
            'to_label'         => null,
            'to_id'            => null,
            'id'               => $this->newId(),
            'tenant_id'        => $tenantId,
            'properties'       => json_encode($properties),
            'idempotency_key'  => $idempotencyKey,
            'status'           => 'PENDING',
            'attempts'         => 0,
            'last_error'       => null,
            'created_date'     => $this->now(),
            'updated_date'     => $this->now(),
        ];

        return array_merge($template, $identity);
    }

    /** @param array<string, mixed> $identity */
    private function enqueue(array $identity, array $properties, string $idempotencyKey, string $tenantId): void
    {
        $row = $identity + [
            'tenant_id'        => $tenantId,
            'properties'       => json_encode($properties),
            'idempotency_key'  => $idempotencyKey,
            'status'           => 'PENDING',
            'attempts'         => 0,
            'last_error'       => null,
            'updated_date'     => $this->now(),
        ];

        try {
            $updated = DB::table('hpbrain_kg_graph_outbox')
                ->where('idempotency_key', $idempotencyKey)
                ->update($row);

            if ($updated === 0) {
                DB::table('hpbrain_kg_graph_outbox')->insert($row + [
                    'id'           => $this->newId(),
                    'created_date' => $this->now(),
                ]);
            }
        } catch (QueryException $e) {
            // Another request enqueued the same fact between the UPDATE
            // above finding nothing and this INSERT — the row now exists
            // either way, which is the outcome this method promises.
            if ($this->isDuplicateKey($e)) {
                return;
            }

            // The outbox is a side channel on every intelligence-family
            // write; it must never be why a Signal/Case/Recommendation/etc.
            // write itself fails. A missing table means this installation's
            // migration has not run yet (or, in this repository's own test
            // suite convention, a Feature test hand-builds only the tables
            // its scenario needs and does not include this one) — either
            // way, logging and continuing is the same "never block the
            // primary request over a graph-side failure" rule GraphDrain and
            // Neo4jGraphAdapter already apply to the read/write-to-Neo4j
            // side of this pipeline, now applied to its MySQL side too.
            if ($this->isMissingTable($e)) {
                Log::warning('graph_outbox_table_missing', ['idempotency_key' => $idempotencyKey]);

                return;
            }

            throw $e;
        }
    }

    private function nodeKey(string $tenantId, string $label, string $id): string
    {
        return md5("node:{$tenantId}:{$label}:{$id}");
    }

    private function relationshipKey(
        string $tenantId,
        string $type,
        string $fromLabel,
        string $fromId,
        string $toLabel,
        string $toId,
    ): string {
        return md5("rel:{$tenantId}:{$type}:{$fromLabel}:{$fromId}:{$toLabel}:{$toId}");
    }

    private function newId(): string
    {
        return \Ramsey\Uuid\Uuid::uuid4()->toString();
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }

    /** Same dual MySQL (1062) / SQLite (19) check EventPublisher and ProcessLoopEvents already use. */
    private function isDuplicateKey(QueryException $e): bool
    {
        $driverCode = $e->errorInfo[1] ?? null;

        if ($driverCode === 1062 || $driverCode === 19) {
            return true;
        }

        return str_contains($e->getMessage(), 'Duplicate entry')
            || str_contains($e->getMessage(), 'UNIQUE constraint failed');
    }

    /** MySQL: SQLSTATE 42S02 / driver code 1146. SQLite: "no such table". */
    private function isMissingTable(QueryException $e): bool
    {
        $driverCode = $e->errorInfo[1] ?? null;

        if ($driverCode === 1146) {
            return true;
        }

        return str_contains($e->getMessage(), 'no such table')
            || str_contains($e->getMessage(), "doesn't exist");
    }
}
