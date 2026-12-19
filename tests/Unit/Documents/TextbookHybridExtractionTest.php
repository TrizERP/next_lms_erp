<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Textbook\TextbookConceptIntelligence;
use App\Services\Documents\Textbook\TextbookLayoutAnalyzer;
use App\Services\Documents\Textbook\TextbookStructureBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Verifies hybrid extraction, bounded callout boxes, margin glossary splitting, summary reinforcement,
 * and cross-subject generalisation (Mathematics, Science, History, Multilingual) with zero DB/AI dependencies.
 */
class TextbookHybridExtractionTest extends TestCase
{
    private function assertVerbatimInvariant(array $engine, array $r): void
    {
        $texts = TextbookStructureBuilder::pageTexts($engine);
        foreach ($r['chapters'] as $c) {
            foreach ($c['topics'] as $t) {
                foreach ($t['concepts'] as $k) {
                    $p = $k['page'];
                    $this->assertArrayHasKey($p, $texts);
                    $this->assertStringContainsString($k['evidence'], $texts[$p], "Evidence mismatch on {$k['name']} (p.$p)");
                    if ($k['description'] !== null && $k['kind'] !== 'table') {
                        $this->assertStringContainsString($k['description'], $texts[$p], "Description mismatch on {$k['name']} (p.$p)");
                    }
                }
            }
        }
    }

    public function test_bounded_callout_boxes_resume_body_text_and_preserve_intro_and_summary(): void
    {
        $engine = [
            'pages' => [
                [
                    'pageNumber' => 1, 'width' => 600, 'height' => 800, 'tables' => [],
                    'blocks' => [
                        ['type' => 'heading', 'text' => 'Chapter 1', 'fontSize' => 24, 'bbox' => [75, 80, 220, 105]],
                        ['type' => 'heading', 'text' => 'Trade and Guilds', 'fontSize' => 26, 'bbox' => [75, 110, 320, 140]],
                        ['type' => 'heading', 'text' => 'The Big Questions', 'fontSize' => 18, 'bbox' => [75, 180, 240, 200]],
                        ['type' => 'list', 'text' => '1. How did merchant guilds organise long-distance trade? 2. What sustained artisan towns?', 'bbox' => [75, 210, 435, 250]],
                        ['type' => 'paragraph', 'text' => 'Guilds played a vital role in medieval commerce by setting standards, pooling capital, and offering protection along hazardous trade routes. They linked rural artisans with urban ports and safeguarded commercial agreements across kingdoms for centuries.', 'bbox' => [75, 270, 435, 360]],
                    ],
                ],
                [
                    'pageNumber' => 2, 'width' => 600, 'height' => 800, 'tables' => [],
                    'blocks' => [
                        ['type' => 'heading', 'text' => 'Merchant Guilds and Credit Networks', 'fontSize' => 17, 'bbox' => [75, 80, 410, 102]],
                        ['type' => 'paragraph', 'text' => 'Merchant organisations evolved sophisticated credit systems to settle distant transactions safely across ports and hinterland towns.', 'bbox' => [75, 110, 435, 150]],
                        ['type' => 'heading', 'text' => 'LET’S RECALL', 'fontSize' => 12, 'bbox' => [84, 170, 180, 184]],
                        ['type' => 'paragraph', 'text' => 'Do you remember learning about inland bazaars and port markets in earlier classes?', 'bbox' => [84, 192, 435, 230]],
                        // Main body resumes at outer left margin x=75 (< 84 - 5).
                        ['type' => 'paragraph', 'text' => 'Credit networks reduced the risk of transporting silver coin across long overland caravans. Banking houses known as sarrafs issued written orders called hundis to settle accounts reliably. This instrument functioned as a bill of exchange across major trading cities and sustained commerce during political upheaval.', 'bbox' => [75, 250, 435, 360]],
                        ['type' => 'heading', 'text' => 'DON’T MISS OUT', 'fontSize' => 12, 'bbox' => [84, 380, 190, 394]],
                        ['type' => 'paragraph', 'text' => 'Nakhuda was a Persian maritime term used for shipowners across the western Indian Ocean. It was a prestigious mercantile title in coastal port towns.', 'bbox' => [84, 402, 511, 460]],
                        // Main body resumes at full right margin x=525 (> 511 + 8).
                        ['type' => 'paragraph', 'text' => 'Artisan workshops in textile belts worked closely with brokers called dalals to supply cotton cloth for overseas voyages.', 'bbox' => [75, 480, 525, 540]],
                        ['type' => 'heading', 'text' => 'Before we move on...', 'fontSize' => 15, 'bbox' => [75, 560, 230, 578]],
                        ['type' => 'paragraph', 'text' => '• Hundis and sarrafs anchored long-distance commercial credit without physical bullion transport.', 'bbox' => [75, 588, 435, 620]],
                    ],
                ],
            ],
            'stats' => ['totalPages' => 2],
        ];

        $r = (new TextbookStructureBuilder())->build($engine);
        $this->assertCount(1, $r['chapters']);
        $ch = $r['chapters'][0];

        $this->assertNotNull($ch['intro'], 'Chapter intro after The Big Questions must be preserved');
        $this->assertStringContainsString('Guilds played a vital role', $ch['intro']);

        $topic = $ch['topics'][0];
        $names = array_column($topic['concepts'], 'name');
        $this->assertNotContains('LET’S RECALL', $names);
        $this->assertNotContains('DON’T MISS OUT', $names);
        $this->assertNotContains('Before we move on...', $names);

        // Recovered prose + info_box concepts.
        $joined = implode(' | ', $names);
        $this->assertMatchesRegularExpression('/sarraf|hundi/i', $joined);
        $this->assertStringContainsString('Dalals', $joined);
        $this->assertStringContainsString('cotton cloth', (string) $topic['content'] . ' ' . implode(' ', array_column($topic['concepts'], 'content')));
        $this->assertGreaterThanOrEqual(1, $ch['stats']['reinforced_by_summary']);
        $this->assertVerbatimInvariant($engine, $r);
    }

