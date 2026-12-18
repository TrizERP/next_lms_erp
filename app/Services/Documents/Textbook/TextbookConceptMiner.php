<?php

namespace App\Services\Documents\Textbook;

use App\Services\Documents\Textbook\TextbookPatterns as P;

/**
 * Paragraph level concept mining (phase 2 of the textbook extraction improvements).
 *
 * The fixed sentence patterns in TextbookPatterns ("X is defined as", "law of ...") only fire on textbook prose that
 * is phrased like a dictionary. Most textbook prose is narrative: it explains an idea over several sentences without
 * ever using one of those phrasings. This class finds that material from the text itself, with no subject, language or
 * book specific input:
 *
 *  1. every prose sentence of a chapter is tokenised; stop words (English, Hindi, Gujarati function words) are
 *     ignored;
 *  2. key terms are the one to three word sequences that recur across sentences, that are capitalised in running text,
 *     that appear in a heading of their section, or that the margin glossary defined;
 *  3. for each key term the best supporting sentence is chosen: a complete, well formed sentence that contains the
 *     term and, preferably, defines, explains or gives a cause of it;
 *  4. a concept is created only from a sentence that really exists in the page text. The sentence is the evidence
 *     and the description. A term with no usable sentence produces nothing.
 *
 * A cap per section (proportional to its length) keeps one long section from flooding the review, but there is no
 * minimum: a section with no supported term stays empty and is reported by the coverage check.
 */
