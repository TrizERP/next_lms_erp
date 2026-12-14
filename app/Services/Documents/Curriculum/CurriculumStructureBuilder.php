<?php

namespace App\Services\Documents\Curriculum;

/**
 * Turns the offline PDF engine's JSON (schema scholar.pdf-extraction) into a curriculum structure
 * proposal: chapters (themes / units / chapters / modules - whatever the document calls them),
 * outline topics, periods, curricular goals, competencies and learning-outcome bullets.
 *
 * Nothing here is generated: every value is text that was read from the PDF, and every chapter
 * records the page it came from. The builder never touches the database. What it cannot read with
 * confidence is reported in `validation` so the reviewer decides, instead of being guessed.
 *
 * It does not assume a layout. It looks for a table whose rows start with a serial number followed
 * by a title, reads column roles from the header text when there is one (English keywords) and
 * falls back to column order otherwise, and joins rows that continue across page breaks. If a
 * document has no such table it falls back to "Unit 1: ..." / "Chapter 2 - ..." heading lines.
 */
final class CurriculumStructureBuilder
{
    public const VERSION = '1.2.0';

    // Words that name a unit, a chapter and a numbered section, in English, Hindi and Gujarati. The structure is read
    // from the table layout and from these words, never from a fixed subject, standard or chapter count.
    private const UNIT_WORDS = 'unit|इकाई|एकक|એકમ';
    private const CHAPTER_WORDS = 'chapter|theme|module|lesson|topic|अध्याय|पाठ|प्रकरण|थीम|પ્રકરણ|પાઠ|થીમ';
    private const SECTION_WORDS = 'part|section|semester|term|book|भाग|खंड|खण्ड|सत्र|ભાગ|વિભાગ|ખંડ';
    private const PERIOD_WORDS = 'hours?|hrs?|periods?|घंटे|घण्टे|घंटा|कालांश|પિરિયડ|કલાકો|કલાક|તાસ';

    private const ROMAN = ['I' => 1, 'V' => 5, 'X' => 10, 'L' => 50, 'C' => 100];

    /**
     * @param array<string,mixed> $doc decoded engine JSON
     * @return array<string,mixed>
     */
    public function build(array $doc, string $fileName = ''): array
    {
        $pages = array_values(array_filter((array) ($doc['pages'] ?? []), 'is_array'));
        $hints = $this->documentHints($pages, $fileName);

        $this->ignored = [];
        $this->logical = array_values(array_filter((array) ($doc['logicalTables'] ?? []), 'is_array'));
        $chapters = $this->chaptersFromTables($pages);
        $method = 'table';
        if (count($chapters) < 2) {
            $fallback = $this->chaptersFromHeadings($pages);
            if (count($fallback) > count($chapters)) {
                $chapters = $fallback;
                $method = 'headings';
            }
        }

        $chapters = $this->finaliseChapters($chapters);
        $reviewPages = array_values(array_map('intval', (array) ($doc['integrity']['pages']['review_required'] ?? [])));
        foreach ($chapters as &$chapter) {
            $hit = array_values(array_intersect($reviewPages, (array) $chapter['pages']));
            if ($hit !== []) {
                $chapter['review_pages'] = $hit;
                $chapter['warnings'][] = sprintf(
                    'Page %s: the independent OCR reading differs from the text layer. The text layer was used; compare the wording with the PDF.',
                    implode(', ', $hit)
                );
            }
        }
        unset($chapter);
        [$goals, $competencies] = $this->definitions($pages);
        $this->attachOutcomeCodes($chapters, $competencies);

        $validation = $this->validate($chapters, $method);

        return [
            'builder_version' => self::VERSION,
            'method' => $method,
            'source' => [
                'sha256' => $doc['source']['sha256'] ?? null,
                'file_name' => $doc['source']['fileName'] ?? $fileName,
                'pages' => count($pages),
            ],
            'document' => $hints,
            'chapters' => $chapters,
            'goals' => $goals,
            'competencies' => $competencies,
            'validation' => $validation,
        ];
    }

    // ---------------------------------------------------------------- hints

