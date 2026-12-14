<?php
/**
 * Copies, into the isolated iso_* database, the tables that hang off chapters (anything with id, chapter_id and
 * subject_id columns, except the tables copy-curriculum-tables-from-live.php already copies in full) together with the rows of the nine Class 9 chapters used by the subject-alignment tests.
 *
 * READ-ONLY on the shared database (SHOW CREATE TABLE and SELECT only); writes go to 127.0.0.1:3399/iso_curr only.
 * Run with NO DB_* variables set, so Laravel reads the shared database as the source:
 *
 *   env -u DB_HOST -u DB_PORT -u DB_DATABASE -u DB_USERNAME -u DB_PASSWORD php tests/Support/IsolatedDb/copy-dependent-tables-from-live.php
 */
require __DIR__ . '/../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

if (DB::selectOne('select database() d')->d === 'iso_curr') {
    exit("DB_* is set: the source must be the shared database.\n");
}
$iso = new PDO('mysql:host=127.0.0.1;port=3399;dbname=iso_curr;charset=utf8mb4', 'root', '');
$chapterIds = [8608, 8609, 8610, 8611, 8612, 8613, 8619, 8620, 8621];
$in = implode(',', $chapterIds);

$tables = DB::select(
    "select c.table_name t from information_schema.columns c
       join information_schema.tables x on x.table_schema=c.table_schema and x.table_name=c.table_name and x.table_type='BASE TABLE'
      where c.table_schema=database() and c.column_name='chapter_id'
        and c.table_name in (select table_name from information_schema.columns where table_schema=database() and column_name='subject_id')
        and c.table_name in (select table_name from information_schema.columns where table_schema=database() and column_name='id')
        and c.table_name not in ('chapter_master','document_extractions','lms_concept','lms_learning_outcomes') order by 1"
);
foreach ($tables as $row) {
    $t = $row->t;
    $ddl = DB::selectOne("SHOW CREATE TABLE `$t`")->{'Create Table'};
    $ddl = preg_replace('/,\s*CONSTRAINT[^\n]*FOREIGN KEY[^\n]*/i', '', $ddl);
    $iso->exec("DROP TABLE IF EXISTS `$t`");
    $iso->exec($ddl);
    $n = 0;
    foreach (DB::select("select * from `$t` where chapter_id in ($in)") as $r) {
        $r = (array) $r;
        $cols = array_keys($r);
        $st = $iso->prepare("insert into `$t` (`" . implode('`,`', $cols) . '`) values (' . implode(',', array_fill(0, count($cols), '?')) . ')');
        $st->execute(array_values($r));
        $n++;
    }
    echo str_pad($t, 40), $n, " rows\n";
}
