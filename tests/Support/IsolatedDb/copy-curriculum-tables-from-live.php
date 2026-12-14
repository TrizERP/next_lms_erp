<?php
/**
 * Builds the throwaway test database used by CurriculumPersistenceIsolatedTest.
 *
 * READ-ONLY on the live database (SHOW CREATE TABLE and SELECT only); writes only to a MariaDB on 127.0.0.1:3399, database iso_curr.
 * Run it with NO DB_* variables exported (it must read the live connection from .env), after starting a throwaway server:
 *   mysql_install_db.exe --datadir=<scratch>; mysqld.exe --no-defaults --datadir=<scratch> --port=3399 --bind-address=127.0.0.1
 *   mysql -h127.0.0.1 -P3399 -uroot -e "create database iso_curr character set utf8mb4"
 * Then apply database/migrations/2026_12_11_000001_create_document_pdf_extractions_table.php to it with DB_HOST=127.0.0.1 DB_PORT=3399 DB_DATABASE=iso_curr.
 * Foreign keys are dropped from the copies; tables are InnoDB so transactions behave as on the live server.
 */
require __DIR__ . '/../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
$iso = new PDO('mysql:host=127.0.0.1;port=3399;dbname=iso_curr;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$iso->exec("SET FOREIGN_KEY_CHECKS=0; SET sql_mode='NO_AUTO_VALUE_ON_ZERO'");
$tables = [
 'standard'=>"id=42",
 'subject'=>"id in (4064,4469,4470,41815,3975)",
 'sub_std_map'=>"standard_id=42",
 'lms_curriculum'=>"standard_id=42 and sub_institute_id=1",
 'lms_units'=>"curriculum_id in (select id from lms_curriculum where standard_id=42 and sub_institute_id=1)",
 'chapter_master'=>"standard_id=42 and sub_institute_id=1",
 'topic_master'=>"chapter_id in (select id from chapter_master where standard_id=42 and sub_institute_id=1)",
 'lms_concept'=>"chapter_id in (select id from chapter_master where standard_id=42 and sub_institute_id=1)",
 'lms_learning_outcomes'=>"standard_id=42 and curriculum_id in (select id from lms_curriculum where sub_institute_id=1)",
 'lms_concept_outcome'=>"chapter_id in (select id from chapter_master where standard_id=42 and sub_institute_id=1)",
 'document_extractions'=>"standard_id=42 and sub_institute_id=1",
 'document_master'=>"id in (66,67,68)",
 'document_history'=>"document_id in (66,67,68)",
 'custom_module_tables'=>"1=0",
 'tbluser'=>"1=0",
 'tbluserprofilemaster'=>"1=0",
 'jobs'=>"1=0",
 'hrms_departments'=>"1=0",
];
foreach ($tables as $t=>$where) {
  $ddl = DB::selectOne("show create table `$t`")->{'Create Table'};
  $ddl = preg_replace('/,\s*CONSTRAINT `[^`]+` FOREIGN KEY[^,\n]*(?:\n)?/','',$ddl);
  $ddl = preg_replace('/\) ENGINE=\w+/', ') ENGINE=InnoDB', $ddl);
  $eng = DB::selectOne("select engine from information_schema.tables where table_schema=database() and table_name=?",[$t])->engine ?? '?';
  $iso->exec("drop table if exists `$t`"); 
  try { $iso->exec($ddl); } catch(Throwable $e){ echo "DDL FAIL $t: ".$e->getMessage()."\n".$ddl."\n"; continue; }
  $rows = DB::select("select * from `$t` where $where");
  $n=0;
  foreach (array_chunk($rows,100) as $chunk) {
    foreach ($chunk as $r) {
      $a=(array)$r;
      if ($t==='document_master') $a['embedding']=null;
      if (in_array($t,['document_extractions']) && !in_array($a['id'],[66])) { $a['md_content']=null; $a['json_content']=null; $a['image_ocr_text']=null; $a['asset_manifest']=null; }
      $cols=implode(',',array_map(fn($c)=>"`$c`",array_keys($a)));
      $ph=implode(',',array_fill(0,count($a),'?'));
      $iso->prepare("insert into `$t` ($cols) values ($ph)")->execute(array_values($a)); $n++;
    }
  }
  if($t==='tbluser'){ try{ $iso->exec("SET sql_mode=''"); $iso->exec("insert into tbluser (id,sub_institute_id,is_admin,user_profile_id) values (7013,1,1,0)"); }catch(Throwable $e){ echo 'user seed: '.$e->getMessage()."\n"; } }
  echo str_pad($t,24)." live engine=$eng copied=$n\n";
}