    /** @return array<string,mixed> */
    private function documentHints(array $pages, string $fileName): array
    {
        $text = '';
        foreach (array_slice($pages, 0, 2) as $p) {
            foreach (array_slice((array) ($p['blocks'] ?? []), 0, 6) as $b) {
                $text .= ' ' . (string) ($b['text'] ?? '');
            }
        }
        $text = $this->digits($this->squash($text . ' ' . $fileName));

        $class = null;
        if (preg_match('/(?:\b(?:class|grade|standard|std)|कक्षा|ધોરણ)\s*[-–:.]?\s*([IVXLC]{1,5}|\d{1,2})(?![\p{L}\p{N}])/iu', $text, $m)) {
            $class = ctype_digit($m[1]) ? (int) $m[1] : $this->roman(strtoupper($m[1]));
        }
        $year = null;
        $yearLabel = null;
        if (preg_match('/\b(20\d{2})\s*[-–\/]\s*(\d{2,4})\b/', $text, $m)) {
            $year = (int) $m[1];
            $yearLabel = $m[1] . '-' . substr($m[2], -2);
        }
        $subject = null;
        foreach (array_slice($pages, 0, 1) as $p) {
            foreach (array_slice((array) ($p['blocks'] ?? []), 0, 8) as $b) {
                $line = $this->squash((string) ($b['text'] ?? ''));
                if (preg_match('/^(.{3,80}?)\s+subject\s*code/i', $line, $m)) {
                    $subject = trim($m[1], " -–:#");
                    break 2;
                }
            }
        }
        $code = preg_match('/subject\s*code\s*[-–:]?\s*(\d{2,4})/i', $text, $m) ? $m[1] : null;

        return [
            'title' => $this->firstHeading($pages),
            'standard_number' => $class > 0 ? $class : null,
            'subject_hint' => $subject,
            'subject_code' => $code,
            'academic_year_label' => $yearLabel,
            'syear' => $year,
        ];
    }

    private function firstHeading(array $pages): ?string
    {
        foreach (array_slice($pages, 0, 1) as $p) {
            foreach ((array) ($p['blocks'] ?? []) as $b) {
                if (($b['type'] ?? '') === 'heading' && trim((string) ($b['text'] ?? '')) !== '') {
                    return mb_substr($this->squash((string) $b['text']), 0, 200);
                }
            }
        }

        return null;
    }

    private function roman(string $s): ?int
    {
        $total = 0;
        $prev = 0;
        foreach (array_reverse(str_split($s)) as $ch) {
            $v = self::ROMAN[$ch] ?? null;
            if ($v === null) {
                return null;
            }
            $total += $v < $prev ? -$v : $v;
            $prev = max($prev, $v);
        }

        return $total > 0 ? $total : null;
    }

    // ---------------------------------------------------------------- table path

    /**
     * @return list<array<string,mixed>> raw chapters (before cleaning)
     */
    private function chaptersFromTables(array $pages): array
    {
        $tables = [];
        $blocksByPage = [];
        $itemsByPage = [];
        foreach ($pages as $p) {
            $pn = (int) ($p['pageNumber'] ?? 0);
            $blocksByPage[$pn] = (array) ($p['blocks'] ?? []);
            $itemsByPage[$pn] = (array) ($p['textItems'] ?? []);
            foreach ((array) ($p['tables'] ?? []) as $t) {
                $tables[(string) ($t['id'] ?? '')] = $t + ['page' => $pn];
            }
        }
        if ($tables === []) {
            return [];
        }

        return $this->walkStreams($tables, $blocksByPage, $itemsByPage, [], []);
    }

    /** Logical (cross-page) tables reported by the engine; set by build(). */
    private array $logical = [];

    /** @var list<array<string,mixed>> numbered rows skipped because they broke the chapter sequence */
    private array $ignored = [];

