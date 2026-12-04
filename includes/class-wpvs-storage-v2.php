<?php
if (!defined('ABSPATH')) {exit;}
/**
 * Isolated storage v2 experiment. Never reads from or switches live reports to v2.
 * Run on a frozen copy of a site's database, not on production.
 */
final class WPVS_Storage_V2 {
    const STATE='wpvs_v2_lab_state';
    private static function table($suffix) {
        global $wpdb;
        if (!preg_match('/^[a-z_]+$/D',$suffix)) {throw new RuntimeException('Invalid table suffix');}
        return $wpdb->prefix.'wpvs_v2_'.$suffix;
    }
    private static function source($kind) {
        if ($kind==='events') {return WPVS_Core::table();}
        if ($kind==='goals') {return WPVS_Goals::table();}
        throw new RuntimeException('Invalid event kind');
    }
    private static function q($sql) {
        global $wpdb;
        $r=$wpdb->query($sql);
        if ($r===false) {throw new RuntimeException('Storage v2 query failed: '.$wpdb->last_error);}
        return $r;
    }
    private static function scalar($sql) {
        global $wpdb;
        $r=$wpdb->get_var($sql);
        if ($wpdb->last_error) {throw new RuntimeException('Storage v2 query failed: '.$wpdb->last_error);}
        return $r;
    }
    private static function rows($sql) {
        global $wpdb;
        $r=$wpdb->get_results($sql,ARRAY_A);
        if ($wpdb->last_error||!is_array($r)) {throw new RuntimeException('Storage v2 query failed: '.$wpdb->last_error);}
        return $r;
    }
    /** Each dictionary represents the exact source tuple, not a guessed identity merge. */
    private static function dictionaries() {
        return array(
            'visitors'=>array('hash'=>'BINARY(32) NOT NULL','portable'=>'VARBINARY(32) NULL'),
            'sessions'=>array('hash'=>'BINARY(32) NOT NULL','portable'=>'VARBINARY(32) NULL'),
            'pages'=>array('post_id'=>'BIGINT UNSIGNED NOT NULL','path'=>'VARBINARY(1020) NOT NULL'),
            'sources'=>array('ref_domain'=>'VARBINARY(760) NOT NULL','utm_source'=>'VARBINARY(320) NOT NULL','utm_medium'=>'VARBINARY(320) NOT NULL','utm_campaign'=>'VARBINARY(480) NOT NULL'),
            'agents'=>array('device'=>'VARBINARY(80) NOT NULL','browser'=>'VARBINARY(120) NOT NULL'),
            'names'=>array('goal_name'=>'VARBINARY(320) NOT NULL')
        );
    }
    private static function maps($kind) {
        $map=array(
            'visitors'=>array('hash'=>'UNHEX(r.visitor_hash)','portable'=>'UNHEX(r.visitor_key)'),
            'sessions'=>array('hash'=>'UNHEX(r.session_hash)','portable'=>'UNHEX(r.session_key)'),
            'pages'=>array('post_id'=>'r.post_id','path'=>'r.path')
        );
        if ($kind==='events') {
            $map['sources']=array('ref_domain'=>'r.ref_domain','utm_source'=>'r.utm_source','utm_medium'=>'r.utm_medium','utm_campaign'=>'r.utm_campaign');
            $map['agents']=array('device'=>'r.device','browser'=>'r.browser');
        } else {
            $map['names']=array('goal_name'=>'r.goal_name');
        }
        return $map;
    }
    /** HEX encodes bytes; a sentinel represents NULL; ':' cannot occur in HEX. */
    public static function digest($exprs) {
        $parts=array();
        foreach($exprs as $expr) {$parts[]="IFNULL(HEX(CAST({$expr} AS BINARY)),'~')";}
        return "UNHEX(SHA2(CONCAT_WS(':',".implode(',',$parts)."),256))";
    }
    /** New tables only. Existing wide schemas remain supported; no ALTER on boot.
     * Wide IDs are retained as an explicit laboratory comparison profile. */
    public static function schema() {
        $wide=defined('WPVS_STORAGE_LAB_WIDE_IDS')&&WPVS_STORAGE_LAB_WIDE_IDS===true;
        $dict_id=$wide?'BIGINT UNSIGNED':'INT UNSIGNED';
        $ddl=array();
        foreach(self::dictionaries() as $name=>$cols) {
            $fields=array();
            foreach($cols as $column=>$definition) {$fields[]="\x60{$column}\x60 {$definition}";}
            $table=self::table($name);
            $ddl[$name]="CREATE TABLE IF NOT EXISTS {$table} (id {$dict_id} NOT NULL AUTO_INCREMENT,digest BINARY(32) NOT NULL,".implode(',',$fields).",PRIMARY KEY(id),UNIQUE KEY digest(digest)".(in_array($name,array('visitors','sessions'),true)?($wide?",KEY hash_portable(`hash`,portable)":",KEY hash_portable(`hash`)"):"").") ENGINE=InnoDB";
        }
        $common="id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,event_uid VARBINARY(32) NULL,created_at DATETIME NOT NULL,local_day DATE NOT NULL,visitor_id {$dict_id} NOT NULL,session_id {$dict_id} NOT NULL,page_id {$dict_id} NOT NULL";
        $keys="PRIMARY KEY(id),UNIQUE KEY event_uid(event_uid),KEY local_day(local_day),KEY session_day(session_id,local_day),KEY visitor_day(visitor_id,local_day)";
        $ddl['events']="CREATE TABLE IF NOT EXISTS ".self::table('events')." ({$common},source_id {$dict_id} NOT NULL,agent_id {$dict_id} NOT NULL,{$keys},KEY page_day(page_id,local_day)) ENGINE=InnoDB";
        $ddl['goals']="CREATE TABLE IF NOT EXISTS ".self::table('goals')." ({$common},name_id {$dict_id} NOT NULL,counter_id BIGINT UNSIGNED NOT NULL,source VARBINARY(48) NOT NULL,{$keys},KEY name_day(name_id,local_day)) ENGINE=InnoDB";
        return $ddl;
    }
    public static function init() {
        if (get_option('wpvs_v2_direct_lab',false)!==false) {throw new RuntimeException('Direct-write laboratory already exists.');}
        if (get_option('wpvs_v2_online_state',false)!==false) {throw new RuntimeException('Online laboratory already exists.');}
        if (get_option(self::STATE,false)!==false) {throw new RuntimeException('Lab already initialized; use status or copy.');}
        // Never reuse an unknown or partially initialized table.
        global $wpdb;
        foreach(self::schema() as $name=>$ddl) {
            $t=self::table($name);
            if (self::scalar($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($t)))!==null) {throw new RuntimeException('Existing lab table: '.$t);}
        }
        $state=array('version'=>1,'tables'=>array());
        foreach(array('events','goals') as $kind) {
            $t=self::source($kind);
            $state['tables'][$kind]=array('cursor'=>0,'max_id'=>(int)self::scalar("SELECT COALESCE(MAX(id),0) FROM {$t}"),'done'=>false);
        }
        foreach(self::schema() as $ddl) {self::q($ddl);}
        if (!add_option(self::STATE,$state,'',false)) {throw new RuntimeException('Unable to persist lab state.');}
        return $state;
    }
    private static function state() {
        if (get_option('wpvs_v2_online_state',false)!==false) {throw new RuntimeException('Frozen-copy commands unavailable in online laboratory.');}
        $state=get_option(self::STATE,false);
        if (!is_array($state)||($state['version']??0)!==1) {throw new RuntimeException('Initialize the lab first.');}
        return $state;
    }
    /** Fail closed on noncanonical hex rather than silently dropping bytes. */
    private static function assert_hashes($source,$range) {
        $checks=array();
        foreach(array('visitor_hash','session_hash') as $col) {$checks[]="(r.{$col} IS NULL OR CAST(r.{$col} AS CHAR CHARACTER SET ascii) COLLATE ascii_bin NOT REGEXP '^[0-9a-f]{64}$')";}
        foreach(array('event_uid','visitor_key','session_key') as $col) {$checks[]="(r.{$col} IS NOT NULL AND r.{$col}<>'' AND CAST(r.{$col} AS CHAR CHARACTER SET ascii) COLLATE ascii_bin NOT REGEXP '^[0-9a-f]{64}$')";}
        if ((int)self::scalar("SELECT COUNT(*) FROM {$source} r WHERE {$range} AND (".implode(' OR ',$checks).")")!==0) {throw new RuntimeException('Noncanonical hash in batch; migration stopped without changing source.');}
    }
    private static function joins($kind,$by_digest=true) {
        $out='';
        foreach(self::maps($kind) as $name=>$map) {
            $alias='d_'.$name;
            // The bounded source range must drive the copy. A dictionary-first
            // plan can repeatedly scan the entire source range (notably MariaDB).
            // Each digest is uniquely indexed, so look up one dictionary tuple.
            $out.=" STRAIGHT_JOIN ".self::table($name)." {$alias} FORCE INDEX (digest) ON {$alias}.digest=".self::digest($map);
        }
        return $out;
    }
    private static function compare_rows($kind,$range,$target_range) {
        $src=self::source($kind);$target=self::table($kind);
        $joins=' LEFT JOIN '.self::table('visitors').' v ON v.id=n.visitor_id LEFT JOIN '.self::table('sessions').' s ON s.id=n.session_id LEFT JOIN '.self::table('pages').' p ON p.id=n.page_id';
        $pairs=array('r.event_uid'=>'LOWER(HEX(n.event_uid))','r.created_at'=>'n.created_at','r.local_day'=>'n.local_day','r.visitor_hash'=>'LOWER(HEX(v.hash))','r.visitor_key'=>'LOWER(HEX(v.portable))','r.session_hash'=>'LOWER(HEX(s.hash))','r.session_key'=>'LOWER(HEX(s.portable))','r.post_id'=>'p.post_id','r.path'=>'p.path');
        $missing=array('n.id IS NULL','v.id IS NULL','s.id IS NULL','p.id IS NULL');
        if ($kind==='events') {
            $joins.=' LEFT JOIN '.self::table('sources').' f ON f.id=n.source_id LEFT JOIN '.self::table('agents').' a ON a.id=n.agent_id';
            foreach(array('ref_domain','utm_source','utm_medium','utm_campaign') as $col) {$pairs['r.'.$col]='f.'.$col;}
            foreach(array('device','browser') as $col) {$pairs['r.'.$col]='a.'.$col;}
            $missing[]='f.id IS NULL';$missing[]='a.id IS NULL';
        } else {
            $joins.=' LEFT JOIN '.self::table('names').' g ON g.id=n.name_id';
            $pairs['r.goal_name']='g.goal_name';$pairs['r.counter_id']='n.counter_id';$pairs['r.source']='n.source';$missing[]='g.id IS NULL';
        }
        foreach($pairs as $left=>$right) {$missing[]="NOT (CAST({$left} AS BINARY) <=> CAST({$right} AS BINARY))";}
        $bad=(int)self::scalar("SELECT COUNT(*) FROM {$src} r LEFT JOIN {$target} n ON n.id=r.id {$joins} WHERE {$range} AND (".implode(' OR ',$missing).")");
        $extra=(int)self::scalar("SELECT COUNT(*) FROM {$target} n LEFT JOIN {$src} r ON r.id=n.id WHERE {$target_range} AND r.id IS NULL");
        return $bad+$extra;
    }
    private static function compare_range($kind,$lo,$hi) {
        return self::compare_rows($kind,"r.id>{$lo} AND r.id<={$hi}","n.id>{$lo} AND n.id<={$hi}");
    }
    private static function populate($kind,$range) {
        $src=self::source($kind);$target=self::table($kind);
        self::assert_hashes($src,$range);
            foreach(self::maps($kind) as $name=>$map) {
                $table=self::table($name);
                $columns=implode(',',array_map(function($x){return "\x60{$x}\x60";},array_keys($map)));
                self::q("INSERT INTO {$table} (digest,{$columns}) SELECT DISTINCT ".self::digest($map).','.implode(',',$map)." FROM {$src} r WHERE {$range} ON DUPLICATE KEY UPDATE digest=VALUES(digest)");
            }
            $columns='id,event_uid,created_at,local_day,visitor_id,session_id,page_id';
            $values='r.id,UNHEX(r.event_uid),r.created_at,r.local_day,d_visitors.id,d_sessions.id,d_pages.id';
            if ($kind==='events') {$columns.=',source_id,agent_id';$values.=',d_sources.id,d_agents.id';}
            else {$columns.=',name_id,counter_id,source';$values.=',d_names.id,r.counter_id,r.source';}
            self::q("INSERT INTO {$target} ({$columns}) SELECT {$values} FROM {$src} r ".self::joins($kind)." WHERE {$range} ON DUPLICATE KEY UPDATE id={$target}.id");
    }
    private static function batch($kind,$lo,$hi) {
        self::q('START TRANSACTION');
        try {
            self::populate($kind,"r.id>{$lo} AND r.id<={$hi}");
            if (self::compare_range($kind,$lo,$hi)!==0) {throw new RuntimeException('Roundtrip mismatch in '.$kind.' '.$lo.'..'.$hi);}
            self::q('COMMIT');
        } catch (Throwable $e) {self::q('ROLLBACK');throw $e;}
    }
    /**
     * Online shadow reconciliation. Caller serializes workers; queue consumption,
     * source locks, shadow changes and dirty dates commit in one transaction.
     * Lock conflicts roll back the entire batch; never acknowledge on failure.
     */
    public static function verify_ids($kind,$ids) {
        if (!$ids||count($ids)>10000) {throw new InvalidArgumentException('Invalid verify batch');}
        foreach($ids as $id) {if (!preg_match('/^[1-9][0-9]{0,19}$/D',(string)$id)) {throw new InvalidArgumentException('Invalid row ID');}}
        $list=implode(',',array_unique($ids));
        $bad=self::compare_rows($kind,"r.id IN ({$list})","n.id IN ({$list})");
        if ($bad) {throw new RuntimeException('Online verification mismatch: '.$bad.' rows');}
    }
    public static function reconcile($kind,$ids,$consume=false) {
        $src=self::source($kind);$target=self::table($kind);
        if (!$ids||count($ids)>10000) {throw new InvalidArgumentException('Invalid reconcile batch');}
        foreach($ids as $id) {if (!preg_match('/^[1-9][0-9]{0,19}$/D',(string)$id)) {throw new InvalidArgumentException('Invalid row ID');}}
        $list=implode(',',array_unique($ids));$range="r.id IN ({$list})";
        $queue=self::table('change_queue');$dirty=self::table('dirty_days');
        self::q('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        self::q('START TRANSACTION');
        try {
            if ($consume) {self::rows("SELECT row_id FROM {$queue} WHERE kind='{$kind}' AND row_id IN ({$list}) ORDER BY row_id FOR UPDATE");}
            self::rows("SELECT id FROM {$src} WHERE id IN ({$list}) ORDER BY id FOR UPDATE");
            // Include both previous and current dates (e.g. imported/edited event date).
            foreach(array($target,$src) as $table) {
                self::q("INSERT INTO {$dirty} (local_day) SELECT DISTINCT local_day FROM {$table} WHERE id IN ({$list}) ON DUPLICATE KEY UPDATE local_day=VALUES(local_day)");
            }
            self::q("DELETE FROM {$target} WHERE id IN ({$list})");
            self::populate($kind,$range);
            if (self::compare_rows($kind,$range,"n.id IN ({$list})")!==0) {throw new RuntimeException('Online shadow roundtrip mismatch');}
            if ($consume) {self::q("DELETE FROM {$queue} WHERE kind='{$kind}' AND row_id IN ({$list})");}
            self::q('COMMIT');
        } catch(Throwable $e) {self::q('ROLLBACK');throw $e;}
        return count(array_unique($ids));
    }
    /** One bounded chunk per invocation; committed chunks can be safely replayed. */
    public static function copy($kind,$limit=2000) {
        $source=self::source($kind);$state=self::state();$part=$state['tables'][$kind];
        if ($part['done']) {return $part;}
        $limit=max(100,min(10000,(int)$limit));$lo=(int)$part['cursor'];$max=(int)$part['max_id'];
        $hi=self::scalar("SELECT MAX(id) FROM (SELECT id FROM {$source} WHERE id>{$lo} AND id<={$max} ORDER BY id LIMIT {$limit}) batch_ids");
        if ($hi!==null) {self::batch($kind,$lo,(int)$hi);$part['cursor']=(int)$hi;}
        if ($hi===null||$part['cursor']>=$max) {$part['done']=true;}
        $state['tables'][$kind]=$part;update_option(self::STATE,$state,false);
        return $part;
    }
    /** Repeat a complete source-to-shadow comparison after all copying. */
    public static function verify($kind,$lo=0,$limit=10000) {
        $source=self::source($kind);$state=self::state();$part=$state['tables'][$kind];
        $max=(int)$part['max_id'];$lo=max(0,(int)$lo);$limit=max(100,min(10000,(int)$limit));
        if (!$part['done']) {throw new RuntimeException('Finish copying before final verification.');}
        if ((int)self::scalar("SELECT COALESCE(MAX(id),0) FROM {$source}")!==$max) {throw new RuntimeException('Source changed since initialization. Freeze the copy and rebuild the lab.');}
        $hi=self::scalar("SELECT MAX(id) FROM (SELECT id FROM {$source} WHERE id>{$lo} AND id<={$max} ORDER BY id LIMIT {$limit}) batch_ids");
        if ($hi===null) {$hi=$max;}
        $hi=(int)$hi;
        $bad=self::compare_range($kind,$lo,$hi);
        if ($bad) {throw new RuntimeException('Verification mismatch: '.$bad.' rows');}
        return array('cursor'=>$hi,'max_id'=>$max,'done'=>$hi>=$max,'mismatches'=>0);
    }
    public static function status() {
        global $wpdb;
        $state=self::state();$sizes=array();
        foreach(self::schema() as $name=>$ddl) {
            $rows=self::rows($wpdb->prepare('SHOW TABLE STATUS LIKE %s',$wpdb->esc_like(self::table($name))));
            if ($rows) {$sizes[$name]=array('data_bytes'=>(int)$rows[0]['Data_length'],'index_bytes'=>(int)$rows[0]['Index_length']);}
        }
        $rollup_sizes=array();
        if (class_exists('WPVS_Storage_Rollups') && get_option(WPVS_Storage_Rollups::OPTION,false)===WPVS_Storage_Rollups::VERSION) {
            foreach(WPVS_Storage_Rollups::schema() as $name=>$ddl) {
                $rows=self::rows($wpdb->prepare('SHOW TABLE STATUS LIKE %s',$wpdb->esc_like(WPVS_Storage_Rollups::table($name))));
                if ($rows) {$rollup_sizes[$name]=array('data_bytes'=>(int)$rows[0]['Data_length'],'index_bytes'=>(int)$rows[0]['Index_length']);}
            }
        }
        return array('state'=>$state,'sizes'=>$sizes,'rollup_sizes'=>$rollup_sizes);
    }
    public static function register_cli() {
        if (!defined('WP_CLI')||!WP_CLI) {return;}
        WP_CLI::add_command('wpvs storage-lab',function($args,$assoc){
            if (empty($assoc['frozen-copy'])) {WP_CLI::error('Run only on an isolated frozen copy. Pass --frozen-copy to confirm.');}
            try {
                $action=$args[0]??'status';
                switch($action) {
                    case 'init':$result=self::init();break;
                    case 'copy':$result=self::copy($args[1]??'',(int)($assoc['limit']??2000));break;
                    case 'verify':$result=self::verify($args[1]??'',(int)($assoc['cursor']??0),(int)($assoc['limit']??10000));break;
                    case 'status':$result=self::status();break;
                    case 'rollup':
                        $result=WPVS_Storage_Rollups::build_range($assoc['from']??'',$assoc['to']??'',(int)($assoc['limit-days']??7));break;
                    case 'benchmark':
                        $from=$assoc['from']??'';$to=$assoc['to']??'';
                        if (!WPVS_Admin::valid_date($from)||!WPVS_Admin::valid_date($to)||$from>$to) {throw new RuntimeException('Pass --from=YYYY-MM-DD and --to=YYYY-MM-DD.');}
                        $result=WPVS_Storage_Reports::benchmark($from,$to,WPVS_Virtual_Goals::all(),WPVS_Funnels::all());break;
                    default:throw new RuntimeException('Use init, copy events|goals, verify events|goals, rollup, benchmark, or status.');
                }
                WP_CLI::log(wp_json_encode($result,JSON_PRETTY_PRINT));
            } catch(Throwable $e) {WP_CLI::error($e->getMessage());}
        });
    }
}
