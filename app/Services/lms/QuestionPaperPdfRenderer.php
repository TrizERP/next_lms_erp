<?php

namespace App\Services\Lms;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Renders question paper HTML to PDF with full Unicode / Hindi (Devanagari) &
 * Indic script support.
 *
 * Legacy Dompdf renders without an Indic font replaced every non-Latin glyph
 * with `?` (`???? ????`). This renderer:
 *   1. Uses headless Chromium / Chrome / Edge when available and non-ASCII text
 *      is present, giving full HarfBuzz OpenType shaping (matras & conjuncts).
 *   2. Falls back to Dompdf configured with the bundled Indic TrueType font
 *      (`resources/fonts/indic/indic-regular.ttf`) plus short-i (`ि`/`િ`)
 *      visual reordering for text outside HTML tags, so PHP-only hosts still
 *      render readable Hindi/Indic PDFs without `?` placeholders.
 */
class QuestionPaperPdfRenderer
{
    public const FONT_FAMILY = 'QuestionPaperIndic';
    public const CREATOR_MARKER = 'EduERP QuestionPaperIndic';

    public static function render(string $htmlPath, string $pdfPath): void
    {
        if (!is_file($htmlPath)) {
            throw new \RuntimeException("htmlToPDF: source HTML file not found: {$htmlPath}");
        }

        $html = (string) file_get_contents($htmlPath);
        if ($html === '') {
            throw new \RuntimeException("htmlToPDF: source HTML file is empty: {$htmlPath}");
        }

        self::renderHtml($html, $pdfPath);
    }

    /**
     * Render an HTML string to a PDF file with Unicode / Indic script support.
     */
    public static function renderHtml(string $html, string $pdfPath): void
    {
        $dir = dirname($pdfPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }

        $html = self::ensureUtf8Meta($html);

        if (self::containsNonAscii($html) && self::renderWithChromium($html, $pdfPath)) {
            return;
        }

        self::renderDompdf($html, $pdfPath);
    }

    /**
     * Render HTML to PDF using Dompdf with the bundled Indic TrueType font.
     */
    public static function renderDompdf(string $html, string $pdfPath): void
    {
        $dir = dirname($pdfPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }

        $html = self::ensureUtf8Meta($html);
        [$regularFont, $boldFont] = self::resolveIndicFonts();

        $fontCacheDir = self::resolveWritableFontCacheDir();

        $options = new Options();
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', true);
        $options->set('defaultPaperSize', 'a4');
        // Keep fontDir and fontCache in the writable cache directory so Dompdf never writes
        // machine-specific paths into resources/fonts/indic/ or fails on read-only font dirs.
        $options->set('fontDir', $fontCacheDir);
        $options->set('fontCache', $fontCacheDir);

        $chroot = [base_path(), storage_path(), public_path(), $fontCacheDir];
        $hasIndicFont = ($regularFont !== null && is_file($regularFont));
        if ($hasIndicFont) {
            $chroot[] = dirname($regularFont);
            $html = self::injectIndicFontCss($html);
            $html = self::reorderIndicShortIInHtml($html);
        } else {
            $options->set('defaultFont', 'DejaVu Sans');
        }

        $options->set('chroot', array_values(array_unique($chroot)));

        $dompdf = new Dompdf($options);
        $indicRegistered = false;
        if ($hasIndicFont) {
            $indicRegistered = self::registerIndicFontWithDompdf($dompdf, $fontCacheDir, $regularFont, $boldFont);
        }

        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        if ($indicRegistered) {
            $dompdf->addInfo('Creator', self::CREATOR_MARKER);
        }

        file_put_contents($pdfPath, $dompdf->output());

        if (!is_file($pdfPath)) {
            throw new \RuntimeException("htmlToPDF: failed to write PDF to {$pdfPath}");
        }
    }

