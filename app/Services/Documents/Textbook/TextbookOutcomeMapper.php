<?php

namespace App\Services\Documents\Textbook;

use App\Services\Documents\Textbook\TextbookPatterns as P;

/**
 * Maps textbook concepts to the learning outcomes and competencies of the curriculum the textbook belongs to
 * (phase 4 of the textbook extraction improvements).
 *
 * Pure scoring, no database: the persistence service loads the curriculum rows and passes them in. The method is
 * lexical (light stemming, inverse-document-frequency weights taken from the curriculum's own statements), so it works
 * for any subject and any curriculum text. A concept is linked only when both
 *  - enough of the outcome's informative words appear in the concept's text, topic and chapter, and
 *  - the concept's own name shares words with the outcome, and one outcome is clearly ahead of the next one.
 * A match that is plausible but not that strong is returned as a suggestion for the reviewer and is never stored.
 *
 * A curriculum statement is written in generic teaching language ("understands", "analyses", "appreciates"). Those
 * words say nothing about the topic, so they are ignored.
 */
final class TextbookOutcomeMapper
{
    private const GENERIC = ['understand', 'understands', 'understanding', 'explain', 'explains', 'explaining', 'describe', 'describes', 'identify', 'identifies', 'appreciate', 'appreciates', 'analyse', 'analyses', 'analyze', 'analyzes', 'recognise', 'recognises', 'recognize', 'recognizes', 'compare', 'compares', 'evaluate', 'evaluates', 'demonstrate', 'demonstrates', 'apply', 'applies', 'discuss', 'discusses', 'learner', 'learners', 'student', 'students', 'able', 'ability', 'knowledge', 'skills', 'skill', 'concept', 'concepts', 'various', 'different', 'important', 'importance', 'role', 'roles', 'basic', 'based', 'including', 'ways', 'way', 'through', 'about', 'that', 'this', 'these', 'those', 'their', 'which', 'with', 'from', 'into', 'also', 'such', 'other', 'between', 'within', 'will', 'can', 'should', 'would', 'could', 'have', 'has', 'been', 'being', 'are', 'and', 'the', 'for', 'its', 'how', 'why', 'what', 'when', 'where', 'who', 'whose', 'more', 'most', 'some', 'many', 'own', 'one', 'two', 'both', 'each', 'every', 'may', 'might', 'make', 'makes', 'made', 'use', 'uses', 'used', 'using', 'they', 'them', 'then', 'than', 'thus', 'there', 'here', 'because', 'while', 'whom', 'much', 'very', 'only', 'even', 'just', 'like', 'over', 'under'];

    public const LINK_COVERAGE = 0.25;
    public const LINK_MARGIN = 0.06;
    public const SUGGEST_COVERAGE = 0.12;

    /** @var list<array<string,mixed>> */
    private array $outcomes;
    /** @var array<string,float> */
    private array $idf = [];
    /** @var array<string,bool> */
    private array $generic;

    /**
     * @param list<array{id:int,code:string,type:string,description:string,parent_code?:?string,goal_code?:?string}> $outcomes outcomes the concept may be linked to (one chapter)
     * @param list<string> $corpus every statement of the curriculum, used only for the word weights
     */
    public function __construct(array $outcomes, array $corpus = [])
    {
        $this->generic = array_fill_keys(self::GENERIC, true);
        $this->outcomes = [];
        foreach ($outcomes as $o) {
            $tokens = $this->tokens((string) $o['description']);
            if (count($tokens) < 2) {
                continue;
            }
            $o['tokens'] = $tokens;
            $this->outcomes[] = $o;
        }
        $docs = $corpus === [] ? array_map(static fn ($o) => (string) $o['description'], $outcomes) : $corpus;
        $df = [];
        foreach ($docs as $d) {
            foreach (array_keys($this->tokens($d)) as $t) {
                $df[$t] = ($df[$t] ?? 0) + 1;
            }
        }
        $n = max(1, count($docs));
        foreach ($df as $t => $c) {
            $this->idf[$t] = log(1 + $n / $c);
        }
        $this->maxIdf = log(1 + $n);
    }

    private float $maxIdf = 1.0;

    public function hasOutcomes(): bool
    {
        return $this->outcomes !== [];
    }