    public function test_margin_glossary_single_fragment_colon_splits_cleanly(): void
    {
        $pages = [];
        for ($p = 1; $p <= 6; $p++) {
            $pages[] = [
                'pageNumber' => $p, 'width' => 600, 'height' => 800, 'tables' => [],
                'blocks' => [
                    ['type' => 'paragraph', 'text' => "Main column body paragraph on page $p explaining how economic institutions operated.", 'bbox' => [75, 100, 435, 140]],
                    ['type' => 'paragraph', 'text' => $p === 3 ? 'Mansab: It means rank or office, combining civil and military status.' : 'side note', 'bbox' => [460, 120, 560, 170]],
                ],
            ];
        }
        $a = new TextbookLayoutAnalyzer($pages);
        $analyzed = $a->analyze($pages[2]);
        $this->assertCount(1, $analyzed['margin']);
        $this->assertSame('Mansab', $analyzed['margin'][0]['term']);
        $this->assertTrue($analyzed['margin'][0]['colon']);
        $this->assertStringStartsWith('It means rank or office', $analyzed['margin'][0]['definition']);
    }

    public function test_mathematics_and_science_topics_extract_theorems_examples_definitions_and_formulas(): void
    {
        $engine = [
            'pages' => [
                [
                    'pageNumber' => 1, 'width' => 600, 'height' => 800, 'tables' => [],
                    'blocks' => [
                        ['type' => 'heading', 'text' => 'Chapter 1 Force and Laws of Motion', 'fontSize' => 24, 'bbox' => [70, 70, 420, 100]],
                        ['type' => 'heading', 'text' => 'Balanced Forces and Inertia', 'fontSize' => 17, 'bbox' => [70, 120, 350, 140]],
                        ['type' => 'paragraph', 'text' => 'Inertia is the natural tendency of an object to resist a change in its state of motion or of rest. Mass is a quantitative measure of inertia in mechanics.', 'fontSize' => 11, 'bbox' => [70, 150, 460, 210]],
                        ['type' => 'heading', 'text' => 'Second Law of Motion', 'fontSize' => 17, 'bbox' => [70, 230, 320, 250]],
                        ['type' => 'paragraph', 'text' => 'Second Law of Motion states that the rate of change of momentum of an object is proportional to the applied unbalanced force in the direction of force.', 'fontSize' => 11, 'bbox' => [70, 260, 460, 320]],
                        ['type' => 'paragraph', 'text' => 'F = m × a', 'fontSize' => 11, 'bbox' => [70, 330, 200, 350]],
                        ['type' => 'heading', 'text' => 'Example 1.1: Finding acceleration of a sliding block', 'fontSize' => 12, 'bbox' => [70, 370, 420, 390]],
                        ['type' => 'paragraph', 'text' => 'A constant force of 10 N acts on an object of mass 2 kg, producing an acceleration of 5 m/s^2 along the direction of motion.', 'fontSize' => 11, 'bbox' => [70, 400, 460, 450]],
                    ],
                ],
                [
                    'pageNumber' => 2, 'width' => 600, 'height' => 800, 'tables' => [],
                    'blocks' => [
                        ['type' => 'heading', 'text' => 'Chapter 2 Polynomials and Equations', 'fontSize' => 24, 'bbox' => [70, 70, 420, 100]],
                        ['type' => 'heading', 'text' => 'Remainder Theorem', 'fontSize' => 17, 'bbox' => [70, 120, 300, 140]],
                        ['type' => 'paragraph', 'text' => 'A linear polynomial is defined as an algebraic expression of degree one in one variable. Remainder Theorem states that when a polynomial p(x) is divided by (x - a), the remainder is p(a).', 'fontSize' => 11, 'bbox' => [70, 150, 460, 220]],
                    ],
                ],
            ],
            'stats' => ['totalPages' => 2],
        ];

        $r = (new TextbookStructureBuilder())->build($engine);
        $this->assertCount(2, $r['chapters']);

        $sciConcepts = [];
        foreach ($r['chapters'][0]['topics'] as $t) {
            foreach ($t['concepts'] as $k) {
                $sciConcepts[$k['name']] = $k;
            }
        }
        $this->assertArrayHasKey('Inertia', $sciConcepts);
        // A topic must never duplicate its own name as a child concept.
        $this->assertArrayNotHasKey('Second Law of Motion', $sciConcepts);
        $this->assertArrayHasKey('F = m × a', $sciConcepts);
        $this->assertArrayHasKey('Example 1.1: Finding acceleration of a sliding block', $sciConcepts);

        // Intelligence generation compatibility check on extracted Science concepts.
        $intel = (new TextbookConceptIntelligence())->build($sciConcepts['Inertia'], [
            'chapter' => 'Force and Laws of Motion',
            'topic' => 'Balanced Forces and Inertia',
            'siblings' => [],
        ]);
        $this->assertSame(18, $intel['summary']['total']);
        $this->assertGreaterThan(0, $intel['sections']['overview']['count']);
        $this->assertGreaterThan(0, $intel['sections']['knowledge']['count']);
        $this->assertGreaterThan(0, $intel['sections']['evidence']['count']);

        $mathNames = array_column($r['chapters'][1]['topics'][0]['concepts'], 'name');
        $this->assertContains('linear polynomial', $mathNames);
        $this->assertNotContains('Remainder Theorem', $mathNames);
        $this->assertVerbatimInvariant($engine, $r);
    }