final class TextbookConceptMiner
{
    private const STOP_EN = ['the', 'and', 'for', 'are', 'was', 'were', 'has', 'have', 'had', 'with', 'from', 'that', 'this', 'they', 'their', 'them', 'which', 'who', 'whom', 'whose', 'what', 'when', 'where', 'why', 'how', 'can', 'could', 'would', 'should', 'may', 'might', 'will', 'shall', 'not', 'but', 'also', 'such', 'than', 'then', 'into', 'onto', 'over', 'under', 'between', 'among', 'through', 'during', 'before', 'after', 'about', 'other', 'others', 'more', 'most', 'many', 'much', 'some', 'any', 'all', 'each', 'every', 'both', 'either', 'neither', 'one', 'two', 'three', 'its', 'his', 'her', 'our', 'your', 'you', 'we', 'he', 'she', 'it', 'is', 'as', 'at', 'by', 'in', 'of', 'on', 'or', 'to', 'up', 'be', 'been', 'being', 'do', 'does', 'did', 'done', 'so', 'if', 'no', 'yes', 'these', 'those', 'there', 'here', 'while', 'whereas', 'however', 'therefore', 'because', 'since', 'thus', 'hence', 'often', 'usually', 'generally', 'only', 'even', 'just', 'like', 'very', 'well', 'still', 'again', 'now', 'out', 'off', 'own', 'same', 'another', 'within', 'without', 'across', 'against', 'along', 'around', 'upon', 'per', 'via', 'whether', 'until', 'towards', 'toward', 'become', 'became', 'becomes', 'make', 'makes', 'made', 'making', 'used', 'using', 'use', 'uses', 'called', 'known', 'including', 'include', 'includes', 'various', 'several', 'different', 'certain', 'important', 'example', 'examples', 'etc', 'new', 'first', 'second', 'time', 'times', 'way', 'ways', 'part', 'parts', 'people', 'form', 'forms', 'case', 'cases', 'help', 'helps', 'need', 'needs', 'based', 'must', 'take', 'takes', 'taken', 'give', 'gives', 'given', 'come', 'comes', 'came', 'get', 'gets', 'see', 'seen', 'say', 'said', 'think', 'know', 'ago', 'year', 'years', 'century', 'centuries', 'decade', 'decades', 'onwards', 'period', 'era', 'million', 'millions', 'thousand', 'thousands', 'hundred', 'today', 'early', 'later', 'earlier', 'present-day', 'long', 'word', 'words', 'thing', 'things', 'kind', 'kinds', 'type', 'types', 'back', 'high', 'low', 'large', 'small', 'big', 'good', 'great', 'little', 'able', 'least', 'less', 'next', 'last', 'present', 'whole', 'world'];
    /** Bare unseeded words or generic directional/narrative phrases that do not name a distinct concept on their own. */
    private const NOISE_SINGLE = ['state', 'states', 'force', 'forces', 'power', 'powers', 'ruler', 'rulers', 'kingdom', 'kingdoms', 'empire', 'empires', 'king', 'kings', 'queen', 'queens', 'leader', 'leaders', 'group', 'groups', 'community', 'communities', 'area', 'areas', 'region', 'regions', 'place', 'places', 'centre', 'centres', 'center', 'centers', 'role', 'shift', 'shifts', 'change', 'changes', 'growth', 'factor', 'factors', 'aspect', 'aspects', 'control', 'rule', 'effort', 'efforts', 'attempt', 'attempts', 'attack', 'attacks', 'battle', 'battles', 'war', 'wars', 'conflict', 'conflicts', 'resistance', 'struggle', 'victory', 'defeat', 'history', 'society', 'tradition', 'traditions', 'practice', 'practices', 'process', 'system', 'period', 'india', 'indian', 'turkish', 'turkic', 'mughal', 'mughals', 'french', 'english', 'dutch', 'portuguese', 'italian', 'persian', 'european', 'europeans', 'hindu', 'muslim', 'islamic', 'guru', 'gurus', 'saint', 'saints', 'temple', 'temples', 'merchant', 'merchants', 'trader', 'traders', 'peasant', 'peasants', 'army', 'armies', 'pradesh', 'religious', 'spiritual', 'political', 'cultural', 'economic', 'social', 'administrative', 'commercial', 'strategic'];
    private const NOISE_PHRASE = '/^(?:(?:northern|southern|eastern|western|central|coastal)\s+(?:india|europe|asia|areas?|regions?|cities|ports?)|present[- ]day\s+.+|stiff\s+resistance|heavy\s+tax|local\s+(?:people|groups|rulers|populations|languages|traders)|merchant\s+groups|major\s+(?:developments?|powers?|changes?|centres?)|growing\s+\w+|armed\s+forces|military\s+forces|(?:turkish|turkic|mughal|british|european|foreign)\s+(?:forces|empire|state|authority|rule|control|ambitions?|invasions?)|sultanate\s+rule)$/iu';
    private const STOP_HI = ['का', 'की', 'के', 'में', 'से', 'है', 'हैं', 'और', 'यह', 'वह', 'को', 'पर', 'था', 'थी', 'थे', 'एक', 'भी', 'तो', 'जो', 'कि', 'हम', 'आप', 'वे', 'कर', 'करना', 'करके', 'होता', 'होती', 'होते', 'जाता', 'जाती', 'जाते', 'लिए', 'साथ', 'बाद', 'पहले', 'अपने', 'उनके', 'इस', 'उस', 'ये', 'वो', 'कुछ', 'सभी', 'या', 'नहीं', 'तथा', 'द्वारा', 'लिये', 'वाले', 'वाली', 'अन्य', 'किया', 'किसी', 'जब', 'तक', 'ही', 'बहुत', 'हो', 'गया', 'गई', 'गए', 'रहा', 'रही', 'रहे', 'सकता', 'सकती', 'सकते'];
    private const STOP_GU = ['છે', 'અને', 'આ', 'તે', 'ના', 'ની', 'નું', 'માં', 'થી', 'થયો', 'થયા', 'થઈ', 'એક', 'પણ', 'તો', 'જે', 'કે', 'અમે', 'તમે', 'તેઓ', 'કરવા', 'કરે', 'કર્યું', 'હતા', 'હતી', 'હતું', 'માટે', 'સાથે', 'પછી', 'પહેલા', 'પોતાના', 'તેમના', 'કોઈ', 'બધા', 'અથવા', 'નથી', 'તેને', 'તેનો', 'તેની', 'ને', 'ના', 'છૅ', 'હોય', 'શકે', 'થાય', 'કરી', 'કરીને', 'જેમ', 'ત્યારે', 'જ્યારે', 'વધુ', 'ખૂબ'];

