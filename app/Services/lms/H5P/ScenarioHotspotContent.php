<?php

namespace App\Services\lms\H5P;

/**
 * What a scenario hotspot may contain and how it is stored. Pure PHP (no framework, no database)
 * so every rule here is unit tested without touching the shared live database.
 *
 * Question blocks deliberately reuse the interactive video's storage shapes (InteractiveVideoContent)
 * and its authoring checks (InteractiveVideoInteractionCheck): block_type for a question IS the
 * interaction_type, so there is one definition of "a usable fill-in-the-blanks question".
 */
class ScenarioHotspotContent
{
    public const CONTENT_TYPES = ['info', 'image', 'audio', 'video'];

    public const QUESTION_TYPES = ['multiple_choice', 'true_false', 'fill_blanks', 'drag_words', 'match_pairs'];

    public const MAX_POINTS = 40;

    public const MAX_BLOCKS_PER_POINT = 12;

    public const MAX_HTML_CHARS = 20000;

    public const MAX_QUESTION_CHARS = 1500;

    /** Real (sniffed) MIME types accepted per upload kind, and the size caps in bytes. */
    public const UPLOADS = [
        'image' => ['mimes' => ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], 'ext' => ['jpg', 'jpeg', 'png', 'gif', 'webp'], 'max' => 8 * 1024 * 1024],
        'audio' => ['mimes' => ['audio/mpeg', 'audio/mp4', 'audio/x-m4a', 'audio/aac', 'audio/ogg', 'audio/wav', 'audio/x-wav', 'audio/webm'], 'ext' => ['mp3', 'm4a', 'aac', 'ogg', 'wav', 'weba'], 'max' => 25 * 1024 * 1024],
        'video' => ['mimes' => ['video/mp4', 'video/webm', 'video/ogg', 'video/quicktime'], 'ext' => ['mp4', 'webm', 'ogv', 'mov'], 'max' => 200 * 1024 * 1024],
    ];

    public static function isQuestion(?string $type): bool
    {
        return in_array($type, self::QUESTION_TYPES, true);
    }

    public static function isBlockType(?string $type): bool
    {
        return in_array($type, self::CONTENT_TYPES, true) || self::isQuestion($type);
    }

    // ── Positions ───────────────────────────────────────────────────────────

    /** A coordinate as a percentage, 0-100, 4 decimals. Non-numeric input becomes the centre. */
    public static function percent(mixed $value): float
    {
        if (! is_numeric($value)) {
            return 50.0;
        }

        return round(max(0.0, min(100.0, (float) $value)), 4);
    }

    // ── URLs ────────────────────────────────────────────────────────────────

    /** The 11-character id of a YouTube watch / short / embed / youtu.be link, or null. */
    public static function youtubeId(string $url): ?string
    {
        $url = trim($url);
        if (preg_match('~^https?://(?:www\.|m\.)?(?:youtube\.com/(?:watch\?(?:[^#]*&)?v=|embed/|shorts/|live/)|youtube-nocookie\.com/embed/|youtu\.be/)([A-Za-z0-9_-]{11})(?:[?&#/].*)?$~i', $url, $m)) {
            return $m[1];
        }

        return null;
    }

    public static function youtubeEmbedUrl(string $id): string
    {
        return 'https://www.youtube-nocookie.com/embed/'.$id;
    }

    /** Whether a host is something a browser on a school network must never be pointed at by authored content. */
    public static function isPrivateHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }

        return false;
    }

    /**
     * Validate and normalise a media URL typed or pasted by a teacher, or returned by the upload endpoint.
     *
     * @param  string[]  $trustedHosts  hosts of our own storage (may be plain http in development)
     * @return array{url:?string,error:?string}
     */
    public static function mediaUrl(string $blockType, mixed $raw, array $trustedHosts = []): array
    {
        $url = is_string($raw) ? trim($raw) : '';
        if ($url === '') {
            return ['url' => null, 'error' => 'add a file or a link.'];
        }
        if (strlen($url) > 2000 || preg_match('/[\x00-\x20\x7f"<>\\\\]/', $url)) {
            return ['url' => null, 'error' => 'that link is not valid.'];
        }

        if ($blockType === 'video' && ($id = self::youtubeId($url)) !== null) {
            return ['url' => self::youtubeEmbedUrl($id), 'error' => null];
        }

        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($parts === false || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return ['url' => null, 'error' => 'use a full https link.'];
        }
        $trusted = in_array($host, array_map('strtolower', $trustedHosts), true);
        if ($scheme !== 'https' && ! ($trusted && $scheme === 'http')) {
            return ['url' => null, 'error' => 'only https links are allowed.'];
        }
        if (! $trusted && self::isPrivateHost($host)) {
            return ['url' => null, 'error' => 'that address is not allowed.'];
        }
        $kind = $blockType;
        if (isset(self::UPLOADS[$kind])) {
            $ext = strtolower(pathinfo((string) ($parts['path'] ?? ''), PATHINFO_EXTENSION));
            if (! in_array($ext, self::UPLOADS[$kind]['ext'], true)) {
                return ['url' => null, 'error' => $kind === 'video'
                    ? 'use a YouTube link or a link to an '.implode(', ', self::UPLOADS['video']['ext']).' file.'
                    : "use a link to a {$kind} file (".implode(', ', self::UPLOADS[$kind]['ext']).').'];
            }
        }

        return ['url' => $url, 'error' => null];
    }

    /**
     * Check an uploaded file by what it is, not by what the browser called it.
     *
     * @return string|null a problem in plain words, or null when acceptable
     */
    public static function uploadProblem(string $kind, string $sniffedMime, string $extension, int $bytes): ?string
    {
        $rule = self::UPLOADS[$kind] ?? null;
        if ($rule === null) {
            return 'This kind of file is not supported.';
        }
        if ($bytes <= 0) {
            return 'The file is empty.';
        }
        if ($bytes > $rule['max']) {
            return 'The file is too large (limit '.(int) ($rule['max'] / 1048576).' MB).';
        }
        if (! in_array(strtolower($sniffedMime), $rule['mimes'], true) || ! in_array(strtolower($extension), $rule['ext'], true)) {
            return "That is not a supported {$kind} file.";
        }

        return null;
    }

    // ── HTML ────────────────────────────────────────────────────────────────

    private const ALLOWED_TAGS = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'sub', 'sup', 'ul', 'ol', 'li', 'h2', 'h3', 'h4', 'blockquote', 'a', 'img', 'span', 'div', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'code', 'pre', 'hr', 'figure', 'figcaption'];

    private const DROP_WITH_CONTENT = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'form', 'input', 'button', 'textarea', 'select', 'link', 'meta', 'base', 'noscript', 'template'];

    /**
     * Allow-list sanitiser for authored rich text. The browser sanitises again on render (DOMPurify);
     * this is so a stored row never contains script, whoever reads it.
     */
    public static function sanitizeHtml(?string $html): string
    {
        $html = (string) $html;
        if (trim($html) === '') {
            return '';
        }
        $html = mb_substr($html, 0, self::MAX_HTML_CHARS * 2);

        $doc = new \DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><body>'.$html.'</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $body = $doc->getElementsByTagName('body')->item(0);
        if (! $body) {
            return '';
        }
        self::cleanChildren($body);

        $out = '';
        foreach ($body->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }

        return mb_substr(trim($out), 0, self::MAX_HTML_CHARS);
    }

    private static function cleanChildren(\DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof \DOMComment || $child instanceof \DOMProcessingInstruction) {
                $node->removeChild($child);

                continue;
            }
            if (! $child instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
                $node->removeChild($child);

                continue;
            }
            self::cleanChildren($child);
            if (! in_array($tag, self::ALLOWED_TAGS, true)) {
                // Unknown wrapper: keep its (already cleaned) children, lose the tag.
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);

                continue;
            }
            self::cleanAttributes($child, $tag);
        }
    }

    private static function cleanAttributes(\DOMElement $el, string $tag): void
    {
        $keep = match ($tag) {
            'a' => ['href', 'title'],
            'img' => ['src', 'alt', 'title', 'width', 'height'],
            'td', 'th' => ['colspan', 'rowspan'],
            default => [],
        };
        foreach (iterator_to_array($el->attributes) as $attr) {
            if (! in_array(strtolower($attr->name), $keep, true)) {
                $el->removeAttribute($attr->name);
            }
        }
        if ($tag === 'a') {
            $href = trim((string) $el->getAttribute('href'));
            if (! preg_match('~^(https?://|mailto:|/(?!/)|#)~i', $href)) {
                $el->removeAttribute('href');
            } else {
                $el->setAttribute('rel', 'noopener noreferrer');
                $el->setAttribute('target', '_blank');
            }
        }
        if ($tag === 'img') {
            $src = trim((string) $el->getAttribute('src'));
            if (! preg_match('~^(https://|/(?!/))~i', $src)) {
                $el->parentNode?->removeChild($el);
            }
        }
    }

    // ── Blocks ──────────────────────────────────────────────────────────────

    /**
     * What is wrong with the posted points and blocks, in plain words. Empty when they can be saved.
     *
     * @param  array<int,array<string,mixed>>  $points  each with an optional `blocks` list
     * @param  string[]  $trustedHosts
     * @return string[]
     */
    public static function problems(array $points, array $trustedHosts = []): array
    {
        $problems = [];
        if (count($points) > self::MAX_POINTS) {
            return ['A scenario can have at most '.self::MAX_POINTS.' hotspots.'];
        }

        foreach (array_values($points) as $pi => $point) {
            $name = 'Hotspot '.($pi + 1);
            if (trim((string) ($point['title'] ?? '')) === '') {
                $problems[] = "$name: add a title.";
            }
            $blocks = array_values((array) ($point['blocks'] ?? []));
            if (count($blocks) > self::MAX_BLOCKS_PER_POINT) {
                $problems[] = "$name: at most ".self::MAX_BLOCKS_PER_POINT.' blocks.';

                continue;
            }
            foreach ($blocks as $bi => $block) {
                $label = "$name, block ".($bi + 1);
                $type = $block['block_type'] ?? null;
                if (! self::isBlockType($type)) {
                    $problems[] = "$label: unknown block type.";

                    continue;
                }
                if ($type === 'info') {
                    if (trim(strip_tags((string) ($block['question'] ?? ''))) === '' && ! str_contains((string) ($block['question'] ?? ''), '<img')) {
                        $problems[] = "$label: write the text to show.";
                    }
                } elseif (in_array($type, ['image', 'audio', 'video'], true)) {
                    $checked = self::mediaUrl($type, $block['media_url'] ?? null, $trustedHosts);
                    if ($checked['error'] !== null) {
                        $problems[] = "$label: {$checked['error']}";
                    }
                } else {
                    if (trim((string) ($block['question'] ?? '')) === '') {
                        $problems[] = "$label: write the question.";
                    } elseif (mb_strlen((string) $block['question']) > self::MAX_QUESTION_CHARS) {
                        $problems[] = "$label: the question is too long.";
                    }
                    foreach (InteractiveVideoInteractionCheck::problems([self::asPosted($block)]) as $problem) {
                        $problems[] = "$label: ".preg_replace('/^Interaction 1: /', '', $problem);
                    }
                }
            }
        }

        return $problems;
    }

    /** The shape InteractiveVideoInteractionCheck / InteractiveVideoContent expect. */
    private static function asPosted(array $block): array
    {
        return [
            'interaction_type' => $block['block_type'] ?? null,
            'question' => $block['question'] ?? '',
            'options' => $block['options'] ?? [],
            'correct_answer' => $block['correct_answer'] ?? null,
        ];
    }

    /**
     * One validated posted block as the columns of h5p_scenario_point_blocks. Call only after problems()
     * found nothing.
     *
     * @param  string[]  $trustedHosts
     * @return array<string,mixed>
     */
    public static function blockRow(array $block, int $sortOrder, array $trustedHosts = []): array
    {
        $type = (string) $block['block_type'];
        $row = [
            'block_type' => $type,
            'sort_order' => $sortOrder,
            'title' => self::short($block['title'] ?? null, 160),
            'question' => null,
            'options' => null,
            'correct_answer' => null,
            'media_url' => null,
            'media_alt' => self::short($block['media_alt'] ?? null, 255),
            'caption' => self::short($block['caption'] ?? null, 255),
            'hint' => self::plain($block['hint'] ?? null, 600),
            'feedback_correct' => self::plain($block['feedback_correct'] ?? null, 600),
            'feedback_incorrect' => self::plain($block['feedback_incorrect'] ?? null, 600),
            'is_required' => array_key_exists('is_required', $block) ? filter_var($block['is_required'], FILTER_VALIDATE_BOOLEAN) : true,
        ];

        if ($type === 'info') {
            $row['question'] = self::sanitizeHtml((string) ($block['question'] ?? ''));
            $row['hint'] = $row['feedback_correct'] = $row['feedback_incorrect'] = null;

            return $row;
        }
        if (in_array($type, ['image', 'audio', 'video'], true)) {
            $row['media_url'] = self::mediaUrl($type, $block['media_url'] ?? null, $trustedHosts)['url'];
            $row['hint'] = $row['feedback_correct'] = $row['feedback_incorrect'] = null;

            return $row;
        }

        // Questions are plain text (the player renders them as text).
        $row['question'] = trim(strip_tags((string) $block['question']));
        $posted = self::asPosted($block);
        $posted['question'] = $row['question'];

        if ($type === 'multiple_choice') {
            $options = [];
            foreach (array_values(array_filter((array) ($block['options'] ?? []), static fn ($o) => is_string($o) && trim($o) !== '')) as $i => $o) {
                $options[(string) ($i + 1)] = trim(strip_tags($o));
            }
            $row['options'] = InteractiveVideoContent::json($options);
            $row['correct_answer'] = (string) ($block['correct_answer'] ?? '');
        } elseif ($type === 'true_false') {
            $row['options'] = InteractiveVideoContent::json(['1' => 'true', '2' => 'false']);
            $row['correct_answer'] = (string) ($block['correct_answer'] ?? '');
        } else {
            $built = InteractiveVideoContent::stored($posted);
            $row['options'] = $built['options'] ? InteractiveVideoContent::json($built['options']) : null;
            $row['correct_answer'] = $built['correct_answer'];
        }

        return $row;
    }

    private static function short(mixed $value, int $max): ?string
    {
        $text = trim(strip_tags((string) $value));

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    private static function plain(mixed $value, int $max): ?string
    {
        return self::short($value, $max);
    }
}
