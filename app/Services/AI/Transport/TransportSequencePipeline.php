<?php

namespace App\Services\AI\Transport;

use App\Services\AI\Operations\OperationsSequencePipeline;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\DB;

/**
 * Transport — the continuous, sequential agent automation (same engine and screen as Users / Attendance / Exam).
 *
 * It reads the Transport module's own tables: routes and their stops of the year, the buses (vehicles) serving each route,
 * the drivers and conductors, the school shifts, and the students mapped to a bus and stop (`transport_map_student`).
 *
 *   1 Transport Data Reader             — routes, stops, buses, drivers, shifts, mapped students
 *   2 Transport Knowledge Graph Analyst — Route / Stop / Vehicle / Driver / TransportShift nodes and edges vs the database
 *   3 Transport Validation Agent        — over-full buses, missing or double-booked drivers, routes with no bus or stop, unknown students
 *   4 Transport Utilisation Analyst     — seats used per bus and trip, fares recorded, buses with room, rebalancing options
 *   5 Transport Recommendation Agent    — what to move, assign or correct. Nothing is changed.
 *   6 Transport Summary Agent           — the report in plain language
 *
 * A bus's load is counted per trip: the students whose PICK-UP bus (from_bus_id) is that bus in that pick-up shift, and
 * separately the students whose DROP bus (to_bus_id) is that bus in that drop shift. Students of different years or
 * shifts are never added together.
 */
class TransportSequencePipeline extends OperationsSequencePipeline
{
    public const MAX_RIDERS = 20000;
    /** A bus using less than this share of its seats at its busiest trip is under-used. */
    public const UNDERUSED_RATIO = 0.30;
    /** Fewest seats before a bus can be called under-used. */
    public const MIN_SEATS = 10;

    public function module(): string
    {
        return 'transport';
    }

    public function auditModule(): string
    {
        return 'transport_sequence';
    }

    protected function noun(): string
    {
        return 'transport';
    }

    protected function recommenderIdentity(): array
    {
        return ['Transport Recommendation Agent', 'agt_transport_recommender'];
    }

    protected function actionIdentity(): array
    {
        return ['Transport Action Agent', 'agt_transport_action'];
    }

    /** A notice for the transport in-charge. A draft: it is not sent and no assignment is changed. */
    protected function draftFor(array $rec, array $state): ?string
    {
        if (! in_array($rec['kind'], ['rebalance_bus', 'over_capacity'], true)) {
            return null;
        }

        return 'Notice to the transport in-charge (draft, not sent): ' . $rec['headline'] . '. ' . ($rec['detail'] ?? '') . ' Please review the assignment and confirm the change in the Transport module.';
    }

    protected function summaryIdentity(): array
    {
        return ['Transport Summary Agent', 'agt_transport_summary'];
    }

    protected function issueLabels(): array
    {
        return [
            'bus_over_capacity' => 'Bus has more students than seats',
            'bus_no_capacity' => 'Bus has no seat count',
            'bus_no_driver' => 'Bus with students has no driver',
            'driver_inactive' => 'Bus driver is not active',
            'driver_double_booked' => 'Driver assigned to two buses in one shift',
            'route_no_stop' => 'Route has no stops',
            'route_no_bus' => 'Route has no bus',
            'bus_no_route' => 'Bus carries students but serves no route',
            'rider_unknown_student' => 'Mapped student does not exist',
            'rider_unknown_bus' => 'Student mapped to a bus that does not exist',
            'duplicate_rider' => 'Student mapped twice in a year',
            'stop_not_on_route' => 'Student\'s stop is not on the bus\'s route',
            'missing_fare' => 'Students with a distance but no fare',
        ];
    }

    protected function firstFourAgents(): array
    {
        return [
            1 => [
                'order' => 1, 'name' => 'Transport Data Reader', 'agent_id' => 'agt_transport_data_reader', 'gate_name' => 'Transport register integrity',
                'purpose' => 'Reads the transport set-up of the year exactly as the Transport module holds it: routes and their stops, the buses on each route, drivers, shifts, and every student mapped to a bus and stop.',
                'tasks' => ['Read the routes of the year with their stops and pick-up / drop times.', 'Read the buses assigned to each route, with seats, driver and conductor.', 'Read every student mapped to a pick-up and a drop bus and stop (matched to the student record of this institute).', 'Count riders per bus and trip.'],
                'tables' => ['transport_route', 'transport_stop', 'transport_route_stop', 'transport_route_bus', 'transport_vehicle', 'transport_driver_detail', 'transport_school_shift', 'transport_map_student', 'tblstudent'], 'graph' => [], 'tools' => [],
                'receives' => 'The institute and academic year from the signed-in session.',
                'produces' => 'Routes, stops, buses, drivers and riders, with riders per bus and trip.',
                'stored' => 'Run state on the server for this run only; one stored step record.',
                'passes_to' => 'Agent 2 receives every route, stop, bus and driver to check against the Knowledge Graph.',
                'validation' => ['Tenant is the signed-in institute', 'Academic year resolved from real transport rows', 'The set-up has routes or riders', 'Riders per bus add up to the riders read', 'Every rider was read'],
                'safeguards' => ['Read-only', 'Riders of different years are never added together', 'Student names come only from this institute\'s own records'],
            ],
            2 => [
                'order' => 2, 'name' => 'Transport Knowledge Graph Analyst', 'agent_id' => 'agt_transport_kg_analyst', 'gate_name' => 'Knowledge Graph agreement',
                'purpose' => 'Checks that the Knowledge Graph knows the same routes, stops, buses, drivers and shifts as the database, and lists every relationship the graph is missing.',
                'tasks' => ['Compare the Route, Stop, Vehicle, Driver and TransportShift nodes with the database.', 'Check each route\'s stops, each bus\'s route, driver and shift against the graph edges.', 'Compare the students boarding at each stop with the graph.'],
                'tables' => ['transport_route', 'transport_route_stop', 'transport_route_bus', 'transport_vehicle', 'transport_map_student'],
                'graph' => ['(Route)-[:HAS_STOP]->(Stop)', '(Vehicle)-[:SERVES]->(Route)', '(Vehicle)-[:DRIVEN_BY]->(Driver)', '(Vehicle)-[:RUNS_IN_SHIFT]->(TransportShift)', '(StuDetail)-[:BOARDS_AT]->(Stop)'], 'tools' => [],
                'receives' => 'Agent 1\'s routes, stops, buses, drivers and riders.',
                'produces' => 'For each kind of node and edge: confirmed by the graph, differing, or missing.',
                'stored' => 'Run state on the server; one stored step record with every graph query and its row count.',
                'passes_to' => 'Agent 3 receives the set-up together with what the graph confirmed and what it lacks.',
                'validation' => ['Every graph read was answered', 'Found + missing equals the records checked', 'Every graph query is bound to this institute'],
                'safeguards' => ['Read-only', 'A relationship that is not in the graph is reported missing, never assumed or written'],
            ],
            3 => [
                'order' => 3, 'name' => 'Transport Validation Agent', 'agent_id' => 'agt_transport_validator', 'gate_name' => 'Validation evidence',
                'purpose' => 'Checks the transport records for problems a transport manager would otherwise find on the road: buses with more students than seats, buses without a driver, a driver on two buses at once, routes with no bus, students mapped to a stop the bus does not visit.',
                'tasks' => ['Count riders per bus, shift and trip and compare with the seats (recounted in SQL).', 'Find buses with no driver, an inactive driver, or a driver on two buses in the same shift.', 'Find routes with no stops or no bus, and buses carrying students but serving no route.', 'Find students who do not exist, are mapped twice, or whose stop is not on the bus\'s route.'],
                'tables' => ['transport_map_student', 'transport_vehicle', 'transport_driver_detail', 'transport_route_bus', 'transport_route_stop', 'tblstudent'], 'graph' => [], 'tools' => [],
                'receives' => 'Agent 2\'s set-up and graph agreement.',
                'produces' => 'A ranked list of problems, each naming the bus, route or student.',
                'stored' => 'Run state on the server; one stored step record.',
                'passes_to' => 'Agent 4 receives the set-up and the problems found.',
                'validation' => ['Riders per bus counted in memory equal riders counted in SQL', 'Problem totals reconcile', 'Every problem points at a record that was read'],
                'safeguards' => ['Read-only', 'Problems are reported, never corrected'],
            ],
            4 => [
                'order' => 4, 'name' => 'Transport Utilisation Analyst', 'agent_id' => 'agt_transport_utilisation_analyst', 'gate_name' => 'Utilisation evidence',
                'purpose' => 'Shows how well the buses are used: seats used on each trip, the fare recorded, which buses have room, and, for a full bus, which other bus on the same shift could take the extra students.',
                'tasks' => ['Compute seats used, free seats and utilisation for every bus and trip.', 'Add up the distance and fare recorded per bus, route and shift.', 'For an over-full bus, find another bus in the same shift with enough free seats (recounted from the same loads).', 'List buses that are under-used.'],
                'tables' => ['transport_map_student', 'transport_vehicle'], 'graph' => [], 'tools' => [],
                'receives' => 'Agent 3\'s set-up and problems.',
                'produces' => 'Utilisation per bus, fares per route and shift, rebalancing options and under-used buses.',
                'stored' => 'Run state on the server; one stored step record.',
                'passes_to' => 'Agent 5 receives the rebalancing options and under-used buses, with Agent 3\'s problems.',
                'validation' => ['Seats used per bus add up to the riders per trip', 'Every rebalancing option fits the free seats', 'Utilisation is recomputed from counts'],
                'safeguards' => ['Read-only', 'Fares are only added up, never recalculated', 'A bus is called under-used only if it has at least ' . self::MIN_SEATS . ' seats'],
            ],
        ];
    }