    private const CAUSE_EN = '/\b(?:because|therefore|hence|thus|as a result|consequently|leads? to|led to|results? in|resulted in|due to|so that|in order to|in turn|which means|this is why|owing to|caused|causes)\b/iu';
    private const CAUSE_INDIC = '/(?:इसलिए|क्योंकि|परिणामस्वरूप|फलस्वरूप|कारण|इसके कारण|જેથી|તેથી|કારણ કે|પરિણામે|પરિણામ સ્વરૂપ)/u';
    private const DEFINE_EN = '/\b(?:means?|refers? to|is known as|are known as|is called|are called|is defined|consists? of|is the|are the|is a|is an|are a|can be defined|is described|is considered|is understood|was a|was an|was the|were a|functioned as|served as|represented|established|founded|adopted|introduced|emerged as)\b/iu';
    private const DEFINE_INDIC = '/(?:कहलाता|कहलाती|कहलाते|कहते हैं|का अर्थ|से तात्पर्य|कहेवाય|કહેવાય|કહે છે|એટલે|અર્થ)/u';
    private const PRINCIPLE_EN = '/\b(?:always|generally|tends? to|depends? on|must|in general|as a rule|whenever|the more|the less|increases?|decreases?|rises?|falls?|determines?|affects?|influences?)\b/iu';
    private const INSTRUCTION = '/^(?:read|write|discuss|think|find|collect|list|prepare|draw|observe|identify|compare|explain|describe|state|name|match|fill|tick|complete|answer|choose|imagine|suppose|look|try|do|let us|let\'s|pick|search|visit|talk|ask|share|make|use|create|design|analy[sz]e|reflect|can you|do you|have you|why do|how do|what do|which of|उत्तर|लिखिए|बताइए|चर्चा|सोचिए|ચર્ચા|લખો|વિચારો)\b/iu';

    private float $reviewThreshold;
    /** @var array<string,bool> */
    private array $stop;

    public function __construct(float $reviewThreshold = 0.6)
    {
        $this->reviewThreshold = $reviewThreshold;
        $this->stop = array_fill_keys(array_merge(self::STOP_EN, self::STOP_HI, self::STOP_GU), true);
    }

