<?php
if (!defined('ABSPATH')) {exit;}
/**
 * Isolated cutover/rollback experiment. All transitions/reverse operations require
 * externally quiesced writers, including cron, import, admin repair, and old requests.
 * No production switch, no raw table deletion, no automatic finalization.
 */
final class WPVS_Storage_Cutover {
    const OPTION='wpvs_v2_cutover_lab';
    public static function configured() {return defined('WPVS_STORAGE_LAB_CUTOVER')&&WPVS_STORAGE_LAB_CUTOVER===true;}
    private static function state() {return get_option(self::OPTION,array());}
    public static function phase() {return self::state()['phase']??'legacy';}
    private static function table($n) {global $wpdb;return $wpdb->prefix.'wpvs_v2_'.$n;}
    private static function legacy($k) {
        if ($k==='events') {return WPVS_Core::table();}
        if ($k==='goals') {return WPVS_Goals::table();}
        throw new InvalidArgumentException('Invalid kind');
    }
    private static function query($sql,$args=array()) {
        global $wpdb;$r=$wpdb->query($args?$wpdb->prepare($sql,$args):$sql);
        if ($r===false) {throw new RuntimeException('Cutover query failed: '.$wpdb->last_error);}
        return $r;
    }
    private static function rows($sql,$args=array()) {
        global $wpdb;$r=$wpdb->get_results($args?$wpdb->prepare($sql,$args):$sql,ARRAY_A);
        if ($wpdb->last_error||!is_array($r)) {throw new RuntimeException('Cutover query failed: '.$wpdb->last_error);}
        return $r;
    }
    private static function scalar($sql,$args=array()) {
        global $wpdb;$r=$wpdb->get_var($args?$wpdb->prepare($sql,$args):$sql);
        if ($wpdb->last_error) {throw new RuntimeException('Cutover query failed: '.$wpdb->last_error);}
        return $r;
    }
    private static function save($s) {
        update_option(self::OPTION,$s,false);
        if (self::state()!==$s) {throw new RuntimeException('Could not persist cutover state');}
        return $s;
    }
    private static function lock($fn) {
        if (!self::configured()) {throw new RuntimeException('Explicit isolated cutover config required');}
        global $wpdb;
        $name='wpvs_cutover_'.substr(hash('sha256',self::scalar('SELECT DATABASE()').':'.$wpdb->prefix),0,40);
        if ((int)self::scalar('SELECT GET_LOCK(%s,0)',array($name))!==1) {throw new RuntimeException('Cutover worker busy');}
        try {
            if (function_exists('wp_cache_delete')) {wp_cache_delete(self::OPTION,'options');}
            return $fn();
        } finally {self::scalar('SELECT RELEASE_LOCK(%s)',array($name));}
    }
    private static function require_stopped($stopped) {
        if (!$stopped) {throw new RuntimeException('Stop all writers externally for this operation.');}
    }
    private static function forward_empty() {
        if ((int)self::scalar('SELECT EXISTS(SELECT 1 FROM '.self::table('change_queue').')')) {throw new RuntimeException('Unexpected legacy changes; stop and investigate divergence.');}
    }
    private static function reverse_empty() {
        if ((int)self::scalar('SELECT EXISTS(SELECT 1 FROM '.self::table('reverse_queue').')')) {throw new RuntimeException('Reverse changes pending.');}
    }
    private static function triggers() {
        $out=array();$q=self::table('reverse_queue');
        foreach(array('events','goals') as $k) {
            $t=self::table($k);
            foreach(array('INSERT','UPDATE','DELETE') as $event) {
                $name='wpvs_rev_'.substr(hash('sha256',$t),0,24).'_'.strtolower($event);
                $new="INSERT INTO {$q} (kind,row_id) VALUES ('{$k}',NEW.id) ON DUPLICATE KEY UPDATE row_id=VALUES(row_id)";
                $old="INSERT INTO {$q} (kind,row_id) VALUES ('{$k}',OLD.id) ON DUPLICATE KEY UPDATE row_id=VALUES(row_id)";
                $body=$event==='INSERT'?$new:($event==='DELETE'?$old:"BEGIN IF OLD.id<>NEW.id THEN {$old}; END IF; {$new}; END");
                $out[$name]=array('table'=>$t,'event'=>$event,'sql'=>"CREATE TRIGGER {$name} AFTER {$event} ON {$t} FOR EACH ROW {$body}");
            }
        }
        return $out;
    }
    private static function assert_capture() {
        // Also checks all six forward triggers and that forward processing is paused.
        $s=WPVS_Storage_Online::status();
        if (empty($s['paused'])) {throw new RuntimeException('Forward migration must stay paused');}
        foreach(self::triggers() as $name=>$spec) {
            if ((int)self::scalar("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME=%s AND EVENT_OBJECT_TABLE=%s AND EVENT_MANIPULATION=%s AND ACTION_TIMING='AFTER'",array($name,$spec['table'],$spec['event']))!==1) {
                throw new RuntimeException('Reverse capture trigger missing');
            }
        }
    }
    /** Route-level guard. A configured transition never silently falls back to legacy. */
    public static function assert_writable() {
        $phase=self::phase();
        if (!$phase||$phase==='legacy'||$phase==='rolled_back') {return;}
        if (!self::configured()||!in_array($phase,array('compact','retired','compact_final'),true)) {throw new RuntimeException('Cutover lab transition blocks writes');}
    }
    public static function activate($stopped=false) {
        self::require_stopped($stopped);
        return self::lock(function(){
            if (self::phase()!=='legacy'||WPVS_Storage_Adapter::compact()) {throw new RuntimeException('Unexpected cutover state');}
            $s=WPVS_Storage_Online::status();
            if (empty($s['paused'])||empty($s['verification']['events']['done'])||empty($s['verification']['goals']['done'])) {throw new RuntimeException('Pause and fully verify both stores first');}
            self::forward_empty();
            if (get_option(WPVS_Storage_Writer::OPTION,false)!==false||get_option(WPVS_Storage_Adapter::OPTION,false)!==false) {throw new RuntimeException('Existing direct lab state');}
            self::save(array('phase'=>'preparing','verification'=>array()));
            // DDL is not atomic. A partial failure remains blocked for manual clone recovery.
            $q=self::table('reverse_queue');$links=self::table('identity_links');
            self::query("CREATE TABLE {$q} (kind VARBINARY(8) NOT NULL,row_id BIGINT UNSIGNED NOT NULL,PRIMARY KEY(kind,row_id)) ENGINE=InnoDB");
            self::query("CREATE TABLE {$links} (kind VARBINARY(8) NOT NULL,legacy_hash BINARY(32) NOT NULL,portable BINARY(32) NOT NULL,PRIMARY KEY(kind,legacy_hash)) ENGINE=InnoDB");
            foreach(self::triggers() as $spec) {self::query($spec['sql']);}
            self::assert_capture();
            if (!add_option(WPVS_Storage_Writer::OPTION,'ready','',false)) {throw new RuntimeException('Cannot enable writer');}
            WPVS_Storage_Adapter::prepare(true);
            self::forward_empty();self::reverse_empty();
            return self::save(array('phase'=>'compact','verification'=>array(),'activated_at'=>gmdate('c')));
        });
    }
    public static function begin_rollback($stopped=false) {
        self::require_stopped($stopped);
        return self::lock(function(){
            if (self::phase()!=='compact') {throw new RuntimeException('Compact phase required');}
            self::assert_capture();self::forward_empty();
            if ((int)self::scalar('SELECT EXISTS(SELECT 1 FROM '.self::table('identity_links').')')) {throw new RuntimeException('Drain deferred identity links before rollback');}
            $s=self::state();$s['phase']='rolling_back';$s['verification']=array();
            return self::save($s);
        });
    }
    /** Reverse journal replays final row state, including deletion, under a transaction.
     * The old forward triggers enqueue our own replay; remove only those IDs atomically.
     * Writers MUST remain stopped during all reverse work and verification. */
    public static function drain($k,$limit=250,$stopped=false) {
        self::require_stopped($stopped);
        return self::lock(function()use($k,$limit){
            $legacy=self::legacy($k);$view=self::table('read_'.$k);$target=self::table($k);
            if (self::phase()!=='rolling_back') {throw new RuntimeException('Rollback phase required');}
            self::assert_capture();self::forward_empty();
            $q=self::table('reverse_queue');$forward=self::table('change_queue');$limit=max(1,min(1000,(int)$limit));
            self::query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');self::query('START TRANSACTION');
            try {
                $ids=array_column(self::rows("SELECT row_id FROM {$q} WHERE kind=%s ORDER BY row_id LIMIT {$limit} FOR UPDATE",array($k)),'row_id');
                if ($ids) {
                    foreach($ids as $id) {if (!preg_match('/^[1-9][0-9]{0,19}$/D',(string)$id)) {throw new RuntimeException('Invalid row ID');}}
                    $list=implode(',',$ids);
                    self::rows("SELECT id FROM {$target} WHERE id IN ({$list}) ORDER BY id FOR UPDATE");
                    $cols='id,event_uid,created_at,local_day,visitor_hash,session_hash,visitor_key,session_key,post_id,path';
                    $cols.=$k==='events'?',ref_domain,utm_source,utm_medium,utm_campaign,device,browser':',goal_name,counter_id,source';
                    self::query("DELETE FROM {$legacy} WHERE id IN ({$list})");
                    self::query("INSERT INTO {$legacy} ({$cols}) SELECT {$cols} FROM {$view} WHERE id IN ({$list})");
                    WPVS_Storage_V2::verify_ids($k,$ids);
                    self::query("DELETE FROM {$forward} WHERE kind=%s AND row_id IN ({$list})",array($k));
                    self::query("DELETE FROM {$q} WHERE kind=%s AND row_id IN ({$list})",array($k));
                }
                self::forward_empty();self::query('COMMIT');
            } catch(Throwable $e) {self::query('ROLLBACK');throw $e;}
            $s=self::state();$s['verification']=array();self::save($s);
            return array('processed'=>count($ids),'pending'=>(int)self::scalar("SELECT COUNT(*) FROM {$q} WHERE kind=%s",array($k)));
        });
    }
    public static function verify_next($k,$limit=1000,$stopped=false) {
        self::require_stopped($stopped);
        return self::lock(function()use($k,$limit){
            self::legacy($k);
            if (self::phase()!=='rolling_back') {throw new RuntimeException('Rollback phase required');}
            self::assert_capture();self::forward_empty();self::reverse_empty();
            $s=self::state();$prev=$s['verification'][$k]??array();
            if (!empty($prev['done'])) {return $prev;}
            try {
                $v=WPVS_Storage_Online::verify($k,$prev['cursor']??'0',$limit);
                self::reverse_empty();
            } catch(Throwable $e) {$s['verification']=array();self::save($s);throw $e;}
            $v['checked_total']=(int)($prev['checked_total']??0)+$v['checked'];
            $s['verification'][$k]=$v;self::save($s);return $v;
        });
    }
    public static function finish_rollback($stopped=false) {
        self::require_stopped($stopped);
        return self::lock(function(){
            if (self::phase()!=='rolling_back') {throw new RuntimeException('Rollback phase required');}
            $s=self::state();self::assert_capture();self::forward_empty();self::reverse_empty();
            if (empty($s['verification']['events']['done'])||empty($s['verification']['goals']['done'])) {throw new RuntimeException('Complete reverse verification first');}
            // Keep capture/queues for forensic inspection, leave forward worker paused.
            // No DDL during the final routing change; all writers still externally stopped.
            $s['phase']='rolled_back';$s['rolled_back_at']=gmdate('c');return self::save($s);
        });
    }
    /** Retire an exactly synchronized legacy snapshot without deleting it.
     * Requires the same complete reverse verification as rollback. All writers
     * must stay stopped. Empty legacy schemas preserve text metadata for reports. */
    public static function retire_verified($stopped=false,$confirmed=false) {
        self::require_stopped($stopped);
        if (!$confirmed) {throw new RuntimeException('Confirm ending the live rollback window');}
        return self::lock(function(){
            if (self::phase()!=='rolling_back') {throw new RuntimeException('Complete reverse synchronization and verification first');}
            $s=self::state();self::assert_capture();self::forward_empty();self::reverse_empty();
            if (empty($s['verification']['events']['done'])||empty($s['verification']['goals']['done'])) {throw new RuntimeException('Complete both full verifications');}
            global $wpdb;$renames=array();$retired=array();
            foreach(array('events','goals') as $k) {
                $legacy=self::legacy($k);$empty=self::table('empty_'.$k);$backup=self::table('retired_'.$k);
                foreach(array($empty,$backup) as $t) {
                    if (self::scalar('SHOW TABLES LIKE %s',array($wpdb->esc_like($t)))!==null) {throw new RuntimeException('Retirement table already exists');}
                }
                $retired[$k]=$backup;
                $renames[]="{$legacy} TO {$backup}";$renames[]="{$empty} TO {$legacy}";
            }
            $s['phase']='retiring';$s['retired_tables']=$retired;self::save($s);
            // On DDL failure stay fail-closed. No source table is deleted here.
            foreach(array('events','goals') as $k) {self::query('CREATE TABLE '.self::table('empty_'.$k).' LIKE '.self::legacy($k));}
            self::query('RENAME TABLE '.implode(', ',$renames));
            foreach(array('events','goals') as $k) {
                $legacy=self::legacy($k);$view=self::table('read_'.$k);$backup=$retired[$k];
                if ((int)self::scalar("SELECT COUNT(*) FROM {$legacy}")!==0||
                    (string)self::scalar("SELECT COUNT(*) FROM {$view}")!==(string)self::scalar("SELECT COUNT(*) FROM {$backup}")) {throw new RuntimeException('Retirement postcondition failed');}
            }
            // The forward triggers remain attached to retired snapshot tables.
            // Reverse capture is no longer needed; the snapshot is now point-in-time.
            foreach(self::triggers() as $name=>$spec) {self::query("DROP TRIGGER {$name}");}
            $s['phase']='retired';$s['retired_at']=gmdate('c');
            return self::save($s);
        });
    }
    /** Explicit final release of retired snapshot only, not active facts.
     * The operator must independently verify a restorable backup of the snapshot
     * AND current compact store. This is not a backup-validation service. */
    public static function release_retired($stopped=false,$backup_confirmed=false) {
        self::require_stopped($stopped);
        if (!$backup_confirmed) {throw new RuntimeException('Confirm independently verified backups of current compact store and retired snapshot');}
        return self::lock(function(){
            if (self::phase()!=='retired') {throw new RuntimeException('Retired phase required');}
            $s=self::state();self::forward_empty();self::reverse_empty();
            $tables=array();$bytes=0;global $wpdb;
            foreach(array('events','goals') as $k) {
                $legacy=self::legacy($k);$retired=self::table('retired_'.$k);
                if (($s['retired_tables'][$k]??'')!==$retired||(int)self::scalar("SELECT COUNT(*) FROM {$legacy}")!==0) {throw new RuntimeException('Unexpected retired schema state');}
                $row=self::rows('SHOW TABLE STATUS LIKE %s',array($wpdb->esc_like($retired)));
                if (count($row)!==1) {throw new RuntimeException('Retired table missing');}
                $bytes+=(int)$row[0]['Data_length']+(int)$row[0]['Index_length'];$tables[]=$retired;
            }
            // Retiring is irreversible after this operation. Never drop active or
            // metadata-only tables. Queues remain small diagnostic tables.
            $s['phase']='releasing';self::save($s);
            self::query('DROP TABLE '.implode(', ',$tables));
            $s['phase']='compact_final';$s['released_at']=gmdate('c');$s['retired_estimated_bytes']=$bytes;
            $s['release_note']='Table metadata estimate, not guaranteed filesystem space reclaimed.';
            return self::save($s);
        });
    }
    public static function status() {
        $s=self::state();$s['phase']=self::phase();
        if (in_array($s['phase'],array('compact','rolling_back','rolled_back'),true)) {
            foreach(array('events','goals') as $k) {$s['pending'][$k]=(int)self::scalar('SELECT COUNT(*) FROM '.self::table('reverse_queue').' WHERE kind=%s',array($k));}
        }
        return $s;
    }
    public static function register_cli() {
        if (!defined('WP_CLI')||!WP_CLI) {return;}
        WP_CLI::add_command('wpvs cutover-lab',function($args,$assoc){
            if (empty($assoc['isolated-copy'])) {WP_CLI::error('Isolated test clone only');}
            try {
                $stop=!empty($assoc['writers-stopped']);$k=$args[1]??'';$limit=(int)($assoc['limit']??250);
                switch($args[0]??'status') {
                    case 'activate':$r=self::activate($stop);break;
                    case 'begin-rollback':$r=self::begin_rollback($stop);break;
                    case 'drain':$r=self::drain($k,$limit,$stop);break;
                    case 'verify':$r=self::verify_next($k,$limit,$stop);break;
                    case 'finish-rollback':$r=self::finish_rollback($stop);break;
                    case 'retire':$r=self::retire_verified($stop,!empty($assoc['end-rollback-window']));break;
                    case 'release-retired':$r=self::release_retired($stop,!empty($assoc['backups-verified']));break;
                    case 'status':$r=self::status();break;
                    default:throw new RuntimeException('Unknown command');
                }
                WP_CLI::log(wp_json_encode($r,JSON_PRETTY_PRINT));
            } catch(Throwable $e) {WP_CLI::error($e->getMessage());}
        });
    }
}
