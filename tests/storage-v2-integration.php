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
    function get_var($s){$r=$this->query($s);return $r instanceof mysqli_result?($r->fetch_row()[0]??null):null;}
    function prepare($s,$value){return str_replace('%s',"'".$this->c->real_escape_string($value)."'",$s);}
    function esc_like($s){return addcslashes($s,'_%\\');}
}
$wpdb=new DB();
require dirname(__DIR__).'/includes/class-wpvs-core.php';
require dirname(__DIR__).'/includes/class-wpvs-goals.php';
require dirname(__DIR__).'/includes/class-wpvs-storage-v2.php';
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
