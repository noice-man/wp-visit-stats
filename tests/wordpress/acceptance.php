<?php
// Executed exclusively by WP-CLI against the isolated CI WordPress installation.
$guard=array(
    'cli'=>defined('WP_CLI')&&(bool)WP_CLI,
    'marker'=>defined('WPVS_CI_ACCEPTANCE')&&WPVS_CI_ACCEPTANCE===true,
    'database'=>defined('DB_NAME')&&DB_NAME==='wpvs',
    'local_home'=>function_exists('get_option')&&parse_url((string)get_option('home'),PHP_URL_HOST)==='127.0.0.1',
    'root'=>defined('ABSPATH')&&getenv('WPVS_ROOT')&&realpath(ABSPATH)===realpath(getenv('WPVS_ROOT'))
);
if (in_array(false,$guard,true)) {throw new RuntimeException('Dedicated WordPress acceptance site required: '.json_encode($guard));}
function expect($ok,$msg){if(!$ok){throw new RuntimeException($msg);}}
function count_table($name){global $wpdb;$n=$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}{$name}");expect(!$wpdb->last_error,'count query');return (int)$n;}
$stage=$args[0]??'';
switch($stage){
    case 'baseline':
        expect(count_table('wpvs_events')===1,'legacy pageview');
        expect(count_table('wpvs_goals')===2,'legacy goals');
        break;
    case 'migrate':
        expect(WPVS_VERSION==='1.2.0-rc.1','installed actual release candidate archive');
        $plugin=plugin_basename(WPVS_FILE);
        $offer=(object)array('response'=>array($plugin=>(object)array('new_version'=>'9.9.9'),'other/other.php'=>(object)array('new_version'=>'2.0.0')));
        $filtered=apply_filters('site_transient_update_plugins',$offer);
        expect(!isset($filtered->response[$plugin])&&isset($filtered->response['other/other.php']),'candidate ignores own cached update offer only');
        expect(apply_filters('auto_update_plugin',true,(object)array('plugin'=>$plugin))===false,'candidate auto update disabled');
        expect(!WPVS_Storage_Adapter::compact(),'legacy routing after replacing files');
        expect(count_table('wpvs_events')===1&&count_table('wpvs_goals')===2,'existing data survived upgrade');
        expect(WPVS_Migration_Admin::preflight()['can_init'],'migration preflight with real wpdb');
        $inventory=WPVS_Migration_Admin::deployment_inventory();
        expect($inventory['checks']['legacy_columns_present']&&$inventory['checks']['legacy_uid_unique'],'read-only schema and UID inventory');
        expect($inventory['checks']['no_existing_source_triggers_visible']&&!$inventory['production_ready'],'inventory cannot authorize production');
        expect(count_table('wpvs_events')===1&&count_table('wpvs_goals')===2,'inventory does not mutate history');
        WPVS_Migration_Admin::dispatch('start',true);
        foreach(array('events','goals') as $k){
            do{$part=WPVS_Storage_Online::backfill($k,100);}while(!$part['done']);
            do{$part=WPVS_Storage_Online::drain($k,100);}while($part['pending']);
        }
        WPVS_Storage_Online::rollup(7);
        WPVS_Migration_Admin::dispatch('pause');
        foreach(array('events','goals') as $k){
            do{$v=WPVS_Storage_Online::verify_next($k,false,100);}while(!$v['done']);
        }
        expect(WPVS_Storage_Cutover::activate(true)['phase']==='compact','cutover');
        expect(WPVS_Storage_Adapter::compact(),'compact selected');
        global $wpdb;
        expect($wpdb->get_var("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$wpdb->prefix}wpvs_v2_visitors' AND COLUMN_NAME='id'")==='int','new actual runtime narrow dictionary');
        expect($wpdb->get_var("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$wpdb->prefix}wpvs_v2_events' AND COLUMN_NAME='id'")==='bigint','original fact ID stays wide');
        expect(wp_next_scheduled(WPVS_Storage_Worker::HOOK)!==false,'WP-Cron registered');
        break;
    case 'compact':
        expect(WPVS_Storage_Adapter::compact(),'compact persisted across requests');
        expect(count_table('wpvs_events')===1&&count_table('wpvs_goals')===2,'legacy remains unchanged');
        expect(count_table('wpvs_v2_events')===2&&count_table('wpvs_v2_goals')===4,'compact HTTP writes and dedup import');
        $rules=WPVS_Virtual_Goals::all();$funnels=WPVS_Funnels::all();expect(count($rules)===2&&count($funnels)===1,'admin saved rules');
        $day=wp_date('Y-m-d');$report=WPVS_Funnels::report(reset($funnels),$rules,$day,$day);
        expect(array_column($report['steps'],'count')===array(2,2),'funnel exact counts');
        break;
    case 'rollback':
        $status=get_option(WPVS_Storage_Worker::STATUS,array());
        expect(($status['mode']??'')==='direct'&&!empty($status['ok']),'real WP-Cron tick');
        $day=wp_date('Y-m-d');
        expect(WPVS_Storage_Rollups::ready($day,$day),'current day rebuilt');
        expect(WPVS_Storage_Cutover::begin_rollback(true)['phase']==='rolling_back','begin rollback');
        foreach(array('events','goals') as $k){
            do{$r=WPVS_Storage_Cutover::drain($k,100,true);}while($r['pending']);
        }
        foreach(array('events','goals') as $k){
            do{$r=WPVS_Storage_Cutover::verify_next($k,100,true);}while(!$r['done']);
        }
        expect(WPVS_Storage_Cutover::finish_rollback(true)['phase']==='rolled_back','rollback complete');
        expect(count_table('wpvs_events')===2&&count_table('wpvs_goals')===4,'all post-cutover events retained');
        break;
    case 'final':
        expect(!WPVS_Storage_Adapter::compact(),'legacy restored across requests');
        expect(count_table('wpvs_events')===3&&count_table('wpvs_goals')===6,'new writes on restored backend');
        expect(count_table('wpvs_v2_events')===2&&count_table('wpvs_v2_goals')===4,'compact snapshot unchanged');
        break;
    default:throw new RuntimeException('Unknown stage');
}
WP_CLI::success('WordPress acceptance '.$stage);
