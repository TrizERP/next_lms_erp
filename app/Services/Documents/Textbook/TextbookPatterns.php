<?php

namespace App\Services\Documents\Textbook;

/**
 * Text helpers and regular expressions for TextbookStructureBuilder (English, Hindi, Gujarati).
 * Pure functions, no state, no I/O.
 */
final class TextbookPatterns
{
    public const CHAPTER_WORDS = 'chapter|unit|lesson|module|अध्याय|पाठ|इकाई|પ્રકરણ|એકમ|પાઠ';
    public const UNIT_ONLY_WORDS = 'unit|इकाई|એકમ';
    public const NUMBER_WORDS = 'one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|thirteen|fourteen|fifteen|sixteen|seventeen|eighteen|nineteen|twenty';

    public const TOC_HEADING = '/^(?:table\s+of\s+contents|contents?|index\s+of\s+chapters|विषय\s*[- ]?\s*सूची|अनुक्रमणिका|विषय-सूची|અનુક્રમણિકા|વિષય\s*સૂચિ|વિષયસૂચિ)\s*$/iu';

    /** Heading text that switches the section mode instead of opening a topic. */
    public const SECTION_SUMMARY = '/^(?:chapter\s+)?(?:summary|review|key\s+points?|key\s+takeaways?|what\s+you\s+have\s+(?:learnt|learned)|what\s+we\s+have\s+learnt|let[\'’`]?s\s+(?:recap|revise|summari[sz]e)|let\s+us\s+recap|recap|points\s+to\s+remember|remember|in\s+a\s+nutshell|before\s+we\s+move\s+on|सारांश|मुख्य\s+बिंदु|मुख्य\s+बिन्दु|याद\s+रखें|સારાંશ|યાદ\s+રાખો|મુખ્ય\s+મુદ્દાઓ|મુદ્દાઓ)\s*(?:\.\.\.|…|[:.])?$/iu';
    public const SECTION_TERMS = '/^(?:key\s+terms?|keywords?|key\s+words?|glossary|vocabulary|important\s+terms|new\s+words|technical\s+terms|शब्दावली|मुख्य\s+शब्द|शब्दार्थ|શબ્દાર્થ|શબ્દભંડોળ|મુખ્ય\s+શબ્દો)\s*[:.]?$/iu';
    public const SECTION_SKIP = '/^(?:review\s+questions?|assignments?|practice(?:\s+(?:set|questions?|problems?))?|let\s+us\s+test|test\s+yourself|multiple\s+choice(?:\s+questions?)?|fill\s+in\s+the\s+blanks|answers?|worksheet|learning\s+objectives?|objectives?|learning\s+outcomes?|in\s+this\s+chapter|you\s+will\s+learn|अभ्यास|प्रश्नावली|प्रश्न|सीखने\s+के\s+उद्देश्य|સ્વાધ્યાય|પ્રશ્નો|અભ્યાસ|શીખવાના\s+ઉદ્દેશ્યો)\s*[:.]?$/iu';
    public const SECTION_NUMBERED_EXERCISE = '/^(?:(?:exercise|question|problem|practice)\s+set|set\s+of\s+exercises?|review\s+exercises?|exercises?|questions?|problems?|assignments?|practice(?:\s+questions?)?|प्रश्नावली|अभ्यास|સ્વાધ્યાય)(?:\s+(?:set\s*)?\d+(?:\.\d+)*(?:\s*[a-z])?)?\s*[:.]?$/iu';
    /** Informational sidebars and explanatory boxes ("Discussion", "A Note", "Don't miss out", "Do you know"): heading is skipped, explanatory prose stays available for concept context. */
    public const SECTION_INFO_BOX = '/^(?:don[\'’`]?t\s+miss\s+out|do\s+you\s+know|did\s+you\s+know|discussion|(?:important\s+|editorial\s+|explanatory\s+)?notes?|remarks?|key\s+observations?)\s*[:.?!]?$/iu';
    /** Reader prompts and activity boxes of modern textbooks ("Let's recall", "Think and Reflect", "Hint"): bounded prompt boxes, not sticky chapter-wide skips. */
    public const SECTION_BOX = '/^(?:let[\'’`]?(?:s|\s+us)\s+(?:recall|explore|analy[sz]e|map|discuss|reflect|think|connect|practi[sz]e|do|debate|investigate|observe)|think\s*(?:about\s+it|,?\s*discuss(?:\s*(?:and|,)\s*act)?|\s*(?:&|and)\s*reflect)|hints?|questions?\s+and\s+activities|the\s+big\s+questions?|intext\s+questions?|quick\s+check|check\s+your\s+understanding|brain\s*teasers?|food\s+for\s+thought)\s*[:.?!]?$/iu';
    public const END_MATTER = '/^(?:(?:subject\s+)?index|appendix|appendices|bibliography|answers?\s+to\s+(?:the\s+)?exercises?|answer\s+key|acknowledg(?:e)?ments?|(?:image|photo(?:graph)?|picture|illustration)s?\s+credits?|credits|परिशिष्ट|પરિશિષ્ટ)\s*$/iu';