    /**
     * @param list<array{page:int,text:string,next:?string,topic:int,sub:int,used:bool}> $sentences prose sentences of one chapter in reading order
     * @param array<string,string> $seedTerms normalised term => display form: headings and margin glossary terms of the chapter
     * @param array<string,float> $genericTerms normalised term => share of the book's chapters that use it (0..1); used to damp book-wide words
     * @return array{concepts:list<array<string,mixed>>,sections:array<string,array<string,int>>}
     */
    public function mine(array $sentences, array $seedTerms = [], array $genericTerms = []): array
    {
        $n = count($sentences);
        if ($n === 0) {
            return ['concepts' => [], 'sections' => []];
        }
        $tok = [];
        foreach ($sentences as $i => $s) {
            $tok[$i] = $this->tokens($s['text']);
        }

        $terms = $this->keyTerms($sentences, $tok, $seedTerms, $genericTerms);

        // Sections and their quota: proportional to the amount of prose, never zero.
        $sec = [];
        foreach ($sentences as $i => $s) {
            $k = $s['topic'] . ':' . $s['sub'];
            $sec[$k]['words'] = ($sec[$k]['words'] ?? 0) + P::words($s['text']);
            $sec[$k]['ids'][] = $i;
        }
        $quota = [];
        foreach ($sec as $k => $v) {
            $quota[$k] = (int) min(10, max(2, ceil($v['words'] / 80)));
        }

        // Score every (term, sentence) pair once, then give each term its best sentence.
        $pairs = [];
        foreach ($terms as $term => $info) {
            foreach ($info['occ'] as $i) {
                $s = $sentences[$i];
                if ($s['used']) {
                    continue;
                }
                $q = $this->sentenceQuality($s['text'], $tok[$i]);
                if ($q === null) {
                    continue;
                }
                // A plain narrative sentence supports a concept only for a term the chapter itself marks as important
                // (heading, glossary) or a recurring multi-word term (2+ words in >=2 sentences); a bare common word needs an explaining sentence.
                if ($q['bonus'] <= 0.0 && !$info['seed'] && !(count($info['tokens']) > 1 && $info['sf'] >= 2)) {
                    continue;
                }
                $score = $q['score'] + 0.5 * $info['weight'] + ($this->inHeadPosition($tok[$i], $info['tokens']) ? 0.08 : 0.0);
                $pairs[] = ['term' => $term, 'i' => $i, 'score' => $score, 'q' => $q];
            }
        }
        usort($pairs, static fn ($a, $b) => $b['score'] <=> $a['score']);

        $usedSentence = [];
        $usedTerm = [];
        $perSection = [];
        $out = [];
        foreach ($pairs as $p) {
            $term = $p['term'];
            $i = $p['i'];
            $s = $sentences[$i];
            $k = $s['topic'] . ':' . $s['sub'];
            if (isset($usedSentence[$i]) || isset($usedTerm[$term]) || ($perSection[$k] ?? 0) >= $quota[$k]) {
                continue;
            }
            $info = $terms[$term];
            $surface = $this->surface($s['text'], $info['tokens']) ?? $info['display'];
            if ($surface === '') {
                continue;
            }
            $flags = ['paragraph_mined'];
            $conf = 0.38 + 0.34 * $info['weight'] + $p['q']['bonus'];
            if ($p['q']['cause']) {
                $flags[] = 'cause_effect';
            }
            if ($p['q']['pronoun']) {
                $flags[] = 'starts_with_pronoun';
                $conf -= 0.08;
            }
            if ($info['seed']) {
                $conf += 0.06;
            }
            $conf = max(0.2, min(0.82, round($conf, 2)));
            $desc = $s['text'];
            $next = $s['next'];
            if ($next !== null && mb_strlen($desc . ' ' . $next) <= 320 && !str_ends_with($next, '?') && $p['q']['pronounNext']) {
                $desc .= ' ' . $next;
            }
            $out[] = [
                'sid' => $i, 'topic' => $s['topic'], 'sub' => $s['sub'], 'name' => $surface, 'kind' => 'explanation',
                'description' => $desc, 'definition' => $p['q']['define'] ? $s['text'] : null, 'evidence' => $s['text'],
                'page' => $s['page'], 'conf' => $conf, 'flags' => $flags,
            ];
            $usedSentence[$i] = true;
            $usedTerm[$term] = true;
            $perSection[$k] = ($perSection[$k] ?? 0) + 1;
        }

        $sections = [];
        foreach ($sec as $k => $v) {
            $sections[$k] = ['words' => (int) $v['words'], 'sentences' => count($v['ids']), 'mined' => $perSection[$k] ?? 0, 'quota' => $quota[$k]];
        }

        return ['concepts' => $out, 'sections' => $sections];
    }

    /** True when a sentence is a complete statement that could support a concept (the coverage check counts these). */
    public function isFunctionWord(string $w): bool
    {
        return $this->isStop(mb_strtolower($w));
    }

    public function substantive(string $text): bool
    {
        return $this->sentenceQuality($text, $this->tokens($text)) !== null;
    }

