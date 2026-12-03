<?php
if (!defined('ABSPATH')) {exit;}
/** Online shadow experiment. Legacy remains the sole authoritative read/write store. */
final class WPVS_Storage_Online {
    const OPTION='wpvs_v2_online_state';
    private static function table($suffix) {
        global $wpdb;
        return $wpdb->prefix.'wpvs_v2_'.$suffix;
    }
    private static function source($kind) {
        if ($kind==='events') {return WPVS_Core::table();}
        if ($kind==='goals') {return WPVS_Goals::table();}
        throw new InvalidArgumentException('Invalid kind');
    }
    private static function query($sql,$args=array()) {
        global $wpdb;
        $r=$wpdb->query($args?$wpdb->prepare($sql,$args):$sql);
        if ($r===false) {throw new RuntimeException('Online lab query failed: '.$wpdb->last_error);}
        return $r;
    }
    private static function scalar($sql,$args=array()) {
        global $wpdb;
        $r=$wpdb->get_var($args?$wpdb->prepare($sql,$args):$sql);
        if ($wpdb->last_error) {throw new RuntimeException('Online lab query failed: '.$wpdb->last_error);}
        return $r;
    }
    private static function rows($sql,$args=array()) {
        global $wpdb;
        $r=$wpdb->get_results($args?$wpdb->prepare($sql,$args):$sql,ARRAY_A);
        if ($wpdb->last_error||!is_array($r)) {throw new RuntimeException('Online lab query failed: '.$wpdb->last_error);}
        return $r;
    }
    private static function lock($callback) {
        $name='wpvs_online_'.substr(hash('sha256',self::scalar('SELECT DATABASE()').':'.self::table('change_queue')),0,40);
        if ((int)self::scalar('SELECT GET_LOCK(%s,0)',array($name))!==1) {throw new RuntimeException('Another online lab worker is active.');}
        try {return $callback();} finally {self::scalar('SELECT RELEASE_LOCK(%s)',array($name));}
    }
    private static function triggers() {
        $out=array();$queue=self::table('change_queue');
        foreach(array('events','goals') as $kind) {
            $source=self::source($kind);
            foreach(array('INSERT','UPDATE','DELETE') as $event) {
                $name='wpvs_'.substr(hash('sha256',$source),0,24).'_'.strtolower($event);
                $new="INSERT INTO {$queue} (kind,row_id) VALUES ('{$kind}',NEW.id) ON DUPLICATE KEY UPDATE row_id=VALUES(row_id)";
                $old="INSERT INTO {$queue} (kind,row_id) VALUES ('{$kind}',OLD.id) ON DUPLICATE KEY UPDATE row_id=VALUES(row_id)";
                $body=$event==='INSERT'?$new:($event==='DELETE'?$old:"BEGIN IF OLD.id<>NEW.id THEN {$old}; END IF; {$new}; END");
                $out[$name]=array('table'=>$source,'event'=>$event,'sql'=>"CREATE TRIGGER {$name} AFTER {$event} ON {$source} FOR EACH ROW {$body}");
            }
        }
        return $out;
    }
    private static function assert_triggers() {
        foreach(self::triggers() as $name=>$spec) {
            if ((int)self::scalar("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME=%s AND EVENT_OBJECT_TABLE=%s AND EVENT_MANIPULATION=%s AND ACTION_TIMING='AFTER'",array($name,$spec['table'],$spec['event']))!==1) {
                throw new RuntimeException('Capture trigger missing: '.$name);
            }
        }
    }
    private static function state() {
        // Non-autoloaded state: invalidate request-local cache after obtaining the lock.
        if (function_exists('wp_cache_delete')) {wp_cache_delete(self::OPTION,'options');}
        $s=get_option(self::OPTION,false);
        if (!is_array($s)||($s['phase']??'')!=='capturing') {throw new RuntimeException('Online lab is not initialized or initialization failed.');}
        self::assert_triggers();
        return $s;
    }
    public static function init() {
        return self::lock(function(){
            if (get_option('wpvs_v2_direct_lab',false)!==false||get_option(self::OPTION,false)!==false||get_option(WPVS_Storage_V2::STATE,false)!==false||get_option('wpvs_v2_rollups_version',false)!==false) {throw new RuntimeException('Use a clean isolated clone with no existing v2 state.');}
            global $wpdb;
            $ddl=WPVS_Storage_V2::schema();
            $queue=self::table('change_queue');$dirty=self::table('dirty_days');
            $ddl['change_queue']="CREATE TABLE {$queue} (kind VARBINARY(8) NOT NULL,row_id BIGINT UNSIGNED NOT NULL,PRIMARY KEY(kind,row_id)) ENGINE=InnoDB";
            $ddl['dirty_days']="CREATE TABLE {$dirty} (local_day DATE NOT NULL,PRIMARY KEY(local_day)) ENGINE=InnoDB";
            foreach($ddl as $suffix=>$sql) {
                if (self::scalar('SHOW TABLES LIKE %s',array($wpdb->esc_like(self::table($suffix))))!==null) {throw new RuntimeException('Existing shadow table: '.$suffix);}
            }
            foreach(array('events','goals') as $kind) {
                if (strcasecmp((string)self::scalar('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',array(self::source($kind))),'InnoDB')!==0) {throw new RuntimeException('Legacy tables must use InnoDB.');}
            }
            foreach(self::triggers() as $name=>$spec) {
                if ((int)self::scalar('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME=%s',array($name))) {throw new RuntimeException('Existing capture trigger: '.$name);}
            }
            if (!add_option(self::OPTION,array('phase'=>'initializing'),'',false)) {throw new RuntimeException('Cannot persist initialization state');}
            // DDL is not atomic across tables/triggers. On failure retain explicit state;
            // abort_capture is available to remove our triggers without touching source data.
            foreach($ddl as $sql) {self::query($sql);}
            foreach(self::triggers() as $spec) {self::query($spec['sql']);}
            self::assert_triggers();
            $state=array('phase'=>'capturing','paused'=>false,'verification'=>array(),'tables'=>array());
            foreach(array('events','goals') as $kind) {
                $state['tables'][$kind]=array('cursor'=>'0','max_id'=>(string)self::scalar('SELECT COALESCE(MAX(id),0) FROM '.self::source($kind)),'done'=>false);
            }
            update_option(self::OPTION,$state,false);
            return $state;
        });
    }
    public static function pause($paused) {
        return self::lock(function()use($paused){
            $state=self::state();
            if (!$paused&&class_exists('WPVS_Storage_Cutover')&&WPVS_Storage_Cutover::phase()!=='legacy') {throw new RuntimeException('Cannot resume forward capture after cutover.');}
            $state['paused']=(bool)$paused;
            if (!$paused) {$state['verification']=array();}
            update_option(self::OPTION,$state,false);return $state;
        });
    }
    private static function assert_running($state) {
        if (!empty($state['paused'])||(class_exists('WPVS_Storage_Cutover')&&WPVS_Storage_Cutover::phase()!=='legacy')) {throw new RuntimeException('Migration processing is paused or cut over.');}
    }
    private static function limit($limit) {return max(1,min(1000,(int)$limit));}
    public static function backfill($kind,$limit=250) {
        return self::lock(function()use($kind,$limit){
            $src=self::source($kind);$state=self::state();self::assert_running($state);$part=$state['tables'][$kind];
            if ($part['done']) {return $part;}
            $limit=self::limit($limit);
            $ids=array_column(self::rows("SELECT id FROM {$src} WHERE id>CAST(%s AS UNSIGNED) AND id<=CAST(%s AS UNSIGNED) ORDER BY id LIMIT {$limit}",array($part['cursor'],$part['max_id'])),'id');
            if ($ids) {WPVS_Storage_V2::reconcile($kind,$ids,false);$part['cursor']=(string)end($ids);}
            if (!$ids||$part['cursor']===$part['max_id']) {$part['done']=true;}
            $state['tables'][$kind]=$part;$state['verification']=array();update_option(self::OPTION,$state,false);
            return $part;
        });
    }
    public static function drain($kind,$limit=250) {
        return self::lock(function()use($kind,$limit){
            self::source($kind);$state=self::state();self::assert_running($state);$limit=self::limit($limit);$queue=self::table('change_queue');
            $ids=array_column(self::rows("SELECT row_id FROM {$queue} WHERE kind=%s ORDER BY row_id LIMIT {$limit}",array($kind)),'row_id');
            $n=$ids?WPVS_Storage_V2::reconcile($kind,$ids,true):0;
            if ($n) {$state['verification']=array();update_option(self::OPTION,$state,false);}
            return array('processed'=>$n,'pending'=>(int)self::scalar("SELECT COUNT(*) FROM {$queue} WHERE kind=%s",array($kind)));
        });
    }
    /** Rebuild only dirty dates under the same advisory lock as shadow reconciliation. */
    public static function rollup($limit=7) {
        return self::lock(function()use($limit){
            $state=self::state();self::assert_running($state);
            foreach(array('events','goals') as $kind) {
                if (empty($state['tables'][$kind]['done'])) {throw new RuntimeException('Complete both backfills before building rollups.');}
            }
            $queue=self::table('change_queue');$dirty=self::table('dirty_days');
            if ((int)self::scalar("SELECT EXISTS(SELECT 1 FROM {$queue})")) {throw new RuntimeException('Drain the change queue first.');}
            WPVS_Storage_Rollups::install(true);
            $limit=max(1,min(31,(int)$limit));
            $days=array_column(self::rows("SELECT local_day FROM {$dirty} ORDER BY local_day LIMIT {$limit}"),'local_day');
            $built=array();
            foreach($days as $day) {
                if ((int)self::scalar("SELECT EXISTS(SELECT 1 FROM {$queue})")) {break;}
                WPVS_Storage_Rollups::build_day($day,true);$built[]=$day;
            }
            return array('built_days'=>$built,'dirty_days'=>(int)self::scalar("SELECT COUNT(*) FROM {$dirty}"),'pending'=>(int)self::scalar("SELECT COUNT(*) FROM {$queue}"));
        });
    }
    /** Bounded full-row comparison, only with external writers quiesced. */
    public static function verify($kind,$cursor='0',$limit=1000) {
        return self::lock(function()use($kind,$cursor,$limit){return self::verify_locked($kind,$cursor,$limit);});
    }
    private static function verify_locked($kind,$cursor,$limit) {
            $src=self::source($kind);$target=self::table($kind);$state=self::state();$queue=self::table('change_queue');
            foreach(array('events','goals') as $k) {
                if (empty($state['tables'][$k]['done'])) {throw new RuntimeException('Backfill incomplete');}
            }
            if (!preg_match('/^(0|[1-9][0-9]{0,19})$/D',(string)$cursor)) {throw new InvalidArgumentException('Invalid cursor');}
            if ((int)self::scalar("SELECT EXISTS(SELECT 1 FROM {$queue})")) {throw new RuntimeException('Drain changes before verification');}
            $limit=self::limit($limit);
            // Merge bounded primary-key scans, including shadow-only rows.
            $sql="SELECT id FROM ((SELECT id FROM {$src} WHERE id>CAST(%s AS UNSIGNED) ORDER BY id LIMIT {$limit}) UNION (SELECT id FROM {$target} WHERE id>CAST(%s AS UNSIGNED) ORDER BY id LIMIT {$limit})) u ORDER BY id LIMIT {$limit}";
            $ids=array_column(self::rows($sql,array((string)$cursor,(string)$cursor)),'id');
            if ($ids) {WPVS_Storage_V2::verify_ids($kind,$ids);}
            if ((int)self::scalar("SELECT EXISTS(SELECT 1 FROM {$queue})")) {throw new RuntimeException('Source changed during verification');}
            return array('cursor'=>$ids?(string)end($ids):(string)$cursor,'checked'=>count($ids),'done'=>count($ids)<$limit,'mismatches'=>0,'note'=>'Writers must remain stopped throughout all verification batches; not a cutover certificate.');
    }
    /** Persist bounded verification progress under the same lock as migration.
     * Operator must stop all writers externally; this is never a cutover authorization. */
    public static function verify_next($kind,$restart=false,$limit=1000) {
        return self::lock(function()use($kind,$restart,$limit){
            self::source($kind);$state=self::state();
            if (empty($state['paused'])) {throw new RuntimeException('Pause migration and stop all source writers first.');}
            $previous=$restart?array():($state['verification'][$kind]??array());
            $queue=self::table('change_queue');
            if ((int)self::scalar("SELECT EXISTS(SELECT 1 FROM {$queue})")) {
                $state['verification']=array();update_option(self::OPTION,$state,false);
                throw new RuntimeException('New changes detected. Resume and drain before restarting verification.');
            }
            if (!empty($previous['done'])) {return $previous;}
            try {
                $result=self::verify_locked($kind,$previous['cursor']??'0',$limit);
            } catch(Throwable $e) {
                $state['verification']=array();update_option(self::OPTION,$state,false);throw $e;
            }
            $result['checked_total']=(int)($previous['checked_total']??0)+$result['checked'];
            $result['checked_at']=gmdate('c');
            $state['verification'][$kind]=$result;update_option(self::OPTION,$state,false);
            return $result;
        });
    }
    public static function status() {
        return self::lock(function(){
            $state=self::state();$queue=self::table('change_queue');
            foreach(array('events','goals') as $kind) {$state['tables'][$kind]['pending']=(int)self::scalar("SELECT COUNT(*) FROM {$queue} WHERE kind=%s",array($kind));}
            $state['dirty_days']=(int)self::scalar('SELECT COUNT(*) FROM '.self::table('dirty_days'));
            if ($state['tables']['events']['pending']||$state['tables']['goals']['pending']) {$state['verification']=array();}
            $state['note']='Point-in-time queue counts; not a cutover certificate.';
            return $state;
        });
    }
    /** Stop capturing only. No source or shadow rows are deleted. Cannot resume this snapshot. */
    public static function abort_capture() {
        return self::lock(function(){
            $state=get_option(self::OPTION,false);
            if (class_exists('WPVS_Storage_Cutover')&&!in_array(WPVS_Storage_Cutover::phase(),array('legacy','rolled_back'),true)) {throw new RuntimeException('Cannot remove forward capture during cutover.');}
            if (!is_array($state)||!in_array($state['phase']??'',array('initializing','capturing','aborting'),true)) {throw new RuntimeException('No capture to abort');}
            $state['phase']='aborting';update_option(self::OPTION,$state,false);
            foreach(self::triggers() as $name=>$spec) {self::query("DROP TRIGGER IF EXISTS {$name}");}
            $state['phase']='aborted';update_option(self::OPTION,$state,false);
            return $state;
        });
    }
    public static function register_cli() {
        if (!defined('WP_CLI')||!WP_CLI) {return;}
        WP_CLI::add_command('wpvs online-lab',function($args,$assoc){
            if (empty($assoc['isolated-copy'])) {WP_CLI::error('Use only on an isolated test site. Pass --isolated-copy.');}
            try {
                switch($args[0]??'status') {
                    case 'init':$r=self::init();break;
                    case 'backfill':$r=self::backfill($args[1]??'',(int)($assoc['limit']??250));break;
                    case 'drain':$r=self::drain($args[1]??'',(int)($assoc['limit']??250));break;
                    case 'rollup':$r=self::rollup((int)($assoc['limit-days']??7));break;
                    case 'verify':
                        if (empty($assoc['writers-stopped'])) {throw new RuntimeException('Stop all source writers first and pass --writers-stopped.');}
                        $r=self::verify($args[1]??'',(string)($assoc['cursor']??'0'),(int)($assoc['limit']??1000));break;
                    case 'status':$r=self::status();break;
                    case 'abort':$r=self::abort_capture();break;
                    default:throw new RuntimeException('Use init, backfill events|goals, drain events|goals, rollup, verify events|goals, status, abort.');
                }
                WP_CLI::log(wp_json_encode($r,JSON_PRETTY_PRINT));
            } catch(Throwable $e) {WP_CLI::error($e->getMessage());}
        });
    }
}