    public const LABEL_EXAMPLE = '/^(?:solved\s+)?(?:example|illustration|उदाहरण|दृष्टांत|દાખલો|ઉદાહરણ)\b/iu';
    public const LABEL_ACTIVITY = '/^(?:activity|try\s+this|try\s+it|do\s+this|let\s+us\s+do|let\'s\s+do|let\s+us\s+try|think\s+and\s+(?:discuss|do)|experiment|lab\s+activity|project\s+work|क्रियाकलाप|गतिविधि|प्रयोग|પ્રવૃત્તિ|પ્રયોગ|કૃતિ)\b/iu';
    public const LABEL_PRINCIPLE = '/^(?:theorem|law|principle|postulate|axiom|lemma|corollary|नियम|सिद्धांत|प्रमेय|નિયમ|સિદ્ધાંત|પ્રમેય)\b/iu';
    public const LABEL_DEFINITION = '/^(?:definition|def\.|परिभाषा|વ્યાખ્યા)\b/iu';
    public const LABEL_TABLE = '/^(?:table|तालिका|सारणी|કોષ્ટક|સારણી)\s*\d+(?:\.\d+)*\s*[:.\-–—]?\s*(?<rest>.*)$/iu';
    public const LABEL_FIGURE = '/^(?:fig(?:ure)?s?\.?|चित्र|આકૃતિ)\s*\d/iu';

    public const PRONOUN_START = '/^(?:it|this|that|these|those|there|they|he|she|we|you|i|which|what|who|here|then|so|thus|also|however|its|their)\b/iu';
    public const STOPWORDS = ['that', 'this', 'with', 'from', 'have', 'which', 'their', 'there', 'about', 'into', 'than', 'then', 'them', 'these', 'those', 'when', 'where', 'what', 'will', 'been', 'does', 'also', 'some', 'such', 'only', 'other', 'chapter', 'section'];

    private const ABBREV_END = '/(?:\b(?:e\.g|i\.e|fig|figs|dr|mr|mrs|ms|no|vs|approx|cf|eq|eqn|st|viz|sec|vol|ch)\.|\b\p{Lu}\.)$/iu';

    private const ROMAN = ['I' => 1, 'V' => 5, 'X' => 10, 'L' => 50, 'C' => 100];