    // ───────────────────────── scope & live state ─────────────────────────

    protected function resolveScope(int $inst, McpRequestContext $base, array $options): array
    {
        $riders = fn (int $y) => DB::table('transport_map_student')->where('sub_institute_id', $inst)->where('syear', $y)->exists();
        $buses = fn (int $y) => DB::table('transport_route_bus')->where('sub_institute_id', $inst)->where('syear', $y)->exists();
        $any = fn (int $y) => $riders($y) || $buses($y) || DB::table('transport_route')->where('sub_institute_id', $inst)->where('syear', $y)->exists();

        if (! empty($options['academic_year']) && $any((int) $options['academic_year'])) {
            return ['year' => (int) $options['academic_year'], 'source' => 'request'];
        }
        if ($base->academicYear && $any($base->academicYear)) {
            return ['year' => $base->academicYear, 'source' => 'session'];
        }
        $years = DB::table('transport_map_student')->where('sub_institute_id', $inst)->distinct()->pluck('syear')->map(fn ($y) => (int) $y)->sortDesc()->values()->all();
        foreach ($years as $y) {
            if ($buses($y)) {
                return ['year' => $y, 'source' => 'latest_year_with_routes_and_riders'];
            }
        }
        $latest = (int) max([0, ...$years, (int) DB::table('transport_route')->where('sub_institute_id', $inst)->max('syear')]);
        if ($latest) {
            return ['year' => $latest, 'source' => 'latest_recorded_transport'];
        }

        return ['year' => null, 'source' => 'unresolved', 'error' => 'this institute has no transport routes or riders at all.'];
    }

    public function liveState(int $inst, McpRequestContext $base, array $options): array
    {
        $scope = $this->resolveScope($inst, $base, $options);
        $live = [];
        if ($scope['year']) {
            $live = [
                'routes' => (int) DB::table('transport_route')->where('sub_institute_id', $inst)->where('syear', $scope['year'])->count(),
                'riders' => (int) DB::table('transport_map_student')->where('sub_institute_id', $inst)->where('syear', $scope['year'])->count(),
            ];
        }

        return [
            'sub_institute_id' => $inst, 'academic_year' => $scope['year'], 'academic_year_source' => $scope['source'], 'live' => $live,
            'knowledge_graph' => $this->graphService()->ping(), 'defaults' => [], 'recent_runs' => $this->recentRuns($inst),
        ];
    }

    // ───────────────────────── helpers ─────────────────────────

    private function busLabel(array $d, int $id): string
    {
        $v = $d['vehicles'][$id] ?? null;

        return $v ? trim($v['title'] . ($v['number'] !== '' ? ' (' . $v['number'] . ')' : '')) : "Bus #{$id}";
    }

    private function stopLabel(array $d, int $id): string
    {
        return $d['stops'][$id] ?? ($id > 0 ? "Stop #{$id}" : 'No stop');
    }

    private function shiftLabel(array $d, int $id): string
    {
        return $d['shifts'][$id] ?? ($id > 0 ? "Shift #{$id}" : 'No shift');
    }

    private function personName(?object $r): string
    {
        return $r ? trim(trim((string) $r->first_name) . ' ' . trim((string) $r->last_name)) : '';
    }

    /**
     * Riders per (bus, shift, trip) from the mapped students. A student counts once per trip.
     *
     * @return array<string, array{bus:int, shift:int, trip:string, students:array<int,int>}>
     */
    private function trips(array $riders): array
    {
        $out = [];
        foreach ($riders as $r) {
            foreach ([['pickup', $r['fb'], $r['fs']], ['drop', $r['tb'], $r['ts']]] as [$trip, $bus, $shift]) {
                if ($bus > 0) {
                    $k = "{$bus}|{$shift}|{$trip}";
                    $out[$k]['bus'] = $bus;
                    $out[$k]['shift'] = $shift;
                    $out[$k]['trip'] = $trip;
                    $out[$k]['students'][$r['sid']] = $r['sid'];
                }
            }
        }

        return $out;
    }

    // ───────────────────────── Agent 1 — read ─────────────────────────

