<?php
// Live database integration test; no production DB.
define('ABSPATH',__DIR__.'/');define('ARRAY_A','ARRAY_A');
$options=array();
function get_option($k,$default=false){return $GLOBALS['options'][$k]??$default;}
function add_option($k,$v,$unused='',$autoload=false){if(isset($GLOBALS['options'][$k]))return false;$GLOBALS['options'][$k]=$v;return true;}
function update_option($k,$v,$autoload=false){$GLOBALS['options'][$k]=$v;return true;}
final class DB {
    public $prefix='wp_';public $last_error='';private $c;
    function __construct(){$this->c=new mysqli(getenv('WPVS_BENCH_DB_HOST')?:'127.0.0.1','root','wpvs-test','wpvs',3306);$this->c->set_charset('utf8mb4');}
    function query($s){$this->last_error='';try{$r=$this->c->query($s);return $r instanceof mysqli_result?$r:$this->c->affected_rows;}catch(Throwable $e){$this->last_error=$e->getMessage();return false;}}
    function get_results($s,$mode){$r=$this->query($s);return $r instanceof mysqli_result?$r->fetch_all(MYSQLI_ASSOC):null;}
    function get_row($s,$mode){$r=$this->query($s);return $r instanceof mysqli_result?$r->fetch_assoc():null;}
    function get_var($s){$r=$this->query($s);return $r instanceof mysqli_result?($r->fetch_row()[0]??null):null;}
    function prepare($s,...$values){if(count($values)===1&&is_array($values[0])){$values=$values[0];}$i=0;return preg_replace_callback('/%[sd]/',function($m)use(&$i,$values){$v=$values[$i++];return $m[0]==='%d'?(string)(int)$v:"'".$this->c->real_escape_string((string)$v)."'";},$s);}
    function esc_like($s){return addcslashes($s,'_%\\');}
}
// Private runs never emit SQL errors, row values or PHP stack traces.
if (getenv('WPVS_BENCH_NDJSON')) {
    ini_set('display_errors','0');ini_set('log_errors','0');
    set_exception_handler(function(Throwable $e){
        fwrite(STDERR,"Private benchmark failed; no record data or SQL error printed. Stage: ".($GLOBALS['private_stage']??'initialization')."\n");exit(1);
    });
}
$wpdb=new DB();
require dirname(__DIR__,2).'/includes/class-wpvs-core.php';
require dirname(__DIR__,2).'/includes/class-wpvs-goals.php';
require dirname(__DIR__,2).'/includes/class-wpvs-storage-v2.php';
function sql($s){global $wpdb;if($wpdb->query($s)===false)throw new RuntimeException($wpdb->last_error);}
function check($b,$label){if(!$b)throw new RuntimeException($label);}

