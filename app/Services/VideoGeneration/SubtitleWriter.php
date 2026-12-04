<?php

namespace App\Services\VideoGeneration;

/**
 * Subtitles (WebVTT and SRT) from the narration the voice actually spoke.
 *
 * A scene's narration is split into sentences and each sentence is given a share of the scene's real audio length in
 * proportion to its characters, so the text follows the voice without needing word-level timestamps from the speech service.
 * Long sentences are split again so no cue is more than about two lines on screen.
 */
class SubtitleWriter
{
    private const MAX_CUE_CHARS = 84;

    /**
     * @param list<array{narration:string,start:float,duration:float}> $scenes  start/duration in seconds on the final timeline
     * @return list<array{start:float,end:float,text:string}>
     */
    public function cues(array $scenes): array
    {
        $cues = [];
        foreach ($scenes as $scene) {
            $parts = $this->split((string) $scene['narration']);
            $chars = array_sum(array_map('mb_strlen', $parts));
            if ($parts === [] || $chars === 0 || $scene['duration'] <= 0) {
                continue;
            }
            $cursor = (float) $scene['start'];
            foreach ($parts as $part) {
                $share = $scene['duration'] * (mb_strlen($part) / $chars);
                $cues[] = ['start' => $cursor, 'end' => $cursor + $share, 'text' => $part];
                $cursor += $share;
            }
        }

        return $cues;
    }

    /**
     * Cues from the REAL sentence timings the voice produced (start/end on the final timeline); a sentence too long for two lines is
     * split and its time shared in proportion to characters.
     *
     * @param list<array{text:string,start:float,end:float,words?:list<array{word:string,start:float,end:float}>}> $timings
     * @return list<array{start:float,end:float,text:string}>
     */
    public function cuesFromTimings(array $timings): array
    {
        $cues = [];
        foreach ($timings as $t) {
            $parts = $this->split((string) $t['text']);
            $words = (array) ($t['words'] ?? []);
            $tokens = preg_split('/\s+/', trim((string) $t['text']), -1, PREG_SPLIT_NO_EMPTY) ?: [];

            // With the voice engine's own word times, each cue starts on the first word it shows and ends on its last word, so a long sentence
            // split over two or three cues stays exactly on the voice. That needs one engine word per written word; a sentence with a number
            // the engine reads out as several words falls back to sharing the time by characters.
            if ($words !== [] && count($words) === count($tokens) && array_sum(array_map(fn ($p) => count(preg_split('/\s+/', trim($p), -1, PREG_SPLIT_NO_EMPTY) ?: []), $parts)) === count($tokens)) {
                $i = 0;
                $made = [];
                foreach ($parts as $part) {
                    $n = count(preg_split('/\s+/', trim($part), -1, PREG_SPLIT_NO_EMPTY) ?: []);
                    $made[] = ['start' => (float) $words[$i]['start'], 'end' => (float) $words[$i + $n - 1]['end'], 'text' => $part];
                    $i += $n;
                }
                // Pieces of one sentence follow each other without a gap on screen.
                for ($k = 0; $k < count($made) - 1; $k++) {
                    if ($made[$k + 1]['start'] - $made[$k]['end'] < 0.8) {
                        $made[$k]['end'] = $made[$k + 1]['start'];
                    }
                }
                array_push($cues, ...$made);

                continue;
            }

            $chars = max(1, array_sum(array_map('mb_strlen', $parts)));
            $cursor = (float) $t['start'];
            foreach ($parts as $part) {
                $share = ($t['end'] - $t['start']) * (mb_strlen($part) / $chars);
                $cues[] = ['start' => $cursor, 'end' => $cursor + $share, 'text' => $part];
                $cursor += $share;
            }
        }

        return $cues;
    }
    /** @return list<string> */
    public function split(string $narration): array
    {
        $sentences = preg_split('/(?<=[.!?])\s+/u', trim($narration), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        foreach ($sentences as $sentence) {
            while (mb_strlen($sentence) > self::MAX_CUE_CHARS) {
                $cut = mb_strrpos(mb_substr($sentence, 0, self::MAX_CUE_CHARS), ' ');
                // Prefer a comma near the middle so a cue breaks where a reader would pause.
                $comma = mb_strrpos(mb_substr($sentence, 0, self::MAX_CUE_CHARS), ',');
                if ($comma !== false && $comma > self::MAX_CUE_CHARS * 0.4) {
                    $cut = $comma + 1;
                }
                if ($cut === false || $cut < 20) {
                    $cut = self::MAX_CUE_CHARS;
                }
                $out[] = trim(mb_substr($sentence, 0, $cut));
                $sentence = trim(mb_substr($sentence, $cut));
            }
            if ($sentence !== '') {
                $out[] = $sentence;
            }
        }

        return $out;
    }

    /** @param list<array{start:float,end:float,text:string}> $cues */
    public function vtt(array $cues): string
    {
        $out = "WEBVTT\n\n";
        foreach ($cues as $i => $c) {
            $out .= ($i + 1) . "\n" . $this->stamp($c['start'], '.') . ' --> ' . $this->stamp($c['end'], '.') . "\n" . $c['text'] . "\n\n";
        }

        return $out;
    }

    /** @param list<array{start:float,end:float,text:string}> $cues */
    public function srt(array $cues): string
    {
        $out = '';
        foreach ($cues as $i => $c) {
            $out .= ($i + 1) . "\n" . $this->stamp($c['start'], ',') . ' --> ' . $this->stamp($c['end'], ',') . "\n" . $c['text'] . "\n\n";
        }

        return $out;
    }

    private function stamp(float $seconds, string $msSeparator): string
    {
        $ms = (int) round(max(0.0, $seconds) * 1000);
        $h = intdiv($ms, 3600000);
        $m = intdiv($ms % 3600000, 60000);
        $s = intdiv($ms % 60000, 1000);

        return sprintf('%02d:%02d:%02d%s%03d', $h, $m, $s, $msSeparator, $ms % 1000);
    }
}