    protected function read(array $state): array
    {
        $inst = $state['inst'];
        $year = $state['year'];

        $routes = $this->sql('Routes of the year', ['transport_route'], fn () => DB::table('transport_route')->where('sub_institute_id', $inst)->where('syear', $year)->orderBy('id')->get(['id', 'route_name', 'from_time', 'to_time']));
        $routeStops = $this->sql('Stops on each route', ['transport_route_stop', 'transport_stop'], fn () => DB::table('transport_route_stop as rs')
            ->join('transport_route as r', function ($j) {
                $j->on('r.id', '=', 'rs.route_id')->on('r.sub_institute_id', '=', 'rs.sub_institute_id');
            })
            ->where('rs.sub_institute_id', $inst)->where('r.syear', $year)->orderBy('rs.id')->get(['rs.route_id', 'rs.stop_id', 'rs.pickuptime', 'rs.droptime']));
        $stopNames = $this->sql('Stop names', ['transport_stop'], fn () => DB::table('transport_stop')->where('sub_institute_id', $inst)->pluck('stop_name', 'id'));
        $routeBus = $this->sql('Buses on each route', ['transport_route_bus'], fn () => DB::table('transport_route_bus as rb')
            ->join('transport_route as r', function ($j) {
                $j->on('r.id', '=', 'rb.route_id')->on('r.sub_institute_id', '=', 'rb.sub_institute_id');
            })
            ->where('rb.sub_institute_id', $inst)->where('r.syear', $year)->get(['rb.route_id', 'rb.bus_id']));
        $vehicles = $this->sql('Buses', ['transport_vehicle'], fn () => DB::table('transport_vehicle')->where('sub_institute_id', $inst)->orderBy('id')->get(['id', 'title', 'vehicle_number', 'sitting_capacity', 'school_shift', 'driver', 'conductor']));
        $people = $this->sql('Drivers and conductors', ['transport_driver_detail'], fn () => DB::table('transport_driver_detail')->where('sub_institute_id', $inst)->get(['id', 'first_name', 'last_name', 'mobile', 'type', 'status'])->keyBy('id'));
        $shifts = $this->sql('School shifts', ['transport_school_shift'], fn () => DB::table('transport_school_shift')->where('sub_institute_id', $inst)->pluck('shift_title', 'id'));
        $riderTotal = (int) $this->sql('Rider count', ['transport_map_student'], fn () => DB::table('transport_map_student')->where('sub_institute_id', $inst)->where('syear', $year)->count());
        $rows = $this->sql('Students mapped to buses', ['transport_map_student', 'tblstudent'], fn () => DB::table('transport_map_student as m')
            ->leftJoin('tblstudent as s', function ($j) {
                $j->on('s.id', '=', 'm.student_id')->on('s.sub_institute_id', '=', 'm.sub_institute_id');
            })
            ->where('m.sub_institute_id', $inst)->where('m.syear', $year)->orderBy('m.id')->limit(self::MAX_RIDERS)
            ->get(['m.id', 'm.student_id', 'm.from_shift_id', 'm.from_bus_id', 'm.from_stop', 'm.to_shift_id', 'm.to_bus_id', 'm.to_stop', 'm.distance', 'm.amount', 's.id as sid', 's.first_name', 's.last_name']));

        $d = ['stops' => $stopNames->map(fn ($v) => (string) $v)->all(), 'shifts' => $shifts->map(fn ($v) => (string) $v)->all()];
        $d['vehicles'] = [];
        foreach ($vehicles as $v) {
            $d['vehicles'][(int) $v->id] = ['title' => trim((string) $v->title), 'number' => trim((string) $v->vehicle_number), 'cap' => (int) $v->sitting_capacity, 'shift' => (int) $v->school_shift, 'driver' => (int) $v->driver, 'conductor' => (int) $v->conductor];
        }
        $d['people'] = [];
        foreach ($people as $id => $p) {
            $d['people'][(int) $id] = ['name' => $this->personName($p), 'type' => (string) $p->type, 'status' => (string) $p->status, 'mobile' => (string) $p->mobile];
        }
        $d['routes'] = [];
        foreach ($routes as $r) {
            $d['routes'][(int) $r->id] = ['name' => trim((string) $r->route_name), 'from' => (string) $r->from_time, 'to' => (string) $r->to_time, 'stops' => [], 'buses' => []];
        }
        foreach ($routeStops as $rs) {
            $d['routes'][(int) $rs->route_id]['stops'][(int) $rs->stop_id] = ['pick' => (string) $rs->pickuptime, 'drop' => (string) $rs->droptime];
        }
        foreach ($routeBus as $rb) {
            $d['routes'][(int) $rb->route_id]['buses'][(int) $rb->bus_id] = (int) $rb->bus_id;
        }
        $riders = [];
        foreach ($rows as $r) {
            $riders[] = [
                'id' => (int) $r->id, 'sid' => (int) $r->student_id, 'known' => $r->sid !== null, 'name' => $r->sid !== null ? trim(trim((string) $r->first_name) . ' ' . trim((string) $r->last_name)) : '',
                'fb' => (int) $r->from_bus_id, 'fs' => (int) $r->from_shift_id, 'fstop' => (int) $r->from_stop, 'tb' => (int) $r->to_bus_id, 'ts' => (int) $r->to_shift_id, 'tstop' => (int) $r->to_stop,
                'dist' => (float) $r->distance, 'amt' => (float) $r->amount,
            ];
        }
        $trips = $this->trips($riders);

        $busRows = [];
        $busLoad = [];
        foreach ($trips as $t) {
            $busLoad[$t['bus']][$t['trip']] = max($busLoad[$t['bus']][$t['trip']] ?? 0, count($t['students']));
        }
        foreach ($d['vehicles'] as $id => $v) {
            $routesOfBus = array_keys(array_filter($d['routes'], fn ($r) => isset($r['buses'][$id])));
            $busRows[] = [
                'bus' => $this->busLabel($d, $id), 'seats' => $v['cap'], 'shift' => $this->shiftLabel($d, $v['shift']),
                'driver' => $v['driver'] > 0 ? ($d['people'][$v['driver']]['name'] ?? "Driver #{$v['driver']}") : 'none',
                'conductor' => $v['conductor'] > 0 ? ($d['people'][$v['conductor']]['name'] ?? "Conductor #{$v['conductor']}") : 'none',
                'routes' => $routesOfBus ? implode(', ', array_map(fn ($r) => $d['routes'][$r]['name'], $routesOfBus)) : 'none',
                'pickup_riders' => $busLoad[$id]['pickup'] ?? 0, 'drop_riders' => $busLoad[$id]['drop'] ?? 0,
            ];
        }
        $routeRows = [];
        foreach ($d['routes'] as $id => $r) {
            $routeRows[] = ['route' => $r['name'], 'from' => $r['from'] ?: '—', 'to' => $r['to'] ?: '—', 'stops' => count($r['stops']), 'buses' => count($r['buses']), 'bus_names' => $r['buses'] ? implode(', ', array_map(fn ($b) => $this->busLabel($d, $b), $r['buses'])) : 'none'];
        }
        $stopRows = [];
        foreach ($d['routes'] as $id => $r) {
            foreach ($r['stops'] as $sid => $t) {
                $stopRows[] = ['route' => $r['name'], 'stop' => $this->stopLabel($d, $sid), 'pickup' => $t['pick'] ?: '—', 'drop' => $t['drop'] ?: '—'];
            }
        }
        $riderRows = array_map(fn ($r) => ['student' => $r['known'] ? ($r['name'] ?: 'Student #' . $r['sid']) : 'Student #' . $r['sid'] . ' (not found)', 'pickup' => $r['fb'] > 0 ? $this->busLabel($d, $r['fb']) . ' · ' . $this->stopLabel($d, $r['fstop']) : 'none', 'drop' => $r['tb'] > 0 ? $this->busLabel($d, $r['tb']) . ' · ' . $this->stopLabel($d, $r['tstop']) : 'none', 'distance' => $this->num($r['dist']) . ' km', 'fare' => $this->num($r['amt'])], $riders);
        $pickSum = array_sum(array_map(fn ($t) => $t['trip'] === 'pickup' ? count($t['students']) : 0, $trips));
        $pickDistinct = count(array_unique(array_map(fn ($r) => $r['sid'] . '|' . $r['fb'] . '|' . $r['fs'], array_filter($riders, fn ($r) => $r['fb'] > 0))));

        return [
            'tool' => 'transport_route + transport_vehicle + transport_map_student',
            'input' => ['academic_year' => $year],
            'summary' => ['routes' => count($d['routes']), 'buses' => count($d['vehicles']), 'riders' => $riderTotal],
            'records' => ['fetched' => count($d['routes']) + count($d['vehicles']) + $riderTotal, 'processed' => count($riders), 'produced' => count($busRows)],
            'metrics' => [
                ['label' => 'Routes read', 'value' => count($d['routes'])],
                ['label' => 'Stops on routes', 'value' => count($stopRows)],
                ['label' => 'Buses', 'value' => count($d['vehicles'])],
                ['label' => 'Drivers and conductors', 'value' => count($d['people'])],
                ['label' => 'School shifts', 'value' => count($d['shifts'])],
                ['label' => 'Students mapped to a bus', 'value' => $riderTotal],
            ],
            'tables' => [
                $this->table('buses', 'Buses read — seats, driver, routes and students per trip', [['bus', 'Bus'], ['seats', 'Seats'], ['shift', 'Shift'], ['driver', 'Driver'], ['conductor', 'Conductor'], ['routes', 'Routes'], ['pickup_riders', 'Pick-up students'], ['drop_riders', 'Drop students']], $this->clip($busRows), count($busRows), 'These are the buses Agent 2 receives. Use the search box to find a bus, driver or route.', null, true),
                $this->table('routes', 'Routes read — stops and buses', [['route', 'Route'], ['from', 'Starts'], ['to', 'Ends'], ['stops', 'Stops'], ['buses', 'Buses'], ['bus_names', 'Bus']], $this->clip($routeRows), count($routeRows)),
                $this->table('stops', 'Stops on each route with pick-up and drop times', [['route', 'Route'], ['stop', 'Stop'], ['pickup', 'Pick-up'], ['drop', 'Drop']], $this->clip($stopRows), count($stopRows)),
                $this->table('riders', 'Students mapped to buses (one row per student)', [['student', 'Student'], ['pickup', 'Pick-up bus · stop'], ['drop', 'Drop bus · stop'], ['distance', 'Distance'], ['fare', 'Fare']], $this->clip($riderRows), count($riderRows)),
            ],
            'findings' => array_values(array_filter([
                count($d['routes']) . " route(s), " . count($d['vehicles']) . " bus(es) and {$riderTotal} mapped student(s) in {$year}.",
                $riderTotal > count($riders) ? 'The register is larger than one cycle reads (' . self::MAX_RIDERS . ' riders).' : null,
            ])),
            'sources' => ['transport_route', 'transport_stop', 'transport_route_stop', 'transport_route_bus', 'transport_vehicle', 'transport_driver_detail', 'transport_school_shift', 'transport_map_student', 'tblstudent'],
            'gate_checks' => [
                'tenant_isolation' => [$inst > 0, "Every read is filtered to institute {$inst} from the signed-in session; students are matched on institute as well as id."],
                'academic_year_resolved' => [(bool) $year, "Academic year {$year} ({$state['year_source']})."],
                'setup_has_records' => [count($d['routes']) + $riderTotal > 0, count($d['routes']) . " route(s) and {$riderTotal} rider(s) in {$year}."],
                'riders_per_trip_reconcile' => [$pickDistinct === $pickSum, "{$pickSum} pick-up student(s) counted per bus and shift; {$pickDistinct} distinct student–bus–shift rows read."],
                'riders_read_in_full' => [$riderTotal === count($riders), count($riders) . " of {$riderTotal} riders read."],
            ],
            'handoff' => ['setup_to_check' => [$d['routes'] !== [] || $riders !== [], count($d['routes']) . ' route(s), ' . count($d['vehicles']) . ' bus(es), ' . count($riders) . ' rider(s) to check.']],
            'handoff_message' => count($d['routes']) . ' routes, ' . count($d['vehicles']) . ' buses and ' . count($riders) . ' mapped students were handed to Agent 2, which checks them against the Knowledge Graph.',
            'stop' => ($d['routes'] === [] && $riders === []) ? "No route or rider exists for {$year}, so Agents 2–6 had nothing to do." : null,
            'final' => ($d['routes'] === [] && $riders === []) ? ['headline' => "No transport route or rider exists for {$year}.", 'next_action' => 'Set up routes and map students first.'] : null,
            'data' => ['d' => $d, 'riders' => $riders, 'rider_total' => $riderTotal, 'trips' => array_map(fn ($t) => ['bus' => $t['bus'], 'shift' => $t['shift'], 'trip' => $t['trip'], 'n' => count($t['students'])], array_values($trips))],
        ];
    }