    private function walkStreams(array $tables, array $blocksByPage, array $itemsByPage, array $streams, array $used): array
    {
        foreach ($this->logical as $lt) {
            $ids = array_values(array_filter((array) ($lt['tableIds'] ?? []), fn ($id) => isset($tables[$id])));
            if ($ids !== []) {
                $streams[] = $ids;
                foreach ($ids as $id) {
                    $used[$id] = true;
                }
            }
        }
        foreach ($tables as $id => $_t) {
            if (!isset($used[$id])) {
                $streams[] = [$id];
            }
        }
        usort($streams, fn ($a, $b) => [$tables[$a[0]]['page'], $tables[$a[0]]['bbox'][1] ?? 0] <=> [$tables[$b[0]]['page'], $tables[$b[0]]['bbox'][1] ?? 0]);

        $chapters = [];
        $part = null;
        foreach ($streams as $ids) {
            $roles = null;
            $last = null;
            $lastNo = 0;
            $fresh = true; // a new table, part or header may restart numbering
            $startCount = count($chapters);
            $headerSeen = false;
            $curUnit = null;
            // A "Part 1" or "Section A" line just above the table names the part its numbering belongs to.
            $above = $this->partAbove($tables[$ids[0]], $blocksByPage[(int) $tables[$ids[0]]['page']] ?? []);
            if ($above !== null) {
                $part = $above;
            }
            foreach ($ids as $tid) {
                $t = $tables[$tid];
                $page = (int) $t['page'];
                $edges = $this->columnEdges($t);
                foreach ((array) ($t['rows'] ?? []) as $row) {
                    $cells = array_map(fn ($c) => $this->squash((string) $c), (array) $row);
                    $nonEmpty = array_values(array_filter($cells, fn ($c) => $c !== ''));
                    if ($nonEmpty === []) {
                        continue;
                    }
                    if (count($nonEmpty) === 1 && preg_match('/^(' . self::SECTION_WORDS . ')\s*[-:.]?\s*([\p{L}\p{N}]+)$/iu', $this->digits($nonEmpty[0]), $m)) {
                        $part = mb_convert_case($m[1], MB_CASE_TITLE) . ' ' . $m[2];
                        $lastNo = 0;
                        $last = null;
                        $fresh = true;
                        continue;
                    }
                    $hdr = $this->headerRoles($cells);
                    if ($hdr !== null) {
                        $roles = $hdr;
                        $headerSeen = true;
                        $fresh = true;
                        continue;
                    }
                    $r = $roles ?? ['number' => 0, 'unit' => null, 'name' => 1, 'periods' => null, 'outline' => 2, 'outcome' => 3];
                    $numText = $this->digits($this->cell($cells, $r['number']));
                    $nameText = $this->cell($cells, $r['name']);
                    $unitText = $this->cell($cells, $r['unit']);
                    $no = null;
                    $guessed = null;
                    $namedRow = preg_match_all('/\p{L}/u', $nameText) >= 3;
                    if ($r['number'] !== null) {
                        $no = preg_match('/^(\d{1,3})\s*[.,)]?$/', $numText, $m) ? (int) $m[1] : null;
                        // A scanned page can garble the serial ("a," for 4): inside a running sequence the row's position gives the number, flagged for review.
                        if ($no === null && $namedRow && $numText !== '' && $lastNo > 0 && !$fresh && mb_strlen($numText) <= 8 && !preg_match('/\p{L}{3}/u', $numText)) {
                            $no = $lastNo + 1;
                            $guessed = sprintf('Page %d: the serial number could not be read ("%s"); it is numbered %d from its position in the table. Check it.', $page, $numText, $no);
                        }
                    } elseif (preg_match('/^(\d{1,3})\s*[.,):\-–]\s*(?=\S)/u', $this->digits($nameText), $m)) {
                        // No number column (a Unit | Chapter table): the chapter number leads the chapter cell.
                        $no = (int) $m[1];
                        $nameText = ltrim(mb_substr($nameText, mb_strlen($m[0])));
                    } elseif ($lastNo > 0 && !$fresh && ($unitText !== '' || $this->cell($cells, $r['outline']) !== '')
                        && preg_match('/^(\S{1,8})[.,]\s+(?=\p{L})/u', $nameText, $m) && !preg_match('/\p{L}{3}/u', $m[1])) {
                        $no = $lastNo + 1;
                        $nameText = ltrim(mb_substr($nameText, mb_strlen($m[0])));
                        $guessed = sprintf('Page %d: the chapter number could not be read ("%s"); it is numbered %d from its position in the table. Check it.', $page, $m[1], $no);
                    }
                    if ($unitText !== '') {
                        $curUnit = $this->unitFrom($unitText);
                    }
                    if ($no !== null && preg_match_all('/\p{L}/u', $nameText) >= 3) {
                        // Numbering must run forward (a jump ahead is a gap, reported later). A row that goes back without a new part or header
                        // belongs to some other table (a list of textbooks, say) and is not a chapter.
                        if (!$fresh && $lastNo > 0 && $no <= $lastNo) {
                            $this->ignored[] = ['page' => $page, 'number' => $no, 'text' => mb_substr($nameText, 0, 80)];
                            continue;
                        }
                        $fresh = false;
                        $lastNo = $no;
                        $chapters[] = [
                            'printed_number' => $no,
                            'part' => $part,
                            'unit_name' => $r['unit'] !== null ? ($curUnit['name'] ?? null) : null,
                            'unit_number' => $r['unit'] !== null ? ($curUnit['number'] ?? null) : null,
                            'cols' => [
                                'name' => $nameText,
                                'outline' => $this->cell($cells, $r['outline']),
                                'outcome' => $this->cell($cells, $r['outcome']),
                                'periods' => $this->digits($this->cell($cells, $r['periods'])),
                            ],
                            'pages' => [$page],
                            'source' => 'table',
                            'confidence' => $guessed === null ? 0.95 : 0.6,
                            'warnings' => $guessed === null ? [] : [$guessed],
                        ];
                        $last = count($chapters) - 1;
                    } elseif ($last !== null && $no === null && $numText === '' && $unitText === '') {
                        // A row that continues the previous chapter (cell split by a page break or a row split).
                        $c = &$chapters[$last];
                        $nameAdd = $this->cell($cells, $r['name']);
                        $outAdd = $this->cell($cells, $r['outline']);
                        $loAdd = $this->cell($cells, $r['outcome']);
                        if ($nameAdd !== '' && $outAdd === '' && $loAdd === '') {
                            $c['cols']['name'] .= ' ' . $nameAdd;
                        } else {
                            $c['cols']['name'] .= $nameAdd !== '' ? ' ' . $nameAdd : '';
                            $c['cols']['outline'] .= $outAdd !== '' ? ' ' . $outAdd : '';
                            $c['cols']['outcome'] .= $loAdd !== '' ? ' ' . $loAdd : '';
                        }
                        if (!in_array($page, $c['pages'], true)) {
                            $c['pages'][] = $page;
                        }
                        unset($c);
                    }
                }

                // A row the table detector left out: an unruled serial row right under this table.
                if ($edges !== [] && ($roles === null || $roles['number'] !== null)) {
                    $bottom = (float) ($t['bbox'][3] ?? 0);
                    foreach ($blocksByPage[$page] ?? [] as $b) {
                        if (($b['type'] ?? '') === 'table' || (float) ($b['bbox'][1] ?? 0) < $bottom - 4) {
                            continue;
                        }
                        $first = $this->squash((string) ($b['text'] ?? ''));
                        if ($lastNo > 0 && preg_match('/^(\d{1,3})\s*[.)]\s*\S/', $first, $m) && (int) $m[1] === $lastNo + 1) {
                            $cols = $this->rowFromItems($b, $itemsByPage[$page] ?? [], $edges);
                            if ($cols !== null && preg_match('/^(\d{1,3})\s*[.)]?$/', $cols[0], $mm) && preg_match('/\p{L}{3}/u', $cols[1] ?? '')) {
                                $r = $roles ?? ['number' => 0, 'name' => 1, 'outline' => 2, 'outcome' => 3];
                                $lastNo = (int) $mm[1];
                                $chapters[] = [
                                    'printed_number' => $lastNo,
                                    'part' => $part,
                                    'cols' => [
                                        'name' => $cols[$r['name']] ?? '',
                                        'outline' => $cols[$r['outline']] ?? '',
                                        'outcome' => $cols[$r['outcome']] ?? '',
                                    ],
                                    'pages' => [$page],
                                    'source' => 'recovered_row',
                                    'confidence' => preg_match('/\(\s*\d+\s*(?:hours?|periods?)\s*\)/iu', (string) ($cols[$r['name']] ?? '')) ? 0.85 : 0.75,
                                    // The row sits just outside the table the engine drew, so it is read from the text positions; say what was found.
                                    'warnings' => [sprintf(
                                        'Page %d: this row is outside the detected table and was rebuilt from the text positions. Number %d, the name and the periods were read from the table\'s own columns; the name is as printed in the PDF.',
                                        $page,
                                        $lastNo
                                    )],
                                ];
                                $last = count($chapters) - 1;
                            }
                        }
                    }
                }
            }
            // A table with no header that yields fewer than three numbered rows is a list of something else.
            if (!$headerSeen && count($chapters) - $startCount < 3) {
                foreach (array_splice($chapters, $startCount) as $dropped) {
                    $this->ignored[] = ['page' => $dropped['pages'][0] ?? null, 'number' => $dropped['printed_number'], 'text' => mb_substr($dropped['cols']['name'], 0, 80)];
                }
            }
        }

        return $chapters;
    }