    /**
     * Returns true when a stored PDF is missing or was generated before Indic font
     * support existed (contains `??` glyph placeholders for non-ASCII questions/title).
     */
    public static function needsRegeneration(object $paper, ?string $storedPdfPath): bool
    {
        if ($storedPdfPath === null || !is_file($storedPdfPath) || (int) @filesize($storedPdfPath) < 100) {
            return true;
        }

        $paperId = (int) ($paper->id ?? 0);
        if ($paperId <= 0 || !self::paperContainsNonAscii($paper)) {
            return false;
        }

        $bytes = @file_get_contents($storedPdfPath);
        if (!is_string($bytes) || $bytes === '') {
            return true;
        }

        // Newly rendered PDFs (via headless Chromium or Indic-font Dompdf) carry
        // their producer/creator signature, unless they still somehow emitted `??`.
        $hasModernSignature = str_contains($bytes, self::CREATOR_MARKER)
            || str_contains($bytes, self::FONT_FAMILY)
            || str_contains($bytes, 'Skia/PDF');

        try {
            $parser = new Parser();
            $parsed = $parser->parseContent($bytes);
            $details = $parsed->getDetails();
            $creator = (string) ($details['Creator'] ?? '');
            $producer = (string) ($details['Producer'] ?? '');
            if (str_contains($creator, self::CREATOR_MARKER) || str_contains($producer, 'Skia/PDF')) {
                $hasModernSignature = true;
            }
            $text = $parsed->getText();
            if (preg_match('/\?{2,}/', $text)) {
                return true;
            }
            if (!$hasModernSignature && !self::containsNonAscii($text)) {
                return true;
            }
            if (self::usesOnlyNonIndicFonts($parsed)) {
                return true;
            }
        } catch (Throwable) {
            return !$hasModernSignature;
        }

        return !$hasModernSignature;
    }

    private static function usesOnlyNonIndicFonts(\Smalot\PdfParser\Document $parsed): bool
    {
        $fonts = $parsed->getFonts();
        if ($fonts === []) {
            return false;
        }

        foreach ($fonts as $font) {
            $name = strtolower((string) $font->getName());
            if ($name === '') {
                continue;
            }
            $isCoreOrDejaVu = str_contains($name, 'helvetica')
                || str_contains($name, 'times')
                || str_contains($name, 'courier')
                || str_contains($name, 'dejavu')
                || str_contains($name, 'zapfdingbats')
                || str_contains($name, 'symbol');
            if (!$isCoreOrDejaVu) {
                return false;
            }
        }

        return true;
    }

    public static function paperContainsNonAscii(object $paper): bool
    {
        if (self::containsNonAscii((string) ($paper->paper_name ?? '') . ' ' . (string) ($paper->paper_desc ?? ''))) {
            return true;
        }

        $qIds = array_values(array_filter(array_map('intval', explode(',', (string) ($paper->question_ids ?? '')))));
        if ($qIds === []) {
            return false;
        }

        $titles = DB::table('lms_question_master')
            ->whereIn('id', array_slice($qIds, 0, 50))
            ->pluck('question_title');

        foreach ($titles as $title) {
            if (self::containsNonAscii((string) $title)) {
                return true;
            }
        }

        $answers = DB::table('answer_master')
            ->whereIn('question_id', array_slice($qIds, 0, 50))
            ->limit(100)
            ->pluck('answer');

        foreach ($answers as $ans) {
            if (self::containsNonAscii((string) $ans)) {
                return true;
            }
        }

        return false;
    }

    public static function containsNonAscii(string $text): bool
    {
        return preg_match('/[^\x00-\x7F]/u', $text) === 1;
    }

    /**
     * Try headless Chromium / Chrome / Edge for full HarfBuzz Devanagari & Indic shaping.
     */
    public static function renderWithChromium(string $html, string $pdfPath): bool
    {
        $binary = self::findChromiumBinary();
        if ($binary === null) {
            return false;
        }

        [$regularFont, $boldFont] = self::resolveIndicFonts();
        if ($regularFont !== null && is_file($regularFont)) {
            $html = self::injectChromiumFallbackFontCss($html, $regularFont, $boldFont);
        }

        $tmpBase = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qp_pdf_' . bin2hex(random_bytes(6));
        $profileDir = $tmpBase . '_profile';
        $tmpHtml = $tmpBase . '.html';

        @mkdir($profileDir, 0777, true);
        file_put_contents($tmpHtml, $html);

        try {
            $uri = 'file:///' . ltrim(str_replace('\\', '/', $tmpHtml), '/');
            $isWindows = stripos(PHP_OS_FAMILY, 'Windows') !== false;
            $cmd = [
                $binary,
                '--headless=new',
                '--disable-gpu',
                '--no-pdf-header-footer',
                '--allow-file-access-from-files',
            ];
            if (!$isWindows) {
                $cmd[] = '--no-sandbox';
                $cmd[] = '--disable-dev-shm-usage';
            }
            $cmd[] = '--user-data-dir=' . $profileDir;
            $cmd[] = '--print-to-pdf=' . $pdfPath;
            $cmd[] = $uri;

            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $proc = @proc_open($cmd, $descriptors, $pipes);
            if (!is_resource($proc)) {
                return false;
            }

            fclose($pipes[0]);
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);

            if (is_file($pdfPath) && (int) @filesize($pdfPath) > 500) {
                $head = @file_get_contents($pdfPath, false, null, 0, 8);
                if (is_string($head) && str_starts_with($head, '%PDF-')) {
                    return true;
                }
            }
        } catch (Throwable $e) {
            Log::warning('Chromium question-paper PDF render failed; falling back to Dompdf: ' . $e->getMessage());
        } finally {
            @unlink($tmpHtml);
            self::removeDirectory($profileDir);
        }

