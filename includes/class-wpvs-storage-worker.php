<?php
if (!defined('ABSPATH')) {exit;}
/** Bounded, opt-in test worker. Does not initialize or switch a production database. */
final class WPVS_Storage_Worker {
    const HOOK='wpvs_v2_lab_tick';
    const STATUS='wpvs_v2_worker_status';
    private static function scalar($sql,$args=array()) {
        global $wpdb;$v=$wpdb->get_var($args?$wpdb->prepare($sql,$args):$sql);
        if ($wpdb->last_error) {throw new RuntimeException('Worker query failed');}
        return $v;
    }
    private static function rows($sql) {
        global $wpdb;$r=$wpdb->get_results($sql,ARRAY_A);
        if ($wpdb->last_error||!is_array($r)) {throw new RuntimeException('Worker query failed');}
        return $r;
    }
    private static function mode() {
        if (class_exists('WPVS_Storage_Cutover')&&WPVS_Storage_Cutover::configured()&&in_array(WPVS_Storage_Cutover::phase(),array('preparing','rolling_back','rolled_back','retiring','releasing'),true)) {return 'off';}
        if (WPVS_Storage_Adapter::compact()) {WPVS_Storage_Adapter::assert_ready();return 'direct';}
        $s=get_option(WPVS_Storage_Online::OPTION,false);
        return is_array($s)&&($s['phase']??'')==='capturing'?'online':'off';
    }
    private static function configured() {return defined('WPVS_STORAGE_LAB_CRON') && WPVS_STORAGE_LAB_CRON===true;}
    public static function schedules($s) {$s['wpvs_lab_minute']=array('interval'=>60,'display'=>'WPVS isolated laboratory (minute)');return $s;}
    public static function schedule() {
        if (self::configured()) {
            if (!wp_next_scheduled(self::HOOK)) {wp_schedule_event(time()+60,'wpvs_lab_minute',self::HOOK);}
        } elseif (wp_next_scheduled(self::HOOK)) {wp_clear_scheduled_hook(self::HOOK);}
    }
    public static function deactivate() {wp_clear_scheduled_hook(self::HOOK);}
    public static function boot() {
        add_filter('cron_schedules',array(__CLASS__,'schedules'));
        add_action('init',array(__CLASS__,'schedule'),30);
        add_action(self::HOOK,array(__CLASS__,'cron'));
        if (defined('WPVS_FILE')) {register_deactivation_hook(WPVS_FILE,array(__CLASS__,'deactivate'));}
    }
    public static function cron() {
        if (!self::configured()) {return;}
        try {self::tick();}
        catch(Throwable $e) {error_log('WPVS laboratory worker tick failed');}
    }
    public static function tick() {
        global $wpdb;$mode=self::mode();
        if ($mode==='off') {return array('mode'=>'off');}
        $lock='wpvs_worker_'.substr(hash('sha256',self::scalar('SELECT DATABASE()').':'.$wpdb->prefix),0,40);
        if ((int)self::scalar('SELECT GET_LOCK(%s,0)',array($lock))!==1) {return array('mode'=>$mode,'busy'=>true);}
        $start=microtime(true);$deadline=$start+4.0;
        $result=array('mode'=>$mode,'operations'=>array());
        try {
            if ($mode==='online') {
                $state=WPVS_Storage_Online::status();
                if (!empty($state['paused'])) {$result['paused']=true;$result['ok']=true;return $result;}
                foreach(array('events','goals') as $k) {
                    if (microtime(true)>=$deadline) {break;}
                    if (empty($state['tables'][$k]['done'])) {$result['operations']['backfill_'.$k]=WPVS_Storage_Online::backfill($k,250);}
                    elseif ($state['tables'][$k]['pending']>0) {$result['operations']['drain_'.$k]=WPVS_Storage_Online::drain($k,250);}
                }
                if (microtime(true)<$deadline) {
                    $state=WPVS_Storage_Online::status();
                    if ($state['tables']['events']['done']&&$state['tables']['goals']['done']&&!$state['tables']['events']['pending']&&!$state['tables']['goals']['pending']&&$state['dirty_days']) {
                        $result['operations']['rollup']=WPVS_Storage_Online::rollup(1);
                    }
                }
            } else {
                // A fixed small work budget, no unbounded retry loop.
                $result['operations']['link']=WPVS_Storage_Writer::link_batch(250);
                if (microtime(true)<$deadline) {
                    if (get_option(WPVS_Storage_Rollups::OPTION,false)!==WPVS_Storage_Rollups::VERSION) {WPVS_Storage_Rollups::install(false,true);}
                    $dirty=WPVS_Storage_Rollups::table('dirty_days');
                    $days=self::rows("SELECT local_day FROM {$dirty} ORDER BY local_day LIMIT 1");
                    if ($days&&microtime(true)<$deadline) {$result['operations']['rollup']=WPVS_Storage_Rollups::build_day($days[0]['local_day'],false,true);}
                }
            }
            $result['ok']=true;
        } catch(Throwable $e) {
            // Keep detailed SQL/error contents out of persisted options; next tick can retry.
            $result['ok']=false;$result['error']='Operation failed; inspect database/PHP diagnostics on the test site.';
        } finally {
            $result['elapsed_ms']=round((microtime(true)-$start)*1000,1);$result['finished_at']=gmdate('c');
            try {update_option(self::STATUS,$result,false);} finally {self::scalar('SELECT RELEASE_LOCK(%s)',array($lock));}
        }
        return $result;
    }
    public static function register_cli() {
        if (!defined('WP_CLI')||!WP_CLI) {return;}
        WP_CLI::add_command('wpvs storage-worker',function($args,$assoc){
            if (empty($assoc['isolated-copy'])) {WP_CLI::error('Use only on isolated test site; pass --isolated-copy.');}
            try {
                switch($args[0]??'status') {
                    case 'tick':$r=self::tick();break;
                    case 'status':$r=get_option(self::STATUS,array());break;
                    default:throw new RuntimeException('Use tick or status.');
                }
                WP_CLI::log(wp_json_encode($r,JSON_PRETTY_PRINT));
                if (isset($r['ok'])&&!$r['ok']) {WP_CLI::error('Worker operation failed');}
            } catch(Throwable $e) {WP_CLI::error($e->getMessage());}
        });
    }
}