    /** @return list<array{0:float,1:float}> x ranges of the columns of the table's first row */
    /** The "Part 1" / "Section A" line directly above a table, if there is one. */
    private function partAbove(array $table, array $blocks): ?string
    {
        $top = (float) ($table['bbox'][1] ?? 0);
        $best = null;
        $bestY = -1.0;
        foreach ($blocks as $b) {
            $y = (float) ($b['bbox'][3] ?? 0);
            if (($b['type'] ?? '') === 'table' || $y > $top + 2 || $y < $top - 120 || $y <= $bestY) {
                continue;
            }
            $line = $this->digits($this->squash((string) ($b['text'] ?? '')));
            if (preg_match('/^#*\s*(' . self::SECTION_WORDS . ')\s*[-:.]?\s*([\p{L}\p{N}]{1,4})$/iu', $line, $m)) {
                $best = mb_convert_case($m[1], MB_CASE_TITLE) . ' ' . $m[2];
                $bestY = $y;
            }
        }

        return $best;
    }

    /** "Unit 1: Number Systems" / "એકમ ૧: ..." -> ['name' => 'Number Systems', 'number' => 1]; a bare name keeps no number. */
    private function unitFrom(string $text): array
    {
        $d = $this->digits($text);
        if (preg_match('/^(?:' . self::UNIT_WORDS . ')\s*[-:.]?\s*(\d{1,3}|[IVXLC]{1,5})\s*[:.\-–—)]?\s*(.*)$/iu', $d, $m) && trim($m[2]) !== '') {
            $name = trim(mb_substr($text, mb_strlen($d) - mb_strlen($m[2])));

            return ['name' => $name, 'number' => ctype_digit($m[1]) ? (int) $m[1] : (int) $this->roman(strtoupper($m[1]))];
        }

        return ['name' => $text, 'number' => null];
    }

