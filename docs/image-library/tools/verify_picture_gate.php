<?php
/*
 * Checks every branch of PictureCheckService::gate() (the picture check's policy) against the real database schema.
 *
 *   php docs/image-library/tools/verify_picture_gate.php
 *
 * READS AND WRITES THE LIVE DATABASE, but only inside a transaction that is always rolled back, so nothing persists. It calls no AI
 * provider (a stand-in judge answers). It is not a PHPUnit test because phpunit.xml points at the live shared database and the repo's
 * tests are pure; run this after changing PictureCheckService or the harvester's check block. Needs topic 2056 (Std 10 "pH scale").
 */
require dirname(__DIR__, 3) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\ImageLibrary\ImagePictureCheck;
use App\Models\ImageLibrary\ImageTopicBrief;
use App\Services\ImageLibrary\Review\JudgesPictures;
use App\Services\ImageLibrary\Review\PictureCheckService as S;
use App\Services\ImageLibrary\Review\PictureJudge;
use App\Services\ImageLibrary\Review\PictureJudgeException;
use App\Services\ImageLibrary\Review\PictureVerdict;
use Illuminate\Support\Facades\DB;

$fake = new class implements JudgesPictures {
    public int $calls = 0;
    public string $mode = 'pass';
    public function isAvailable(): bool { return true; }
    public function describe(): string { return 'fake'; }
    public function judge(string $bytes, array $context): PictureVerdict
    {
        $this->calls++;
        return match ($this->mode) {
            'pass' => PictureVerdict::fromReply('{"grade":2,"reasons":["CLUTTERED"],"kind":"photograph"}', 'fake-model', PictureJudge::PROMPT_VERSION),
            'fail' => PictureVerdict::fromReply('{"grade":1,"reasons":["ADJACENT_ONLY"],"kind":"photograph"}', 'fake-model', PictureJudge::PROMPT_VERSION),
            'outage' => throw new PictureJudgeException('quota spent', true),
            'unreadable' => throw new PictureJudgeException('not json', false),
        };
    }
};

$ok = true;
$expect = function (string $what, $got, $want) use (&$ok) {
    $pass = $got === $want;
    $ok = $ok && $pass;
    printf("  %s %-70s got %s%s\n", $pass ? 'ok  ' : 'FAIL', $what, json_encode($got), $pass ? '' : ' (wanted ' . json_encode($want) . ')');
};

$before = DB::table('image_library_picture_checks')->count();
DB::beginTransaction();
try {
    $brief = ImageTopicBrief::where('sub_institute_id', 1)->where('topic_id', 2056)->first();
    $topic = 2056;
    $rows = fn (string $f) => ImagePictureCheck::where('source_asset_id', $f)->count();

    echo "fresh picture, model passes it\n";
    $svc = new S($fake);
    $r = $svc->gate('commons', 'File:A.jpg', $brief, 'x', null, 10);
    $expect('action', $r['action'], S::PROCEED);
    $expect('one paid call', [$svc->asked, $fake->calls], [1, 1]);
    $expect('verdict recorded', $rows('File:A.jpg'), 1);

    echo "same file again: an earlier ruling is reused, no call\n";
    $r = $svc->gate('commons', 'File:A.jpg', $brief, 'x', $svc->earlier('commons', 'File:A.jpg', $topic), 10);
    $expect('action', $r['action'], S::PROCEED);
    $expect('still one paid call', [$svc->asked, $fake->calls], [1, 1]);

    echo "fresh picture, model fails it\n";
    $fake->mode = 'fail';
    $r = $svc->gate('commons', 'File:B.jpg', $brief, 'x', null, 10);
    $expect('action', $r['action'], S::DROP);
    $expect('reason', $r['reason'], 'ADJACENT_ONLY');
    $expect('recorded as dropped', ImagePictureCheck::where('source_asset_id', 'File:B.jpg')->value('outcome'), 'dropped');
    $expect('and as not passed', (bool) ImagePictureCheck::where('source_asset_id', 'File:B.jpg')->value('passed'), false);

    echo "an earlier FAIL is reused too (the harvester would not even download it)\n";
    $r = $svc->gate('commons', 'File:B.jpg', $brief, 'x', $svc->earlier('commons', 'File:B.jpg', $topic), 10);
    $expect('action', $r['action'], S::DROP);
    $expect('no new call', $fake->calls, 2);

    echo "budget spent: no call is made\n";
    $r = $svc->gate('commons', 'File:C.jpg', $brief, 'x', null, 2);
    $expect('action', $r['action'], S::BUDGET);
    $expect('no new call', $fake->calls, 2);
    $expect('nothing recorded', $rows('File:C.jpg'), 0);

    echo "a budget does not stop reuse of an earlier ruling\n";
    $r = $svc->gate('commons', 'File:A.jpg', $brief, 'x', $svc->earlier('commons', 'File:A.jpg', $topic), 0);
    $expect('action', $r['action'], S::PROCEED);

    echo "provider outage: the run must end, nothing is recorded\n";
    $fake->mode = 'outage';
    $r = $svc->gate('commons', 'File:D.jpg', $brief, 'x', null, 10);
    $expect('action', $r['action'], S::OUTAGE);
    $expect('reason carried', $r['reason'], 'quota spent');
    $expect('nothing recorded', $rows('File:D.jpg'), 0);
    $expect('the attempt is counted against the budget', $svc->asked, 3);

    echo "one unreadable reply: only this picture is lost, and it is asked again next time\n";
    $fake->mode = 'unreadable';
    $r = $svc->gate('commons', 'File:E.jpg', $brief, 'x', null, 10);
    $expect('action', $r['action'], S::UNREADABLE);
    $expect('nothing recorded (so a later run asks again)', $rows('File:E.jpg'), 0);

    echo "the same file is judged separately for another topic\n";
    $fake->mode = 'pass';
    $other = ImageTopicBrief::where('sub_institute_id', 1)->where('topic_id', '!=', 2056)->first();
    $expect('no ruling for the other topic yet', $svc->earlier('commons', 'File:A.jpg', (int) $other->topic_id), null);
} finally {
    DB::rollBack();
}
$expect('rolled back: no rows left', DB::table('image_library_picture_checks')->count(), $before);
echo $ok ? "\nALL BRANCHES BEHAVE AS DESIGNED\n" : "\n!! SOMETHING FAILED\n";