        return false;
    }

    /**
     * Reorder Devanagari short-i (`ि` U+093F) and Gujarati short-i (`િ` U+0ABF)
     * in visible text nodes only so unshaped Dompdf places the matra before the consonant cluster.
     */
    public static function reorderIndicShortIInHtml(string $html): string
    {
        $parts = preg_split('/(<style\b[^>]*>.*?<\/style>|<script\b[^>]*>.*?<\/script>|<[^>]+>)/is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts)) {
            return $html;
        }

        foreach ($parts as $idx => $part) {
            if ($part === '' || str_starts_with($part, '<')) {
                continue;
            }
            $decoded = html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            // Devanagari U+093F (keep nukta U+093C bound to its consonant)
            $decoded = (string) preg_replace_callback(
                '/((?:[\x{0915}-\x{0939}\x{0958}-\x{095F}]\x{093C}?\x{094D})*[\x{0915}-\x{0939}\x{0958}-\x{095F}]\x{093C}?)\x{093F}/u',
                fn ($m) => "\u{093F}" . $m[1],
                $decoded
            );
            // Gujarati U+0ABF (keep nukta U+0ABC bound to its consonant)
            $decoded = (string) preg_replace_callback(
                '/((?:[\x{0A95}-\x{0AB9}]\x{0ABC}?\x{0ACD})*[\x{0A95}-\x{0AB9}]\x{0ABC}?)\x{0ABF}/u',
                fn ($m) => "\u{0ABF}" . $m[1],
                $decoded
            );
            $parts[$idx] = htmlspecialchars($decoded, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
        }

        return implode('', $parts);
    }

    private static function resolveWritableFontCacheDir(): string
    {
        $candidates = [
            storage_path('framework/dompdf-fonts'),
            sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dompdf-fonts',
        ];

        foreach ($candidates as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0777, true);
            }
            if (is_dir($dir) && is_writable($dir)) {
                return $dir;
            }
        }

        return storage_path('framework/dompdf-fonts');
    }

    private static function registerIndicFontWithDompdf(
        Dompdf $dompdf,
        string $fontCacheDir,
        string $regularFont,
        ?string $boldFont
    ): bool {
        $bold = ($boldFont !== null && is_file($boldFont)) ? $boldFont : $regularFont;
        $metrics = $dompdf->getFontMetrics();

        $existingNormal = $metrics->getFont(self::FONT_FAMILY, 'normal');
        if ($existingNormal !== null && is_file($existingNormal . '.ufm')) {
            return true;
        }

        // If installed-fonts.json already maps QuestionPaperIndic to existing local metric files
        // inside $fontCacheDir, bind them directly into FontMetrics (even if is_readable() returned
        // false on Windows ACLs during Dompdf's constructor); otherwise register from the TTFs.
        $installedPath = $fontCacheDir . DIRECTORY_SEPARATOR . 'installed-fonts.json';
        $familyKey = strtolower(self::FONT_FAMILY);

        if (is_file($installedPath)) {
            $installed = json_decode((string) @file_get_contents($installedPath), true);
            if (is_array($installed) && isset($installed[$familyKey]['normal'], $installed[$familyKey]['bold'])) {
                $resolvePath = static function (string $entry) use ($fontCacheDir): string {
                    return (str_contains($entry, '/') || str_contains($entry, '\\'))
                        ? $entry
                        : $fontCacheDir . DIRECTORY_SEPARATOR . $entry;
                };
                $normalBase = $resolvePath((string) $installed[$familyKey]['normal']);
                $boldBase = $resolvePath((string) $installed[$familyKey]['bold']);
                if (is_file($normalBase . '.ufm') && is_file($boldBase . '.ufm')) {
                    $metrics->setFontFamily(self::FONT_FAMILY, [
                        'normal' => $normalBase,
                        'bold' => $boldBase,
                    ]);
                    if ($metrics->getFont(self::FONT_FAMILY, 'normal') !== null) {
                        return true;
                    }
                }
            }
        }

        $regOk = $metrics->registerFont(
            ['family' => self::FONT_FAMILY, 'style' => 'normal', 'weight' => 'normal'],
            $regularFont
        );
        $metrics->registerFont(
            ['family' => self::FONT_FAMILY, 'style' => 'normal', 'weight' => 'bold'],
            $bold
        );

        return $regOk && $metrics->getFont(self::FONT_FAMILY, 'normal') !== null;
    }

    /**
     * @return array{0:?string, 1:?string} [regularPath, boldPath]
     */
    private static function resolveIndicFonts(): array
    {
        $candidates = [
            [resource_path('fonts/indic/indic-regular.ttf'), resource_path('fonts/indic/indic-bold.ttf')],
            [storage_path('fonts/indic-regular.ttf'), storage_path('fonts/indic-bold.ttf')],
            ['/usr/share/fonts/truetype/noto/NotoSansDevanagari-Regular.ttf', '/usr/share/fonts/truetype/noto/NotoSansDevanagari-Bold.ttf'],
            ['/usr/share/fonts/truetype/lohit-devanagari/Lohit-Devanagari.ttf', null],
            ['/usr/share/fonts/truetype/freefont/FreeSans.ttf', '/usr/share/fonts/truetype/freefont/FreeSansBold.ttf'],
            ['C:/Program Files/Microsoft Office/root/vfs/Fonts/private/NIRMALA.TTF', 'C:/Program Files/Microsoft Office/root/vfs/Fonts/private/NIRMALAB.TTF'],
        ];

        foreach ($candidates as [$reg, $bold]) {
            if (is_string($reg) && is_file($reg)) {
                return [$reg, (is_string($bold) && is_file($bold)) ? $bold : $reg];
            }
        }

        return [null, null];
    }

    private static function injectIndicFontCss(string $html): string
    {
        $css = sprintf(
            "<style>\n"
            . "html, body, *, h1, h2, h3, h4, h5, h6, p, div, span, table, thead, tbody, tr, th, td, ul, ol, li, strong, b, em, i, u, a, label, small, sub, sup {\n"
            . "  font-family: '%s', 'DejaVu Sans', sans-serif !important;\n"
            . "}\n"
            . "</style>\n",
            self::FONT_FAMILY
        );

        return self::injectHeadStyle($html, $css);
    }

    private static function injectChromiumFallbackFontCss(string $html, string $regularFont, ?string $boldFont): string
    {
        $regUri = 'file:///' . ltrim(str_replace('\\', '/', $regularFont), '/');
        $boldUri = 'file:///' . ltrim(str_replace('\\', '/', $boldFont ?: $regularFont), '/');

        $css = sprintf(
            "<style>\n"
            . "@font-face { font-family: '%s'; src: url('%s') format('truetype'); font-weight: normal; font-style: normal; }\n"
            . "@font-face { font-family: '%s'; src: url('%s') format('truetype'); font-weight: bold; font-style: normal; }\n"
            . "html, body, table, th, td, div, p, span, li, h1, h2, h3, h4, strong, b {\n"
            . "  font-family: 'Noto Sans Devanagari', 'Noto Sans Gujarati', 'Noto Sans', 'Nirmala UI', 'Mangal', 'Lohit Devanagari', '%s', 'DejaVu Sans', sans-serif !important;\n"
            . "}\n"
            . "</style>\n",
            self::FONT_FAMILY,
            $regUri,
            self::FONT_FAMILY,
            $boldUri,
            self::FONT_FAMILY
        );

        return self::injectHeadStyle($html, $css);
    }

    private static function injectHeadStyle(string $html, string $css): string
    {
        if (stripos($html, '</head>') !== false) {
            return (string) preg_replace('/<\/head>/i', $css . '</head>', $html, 1);
        }

        return $css . $html;
    }

    private static function ensureUtf8Meta(string $html): string
    {
        if (preg_match('/<meta[^>]+charset=/i', $html) === 1) {
            return $html;
        }

        if (stripos($html, '<head>') !== false) {
            return (string) preg_replace('/<head>/i', "<head>\n<meta charset=\"UTF-8\">", $html, 1);
        }

        return "<!DOCTYPE html><html><head><meta charset=\"UTF-8\"></head><body>{$html}</body></html>";
    }

    private static function findChromiumBinary(): ?string
    {
        $configured = trim((string) env('QUESTION_PAPER_CHROMIUM_BIN', ''));
        if ($configured !== '' && is_file($configured)) {
            return $configured;
        }

        if (stripos(PHP_OS_FAMILY, 'Windows') !== false) {
            foreach ([
                'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
                'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
                'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
                'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
            ] as $winPath) {
                if (is_file($winPath)) {
                    return $winPath;
                }
            }

            return null;
        }

        foreach (['google-chrome', 'chromium', 'chromium-browser', 'microsoft-edge'] as $bin) {
            $resolved = trim((string) @shell_exec('command -v ' . escapeshellarg($bin) . ' 2>/dev/null'));
            if ($resolved !== '' && is_file($resolved)) {
                return $resolved;
            }
        }

        foreach (['/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser'] as $linuxPath) {
            if (is_file($linuxPath)) {
                return $linuxPath;
            }
        }

        return null;
    }

    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? self::removeDirectory($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