    public function test_hindi_narrative_topic_extracts_concepts_without_english_hardcoding(): void
    {
        $engine = [
            'pages' => [
                [
                    'pageNumber' => 1, 'width' => 600, 'height' => 800, 'tables' => [],
                    'blocks' => [
                        ['type' => 'heading', 'text' => 'अध्याय 1 प्राकृतिक संसाधन', 'fontSize' => 24, 'bbox' => [70, 70, 350, 100]],
                        ['type' => 'heading', 'text' => 'जल चक्र और संरक्षण', 'fontSize' => 17, 'bbox' => [70, 120, 320, 140]],
                        ['type' => 'paragraph', 'text' => 'पृथ्वी पर जल के निरंतर घूमने की प्रक्रिया को जल चक्र कहते हैं। जल चक्र के कारण नदियों और झीलों में जल का संतुलन बना रहता है। वर्षा जल संचयन एक उपयोगी विधि है जिससे भूजल स्तर को बढ़ाया जा सकता है। किसान जल चक्र को समझकर अपनी फसल की योजना बनाते हैं और जल संरक्षण को बढ़ावा देते हैं।', 'fontSize' => 11, 'bbox' => [70, 150, 460, 260]],
                    ],
                ],
            ],
            'stats' => ['totalPages' => 1],
        ];

        $r = (new TextbookStructureBuilder())->build($engine);
        $concepts = $r['chapters'][0]['topics'][0]['concepts'];
        $this->assertNotEmpty($concepts);
        $joined = implode(' ', array_column($concepts, 'name'));
        $this->assertStringContainsString('जल चक्र', $joined);
        $this->assertVerbatimInvariant($engine, $r);
    }