    /**
     * @param string $name concept name
     * @param string $text name + definition + description
     * @param string $context topic and chapter names (weighted less)
     * @return array{status:string,outcome:?array<string,mixed>,score:float,shared:list<string>,runner_up:float}
     */
    public function map(string $name, string $text, string $context = ''): array
    {
        $nameTok = $this->tokens($name);
        $textTok = $this->tokens($text);
        $ctxTok = $this->tokens($context);
        $none = ['status' => 'none', 'outcome' => null, 'score' => 0.0, 'shared' => [], 'runner_up' => 0.0];
        if ($this->outcomes === [] || ($nameTok === [] && $textTok === [])) {
            return $none;
        }
        $scored = [];
        foreach ($this->outcomes as $o) {
            $mass = 0.0;
            $hit = 0.0;
            $shared = [];
            foreach ($o['tokens'] as $t => $_) {
                $w = $this->idf[$t] ?? $this->maxIdf;
                $w *= $w;
                $mass += $w;
                if (isset($nameTok[$t])) {
                    $hit += 1.5 * $w;
                    $shared[$t] = true;
                } elseif (isset($textTok[$t])) {
                    $hit += $w;
                    $shared[$t] = true;
                } elseif (isset($ctxTok[$t])) {
                    $hit += 0.4 * $w;
                }
            }
            $coverage = $mass > 0 ? min(1.0, $hit / $mass) : 0.0;
            // A competency is a long, broad statement: a concept can never cover most of it. For those the question is the
            // other way round - how much of what the concept is about does the statement name? (Needs the same two shared
            // informative words and a clear lead, so one common word cannot link anything.)
            if (($o['type'] ?? '') === 'competency' && count($nameTok) >= 2) {
                $cm = 0.0;
                $ch = 0.0;
                foreach ($nameTok as $t => $_) {
                    $w = ($this->idf[$t] ?? $this->maxIdf) ** 2;
                    $cm += $w;
                    $ch += isset($o['tokens'][$t]) ? $w : 0.0;
                }
                if ($cm > 0) {
                    $coverage = max($coverage, 0.85 * min(1.0, $ch / $cm) * min(1.0, count($shared) / 2));
                }
            }
            $nameShare = 0.0;
            if ($nameTok !== []) {
                $inName = 0;
                foreach ($nameTok as $t => $_) {
                    $inName += isset($o['tokens'][$t]) ? 1 : 0;
                }
                $nameShare = $inName / count($nameTok);
            }
            $scored[] = ['o' => $o, 'score' => round(0.8 * $coverage + 0.2 * $nameShare, 3), 'coverage' => $coverage, 'nameShare' => $nameShare, 'shared' => array_keys($shared)];
        }
        usort($scored, static fn ($a, $b) => $b['score'] <=> $a['score']);
        $top = $scored[0];
        $second = $scored[1]['score'] ?? 0.0;
        $out = ['status' => 'none', 'outcome' => $top['o'], 'score' => $top['score'], 'shared' => $top['shared'], 'runner_up' => $second];
        // At least two informative words in common, or the one word is in the concept's own name.
        $enough = count($top['shared']) >= 2 || ($top['nameShare'] > 0 && count($top['shared']) >= 1);
        if (!$enough) {
            return $none;
        }
        if ($top['coverage'] >= self::LINK_COVERAGE && $top['nameShare'] > 0 && count($top['shared']) >= 2 && ($top['score'] - $second) >= self::LINK_MARGIN) {
            $out['status'] = 'linked';
        } elseif ($top['coverage'] >= self::SUGGEST_COVERAGE) {
            $out['status'] = 'suggested';
        } else {
            return $none;
        }

        return $out;
    }

    /**
     * Informative word stems of a statement.
     *
     * @return array<string,true>
     */
    public function tokens(string $s): array
    {
        $out = [];
        if (preg_match_all('/[\p{L}\p{M}][\p{L}\p{M}\p{N}]*/u', P::norm($s), $m) === false) {
            return [];
        }
        foreach ($m[0] as $w) {
            $w = mb_strtolower($w);
            if (mb_strlen($w) < 3 || isset($this->generic[$w])) {
                continue;
            }
            $st = self::stem($w);
            if (mb_strlen($st) >= 3 && !isset($this->generic[$st])) {
                $out[$st] = true;
            }
        }

        return $out;
    }

    /** @return array<string,true> informative word stems of a text, without needing a curriculum (for chapter matching) */
    public static function tokenSet(string $text): array
    {
        return (new self([], []))->tokens($text);
    }

    /** Light suffix stripping for English; other scripts are left as written. */
    public static function stem(string $w): string
    {
        if (preg_match('/^[a-z]+$/', $w) !== 1 || strlen($w) <= 4) {
            return $w;
        }
        foreach ([['ies', 'y'], ['ations', 'ate'], ['ation', 'ate'], ['ments', ''], ['ment', ''], ['ings', ''], ['ing', ''], ['ness', ''], ['ally', ''], ['ly', ''], ['ed', ''], ['es', ''], ['s', '']] as [$suf, $rep]) {
            if (str_ends_with($w, $suf) && strlen($w) - strlen($suf) >= 4) {
                return substr($w, 0, -strlen($suf)) . $rep;
            }
        }

        return $w;
    }
}
