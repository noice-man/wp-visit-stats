<?php
define('ABSPATH',__DIR__.'/');define('ARRAY_A','ARRAY_A');
class WP_Error {public function __construct($code,$message){}}
function sanitize_text_field($v){return trim($v);}
class FakeDB {
    public $prefix='wp_';public $last_error='';public $sql;public $args;
    function esc_like($s){return addcslashes($s,'_%\\');}
    function prepare($sql,$args){$this->sql=$sql;$this->args=$args;return $sql;}
    function get_row($sql,$mode){return array('step_0'=>20,'step_1'=>12);}
}
$wpdb=new FakeDB();
require dirname(__DIR__).'/includes/class-wpvs-goals.php';
require dirname(__DIR__).'/includes/class-wpvs-virtual-goals.php';
require dirname(__DIR__).'/includes/class-wpvs-funnels.php';
function same($a,$b,$label){if($a!==$b){throw new RuntimeException($label.': '.var_export($b,true));}}
$rule=array('name'=>'Start','logic'=>'all','conditions'=>array(array('op'=>'contains','value'=>'start')),'source'=>'','counter_id'=>'','path'=>'');
$goals=array('a'=>$rule,'b'=>array_replace($rule,array('name'=>'Success','conditions'=>array(array('op'=>'contains','value'=>'succes')))));
$config=WPVS_Funnels::normalize(array('name'=>'Test','steps'=>array('a','b',''),'metric'=>'hits','pinned'=>1),$goals);
same(array('a','b'),$config['steps'],'ordered config');
$r=WPVS_Funnels::report($config,$goals,'2026-11-01','2026-11-30');
same(array(20,12),array_column($r['steps'],'count'),'stage counts');
same(array('%start%','%succes%','2026-11-01','2026-11-30'),$wpdb->args,'parameter order');
same(true,strpos($wpdb->sql,'SUM(CASE WHEN')!==false,'hits SQL');
$config['metric']='sessions';WPVS_Funnels::report($config,$goals,'2026-11-01','2026-11-30');
same(true,strpos($wpdb->sql,'COUNT(DISTINCT CASE WHEN')!==false,'session SQL');
same(true,isset(WPVS_Funnels::report($config,array(),'2026-11-01','2026-11-30')['error']),'deleted goal handling');
same(true,WPVS_Funnels::normalize(array('name'=>'bad','steps'=>array('a','a')),$goals) instanceof WP_Error,'reject duplicates');
echo "OK: funnel config, stage counts, session predicates and missing goals\n";