    private function columnEdges(array $t): array
    {
        $edges = [];
        foreach ((array) ($t['cells'] ?? []) as $c) {
            if ((int) ($c['row'] ?? -1) === 0 && isset($c['bbox'])) {
                $edges[(int) $c['col']] = [(float) $c['bbox'][0], (float) $c['bbox'][2]];
            }
        }
        ksort($edges);

        return array_values($edges);
    }

    /** Assign the page's text items inside a block to the table's column ranges. */
    private function rowFromItems(array $block, array $items, array $edges): ?array
    {
        [$bx0, $by0, $bx1, $by1] = array_map('floatval', (array) $block['bbox']);
        $perCol = array_fill(0, count($edges), []);
        foreach ($items as $it) {
            $bb = $it['bbox'] ?? null;
            if (!$bb || $bb[1] < $by0 - 3 || $bb[3] > $by1 + 3 || $bb[0] < $bx0 - 3 || $bb[2] > $bx1 + 3) {
                continue;
            }
            $cx = ($bb[0] + $bb[2]) / 2;
            foreach ($edges as $i => [$x0, $x1]) {
                if ($cx >= $x0 - 2 && $cx <= $x1 + 2) {
                    $perCol[$i][] = [$bb[1], $bb[0], (string) $it['text']];
                    break;
                }
            }
        }
        $out = [];
        foreach ($perCol as $col) {
            usort($col, fn ($a, $b) => [round($a[0]), $a[1]] <=> [round($b[0]), $b[1]]);
            $out[] = $this->squash(implode(' ', array_column($col, 2)));
        }

        return $out[0] === '' ? null : $out;
    }

    /** @return array{number:int,name:int,outline:int,outcome:int}|null */
    private function headerRoles(array $cells): ?array
    {
        $roles = [];
        $unitCol = $chapCol = null;
        foreach ($cells as $i => $c) {
            $t = mb_strtolower($c);
            if ($t === '') {
                continue;
            }
            $isChap = (bool) preg_match('/(?<![\p{L}])(' . self::CHAPTER_WORDS . ')(?![\p{L}])/u', $t) || preg_match('/(अध्याय|प्रकरण|પ્રકરણ)/u', $t);
            $isUnit = (bool) preg_match('/(?<![\p{L}])(' . self::UNIT_WORDS . ')(?![\p{L}])/u', $t);
            if (preg_match('/^(s\.?\s*no\.?|sr\.?\s*no\.?|sl\.?\s*no\.?|no\.?|#|क्र\.?\s*(सं\.?|म)?|क्रम(\s*(संख्या|सं\.?|ांक|ाँक))?|ક્રમ(ાંક)?)$/u', $t)) {
                $roles['number'] ??= $i;
            } elseif ($isChap && $chapCol === null) {
                $chapCol = $i;
            } elseif ($isUnit && $unitCol === null) {
                $unitCol = $i;
            } elseif (preg_match('/(' . self::PERIOD_WORDS . ')/u', $t) && !isset($roles['periods'])) {
                $roles['periods'] = $i;
            } elseif (preg_match('/(outline|concepts?|content|topics?|syllabus|विषय-?\s*वस्तु|सामग्री|बिंदु|मुद्दे|मुद्दा|વિષયવસ્તુ|સામગ્રી|મુદ્દા|વિષય|विषय)/u', $t) && !isset($roles['outline'])) {
                $roles['outline'] = $i;
            } elseif (preg_match('/(outcomes?|competenc|objectives?|अधिगम|सीखने|परिणाम|दक्षता|અધ્યયન|શીખવાના|પરિણામ|સજ્જતા)/u', $t) && !isset($roles['outcome'])) {
                $roles['outcome'] = $i;
            }
        }
        // A "Unit" column next to a "Chapter" column is a hierarchy; a lone one is the chapter title (as before).
        if ($unitCol !== null && $chapCol !== null) {
            $roles['unit'] = $unitCol;
            $roles['name'] = $chapCol;
        } elseif ($chapCol !== null || $unitCol !== null) {
            $roles['name'] = $chapCol ?? $unitCol;
        }
        if (!isset($roles['name']) || (!isset($roles['number']) && !isset($roles['unit'])) || count($roles) < 3) {
            return null;
        }
        $taken = array_values($roles);
        $default = function (int $offset) use ($roles, $taken): ?int {
            $i = $roles['name'] + $offset;

            return in_array($i, $taken, true) ? null : $i;
        };

        return [
            'number' => $roles['number'] ?? null,
            'unit' => $roles['unit'] ?? null,
            'name' => $roles['name'],
            'periods' => $roles['periods'] ?? null,
            'outline' => $roles['outline'] ?? $default(1),
            'outcome' => $roles['outcome'] ?? $default(2),
        ];
    }

