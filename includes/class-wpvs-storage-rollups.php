<?php
if (!defined('ABSPATH')) {exit;}
/**
 * Rebuildable daily facts for the frozen-clone storage laboratory.
 * Each date is transactionally replaced; day_summary is the coverage marker.
 * No live hooks, no changes to legacy retention, no deletion of raw events.
 */
final class WPVS_Storage_Rollups {
    const OPTION='wpvs_v2_rollups_version';
    const VERSION='1';
    public static function table($suffix) {
        global $wpdb;
        if (!in_array($suffix,array('day_summary','day_sessions','day_goals','day_sources','day_agents','events','goals','visitors','sessions','names','sources','agents','change_queue','dirty_days'),true)) {throw new InvalidArgumentException('Invalid rollup table');}
        return $wpdb->prefix.'wpvs_v2_'.$suffix;
    }
    private static function query($sql,$args=array()) {
        global $wpdb;
        $r=$wpdb->query($args?$wpdb->prepare($sql,$args):$sql);
        if ($r===false) {throw new RuntimeException('Rollup query failed: '.$wpdb->last_error);}
        return $r;
    }
    private static function scalar($sql,$args=array()) {
        global $wpdb;
        $r=$wpdb->get_var($args?$wpdb->prepare($sql,$args):$sql);
        if ($wpdb->last_error) {throw new RuntimeException('Rollup query failed: '.$wpdb->last_error);}
        return $r;
    }
    private static function assert_copy($online=false,$direct=false) {
        if ($direct) {
            if ($online||!WPVS_Storage_Adapter::compact()) {throw new RuntimeException('Direct rollups require explicit compact lab mode');}
            WPVS_Storage_Adapter::assert_ready();return;
        }
        if ($online) {
            $state=get_option('wpvs_v2_online_state',array());
            if (($state['phase']??'')!=='capturing') {throw new RuntimeException('Online laboratory not active');}
        } else {
            if (get_option('wpvs_v2_online_state',false)!==false) {throw new RuntimeException('Use the serialized online rollup worker.');}
            $state=get_option(WPVS_Storage_V2::STATE,array());
        }
        foreach(array('events','goals') as $kind) {
            if (empty($state['tables'][$kind]['done'])) {throw new RuntimeException('Complete the frozen-copy migration and verification first.');}
        }
    }
    public static function schema($dict_id='BIGINT UNSIGNED') {
        if (!in_array($dict_id,array('INT UNSIGNED','BIGINT UNSIGNED'),true)) {throw new InvalidArgumentException('Invalid dictionary ID type');}
        $summary=self::table('day_summary');$sessions=self::table('day_sessions');
        $out=array(
            'day_summary'=>"CREATE TABLE IF NOT EXISTS {$summary} (local_day DATE NOT NULL,views BIGINT UNSIGNED NOT NULL,visitors BIGINT UNSIGNED NOT NULL,sessions BIGINT UNSIGNED NOT NULL,PRIMARY KEY(local_day)) ENGINE=InnoDB",
            'day_sessions'=>"CREATE TABLE IF NOT EXISTS {$sessions} (local_day DATE NOT NULL,identity_key VARBINARY(32) NOT NULL,first_created DATETIME NOT NULL,first_id BIGINT UNSIGNED NOT NULL,PRIMARY KEY(local_day,identity_key)) ENGINE=InnoDB"
        );
        foreach(array('day_goals'=>'name_id','day_sources'=>'source_id','day_agents'=>'agent_id') as $name=>$key) {
            $t=self::table($name);
            $out[$name]="CREATE TABLE IF NOT EXISTS {$t} (local_day DATE NOT NULL,{$key} {$dict_id} NOT NULL,hits BIGINT UNSIGNED NOT NULL,PRIMARY KEY(local_day,{$key})) ENGINE=InnoDB";
        }
        return $out;
    }
    public static function install($online=false,$direct=false) {
        self::assert_copy($online,$direct);
        $version=get_option(self::OPTION,false);
        if ($version!==false && $version!==self::VERSION) {throw new RuntimeException('Unsupported rollup version');}
        // Match physical dictionary type rather than a mutable config constant.
        // Old wide stores must not be narrowed implicitly.
        $dict_id='BIGINT UNSIGNED';$types=array();
        foreach(array('names','sources','agents') as $name) {
            $type=self::scalar("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND COLUMN_NAME='id'",array(self::table($name)));
            if (!in_array($type,array('int','bigint'),true)) {throw new RuntimeException('Unexpected dictionary schema');}
            $types[]=$type;
        }
        if (!in_array('bigint',$types,true)) {$dict_id='INT UNSIGNED';}
        foreach(self::schema($dict_id) as $ddl) {self::query($ddl);}
        if ($version!==self::VERSION) {update_option(self::OPTION,self::VERSION,false);}
    }
    private static function date($date) {
        if (!is_string($date)||!preg_match('/^\d{4}-\d\d-\d\d$/D',$date)) {throw new InvalidArgumentException('Invalid day');}
        $d=DateTimeImmutable::createFromFormat('!Y-m-d',$date,new DateTimeZone('UTC'));
        if (!$d||$d->format('Y-m-d')!==$date) {throw new InvalidArgumentException('Invalid day');}
        return $d;
    }
    public static function build_day($day,$online=false,$direct=false) {
        self::date($day);self::assert_copy($online,$direct);
        if (get_option(self::OPTION,false)!==self::VERSION) {throw new RuntimeException('Initialize rollups first.');}
        $events=self::table('events');$goals=self::table('goals');$v=self::table('visitors');$s=self::table('sessions');
        $summary=self::table('day_summary');$sessions=self::table('day_sessions');
        // For direct writes, serialize marker acknowledgment with concurrent fact mutations.
        // Lock conflicts are retried by a subsequent worker tick, never acknowledged early.
        if ($direct) {self::query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');}
        self::query('START TRANSACTION');
        try {
            if ($direct) {
                $marker=self::scalar('SELECT local_day FROM '.self::table('dirty_days').' WHERE local_day=%s FOR UPDATE',array($day));
                if ($marker===null) {self::query('COMMIT');return array('day'=>$day,'built'=>false);}
            }
            foreach(array_keys(self::schema()) as $name) {self::query('DELETE FROM '.self::table($name).' WHERE local_day=%s',array($day));}
            foreach(array('day_goals'=>array($goals,'name_id'),'day_sources'=>array($events,'source_id'),'day_agents'=>array($events,'agent_id')) as $name=>$spec) {
                list($source,$key)=$spec;$target=self::table($name);
                self::query("INSERT INTO {$target} (local_day,{$key},hits) SELECT local_day,{$key},COUNT(*) FROM {$source} WHERE local_day=%s GROUP BY local_day,{$key}",array($day));
            }
            // Legacy first-touch report treats an empty portable key as its own identity.
            $first="SELECT COALESCE(s.portable,s.hash) identity_key,CAST(RIGHT(MIN(CONCAT(e.created_at,LPAD(e.id,20,'0'))),20) AS UNSIGNED) first_id FROM {$events} e JOIN {$s} s ON s.id=e.session_id WHERE e.local_day=%s GROUP BY COALESCE(s.portable,s.hash)";
            self::query("INSERT INTO {$sessions} (local_day,identity_key,first_created,first_id) SELECT e.local_day,f.identity_key,e.created_at,e.id FROM ({$first}) f JOIN {$events} e ON e.id=f.first_id",array($day));
            // A marker is written even when a day has zero events.
            self::query("INSERT INTO {$summary} (local_day,views,visitors,sessions) SELECT %s,COUNT(*),COUNT(DISTINCT COALESCE(v.portable,v.hash)),COUNT(DISTINCT COALESCE(s.portable,s.hash)) FROM {$events} e JOIN {$v} v ON v.id=e.visitor_id JOIN {$s} s ON s.id=e.session_id WHERE e.local_day=%s",array($day,$day));
            if ($online||$direct) {self::query('DELETE FROM '.self::table('dirty_days').' WHERE local_day=%s',array($day));}
            self::query('COMMIT');
        } catch(Throwable $e) {self::query('ROLLBACK');throw $e;}
        return array('day'=>$day,'built'=>true);
    }
    public static function ready($from,$to) {
        if (get_option(self::OPTION,false)!==self::VERSION) {return false;}
        $a=self::date($from);$b=self::date($to);
        if ($a>$b) {return false;}
        $online=get_option('wpvs_v2_online_state',false);
        if (class_exists('WPVS_Storage_Adapter')&&WPVS_Storage_Adapter::compact()) {
            WPVS_Storage_Adapter::assert_ready();
            if ((int)self::scalar('SELECT EXISTS(SELECT 1 FROM '.self::table('dirty_days').' WHERE local_day BETWEEN %s AND %s)',array($from,$to))) {return false;}
        }
        if ($online!==false && !(class_exists('WPVS_Storage_Adapter')&&WPVS_Storage_Adapter::compact())) {
            if (($online['phase']??'')!=='capturing'||empty($online['tables']['events']['done'])||empty($online['tables']['goals']['done'])) {return false;}
            // Conservative global queue guard: queued rows may affect a date not yet marked dirty.
            if ((int)self::scalar('SELECT EXISTS(SELECT 1 FROM '.self::table('change_queue').')')) {return false;}
            if ((int)self::scalar('SELECT EXISTS(SELECT 1 FROM '.self::table('dirty_days').' WHERE local_day BETWEEN %s AND %s)',array($from,$to))) {return false;}
        }
        $count=(int)self::scalar('SELECT COUNT(*) FROM '.self::table('day_summary').' WHERE local_day BETWEEN %s AND %s',array($from,$to));
        if ($count===$a->diff($b)->days+1) {return true;}
        // Unmaterialized dates with no facts contribute exactly zero. Do not
        // discard all prepared days merely because the range starts before
        // tracking began. Check BOTH kinds, including goal-only dates.
        // Called inside the adapter read snapshot (or on a frozen copy).
        $summary=self::table('day_summary');
        foreach(array('events','goals') as $kind) {
            $facts=self::table($kind);
            $missing=self::scalar("SELECT EXISTS(SELECT 1 FROM (SELECT DISTINCT local_day FROM {$facts} WHERE local_day BETWEEN %s AND %s) d LEFT JOIN {$summary} r ON r.local_day=d.local_day WHERE r.local_day IS NULL)",array($from,$to));
            if ((int)$missing) {return false;}
        }
        return true;
    }
    /** Bounded explicit date range, not a background task. Repeat with next_from. */
    public static function build_range($from,$to,$limit=7) {
        $a=self::date($from);$b=self::date($to);
        if ($a>$b) {throw new InvalidArgumentException('Invalid date range');}
        self::install();
        $limit=max(1,min(31,(int)$limit));$days=array();
        for($i=0;$i<$limit&&$a<=$b;$i++,$a=$a->modify('+1 day')) {$days[]=self::build_day($a->format('Y-m-d'))['day'];}
        return array('built_days'=>$days,'done'=>$a>$b,'next_from'=>$a>$b?null:$a->format('Y-m-d'));
    }
}
