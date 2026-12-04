<?php
if (!defined('ABSPATH')) {exit;}
/** Explicit isolated-test routing only. Never silently fall back to another store. */
final class WPVS_Storage_Adapter {
    const OPTION='wpvs_v2_adapter_lab';
    public static function compact() {
        if (class_exists('WPVS_Storage_Cutover')) {
            $phase=WPVS_Storage_Cutover::phase();
            if (in_array($phase,array('compact','rolling_back','retiring','retired','releasing','compact_final'),true)) {return true;}
        }
        return defined('WPVS_STORAGE_LAB_MODE') && WPVS_STORAGE_LAB_MODE==='compact';
    }
    public static function assert_writable() {
        if (class_exists('WPVS_Storage_Cutover')) {WPVS_Storage_Cutover::assert_writable();}
    }
    public static function assert_ready() {
        if (class_exists('WPVS_Storage_Cutover')&&in_array(WPVS_Storage_Cutover::phase(),array('compact','rolling_back','retiring','retired','releasing','compact_final'),true)&&!WPVS_Storage_Cutover::configured()) {throw new RuntimeException('Restore explicit cutover configuration; no legacy fallback.');}
        if (get_option(self::OPTION,false)!=='ready'||get_option(WPVS_Storage_Writer::OPTION,false)!=='ready') {throw new RuntimeException('Compact test storage not prepared; no legacy fallback.');}
    }
    private static function kind($k) {
        if (!in_array($k,array('events','goals'),true)) {throw new InvalidArgumentException('Invalid storage kind');}
        return $k;
    }
    private static function legacy($k) {return self::kind($k)==='events'?WPVS_Core::table():WPVS_Goals::table();}
    private static function view($k) {global $wpdb;return $wpdb->prefix.'wpvs_v2_read_'.self::kind($k);}
    public static function require_hot($from=null,$to=null) {
        if (self::compact()&&class_exists('WPVS_Storage_Archive')) {WPVS_Storage_Archive::require_hot($from,$to);}
    }
    public static function raw_read_table($k) {
        if (!self::compact()) {return self::legacy($k);}
        self::assert_ready();return self::view($k);
    }
    public static function read_table($k,$from=null,$to=null) {
        self::require_hot($from,$to);return self::raw_read_table($k);
    }
    public static function insert_live($k,$row,$formats) {
        global $wpdb;
        try {self::assert_writable();}catch(Throwable $e){return false;}
        if (!self::compact()) {return $wpdb->insert(self::legacy($k),$row,$formats);}
        try {self::assert_ready();return WPVS_Storage_Writer::insert($k,$row,true);}
        catch(Throwable $e) {error_log('WPVS compact lab: tracking write failed');return false;}
    }
    public static function insert_import($k,$row) {
        try {self::assert_writable();self::assert_ready();return WPVS_Storage_Writer::insert(self::kind($k),$row,false);}
        catch(Throwable $e) {error_log('WPVS compact lab: import write failed');return false;}
    }
    public static function export_batch($k,$cursor,$limit) {
        self::assert_ready();self::require_hot();return WPVS_Storage_Writer::export_batch(self::kind($k),(string)$cursor,$limit);
    }
    public static function cleanup($k,$before,$limit) {
        global $wpdb;
        try {self::assert_writable();}catch(Throwable $e){return false;}
        if (!self::compact()) {return $wpdb->query($wpdb->prepare('DELETE FROM '.self::legacy($k).' WHERE local_day < %s LIMIT %d',$before,$limit));}
        try {self::assert_ready();return class_exists('WPVS_Storage_Archive')?WPVS_Storage_Archive::cleanup($k,$before,$limit):WPVS_Storage_Writer::cleanup($k,$before,$limit);}
        catch(Throwable $e) {error_log('WPVS compact lab: cleanup failed');return false;}
    }
    private static $read_snapshot=false;
    private static $snapshot_reader=null;
    public static function reader() {
        self::assert_ready();
        if (!self::$read_snapshot) {return new WPVS_Storage_Reports(true,false);}
        if (self::$snapshot_reader===null) {self::$snapshot_reader=new WPVS_Storage_Reports(true,true);}
        return self::$snapshot_reader;
    }
    /** All dashboard report reads share a consistent InnoDB snapshot; marker checks
     * and prepared facts cannot observe different commits. Do not write WP options here. */
    public static function snapshot($fn) {
        if (!self::compact()) {return $fn();}
        self::assert_ready();global $wpdb;
        if (self::$read_snapshot) {throw new RuntimeException('Nested report snapshot');}
        if ($wpdb->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')===false||$wpdb->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY')===false) {throw new RuntimeException('Cannot start report snapshot');}
        self::$read_snapshot=true;
        try {
            $value=$fn();
            if ($wpdb->query('COMMIT')===false) {throw new RuntimeException('Cannot finish report snapshot');}
            return $value;
        } catch(Throwable $e) {$wpdb->query('ROLLBACK');throw $e;}
        finally {self::$snapshot_reader=null;self::$read_snapshot=false;}
    }
    public static function storage_tables() {
        if (!self::compact()) {return array(self::legacy('events'),self::legacy('goals'));}
        self::assert_ready();global $wpdb;
        $names=array_merge(array_keys(WPVS_Storage_V2::schema()),array('dirty_days','identity_links'));
        if (class_exists('WPVS_Storage_Archive')&&get_option(WPVS_Storage_Archive::CATALOG,false)==='1') {$names[]='cold_days';}
        if (get_option(WPVS_Storage_Rollups::OPTION,false)===WPVS_Storage_Rollups::VERSION) {$names=array_merge($names,array_keys(WPVS_Storage_Rollups::schema()));}
        return array_map(function($n)use($wpdb){return $wpdb->prefix.'wpvs_v2_'.$n;},$names);
    }
    private static function rows($sql,$args=array()) {
        global $wpdb;
        $r=$wpdb->get_results($args?$wpdb->prepare($sql,$args):$sql,ARRAY_A);
        if ($wpdb->last_error||!is_array($r)) {throw new RuntimeException('Adapter preparation query failed: '.$wpdb->last_error);}
        return $r;
    }
    /** Fresh, quiescent, disposable site only. Legacy history must be empty. */
    public static function prepare($migrated=false) {
        global $wpdb;
        if ($migrated&&(!class_exists('WPVS_Storage_Cutover')||!WPVS_Storage_Cutover::configured()||WPVS_Storage_Cutover::phase()!=='preparing')) {throw new RuntimeException('Migrated preparation is restricted to cutover lab.');}
        if (self::compact()||get_option(WPVS_Storage_Writer::OPTION,false)!=='ready'||get_option(self::OPTION,false)!==false) {throw new RuntimeException('Prepare a clean direct lab before enabling the config constant.');}
        $plans=array();$p=$wpdb->prefix.'wpvs_v2_';
        if (!preg_match('/^[a-zA-Z0-9_]+$/D',$p)) {throw new RuntimeException('Unsupported prefix');}
        foreach(array('events','goals') as $k) {
            $legacy=self::legacy($k);$view=self::view($k);
            if (!$migrated&&self::rows("SELECT id FROM {$legacy} LIMIT 1")) {throw new RuntimeException('Legacy tables must be empty; not a cutover.');}
            if (self::rows('SHOW FULL TABLES LIKE %s',array($wpdb->esc_like($view)))) {throw new RuntimeException('Read view already exists');}
            $meta=array_column(self::rows('SELECT COLUMN_NAME, CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',array($legacy)),null,'COLUMN_NAME');
            $map=array('id'=>'e.id','event_uid'=>'LOWER(HEX(e.event_uid))','created_at'=>'e.created_at','local_day'=>'e.local_day','visitor_hash'=>'LOWER(HEX(v.hash))','session_hash'=>'LOWER(HEX(s.hash))','visitor_key'=>'LOWER(HEX(v.portable))','session_key'=>'LOWER(HEX(s.portable))','post_id'=>'p.post_id','path'=>'p.path');
            $joins=" JOIN {$p}visitors v ON v.id=e.visitor_id JOIN {$p}sessions s ON s.id=e.session_id JOIN {$p}pages p ON p.id=e.page_id";
            if ($k==='events') {
                foreach(array('ref_domain','utm_source','utm_medium','utm_campaign') as $c) {$map[$c]='f.'.$c;}
                foreach(array('device','browser') as $c) {$map[$c]='a.'.$c;}
                $joins.=" JOIN {$p}sources f ON f.id=e.source_id JOIN {$p}agents a ON a.id=e.agent_id";
            } else {
                $map['goal_name']='g.goal_name';$map['counter_id']='e.counter_id';$map['source']='e.source';
                $joins.=" JOIN {$p}names g ON g.id=e.name_id";
            }
            $select=array();
            foreach($map as $c=>$expr) {
                if (!isset($meta[$c])) {throw new RuntimeException('Missing legacy metadata: '.$c);}
                $charset=$meta[$c]['CHARACTER_SET_NAME'];$collation=$meta[$c]['COLLATION_NAME'];
                if ($charset!==null) {
                    if (!preg_match('/^[a-zA-Z0-9_]+$/D',$charset)||!preg_match('/^[a-zA-Z0-9_]+$/D',$collation)) {throw new RuntimeException('Invalid text metadata');}
                    $expr="CONVERT({$expr} USING {$charset}) COLLATE {$collation}";
                }
                $select[]="{$expr} AS \x60{$c}\x60";
            }
            $plans[]="CREATE SQL SECURITY INVOKER VIEW {$view} AS SELECT ".implode(',',$select)." FROM {$p}{$k} e{$joins}";
        }
        if (!add_option(self::OPTION,'initializing','',false)) {throw new RuntimeException('Cannot persist adapter state');}
        foreach($plans as $sql) {if ($wpdb->query($sql)===false) {throw new RuntimeException('Cannot create read view: '.$wpdb->last_error);}}
        update_option(self::OPTION,'ready',false);
        return array('ready'=>true,'mode'=>'lab-only');
    }
    public static function register_cli() {
        if (!defined('WP_CLI')||!WP_CLI) {return;}
        WP_CLI::add_command('wpvs direct-lab',function($args,$assoc){
            if (empty($assoc['isolated-copy'])) {WP_CLI::error('Use only on a fresh isolated site; pass --isolated-copy.');}
            try {
                switch($args[0]??'status') {
                    case 'init':WPVS_Storage_Writer::init();$r=array('writer'=>'ready');break;
                    case 'prepare':$r=self::prepare();break;
                    case 'status':$r=array('configured'=>self::compact(),'writer'=>get_option(WPVS_Storage_Writer::OPTION,false),'adapter'=>get_option(self::OPTION,false));break;
                    default:throw new RuntimeException('Use init, prepare, status.');
                }
                WP_CLI::log(wp_json_encode($r,JSON_PRETTY_PRINT));
            } catch(Throwable $e) {WP_CLI::error($e->getMessage());}
        });
    }
}