    public function test_narrative_history_topic_yields_thematic_idea_units_and_binds_margin_vocab(): void
    {
        $p1 = 'The Ahom kingdom of Assam maintained its political independence for almost six centuries (1228–1826) and resisted foreign powers effectively.';
        $p2 = 'The first Ahom–Mughal clash took place in 1615 near Samdhara. Mughal forces made early gains but were soon compelled to retreat by Ahom armies. '
            . 'In 1662, Garhgaon was briefly captured and a harsh treaty was imposed, yet the king renounced it and restored territorial autonomy. '
            . 'A decisive check on Mughal ambitions in the region came in 1671, when commander Lachit Borphukan defeated a Mughal fleet at the Battle of Saraighat. '
            . 'Ahom endurance rested on guerrilla tactics, challenging terrain, and the Paik system (military-administrative organisation requiring every able adult to serve the state). '
            . 'The Ahom navy also played a key role, using light, fast boats called bāchārī built specifically for river warfare against larger fleets.';
        $margin = 'Bāchārī: A type of light, fast boat used by the Ahom navy in river warfare.';

        $pages = [];
        for ($i = 1; $i <= 5; $i++) {
            $blocks = [];
            if ($i === 1) {
                $blocks = [
                    ['type' => 'heading', 'text' => 'Chapter 1', 'fontSize' => 24, 'bbox' => [75, 80, 220, 105]],
                    ['type' => 'heading', 'text' => 'Resistance and Resilience', 'fontSize' => 26, 'bbox' => [75, 110, 360, 140]],
                ];
            }
            if ($i === 2) {
                $blocks[] = ['type' => 'heading', 'text' => 'The Ahom Kingdom: Centuries of Endurance', 'fontSize' => 17, 'bbox' => [75, 100, 410, 122]];
                $blocks[] = ['type' => 'paragraph', 'text' => $p1, 'fontSize' => 11, 'bbox' => [75, 130, 430, 200]];
                $blocks[] = ['type' => 'paragraph', 'text' => $p2, 'fontSize' => 11, 'bbox' => [75, 210, 430, 520]];
                $blocks[] = ['type' => 'paragraph', 'text' => $margin, 'fontSize' => 10, 'bbox' => [460, 320, 560, 390]];
            } else {
                $blocks[] = ['type' => 'paragraph', 'text' => "Continuation prose on page $i explaining regional resilience across kingdoms.", 'fontSize' => 11, 'bbox' => [75, 130, 430, 200]];
                $blocks[] = ['type' => 'paragraph', 'text' => "Note $i: Supporting glossary vocabulary entry on page $i.", 'fontSize' => 10, 'bbox' => [460, 130, 560, 180]];
            }
            $pages[] = ['pageNumber' => $i, 'width' => 600, 'height' => 800, 'tables' => [], 'blocks' => $blocks];
        }
        $engine = ['pages' => $pages, 'stats' => ['totalPages' => 5]];

        $r = (new TextbookStructureBuilder())->build($engine);
        $concepts = $r['chapters'][0]['topics'][0]['concepts'];
        $names = array_column($concepts, 'name');
        $joined = implode(' | ', $names);

        $this->assertGreaterThanOrEqual(3, count($concepts));
        $this->assertNotContains('Bāchārī', $names, 'Short margin vocabulary should bind to covering concept rather than becoming a fragmented standalone concept');
        $this->assertMatchesRegularExpression('/Political Independence of/i', $joined);
        $this->assertMatchesRegularExpression('/Battle of Saraighat/i', $joined);
        $this->assertMatchesRegularExpression('/Paik System/i', $joined);
        $this->assertVerbatimInvariant($engine, $r);
    }

