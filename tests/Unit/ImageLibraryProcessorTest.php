<?php

namespace Tests\Unit;

use App\Services\ImageLibrary\ImageMetadata;
use App\Services\ImageLibrary\ImageProcessor;
use PHPUnit\Framework\TestCase;

/**
 * ImageProcessor and ImageMetadata, against real pictures generated with GD. Plain PHPUnit TestCase on purpose: nothing
 * here needs the framework, and phpunit.xml points at the live shared database.
 */
class ImageLibraryProcessorTest extends TestCase
{
    /** A picture with real structure (seeded shapes), so its hash is meaningful and reproducible. */
    private function picture(int $width, int $height, int $seed, bool $alpha = false): \GdImage
    {
        mt_srand($seed);
        $im = imagecreatetruecolor($width, $height);
        if ($alpha) {
            imagealphablending($im, false);
            imagesavealpha($im, true);
            imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
            imagealphablending($im, true);
        } else {
            imagefill($im, 0, 0, imagecolorallocate($im, 245, 245, 245));
        }
        for ($i = 0; $i < 14; $i++) {
            $color = imagecolorallocate($im, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
            imagefilledrectangle($im, mt_rand(0, $width - 1), mt_rand(0, $height - 1), mt_rand(0, $width - 1), mt_rand(0, $height - 1), $color);
            imagefilledellipse($im, mt_rand(0, $width), mt_rand(0, $height), mt_rand(10, (int) ($width / 2)), mt_rand(10, (int) ($height / 2)), $color);
        }

        return $im;
    }

    private function png(\GdImage $im): string
    {
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    private function jpeg(\GdImage $im, int $quality = 90): string
    {
        ob_start();
        imagejpeg($im, null, $quality);

        return (string) ob_get_clean();
    }

    private function webp(\GdImage $im): string
    {
        ob_start();
        imagewebp($im);

        return (string) ob_get_clean();
    }

    public function test_it_reads_the_format_size_and_hashes_of_each_supported_type(): void
    {
        $im = $this->picture(400, 300, 1);

        foreach ([['png', 'image/png', $this->png($im)], ['jpg', 'image/jpeg', $this->jpeg($im)], ['webp', 'image/webp', $this->webp($im)]] as [$format, $mime, $bytes]) {
            $r = ImageProcessor::inspect($bytes);

            $this->assertNotNull($r, $format);
            $this->assertSame($format, $r['format']);
            $this->assertSame($mime, $r['mime']);
            $this->assertSame(400, $r['width']);
            $this->assertSame(300, $r['height']);
            $this->assertSame(hash('sha256', $bytes), $r['sha256']);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $r['phash64']);
        }
    }

    public function test_it_refuses_what_it_cannot_safely_decode(): void
    {
        $this->assertNull(ImageProcessor::inspect('not an image at all'));
        $this->assertNull(ImageProcessor::inspect(''));
        $this->assertNull(ImageProcessor::inspect('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'), 'SVG is not accepted');

        // A truncated PNG has a valid header and undecodable pixels.
        $png = $this->png($this->picture(200, 200, 2));
        $this->assertNull(ImageProcessor::inspect(substr($png, 0, 120)));

        // The megapixel cap is checked from the header, before any decode.
        $this->assertNull(ImageProcessor::inspect($png, 0));
    }

    public function test_it_detects_transparency(): void
    {
        $this->assertTrue(ImageProcessor::inspect($this->png($this->picture(120, 120, 3, true)))['has_alpha']);
        $this->assertFalse(ImageProcessor::inspect($this->png($this->picture(120, 120, 3, false)))['has_alpha']);
        $this->assertFalse(ImageProcessor::inspect($this->jpeg($this->picture(120, 120, 3)))['has_alpha']);
    }

    public function test_a_copy_at_another_size_or_quality_is_a_near_duplicate_and_another_picture_is_not(): void
    {
        $original = $this->picture(800, 600, 7);
        $hash = ImageProcessor::inspect($this->png($original))['phash64'];

        $half = imagescale($original, 400, 300, IMG_BICUBIC);
        $recompressed = ImageProcessor::inspect($this->jpeg($original, 40))['phash64'];

        $this->assertLessThanOrEqual(8, ImageProcessor::hamming($hash, ImageProcessor::inspect($this->png($half))['phash64']), 'resized copy');
        $this->assertLessThanOrEqual(8, ImageProcessor::hamming($hash, $recompressed), 'recompressed copy');

        $different = ImageProcessor::inspect($this->png($this->picture(800, 600, 99)))['phash64'];
        $this->assertGreaterThan(8, ImageProcessor::hamming($hash, $different), 'a different picture');

        // The SHA-256 does NOT catch the copies: that is why the perceptual hash exists.
        $this->assertNotSame(
            ImageProcessor::inspect($this->png($original))['sha256'],
            ImageProcessor::inspect($this->png($half))['sha256']
        );
    }

    public function test_hamming_distance(): void
    {
        $this->assertSame(0, ImageProcessor::hamming('0000000000000000', '0000000000000000'));
        $this->assertSame(64, ImageProcessor::hamming('0000000000000000', 'ffffffffffffffff'));
        $this->assertSame(1, ImageProcessor::hamming('0000000000000000', '0000000000000001'));
        $this->assertSame(4, ImageProcessor::hamming('f000000000000000', '0000000000000000'));
        // Garbage in is "as different as possible", never a false match.
        $this->assertSame(64, ImageProcessor::hamming('abc', '0000000000000000'));
        $this->assertSame(64, ImageProcessor::hamming('zzzzzzzzzzzzzzzz', '0000000000000000'));
    }

    public function test_a_rendition_shrinks_the_longest_edge_to_webp_and_is_skipped_when_the_original_is_small_enough(): void
    {
        $bytes = $this->png($this->picture(2000, 1000, 5));

        $r = ImageProcessor::rendition($bytes, 1280);
        $this->assertNotNull($r);
        $this->assertSame(1280, $r['width']);
        $this->assertSame(640, $r['height']);
        $this->assertSame('image/webp', $r['mime']);
        $this->assertSame(1280, ImageProcessor::inspect($r['bytes'])['width'], 'the rendition is itself a valid picture');

        $this->assertNull(ImageProcessor::rendition($bytes, 2000), 'already that size');
        $this->assertNull(ImageProcessor::rendition($bytes, 4000), 'never upscaled');
        $this->assertNull(ImageProcessor::rendition('garbage', 320));
    }

    public function test_a_rendition_keeps_transparency(): void
    {
        $r = ImageProcessor::rendition($this->png($this->picture(900, 900, 11, true)), 300);

        $this->assertNotNull($r);
        $this->assertTrue(ImageProcessor::inspect($r['bytes'])['has_alpha'], 'a transparent diagram stays transparent');
    }

    public function test_resolution_tiers(): void
    {
        $cfg = ['floor_px' => 1280, 'hd_px' => 1920, 'uhd_px' => 3840];

        $this->assertSame('below_floor', ImageMetadata::resolutionTier(800, 600, false, $cfg));
        $this->assertSame('below_floor', ImageMetadata::resolutionTier(1279, 100, false, $cfg));
        $this->assertSame('standard', ImageMetadata::resolutionTier(1280, 720, false, $cfg));
        $this->assertSame('hd', ImageMetadata::resolutionTier(1920, 1080, false, $cfg));
        $this->assertSame('uhd', ImageMetadata::resolutionTier(3840, 2160, false, $cfg));
        $this->assertSame('hd', ImageMetadata::resolutionTier(1000, 2000, false, $cfg), 'portrait uses its longest edge');
        $this->assertSame('vector', ImageMetadata::resolutionTier(10, 10, true, $cfg));
    }

    public function test_the_credit_line_strips_markup_and_omits_what_is_missing(): void
    {
        $this->assertSame(
            '"Heart diagram" by Jane Doe, https://commons.wikimedia.org/wiki/File:Heart.png, CC BY-SA 4.0.',
            ImageMetadata::attribution([
                'title' => 'Heart diagram',
                'creator' => '<a href="//commons.wikimedia.org/wiki/User:Jane" title="User:Jane">Jane Doe</a>',
                'source_url' => 'https://commons.wikimedia.org/wiki/File:Heart.png',
                'license_code' => 'CC BY-SA 4.0',
            ])
        );
        $this->assertSame('"Leaf".', ImageMetadata::attribution(['title' => 'Leaf', 'license_code' => 'own work']));
        $this->assertSame('Image, NASA media usage guidelines.', ImageMetadata::attribution(['license_code' => 'NASA media usage guidelines']));
        $this->assertSame('"AT&T chart" by R&D.', ImageMetadata::attribution(['title' => 'AT&amp;T chart', 'creator' => 'R&amp;D']));
    }

    public function test_retrieval_text_carries_every_searchable_word_once_in_plain_words(): void
    {
        $text = ImageMetadata::retrievalText([
            'title' => 'Human heart',
            'alt_text' => 'Diagram of the four chambers of the human heart',
            'teaches' => 'Learner can name the chambers',
            'image_type_label' => 'Labelled diagram',
            'style_label' => 'Textbook schematic',
            'keywords_en' => ['heart', ' ', 'chambers'],
            'synonyms' => ['cardiac'],
            'depicts' => [['label' => 'heart', 'qid' => 'Q1072'], 'atrium'],
            'topic_names' => ['Transportation in human beings'],
            'keywords_i18n' => ['hi' => ['हृदय']],
            'long_description' => 'A cut-away view.',
        ]);

        foreach (['Human heart', 'Labelled diagram', 'Textbook schematic', 'cardiac', 'atrium', 'Transportation in human beings', 'हृदय', 'cut-away'] as $needle) {
            $this->assertStringContainsString($needle, $text);
        }
        // Blank keywords add nothing, and the long description is last so it cannot outrank the exact fields.
        $this->assertStringNotContainsString("\n\n", $text);
        $this->assertGreaterThan(strpos($text, 'Human heart'), strpos($text, 'cut-away'));
    }

    public function test_the_long_description_is_capped(): void
    {
        $text = ImageMetadata::retrievalText(['title' => 'T', 'long_description' => str_repeat('word ', 2000)]);

        $this->assertLessThan(1700, mb_strlen($text));
    }
}