    // ---------------------------------------------------------------- heading path

    private const HEADING_UNIT_WORDS = 'unit|इकाई|एकक|એકમ|खंड|खण्ड|ખંડ|વિભાગ';
    private const HEADING_CHAPTER_WORDS = 'chapter|theme|module|lesson|अध्याय|पाठ|प्रकरण|थीम|પ્રકરણ|પાઠ|થીમ';

    /** @return list<array<string,mixed>> */
    private function chaptersFromHeadings(array $pages): array
    {
        $out = [];
        $unit = null;
        $kinds = self::HEADING_UNIT_WORDS . '|' . self::HEADING_CHAPTER_WORDS;
        $hasChapters = $this->hasChapterKind($pages);
        foreach ($pages as $p) {
            $pn = (int) ($p['pageNumber'] ?? 0);
            foreach ((array) ($p['blocks'] ?? []) as $b) {
                foreach (preg_split('/\R/u', (string) ($b['text'] ?? '')) as $line) {
                    $line = $this->digits($this->squash($line));
                    // OCR often joins several headings into one paragraph, so split before every "Chapter N:" style marker.
                    $segments = preg_split('/(?=(?<![\p{L}])(?:' . $kinds . ')\s*[-:.]?\s*(?:\d{1,3}|[IVXLC]{1,5}|\p{L})\s*[:.\-–—)])/iu', $line) ?: [];
                    foreach ($segments as $seg) {
                        $seg = trim($seg);
                        if (!preg_match('/^(' . $kinds . ')\s*[-:.]?\s*(\d{1,3}|[IVXLC]{1,5}|\p{L})\s*[:.\-–—)]\s*(\p{L}.{2,150})$/iu', $seg, $m)) {
                            continue;
                        }
                        $isUnit = (bool) preg_match('/^(' . self::HEADING_UNIT_WORDS . ')$/iu', $m[1]);
                        if ($isUnit && !$hasChapters) {
                            $isUnit = false; // no separate chapter headings in this document: units are the chapters
                        }
                        $no = ctype_digit($m[2]) ? (int) $m[2] : ($this->roman(strtoupper($m[2])) ?? 0);
                        if ($isUnit) {
                            $unit = ['name' => trim($m[3]), 'number' => $no ?: null];
                            continue;
                        }
                        if ($no < 1) {
                            continue;
                        }
                        $out[] = [
                            'printed_number' => $no,
                            'part' => null,
                            'unit_name' => $unit['name'] ?? null,
                            'unit_number' => $unit['number'] ?? null,
                            'cols' => ['name' => trim($m[3]), 'outline' => '', 'outcome' => '', 'periods' => ''],
                            'pages' => [$pn],
                            'source' => 'heading_line',
                            'confidence' => 0.6,
                            'warnings' => ['Found as a heading line, not a table: periods, topics and outcomes were not read.'],
                        ];
                    }
                }
            }
        }

        return $out;
    }

    private function hasChapterKind(array $pages): bool
    {
        foreach ($pages as $p) {
            foreach ((array) ($p['blocks'] ?? []) as $b) {
                if (preg_match('/(?<![\p{L}])(?:' . self::HEADING_CHAPTER_WORDS . ')\s*[-:.]?\s*(?:\d{1,3}|[IVXLC]{1,5})\s*[:.\-–—)]/iu', $this->digits((string) ($b['text'] ?? '')))) {
                    return true;
                }
            }
        }

        return false;
    }

    // ---------------------------------------------------------------- cleaning