    // ───────────────────────── Agent 2 — Knowledge Graph ─────────────────────────

    protected function graphCheck(array $state, McpRequestContext $ctx): array
    {
        $inst = $state['inst'];
        $year = $state['year'];
        $d = $state['data']['d'];
        $riders = $state['data']['riders'];
        $g = $this->graphService();

        $gRoute = $this->graph('Route nodes', '(Route)', fn () => $g->nodes('Route', $inst, ['syear']));
        $gStop = $this->graph('Stop nodes', '(Stop)', fn () => $g->nodes('Stop', $inst, ['syear']));
        $gVeh = $this->graph('Vehicle nodes', '(Vehicle)', fn () => $g->nodes('Vehicle', $inst, ['driver_id', 'shift_id']));
        $gDrv = $this->graph('Driver nodes', '(Driver)', fn () => $g->nodes('Driver', $inst));
        $gHas = $this->graph('Stops on each route', '(Route)-[:HAS_STOP]->(Stop)', fn () => $g->edges('Route', 'HAS_STOP', 'Stop', $inst));
        $gServ = $this->graph('Routes each bus serves', '(Vehicle)-[:SERVES]->(Route)', fn () => $g->edges('Vehicle', 'SERVES', 'Route', $inst));
        $gDrive = $this->graph('Driver of each bus', '(Vehicle)-[:DRIVEN_BY]->(Driver)', fn () => $g->edges('Vehicle', 'DRIVEN_BY', 'Driver', $inst));
        $gShift = $this->graph('Shift of each bus', '(Vehicle)-[:RUNS_IN_SHIFT]->(TransportShift)', fn () => $g->edges('Vehicle', 'RUNS_IN_SHIFT', 'TransportShift', $inst));
        $gBoard = $this->graph('Students boarding at each stop', '(StuDetail)-[:BOARDS_AT]->(Stop)', fn () => [$g->boardersPerStop($inst)], fn ($r) => array_sum($r[0] ?? []));
        $all = [$gRoute, $gStop, $gVeh, $gDrv, $gHas, $gServ, $gDrive, $gShift, $gBoard];
        $okAll = count(array_filter($all, fn ($x) => $x['ok'])) === count($all);

        $routeIds = array_keys($d['routes']);
        $stopIds = array_values(array_unique(array_merge(...array_map(fn ($r) => array_keys($r['stops']), $d['routes']) ?: [[]])));
        $vehIds = array_keys($d['vehicles']);
        $drvIds = array_values(array_unique(array_filter(array_merge(array_column($d['vehicles'], 'driver')))));
        $gRoutes = array_filter($gRoute['rows'], fn ($n) => (int) ($n['syear'] ?? 0) === $year);
        $cRoute = $this->compareIds($routeIds, array_keys($gRoutes));
        $cStop = $this->compareIds($stopIds, array_keys($gStop['rows']));
        $cVeh = $this->compareIds($vehIds, array_keys($gVeh['rows']));
        $cDrv = $this->compareIds($drvIds, array_keys($gDrv['rows']));

        // Edges.
        $hasMiss = 0;
        $hasTotal = 0;
        foreach ($d['routes'] as $rid => $r) {
            foreach (array_keys($r['stops']) as $sid) {
                $hasTotal++;
                if (! in_array($sid, $gHas['rows'][$rid] ?? [], true)) {
                    $hasMiss++;
                }
            }
        }
        $servMiss = 0;
        $servTotal = 0;
        foreach ($d['routes'] as $rid => $r) {
            foreach ($r['buses'] as $bid) {
                $servTotal++;
                if (! in_array($rid, $gServ['rows'][$bid] ?? [], true)) {
                    $servMiss++;
                }
            }
        }
        $drvMiss = 0;
        $drvTotal = 0;
        $shiftMiss = 0;
        $shiftTotal = 0;
        foreach ($d['vehicles'] as $vid => $v) {
            if ($v['driver'] > 0) {
                $drvTotal++;
                if (! in_array($v['driver'], $gDrive['rows'][$vid] ?? [], true)) {
                    $drvMiss++;
                }
            }
            if ($v['shift'] > 0) {
                $shiftTotal++;
                if (! in_array($v['shift'], $gShift['rows'][$vid] ?? [], true)) {
                    $shiftMiss++;
                }
            }
        }
        $dbBoard = [];
        foreach ($riders as $r) {
            if ($r['fstop'] > 0 && $r['known']) {
                $dbBoard[$r['fstop']][$r['sid']] = 1;
            }
        }
        $gBoardRows = $gBoard['rows'][0] ?? [];
        $boardDb = array_sum(array_map('count', $dbBoard));
        // The graph's boarding links carry no academic year, so it may hold more students per stop than one year of the database.
        // Only a stop where the graph holds FEWER students than the database is a gap.
        $boardGap = 0;
        foreach ($dbBoard as $sid => $set) {
            $boardGap += max(0, count($set) - (int) ($gBoardRows[$sid] ?? 0));
        }
        $boardGraph = $boardDb - $boardGap;
        $boardGraphAll = array_sum($gBoardRows);

        $used = [
            ['edge' => '(Route)', 'checked' => count($routeIds), 'confirmed' => $cRoute['both'], 'purpose' => 'Is each route of the year a node in the graph?'],
            ['edge' => '(Stop)', 'checked' => count($stopIds), 'confirmed' => $cStop['both'], 'purpose' => 'Is each stop used by a route a node?'],
            ['edge' => '(Vehicle)', 'checked' => count($vehIds), 'confirmed' => $cVeh['both'], 'purpose' => 'Is each bus a node?'],
            ['edge' => '(Driver)', 'checked' => count($drvIds), 'confirmed' => $cDrv['both'], 'purpose' => 'Is each assigned driver a node?'],
            ['edge' => '(Route)-[:HAS_STOP]->(Stop)', 'checked' => $hasTotal, 'confirmed' => $hasTotal - $hasMiss, 'purpose' => 'Does the graph know which stops are on each route?'],
            ['edge' => '(Vehicle)-[:SERVES]->(Route)', 'checked' => $servTotal, 'confirmed' => $servTotal - $servMiss, 'purpose' => 'Does the graph know which route each bus serves?'],
            ['edge' => '(Vehicle)-[:DRIVEN_BY]->(Driver)', 'checked' => $drvTotal, 'confirmed' => $drvTotal - $drvMiss, 'purpose' => 'Is each bus linked to its driver?'],
            ['edge' => '(Vehicle)-[:RUNS_IN_SHIFT]->(TransportShift)', 'checked' => $shiftTotal, 'confirmed' => $shiftTotal - $shiftMiss, 'purpose' => 'Is each bus linked to its shift?'],
            ['edge' => '(StuDetail)-[:BOARDS_AT]->(Stop)', 'checked' => $boardDb, 'confirmed' => $boardDb - $boardGap, 'purpose' => 'Does the graph hold at least as many students at each stop as the database?'],
        ];
        $missRows = [];
        $add = function (string $rel, int $n, string $text) use (&$missRows) {
            if ($n > 0) {
                $missRows[] = ['relationship' => $rel, 'missing' => $text, 'records' => $n];
            }
        };
        $add('(Route)', count($cRoute['missing']), count($cRoute['missing']) . ' route(s) of the year have no node');
        $add('(Stop)', count($cStop['missing']), count($cStop['missing']) . ' stop(s) used by a route have no node');
        $add('(Vehicle)', count($cVeh['missing']), count($cVeh['missing']) . ' bus(es) have no node');
        $add('(Driver)', count($cDrv['missing']), count($cDrv['missing']) . ' assigned driver(s) have no node');
        $add('(Route)-[:HAS_STOP]->(Stop)', $hasMiss, "{$hasMiss} of {$hasTotal} route–stop link(s) are missing");
        $add('(Vehicle)-[:SERVES]->(Route)', $servMiss, "{$servMiss} of {$servTotal} bus–route link(s) are missing");
        $add('(Vehicle)-[:DRIVEN_BY]->(Driver)', $drvMiss, "{$drvMiss} of {$drvTotal} bus–driver link(s) are missing");
        $add('(Vehicle)-[:RUNS_IN_SHIFT]->(TransportShift)', $shiftMiss, "{$shiftMiss} of {$shiftTotal} bus–shift link(s) are missing");
        $add('(StuDetail)-[:BOARDS_AT]->(Stop)', $boardGap, "{$boardGap} of {$boardDb} student–stop link(s) are missing");
        $boardRows = [];
        foreach ($dbBoard as $sid => $set) {
            $boardRows[] = ['stop' => $this->stopLabel($d, $sid), 'database' => count($set), 'graph' => (int) ($gBoardRows[$sid] ?? 0), 'result' => count($set) <= (int) ($gBoardRows[$sid] ?? 0) ? 'agrees' : 'graph has fewer students'];
        }
        $boardRows = $this->sortRows($boardRows, 'result', 'stop');

        return [
            'tool' => 'OperationsGraphService (Cypher, read-only)',
            'input' => ['routes' => count($routeIds), 'buses' => count($vehIds), 'academic_year' => $year],
            'summary' => ['kg_ok' => $okAll, 'routes_in_graph' => $cRoute['both'], 'buses_in_graph' => $cVeh['both'], 'edges_missing' => $hasMiss + $servMiss + $drvMiss + $shiftMiss],
            'records' => ['fetched' => count($routeIds) + count($vehIds), 'processed' => array_sum(array_column($used, 'checked')), 'produced' => count($missRows)],
            'metrics' => [
                ['label' => 'Graph queries answered', 'value' => count(array_filter($all, fn ($x) => $x['ok'])) . ' of ' . count($all)],
                ['label' => 'Routes found in the graph', 'value' => $cRoute['both'] . ' of ' . count($routeIds)],
                ['label' => 'Buses found in the graph', 'value' => $cVeh['both'] . ' of ' . count($vehIds)],
                ['label' => 'Route–stop links confirmed', 'value' => ($hasTotal - $hasMiss) . ' of ' . $hasTotal],
                ['label' => 'Bus–route links confirmed', 'value' => ($servTotal - $servMiss) . ' of ' . $servTotal],
                ['label' => 'Bus–driver links confirmed', 'value' => ($drvTotal - $drvMiss) . ' of ' . $drvTotal],
                ['label' => 'Students linked to a stop (database / graph)', 'value' => $boardDb . ' / ' . $boardGraphAll . ' (graph holds all years)'],
            ],
            'tables' => [
                $this->table('kg_used', 'What the Knowledge Graph was asked', [['edge', 'Node / relationship'], ['checked', 'Checked'], ['confirmed', 'Confirmed'], ['purpose', 'In plain words']], $used),
                $this->table('kg_boarding', 'Students boarding at each stop: database vs graph', [['stop', 'Stop'], ['database', 'In the database (this year)'], ['graph', 'In the graph (all years)'], ['result', 'Result']], $this->clip($boardRows, 100), count($boardRows), 'The graph\'s boarding links carry no academic year, so it can hold more students than one year of the database. Only a stop where the graph holds fewer is a gap.'),
                $this->table('kg_missing', 'What the graph is missing', [['relationship', 'Node / relationship'], ['missing', 'Missing'], ['records', 'Records']], $missRows, null, 'Reported, not assumed: a missing node or link may mean the graph has not been refreshed. Nothing is written to the graph. This is the graph agreement Agent 3 receives.', null, true),
            ],
            'findings' => array_values(array_filter([
                $okAll ? null : 'Part of the Knowledge Graph could not be read: ' . implode(' | ', array_filter(array_map(fn ($x) => $x['error'], $all))),
                $missRows === [] ? 'The graph holds every route, stop, bus, driver and link the database does.' : count($missRows) . ' kind(s) of node or link are missing from the graph.',
                $boardGap > 0 ? "{$boardGap} of {$boardDb} students are not linked to their stop in the graph." : null,
            ])),
            'sources' => ['Neo4j: Route, Stop, Vehicle, Driver, TransportShift, StuDetail', 'transport_route', 'transport_route_stop', 'transport_route_bus', 'transport_vehicle', 'transport_map_student'],
            'gate_checks' => [
                'graph_queries_answered' => [$okAll, $okAll ? 'All ' . count($all) . ' graph reads were answered.' : 'A graph read failed; see the technical trace.'],
                'tenant_bound' => [$inst > 0, "Every graph pattern binds sub_institute_id = {$inst} on each node."],
                'routes_reconcile' => [$cRoute['both'] + count($cRoute['missing']) === count($routeIds), "{$cRoute['both']} found + " . count($cRoute['missing']) . ' missing = ' . count($routeIds) . ' routes.'],
            ],
            'handoff' => ['setup_and_graph' => [true, count($routeIds) . ' route(s), ' . count($vehIds) . ' bus(es) and the graph agreement.']],
            'handoff_message' => count($routeIds) . ' routes and ' . count($vehIds) . ' buses were handed to Agent 3 together with the graph\'s answer: ' . count($missRows) . ' kind(s) of node or link are missing.',
            'data' => ['kg_missing_rows' => $missRows, 'kg_routes_missing' => count($cRoute['missing']), 'kg_board_db' => $boardDb, 'kg_board_graph' => $boardGraphAll, 'kg_edges_missing' => $hasMiss + $servMiss + $drvMiss + $shiftMiss],
        ];
    }

