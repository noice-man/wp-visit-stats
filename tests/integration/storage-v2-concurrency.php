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

// Dedicated empty CI database. Separate PHP processes own separate DB connections.
require dirname(__DIR__,2).'/includes/class-wpvs-storage-writer.php';
$GLOBALS['options'][WPVS_Storage_Writer::OPTION]='ready';
function payload($kind,$i,$worker,$shared){
    $token=$shared?'shared-'.$i:'worker-'.$worker.'-'.$i;
    $row=array('event_uid'=>hash('sha256',$kind.':'.$token),'created_at'=>'2026-12-01 10:00:00','local_day'=>'2026-12-01',
        'visitor_hash'=>hash('sha256','visitor-'.($i%11)),'session_hash'=>hash('sha256','session-'.($i%23)),
        'visitor_key'=>hash('sha256','pv-'.($i%11)),'session_key'=>hash('sha256','ps-'.($i%23)),
        'post_id'=>($i%7)+1,'path'=>'/tool-'.($i%7).'/');
    if($kind==='events'){$row+=array('ref_domain'=>'example.test','utm_source'=>'','utm_medium'=>'','utm_campaign'=>'','device'=>'desktop','browser'=>'Chrome');}
    else{$row+=array('goal_name'=>'tool_start','counter_id'=>123,'source'=>'metrika');}
    return $row;
}
if(($argv[1]??'')==='child'){
    $worker=(int)$argv[2];$barrier=$argv[3];$n=(int)$argv[4];
    sql('SET SESSION innodb_lock_wait_timeout=3');
    $deadline=microtime(true)+30;
    while(!file_exists($barrier)){if(microtime(true)>$deadline)throw new RuntimeException('Barrier timeout');usleep(10000);clearstatcache(true,$barrier);}
    $stats=array('inserted'=>0,'duplicates'=>0,'retries'=>0);$start=microtime(true);
    for($i=0;$i<$n;$i++){
        foreach(array('events','goals') as $kind){
            foreach(array(true,false) as $shared){
                $result=WPVS_Storage_Writer::insert($kind,payload($kind,$i,$worker,$shared),true);
                $stats[$result===1?'inserted':'duplicates']++;
            }
        }
    }
    $stats['retries']=WPVS_Storage_Writer::retry_count();$stats['seconds']=round(microtime(true)-$start,3);
    echo json_encode($stats,JSON_THROW_ON_ERROR)."\n";exit(0);
}
check((int)$wpdb->get_var("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")===0,'concurrency test requires empty dedicated wpvs database');
unset($GLOBALS['options'][WPVS_Storage_Writer::OPTION]);WPVS_Storage_Writer::init();
// Inject a known lock timeout after dictionary writes. Session variable persists
// across rollback; the next attempt succeeds. This checks whole-transaction retry.
sql("SET @wpvs_force_retry=1");
sql("CREATE TRIGGER test_lock_timeout BEFORE INSERT ON wp_wpvs_v2_events FOR EACH ROW BEGIN IF @wpvs_force_retry=1 THEN SET @wpvs_force_retry=0; SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO=1205,MESSAGE_TEXT='Lock wait timeout exceeded; try restarting transaction'; END IF; END");
$r=payload('events',0,99,false);$before=WPVS_Storage_Writer::retry_count();
check(WPVS_Storage_Writer::insert('events',$r,true)===1,'retry inserts event exactly once');
check(WPVS_Storage_Writer::retry_count()===$before+1,'one lock retry');
check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_events')===1,'retry no duplicates');
sql('DROP TRIGGER test_lock_timeout');
// A persistent known lock failure is bounded and leaves no fact or dictionary changes.
sql("CREATE TRIGGER test_lock_timeout BEFORE INSERT ON wp_wpvs_v2_goals FOR EACH ROW SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO=1205,MESSAGE_TEXT='Lock wait timeout exceeded; try restarting transaction'");
$before=WPVS_Storage_Writer::retry_count();$r=payload('goals',99,99,false);$r['path']='/failure-only/';
$pages=(int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_pages');
$failed=false;try{WPVS_Storage_Writer::insert('goals',$r,true);}catch(WPVS_Storage_Retryable_Error $e){$failed=true;}
check($failed&&WPVS_Storage_Writer::retry_count()===$before+3,'retry budget exhausted');
check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_goals')===0,'failed retry no fact');
check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_pages')===$pages,'failed retry no orphan page');
sql('DROP TRIGGER test_lock_timeout');
$workers=6;$n=100;$dir=sys_get_temp_dir().'/wpvs-concurrent-'.bin2hex(random_bytes(6));mkdir($dir,0700);$barrier=$dir.'/start';$procs=array();
try{
    for($w=0;$w<$workers;$w++){
        $file=$dir.'/out-'.$w;$err=$dir.'/err-'.$w;
        $proc=proc_open(array(PHP_BINARY,__FILE__,'child',(string)$w,$barrier,(string)$n),array(0=>array('file','/dev/null','r'),1=>array('file',$file,'w'),2=>array('file',$err,'w')),$pipes);
        check(is_resource($proc),'spawn writer');$procs[$w]=array($proc,$file,$err);
    }
    $start=microtime(true);touch($barrier);
    $total=array('inserted'=>0,'duplicates'=>0,'retries'=>0);
    foreach($procs as $w=>$item){
        list($proc,$file,$err)=$item;$exit=proc_close($proc);unset($procs[$w]);
        check($exit===0,'child failed: '.file_get_contents($err));
        $stats=json_decode(file_get_contents($file),true,16,JSON_THROW_ON_ERROR);
        foreach($total as $k=>$v){$total[$k]+=$stats[$k];}
    }
    $expected=($workers+1)*$n;
    check($total['inserted']===2*$expected,'all unique requests committed');
    check($total['duplicates']===2*($workers-1)*$n,'all shared duplicates deduplicated');
    foreach(array('events','goals') as $kind){
        $count=$expected+($kind==='events'?1:0);
        check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_'.$kind)===$count,'exact fact count');
        check((int)$wpdb->get_var('SELECT COUNT(DISTINCT event_uid) FROM wp_wpvs_v2_'.$kind)===$count,'UID uniqueness');
        // Compare each expected payload by UID, ignoring assigned row IDs.
        $actual=array();
        foreach(WPVS_Storage_Writer::export_batch($kind,'0',10000) as $row){unset($row['id']);ksort($row);$actual[$row['event_uid']]=array_map(fn($v)=>$v===null?null:(string)$v,$row);}
        for($i=0;$i<$n;$i++){
            for($w=0;$w<$workers;$w++){
                foreach(array(true,false) as $shared){
                    $r=payload($kind,$i,$w,$shared);ksort($r);$r=array_map('strval',$r);
                    check(($actual[$r['event_uid']]??null)===$r,'exact concurrent payload');
                }
            }
        }
    }
    check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_dirty_days')===1,'coalesced dirty marker');
    check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_identity_links')===0,'no spurious legacy links');
    echo "OK: bounded injected lock retries, 6 concurrent writers, exact event payloads, duplicate suppression\n";
    echo json_encode(array_merge($total,array('workers'=>$workers,'requests'=>4*$workers*$n,'elapsed_seconds'=>round(microtime(true)-$start,3))),JSON_THROW_ON_ERROR)."\n";

    // Exhaust a new dictionary ID on a disposable DB, including non-strict mode
    // (WordPress may remove strict SQL modes). No fact may be silently remapped.
    $beforeFacts=(int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_events');
    $mode=$wpdb->get_var('SELECT @@SESSION.sql_mode');
    sql("SET SESSION sql_mode=''");
    sql('ALTER TABLE wp_wpvs_v2_pages AUTO_INCREMENT=4294967295');
    $edge=payload('events',7,999,false);$edge['path']='/capacity-edge/';
    check(WPVS_Storage_Writer::insert('events',$edge,true)===1,'last unsigned int dictionary ID');
    check((string)$wpdb->get_var("SELECT id FROM wp_wpvs_v2_pages WHERE path='/capacity-edge/'")==='4294967295','exact capacity boundary');
    $over=payload('events',8,999,false);$over['path']='/capacity-overflow/';
    $failed=false;try{WPVS_Storage_Writer::insert('events',$over,true);}catch(RuntimeException $e){$failed=true;}
    check($failed,'dictionary ID exhaustion fails closed');
    check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_events')===$beforeFacts+1,'no event after overflow');
    check((int)$wpdb->get_var("SELECT COUNT(*) FROM wp_wpvs_v2_pages WHERE path='/capacity-overflow/'")===0,'no overflow dictionary row');
    sql($wpdb->prepare('SET SESSION sql_mode=%s',$mode));
    echo "OK: narrow ID capacity boundary and fail-closed overflow without strict SQL mode\n";
}finally{
    foreach($procs as $item){proc_terminate($item[0]);proc_close($item[0]);}
    foreach(glob($dir.'/*') as $f){unlink($f);}rmdir($dir);
}
