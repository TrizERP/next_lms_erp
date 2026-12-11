<?php

namespace Tests\Unit;

use App\Services\Lms\QuestionPaperPdfRenderer;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;

class QuestionPaperPdfRendererTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $app = new Application(dirname(__DIR__, 2));
        Container::setInstance($app);

        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qp_unit_' . bin2hex(random_bytes(5));
        @mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
        parent::tearDown();
    }

    public function test_dompdf_renders_hindi_worksheet_with_embedded_indic_font_and_clean_font_dir(): void
    {
        $html = <<<'HTML'
<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"></head>
<body>
    <h2>पेड़ की बात - Worksheet Question Paper</h2>
    <div class="instructions"><strong>Instructions:</strong> पेड़ की बात</div>
    <div class="question-title">1) &nbsp;&nbsp; पौधों की वृद्धि किन कारणों से प्रभावित होती है? <span>(1)</span></div>
    <table>
        <tr><td>सूर्य का प्रकाश</td></tr>
        <tr><td>मिट्टी और पानी</td></tr>
    </table>
    <div class="question-title">2) &nbsp;&nbsp; जड़ें ज़मीन से क्या ग्रहण करती हैं? <span>(1)</span></div>
</body>
</html>
HTML;

        $pdfPath = $this->tempDir . DIRECTORY_SEPARATOR . 'hindi_worksheet.pdf';
        QuestionPaperPdfRenderer::renderDompdf($html, $pdfPath);

        $this->assertFileExists($pdfPath);
        $bytes = (string) file_get_contents($pdfPath);
        $this->assertStringStartsWith('%PDF-', $bytes);

        $parser = new Parser();
        $parsed = $parser->parseContent($bytes);
        $text = $parsed->getText();

        $this->assertDoesNotMatchRegularExpression('/\?{2,}/', $text);
        $this->assertStringContainsString('पेड़ की बात', $text);
        $this->assertStringContainsString('Worksheet Question Paper', $text);

        // Ensure an Indic TrueType font is embedded (not falling back to Times/Helvetica/DejaVu only).
        $fontNames = array_map(static fn ($f) => strtolower((string) $f->getName()), $parsed->getFonts());
        $hasIndicFont = false;
        foreach ($fontNames as $name) {
            if (!str_contains($name, 'helvetica') && !str_contains($name, 'times') && !str_contains($name, 'dejavu')) {
                $hasIndicFont = true;
                break;
            }
        }
        $this->assertTrue($hasIndicFont, 'Expected an embedded Indic font, got: ' . implode(', ', $fontNames));

        // Ensure Dompdf did not pollute resources/fonts/indic with machine-specific installed-fonts.json.
        $this->assertFileDoesNotExist(dirname(__DIR__, 2) . '/resources/fonts/indic/installed-fonts.json');
    }

    public function test_reorder_indic_short_i_keeps_nukta_bound_to_consonant(): void
    {
        $input = '<p class="q">ड़िया फ़िर किस <b>ज़िंदगी</b></p>';
        $reordered = QuestionPaperPdfRenderer::reorderIndicShortIInHtml($input);

        // HTML tags remain untouched, while short-i moves before consonant (+ nukta) cluster.
        $this->assertStringStartsWith('<p class="q">', $reordered);
        $this->assertStringContainsString("\u{093F}ड़या", $reordered);
        $this->assertStringContainsString("\u{093F}फ़र", $reordered);
        $this->assertStringContainsString("\u{093F}कस", $reordered);
        $this->assertStringContainsString("<b>\u{093F}ज़ंदगी</b>", $reordered);
    }

    public function test_needs_regeneration_detects_question_mark_and_dejavu_fallback_pdfs(): void
    {
        $paper = (object) [
            'id' => 999999,
            'paper_name' => 'पेड़ की बात - Worksheet Question Paper',
            'paper_desc' => 'पेड़ की बात',
            'question_ids' => '',
        ];

        // 1. Broken Helvetica/Times PDF containing ???? placeholders.
        $brokenPdf = $this->tempDir . DIRECTORY_SEPARATOR . 'broken.pdf';
        $dompdf1 = new Dompdf(new Options());
        $dompdf1->loadHtml('<html><body><h2>पेड़ की बात - Worksheet Question Paper</h2></body></html>', 'UTF-8');
        $dompdf1->render();
        file_put_contents($brokenPdf, $dompdf1->output());
        $this->assertTrue(QuestionPaperPdfRenderer::needsRegeneration($paper, $brokenPdf));

        // 2. DejaVuSans-only PDF (draws tofu boxes even though ToUnicode text has Hindi).
        $dejavuPdf = $this->tempDir . DIRECTORY_SEPARATOR . 'dejavu.pdf';
        $opts2 = new Options();
        $opts2->set('defaultFont', 'DejaVu Sans');
        $dompdf2 = new Dompdf($opts2);
        $dompdf2->loadHtml('<html><body style="font-family: DejaVu Sans;"><h2>पेड़ की बात</h2></body></html>', 'UTF-8');
        $dompdf2->render();
        file_put_contents($dejavuPdf, $dompdf2->output());
        $this->assertTrue(QuestionPaperPdfRenderer::needsRegeneration($paper, $dejavuPdf));

        // 3. Valid Indic PDF rendered by QuestionPaperPdfRenderer.
        $validPdf = $this->tempDir . DIRECTORY_SEPARATOR . 'valid.pdf';
        QuestionPaperPdfRenderer::renderDompdf('<html><head><meta charset="UTF-8"></head><body><h2>पेड़ की बात</h2></body></html>', $validPdf);
        $this->assertFalse(QuestionPaperPdfRenderer::needsRegeneration($paper, $validPdf));
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