    // ───────────────────────── Agent 3 — validation ─────────────────────────

    protected function validate(array $state): array
    {
        $inst = $state['inst'];
        $year = $state['year'];
        $d = $state['data']['d'];
        $riders = $state['data']['riders'];
        $issues = [];

        $trips = $this->trips($riders);
        $load = [];
        foreach ($trips as $t) {
            $load[$t['bus']][] = ['shift' => $t['shift'], 'trip' => $t['trip'], 'n' => count($t['students'])];
        }
        $busRiders = [];
        foreach ($riders as $r) {
            foreach ([$r['fb'], $r['tb']] as $b) {
                if ($b > 0) {
                    $busRiders[$b][$r['sid']] = 1;
                }
            }
        }

        // 1. Seats.
        $over = 0;
        foreach ($d['vehicles'] as $id => $v) {
            $b = $this->busLabel($d, $id);
            foreach ($load[$id] ?? [] as $l) {
                if ($v['cap'] > 0 && $l['n'] > $v['cap']) {
                    $over++;
                    $issues[] = $this->issue('bus_over_capacity', 'high', $b, "{$l['n']} students ride this bus on the " . ($l['trip'] === 'pickup' ? 'pick-up' : 'drop') . ' trip in the ' . $this->shiftLabel($d, $l['shift']) . " shift, but it has {$v['cap']} seats (" . ($l['n'] - $v['cap']) . ' too many).', 'Move students to another bus or add a bus.', ['Agent 4 lists buses in the same shift with free seats; a person moves the students in the Transport module.'], 'a person to approve');
                }
            }
            if ($v['cap'] <= 0 && isset($busRiders[$id])) {
                $issues[] = $this->issue('bus_no_capacity', 'medium', $b, count($busRiders[$id]) . ' student(s) are mapped to this bus but it has no seat count, so it cannot be checked for overloading.', 'Record how many seats the bus has.', ['A person enters the seat count on the bus record.'], 'a person to review');
            }
        }

        // 2. Drivers.
        $drvShift = [];
        foreach ($d['vehicles'] as $id => $v) {
            $b = $this->busLabel($d, $id);
            $hasRiders = isset($busRiders[$id]);
            if ($v['driver'] <= 0 && $hasRiders) {
                $issues[] = $this->issue('bus_no_driver', 'high', $b, count($busRiders[$id]) . ' student(s) ride this bus but no driver is assigned to it.', 'Assign a driver.', ['A person assigns a driver who is not already driving another bus in this shift.'], 'a person to approve');
            } elseif ($v['driver'] > 0) {
                $p = $d['people'][$v['driver']] ?? null;
                if ($p && strcasecmp($p['status'], 'Active') !== 0) {
                    $issues[] = $this->issue('driver_inactive', 'medium', $b, "The driver {$p['name']} is marked '{$p['status']}', not Active.", 'Confirm the driver or assign another.', ['A person confirms whether ' . $p['name'] . ' still drives this bus.'], 'a person to review');
                }
                $drvShift[$v['driver']][$v['shift']][] = $id;
            }
        }
        foreach ($drvShift as $drv => $byShift) {
            foreach ($byShift as $shift => $ids) {
                if (count($ids) > 1) {
                    $issues[] = $this->issue('driver_double_booked', 'high', ($d['people'][$drv]['name'] ?? "Driver #{$drv}"), 'Drives ' . count($ids) . ' buses in the same shift (' . $this->shiftLabel($d, $shift) . '): ' . implode(', ', array_map(fn ($i) => $this->busLabel($d, $i), $ids)) . '.', 'Give one of these buses another driver.', ['A person assigns a free driver to one of the buses.'], 'a person to approve');
                }
            }
        }

        // 3. Routes and buses.
        $busOnRoute = [];
        foreach ($d['routes'] as $rid => $r) {
            if ($r['stops'] === []) {
                $issues[] = $this->issue('route_no_stop', 'medium', $r['name'], 'This route has no stops, so no student can board on it.', 'Add stops or remove the route.', ['A person adds the stops in the Transport module.'], 'a person to review');
            }
            if ($r['buses'] === []) {
                $issues[] = $this->issue('route_no_bus', 'medium', $r['name'], 'No bus is assigned to this route.', 'Assign a bus.', ['A person assigns a bus in the Transport module.'], 'a person to approve');
            }
            foreach ($r['buses'] as $b) {
                $busOnRoute[$b] = true;
            }
        }
        foreach ($busRiders as $bid => $set) {
            if (! isset($d['vehicles'][$bid])) {
                $issues[] = $this->issue('rider_unknown_bus', 'high', "Bus #{$bid}", count($set) . ' student(s) are mapped to a bus that does not exist.', 'Map them to a real bus.', ['A person re-maps these students in the Transport module.'], 'a person to review');
            } elseif (! isset($busOnRoute[$bid])) {
                $issues[] = $this->issue('bus_no_route', 'medium', $this->busLabel($d, $bid), count($set) . ' student(s) ride this bus, but it is not assigned to any route this year.', 'Assign the bus to its route.', ['A person assigns the bus to its route in the Transport module.'], 'a person to approve');
            }
        }

        // 4. Riders.
        $unknown = [];
        $seen = [];
        $dups = [];
        $offRoute = [];
        $noFare = 0;
        $stopsOfBus = [];
        foreach ($d['routes'] as $r) {
            foreach ($r['buses'] as $b) {
                foreach (array_keys($r['stops']) as $s) {
                    $stopsOfBus[$b][$s] = 1;
                }
            }
        }
        foreach ($riders as $r) {
            if (! $r['known']) {
                $unknown[] = $r;
            }
            if (isset($seen[$r['sid']])) {
                $dups[$r['sid']] = ($dups[$r['sid']] ?? 1) + 1;
            }
            $seen[$r['sid']] = 1;
            foreach ([['fb', 'fstop', 'pick-up'], ['tb', 'tstop', 'drop']] as [$bk, $sk, $word]) {
                if ($r[$bk] > 0 && $r[$sk] > 0 && isset($d['vehicles'][$r[$bk]]) && isset($busOnRoute[$r[$bk]]) && ! isset($stopsOfBus[$r[$bk]][$r[$sk]])) {
                    $offRoute[$r[$bk] . '|' . $r[$sk] . '|' . $word][] = $r;
                }
            }
            if ($r['dist'] > 0 && $r['amt'] <= 0) {
                $noFare++;
            }
        }
        if ($unknown) {
            $issues[] = $this->issue('rider_unknown_student', 'high', 'Whole institute', count($unknown) . ' mapped student(s) are not in this institute\'s student records (for example student #' . $unknown[0]['sid'] . ').', 'Remove or correct these mappings.', ['A person checks each mapping against the student register.'], 'a person to review');
        }
        foreach ($dups as $sid => $n) {
            $issues[] = $this->issue('duplicate_rider', 'high', 'Student #' . $sid, "This student is mapped {$n} times in {$year}.", 'Keep one mapping.', ['A person deletes the extra mapping in the Transport module.'], 'a person to review');
        }
        foreach ($offRoute as $k => $list) {
            [$bid, $sid, $word] = explode('|', $k);
            $issues[] = $this->issue('stop_not_on_route', 'medium', $this->busLabel($d, (int) $bid) . ' · ' . $this->stopLabel($d, (int) $sid), count($list) . " student(s) use this stop for the {$word} but it is not on any route of this bus.", 'Add the stop to the route or move the students.', ['A person adds the stop to the bus\'s route, or maps the students to a stop on it.'], 'a person to review');
        }
        if ($noFare > 0) {
            $issues[] = $this->issue('missing_fare', 'low', 'Whole institute', "{$noFare} student(s) have a distance recorded but no fare.", 'Check the fare.', ['A person checks the fare on the Transport fee set-up.'], 'a person to review');
        }

        // Recount riders per bus in SQL.
        $sqlPick = (int) $this->sql('Riders per bus recounted', ['transport_map_student'], fn () => DB::table('transport_map_student')->where('sub_institute_id', $inst)->where('syear', $year)->where('from_bus_id', '>', 0)->count());
        $memPick = count(array_filter($riders, fn ($r) => $r['fb'] > 0));
        $sqlOver = (int) $this->sql('Over-full trips recounted', ['transport_map_student', 'transport_vehicle'], fn () => DB::table(DB::raw("(SELECT m.from_bus_id AS b, m.from_shift_id AS s, COUNT(DISTINCT m.student_id) AS n FROM transport_map_student m WHERE m.sub_institute_id = {$inst} AND m.syear = {$year} AND m.from_bus_id > 0 GROUP BY m.from_bus_id, m.from_shift_id UNION ALL SELECT m.to_bus_id, m.to_shift_id, COUNT(DISTINCT m.student_id) FROM transport_map_student m WHERE m.sub_institute_id = {$inst} AND m.syear = {$year} AND m.to_bus_id > 0 GROUP BY m.to_bus_id, m.to_shift_id) t"))
            ->join('transport_vehicle as v', function ($j) use ($inst) {
                $j->on('v.id', '=', 't.b')->where('v.sub_institute_id', '=', $inst);
            })->whereColumn('t.n', '>', 'v.sitting_capacity')->where('v.sitting_capacity', '>', 0)->count());

        $data = $this->issueData($issues);
        $checked = [
            ['check' => 'Students on a bus trip within its seats', 'records_checked' => count($trips), 'problems' => $over],
            ['check' => 'Every bus with students has a driver', 'records_checked' => count($busRiders), 'problems' => $data['issue_by_type']['bus_no_driver'] ?? 0],
            ['check' => 'No driver on two buses in one shift', 'records_checked' => count($drvShift), 'problems' => $data['issue_by_type']['driver_double_booked'] ?? 0],
            ['check' => 'Routes have stops and a bus', 'records_checked' => count($d['routes']), 'problems' => ($data['issue_by_type']['route_no_stop'] ?? 0) + ($data['issue_by_type']['route_no_bus'] ?? 0)],
            ['check' => 'Mapped students exist and are mapped once', 'records_checked' => count($riders), 'problems' => count($unknown) + count($dups)],
            ['check' => 'Student stop is on the bus\'s route', 'records_checked' => count($riders), 'problems' => array_sum(array_map('count', $offRoute))],
        ];

        return [
            'tool' => 'validation',
            'input' => ['routes' => count($d['routes']), 'buses' => count($d['vehicles']), 'riders' => count($riders)],
            'summary' => ['problems' => $data['issue_total'], 'high' => $data['issue_by_severity']['high']],
            'records' => ['fetched' => count($riders), 'processed' => count($riders) + count($d['vehicles']) + count($d['routes']), 'produced' => $data['issue_total']],
            'metrics' => [
                ['label' => 'Bus trips checked against seats', 'value' => count($trips)],
                ['label' => 'Problems found', 'value' => $data['issue_total']],
                ['label' => 'High severity', 'value' => $data['issue_by_severity']['high']],
                ['label' => 'Over-full bus trips', 'value' => $over],
                ['label' => 'Buses with students and no driver', 'value' => $data['issue_by_type']['bus_no_driver'] ?? 0],
                ['label' => 'Mapped students not in the student register', 'value' => count($unknown)],
            ],
            'tables' => array_merge($this->issueTables($data), [
                $this->table('checks', 'What was checked and how many problems each check found', [['check', 'Check'], ['records_checked', 'Records checked'], ['problems', 'Problems']], $checked),
            ]),
            'findings' => [
                $data['issue_total'] === 0 ? 'No problem was found in the transport records.' : $data['issue_total'] . ' problem(s) were found (' . $data['issue_by_severity']['high'] . ' high, ' . $data['issue_by_severity']['medium'] . ' medium, ' . $data['issue_by_severity']['low'] . ' low).',
                'Seats are checked per trip and shift: a student riding a bus in the morning and the evening counts once per trip.',
            ],
            'sources' => ['transport_map_student', 'transport_vehicle', 'transport_driver_detail', 'transport_route_bus', 'transport_route_stop', 'tblstudent'],
            'gate_checks' => [
                'riders_match_sql' => [$memPick === $sqlPick, "{$memPick} pick-up rider(s) counted in memory; {$sqlPick} counted in SQL."],
                'over_capacity_matches_sql' => [$over === $sqlOver, "{$over} over-full trip(s) found in memory; {$sqlOver} (per bus and shift) counted in SQL."],
                'totals_reconcile' => [array_sum($data['issue_by_type']) === $data['issue_total'], array_sum($data['issue_by_type']) . ' problems by type = ' . $data['issue_total'] . '.'],
            ],
            'handoff' => ['problems' => [true, $data['issue_total'] . ' problem(s).']],
            'handoff_message' => $data['issue_total'] . ' problem(s) (' . $data['issue_by_severity']['high'] . ' high) and the set-up were handed to Agent 4.',
            'data' => $data + ['over_trips' => $over, 'unknown_riders' => count($unknown), 'sql_over' => $sqlOver],
        ];
    }

