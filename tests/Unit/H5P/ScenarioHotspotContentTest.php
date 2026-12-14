<?php

namespace Tests\Unit\H5P;

use App\Services\lms\H5P\ScenarioHotspotContent as C;
use PHPUnit\Framework\TestCase;

/** NO DATABASE, no framework (phpunit.xml points at the live shared DB): plain PHPUnit on a pure class. */
class ScenarioHotspotContentTest extends TestCase
{
    public function test_percent_is_clamped_and_rounded(): void
    {
        $this->assertSame(50.0, C::percent('abc'));
        $this->assertSame(0.0, C::percent(-4));
        $this->assertSame(100.0, C::percent(180));
        $this->assertSame(33.3333, C::percent(33.333333));
    }

    public function test_youtube_links_become_a_nocookie_embed(): void
    {
        foreach ([
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'https://youtu.be/dQw4w9WgXcQ?t=3',
            'https://www.youtube.com/embed/dQw4w9WgXcQ',
            'https://www.youtube.com/shorts/dQw4w9WgXcQ',
            'https://m.youtube.com/watch?feature=share&v=dQw4w9WgXcQ',
        ] as $url) {
            $this->assertSame('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', C::mediaUrl('video', $url)['url'], $url);
        }
        $this->assertNull(C::youtubeId('https://evil.example/watch?v=dQw4w9WgXcQ'));
        // A YouTube link is only a video, never an image or audio source.
        $this->assertNotNull(C::mediaUrl('image', 'https://youtu.be/dQw4w9WgXcQ')['error']);
    }

    public function test_media_urls_are_restricted(): void
    {
        $this->assertNull(C::mediaUrl('image', 'https://cdn.example.org/a/b.PNG')['error']);
        $this->assertNull(C::mediaUrl('audio', 'https://cdn.example.org/a.mp3')['error']);
        $this->assertNull(C::mediaUrl('video', 'https://cdn.example.org/a.mp4')['error']);

        foreach ([
            'javascript:alert(1)',
            'data:image/png;base64,AAAA',
            'http://cdn.example.org/a.png',
            'https://user:pw@cdn.example.org/a.png',
            'https://localhost/a.png',
            'https://127.0.0.1/a.png',
            'https://192.168.1.5/a.png',
            'https://169.254.169.254/a.png',
            'https://[::1]/a.png',
            'https://cdn.example.org/a.svg',
            'https://cdn.example.org/a.png"onerror="x',
            '',
        ] as $bad) {
            $this->assertNotNull(C::mediaUrl('image', $bad)['error'], 'should reject: '.$bad);
        }
        $this->assertNotNull(C::mediaUrl('video', 'https://cdn.example.org/page.html')['error']);
    }

    public function test_our_own_storage_host_may_be_plain_http_in_development(): void
    {
        $this->assertNull(C::mediaUrl('image', 'http://localhost:8000/h5p_content/a.png', ['localhost:8000', 'localhost'])['error']);
        $this->assertNotNull(C::mediaUrl('image', 'http://localhost:8000/h5p_content/a.png')['error']);
    }

    public function test_uploads_are_checked_by_sniffed_type_extension_and_size(): void
    {
        $this->assertNull(C::uploadProblem('image', 'image/png', 'png', 1000));
        $this->assertNotNull(C::uploadProblem('image', 'image/svg+xml', 'svg', 1000));
        $this->assertNotNull(C::uploadProblem('image', 'text/html', 'png', 1000), 'a .png that is really html');
        $this->assertNotNull(C::uploadProblem('image', 'image/png', 'php', 1000));
        $this->assertNotNull(C::uploadProblem('image', 'image/png', 'png', 9 * 1024 * 1024));
        $this->assertNotNull(C::uploadProblem('audio', 'audio/mpeg', 'mp3', 0));
        $this->assertNull(C::uploadProblem('video', 'video/mp4', 'mp4', 50 * 1024 * 1024));
        $this->assertNotNull(C::uploadProblem('exe', 'application/x-msdownload', 'exe', 10));
    }

    public function test_html_is_stripped_to_an_allow_list(): void
    {
        $dirty = '<p onclick="x()">Hi <b>there</b></p><script>alert(1)</script>'
            .'<a href="javascript:alert(1)">bad</a><a href="https://ok.example/x" onclick="y()">good</a>'
            .'<iframe src="https://evil.example"></iframe><img src="javascript:alert(1)"><img src="https://ok.example/a.png" onerror="z()" alt="a">'
            .'<style>body{display:none}</style><custom>kept text</custom><!-- comment -->';
        $clean = C::sanitizeHtml($dirty);

        $this->assertStringNotContainsString('script', $clean);
        $this->assertStringNotContainsString('onclick', $clean);
        $this->assertStringNotContainsString('onerror', $clean);
        $this->assertStringNotContainsString('javascript:', $clean);
        $this->assertStringNotContainsString('iframe', $clean);
        $this->assertStringNotContainsString('<style', $clean);
        $this->assertStringNotContainsString('comment', $clean);
        $this->assertStringContainsString('<b>there</b>', $clean);
        $this->assertStringContainsString('href="https://ok.example/x"', $clean);
        $this->assertStringContainsString('rel="noopener noreferrer"', $clean);
        $this->assertStringContainsString('src="https://ok.example/a.png"', $clean);
        $this->assertStringContainsString('kept text', $clean);
        $this->assertSame('', C::sanitizeHtml('   '));
        $this->assertSame('', C::sanitizeHtml(null));
    }

