<?php
// Live database integration test; no production DB.
define('ABSPATH',__DIR__.'/');define('ARRAY_A','ARRAY_A');
$options=array();
function get_option($k,$default=false){return $GLOBALS['options'][$k]??$default;}
function add_option($k,$v,$unused='',$autoload=false){if(isset($GLOBALS['options'][$k]))return false;$GLOBALS['options'][$k]=$v;return true;}
function update_option($k,$v,$autoload=false){$GLOBALS['options'][$k]=$v;return true;}
final class DB {
    public $prefix='wp_';public $last_error='';private $c;
    function __construct(){$this->c=new mysqli('127.0.0.1','root','wpvs-test','wpvs',3306);$this->c->set_charset('utf8mb4');}
    function query($s){$this->last_error='';try{$r=$this->c->query($s);return $r instanceof mysqli_result?$r:$this->c->affected_rows;}catch(Throwable $e){$this->last_error=$e->getMessage();return false;}}
    function get_results($s,$mode){$r=$this->query($s);return $r instanceof mysqli_result?$r->fetch_all(MYSQLI_ASSOC):null;}
    function get_row($s,$mode){$r=$this->query($s);return $r instanceof mysqli_result?$r->fetch_assoc():null;}
    function get_var($s){$r=$this->query($s);return $r instanceof mysqli_result?($r->fetch_row()[0]??null):null;}
    function prepare($s,...$values){if(count($values)===1&&is_array($values[0])){$values=$values[0];}$i=0;return preg_replace_callback('/%[sd]/',function($m)use(&$i,$values){$v=$values[$i++];return $m[0]==='%d'?(string)(int)$v:"'".$this->c->real_escape_string((string)$v)."'";},$s);}
    function esc_like($s){return addcslashes($s,'_%\\');}
}
$wpdb=new DB();
require dirname(__DIR__,2).'/includes/class-wpvs-core.php';
require dirname(__DIR__,2).'/includes/class-wpvs-goals.php';
require dirname(__DIR__,2).'/includes/class-wpvs-storage-v2.php';
function sql($s){global $wpdb;if($wpdb->query($s)===false)throw new RuntimeException($wpdb->last_error);}
function check($b,$label){if(!$b)throw new RuntimeException($label);}
$common="id BIGINT UNSIGNED PRIMARY KEY,event_uid CHAR(64) NULL,created_at DATETIME NOT NULL,local_day DATE NOT NULL,visitor_hash CHAR(64) NOT NULL,visitor_key CHAR(64) NULL,session_hash CHAR(64) NOT NULL,session_key CHAR(64) NULL,post_id BIGINT UNSIGNED NOT NULL,path VARCHAR(255) NOT NULL";
sql("CREATE TABLE wp_wpvs_events ({$common},ref_domain VARCHAR(190) NOT NULL,utm_source VARCHAR(80) NOT NULL,utm_medium VARCHAR(80) NOT NULL,utm_campaign VARCHAR(120) NOT NULL,device VARCHAR(20) NOT NULL,browser VARCHAR(30) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
sql("CREATE TABLE wp_wpvs_goals ({$common},goal_name VARCHAR(80) NOT NULL,counter_id BIGINT UNSIGNED NOT NULL,source VARCHAR(12) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
for($i=1;$i<=207;$i++){
    $uid=hash('sha256','event'.$i);$vh=str_repeat('a',64);$sh=hash('sha256','session'.($i%4));
    $vk=$i%3===0?'NULL':($i%3===1?"''":"'".str_repeat('b',64)."'");$sk=$i%2===0?'NULL':"'".str_repeat('c',64)."'";
    $p=$i%2===0?'/Тест/':'/test/';
    $values="{$i},'{$uid}','2026-12-01 01:02:03','2026-12-01','{$vh}',{$vk},'{$sh}',{$sk},5,'{$p}'";
    sql("INSERT INTO wp_wpvs_events VALUES ({$values},'example.ru','','','','desktop','Яндекс Браузер')");
    sql("INSERT INTO wp_wpvs_goals VALUES ({$values},'tool_start',123,'metrika')");
}
$init=WPVS_Storage_V2::init();check($init['tables']['events']['max_id']===207,'highwater');
foreach(array('events','goals') as $kind){
    $part=WPVS_Storage_V2::copy($kind,100);check($part['cursor']===100&&!$part['done'],'first bounded chunk');
    // Simulate process stopping after COMMIT but before cursor persistence.
    $GLOBALS['options'][WPVS_Storage_V2::STATE]['tables'][$kind]['cursor']=0;
    $part=WPVS_Storage_V2::copy($kind,100);check($part['cursor']===100,'idempotent replay');
    while(!$part['done']){$part=WPVS_Storage_V2::copy($kind,100);}
    $cursor=0;do{$v=WPVS_Storage_V2::verify($kind,$cursor,100);$cursor=$v['cursor'];}while(!$v['done']);
    check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_'.$kind)===207,'row count');
    check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_'.$kind)===207,'legacy untouched');
}
check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_visitors')===3,'NULL, empty, portable identities distinct');
check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_pages')===2,'case and UTF8 path bytes');
check(count(WPVS_Storage_V2::status()['sizes'])===8,'size diagnostics');
sql("UPDATE wp_wpvs_v2_goals SET counter_id=999 WHERE id=1");
$failed=false;try{WPVS_Storage_V2::verify('goals',0,100);}catch(RuntimeException $e){$failed=true;}
check($failed,'tampering detected');
echo "OK: real MySQL-compatible DDL, bounded migration, replay, all-field verification, metadata, corruption detection\n";

define('WPVS_VERSION','1.2.0-dev');
function wp_timezone(){return new DateTimeZone('Europe/Moscow');}
function wp_parse_url($u,$part=-1){return parse_url($u,$part);}
function home_url($path='/'){return 'https://example.test'.$path;}
function wp_json_encode($v,$flags=0){return json_encode($v,$flags);}
require dirname(__DIR__,2).'/includes/class-wpvs-admin.php';
require dirname(__DIR__,2).'/includes/class-wpvs-traffic.php';
require dirname(__DIR__,2).'/includes/class-wpvs-virtual-goals.php';
require dirname(__DIR__,2).'/includes/class-wpvs-funnels.php';
require dirname(__DIR__,2).'/includes/class-wpvs-analytics-export.php';
$rule=array('name'=>'Start','logic'=>'all','conditions'=>array(array('op'=>'contains','value'=>'start')),'source'=>'','counter_id'=>'','path'=>'');
$GLOBALS['options']['wpvs_virtual_goals']=array('start'=>$rule,'success'=>array_replace($rule,array('name'=>'Success','conditions'=>array(array('op'=>'contains','value'=>'success')))));
$GLOBALS['options']['wpvs_funnels']=array('f'=>array('name'=>'Test funnel','steps'=>array('start','success'),'metric'=>'hits','pinned'=>1));
$from='2026-12-01';$to=$from;
check(WPVS_Goals::overview_top($from,$to,12)===WPVS_Goals::overview($from,$to),'top results equal full overview');
$dir=sys_get_temp_dir().'/wpvs-test-'.bin2hex(random_bytes(6));mkdir($dir,0700);
try{
    $path=WPVS_Analytics_Export::build($dir,$from,$to,true,true);
    $z=new ZipArchive();check($z->open($path)===true,'zip opens');
    check($z->numFiles===20,'expected file count');
    $meta=json_decode($z->getFromName('metadata.json'),true);
    check($meta['from']===$from&&$meta['includes_visitor_ids']===false,'metadata');
    $row=str_getcsv(explode("\n",trim($z->getFromName('period.csv')))[1],',','"','');
    check((int)$row[0]===207,'views in archive');
    $row=str_getcsv(explode("\n",trim($z->getFromName('goals_summary.csv')))[1],',','"','');
    check((int)$row[0]===207,'goals in archive');
    $rows=explode("\n",trim($z->getFromName('funnels.csv')));
    check(count($rows)===3,'two funnel stages');
    check((int)str_getcsv($rows[1],',','"','')[5]===207,'start count');
    check((int)str_getcsv($rows[2],',','"','')[5]===0,'success count');
    check(strpos($z->getFromName('pages.csv'),'/Тест/')!==false,'UTF8');
    check(strpos($z->getFromName('period.csv'),str_repeat('a',64))===false,'no raw hash');
    $z->close();
}finally{foreach(glob($dir.'/*') as $file){unlink($file);}rmdir($dir);}
echo "OK: analytical archive and dashboard goal ranking against real database\n";

// Restore deliberate corruption before comparing analytical results.
sql("UPDATE wp_wpvs_v2_goals SET counter_id=123 WHERE id=1");
require dirname(__DIR__,2).'/includes/class-wpvs-storage-rollups.php';
require dirname(__DIR__,2).'/includes/class-wpvs-storage-reports.php';
$report=WPVS_Storage_Reports::benchmark($from,$to,WPVS_Virtual_Goals::all(),WPVS_Funnels::all());
check($report['all_match'],'baseline reports match: '.json_encode($report));
$new=new WPVS_Storage_Reports(true);
check(WPVS_Storage_Reports::canonical($new->goals($from,$to))===WPVS_Storage_Reports::canonical(WPVS_Goals::overview_top($from,$to)),'existing dashboard goals');
check(WPVS_Storage_Reports::canonical($new->traffic($from,$to))===WPVS_Storage_Reports::canonical(WPVS_Traffic::query($from,$to)),'existing traffic report');
check(WPVS_Storage_Reports::canonical($new->virtual($rule,$from,$to))===WPVS_Storage_Reports::canonical(WPVS_Virtual_Goals::report($rule,$from,$to)),'existing virtual report');
echo "OK: baseline compact report parity\n";

// New independent fixture: aliases, empty vs NULL portable keys, overlapping date ranges,
// case-sensitive virtual predicates, case-insensitive raw grouping, out-of-order imports.
foreach(array_keys(WPVS_Storage_V2::schema()) as $suffix){sql('DROP TABLE wp_wpvs_v2_'.$suffix);}
unset($GLOBALS['options'][WPVS_Storage_V2::STATE]);
sql('DELETE FROM wp_wpvs_events');sql('DELETE FROM wp_wpvs_goals');
$h1=str_repeat('a',64);$h2=str_repeat('b',64);$h3=str_repeat('c',64);
$p1=str_repeat('d',64);$p2=str_repeat('e',64);
$fixture=array(
    array(1,'2026-12-01 10:00:00',$h1,$p1,$h1,$p2,'/tool/','google.com','tool_start',123,'metrika'),
    array(2,'2026-12-01 09:00:00',$h2,$p1,$h2,$p2,'/tool/','yandex.ru','tool_success',123,'metrika'),
    array(3,'2026-12-01 09:00:00',$h2,$p1,$h2,$p2,'/other/','bing.com','TOOL_START',123,'metrika'),
    array(4,'2026-12-02 08:00:00',$h1,$p1,$h1,$p2,'/tool/','bing.com','other_start',123,'metrika'),
    array(5,'2026-12-02 09:00:00',$h3,'',$h3,'','/tool/','example.test','tool_start',999,'manual'),
    array(6,'2026-12-02 10:00:00',$h3,null,$h3,null,'/tool/','example.test','toolXstart',123,'metrika'),
    array(7,'2026-12-02 11:00:00',$h1,$p1,$h1,$p2,'/tool/','google.com','tool_download',123,'metrika')
);
function val($v){return $v===null?'NULL':"'".str_replace("'","''",(string)$v)."'";}
foreach($fixture as $row){
    list($id,$at,$vh,$vk,$sh,$sk,$path,$ref,$name,$counter,$source)=$row;
    $fields=array($id,hash('sha256','mixed'.$id),$at,substr($at,0,10),$vh,$vk,$sh,$sk,5,$path);
    $common=implode(',',array_map('val',$fields));
    sql("INSERT INTO wp_wpvs_events VALUES ({$common},".implode(',',array_map('val',array($ref,'','','','desktop','Яндекс Браузер'))).")");
    sql("INSERT INTO wp_wpvs_goals VALUES ({$common},".implode(',',array_map('val',array($name,$counter,$source))).")");
}
WPVS_Storage_V2::init();
foreach(array('events','goals') as $kind){
    do{$part=WPVS_Storage_V2::copy($kind,100);}while(!$part['done']);
    $cursor=0;do{$v=WPVS_Storage_V2::verify($kind,$cursor,100);$cursor=$v['cursor'];}while(!$v['done']);
}
$literal=array_replace($rule,array('name'=>'Literal suffix','conditions'=>array(array('op'=>'suffix','value'=>'_start'))));
$filtered=array_replace($literal,array('source'=>'metrika','counter_id'=>'123','path'=>'/tool/'));
$either=array_replace($rule,array('logic'=>'any','conditions'=>array(array('op'=>'contains','value'=>'start'),array('op'=>'equals','value'=>'TOOL_START'))));
$excluded=array_replace($rule,array('conditions'=>array(array('op'=>'contains','value'=>'start'),array('op'=>'not_contains','value'=>'other'))));
$prefix=array_replace($rule,array('conditions'=>array(array('op'=>'prefix','value'=>'tool_'))));
$rules=array('start'=>$rule,'literal'=>$literal,'filter'=>$filtered,'either'=>$either,'excluded'=>$excluded,'prefix'=>$prefix);
$funnels=array('hits'=>array('name'=>'Hits','steps'=>array('start','filter'),'metric'=>'hits'),'sessions'=>array('name'=>'Sessions','steps'=>array('start','filter'),'metric'=>'sessions'),'daily_hits'=>array('name'=>'Daily hits','steps'=>array('start','literal'),'metric'=>'hits'));
foreach(array(array('2026-12-01','2026-12-02'),array('2026-12-02','2026-12-02'),array('2026-12-03','2026-12-03')) as $range){
    $report=WPVS_Storage_Reports::benchmark($range[0],$range[1],$rules,$funnels);
    check($report['all_match'],'mixed parity '.json_encode($report,JSON_UNESCAPED_UNICODE));
}
foreach(array(array('2026-12-01','2026-12-02'),array('2026-12-02','2026-12-02'),array('2026-12-03','2026-12-03')) as $r){
    foreach(array(1,12,300) as $limit){
        $expected=WPVS_Storage_Reports::canonical((new WPVS_Storage_Reports(false))->goals($r[0],$r[1],$limit));
        foreach(array('auto','split','joined','per_name') as $strategy){
            check(WPVS_Storage_Reports::canonical((new WPVS_Storage_Reports(true,false,$strategy))->goals($r[0],$r[1],$limit))===$expected,'goal strategy aliases, rank limit and empty-range parity '.$strategy);
        }
    }
}
$new=new WPVS_Storage_Reports(true);
$summary=$new->summary('2026-12-01','2026-12-02');
check((int)$summary['views']===7&&(int)$summary['visitors']===3&&(int)$summary['sessions']===3,'raw alias and empty-key semantics');
$summary=$new->virtual($rule,'2026-12-01','2026-12-02')[0];
check((int)$summary['hits']===4&&(int)$summary['sessions']===2,'virtual case and empty fallback');
$summary=$new->virtual($literal,'2026-12-01','2026-12-02')[0];
check((int)$summary['hits']===3,'literal underscore not wildcard');
$summary=$new->virtual($filtered,'2026-12-01','2026-12-02')[0];
check((int)$summary['hits']===2&&(int)$summary['sessions']===1,'source counter path and alias filters');
$traffic=$new->traffic('2026-12-01','2026-12-02');
check($traffic['total']===3&&$traffic['channels']['search']['sources']['Яндекс']===1,'earliest time then ID');
$traffic=$new->traffic('2026-12-02','2026-12-02');
check($traffic['channels']['search']['sources']['Bing']===1,'range-local attribution');
echo "OK: mixed history, aliases, case, literal filters, timestamp ties, range-local attribution, empty period parity\n";

$allFrom='2026-12-01';$allTo='2026-12-03';
check(!WPVS_Storage_Rollups::ready($allFrom,$allTo),'not initialized');
$partial=WPVS_Storage_Rollups::build_range($allFrom,$allTo,1);
check(!$partial['done']&&$partial['next_from']==='2026-12-02','bounded build');
check(WPVS_Storage_Rollups::ready($allFrom,$allFrom)&&!WPVS_Storage_Rollups::ready($allFrom,$allTo),'partial date coverage');
$partialReader=new WPVS_Storage_Reports(true,true);
check(WPVS_Storage_Reports::canonical($partialReader->daily($allFrom,$allTo))===WPVS_Storage_Reports::canonical($new->daily($allFrom,$allTo)),'partial coverage falls back');
$rest=WPVS_Storage_Rollups::build_range($partial['next_from'],$allTo,7);
check($rest['done']&&$rest['next_from']===null,'completed range');
check(WPVS_Storage_Rollups::ready($allFrom,$allTo),'complete coverage includes empty day');
check(WPVS_Storage_Rollups::ready('2026-11-25','2026-12-10'),'empty surrounding dates do not invalidate coverage');
check(WPVS_Storage_Rollups::ready('2026-11-25','2026-11-25'),'unmaterialized empty day is covered implicitly');
$empty=(new WPVS_Storage_Reports(true,true))->summary('2026-11-25','2026-11-25');
check((int)$empty['views']===0&&(int)$empty['visitors']===0&&(int)$empty['sessions']===0,'implicit empty summary is zero');
// A goal-only day without a materialized summary must still invalidate coverage.
sql("UPDATE wp_wpvs_v2_goals SET local_day='2026-12-10' WHERE id=7");
check(!WPVS_Storage_Rollups::ready('2026-11-25','2026-12-10'),'unprepared goal-only date blocks rollups');
sql("UPDATE wp_wpvs_v2_goals SET local_day='2026-12-02' WHERE id=7");
check(WPVS_Storage_Rollups::ready('2026-11-25','2026-12-10'),'coverage restored after fixture reset');
WPVS_Storage_Rollups::build_day('2026-12-02');
check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_v2_day_summary")===3,'idempotent day rebuild');
check((int)$wpdb->get_var("SELECT SUM(hits) FROM wp_wpvs_v2_day_goals")===7,'all goal hits');
check((int)$wpdb->get_var("SELECT SUM(hits) FROM wp_wpvs_v2_day_sources")===7,'all source hits');
check((int)$wpdb->get_var("SELECT SUM(hits) FROM wp_wpvs_v2_day_agents")===7,'all agent hits');
check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_v2_day_sessions")===4,'first-hit rows per effective session and day');
foreach(array(array($allFrom,$allTo),array('2026-12-02','2026-12-02'),array('2026-12-03','2026-12-03')) as $range){
    $report=WPVS_Storage_Reports::benchmark($range[0],$range[1],$rules,$funnels);
    check($report['rollups_covered']&&$report['all_match'],'rollup parity '.json_encode($report,JSON_UNESCAPED_UNICODE));
    check(isset($report['reports']['traffic']['rollup_ms']),'rollup timings');
}
// Explicit regression: unique visitor/session keys overlap across days; summing
// daily uniques would yield 4 instead of 3. Empty-day summary must be exact zero.
foreach(array('auto','split','joined','per_name') as $strategy){
    $reader=new WPVS_Storage_Reports(true,true,$strategy);
    $expected=WPVS_Storage_Reports::canonical((new WPVS_Storage_Reports(false))->goals($allFrom,$allTo));
    check(WPVS_Storage_Reports::canonical($reader->goals($allFrom,$allTo))===$expected,'prepared goal rank strategy '.$strategy);
}
$prepared=new WPVS_Storage_Reports(true,true);
$isMaria=stripos((string)$wpdb->get_var('SELECT VERSION()'),'MariaDB')!==false;
check($prepared->goal_strategy_for(12)===($isMaria?'per_name':'joined'),'automatic goal strategy matches database engine');
check($prepared->goal_strategy_for(300)==='joined','wide goal reports use bounded query count');
check((new WPVS_Storage_Reports(true,false))->goal_strategy_for(12)==='joined','outside consistent snapshot uses joined');
$sum=$prepared->summary($allFrom,$allTo);
check((int)$sum['views']===7&&(int)$sum['visitors']===3&&(int)$sum['sessions']===3,'range uniques are not daily sums');
$sum=$prepared->summary('2026-12-03','2026-12-03');
check((int)$sum['views']===0&&(int)$sum['visitors']===0&&(int)$sum['sessions']===0,'empty day exact summary');
// Distinct source dictionary tuples may differ only by campaign, which is not
// a dimension in the first-touch report. Preserve collation merging, too.
sql("UPDATE wp_wpvs_events SET ref_domain='source.example.net' WHERE id=5");
sql("UPDATE wp_wpvs_events SET ref_domain='SOURCE.EXAMPLE.NET',utm_campaign='second' WHERE id=6");
foreach(array_keys(WPVS_Storage_Rollups::schema()) as $suffix){sql('DROP TABLE wp_wpvs_v2_'.$suffix);}
foreach(array_keys(WPVS_Storage_V2::schema()) as $suffix){sql('DROP TABLE wp_wpvs_v2_'.$suffix);}
unset($GLOBALS['options'][WPVS_Storage_V2::STATE],$GLOBALS['options'][WPVS_Storage_Rollups::OPTION]);
WPVS_Storage_V2::init();
foreach(array('events','goals') as $kind){do{$part=WPVS_Storage_V2::copy($kind,100);}while(!$part['done']);}
WPVS_Storage_Rollups::build_range($allFrom,$allTo,7);
$traffic=(new WPVS_Storage_Reports(true,true))->traffic($allFrom,$allTo);
check(WPVS_Storage_Reports::canonical($traffic)===WPVS_Storage_Reports::canonical((new WPVS_Storage_Reports(false))->traffic($allFrom,$allTo)),'numeric source aggregation preserves collation groups');
check($traffic['channels']['referral']['sources']['source.example.net']===2,'campaign variants merge without losing sessions');
// Restore original fixture for subsequent online tests; they recreate v2 tables.
sql("UPDATE wp_wpvs_events SET ref_domain='example.test',utm_campaign='' WHERE id IN (5,6)");
check(count(WPVS_Storage_V2::status()['rollup_sizes'])===5,'rollup storage measured');
echo "OK: atomic daily rebuild, partial fallback, empty day coverage, rollup equivalence and size diagnostics\n";

// Online shadow: separate clean v2 state, keep mixed legacy history.
foreach(array_keys(WPVS_Storage_Rollups::schema()) as $suffix){sql('DROP TABLE wp_wpvs_v2_'.$suffix);}
foreach(array_keys(WPVS_Storage_V2::schema()) as $suffix){sql('DROP TABLE wp_wpvs_v2_'.$suffix);}
unset($GLOBALS['options'][WPVS_Storage_V2::STATE],$GLOBALS['options'][WPVS_Storage_Rollups::OPTION]);
require dirname(__DIR__,2).'/includes/class-wpvs-storage-online.php';
require_once dirname(__DIR__,2).'/includes/class-wpvs-storage-writer.php';
require_once dirname(__DIR__,2).'/includes/class-wpvs-migration-admin.php';
require_once dirname(__DIR__,2).'/includes/class-wpvs-storage-worker.php';
check(!WPVS_Migration_Admin::enabled(),'wizard disabled by default');
$failed=false;try{WPVS_Migration_Admin::dispatch('start',true);}catch(RuntimeException $e){$failed=true;}
check($failed,'wizard opt-in guard');
define('WPVS_STORAGE_LAB_ADMIN',true);
check(WPVS_Migration_Admin::enabled(),'explicit wizard enable');
$pre=WPVS_Migration_Admin::preflight();
check($pre['can_init']&&$pre['engines_ok']&&$pre['family_ok'],'compatible clean source');
check(count($pre['legacy'])===2&&$pre['compact']===array(),'initial sizes');
check($pre['db_free_bytes']===null&&!$pre['privileges_verified'],'unknown free space and grants not invented');
check(WPVS_Migration_Admin::progress(array('cursor'=>'2','max_id'=>'7','done'=>false))===28.6,'ID range progress');
$failed=false;try{WPVS_Migration_Admin::dispatch('start');}catch(RuntimeException $e){$failed=true;}
check($failed,'explicit backup/space acknowledgment required');
$state=WPVS_Migration_Admin::dispatch('start',true);
check(!WPVS_Migration_Admin::preflight()['can_init'],'no duplicate initialization');
check($state['tables']['events']['max_id']==='7','online high water');
check(WPVS_Storage_Online::backfill('events',2)['cursor']==='2','bounded backfill');
check(WPVS_Storage_Online::backfill('goals',2)['cursor']==='2','bounded goals backfill');
check(WPVS_Migration_Admin::dispatch('pause')['paused'],'pause via wizard');
$paused=WPVS_Storage_Worker::tick();
check(!empty($paused['paused'])&&$paused['ok'],'automatic worker respects pause');
$failed=false;try{WPVS_Storage_Online::backfill('events',2);}catch(RuntimeException $e){$failed=true;}
check($failed,'manual backfill blocked while paused');
sql("UPDATE wp_wpvs_events SET ref_domain='google.com' WHERE id=1");
check(WPVS_Storage_Online::status()['tables']['events']['pending']===1,'capture stays active during pause');
check(!WPVS_Migration_Admin::dispatch('resume')['paused'],'resume via wizard');
// Interleave writes before, during and after backfill.
sql("UPDATE wp_wpvs_events SET ref_domain='bing.com',local_day='2026-12-04' WHERE id=1");
sql("UPDATE wp_wpvs_goals SET goal_name='tool_error',counter_id=444 WHERE id=2");
sql("DELETE FROM wp_wpvs_events WHERE id=2");
sql("DELETE FROM wp_wpvs_goals WHERE id=3");
sql("UPDATE wp_wpvs_goals SET id=17 WHERE id=7");
sql("INSERT INTO wp_wpvs_events SELECT 8,REPEAT('8',64),created_at,local_day,visitor_hash,visitor_key,session_hash,session_key,post_id,path,ref_domain,utm_source,utm_medium,utm_campaign,device,browser FROM wp_wpvs_events WHERE id=3");
sql("START TRANSACTION");
sql("UPDATE wp_wpvs_events SET path='/rolled-back/' WHERE id=4");
sql("ROLLBACK");
check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_v2_change_queue WHERE kind='events' AND row_id=4")===0,'journal follows source rollback');
foreach(array('events','goals') as $kind){
    do{$part=WPVS_Storage_Online::backfill($kind,2);}while(!$part['done']);
    $state=WPVS_Storage_Online::status();
    check($state['tables'][$kind]['pending']>0,'backfill does not acknowledge journal');
    do{$part=WPVS_Storage_Online::drain($kind,2);}while($part['pending']>0);
    check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_'.$kind)===(int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_'.$kind),'online counts');
}
check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_v2_goals WHERE id=17")===1,'new primary key captured');
check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_v2_goals WHERE id IN (3,7)")===0,'removed ids gone');
check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_v2_events WHERE id=8")===1,'insert above high water captured');
check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_v2_dirty_days WHERE local_day IN ('2026-12-01','2026-12-04')")===2,'old and new dates dirty');
$old=new WPVS_Storage_Reports(false);$new=new WPVS_Storage_Reports(true);
foreach(array('summary','daily','pages','goals','traffic','recent') as $method){
    check(WPVS_Storage_Reports::canonical($old->$method('2026-12-01','2026-12-04'))===WPVS_Storage_Reports::canonical($new->$method('2026-12-01','2026-12-04')),'online parity '.$method);
}
check(WPVS_Storage_Reports::canonical($old->virtual($rule,'2026-12-01','2026-12-04'))===WPVS_Storage_Reports::canonical($new->virtual($rule,'2026-12-01','2026-12-04')),'online virtual parity');
// Failure rolls back shadow replacement and journal acknowledgment.
sql("UPDATE wp_wpvs_goals SET visitor_hash='bad' WHERE id=2");
$before=$wpdb->get_var("SELECT visitor_id FROM wp_wpvs_v2_goals WHERE id=2");
$failed=false;try{WPVS_Storage_Online::drain('goals',10);}catch(RuntimeException $e){$failed=true;}
check($failed,'invalid source row stops worker');
check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_v2_change_queue WHERE kind='goals' AND row_id=2")===1,'failed batch remains queued');
check($wpdb->get_var("SELECT visitor_id FROM wp_wpvs_v2_goals WHERE id=2")===$before,'failed batch shadow intact');
sql("UPDATE wp_wpvs_goals SET visitor_hash=REPEAT('b',64) WHERE id=2");
check(WPVS_Storage_Online::drain('goals',10)['pending']===0,'retry succeeds after correction');
// Final quiesced comparison (including shadow-only rows).
foreach(array('events','goals') as $kind){
    $cursor='0';do{$v=WPVS_Storage_Online::verify($kind,$cursor,2);$cursor=$v['cursor'];}while(!$v['done']);
}
sql("INSERT INTO wp_wpvs_v2_events SELECT 99,UNHEX(REPEAT('9',64)),created_at,local_day,visitor_id,session_id,page_id,source_id,agent_id FROM wp_wpvs_v2_events WHERE id=1");
$failed=false;try{WPVS_Storage_Online::verify('events','98',10);}catch(RuntimeException $e){$failed=true;}
check($failed,'shadow-only row detected');sql("DELETE FROM wp_wpvs_v2_events WHERE id=99");
// Bounded dirty-day worker and conservative readiness after source edits.
$batch=WPVS_Storage_Online::rollup(1);check(count($batch['built_days'])===1&&$batch['dirty_days']>0,'bounded rollup');
do{$batch=WPVS_Storage_Online::rollup(7);}while($batch['dirty_days']>0);
check(WPVS_Storage_Rollups::ready('2026-12-01','2026-12-02'),'clean rollup coverage');
sql("UPDATE wp_wpvs_events SET ref_domain='google.com' WHERE id=1");
check(!WPVS_Storage_Rollups::ready('2026-12-01','2026-12-02'),'pending queue blocks rollup use globally');
$failed=false;try{WPVS_Storage_Online::rollup(1);}catch(RuntimeException $e){$failed=true;}
check($failed,'rollup refuses pending changes');
WPVS_Storage_Online::drain('events',10);
check(!WPVS_Storage_Rollups::ready('2026-12-04','2026-12-04'),'dirty day invalidated after drain');
check(WPVS_Storage_Rollups::ready('2026-12-01','2026-12-02'),'unchanged days remain ready');
$batch=WPVS_Storage_Online::rollup(7);
check($batch['built_days']===array('2026-12-04')&&$batch['dirty_days']===0,'rebuild only changed day');
$roll=new WPVS_Storage_Reports(true,true);
check(WPVS_Storage_Reports::canonical($old->traffic('2026-12-04','2026-12-04'))===WPVS_Storage_Reports::canonical($roll->traffic('2026-12-04','2026-12-04')),'updated traffic rollup parity');
check(WPVS_Migration_Admin::dispatch('pause')['paused'],'pause before verification');
$failed=false;try{WPVS_Migration_Admin::dispatch('verify_events');}catch(RuntimeException $e){$failed=true;}
check($failed,'writer stop confirmation required');
$v=WPVS_Storage_Online::verify_next('events',false,2);
check($v['checked_total']===2&&!$v['done'],'persist verification chunk');
do{$v=WPVS_Storage_Online::verify_next('events',false,2);}while(!$v['done']);
check($v['checked_total']===(int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_events'),'all views checked once');
$v=WPVS_Migration_Admin::dispatch('verify_goals',false,true);
check($v['done']&&$v['checked_total']===(int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_goals'),'wizard goal verification');
check(count(WPVS_Storage_Online::status()['verification'])===2,'stored progress visible');
sql("UPDATE wp_wpvs_events SET ref_domain='bing.com' WHERE id=1");
check(WPVS_Storage_Online::status()['verification']===array(),'new capture invalidates progress');
$failed=false;try{WPVS_Migration_Admin::dispatch('verify_events',false,true);}catch(RuntimeException $e){$failed=true;}
check($failed,'verification refuses new changes');
check(!WPVS_Migration_Admin::dispatch('resume')['paused'],'resume for catchup');
WPVS_Storage_Online::drain('events',10);
check(WPVS_Storage_Online::status()['verification']===array(),'verification reset after resume');
// Cutover lab: actual adapter routing on the migrated nonempty fixture.
require_once dirname(__DIR__,2).'/includes/class-wpvs-storage-cutover.php';
define('WPVS_STORAGE_LAB_CUTOVER',true);
$failed=false;try{WPVS_Storage_Cutover::activate(true);}catch(RuntimeException $e){$failed=true;}
check($failed,'unverified cutover rejected');
WPVS_Storage_Online::pause(true);
foreach(array('events','goals') as $k){do{$v=WPVS_Storage_Online::verify_next($k,false,2);}while(!$v['done']);}
$failed=false;try{WPVS_Storage_Cutover::activate();}catch(RuntimeException $e){$failed=true;}
check($failed,'external quiescence required');
check(WPVS_Storage_Cutover::activate(true)['phase']==='compact','verified cutover');
check(WPVS_Storage_Adapter::compact(),'compact routing after cutover');
$failed=false;try{WPVS_Storage_Online::pause(false);}catch(RuntimeException $e){$failed=true;}
check($failed,'forward worker cannot resume');
$event=array('event_uid'=>hash('sha256','cutover-event'),'created_at'=>'2026-12-05 10:00:00','local_day'=>'2026-12-05','visitor_hash'=>str_repeat('1',64),'session_hash'=>str_repeat('2',64),'visitor_key'=>str_repeat('3',64),'session_key'=>str_repeat('4',64),'post_id'=>5,'path'=>'/new/','ref_domain'=>'yandex.ru','utm_source'=>'','utm_medium'=>'','utm_campaign'=>'','device'=>'desktop','browser'=>'Chrome');
$cg=array_intersect_key($event,array_flip(array('event_uid','created_at','local_day','visitor_hash','session_hash','visitor_key','session_key','post_id','path')));
$cg=array_merge($cg,array('goal_name'=>'tool_download','counter_id'=>123,'source'=>'metrika'));
check(WPVS_Storage_Adapter::insert_live('events',$event,array())===1,'new live event after cutover');
check(WPVS_Storage_Adapter::insert_import('goals',$cg)===1,'new imported goal after cutover');
check(WPVS_Storage_Adapter::insert_import('goals',$cg)===0,'repeat import after cutover');
check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_events WHERE local_day='2026-12-05'")===0,'legacy has not received new event yet');
sql("UPDATE wp_wpvs_v2_goals SET counter_id=987 WHERE id=2");
check(WPVS_Storage_Adapter::cleanup('events','2026-12-02',1)===1,'retention after cutover');
$st=WPVS_Storage_Cutover::status();check($st['pending']['events']===2&&$st['pending']['goals']===2,'new, changed and deleted rows journaled');
sql("START TRANSACTION");sql("UPDATE wp_wpvs_v2_goals SET counter_id=555 WHERE id=4");sql("ROLLBACK");
check(WPVS_Storage_Cutover::status()['pending']['goals']===2,'reverse journal rollback atomic');
check(WPVS_Storage_Cutover::begin_rollback(true)['phase']==='rolling_back','enter rollback');
check(WPVS_Storage_Adapter::insert_live('events',array_replace($event,array('event_uid'=>hash('sha256','blocked-write'))),array())===false,'adapter writes blocked during rollback');
$failed=false;try{WPVS_Storage_Cutover::finish_rollback(true);}catch(RuntimeException $e){$failed=true;}
check($failed,'premature rollback switch blocked');
// Forced reverse replay failure leaves original row and queued mutation intact.
sql("CREATE TRIGGER test_reverse_failure BEFORE INSERT ON wp_wpvs_goals FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='forced reverse failure'");
$failed=false;try{WPVS_Storage_Cutover::drain('goals',1,true);}catch(RuntimeException $e){$failed=true;}
check($failed,'reverse transaction fails closed');
check((int)$wpdb->get_var("SELECT counter_id FROM wp_wpvs_goals WHERE id=2")===444,'legacy row restored on failed replay');
check(WPVS_Storage_Cutover::status()['pending']['goals']===2,'reverse queue retained');
sql("DROP TRIGGER test_reverse_failure");
foreach(array('events','goals') as $k){do{$v=WPVS_Storage_Cutover::drain($k,1,true);}while($v['pending']);}
foreach(array('events','goals') as $k){do{$v=WPVS_Storage_Cutover::verify_next($k,2,true);}while(!$v['done']);}
if (getenv('WPVS_TEST_RETIRE')==='1') {
    $failed=false;try{WPVS_Storage_Cutover::retire_verified(true,false);}catch(RuntimeException $e){$failed=true;}
    check($failed,'retirement confirmation required');
    $expected=WPVS_Storage_Reports::canonical((new WPVS_Storage_Reports(true))->summary('2026-12-01','2026-12-05'));
    check(WPVS_Storage_Cutover::retire_verified(true,true)['phase']==='retired','verified snapshot retired');
    check(WPVS_Storage_Adapter::compact(),'compact routing retained');
    foreach(array('events','goals') as $k) {
        check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_'.$k)===0,'empty legacy metadata table');
        check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_retired_'.$k)===(int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_'.$k),'retired snapshot count');
    }
    check(WPVS_Storage_Reports::canonical((new WPVS_Storage_Reports(true))->summary('2026-12-01','2026-12-05'))===$expected,'compact reports survive retirement');
    $newEvent=array_replace($event,array('event_uid'=>hash('sha256','after-retirement')));
    check(WPVS_Storage_Adapter::insert_live('events',$newEvent,array())===1,'writes continue after retirement');
    check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_reverse_queue')===0,'reverse capture removed');
    $failed=false;try{WPVS_Storage_Cutover::begin_rollback(true);}catch(RuntimeException $e){$failed=true;}
    check($failed,'live rollback window ended');
    $failed=false;try{WPVS_Storage_Cutover::release_retired(true,false);}catch(RuntimeException $e){$failed=true;}
    check($failed,'release needs separate backup confirmation');
    // Disposable fixture only: acknowledge simulated independent backups.
    check(WPVS_Storage_Cutover::release_retired(true,true)['phase']==='compact_final','release retired snapshots');
    foreach(array('events','goals') as $k) {
        check($wpdb->get_var("SHOW TABLES LIKE 'wp_wpvs_v2_retired_{$k}'")===null,'retired table dropped');
        check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_'.$k)===0,'metadata table retained');
    }
    check(WPVS_Storage_Adapter::compact(),'compact final route');
    check((int)(new WPVS_Storage_Reports(true))->summary('2026-12-05','2026-12-05')['views']===2,'new compact writes preserved');
    check(WPVS_Storage_Adapter::insert_live('events',array_replace($event,array('event_uid'=>hash('sha256','after-release'))),array())===1,'writes continue after final release');
    echo "OK: verified retirement, empty metadata schemas, separate release guard, compact reports and writes after release\n";
    exit(0);
}
check(WPVS_Storage_Cutover::finish_rollback(true)['phase']==='rolled_back','rollback routing after full verify');
check(!WPVS_Storage_Adapter::compact(),'legacy routing restored');
check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_events WHERE local_day='2026-12-05'")===1,'post-cutover event preserved');
check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_goals WHERE local_day='2026-12-05'")===1,'post-cutover goal preserved');
check((int)$wpdb->get_var("SELECT counter_id FROM wp_wpvs_goals WHERE id=2")===987,'updated goal preserved');
check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_events WHERE id=3")===0,'retention deletion preserved');
check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_events WHERE id=8")===1,'bounded retention leaves other rows');
echo "OK: verified cutover, live/import routing, reverse DML journal, rollback retry, exact reverse verification and legacy routing restored\n";
$failed=false;try{WPVS_Migration_Admin::dispatch('abort');}catch(RuntimeException $e){$failed=true;}
check($failed,'abort confirmation required');
check(WPVS_Migration_Admin::dispatch('abort',true)['phase']==='aborted','capture abort');
echo "OK: wizard preflight, explicit confirmation, pause/resume, persistent verification and invalidation\n";
check(!WPVS_Storage_Rollups::ready('2026-12-04','2026-12-04'),'aborted snapshot never ready');
sql("UPDATE wp_wpvs_events SET ref_domain='example.test' WHERE id=1");
check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_v2_change_queue")===0,'no writes after abort');
echo "OK: online trigger journal, rollback, interleaved DML, high-water catchup, dirty dates, report parity, retry and abort\n";

// Direct compact writer on fresh lab tables. Legacy source remains unchanged.
require_once dirname(__DIR__,2).'/includes/class-wpvs-storage-writer.php';
$expected=WPVS_Storage_Writer::digest(array('5','/tool/'));
check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_v2_pages WHERE digest=UNHEX('{$expected}')")===1,'PHP and migration SQL digest compatible');
foreach(array_keys(WPVS_Storage_Rollups::schema()) as $suffix){sql('DROP TABLE wp_wpvs_v2_'.$suffix);}
foreach(array_keys(WPVS_Storage_V2::schema()) as $suffix){sql('DROP TABLE wp_wpvs_v2_'.$suffix);}
sql('DROP TABLE wp_wpvs_v2_dirty_days');sql('DROP TABLE wp_wpvs_v2_change_queue');
sql('DROP VIEW wp_wpvs_v2_read_events');sql('DROP VIEW wp_wpvs_v2_read_goals');
sql('DROP TABLE wp_wpvs_v2_identity_links');sql('DROP TABLE wp_wpvs_v2_reverse_queue');
unset($GLOBALS['options'][WPVS_Storage_Cutover::OPTION],$GLOBALS['options'][WPVS_Storage_Writer::OPTION],$GLOBALS['options'][WPVS_Storage_Adapter::OPTION]);
unset($GLOBALS['options'][WPVS_Storage_V2::STATE],$GLOBALS['options'][WPVS_Storage_Rollups::OPTION],$GLOBALS['options'][WPVS_Storage_Online::OPTION]);
WPVS_Storage_Writer::init();
$legacyCounts=array();
foreach(array('events','goals') as $kind){$legacyCounts[$kind]=(int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_'.$kind);}
$row=array('event_uid'=>hash('sha256','direct-1'),'created_at'=>'2026-12-01 10:00:00','local_day'=>'2026-12-01','visitor_hash'=>str_repeat('a',64),'session_hash'=>str_repeat('b',64),'visitor_key'=>null,'session_key'=>'','post_id'=>5,'path'=>'/Тест/','ref_domain'=>'yandex.ru','utm_source'=>'','utm_medium'=>'','utm_campaign'=>'','device'=>'desktop','browser'=>'Яндекс Браузер');
check(WPVS_Storage_Writer::insert('events',$row)===1,'direct view');
check(WPVS_Storage_Writer::insert('events',array_replace($row,array('path'=>'/changed/')))===0,'duplicate preserves first');
$goal=array_intersect_key($row,array_flip(array('event_uid','created_at','local_day','visitor_hash','session_hash','visitor_key','session_key','post_id','path')));
$goal=array_merge($goal,array('goal_name'=>'tool_start','counter_id'=>123,'source'=>'metrika'));
check(WPVS_Storage_Writer::insert('goals',$goal)===1,'direct goal independent uid namespace');
check(WPVS_Storage_Writer::insert('goals',$goal)===0,'duplicate goal');
$out=WPVS_Storage_Writer::export_batch('events','0',1)[0];unset($out['id']);
check(WPVS_Storage_Reports::canonical($out)===WPVS_Storage_Reports::canonical($row),'view roundtrip NULL, empty, Unicode');
$out=WPVS_Storage_Writer::export_batch('goals','0',1)[0];unset($out['id']);
check(WPVS_Storage_Reports::canonical($out)===WPVS_Storage_Reports::canonical($goal),'goal roundtrip');
$live=array_replace($row,array('event_uid'=>hash('sha256','direct-2'),'created_at'=>'2026-12-02 11:00:00','local_day'=>'2026-12-02','visitor_key'=>str_repeat('c',64),'session_key'=>str_repeat('d',64)));
check(WPVS_Storage_Writer::insert('events',$live,true)===1,'live direct write');
check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_identity_links')===2,'legacy jobs queued');
check(WPVS_Storage_Writer::export_batch('events')[0]['visitor_key']===null,'no legacy fact rewrite in live request');
$total=0;for($i=0;$i<12;$i++){$job=WPVS_Storage_Writer::link_batch(1);check($job['updated']<=1,'bounded link batch');$total+=$job['updated'];if(!$job['pending'])break;}
check($total===4&&!$job['pending'],'both identity types linked across both tables');
foreach(array('events','goals') as $kind){$out=WPVS_Storage_Writer::export_batch($kind)[0];check($out['visitor_key']===$live['visitor_key']&&$out['session_key']===$live['session_key'],'linked identity');}
check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_pages')===1,'page dictionary reused');
check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_dirty_days')===2,'dirty dates tracked');
$reader=new WPVS_Storage_Reports(true);
$summary=$reader->summary('2026-12-01','2026-12-02');
check((int)$summary['views']===2&&(int)$summary['visitors']===1&&(int)$summary['sessions']===1,'exact distinct after linking');
$before=(int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_pages');
sql("CREATE TRIGGER test_direct_failure BEFORE INSERT ON wp_wpvs_v2_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='forced failure'");
$failed=false;try{WPVS_Storage_Writer::insert('events',array_replace($live,array('event_uid'=>hash('sha256','direct-fail'),'path'=>'/new/')));}catch(RuntimeException $e){$failed=true;}
check($failed,'forced failure');check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_pages')===$before,'dictionary rollback');
sql('DROP TRIGGER test_direct_failure');
$failed=false;try{WPVS_Storage_Writer::insert('events',array_replace($live,array('event_uid'=>'bad')));}catch(InvalidArgumentException $e){$failed=true;}
check($failed,'malformed uid rejected');
check(WPVS_Storage_Writer::cleanup('events','2026-12-02',1)===1,'bounded cleanup');
check(count(WPVS_Storage_Writer::export_batch('events'))===1,'cleanup reflected in transfer');
check(WPVS_Storage_Writer::insert('events',array_replace($live,array('event_uid'=>hash('sha256','direct-3'))),true)===1,'repeat live visitor');
check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_identity_links')===0,'orphan legacy dictionaries do not requeue');
check(WPVS_Storage_Writer::insert('events',array_replace($row,array('event_uid'=>hash('sha256','direct-late-import'))))===1,'late import');
check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_identity_links')===0,'import alone does not link');
check(WPVS_Storage_Writer::insert('events',array_replace($live,array('event_uid'=>hash('sha256','direct-4'))),true)===1,'live after late import');
check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_identity_links')===2,'late imports requeue on live activity');
foreach(array('events','goals') as $kind){check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_'.$kind)===$legacyCounts[$kind],'legacy untouched');}
echo "OK: direct compact write, migration digest parity, deduplication, transfer roundtrip, deferred bounded identity linking, atomic rollback, retention\n";

// The normal WordPress handlers default to legacy. The direct lab must explicitly
// prepare a fresh isolated site before any route can select the compact store.
require_once dirname(__DIR__,2).'/includes/class-wpvs-transfer.php';
check(!WPVS_Storage_Adapter::compact(),'legacy routing default');
check(WPVS_Storage_Adapter::read_table('events')==='wp_wpvs_events','default table');
$failed=false;try{WPVS_Storage_Adapter::prepare();}catch(RuntimeException $e){$failed=true;}
check($failed,'refuse preparation on nonempty legacy data');
// Only disposable fixture tables are cleared, not production data.
sql('DELETE FROM wp_wpvs_events');sql('DELETE FROM wp_wpvs_goals');
check(WPVS_Storage_Adapter::prepare()['ready'],'views prepared');
define('WPVS_STORAGE_LAB_MODE','compact');
check(WPVS_Storage_Adapter::compact(),'explicit lab mode');
check(WPVS_Transfer::maybe_install(),'compact schema ready');
check(WPVS_Storage_Adapter::read_table('events')==='wp_wpvs_v2_read_events','compact view route');
$import=new ReflectionMethod('WPVS_Transfer','insert_record');$import->setAccessible(true);
$export=new ReflectionMethod('WPVS_Transfer','export_table');$export->setAccessible(true);
$importRow=array_replace($goal,array('event_uid'=>hash('sha256','adapter-goal'),'visitor_key'=>str_repeat('c',64),'session_key'=>str_repeat('d',64),'goal_name'=>'tool_success'));
check($import->invoke(null,'goals',$importRow)===1,'actual transfer insert route');
check($import->invoke(null,'goals',$importRow)===0,'repeat transfer dedup');
$viewRow=array_replace($live,array('event_uid'=>hash('sha256','adapter-live')));
check(WPVS_Storage_Adapter::insert_live('events',$viewRow,array())===1,'live adapter write');
check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_events')===0,'no legacy view writes');
check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_goals')===0,'no legacy goal writes');
$h=fopen('php://temp','w+b');
check($export->invoke(null,$h,'goals',array_keys($importRow),'11111111-1111-4111-8111-111111111111'),'actual transfer export route');
rewind($h);$lines=array();while(($line=fgets($h))!==false){$lines[]=json_decode($line,true);}fclose($h);
check(count($lines)===2,'NDJSON count');
check($lines[1]['type']==='goal'&&WPVS_Storage_Reports::canonical($lines[1]['data'])===WPVS_Storage_Reports::canonical($importRow),'NDJSON framing and fields');
$from='2026-12-01';$to='2026-12-02';
check(WPVS_Storage_Reports::canonical(WPVS_Goals::overview_top($from,$to))===WPVS_Storage_Reports::canonical(WPVS_Storage_Adapter::reader()->goals($from,$to)),'dashboard goal routing');
check((int)array_sum(array_column(WPVS_Goals::overview($from,$to),'hits'))===2,'goal detail via view');
check(WPVS_Storage_Reports::canonical(WPVS_Traffic::query($from,$to))===WPVS_Storage_Reports::canonical(WPVS_Storage_Adapter::reader()->traffic($from,$to)),'traffic route');
check(WPVS_Storage_Reports::canonical(WPVS_Virtual_Goals::report($rule,$from,$to))===WPVS_Storage_Reports::canonical(WPVS_Storage_Adapter::reader()->virtual($rule,$from,$to)),'virtual goal route');
$summary=new ReflectionMethod('WPVS_Admin','summary');$summary->setAccessible(true);
check((int)$summary->invoke(null,$from,$to)['views']===(int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_events'),'dashboard summary route');
$dir=sys_get_temp_dir().'/wpvs-adapter-'.bin2hex(random_bytes(6));mkdir($dir,0700);
try{
    $path=WPVS_Analytics_Export::build($dir,$from,$to,true,true);
    $z=new ZipArchive();check($z->open($path)===true,'compact analytics archive');
    $rowCsv=str_getcsv(explode("\n",trim($z->getFromName('period.csv')))[1],',','"','');
    check((int)$rowCsv[0]===(int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_events'),'compact analytics counts');$z->close();
}finally{foreach(glob($dir.'/*') as $file){unlink($file);}rmdir($dir);}
check(count(WPVS_Storage_Adapter::storage_tables())===10,'physical storage diagnostic tables');
check(WPVS_Storage_Adapter::cleanup('goals','2026-12-02',1)===1,'cleanup route');
$GLOBALS['options'][WPVS_Storage_Adapter::OPTION]='initializing';
check(WPVS_Storage_Adapter::insert_live('events',$viewRow,array())===false,'fail closed');
check(!WPVS_Transfer::maybe_install(),'no legacy install fallback');
check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_events')===0,'legacy remains empty');
$GLOBALS['options'][WPVS_Storage_Adapter::OPTION]='ready';
echo "OK: compact adapter routing, preparation guard, NDJSON, dashboard, analytics ZIP, cleanup and fail-closed behavior\n";

// The direct worker handles one small identity batch and one dirty date per tick.
require_once dirname(__DIR__,2).'/includes/class-wpvs-storage-worker.php';
check(!WPVS_Storage_Rollups::ready($from,$to),'rollups unavailable before worker');
for($i=0;$i<15;$i++){
    $tick=WPVS_Storage_Worker::tick();
    check($tick['mode']==='direct'&&$tick['ok'],'direct worker tick');
    check(($tick['operations']['link']['updated']??0)<=250,'bounded identity work');
    if ((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_identity_links')===0&&(int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_dirty_days')===0) {break;}
}
check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_identity_links')===0,'worker drains deferred links');
check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_dirty_days')===0,'worker rebuilds dirty dates');
check(WPVS_Storage_Rollups::ready($from,$to),'direct daily coverage');
$before=WPVS_Storage_Adapter::snapshot(function()use($from,$to){
    $reader=WPVS_Storage_Adapter::reader();
    check($reader===WPVS_Storage_Adapter::reader(),'same reader and coverage cache within snapshot');
    $raw=new WPVS_Storage_Reports(true,false);
    foreach(array('daily','goals','traffic') as $method){
        check(WPVS_Storage_Reports::canonical($reader->$method($from,$to))===WPVS_Storage_Reports::canonical($raw->$method($from,$to)),'snapshot rollup parity '.$method);
    }
    foreach(array('device','browser','ref_domain','utm_source') as $field){
        check(WPVS_Storage_Reports::canonical($reader->breakdown($field,$from,$to))===WPVS_Storage_Reports::canonical($raw->breakdown($field,$from,$to)),'snapshot breakdown '.$field);
    }
    return $reader->summary($from,$to);
});
$viewRow['event_uid']=hash('sha256','adapter-dirty-new');
check(WPVS_Storage_Adapter::insert_live('events',$viewRow,array())===1,'new live write after rollups');
check(!WPVS_Storage_Rollups::ready($to,$to),'direct write invalidates day');
check(WPVS_Storage_Rollups::ready($from,$from),'unchanged day ready');
WPVS_Storage_Adapter::snapshot(function()use($from,$to,$before){
    $reader=WPVS_Storage_Adapter::reader();$raw=new WPVS_Storage_Reports(true,false);
    check(WPVS_Storage_Reports::canonical($reader->daily($from,$to))===WPVS_Storage_Reports::canonical($raw->daily($from,$to)),'dirty day falls back');
    check((int)$reader->summary($from,$to)['views']===(int)$before['views']+1,'fresh snapshot counts new hit');
});
$tick=WPVS_Storage_Worker::tick();check($tick['ok']&&$tick['operations']['rollup']['day']===$to,'only changed day rebuilt');
check(WPVS_Storage_Rollups::ready($from,$to),'coverage restored');
check(get_option(WPVS_Storage_Worker::STATUS)['ok'],'worker status saved');
$failed=false;try{WPVS_Storage_Adapter::snapshot(function(){throw new RuntimeException('test snapshot abort');});}catch(RuntimeException $e){$failed=true;}
check($failed,'snapshot error propagates');
check(WPVS_Storage_Adapter::snapshot(function(){return 7;})===7,'snapshot can reopen after rollback');
check(WPVS_Storage_Adapter::reader()!==WPVS_Storage_Adapter::reader(),'no reader reuse outside snapshot');
echo "OK: bounded direct worker, dirty-date invalidation, consistent snapshot, rollup fallback and rebuild\n";


// Non-destructive cold archive and restore on the disposable direct store.
require_once dirname(__DIR__,2).'/includes/class-wpvs-storage-archive.php';
$failed=false;try{WPVS_Storage_Archive::set_policy('bad',90);}catch(InvalidArgumentException $e){$failed=true;}
check($failed,'retention mode validation');
check(WPVS_Storage_Archive::set_policy('keep',90)['mode']==='keep','keep policy');
check(WPVS_Storage_Adapter::cleanup('events','2027-01-01',5000)===0,'keep prevents automatic cleanup');
check(WPVS_Storage_Archive::set_policy('archive',90)['mode']==='archive','archive policy');
check(WPVS_Storage_Adapter::cleanup('goals','2027-01-01',5000)===0,'archive prevents automatic cleanup');
$archiveGoal=array_replace($importRow,array('event_uid'=>hash('sha256','cold-goal'),'created_at'=>'2026-12-02 12:00:00','local_day'=>'2026-12-02'));
check(WPVS_Storage_Adapter::insert_import('goals',$archiveGoal)===1,'cold day includes goal fixture');
$dir=sys_get_temp_dir().'/wpvs-cold-'.bin2hex(random_bytes(6));mkdir($dir,0700);
try{
    $failed=false;try{WPVS_Storage_Archive::create($to,$dir);}catch(RuntimeException $e){$failed=true;}
    check($failed,'writer stop confirmation');
    $archive=WPVS_Storage_Archive::create($to,$dir,true);
    check($archive['source_match']&&is_file($archive['file'])&&$archive['compressed_bytes']>0,'verified archive published');
    check((fileperms($archive['file'])&0777)===0600,'private file permissions');
    check($archive['counts']['events']===(int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_v2_events WHERE local_day='2026-12-02'"),'all event rows archived');
    check($archive['counts']['goals']===(int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_v2_goals WHERE local_day='2026-12-02'"),'all goal rows archived');
    check(WPVS_Storage_Archive::verify($archive['file'])['sha256']===$archive['sha256'],'independent archive verification');
    // Damage a valid JSON record without recomputing the footer.
    $raw=gzdecode(file_get_contents($archive['file']));$lines=explode("\n",$raw);
    $r=json_decode($lines[1],true);$r['row']['path']='/tampered/';$lines[1]=json_encode($r,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    $bad=$dir.'/bad.gz';file_put_contents($bad,gzencode(implode("\n",$lines)));
    $failed=false;try{WPVS_Storage_Archive::verify($bad);}catch(RuntimeException $e){$failed=true;}
    check($failed,'checksum detects modified row');
    $truncated=$dir.'/truncated.gz';file_put_contents($truncated,gzencode(implode("\n",array_slice(explode("\n",$raw),0,-2))."\n"));
    $failed=false;try{WPVS_Storage_Archive::verify($truncated);}catch(RuntimeException $e){$failed=true;}
    check($failed,'missing footer detected');
    $restore=WPVS_Storage_Archive::restore($archive['file'],true);
    $total=array_sum($archive['counts']);
    check($restore['inserted']===0&&$restore['duplicates']===$total,'idempotent restore');
    // Simulate missing records on disposable fixture, not through a production purge.
    sql("DELETE FROM wp_wpvs_v2_events WHERE local_day='2026-12-02'");
    sql("DELETE FROM wp_wpvs_v2_goals WHERE local_day='2026-12-02'");
    $failed=false;try{WPVS_Storage_Archive::verify($archive['file'],true,true);}catch(RuntimeException $e){$failed=true;}
    check($failed,'source comparison detects missing history');
    $restore=WPVS_Storage_Archive::restore($archive['file'],true);
    check($restore['inserted']===$total&&$restore['duplicates']===0,'restore missing day');
    $restore=WPVS_Storage_Archive::restore($archive['file'],true);
    check($restore['inserted']===0&&$restore['duplicates']===$total,'repeat restore safe');
    $after=WPVS_Storage_Archive::create($to,$dir,true);
    check($after['summary']===$archive['summary'],'restored daily metrics match');
    // Reuse UID with a different value. Restore must refuse to overwrite.
    sql("UPDATE wp_wpvs_v2_goals SET counter_id=987 WHERE local_day='2026-12-02'");
    $failed=false;try{WPVS_Storage_Archive::restore($archive['file'],true);}catch(RuntimeException $e){$failed=true;}
    check($failed,'restore refuses conflicting UID');
    $empty=WPVS_Storage_Archive::create('2026-12-31',$dir,true);
    check($empty['counts']===array('events'=>0,'goals'=>0),'empty day archive');
}finally{foreach(glob($dir.'/*') as $file){unlink($file);}rmdir($dir);}
echo "OK: archive retention policy, private gzip, checksum, complete source comparison, restore, conflict rejection and empty day\n";


// GC preserves references in both raw facts and prepared rollups.
$hash=str_repeat('f',64);$d=WPVS_Storage_Writer::digest(array(hex2bin($hash),null));
sql("INSERT INTO wp_wpvs_v2_visitors (digest,hash,portable) VALUES (UNHEX('{$d}'),UNHEX('{$hash}'),NULL)");
$orphan=(string)$wpdb->get_var("SELECT id FROM wp_wpvs_v2_visitors WHERE digest=UNHEX('{$d}')");
$before=(int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_events');
$dry=WPVS_Storage_Archive::gc('visitors','0',1000,false,true);
check($dry['orphans']>=1&&$dry['removed']===0&&$dry['dry_run'],'GC dry run only');
$failed=false;try{WPVS_Storage_Archive::gc('visitors','0',1000,true,false);}catch(RuntimeException $e){$failed=true;}
check($failed,'GC requires quiescence confirmation');
$gc=WPVS_Storage_Archive::gc('visitors','0',1000,true,true);
check($gc['removed']===$dry['orphans']&&$gc['removed']>=1,'GC removes orphan candidates');
check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_v2_visitors WHERE id={$orphan}")===0,'orphan removed');
check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_events')===$before,'GC leaves facts unchanged');
check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_events e LEFT JOIN wp_wpvs_v2_visitors v ON v.id=e.visitor_id WHERE v.id IS NULL')===0,'view references preserved');
check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_goals e LEFT JOIN wp_wpvs_v2_visitors v ON v.id=e.visitor_id WHERE v.id IS NULL')===0,'goal references preserved');
$label='rollup_only';$digest=WPVS_Storage_Writer::digest(array($label));
sql("INSERT INTO wp_wpvs_v2_names (digest,goal_name) VALUES (UNHEX('{$digest}'),'{$label}')");
$id=(string)$wpdb->get_var("SELECT id FROM wp_wpvs_v2_names WHERE digest=UNHEX('{$digest}')");
sql("INSERT INTO wp_wpvs_v2_day_goals VALUES ('2026-11-30',{$id},123)");
WPVS_Storage_Archive::gc('names','0',1000,true,true);
check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_v2_names WHERE id={$id}")===1,'rollup-only dictionary reference preserved');
echo "OK: bounded dictionary garbage collection, dry run and raw/rollup reference protection\n";


// Cold lifecycle: historical date guaranteed outside the retention window.
$coldDay='2020-01-01';
$coldView=array_replace($viewRow,array('event_uid'=>hash('sha256','cold-registered-view'),'created_at'=>$coldDay.' 10:00:00','local_day'=>$coldDay));
$coldGoal=array_replace($importRow,array('event_uid'=>hash('sha256','cold-registered-goal'),'created_at'=>$coldDay.' 10:01:00','local_day'=>$coldDay));
check(WPVS_Storage_Adapter::insert_import('events',$coldView)===1,'cold view fixture');
check(WPVS_Storage_Adapter::insert_import('goals',$coldGoal)===1,'cold goal fixture');
$dir=sys_get_temp_dir().'/wpvs-catalog-'.bin2hex(random_bytes(6));mkdir($dir,0700);
$backupDir=$dir.'/backup';mkdir($backupDir,0700);
try{
    $arc=WPVS_Storage_Archive::next($dir,true);
    check($arc['local_day']===$coldDay&&$arc['counts']===array('events'=>1,'goals'=>1),'next selects oldest day');
    $backup=$backupDir.'/copy.gz';copy($arc['file'],$backup);chmod($backup,0600);
    $failed=false;try{WPVS_Storage_Archive::purge($arc['file'],$arc['file'],true);}catch(RuntimeException $e){$failed=true;}
    check($failed,'same archive not independent copy');
    $failed=false;try{WPVS_Storage_Archive::purge($arc['file'],$backup,false);}catch(RuntimeException $e){$failed=true;}
    check($failed,'purge requires stopped writers');
    sql("CREATE TRIGGER test_cold_delete_failure BEFORE DELETE ON wp_wpvs_v2_goals FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='forced cold purge failure'");
    $failed=false;try{WPVS_Storage_Archive::purge($arc['file'],$backup,true);}catch(RuntimeException $e){$failed=true;}
    check($failed,'forced purge failure');
    check(WPVS_Storage_Archive::archived_days()===array(),'catalog rolled back');
    check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_v2_events WHERE local_day='{$coldDay}'")===1,'first fact deletion rolled back');
    sql('DROP TRIGGER test_cold_delete_failure');
    $result=WPVS_Storage_Archive::purge($arc['file'],$backup,true);
    check($result['removed']===array('events'=>1,'goals'=>1),'both fact tables purged');
    check(is_file($arc['file'])&&is_file($backup),'both files retained');
    $cat=WPVS_Storage_Archive::archived_days($coldDay,$coldDay);
    check(count($cat)===1&&$cat[0]['summary']===$arc['summary'],'archived daily snapshot preserved');
    check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_v2_events WHERE local_day='{$coldDay}'")===0,'raw event removed');
    check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_v2_goals WHERE local_day='{$coldDay}'")===0,'raw goal removed');
    $failed=false;try{(new WPVS_Storage_Reports(true))->summary($coldDay,$coldDay);}catch(RuntimeException $e){$failed=true;}
    check($failed,'full report refuses cold period');
    $failed=false;try{WPVS_Goals::overview($coldDay,$coldDay);}catch(RuntimeException $e){$failed=true;}
    check($failed,'compatibility report refuses cold period');
    $failed=false;try{WPVS_Storage_Adapter::export_batch('events','0',500);}catch(RuntimeException $e){$failed=true;}
    check($failed,'complete transfer refuses partial hot-only export');
    check(WPVS_Storage_Adapter::insert_import('events',$coldView)===false,'late import refused while date cold');
    check((int)(new WPVS_Storage_Reports(true))->summary($from,$to)['views']>0,'unaffected hot report works');
    $restore=WPVS_Storage_Archive::rehydrate($backup,true);
    check($restore['inserted']===2&&WPVS_Storage_Archive::archived_days()===array(),'rehydrate releases cold marker');
    check((int)(new WPVS_Storage_Reports(true))->summary($coldDay,$coldDay)['views']===1,'full reports available again');
    check((int)WPVS_Goals::overview($coldDay,$coldDay)[0]['hits']===1,'restored goal available');
}finally{foreach(glob($backupDir.'/*') as $file){unlink($file);}rmdir($backupDir);foreach(glob($dir.'/*') as $file){unlink($file);}rmdir($dir);}
echo "OK: cold lifecycle, independent copies, transactional purge rollback, archived summary, late import and full report guards, rehydration\n";
