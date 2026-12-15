<?php

namespace App\Services\Documents\Understanding;

use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Lightweight, strictly offline curriculum PDF detector.
 *
 * Inspects only the original filename and up to the first 3 pages of the PDF text layer
 * (no external OCR APIs, no Node engine spawn, no full-document parsing) so general uploads
 * that are actually curriculum/syllabus PDFs automatically route into the PDF engine without
 * duplicate full-document extraction or classification loops.
 */
class LocalCurriculumDetector
{
    private const MAX_PEEK_PAGES = 3;

    /** @var array<string,int> */
    private const POSITIVE_FILENAME_SIGNALS = [
        'curriculum' => 5,
        'syllabus' => 5,
        'learning outcome' => 5,
        'learning_outcome' => 5,
        'learning-outcome' => 5,
        'scheme of work' => 4,
        'course outline' => 4,
        'ncert' => 2,
        'ncf' => 3,
        'पाठ्यक्रम' => 5,
        'અભ્યાસક્રમ' => 5,
    ];

    /** @var array<string,int> */
    private const POSITIVE_TEXT_SIGNALS = [
        'curriculum' => 3,
        'syllabus' => 3,
        'learning outcomes' => 4,
        'learning outcome' => 3,
        'pedagogical' => 3,
        'competencies' => 2,
        'course objectives' => 3,
        'scheme of studies' => 3,
        'unit-wise' => 3,
        'weightage' => 2,
        'marks distribution' => 2,
        'prescribed textbook' => 3,
        'periods allotted' => 3,
        'पाठ्यक्रम' => 4,
        'अधिगम प्रतिफल' => 4,
        'અભ્યાસક્રમ' => 4,
        'અધ્યયન નિષ્પત્તિ' => 4,
    ];

    /** @var array<string,int> */
    private const NEGATIVE_SIGNALS = [
        'tax invoice' => 6,
        'purchase order' => 6,
        'salary slip' => 6,
        'payslip' => 6,
        'minutes of meeting' => 5,
        'service level agreement' => 5,
        'office order' => 5,
        'question paper' => 5,
        'answer all questions' => 5,
        'maximum marks' => 4,
        'time allowed' => 4,
        'circular no' => 4,
    ];

    /**
     * @return array{is_curriculum:bool,uncertain:bool,confidence:float,reasons:list<string>}
     */
    public function detect(string $localPdfPath, string $originalFileName): array
    {
        $nameLower = mb_strtolower($originalFileName);
        $score = 0;
        $reasons = [];

        foreach (self::POSITIVE_FILENAME_SIGNALS as $term => $weight) {
            if (str_contains($nameLower, $term)) {
                $score += $weight;
                $reasons[] = "filename:{$term}";
            }
        }

        $peekText = $this->peekFirstPagesText($localPdfPath);
        $textLower = mb_strtolower($peekText);

        if ($textLower !== '') {
            foreach (self::POSITIVE_TEXT_SIGNALS as $term => $weight) {
                if (str_contains($textLower, $term)) {
                    $score += $weight;
                    $reasons[] = "text:{$term}";
                }
            }
        }

        $haystack = $nameLower . "\n" . $textLower;
        $negativeScore = 0;
        foreach (self::NEGATIVE_SIGNALS as $term => $weight) {
            if (str_contains($haystack, $term)) {
                $negativeScore += $weight;
                $reasons[] = "negative:{$term}";
            }
        }

        $net = $score - $negativeScore;

        // Confident curriculum PDF
        if ($net >= 5) {
            return [
                'is_curriculum' => true,
                'uncertain' => false,
                'confidence' => min(0.98, round(0.65 + ($net - 5) * 0.05, 2)),
                'reasons' => $reasons,
            ];
        }

        // Weak / conflicting signal (or scanned PDF with no text layer whose filename wasn't conclusive):
        // do not auto-reroute, but mark uncertain so the teacher can manually correct the type if needed.
        $uncertain = ($score >= 2 && $net > 0) || (mb_strlen(trim($peekText)) < 25 && $negativeScore === 0);

        return [
            'is_curriculum' => false,
            'uncertain' => $uncertain,
            'confidence' => $net > 0 ? round(min(0.6, 0.35 + $net * 0.06), 2) : 0.15,
            'reasons' => $reasons,
        ];
    }

    private function peekFirstPagesText(string $localPdfPath): string
    {
        if ($localPdfPath === '' || !is_file($localPdfPath) || !is_readable($localPdfPath)) {
            return '';
        }
        try {
            $parser = new Parser();
            $pdf = $parser->parseFile($localPdfPath);
            $pages = $pdf->getPages();
            $chunks = [];
            foreach (array_slice($pages, 0, self::MAX_PEEK_PAGES) as $page) {
                $chunks[] = trim((string) $page->getText());
                if (mb_strlen(implode("\n", $chunks)) >= 6000) {
                    break;
                }
            }

            return mb_substr(implode("\n", $chunks), 0, 6000);
        } catch (Throwable) {
            return '';
        }
    }
}