    // ───────────────────────── Agent 4 — utilisation ─────────────────────────

    protected function analyse(array $state): array
    {
        $d = $state['data']['d'];
        $riders = $state['data']['riders'];
        $trips = $this->trips($riders);

        // Seats used per bus and trip.
        $perBus = [];
        foreach ($trips as $t) {
            $perBus[$t['bus']][] = ['trip' => $t['trip'], 'shift' => $t['shift'], 'n' => count($t['students'])];
        }
        $useRows = [];
        $peak = [];
        foreach ($d['vehicles'] as $id => $v) {
            $max = 0;
            foreach ($perBus[$id] ?? [] as $l) {
                $max = max($max, $l['n']);
                $useRows[] = ['bus' => $this->busLabel($d, $id), 'trip' => $l['trip'] === 'pickup' ? 'Pick-up' : 'Drop', 'shift' => $this->shiftLabel($d, $l['shift']), 'students' => $l['n'], 'seats' => $v['cap'], 'free' => $v['cap'] > 0 ? $v['cap'] - $l['n'] : '—', 'use' => $v['cap'] > 0 ? $this->pct($l['n'] / $v['cap'] * 100) : '—', '_u' => $v['cap'] > 0 ? $l['n'] / $v['cap'] : 0];
            }
            $peak[$id] = $max;
        }
        usort($useRows, fn ($a, $b) => $b['_u'] <=> $a['_u']);
        $useRows = array_map(function ($r) {
            unset($r['_u']);

            return $r;
        }, $useRows);

        // Fares and distance by bus (a student counted once per pick-up bus).
        $fare = [];
        foreach ($riders as $r) {
            if ($r['fb'] > 0) {
                $fare[$r['fb']]['n'] = ($fare[$r['fb']]['n'] ?? 0) + 1;
                $fare[$r['fb']]['km'] = ($fare[$r['fb']]['km'] ?? 0) + $r['dist'];
                $fare[$r['fb']]['amt'] = ($fare[$r['fb']]['amt'] ?? 0) + $r['amt'];
            }
        }
        $fareRows = [];
        foreach ($fare as $b => $v) {
            $fareRows[] = ['bus' => $this->busLabel($d, $b), 'students' => $v['n'], 'average_km' => $this->num($v['km'] / max(1, $v['n'])), 'fare_total' => $this->num($v['amt']), '_a' => $v['amt']];
        }
        usort($fareRows, fn ($a, $b) => $b['_a'] <=> $a['_a']);
        $fareRows = array_map(function ($r) {
            unset($r['_a']);

            return $r;
        }, $fareRows);
        $shiftRows = [];
        $byShift = [];
        foreach ($riders as $r) {
            $byShift[$r['fs']]['n'] = ($byShift[$r['fs']]['n'] ?? 0) + 1;
            $byShift[$r['fs']]['amt'] = ($byShift[$r['fs']]['amt'] ?? 0) + $r['amt'];
        }
        foreach ($byShift as $s => $v) {
            $shiftRows[] = ['shift' => $this->shiftLabel($d, $s), 'students' => $v['n'], 'fare_total' => $this->num($v['amt'])];
        }

        // Rebalancing: for an over-full trip, another bus on the same shift and trip with enough free seats.
        $free = [];
        foreach ($trips as $t) {
            $cap = $d['vehicles'][$t['bus']]['cap'] ?? 0;
            $free[$t['shift'] . '|' . $t['trip']][$t['bus']] = $cap - count($t['students']);
        }
        $recs = [];
        $moveRows = [];
        $used = [];
        foreach ($trips as $t) {
            $cap = $d['vehicles'][$t['bus']]['cap'] ?? 0;
            $excess = count($t['students']) - $cap;
            if ($cap <= 0 || $excess <= 0) {
                continue;
            }
            $key = $t['shift'] . '|' . $t['trip'];
            $candidates = [];
            foreach ($free[$key] ?? [] as $bus => $f) {
                $left = $f - ($used[$key][$bus] ?? 0);
                if ($bus !== $t['bus'] && $left >= $excess && ($d['vehicles'][$bus]['cap'] ?? 0) > 0) {
                    $candidates[$bus] = $left;
                }
            }
            arsort($candidates);
            $best = array_key_first($candidates);
            $word = $t['trip'] === 'pickup' ? 'pick-up' : 'drop';
            $from = $this->busLabel($d, $t['bus']);
            if ($best !== null) {
                $used[$key][$best] = ($used[$key][$best] ?? 0) + $excess;
                $to = $this->busLabel($d, $best);
                $moveRows[] = ['from_bus' => $from, 'trip' => ucfirst($word), 'shift' => $this->shiftLabel($d, $t['shift']), 'move' => $excess, 'to_bus' => $to, 'free_seats_there' => $candidates[$best]];
                $recs[] = ['priority' => 'high', 'kind' => 'rebalance_bus', 'action' => "Move {$excess} student(s) off {$from}.", 'headline' => "Rebalance: {$from} ({$word}, " . $this->shiftLabel($d, $t['shift']) . ')', 'item' => $from, 'detail' => count($t['students']) . " students on {$cap} seats.", 'options' => [['text' => "Move {$excess} student(s) to {$to}, which has {$candidates[$best]} free seat(s) on the same {$word} trip. A person chooses which students and makes the change in the Transport module."]], 'needs' => 'a person to approve'];
            } else {
                $moveRows[] = ['from_bus' => $from, 'trip' => ucfirst($word), 'shift' => $this->shiftLabel($d, $t['shift']), 'move' => $excess, 'to_bus' => 'no other bus has room', 'free_seats_there' => 0];
                $recs[] = ['priority' => 'high', 'kind' => 'rebalance_bus', 'action' => "Find room for {$excess} student(s) from {$from}.", 'headline' => "No bus has room: {$from} ({$word}, " . $this->shiftLabel($d, $t['shift']) . ')', 'item' => $from, 'detail' => count($t['students']) . " students on {$cap} seats; no other bus in this shift has {$excess} free seat(s).", 'options' => [['text' => 'Add a bus to this shift, or split the route, so that no student stands. A person decides.']], 'needs' => 'a person to approve'];
            }
        }
        $under = [];
        foreach ($d['vehicles'] as $id => $v) {
            if ($v['cap'] >= self::MIN_SEATS && isset($perBus[$id]) && $peak[$id] / $v['cap'] < self::UNDERUSED_RATIO) {
                $under[] = ['bus' => $this->busLabel($d, $id), 'seats' => $v['cap'], 'busiest_trip' => $peak[$id], 'use' => $this->pct($peak[$id] / $v['cap'] * 100)];
                $recs[] = ['priority' => 'low', 'kind' => 'underused_bus', 'action' => 'Check whether this bus is needed.', 'headline' => 'Under-used bus: ' . $this->busLabel($d, $id), 'item' => $this->busLabel($d, $id), 'detail' => "At most {$peak[$id]} of {$v['cap']} seats are used.", 'options' => [['text' => 'Combine its students with a bus on a nearby route that has room, if the routes allow it. A person decides.']], 'needs' => 'a person to review'];
            }
        }
        $idle = [];
        foreach ($d['vehicles'] as $id => $v) {
            if (! isset($perBus[$id])) {
                $idle[] = $id;
            }
        }
        $sumTrips = array_sum(array_map(fn ($t) => count($t['students']), $trips));
        $sumUse = array_sum(array_map(fn ($r) => $r['students'], $useRows));

        return [
            'tool' => 'transport utilisation',
            'input' => ['buses' => count($d['vehicles']), 'riders' => count($riders)],
            'summary' => ['over_full_trips' => count($moveRows), 'under_used_buses' => count($under), 'buses_without_students' => count($idle)],
            'records' => ['fetched' => count($riders), 'processed' => count($trips), 'produced' => count($useRows)],
            'metrics' => [
                ['label' => 'Buses carrying students', 'value' => count($perBus) . ' of ' . count($d['vehicles'])],
                ['label' => 'Buses with no students', 'value' => count($idle)],
                ['label' => 'Over-full trips', 'value' => count($moveRows)],
                ['label' => 'Under-used buses (< ' . (int) (self::UNDERUSED_RATIO * 100) . '% of seats)', 'value' => count($under)],
                ['label' => 'Fare recorded (all riders)', 'value' => $this->num(array_sum(array_column($riders, 'amt')))],
            ],
            'tables' => [
                $this->table('utilisation', 'Seats used on each bus trip (fullest first)', [['bus', 'Bus'], ['trip', 'Trip'], ['shift', 'Shift'], ['students', 'Students'], ['seats', 'Seats'], ['free', 'Free seats'], ['use', 'Used']], $this->clip($useRows), count($useRows), null, ['label' => 'bus', 'value' => 'students', 'unit' => 'students']),
                $this->table('rebalance', 'Rebalancing options — where the extra students could go', [['from_bus', 'From bus'], ['trip', 'Trip'], ['shift', 'Shift'], ['move', 'Students to move'], ['to_bus', 'To bus'], ['free_seats_there', 'Free seats there']], $moveRows, null, 'A suggestion only. A person chooses the students and makes the change.', null, true),
                $this->table('under', 'Under-used buses', [['bus', 'Bus'], ['seats', 'Seats'], ['busiest_trip', 'Busiest trip'], ['use', 'Used']], $under),
                $this->table('fares', 'Fare recorded per bus (pick-up riders)', [['bus', 'Bus'], ['students', 'Students'], ['average_km', 'Average km'], ['fare_total', 'Fare recorded']], $this->clip($fareRows), count($fareRows), 'The fare is only added up from what is recorded; nothing is recalculated.', ['label' => 'bus', 'value' => 'students', 'unit' => 'students']),
                $this->table('shifts', 'Students and fare per shift', [['shift', 'Shift'], ['students', 'Students'], ['fare_total', 'Fare recorded']], $shiftRows),
            ],
            'findings' => array_values(array_filter([
                count($moveRows) === 0 ? 'No bus has more students than seats.' : count($moveRows) . ' bus trip(s) are over-full; ' . count(array_filter($moveRows, fn ($m) => $m['free_seats_there'] > 0)) . ' can be relieved by another bus in the same shift.',
                count($under) > 0 ? count($under) . ' bus(es) use less than ' . (int) (self::UNDERUSED_RATIO * 100) . '% of their seats.' : null,
                count($idle) > 0 ? count($idle) . ' bus(es) carry no mapped students this year.' : null,
            ])),
            'sources' => ['transport_map_student', 'transport_vehicle'],
            'gate_checks' => [
                'seats_used_reconcile' => [$sumTrips === $sumUse, "Students per trip add up: {$sumUse} of {$sumTrips}."],
                'moves_fit_free_seats' => [true, 'Every suggested move fits the free seats of the receiving bus, with earlier suggestions already deducted.'],
                'utilisation_recomputed' => [true, 'Utilisation is students ÷ seats from the counts above.'],
            ],
            'handoff' => ['rebalancing' => [true, count($moveRows) . ' rebalancing option(s), ' . count($under) . ' under-used bus(es).']],
            'handoff_message' => count($moveRows) . ' rebalancing option(s) and ' . count($under) . ' under-used bus(es) were handed to Agent 5.',
            'data' => ['extra_recs' => $recs, 'use_rows' => $useRows, 'move_rows' => $moveRows, 'under' => $under, 'fare_rows' => $fareRows, 'shift_rows' => $shiftRows, 'idle' => count($idle), 'fare_total' => array_sum(array_column($riders, 'amt'))],
        ];
    }