    public function test_gujarati_narrative_topic_extracts_concepts_offline(): void
    {
        $engine = [
            'pages' => [
                [
                    'pageNumber' => 1, 'width' => 600, 'height' => 800, 'tables' => [],
                    'blocks' => [
                        ['type' => 'heading', 'text' => 'પ્રકરણ 1 કુદરતી સંસાધનો', 'fontSize' => 24, 'bbox' => [70, 70, 360, 100]],
                        ['type' => 'heading', 'text' => 'જળ ચક્ર અને સંરક્ષણ', 'fontSize' => 17, 'bbox' => [70, 120, 320, 140]],
                        ['type' => 'paragraph', 'text' => 'પૃથ્વી પર પાણીના સતત પરિભ્રમણની પ્રક્રિયાને જળ ચક્ર કહે છે. જળ ચક્રને કારણે નદીઓ અને સરોવરોમાં પાણીનું સંતુલન જળવાય છે. વરસાદી પાણીનો સંગ્રહ એક ઉપયોગી પદ્ધતિ છે જેનાથી ભૂગર્ભજળ સ્તર વધારી શકાય છે.', 'fontSize' => 11, 'bbox' => [70, 150, 460, 260]],
                    ],
                ],
            ],
            'stats' => ['totalPages' => 1],
        ];

        $r = (new TextbookStructureBuilder())->build($engine);
        $concepts = $r['chapters'][0]['topics'][0]['concepts'];
        $this->assertNotEmpty($concepts);
        $this->assertStringContainsString('જળ ચક્ર', implode(' ', array_column($concepts, 'name')));
        $this->assertVerbatimInvariant($engine, $r);
    }