    /** The normalised form under which a term is looked up: lower case words joined by one space. */
    public function normTerm(string $s): string
    {
        return implode(' ', array_column($this->tokens($s), 'w'));
    }

    /**
     * One and two word terms of a text, used to find words that every chapter of a book uses.
     *
     * @return array<string,true>
     */
    public function termSet(string $text): array
    {
        $t = $this->tokens($text);
        $out = [];
        $m = count($t);
        for ($a = 0; $a < $m; $a++) {
            if ($this->isStop($t[$a]['w'])) {
                continue;
            }
            $out[$t[$a]['w']] = true;
            if ($a + 1 < $m && !$this->isStop($t[$a + 1]['w'])) {
                $out[$t[$a]['w'] . ' ' . $t[$a + 1]['w']] = true;
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ terms

    /**
     * @param list<array<string,mixed>> $sentences
     * @param array<int,list<array{w:string,o:string,cap:bool,start:bool}>> $tok
     * @param array<string,string> $seed
     * @param array<string,float> $generic
     * @return array<string,array{tokens:list<string>,display:string,weight:float,seed:bool,sf:int,occ:list<int>}>
     */
    private function keyTerms(array $sentences, array $tok, array $seed, array $generic): array
    {
        $sf = [];
        $occ = [];
        $capCount = [];
        $display = [];
        foreach ($tok as $i => $ts) {
            $seen = [];
            $m = count($ts);
            for ($a = 0; $a < $m; $a++) {
                for ($len = 1; $len <= 3 && $a + $len <= $m; $len++) {
                    $first = $ts[$a];
                    $last = $ts[$a + $len - 1];
                    if ($this->isStop($first['w']) || $this->isStop($last['w'])) {
                        continue;
                    }
                    $inner = array_slice($ts, $a, $len);
                    $broken = false;
                    for ($q = 1; $q < $len; $q++) {
                        $broken = $broken || !empty($inner[$q]['brk']);
                    }
                    if ($broken) {
                        continue;
                    }
                    if ($len === 3 && $this->isStop($inner[1]['w']) && !in_array($inner[1]['w'], ['of', 'de', 'ka', 'ki', 'ke'], true)) {
                        continue;
                    }
                    if ($len === 2 && $this->isStop($inner[1]['w'])) {
                        continue;
                    }
                    $key = implode(' ', array_column($inner, 'w'));
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $sf[$key] = ($sf[$key] ?? 0) + 1;
                    $occ[$key][] = $i;
                    $allCap = true;
                    foreach ($inner as $t) {
                        if (!$t['cap'] || ($t['start'] && $len === 1)) {
                            $allCap = false;
                        }
                    }
                    if ($allCap) {
                        $capCount[$key] = ($capCount[$key] ?? 0) + 1;
                    }
                    $display[$key] ??= implode(' ', array_column($inner, 'o'));
                }
            }
        }

        $cands = [];
        foreach ($sf as $key => $count) {
            $parts = explode(' ', $key);
            $len = count($parts);
            $cap = $capCount[$key] ?? 0;
            $isSeed = isset($seed[$key]);
            // A bare word is a term only if the chapter marks it (heading, glossary), writes it with a capital in running
            // text, or keeps coming back to it; a two or three word phrase that recurs is already specific.
            $isTerm = $isSeed || ($len === 1 ? ($cap >= 2 || ($count >= 6 && mb_strlen($key) >= 7)) : $count >= 2);
            if (!$isTerm) {
                continue;
            }
            // A bare word that is only frequent (not a heading, glossary term or capitalised name) and reads as a verb or adverb
            // by its ending is ordinary prose, not a concept.
            if ($len === 1 && !$isSeed && $cap < 2 && preg_match('/(?:ing|ed|ly)$/u', $key) === 1) {
                continue;
            }
            if ($len === 1 && !$isSeed && mb_strlen($key) < 4) {
                continue;
            }
            if (preg_match('/^[\p{N}\s]+$/u', $key) === 1) {
                continue;
            }
            if (!$isSeed && (($len === 1 && (in_array($key, self::NOISE_SINGLE, true) || preg_match('/(?:ous|ive|ical|ial)$/u', $key) === 1)) || preg_match(self::NOISE_PHRASE, $key) === 1)) {
                continue;
            }
            $w = log(1 + $count) * (1 + 0.6 * ($len - 1)) * (1 + 0.8 * min(1.0, $cap / max(1, $count))) * ($isSeed ? 2.2 : 1.0);
            if (isset($generic[$key])) {
                $w *= max(0.25, 1.0 - $generic[$key]);
            }
            $cands[$key] = ['tokens' => $parts, 'display' => $isSeed ? $seed[$key] : $display[$key], 'weight' => $w, 'seed' => $isSeed, 'sf' => $count, 'occ' => $occ[$key]];
        }
        // A shorter term that is mostly covered by longer recurring terms of this chapter is subsumed by them.
        foreach ($cands as $key => $c) {
            if ($c['seed']) {
                continue;
            }
            $len1 = count($c['tokens']);
            if ($len1 > 2) {
                continue;
            }
            $covered = [];
            $prefixSubsumed = false;
            foreach ($cands as $k2 => $c2) {
                if (count($c2['tokens']) <= $len1) {
                    continue;
                }
                if (array_diff($c['tokens'], $c2['tokens']) === []) {
                    foreach ($c2['occ'] as $sid) {
                        $covered[$sid] = true;
                    }
                    if ($c2['sf'] >= 0.6 * $c['sf'] || str_starts_with($k2, $key . ' ')) {
                        $prefixSubsumed = true;
                    }
                }
            }
            if ($prefixSubsumed || count($covered) >= 0.7 * $c['sf']) {
                unset($cands[$key]);
            }
        }
        $max = 0.0;
        foreach ($cands as $c) {
            $max = max($max, $c['weight']);
        }
        if ($max <= 0) {
            return [];
        }
        foreach ($cands as $k => $c) {
            $cands[$k]['weight'] = round($c['weight'] / $max, 3);
        }
        uasort($cands, static fn ($a, $b) => $b['weight'] <=> $a['weight']);
        $limit = max(24, (int) ceil(count($sentences) / 3));

        return array_slice($cands, 0, $limit, true);
    }

    // ------------------------------------------------------------------ sentences

    /**
     * Quality of a sentence as the support for a concept; null when it cannot be one.
     *
     * @param list<array{w:string,o:string,cap:bool,start:bool}> $toks
     * @return array{score:float,bonus:float,cause:bool,define:bool,pronoun:bool,pronounNext:bool}|null
     */
    private function sentenceQuality(string $s, array $toks): ?array
    {
        $words = P::words($s);
        if ($words < 8 || $words > 48 || mb_strlen($s) > 420) {
            return null;
        }
        if (preg_match('/^\p{Lu}|^[\p{Lo}\p{M}]|^["“‘(]/u', $s) !== 1) {
            return null;
        }
        if (preg_match('/[.!?।]["”’)]?$/u', $s) !== 1 || str_ends_with($s, '?')) {
            return null;
        }
        if (preg_match('/[\^_]\{|https?:|www\./u', $s) === 1 || preg_match(self::INSTRUCTION, $s) === 1) {
            return null;
        }
        $letters = preg_match_all('/[\p{L}\p{M}]/u', $s);
        $digits = preg_match_all('/\p{N}/u', $s);
        if ($letters < 0.7 * mb_strlen(str_replace(' ', '', $s)) || $digits > 0.2 * mb_strlen($s)) {
            return null;
        }
        // OCR noise: many one letter words ("u p to 1000 C E").
        $single = 0;
        foreach ($toks as $t) {
            if (mb_strlen($t['w']) === 1 && preg_match('/^\p{Latin}$/u', $t['w']) === 1 && !in_array($t['w'], ['a', 'i'], true)) {
                $single++;
            }
        }
        if ($single > max(2, 0.12 * count($toks))) {
            return null;
        }
        if (substr_count($s, ':') > 1) {
            return null;
        }
        $caps = 0;
        foreach ($toks as $t) {
            if ($t['cap'] && !$t['start']) {
                $caps++;
            }
        }
        if (count($toks) >= 8 && $caps > 0.4 * count($toks)) {
            return null;
        }
        $cause = preg_match(self::CAUSE_EN, $s) === 1 || preg_match(self::CAUSE_INDIC, $s) === 1;
        $define = preg_match(self::DEFINE_EN, $s) === 1 || preg_match(self::DEFINE_INDIC, $s) === 1;
        $principle = preg_match(self::PRINCIPLE_EN, $s) === 1;
        $pronoun = preg_match(P::PRONOUN_START, $s) === 1;
        $bonus = ($cause ? 0.14 : 0.0) + ($define ? 0.12 : 0.0) + ($principle ? 0.05 : 0.0);
        // Sentences of 12 to 30 words read as complete statements.
        $len = ($words >= 12 && $words <= 30) ? 0.1 : 0.0;

        return ['score' => 0.3 + $bonus + $len, 'bonus' => $bonus, 'cause' => $cause, 'define' => $define, 'pronoun' => $pronoun, 'pronounNext' => true];
    }

    /** @param list<array{w:string,o:string,cap:bool,start:bool}> $toks @param list<string> $term */
    private function hasTerm(array $toks, array $term): bool
    {
        $n = count($term);
        $m = count($toks);
        for ($a = 0; $a + $n <= $m; $a++) {
            $ok = true;
            for ($b = 0; $b < $n; $b++) {
                if ($toks[$a + $b]['w'] !== $term[$b]) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{w:string,o:string,cap:bool,start:bool}> $toks @param list<string> $term */
    private function inHeadPosition(array $toks, array $term): bool
    {
        $n = count($term);
        for ($b = 0; $b < $n; $b++) {
            if (($toks[$b]['w'] ?? null) !== $term[$b]) {
                return false;
            }
        }

        return true;
    }

    /** The term as written in the sentence. */
    private function surface(string $text, array $term): ?string
    {
        $re = '/' . implode('[\s\-]+', array_map(static fn ($w) => preg_quote($w, '/'), $term)) . '/iu';
        if (preg_match($re, $text, $m) === 1) {
            return P::norm($m[0]);
        }

        return null;
    }

    // ------------------------------------------------------------------ tokens

    /** @return list<array{w:string,o:string,cap:bool,start:bool,brk:bool}> */
    private function tokens(string $s): array
    {
        $out = [];
        if (preg_match_all('/[\p{L}\p{M}][\p{L}\p{M}\p{N}\x{2019}\'\-]*/u', $s, $m) === false) {
            return [];
        }
        $pos = 0;
        foreach ($m[0] as $idx => $o) {
            $at = mb_strpos($s, $o, $pos);
            $gap = $at === false ? '' : mb_substr($s, $pos, $at - $pos);
            $pos = $at === false ? $pos : $at + mb_strlen($o);
            $o = P::trimSet($o, "-'’");
            if ($o === '') {
                continue;
            }
            // A comma, bracket, dash or colon between two words means they do not form one term.
            $out[] = ['w' => mb_strtolower($o), 'o' => $o, 'cap' => preg_match('/^\p{Lu}/u', $o) === 1, 'start' => $idx === 0, 'brk' => preg_match('/[,;:()\[\]{}"“”‘’—–.!?]/u', $gap) === 1];
        }

        return $out;
    }

    private function isStop(string $w): bool
    {
        return isset($this->stop[$w]) || mb_strlen($w) < 3 && preg_match('/^\p{Latin}/u', $w) === 1;
    }
}