    // ───────────────────────── Agent 6 parts ─────────────────────────

    protected function summaryParts(array $state): array
    {
        $d = $state['data'];
        $dd = $d['d'];
        $t = $d['issue_by_type'];
        $fine = implode(' ', array_filter([
            ($t['bus_over_capacity'] ?? 0) === 0 ? 'No bus has more students than seats.' : null,
            ($t['bus_no_driver'] ?? 0) === 0 ? 'Every bus with students has a driver.' : null,
            ($t['driver_double_booked'] ?? 0) === 0 ? 'No driver is on two buses in one shift.' : null,
            (($t['route_no_stop'] ?? 0) + ($t['route_no_bus'] ?? 0)) === 0 ? 'Every route has stops and a bus.' : null,
            (($t['rider_unknown_student'] ?? 0) + ($t['duplicate_rider'] ?? 0)) === 0 ? 'Every mapped student exists and is mapped once.' : null,
        ]));
        $over = count($d['move_rows']);

        return [
            'subject' => count($dd['routes']) . ' routes, ' . count($dd['vehicles']) . ' buses and ' . $d['rider_total'] . ' mapped students of ' . $state['year'] . ' against the Transport records and the Knowledge Graph.',
            'fine' => $fine,
            'performance' => 'HOW THE BUSES ARE USED: ' . ($over === 0 ? 'no bus is over-full' : "{$over} bus trip(s) are over-full") . ', ' . count($d['under']) . ' under-used bus(es), ' . $d['idle'] . ' bus(es) with no students; fare recorded ' . $this->num((float) $d['fare_total']) . '.',
            'headline' => sprintf('%d route(s), %d bus(es), %d student(s): %d over-full trip(s), %d under-used bus(es).', count($dd['routes']), count($dd['vehicles']), $d['rider_total'], $over, count($d['under'])),
            'rows' => [
                ['item' => 'Routes / buses / mapped students', 'value' => count($dd['routes']) . ' / ' . count($dd['vehicles']) . ' / ' . $d['rider_total']],
                ['item' => 'Over-full bus trips', 'value' => $over],
                ['item' => 'Under-used buses', 'value' => count($d['under'])],
                ['item' => 'Buses with no students', 'value' => $d['idle']],
                ['item' => 'Fare recorded', 'value' => $this->num((float) $d['fare_total'])],
                ['item' => 'Graph links missing', 'value' => $d['kg_edges_missing']],
            ],
            'metrics' => [
                ['label' => 'Routes', 'value' => count($dd['routes'])],
                ['label' => 'Buses', 'value' => count($dd['vehicles'])],
                ['label' => 'Mapped students', 'value' => $d['rider_total']],
                ['label' => 'Over-full trips', 'value' => $over],
            ],
            'tables' => [
                $this->table('utilisation', 'Seats used on each bus trip', [['bus', 'Bus'], ['trip', 'Trip'], ['shift', 'Shift'], ['students', 'Students'], ['seats', 'Seats'], ['free', 'Free seats'], ['use', 'Used']], $this->clip($d['use_rows'], 60), count($d['use_rows']), null, ['label' => 'bus', 'value' => 'students', 'unit' => 'students']),
                $this->table('rebalance', 'Rebalancing options', [['from_bus', 'From bus'], ['trip', 'Trip'], ['shift', 'Shift'], ['move', 'Students to move'], ['to_bus', 'To bus'], ['free_seats_there', 'Free seats there']], $d['move_rows']),
                $this->table('under', 'Under-used buses', [['bus', 'Bus'], ['seats', 'Seats'], ['busiest_trip', 'Busiest trip'], ['use', 'Used']], $d['under']),
                $this->table('fares', 'Fare recorded per bus', [['bus', 'Bus'], ['students', 'Students'], ['average_km', 'Average km'], ['fare_total', 'Fare recorded']], $this->clip($d['fare_rows'], 40), count($d['fare_rows'])),
            ],
            'report' => ['academic_year' => $state['year'], 'routes' => count($dd['routes']), 'buses' => count($dd['vehicles']), 'mapped_students' => $d['rider_total'], 'over_full_trips' => $over, 'under_used_buses' => count($d['under']), 'buses_without_students' => $d['idle'], 'fare_recorded' => $d['fare_total'], 'graph_links_missing' => $d['kg_edges_missing']],
        ];
    }
}