    /**
     * @param list<array<string,mixed>> $raw
     * @return list<array<string,mixed>>
     */
    private function finaliseChapters(array $raw): array
    {
        $out = [];
        $seq = 0;
        foreach ($raw as $c) {
            $seq++;
            $name = $this->squash((string) $c['cols']['name']);
            $periods = null;
            $nameD = $this->digits($name);
            if (preg_match('/\(\s*(\d{1,3})\s*(?:' . self::PERIOD_WORDS . ')\s*\)/iu', $nameD, $m)) {
                $periods = (int) $m[1];
                $name = $this->squash(mb_substr($name, 0, mb_strpos($nameD, $m[0])) . ' ' . mb_substr($name, mb_strpos($nameD, $m[0]) + mb_strlen($m[0])));
            } elseif (preg_match('/^\s*(\d{1,3})\s*(?:' . self::PERIOD_WORDS . ')?\s*$/iu', (string) ($c['cols']['periods'] ?? ''), $m)) {
                $periods = (int) $m[1];
            }
            $name = $this->repairSplitWords($name);
            $name = trim($name, " \t-–—:;,.");

            [$codesText, $outcomeBullets] = $this->splitOutcomeCell((string) $c['cols']['outcome']);

            $topics = [];
            foreach ($this->bullets((string) $c['cols']['outline']) as $i => $text) {
                $topics[] = ['name' => $text, 'order' => $i + 1, 'page' => $c['pages'][0] ?? null];
            }

            $out[] = [
                'sequence' => $seq,
                'printed_number' => $c['printed_number'],
                'part' => $c['part'] ?? null,
                'unit_name' => $c['unit_name'] ?? null,
                'unit_number' => $c['unit_number'] ?? null,
                'name' => $name,
                'periods' => $periods,
                'topics' => $topics,
                'cited_codes' => $this->codes($codesText),
                'outcomes' => $outcomeBullets,
                'pages' => $c['pages'],
                'source' => $c['source'],
                'confidence' => $c['confidence'],
                'warnings' => $c['warnings'],
            ];
        }

        return $out;
    }

    /** "Understandin g Social" -> "Understanding Social" (one stray lowercase letter other than a/i after a long word). */
    private function repairSplitWords(string $s): string
    {
        return $this->squash(preg_replace('/\b(\p{L}{4,}) ([b-hj-z])\b(?!\.)/u', '$1$2', $s) ?? $s);
    }

    /** @return list<string> */
    private function bullets(string $cell): array
    {
        $parts = preg_split('/\s*[•●▪◦\x{F0B7}\x{F0A7}]\s*/u', $cell) ?: [];
        $out = [];
        foreach ($parts as $p) {
            $p = trim($this->squash($p), " \t;");
            if (mb_strlen($p) >= 3 && preg_match('/\p{L}/u', $p)) {
                $out[] = mb_substr($p, 0, 500);
            }
        }

        return $out;
    }