    private function mc(array $over = []): array
    {
        return array_merge(['block_type' => 'multiple_choice', 'question' => 'Which is a star?', 'options' => ['Moon', 'Sun', 'Earth'], 'correct_answer' => '2'], $over);
    }

    public function test_a_valid_hotspot_has_no_problems(): void
    {
        $points = [[
            'title' => 'The Sun',
            'blocks' => [
                ['block_type' => 'info', 'question' => '<p>The Sun is a star.</p>'],
                ['block_type' => 'image', 'media_url' => 'https://cdn.example.org/sun.jpg'],
                ['block_type' => 'video', 'media_url' => 'https://youtu.be/dQw4w9WgXcQ'],
                $this->mc(),
                ['block_type' => 'true_false', 'question' => 'The Sun is a planet.', 'correct_answer' => '2'],
                ['block_type' => 'fill_blanks', 'question' => 'The ___ is a star.', 'correct_answer' => '[["Sun"]]'],
                ['block_type' => 'drag_words', 'question' => 'The ___ is a star.', 'options' => ['Sun', 'Moon'], 'correct_answer' => '["Sun"]'],
                ['block_type' => 'match_pairs', 'question' => 'Match', 'correct_answer' => '[["Sun","Star"],["Earth","Planet"]]'],
            ],
        ]];
        $this->assertSame([], C::problems($points));
    }

    public function test_problems_are_reported_in_plain_words(): void
    {
        $problems = C::problems([[
            'title' => '',
            'blocks' => [
                ['block_type' => 'info', 'question' => '<p> </p>'],
                ['block_type' => 'image', 'media_url' => 'javascript:alert(1)'],
                $this->mc(['correct_answer' => '9']),
                ['block_type' => 'fill_blanks', 'question' => 'No blank here', 'correct_answer' => '[]'],
                ['block_type' => 'rocket'],
            ],
        ]]);
        $text = implode("\n", $problems);
        $this->assertStringContainsString('Hotspot 1: add a title', $text);
        $this->assertStringContainsString('block 1: write the text', $text);
        $this->assertStringContainsString('block 2:', $text);
        $this->assertStringContainsString('block 3: choose which option is correct', $text);
        $this->assertStringContainsString('block 4: the sentence needs at least one blank', $text);
        $this->assertStringContainsString('block 5: unknown block type', $text);
    }

    public function test_limits_are_enforced(): void
    {
        $many = array_fill(0, C::MAX_POINTS + 1, ['title' => 'x', 'blocks' => []]);
        $this->assertNotSame([], C::problems($many));
        $tooMany = [['title' => 'x', 'blocks' => array_fill(0, C::MAX_BLOCKS_PER_POINT + 1, ['block_type' => 'info', 'question' => 'a'])]];
        $this->assertNotSame([], C::problems($tooMany));
    }

    public function test_block_rows_are_built_for_each_kind(): void
    {
        $info = C::blockRow(['block_type' => 'info', 'question' => '<p>Hi</p><script>x</script>', 'hint' => 'ignored', 'feedback_correct' => 'ignored'], 0);
        $this->assertSame('<p>Hi</p>', $info['question']);
        $this->assertNull($info['hint']);
        $this->assertNull($info['feedback_correct']);

        $media = C::blockRow(['block_type' => 'video', 'media_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'caption' => '<b>Sun</b>'], 2);
        $this->assertSame('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', $media['media_url']);
        $this->assertSame('Sun', $media['caption']);
        $this->assertSame(2, $media['sort_order']);

        $mc = C::blockRow($this->mc(['hint' => 'Think light', 'feedback_incorrect' => 'Not that one', 'is_required' => false]), 1);
        $this->assertSame('{"1":"Moon","2":"Sun","3":"Earth"}', $mc['options']);
        $this->assertSame('2', $mc['correct_answer']);
        $this->assertSame('Think light', $mc['hint']);
        $this->assertFalse($mc['is_required']);

        $tf = C::blockRow(['block_type' => 'true_false', 'question' => 'q', 'correct_answer' => '1'], 0);
        $this->assertSame('{"1":"true","2":"false"}', $tf['options']);
        $this->assertTrue($tf['is_required']);

        $drag = C::blockRow(['block_type' => 'drag_words', 'question' => 'The ___ shines.', 'options' => ['Sun', 'Moon', 'Rock'], 'correct_answer' => '["Sun"]'], 0);
        $this->assertSame('["Sun"]', $drag['correct_answer']);
        $this->assertCount(3, json_decode($drag['options'], true));

        $pairs = C::blockRow(['block_type' => 'match_pairs', 'question' => 'Match', 'correct_answer' => '[["a","1"],["b","2"],["c","3"]]'], 0);
        $this->assertCount(3, json_decode($pairs['correct_answer'], true));
    }
}
