<?php
define('ABSPATH',__DIR__.'/');
class WP_Error {public $code; function __construct($code,$message){$this->code=$code;}}
function sanitize_text_field($s){return trim($s);}
class FakeDB {
    public $prefix='wp_'; public $sql; public $args;
    function esc_like($s){return addcslashes($s,'_%\\');}
    function prepare($sql,$args){$this->sql=$sql;$this->args=$args;return $sql;}
    function get_results($sql,$mode){return array(array('hits'=>2,'sessions'=>1,'visitors'=>1));}
}
define('ARRAY_A','ARRAY_A');
$wpdb=new FakeDB();
require dirname(__DIR__).'/includes/class-wpvs-goals.php';
require dirname(__DIR__).'/includes/class-wpvs-virtual-goals.php';
function same($a,$b,$label){if($a!==$b){throw new RuntimeException($label.': '.var_export($b,true));}}
$input=array('name'=>'Start','logic'=>'any','conditions'=>array(array('op'=>'contains','value'=>'start'),array('op'=>'suffix','value'=>'_start')),'source'=>'metrika','counter_id'=>'123','path'=>'/tool/');
$rule=WPVS_Virtual_Goals::normalize($input);
same($input,$rule,'normalized rule');
list($sql,$args)=WPVS_Virtual_Goals::predicate($rule);
same('(BINARY goal_name LIKE %s OR BINARY goal_name LIKE %s) AND source = %s AND counter_id = %s AND BINARY path = %s',$sql,'union predicate');
same(array('%start%','%\\_start','metrika','123','/tool/'),$args,'literal underscore, filters');
$rule['logic']='all';
list($sql,$args)=WPVS_Virtual_Goals::predicate($rule);
same(true,strpos($sql,' LIKE %s AND BINARY ')!==false,'AND logic');
$result=WPVS_Virtual_Goals::report($rule,'2026-11-01','2026-11-30');
same(2,$result[0]['hits'],'report result');
same(true,strpos($wpdb->sql,'COUNT(DISTINCT COALESCE(NULLIF(session_key')!==false,'distinct union');
same(array('2026-11-01','2026-11-30','%start%','%\\_start','metrika','123','/tool/'),$wpdb->args,'date args');
$input['conditions'][0]['op']='regex';
same(true,WPVS_Virtual_Goals::normalize($input) instanceof WP_Error,'reject unknown operator');
$input['conditions']=array();
same(true,WPVS_Virtual_Goals::normalize($input) instanceof WP_Error,'reject empty rules');
echo "OK: virtual goal validation, literal predicates, distinct union\n";