    /** @return array{0:string,1:list<string>} codes text (before the first bullet) and the outcome bullets */
    private function splitOutcomeCell(string $cell): array
    {
        $cell = $this->squash($cell);
        $pos = preg_match('/[•●▪◦\x{F0B7}\x{F0A7}]/u', $cell, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : null;
        if ($pos === null) {
            return [preg_match('/\p{L}{4}/u', $cell) && !preg_match('/^[CG\d\s.,\-–]+$/u', $cell) ? '' : $cell, $this->bullets($cell)];
        }

        return [substr($cell, 0, $pos), $this->bullets(substr($cell, $pos))];
    }

    /** @return list<string> normalised codes, e.g. C1.2, CG3 */
    private function codes(string $text): array
    {
        $out = [];
        if (preg_match_all('/\b(CG|C)\s*-?\s*(\d{1,2}(?:\.\d{1,2})?)\b/u', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $out[] = self::normaliseCode($x[1] . $x[2]);
            }
        }

        return array_values(array_unique($out));
    }

    public static function normaliseCode(string $code): string
    {
        return strtoupper(preg_replace('/[\s\-_]+/', '', $code) ?? $code);
    }

    // ---------------------------------------------------------------- goals and competencies

    /** @return array{0:list<array<string,mixed>>,1:list<array<string,mixed>>} */
    private function definitions(array $pages): array
    {
        $goals = [];
        $comps = [];
        foreach ($pages as $p) {
            $pn = (int) ($p['pageNumber'] ?? 0);
            foreach ((array) ($p['blocks'] ?? []) as $b) {
                if (($b['type'] ?? '') === 'table') {
                    continue;
                }
                $lines = preg_split('/\R/u', (string) ($b['text'] ?? '')) ?: [];
                $current = null;
                foreach ($lines as $line) {
                    $line = $this->squash(preg_replace('/^[\x{E000}-\x{F8FF}•●▪◦\-–\s]+/u', '', $line) ?? $line);
                    if (preg_match('/^(CG|C)\s*-?\s*(\d{1,2}(?:\s*\.\s*\d{1,2})?)\s*[-–:.]?\s+(\p{L}.+)$/u', $line, $m)) {
                        $num = preg_replace('/\s+/', '', $m[2]);
                        $isComp = str_contains($num, '.');
                        $code = self::normaliseCode(($isComp ? 'C' : $m[1]) . $num);
                        if ($isComp) {
                            $goalNo = explode('.', $num)[0];
                            $comps[$code] ??= ['code' => $code, 'goal_code' => 'CG' . $goalNo, 'description' => '', 'page' => $pn];
                            $current = &$comps[$code];
                        } elseif (strtoupper($m[1]) === 'CG') {
                            $goals[$code] ??= ['code' => $code, 'description' => '', 'page' => $pn];
                            $current = &$goals[$code];
                        } else {
                            unset($current);
                            $current = null;
                            continue;
                        }
                        if ($current['description'] === '') {
                            $current['description'] = trim($m[3]);
                        }
                    } elseif ($current !== null && $line !== '' && !preg_match('/^(CG|C)\s*-?\s*\d/u', $line) && mb_strlen($line) > 2) {
                        $current['description'] .= ' ' . $line;
                    }
                }
                unset($current);
            }
        }
        // Competencies cited through "C-1.1" need their goal even if the goal text was not found.
        return [array_values($goals), array_values($comps)];
    }

    /** @param list<array<string,mixed>> $chapters */
    private function attachOutcomeCodes(array &$chapters, array $competencies): void
    {
        $known = array_column($competencies, 'code');
        foreach ($chapters as &$c) {
            $c['competency_codes'] = array_values(array_filter($c['cited_codes'], fn ($x) => str_contains($x, '.')));
            $c['goal_codes'] = array_values(array_filter($c['cited_codes'], fn ($x) => str_starts_with($x, 'CG') && !str_contains($x, '.')));
            $c['unknown_codes'] = array_values(array_diff($c['competency_codes'], $known));
            unset($c['cited_codes']);
        }
        unset($c);
    }

    // ---------------------------------------------------------------- validation

    /** @return array<string,mixed> */
    private function validate(array $chapters, string $method): array
    {
        $gaps = [];
        $dups = [];
        $byPart = [];
        $names = [];
        foreach ($chapters as $c) {
            $byPart[$c['part'] ?? '-'][] = (int) $c['printed_number'];
            $key = mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', $c['name']) ?? '');
            if (isset($names[$key])) {
                $dups[] = $c['name'];
            }
            $names[$key] = true;
        }
        foreach ($byPart as $part => $nums) {
            for ($i = 1; $i <= max($nums); $i++) {
                if (!in_array($i, $nums, true)) {
                    $gaps[] = ['part' => $part === '-' ? null : $part, 'missing_number' => $i];
                }
            }
        }
        $issues = [];
        foreach ($chapters as $c) {
            if (mb_strlen($c['name']) < 3) {
                $issues[] = "Chapter {$c['sequence']} has no readable name.";
            }
        }

        return [
            'chapter_count' => count($chapters),
            'sequence_complete' => $gaps === [],
            'gaps' => $gaps,
            'duplicate_names' => $dups,
            'issues' => $issues,
            'ignored_rows' => $this->ignored,
            'recovered_rows' => count(array_filter($chapters, fn ($c) => $c['source'] === 'recovered_row')),
            'review_pages' => array_values(array_unique(array_merge(...array_map(fn ($c) => $c['review_pages'] ?? [], $chapters) ?: [[]]))),
            'ok' => $chapters !== [] && $gaps === [] && $dups === [] && $issues === [],
            'method' => $method,
        ];
    }

    /** Devanagari, Gujarati and Arabic-Indic digits to ASCII, so "૩." and "३." read as 3. */
    private function digits(string $s): string
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach ([0x0966, 0x0AE6, 0x0660, 0x06F0] as $start) {
                for ($i = 0; $i < 10; $i++) {
                    $map[mb_chr($start + $i)] = (string) $i;
                }
            }
        }

        return strtr($s, $map);
    }

    private function cell(array $cells, ?int $index): string
    {
        return $index === null ? '' : (string) ($cells[$index] ?? '');
    }

    private function squash(string $s): string
    {
        return trim(preg_replace('/\s+/u', ' ', str_replace(["\u{00A0}", '<br>'], ' ', $s)) ?? $s);
    }
}