    public function test_unheaded_chapter_with_structural_boxes_excludes_fake_topics_and_validates_summary(): void
    {
        $engine = [
            'pages' => [
                [
                    'pageNumber' => 1, 'width' => 600, 'height' => 800, 'tables' => [],
                    'blocks' => [
                        ['type' => 'heading', 'text' => 'Statements and', 'fontSize' => 18, 'bbox' => [70, 60, 300, 82]],
                        ['type' => 'heading', 'text' => '9 Counterexamples', 'fontSize' => 23, 'bbox' => [70, 88, 340, 118]],
                        ['type' => 'paragraph', 'text' => 'Consider the following mathematical claim. A statement that is either true or false is called a proposition. A statement formed by reversing hypothesis and conclusion is the converse.', 'fontSize' => 11, 'bbox' => [70, 140, 500, 220]],
                        ['type' => 'paragraph', 'text' => 'The statement if X then Y is also written as X implies Y. A specific instance showing why a proposition fails is called a counterexample.', 'fontSize' => 11, 'bbox' => [70, 240, 500, 320]],
                        ['type' => 'heading', 'text' => 'Think and Reflect', 'fontSize' => 14, 'bbox' => [70, 340, 240, 360], 'boxed' => true],
                        ['type' => 'paragraph', 'text' => 'Can both a statement and its reverse be false?', 'fontSize' => 11, 'bbox' => [70, 368, 450, 390], 'boxed' => true],
                    ],
                ],
                [
                    'pageNumber' => 2, 'width' => 600, 'height' => 800, 'tables' => [],
                    'blocks' => [
                        ['type' => 'heading', 'text' => 'Discussion', 'fontSize' => 12, 'bbox' => [70, 80, 180, 98], 'boxed' => true],
                        ['type' => 'paragraph', 'text' => 'Each factor pair divides the product cleanly. Wait: repeating factor pairs occur when a number is a square, so odd factor counts and squares imply each other.', 'fontSize' => 11, 'bbox' => [70, 110, 500, 190], 'boxed' => true],
                        ['type' => 'heading', 'text' => 'Example 2:', 'fontSize' => 12, 'bbox' => [70, 220, 160, 240]],
                        ['type' => 'paragraph', 'text' => 'Here is a statement of the Baudhayana Theorem for right-angled triangles. For sides a, b, and hypotenuse c, we have a² + b² = c².', 'fontSize' => 11, 'bbox' => [70, 250, 500, 330]],
                    ],
                ],
                [
                    'pageNumber' => 3, 'width' => 600, 'height' => 800, 'tables' => [],
                    'blocks' => [
                        ['type' => 'heading', 'text' => 'A Note', 'fontSize' => 12, 'bbox' => [70, 80, 150, 98]],
                        ['type' => 'paragraph', 'text' => 'Statements of implication also have other words and sentence structures that express the same meaning cleanly across geometry and number theory.', 'fontSize' => 11, 'bbox' => [70, 110, 500, 180]],
                        ['type' => 'heading', 'text' => 'Exercise Set 9.1', 'fontSize' => 16, 'bbox' => [70, 220, 260, 244]],
                        ['type' => 'list', 'text' => "1. If n is divisible by 24, then it is divisible by 6.\n2. Give a counterexample to any prime claim.", 'items' => ['1. If n is divisible by 24, then it is divisible by 6.', '2. Give a counterexample to any prime claim.'], 'fontSize' => 11, 'bbox' => [70, 260, 500, 340]],
                        ['type' => 'heading', 'text' => 'Chapter Summary', 'fontSize' => 14, 'bbox' => [70, 380, 240, 400]],
                        ['type' => 'list', 'text' => "• A proposition is either true or false.\n• A counterexample shows when a proposition is not true.", 'items' => ['A proposition is either true or false.', 'A counterexample shows when a proposition is not true.'], 'fontSize' => 11, 'bbox' => [70, 410, 500, 470]],
                    ],
                ],
            ],
            'stats' => ['totalPages' => 3],
        ];

        $r = (new TextbookStructureBuilder())->build($engine, [
            'single_chapter_id' => 999,
            'single_chapter_name' => 'Statements and Counterexamples',
        ]);

        $ch = $r['chapters'][0];
        $this->assertSame(1, $ch['page_from']);
        $this->assertSame(3, $ch['page_to']);

        $topicNames = array_column($ch['topics'], 'name');
        foreach (['Discussion', 'A Note', 'Think and Reflect', 'Exercise Set 9.1', 'Chapter Summary'] as $structural) {
            $this->assertNotContains($structural, $topicNames);
        }

        $allConcepts = [];
        foreach ($ch['topics'] as $t) {
            foreach ($t['concepts'] as $c) {
                $allConcepts[] = $c['name'];
            }
        }
        $joined = implode(' | ', $allConcepts);
        $this->assertDoesNotMatchRegularExpression('/\bIf n\b|Discussion Consider|Seen Written/i', $joined);
        $this->assertNotEmpty($ch['exercises'] ?? []);
        $this->assertGreaterThanOrEqual(1, $ch['coverage']['summary_validation']['covered_points'] ?? 0);
        $this->assertVerbatimInvariant($engine, $r);
    }
}