// Disposable database ONLY. Refuse any existing tables, including WordPress.
check((int)$wpdb->get_var("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")===0,'benchmark requires empty dedicated wpvs database');
define('WPVS_VERSION','1.2.0-dev');
function wp_timezone(){return new DateTimeZone('Europe/Moscow');}
function wp_parse_url($u,$part=-1){return parse_url($u,$part);}
function home_url($path='/'){return 'https://'.(getenv('WPVS_BENCH_SITE_HOST')?:'example.test').$path;}
function wp_json_encode($v,$flags=0){return json_encode($v,$flags);}
foreach(array('admin','traffic','virtual-goals','funnels','storage-rollups','storage-reports','storage-writer') as $class){
    require_once dirname(__DIR__,2).'/includes/class-wpvs-'.$class.'.php';
}
function literal($v){
    global $wpdb;
    return $v===null?'NULL':$wpdb->prepare('%s',(string)$v);
}
function schema($kind,$class){
    $ref=new ReflectionClass($class);
    $s=file_get_contents($ref->getFileName());
    if(!preg_match('/dbDelta\("CREATE TABLE \{\$table\} \((.*?)\) \{\$charset\};"\);/s',$s,$m))throw new RuntimeException('Cannot extract original schema');
    sql('CREATE TABLE wp_wpvs_'.$kind.' ('.$m[1].') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
}
schema('events','WPVS_Core');schema('goals','WPVS_Goals');
$common=array('event_uid','created_at','local_day','visitor_hash','session_hash','visitor_key','session_key','post_id','path');
$fields=array('events'=>array_merge($common,array('ref_domain','utm_source','utm_medium','utm_campaign','device','browser')),'goals'=>array_merge($common,array('goal_name','counter_id','source')));
function batch($kind,$rows){
    global $fields;
    if(!$rows)return;
    $tuples=array();$columns=$fields[$kind];
    if (array_key_exists('id',$rows[0])) {array_unshift($columns,'id');}
    foreach($rows as $row){
        $a=array();foreach($columns as $k){
            if(!array_key_exists($k,$row))throw new RuntimeException('Missing source field '.$k);
            $a[]=literal($row[$k]);
        }
        $tuples[]='('.implode(',',$a).')';
    }
    sql('INSERT INTO wp_wpvs_'.$kind.' ('.implode(',',$columns).') VALUES '.implode(',',$tuples));
}
function synthetic($kind,$i,$scale){
    // Deterministic skewed traffic; no real user identifiers or URL paths.
    $sessions=max(1,(int)round(203975*$scale));$visitors=max(1,(int)round(136672*$scale));
    $s=$i%$sessions;$v=$s%$visitors;$tool=$s%53;
    $dayIndex=$s%54;$day=gmdate('Y-m-d',strtotime('2026-10-11 UTC')+$dayIndex*86400);
    $at=gmdate('Y-m-d H:i:s',strtotime($day.' UTC')+($s*157+$i%300)%86400);
    $row=array('event_uid'=>hash('sha256',$kind.':'.$i),'created_at'=>$at,'local_day'=>$day,'visitor_hash'=>hash('sha256','visitor:'.$v),'session_hash'=>hash('sha256','session:'.$s),'visitor_key'=>hash('sha256','portable-visitor:'.$v),'session_key'=>hash('sha256','portable-session:'.$s),'post_id'=>$tool+1,'path'=>'/tool-'.$tool.'/');
    if($kind==='events'){
        $row+=array('ref_domain'=>$s%5===0?'':($s%3===0?'yandex.ru':($s%7===0?'google.com':'ref-'.($s%69).'.test')),'utm_source'=>'','utm_medium'=>'','utm_campaign'=>'','device'=>array('desktop','mobile','tablet')[$s%3],'browser'=>array('Chrome','Safari','Firefox','Edge','Yandex','Opera','Other')[$s%7]);
    }else{
        $phase=array('start','succes','download','error')[intdiv($i,$sessions)%4];
        $row+=array('goal_name'=>'tool_'.$tool.'_'.$phase,'counter_id'=>123,'source'=>'metrika');
    }
    return $row;
}
function percentile($x,$p){sort($x,SORT_NUMERIC);return round($x[max(0,(int)ceil(count($x)*$p)-1)],2);}
function metric($x){return array('median_ms'=>percentile($x,.5),'p95_ms'=>percentile($x,.95),'samples'=>count($x));}
function bytes($tables){
    global $wpdb;$out=array();
    foreach($tables as $t){
        sql("ANALYZE TABLE {$t}");
        $row=$wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s',$wpdb->esc_like($t)),ARRAY_A);
        check(is_array($row)&&isset($row['Data_length'],$row['Index_length']),'table size metadata');
        $out[$t]=array('data_bytes'=>(int)$row['Data_length'],'index_bytes'=>(int)$row['Index_length'],'data_free_bytes'=>(int)$row['Data_free']);
    }
    return $out;
}
function mib($sizes){return round((array_sum(array_column($sizes,'data_bytes'))+array_sum(array_column($sizes,'index_bytes')))/1048576,2);}
// Optional alternative profile, only on the newly created disposable schema.
// Do not alter live installations; narrow only dictionary IDs and references.
$profile=getenv('WPVS_BENCH_PROFILE')?:'baseline';
check(in_array($profile,array('baseline','narrow'),true),'unknown benchmark schema profile');
define('WPVS_STORAGE_LAB_WIDE_IDS',$profile==='baseline');
function index_sizes($tables){
    global $wpdb;
    $page=(int)$wpdb->get_var('SELECT @@innodb_page_size');
    $out=array();
    // InnoDB persistent stats: allocated index pages, including PRIMARY.
    // These are estimates, not measured filesystem bytes.
    foreach($tables as $t){
        $rows=$wpdb->get_results($wpdb->prepare("SELECT index_name,stat_value FROM mysql.innodb_index_stats WHERE database_name=DATABASE() AND table_name=%s AND stat_name='size' ORDER BY index_name",$t),ARRAY_A);
        check(!$wpdb->last_error&&is_array($rows),'index size metadata');
        foreach($rows as $r){$out[$t][$r['index_name']]=(int)$r['stat_value']*$page;}
    }
    return $out;
}
$scale=(float)(getenv('WPVS_BENCH_SCALE')?:'1');check($scale>0&&$scale<=2,'scale 0..2');
$file=getenv('WPVS_BENCH_NDJSON')?:'';
$mode=$file?'private-export':'synthetic';
$counts=array('events'=>0,'goals'=>0);$start=microtime(true);
if($file){
    // Use locally extracted NDJSON; never print identifiers, paths or source records.
    $GLOBALS['private_stage']='load';
    $h=fopen($file,'rb');check(is_resource($h),'source readable');
    $header=json_decode(fgets($h),true,32,JSON_THROW_ON_ERROR);
    check(($header['format']??'')==='wp-visit-stats-ndjson'&&($header['schema']??0)===1,'transfer format');
    $pending=array('events'=>array(),'goals'=>array());
    while(($line=fgets($h))!==false){
        $rec=json_decode($line,true,32,JSON_THROW_ON_ERROR);
        $kind=($rec['type']??'')==='event'?'events':(($rec['type']??'')==='goal'?'goals':'');
        check($kind!==''&&is_array($rec['data']??null),'unknown record in export');
        $id=(string)($rec['source_row_id']??'');
        check(preg_match('/^[1-9][0-9]{0,19}$/D',$id)===1&&(strlen($id)<20||strcmp($id,'18446744073709551615')<=0),'invalid source ID');
        $row=$rec['data'];$row['id']=$id;
        $pending[$kind][]=$row;$counts[$kind]++;
        if(count($pending[$kind])>=500){batch($kind,$pending[$kind]);$pending[$kind]=array();}
    }
    fclose($h);foreach($pending as $kind=>$rows)batch($kind,$rows);
}else{
    foreach(array('events'=>248242,'goals'=>763919) as $kind=>$n){
        $n=max(1,(int)round($n*$scale));$pending=array();
        for($i=0;$i<$n;$i++){
            $pending[]=synthetic($kind,$i,$scale);
            if(count($pending)>=500){batch($kind,$pending);$pending=array();}
        }
        batch($kind,$pending);$counts[$kind]=$n;
    }
}
$load=round(microtime(true)-$start,2);echo "Loaded ".json_encode($counts)." in {$load}s\n";
$legacy=bytes(array('wp_wpvs_events','wp_wpvs_goals'));
$GLOBALS['private_stage']='migration';
$start=microtime(true);WPVS_Storage_V2::init();
$batchLimit=(int)(getenv('WPVS_BENCH_COPY_BATCH')?:'10000');
check($batchLimit>=100&&$batchLimit<=10000,'copy batch 100..10000');
$copyStats=array();
foreach(array_keys($counts) as $kind){
    $times=array();$copiedStart=microtime(true);
    do{
        $t=microtime(true);$part=WPVS_Storage_V2::copy($kind,$batchLimit);
        $times[]=(microtime(true)-$t)*1000;
        if(count($times)===1||count($times)%10===0||$part['done']){
            echo "Copy progress {$kind}: batch ".count($times).", cursor ".$part['cursor'].", last ".round(end($times),1)." ms\n";
        }
    }while(!$part['done']);
    $copyStats[$kind]=array_merge(metric($times),array('seconds'=>round(microtime(true)-$copiedStart,2),'max_ms'=>round(max($times),2)));
    echo "Copied {$kind}\n";
}
$copy=round(microtime(true)-$start,2);
$start=microtime(true);
foreach(array_keys($counts) as $kind){
    $cursor=0;do{$v=WPVS_Storage_V2::verify($kind,$cursor,10000);$cursor=$v['cursor'];}while(!$v['done']);
    check((int)$wpdb->get_var('SELECT COUNT(*) FROM wp_wpvs_v2_'.$kind)===$counts[$kind],'full row count');
}
$verify=round(microtime(true)-$start,2);
$GLOBALS['private_stage']='reports';
$compact=bytes(array_map(function($k){return 'wp_wpvs_v2_'.$k;},array_keys(WPVS_Storage_V2::schema())));
$range=$wpdb->get_row('SELECT MIN(local_day) first_day,MAX(local_day) last_day FROM (SELECT local_day FROM wp_wpvs_events UNION ALL SELECT local_day FROM wp_wpvs_goals) d',ARRAY_A);
$from=$range['first_day'];$to=$range['last_day'];check($from&&$to,'nonempty period');
$span=(new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days;check($span<=730,'benchmark range exceeds 731 days');
$start=microtime(true);$next=$from;
WPVS_Storage_Rollups::install();

do{$r=WPVS_Storage_Rollups::build_range($next,$to,31);$next=$r['next_from'];}while(!$r['done']);
$roll=round(microtime(true)-$start,2);
$rollups=bytes(array_map(function($k){return 'wp_wpvs_v2_'.$k;},array_keys(WPVS_Storage_Rollups::schema())));
$indexSizes=index_sizes(array_keys(array_merge($legacy,$compact,$rollups)));
// Independent period totals for comparison with a local NDJSON audit.
$referenceTotals=array();
foreach(array('events','goals') as $kind){
    $legacyTable='wp_wpvs_'.$kind;
    $metric=$kind==='events'?'views':'hits';
    $referenceTotals[$kind]=$wpdb->get_row("SELECT COUNT(*) {$metric},COUNT(DISTINCT COALESCE(visitor_key,visitor_hash)) visitors,COUNT(DISTINCT COALESCE(session_key,session_hash)) sessions FROM {$legacyTable}",ARRAY_A);
    check(!$wpdb->last_error&&is_array($referenceTotals[$kind]),'reference period totals');
    $fact='wp_wpvs_v2_'.$kind;
    $compactTotals=$wpdb->get_row("SELECT COUNT(*) {$metric},COUNT(DISTINCT COALESCE(v.portable,v.hash)) visitors,COUNT(DISTINCT COALESCE(s.portable,s.hash)) sessions FROM {$fact} e JOIN wp_wpvs_v2_visitors v ON v.id=e.visitor_id JOIN wp_wpvs_v2_sessions s ON s.id=e.session_id",ARRAY_A);
    check(!$wpdb->last_error&&WPVS_Storage_Reports::canonical($referenceTotals[$kind])===WPVS_Storage_Reports::canonical($compactTotals),'whole period totals parity '.$kind);
    $referenceTotals[$kind]=array_map('intval',$referenceTotals[$kind]);
}
$rules=array();
foreach(array('start','succes','download') as $name){$rules[$name]=array('name'=>$name,'logic'=>'all','conditions'=>array(array('op'=>'contains','value'=>$name)),'source'=>'','counter_id'=>'','path'=>'');}
$funnel=array('name'=>'Lab funnel','steps'=>array_keys($rules),'metric'=>'hits','pinned'=>1);
$periods=array('full'=>array($from,$to),'last30'=>array(max($from,(new DateTimeImmutable($to))->modify('-29 days')->format('Y-m-d')),$to));
$reports=array();
$goalComparison=array();
$focus=getenv('WPVS_BENCH_FOCUS')?:'all';
check(in_array($focus,array('all','goals'),true),'invalid benchmark focus');
foreach($periods as $label=>$period){
    list($a,$b)=$period;
    $reference=WPVS_Storage_Reports::canonical((new WPVS_Storage_Reports(false))->goals($a,$b));
    $strategies=array('split','joined','per_name');$samples=array();
    for($i=0;$i<5;$i++){
        $offset=$i%count($strategies);
        $order=array_merge(array_slice($strategies,$offset),array_slice($strategies,0,$offset));
        foreach($order as $strategy){
            $reader=new WPVS_Storage_Reports(true,true,$strategy);
            $start=microtime(true);$actual=$reader->goals($a,$b);$samples[$strategy][]=(microtime(true)-$start)*1000;
            check(WPVS_Storage_Reports::canonical($actual)===$reference,'goal strategy parity '.$label.' '.$strategy);
        }
    }
    foreach($samples as $strategy=>$times){$goalComparison[$label][$strategy]=metric($times);}
    echo "Goal strategy comparison {$label}: ".json_encode($goalComparison[$label])."\n";
}
if($focus==='all')foreach($periods as $label=>$period){
    list($a,$b)=$period;
    $tasks=array('summary'=>fn($r)=>$r->summary($a,$b),'days'=>fn($r)=>$r->daily($a,$b),'goals'=>fn($r)=>$r->goals($a,$b),'pages'=>fn($r)=>$r->pages($a,$b),'traffic'=>fn($r)=>$r->traffic($a,$b),'recent'=>fn($r)=>$r->recent($a,$b),'funnels'=>fn($r)=>$r->funnel($funnel,$rules,$a,$b));
    foreach(array('device','browser','ref_domain','utm_source') as $field){$tasks[$field]=fn($r)=>$r->breakdown($field,$a,$b);}
    $samples=array();
    $readers=array('legacy'=>new WPVS_Storage_Reports(false),'compact'=>new WPVS_Storage_Reports(true,false),'rollup'=>new WPVS_Storage_Reports(true,true));
    // Rotate order; each measurement is uncached PHP report calculation, DB buffers not flushed.
    for($i=0;$i<3;$i++){
        $order=array_keys($readers);$order=array_merge(array_slice($order,$i),array_slice($order,0,$i));
        $values=array();foreach($order as $key){
            $totalStart=microtime(true);
            foreach($tasks as $task=>$fn){
                $t=microtime(true);$value=$fn($readers[$key]);$samples[$key][$task][]=(microtime(true)-$t)*1000;
                $values[$key][$task]=WPVS_Storage_Reports::canonical($value);
            }
            $samples[$key]['dashboard_total'][]=(microtime(true)-$totalStart)*1000;
        }
        check($values['legacy']===$values['compact']&&$values['legacy']===$values['rollup'],'report parity '.$label);
        echo "Report parity {$label}, pass ".($i+1)."\n";
    }
    foreach($samples as $key=>$tasks){foreach($tasks as $task=>$times){$reports[$label][$key][$task]=metric($times);}}
}
// Storage-write microbenchmark AFTER parity and size measurements. No HTTP, no legacy linking,
// no concurrent traffic, no actual cutover. Compare one autocommitted legacy INSERT against
// normalized transactional writer, using the same synthetic payload sequence.
$GLOBALS['options'][WPVS_Storage_Writer::OPTION]='ready';
sql('CREATE TABLE wp_wpvs_v2_dirty_days (local_day DATE NOT NULL PRIMARY KEY) ENGINE=InnoDB');
sql('CREATE TABLE wp_wpvs_v2_identity_links (kind VARBINARY(8) NOT NULL,legacy_hash BINARY(32) NOT NULL,portable BINARY(32) NOT NULL,PRIMARY KEY(kind,legacy_hash)) ENGINE=InnoDB');
$write=array();
foreach(array('events','goals') as $kind){
    for($i=0;$i<200;$i++){
        $row=synthetic($kind,$i,$scale);$row['event_uid']=hash('sha256','bench-write-'.$kind.'-'.$i);
        $t=microtime(true);batch($kind,array($row));$write[$kind]['legacy'][]=(microtime(true)-$t)*1000;
        $t=microtime(true);check(WPVS_Storage_Writer::insert($kind,$row,true)===1,'direct write');$write[$kind]['compact'][]=(microtime(true)-$t)*1000;
    }
}
foreach($write as &$k){foreach($k as &$v){$v=metric($v);}unset($v);}unset($k);
$result=array('dataset'=>$mode,'schema_profile'=>$profile,'index_allocated_bytes'=>$indexSizes,'counts'=>$counts,'period_totals'=>$referenceTotals,'engine'=>$wpdb->get_var('SELECT VERSION()'),'buffer_pool_bytes'=>(int)$wpdb->get_var('SELECT @@innodb_buffer_pool_size'),'from'=>$from,'to'=>$to,'full_row_verification'=>true,'report_parity'=>$focus==='all','goal_strategy_parity'=>true,'goal_strategy_comparison'=>$goalComparison,'selected_goal_strategy'=>array('compact'=>(new WPVS_Storage_Reports(true,false))->goal_strategy_for(12),'rollup'=>(new WPVS_Storage_Reports(true,true))->goal_strategy_for(12)),'focus'=>$focus,'load_seconds'=>$load,'migration_seconds'=>$copy,'copy_batch_limit'=>$batchLimit,'copy_batch_metrics'=>$copyStats,'verification_seconds'=>$verify,'rollup_build_seconds'=>$roll,'sizes'=>array('legacy'=>$legacy,'compact'=>$compact,'rollups'=>$rollups,'legacy_mib'=>mib($legacy),'compact_mib'=>mib($compact),'compact_plus_rollups_mib'=>mib(array_merge($compact,$rollups))),'reports'=>$reports,'single_write_microbenchmark'=>$write,'limitations'=>($file?'Private exported records, recreated legacy schema; not the production hosting environment. ':'Synthetic distribution differs from actual Convertico. ').'MySQL metadata estimates; no HTTP, concurrency, cold-cache control, import normalizer or legacy linking in write baseline. Dashboard sum is query calculation only. Three samples, p95 is maximum; not a production SLA.');
$out=getenv('WPVS_BENCH_RESULT')?:'wpvs-benchmark-result.json';
check(file_put_contents($out,json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR))!==false,'save benchmark');
echo json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