    /** Whitespace-normalise exactly the way page texts and evidence are compared. */
    public static function norm(string $s): string
    {
        if (!mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');
        }
        $s = str_replace(["\u{00A0}", "\u{00AD}", "\u{200B}", "\u{200C}", "\u{200D}", "\u{FEFF}", '<br>'], [' ', '', '', '', '', '', ' '], $s);

        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    public static function digits(string $s): string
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

    /** Lower-case letters and digits only; the comparison key for titles and terms. */
    public static function key(string $s): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower(self::digits($s))));
    }

    /** Text with digits masked, used to recognise running headers and footers. */
    public static function mask(string $s): string
    {
        return (string) preg_replace('/\d+/u', '#', mb_strtolower(self::digits($s)));
    }

    public static function toInt(string $s): ?int
    {
        $s = trim(self::digits($s));
        if ($s === '') {
            return null;
        }
        if (ctype_digit($s)) {
            return (int) $s;
        }
        $words = array_flip(explode('|', self::NUMBER_WORDS));
        $l = strtolower($s);
        if (isset($words[$l])) {
            return $words[$l] + 1;
        }
        $total = 0;
        $prev = 0;
        foreach (array_reverse(str_split(strtoupper($s))) as $ch) {
            $v = self::ROMAN[$ch] ?? null;
            if ($v === null) {
                return null;
            }
            $total += $v < $prev ? -$v : $v;
            $prev = max($prev, $v);
        }

        return $total > 0 ? $total : null;
    }

    /**
     * Sentences of an already normalised text. Pieces are contiguous substrings of the input
     * (joining neighbours with one space reproduces the original), which keeps quotes verbatim.
     *
     * @return list<string>
     */
    public static function sentences(string $t): array
    {
        $parts = preg_split('/(?<=[.!?।])\s+(?=[\p{Lu}\p{Lo}"“‘(\[\d])/u', $t);
        if ($parts === false) {
            return [$t];
        }
        $out = [];
        foreach ($parts as $p) {
            $last = count($out) - 1;
            if ($last >= 0 && preg_match(self::ABBREV_END, $out[$last]) === 1) {
                $out[$last] .= ' ' . $p;
                continue;
            }
            $out[] = $p;
        }

        return $out;
    }

    /** Cut at a word boundary, never adding characters (so the result stays a substring). */
    /**
     * trim() with a character list that may hold multibyte characters. PHP's trim() works on bytes, so a list containing
     * a dash or a bullet also strips the lead and continuation bytes of other characters (a trailing subscript zero loses
     * its last byte) and leaves invalid UTF-8 behind.
     */
    public static function trimSet(string $s, string $chars): string
    {
        $set = preg_quote($chars, '/');

        return (string) preg_replace('/^[' . $set . ']+|[' . $set . ']+$/u', '', $s);
    }

    public static function clip(string $s, int $max): string
    {
        if (mb_strlen($s) <= $max) {
            return $s;
        }
        $cut = mb_substr($s, 0, $max);
        $sp = mb_strrpos($cut, ' ');

        return rtrim($sp !== false && $sp > $max * 0.5 ? mb_substr($cut, 0, $sp) : $cut, " ,;:-");
    }

    public static function words(string $s): int
    {
        return $s === '' ? 0 : count(preg_split('/\s+/u', trim($s)) ?: []);
    }

    /** @return list<string> content tokens (4+ letters, no stop words) for term/topic placement */
    public static function tokens(string $s): array
    {
        $out = [];
        foreach (explode(' ', self::key($s)) as $w) {
            if (mb_strlen($w) >= 4 && !in_array($w, self::STOPWORDS, true)) {
                $out[$w] = true;
            }
        }

        return array_keys($out);
    }

    /** Safe preg_match that returns the groups or null (also on a PCRE error). */
    public static function m(string $re, string $s): ?array
    {
        $r = @preg_match($re, $s, $m);

        return $r === 1 ? $m : null;
    }

    public static function cleanHeading(string $s): string
    {
        $s = (string) preg_replace('/[.·…_]{3,}.*$/u', '', $s);
        $s = (string) preg_replace('/^\s*(?:\d+(?:\.\d+)*[.)]?|\(?[ivxIVX]+[.)])\s+/u', '', $s);

        return self::trimSet($s, " \t:–—-.");
    }

    /**
     * Definition-style patterns. Returns ['term','kind_conf','pattern','uncertain'] or null.
     *
     * @return array{term:string,conf:float,pattern:string,uncertain:bool}|null
     */
    public static function definition(string $s): ?array
    {
        $len = mb_strlen($s);
        if ($len < 12 || $len > 420) {
            return null;
        }
        if (($m = self::m('/^(?<t>.{2,80}?)\s+(?:is|are)\s+(?:also\s+|generally\s+|commonly\s+|usually\s+|simply\s+)?(?:defined\s+as|referred\s+to\s+as|said\s+to\s+be)\s+\S.*$/u', $s))) {
            return self::term($m['t'], 0.85, 'defined_as');
        }
        if (($m = self::m('/^(?<t>.{2,80}?)\s+(?:refers?\s+to|means|denotes|stands\s+for|is\s+the\s+(?:term|name)\s+(?:for|given\s+to)|is\s+defined\s+by)\s+\S.*$/u', $s))) {
            return self::term($m['t'], 0.85, 'refers_to');
        }
        if (($m = self::m('/^(?<s>.{3,200}?)\s+(?:is|are)\s+(?:also\s+|commonly\s+|usually\s+|generally\s+)?(?:called|known\s+as|termed|named)\s+(?<o>[^.;]+?)\s*[.;]?$/u', $s))) {
            $subject = self::stripArticle($m['s']);
            $object = preg_split('/\s*(?:,|\(|\bbecause\b|\bwhen\b|\bwhere\b|\bwhich\b)/u', self::stripArticle($m['o']))[0] ?? '';
            $term = self::words($subject) >= 4 && self::words($object) <= 4 ? $object : (self::words($subject) <= 3 ? $subject : $object);

            return self::term($term, 0.85, 'is_called');
        }
        if (($m = self::m('/\b(?:we|you|one|scientists)\s+(?:can\s+)?(?:call|term)\s+(?<b>[^.;]{3,140}?)\s*[.;]?$/iu', $s))) {
            $b = preg_split('/\s+/u', trim($m['b'])) ?: [];
            $term = (string) end($b);
            $r = self::term($term, 0.55, 'we_call');

            return $r === null ? null : $r + ['uncertain' => true];
        }
        // Hindi
        if (($m = self::m('/\sको\s+(?<t>\S+(?:\s\S+){0,2}?)\s+(?:कहते\s+है|कहते\s+हैं|कहलाता\s+है|कहलाती\s+है|कहलाते\s+हैं|कहा\s+जाता\s+है)/u', $s))) {
            return self::term($m['t'], 0.85, 'hi_ko_kahte');
        }
        if (($m = self::m('/^(?<b>.{6,200}?)\s+(?:कहलाता|कहलाती|कहलाते)\s+(?:है|हैं)/u', $s))) {
            $b = preg_split('/\s+/u', trim($m['b'])) ?: [];
            $r = self::term((string) end($b), 0.6, 'hi_kahlata');

            return $r === null ? null : ['uncertain' => true] + $r;
        }
        // Gujarati
        if (($m = self::m('/ને\s+(?<t>\S+(?:\s\S+){0,2}?)\s+(?:કહે\s+છે|કહેવાય\s+છે|કહેવામાં\s+આવે\s+છે)/u', $s))) {
            return self::term($m['t'], 0.85, 'gu_ne_kahe');
        }
        if (($m = self::m('/^(?<b>.{6,200}?)\s+કહેવાય\s+છે/u', $s))) {
            $b = preg_split('/\s+/u', trim($m['b'])) ?: [];
            $r = self::term((string) end($b), 0.6, 'gu_kahevay');

            return $r === null ? null : ['uncertain' => true] + $r;
        }

        return null;
    }

    /** @return array{term:string,conf:float,pattern:string,uncertain:bool}|null */
    private static function term(string $t, float $conf, string $pattern): ?array
    {
        $t = self::trimSet(self::stripArticle($t), " \t\"“”‘’'(),;:-");
        if ($t === '' || self::words($t) > 6 || mb_strlen($t) > 70 || preg_match('/\p{L}/u', $t) !== 1) {
            return null;
        }
        if (preg_match(self::PRONOUN_START, $t) === 1 || preg_match('/[,;]/u', $t) === 1) {
            return null;
        }

        return ['term' => $t, 'conf' => $conf, 'pattern' => $pattern, 'uncertain' => false];
    }

    private static function stripArticle(string $t): string
    {
        return trim((string) preg_replace('/^(?:the|a|an)\s+/iu', '', trim($t)));
    }

    /**
     * Law / principle / theorem sentence. Returns the name taken from the sentence, or null.
     */
    public static function principle(string $s): ?string
    {
        $len = mb_strlen($s);
        if ($len < 20 || $len > 500) {
            return null;
        }
        $re = '/^(?<n>(?:[A-Z][\p{L}\'’\-]+(?:\s+[A-Z][\p{L}\'’\-]+)?\s+)?(?:(?:first|second|third|zeroth|fundamental|general|conservation)\s+)?(?:[Ll]aw|[Pp]rinciple|[Tt]heorem|[Rr]ule)(?:\s+of\s+[\p{L}\- ]{2,40}?)?)\s+(?:states|stated|says|tells\s+us|is\s+that|can\s+be\s+stated|is\s+a\s+statement|is\s+given|is)\b/u';
        if (($m = self::m($re, $s)) && self::words($m['n']) <= 7) {
            return trim($m['n']);
        }
        if (($m = self::m('/^(?<n>.{3,50}?(?:नियम|सिद्धांत|प्रमेय))\s+(?:के\s+अनुसार|कहता\s+है|यह\s+कहता\s+है|बताता\s+है)/u', $s))) {
            return trim($m['n']);
        }
        if (($m = self::m('/^(?<n>.{3,50}?(?:નિયમ|સિદ્ધાંત|પ્રમેય))\s+(?:મુજબ|કહે\s+છે|જણાવે\s+છે)/u', $s))) {
            return trim($m['n']);
        }

        return null;
    }

    /** True for a short stand-alone equation such as "F = m × a". */
    public static function isFormulaLine(string $s): bool
    {
        $len = mb_strlen($s);
        if ($len < 3 || $len > 120 || substr_count($s, '=') < 1 || substr_count($s, '=') > 2) {
            return false;
        }
        if (self::words($s) > 14) {
            return false;
        }
        $chars = '\p{L}\p{N}\s_()\[\]{}^\/*+\-−–×÷·²³⁴⁻⁺.,\'′″°%√π±∑Δ∆|:';

        return preg_match('/^[' . $chars . ']{1,45}=[' . $chars . '=]{1,80}$/u', $s) === 1
            && preg_match('/^[^=]*[\p{L}\p{N}][^=]*=/u', $s) === 1
            && preg_match('/[.!?]$/u', $s) !== 1
            && preg_match('/(?:\p{Ll}{3,}\s+){4}/u', $s) !== 1;
    }

    /**
     * Inline term definitions used in narrative prose across textbooks (em-dash apposition, parenthetical gloss,
     * past/present naming & category definitions). Complements definition() without altering existing pattern semantics.
     *
     * @return array{term:string,conf:float,pattern:string,uncertain:bool}|null
     */
    public static function inlineDefinition(string $s): ?array
    {
        $len = mb_strlen($s);
        if ($len < 18 || $len > 450 || str_ends_with($s, '?')) {
            return null;
        }
        // Em-dash apposition: "Swarājya—the idea of an independent, self-governing territory..." or "Bhakti—a tradition of..." (including page-break continuations).
        if (($m = self::m('/^(?:(?:in|under|for|over|during)\s+[^,—]{2,40},\s+)?(?:the\s+(?:spirit|concept|idea|principle|system|policy|tradition)\s+of\s+)?(?<t>[\p{Lu}\p{Lo}][\p{L}\p{M}\'’\-]+(?:\s+[\p{L}\p{M}\'’\-]+){0,3})—(?:meaning\s+[‘\'"]?[^—]{4,120}|(?:the|a|an)\s+(?:idea|tradition|process|practice|system|study|art|science|method|principle|force|policy|ability|branch|form|type|phenomenon|network|concept|theory|state|order|seat|instrument|mechanism|measure|rate|ratio)\b[^—]{3,180})(?:—|[.,;]|$)/u', $s))) {
            $r = self::term($m['t'], 0.8, 'em_dash_apposition');
            if ($r !== null && preg_match('/^(?:this|that|these|those|however|moreover|meanwhile|for|on|in)\b/iu', $r['term']) !== 1) {
                return $r;
            }
        }
        // "captured in the term 'X'", "concept of 'X'":
        if (($m = self::m('/\b(?:captured\s+in\s+the\s+term|described\s+as\s+the\s+term)\s+[‘\'“"](?<t>[^’\'"”]{2,50})[’\'"”]/iu', $s))) {
            return self::term($m['t'], 0.82, 'term_label');
        }
        // "... armed groups known as misals", "... money-changers known as sarrāfs", "... written orders called hundis"
        if (($m = self::m('/\b(?:orders?|groups?|class|communities|instruments?|systems?|process(?:es)?|methods?|phenomena|polic(?:y|ies)|tax(?:es)?|forces?|devices?|units?|vessels?|boats?|merchants?|agents?|officials?|traders?|bankers?|brokers?|rulers?|singing|gathering)\s*,?\s*(?:known\s+as|called|termed|or)\s+(?:the\s+)?[‘\'“"]?(?<t>[\p{L}\p{M}][\p{L}\p{M}\'’\-]{2,30}(?:\s+[\p{L}\p{M}\'’\-]{2,24}){0,2})[’\'"”]?(?=\s*[,.;(]|\s+(?:in|to|of|by|for|with|and|which|who|where|that|built)\b|$)/iu', $s))) {
            $r = self::term($m['t'], 0.78, 'category_known_as');
            if ($r !== null) {
                return $r;
            }
        }
        // Named institution/monument followed by category apposition: "established the Akāl Takht, a seat of temporal authority"
        if (($m = self::m('/\b(?:established|founded|built|introduced|created|formed)\s+(?:the\s+)?(?<t>[\p{Lu}][\p{L}\p{M}\'’\-]+(?:\s+[\p{Lu}\p{L}\p{M}\'’\-]+){0,2})\s*,\s*(?:a|an|the)\s+(?:seat|system|order|instrument|network|policy|council|centre|mechanism|institution|tradition)\s+of\b/u', $s))) {
            $r = self::term($m['t'], 0.8, 'founded_apposition');
            if ($r !== null) {
                return $r;
            }
        }
        // "the concept of X", "the philosophy of X", "the iqta system, under which..."
        if (($m = self::m('/\bthe\s+(?:concept|philosophy|doctrine|policy|system|practice)\s+of\s+(?:the\s+)?(?<t>[\p{L}\p{M}][\p{L}\p{M}\'’\-]{2,28}(?:\s+[\p{L}\p{M}\'’\-]{2,20}){0,2})\s+(?:became|was|is|represented|meant|means|refers|enabled|served|adopted)/iu', $s))) {
            $r = self::term($m['t'], 0.76, 'concept_of');
            if ($r !== null) {
                return $r;
            }
        }
        if (($m = self::m('/\bthe\s+(?<t>[\p{L}\p{M}][\p{L}\p{M}\'’\-]{2,24}\s+(?:system|principle|theorem|process|cycle|effect|policy|network))\s*(?:,\s*(?:under\s+which|whereby|in\s+which|which)\b|\((?:about\s+which|which)\b)/iu', $s))) {
            return self::term($m['t'], 0.78, 'named_system');
        }
        // Historical / narrative past-tense category definition: "During this era hunḍī was widely used as a financial instrument", "Sufism was a mystical dimension..."
        if (($m = self::m('/^(?:(?:during\s+this\s+\w+|in\s+this\s+\w+|later|initially|traditionally)\s*,?\s+)?(?:the\s+)?(?<t>[\p{L}\p{M}][\p{L}\p{M}\'’\-]{2,26}(?:\s+[\p{L}\p{M}\'’\-]{2,18})?)\s+(?:was|were|functioned|served)\s+(?:widely\s+used\s+|generally\s+|primarily\s+)?(?:as\s+)?(?:a|an)\s+(?<c>[\p{L}\p{M}\-\s]{3,45})\b/iu', $s))) {
            if (preg_match('/\b(?:financial\s+instrument|bill\s+of\s+exchange|mystical\s+dimension|military[- ]administrative|defensive|spiritual|cultural|economic|religious|political|social|educational|scientific|mathematical)\b|\b(?:tradition|dimension|instrument|system|order|practice|institution|policy|method|network|doctrine|philosophy|tax|currency|unit|mechanism|technique)\b/iu', $m['c']) === 1
                && preg_match('/^(?:it|this|that|these|those|they|he|she|there|here|india|which|many|some|several)\b/iu', trim($m['t'])) !== 1) {
                $r = self::term($m['t'], 0.78, 'past_category_def');
                if ($r !== null) {
                    return $r;
                }
            }
        }
        // Lexical parenthetical gloss: "khanqahs (hospices)", "dubhaśhīs (interpreters and translators)" (never map legends/dates).
        if (preg_match('/^(?:legend|major\s+centres|fig\.?|\*)/iu', $s) !== 1
            && ($m = self::m('/\b(?<t>[\p{L}\p{M}][\p{L}\p{M}\'’\-]{2,26}(?:\s+[\p{L}\p{M}\'’\-]{2,18})?)\s+\((?<g>[\p{Ll}][\p{Ll}\s,;:\'’\-]{3,55})\)/u', $s))) {
            $g = trim($m['g']);
            if (self::words($g) <= 7 && preg_match('/\b(?:with\s+dates?|dates?|present|century|modern|later|earlier|page|see|fig|table|chapter|part|e\.g\.|i\.e\.)\b/iu', $g) !== 1) {
                $r = self::term($m['t'], 0.75, 'parenthetical_gloss');
                if ($r !== null && mb_strlen($r['term']) >= 4 && preg_match('/^(?:this|that|both|some|many|several|such|other|its|their|his|her|one|two|spiritual\s+authority)\b/iu', $r['term']) !== 1) {
                    return $r;
                }
            }
        }

        return null;
    }

    /**
     * @return array{term:string,kind:string,conf:float,flags:list<string>}|null
     */
    public static function subjectIs(string $s): ?array
    {
        $len = mb_strlen($s);
        if ($len < 20 || $len > 320 || str_ends_with($s, '?')) {
            return null;
        }
        if (!($m = self::m('/^(?:(?<art>The|A|An)\s+)?(?<t>[\p{L}\-\'’]+(?:\s+[\p{L}\-\'’]+){0,3}?)\s+(?<v>is|are|consists?\s+of|has|have|contains?)\s+(?<r>\S.*)$/u', $s))) {
            return null;
        }
        $art = ($m['art'] ?? '') !== '';
        $t = trim($m['t']);
        if (!$art && preg_match('/^\p{Lu}/u', $t) !== 1) {
            return null;
        }
        if (self::words($t) > 4 || preg_match(self::PRONOUN_START, $t) === 1
            || preg_match('/^\p{Lu}\p{Ll}+ing\s+(?:a|an|the|this|that|any|some|suitable)\b/u', $t) === 1
            || preg_match('/\b(?:if|unless|whether|although|though|since|while|because|until|before|after|suppose|assume|assuming|given|let|consider|observe|notice|wait|find|show|prove|check|write|draw|compare|recall)\b/iu', $t) === 1
            || preg_match('/\b(?:at|which|that|when|where|who|how|why|for|in|on|by|with|to|and|or|not|can|may|will|also|very)\b/iu', $t) === 1) {
            return null;
        }
        $v = preg_replace('/\s+/', ' ', strtolower($m['v']));
        $r = $m['r'];
        if ($v === 'is' || $v === 'are') {
            if (preg_match('/^(?:anything|something|everything)\s+(?:that|which|with|having)\b/iu', $r) === 1) {
                return ['term' => $t, 'kind' => 'definition', 'conf' => 0.75, 'flags' => []];
            }
            if (preg_match('/^(?:a|an|the)\s+\S/iu', $r) === 1) {
                if (preg_match('/\b(?:of|that|which|in\s+which|where|whose|by|between|used|having)\b/iu', $r) === 1) {
                    return ['term' => $t, 'kind' => 'definition', 'conf' => 0.7, 'flags' => []];
                }

                return ['term' => $t, 'kind' => 'explanation', 'conf' => 0.5, 'flags' => []];
            }
            if (preg_match('/^(?:made\s+up\s+of|composed\s+of|made\s+of)\b/iu', $r) === 1) {
                return ['term' => $t, 'kind' => 'explanation', 'conf' => 0.5, 'flags' => []];
            }

            return null;
        }
        if ($art && $len <= 240) {
            return ['term' => $t, 'kind' => 'explanation', 'conf' => 0.55, 'flags' => []];
        }

        return null;
    }
}
