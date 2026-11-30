<?php

namespace App\Domain\KnowledgeGraph\Operations;

use App\Services\Neo4jService;

/**
 * Read-only Neo4j queries for the Admission, Transport and Inventory agent pipelines.
 *
 * Same rule as AcademicGraphService / PeopleGraphService: the institute is bound on EVERY node a query touches, so a
 * traversal can never wander into another institute's graph, and nothing here writes to Neo4j. A node or relationship
 * that is not in the graph is simply absent from the result and the calling agent reports it as missing.
 *
 * Labels, id properties and relationships are verified against the live graph:
 *
 *   (AdmissionEnquiry)-[:APPLIES_TO_STANDARD]->(Standard)   (AdmissionEnquiry)-[:CREATED_BY]->(Staff)
 *   (StuDetail)-[:HAS_ADMISSION_ENQUIRY]->(AdmissionEnquiry)
 *   (Route)-[:HAS_STOP]->(Stop)   (Vehicle)-[:SERVES]->(Route)   (Vehicle)-[:DRIVEN_BY]->(Driver)
 *   (Vehicle)-[:RUNS_IN_SHIFT]->(TransportShift)   (StuDetail)-[:BOARDS_AT]->(Stop)
 *   (InventoryItem)-[:IN_CATEGORY]->(ItemCategory)   (InventoryItem)-[:IN_SUB_CATEGORY]->(ItemSubCategory)
 *   (InventoryItem)-[:OF_ITEM_TYPE]->(ItemType)   (Vendor)-[:QUOTED|PURCHASE_ORDER|SUPPLIED]->(InventoryItem)
 *
 * Label / property / relationship names are constants chosen by the pipelines, never user input.
 */
class OperationsGraphService
{
    /** label => the node's id property */
    public const ID = [
        'AdmissionEnquiry' => 'admissionenquiryId', 'Standard' => 'stId', 'Staff' => 'staffId',
        'Route' => 'routeId', 'Stop' => 'stopId', 'Vehicle' => 'vehicleId', 'Driver' => 'driverId', 'TransportShift' => 'transportshiftId',
        'InventoryItem' => 'inventoryitemId', 'ItemCategory' => 'itemcategoryId', 'Vendor' => 'vendorId',
    ];

    public function __construct(private readonly Neo4jService $neo4j)
    {
    }

    /** @return array{ok: bool, ms: int, error: ?string} */
    public function ping(): array
    {
        $t = microtime(true);
        try {
            $this->neo4j->run('RETURN 1 AS ok');

            return ['ok' => true, 'ms' => (int) round((microtime(true) - $t) * 1000), 'error' => null];
        } catch (\Throwable $e) {
            return ['ok' => false, 'ms' => (int) round((microtime(true) - $t) * 1000), 'error' => mb_substr($e->getMessage(), 0, 200)];
        }
    }

    /**
     * The nodes of one label for this institute, with the listed properties. Keyed by the node's id.
     *
     * @param  array<int, string>  $props
     * @return array<int, array<string, mixed>>
     */
    public function nodes(string $label, int $inst, array $props = []): array
    {
        $id = self::ID[$label];
        $ret = array_map(static fn (string $p) => "n.{$p} AS {$p}", $props);
        $rows = $this->rows("MATCH (n:{$label}) WHERE n.sub_institute_id = \$inst RETURN n.{$id} AS _id" . ($ret ? ', ' . implode(', ', $ret) : ''), ['inst' => $inst]);
        $out = [];
        foreach ($rows as $r) {
            if ($r['_id'] === null) {
                continue;
            }
            $key = (int) $r['_id'];
            unset($r['_id']);
            $out[$key] = $r;
        }

        return $out;
    }

    /**
     * Pairs of ids joined by a relationship, both ends bound to the institute.
     *
     * @return array<int, array<int, int>> from id => [to ids]
     */
    public function edges(string $from, string $rel, string $to, int $inst): array
    {
        $a = self::ID[$from];
        $b = self::ID[$to];
        $rows = $this->rows(
            "MATCH (x:{$from})-[:{$rel}]->(y:{$to}) WHERE x.sub_institute_id = \$inst AND y.sub_institute_id = \$inst RETURN DISTINCT x.{$a} AS a, y.{$b} AS b",
            ['inst' => $inst]
        );
        $out = [];
        foreach ($rows as $r) {
            if ($r['a'] === null || $r['b'] === null) {
                continue;
            }
            $out[(int) $r['a']][] = (int) $r['b'];
        }

        return array_map(static fn (array $v) => array_values(array_unique($v)), $out);
    }

    /** Students boarding at each stop, from (StuDetail)-[:BOARDS_AT]->(Stop). @return array<int, int> stop id => students */
    public function boardersPerStop(int $inst): array
    {
        $rows = $this->rows(
            'MATCH (s:StuDetail)-[:BOARDS_AT]->(y:Stop) WHERE s.sub_institute_id = $inst AND y.sub_institute_id = $inst RETURN y.stopId AS a, count(DISTINCT s) AS c',
            ['inst' => $inst]
        );
        $out = [];
        foreach ($rows as $r) {
            if ($r['a'] !== null) {
                $out[(int) $r['a']] = (int) $r['c'];
            }
        }

        return $out;
    }

    /** Admission enquiries that a student record points at, via (StuDetail)-[:HAS_ADMISSION_ENQUIRY]->(AdmissionEnquiry). */
    public function enquiriesLinkedToStudents(int $inst): int
    {
        $rows = $this->rows('MATCH (s:StuDetail)-[:HAS_ADMISSION_ENQUIRY]->(e:AdmissionEnquiry) WHERE s.sub_institute_id = $inst AND e.sub_institute_id = $inst RETURN count(DISTINCT e) AS c', ['inst' => $inst]);

        return (int) ($rows[0]['c'] ?? 0);
    }

    /**
     * Vendors with a relationship to each item.
     *
     * @return array<string, array<int, array<int, int>>> relationship => item id => vendor ids
     */
    public function vendorItemEdges(int $inst): array
    {
        $out = [];
        foreach (['QUOTED', 'PURCHASE_ORDER', 'SUPPLIED'] as $rel) {
            $rows = $this->rows(
                "MATCH (v:Vendor)-[:{$rel}]->(i:InventoryItem) WHERE v.sub_institute_id = \$inst AND i.sub_institute_id = \$inst RETURN DISTINCT i.inventoryitemId AS a, v.vendorId AS b",
                ['inst' => $inst]
            );
            foreach ($rows as $r) {
                if ($r['a'] !== null && $r['b'] !== null) {
                    $out[$rel][(int) $r['a']][] = (int) $r['b'];
                }
            }
        }

        return $out;
    }

    // ───────────────────────── plumbing ─────────────────────────

    /** @return array<int, array<string, mixed>> */
    private function rows(string $cypher, array $params): array
    {
        $out = [];
        foreach ($this->neo4j->run($cypher, $params) as $row) {
            $out[] = $this->plain($row->toArray());
        }

        return $out;
    }

    private function plain(mixed $value): mixed
    {
        if (is_object($value) && method_exists($value, 'toArray')) {
            $value = $value->toArray();
        }
        if (is_array($value)) {
            return array_map(fn ($v) => $this->plain($v), $value);
        }
        if (is_object($value) && method_exists($value, '__toString')) {
            return (string) $value;
        }

        return $value;
    }
}
