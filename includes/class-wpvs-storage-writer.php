<?php
if (!defined('ABSPATH')) {exit;}
/**
 * Isolated direct-write laboratory. No production hooks or cutover.
 * All writes use the compact tables; existing migration dictionaries use the same digest.
 */
final class WPVS_Storage_Retryable_Error extends RuntimeException {}
final class WPVS_Storage_Writer {
    const MAX_ATTEMPTS=4;
    private static $retries=0;
    public static function retry_count() {return self::$retries;}
    private static function db_error($message) {
        // wpdb exposes last_error, not a portable numeric driver errno.
        // Match only the standard InnoDB lock errors; unknown/localized messages fail closed.
        if (preg_match('/^(Deadlock found when trying to get lock|Lock wait timeout exceeded)(?:;|$)/i',(string)$message)) {
            return new WPVS_Storage_Retryable_Error('Compact transaction lock conflict');
        }
        return new RuntimeException('Compact database operation failed: '.$message);
    }
    const OPTION='wpvs_v2_direct_lab';
    private static function table($name) {
        global $wpdb;
        return $wpdb->prefix.'wpvs_v2_'.$name;
    }
    private static function query($sql,$args=array()) {
        global $wpdb;
        $r=$wpdb->query($args?$wpdb->prepare($sql,$args):$sql);
        if ($r===false) {throw self::db_error($wpdb->last_error);}
        return $r;
    }
    private static function rows($sql,$args=array()) {
        global $wpdb;
        $r=$wpdb->get_results($args?$wpdb->prepare($sql,$args):$sql,ARRAY_A);
        if ($wpdb->last_error||!is_array($r)) {throw self::db_error($wpdb->last_error);}
        return $r;
    }
    private static function active() {
        if (get_option(self::OPTION,false)!=='ready') {throw new RuntimeException('Direct-write laboratory is not initialized.');}
    }
    private static function kind($kind) {
        if (!in_array($kind,array('events','goals'),true)) {throw new InvalidArgumentException('Invalid event kind');}
        return self::table($kind);
    }
    public static function init() {
        if (get_option(self::OPTION,false)!==false||get_option(WPVS_Storage_V2::STATE,false)!==false||get_option('wpvs_v2_online_state',false)!==false||get_option('wpvs_v2_rollups_version',false)!==false) {
            throw new RuntimeException('Use a clean isolated clone with no v2 state.');
        }
        global $wpdb;
        $ddl=WPVS_Storage_V2::schema();
        $dirty=self::table('dirty_days');$links=self::table('identity_links');
        $ddl['dirty_days']="CREATE TABLE {$dirty} (local_day DATE NOT NULL,PRIMARY KEY(local_day)) ENGINE=InnoDB";
        $ddl['identity_links']="CREATE TABLE {$links} (kind VARBINARY(8) NOT NULL,legacy_hash BINARY(32) NOT NULL,portable BINARY(32) NOT NULL,PRIMARY KEY(kind,legacy_hash)) ENGINE=InnoDB";
        foreach($ddl as $name=>$sql) {
            if (self::rows('SHOW TABLES LIKE %s',array($wpdb->esc_like(self::table($name))))) {throw new RuntimeException('Existing v2 table: '.$name);}
        }
        if (!add_option(self::OPTION,'initializing','',false)) {throw new RuntimeException('Unable to persist initialization');}
        foreach($ddl as $sql) {self::query($sql);}
        update_option(self::OPTION,'ready',false);
    }
    private static function transaction($fn) {
        for ($attempt=1;$attempt<=self::MAX_ATTEMPTS;$attempt++) {
            // Narrow gap-lock contention during dictionary lookup and identity work.
            self::query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            self::query('START TRANSACTION');
            try {$result=$fn();}
            catch(Throwable $e) {
                // InnoDB may already have rolled back a deadlock victim, but a lock
                // timeout can leave the transaction open. Always explicitly roll back.
                self::query('ROLLBACK');
                if (!($e instanceof WPVS_Storage_Retryable_Error)||$attempt===self::MAX_ATTEMPTS) {throw $e;}
                self::$retries++;
                usleep(random_int(5000,15000)*$attempt);
                continue;
            }
            // Never automatically replay after an ambiguous COMMIT outcome.
            try {self::query('COMMIT');}
            catch(Throwable $e) {
                try {self::query('ROLLBACK');}catch(Throwable $ignored){}
                throw new RuntimeException('Compact commit outcome not confirmed; reconcile by stable event UID',0,$e);
            }
            return $result;
        }
        throw new LogicException('Unreachable transaction state');
    }
    private static function hex($value,$optional=false) {
        if ($optional&&($value===null||$value==='')) {return $value;}
        if (!is_string($value)||!preg_match('/^[a-f0-9]{64}$/D',$value)) {throw new InvalidArgumentException('Invalid SHA256 identity');}
        return hex2bin($value);
    }
    private static function uint($value) {
        if (!is_int($value)&&!is_string($value)) {throw new InvalidArgumentException('Invalid integer');}
        $v=(string)$value;
        if (!preg_match('/^(0|[1-9][0-9]{0,19})$/D',$v)||strlen($v)===20&&strcmp($v,'18446744073709551615')>0) {throw new InvalidArgumentException('Invalid unsigned integer');}
        return $v;
    }
    private static function str($v,$max) {
        if (!is_string($v)||!preg_match('//u',$v)||preg_match_all('/./us',$v)>$max||strpos($v,"\0")!==false) {throw new InvalidArgumentException('Invalid text field');}
        return $v;
    }
    private static function date($v,$format) {
        if (!is_string($v)) {throw new InvalidArgumentException('Invalid date');}
        $d=DateTimeImmutable::createFromFormat('!'.$format,$v,new DateTimeZone('UTC'));
        if (!$d||$d->format($format)!==$v) {throw new InvalidArgumentException('Invalid date');}
        return $v;
    }
    private static function required($r,$field) {
        if (!array_key_exists($field,$r)) {throw new InvalidArgumentException('Missing field: '.$field);}
        return $r[$field];
    }
    /** Digest encoding matches WPVS_Storage_V2::digest: uppercase HEX of exact
     * bytes, NULL sentinel, colon delimiter. Numeric dictionary fields use decimal text.
     */
    public static function digest($values) {
        return hash('sha256',implode(':',array_map(function($v){return $v===null?'~':strtoupper(bin2hex((string)$v));},$values)));
    }
    private static function dictionary($name,$values) {
        $table=self::table($name);$digest=self::digest($values);
        $cols=array();$exprs=array();$args=array($digest);$checks=array('id');
        foreach($values as $key=>$v) {
            $cols[]="\x60{$key}\x60";$checks[]="HEX(CAST(\x60{$key}\x60 AS BINARY)) AS \x60{$key}\x60";
            if ($v===null) {$exprs[]='NULL';}
            elseif ($key==='post_id') {$exprs[]='CAST(%s AS UNSIGNED)';$args[]=$v;}
            else {$exprs[]='UNHEX(%s)';$args[]=bin2hex($v);}
        }
        $select='SELECT '.implode(',',$checks)." FROM {$table} WHERE digest=UNHEX(%s)";
        // Common path: reuse dictionary row without a no-op UPDATE.
        $rows=self::rows($select,array($digest));
        if (!$rows) {
            self::query("INSERT INTO {$table} (digest,".implode(',',$cols).') VALUES (UNHEX(%s),'.implode(',',$exprs).') ON DUPLICATE KEY UPDATE id=id',$args);
            $rows=self::rows($select.' FOR UPDATE',array($digest));
        }
        if (count($rows)!==1) {throw new RuntimeException('Dictionary lookup failed');}
        foreach($values as $k=>$v) {
            if ($rows[0][$k]!==($v===null?null:strtoupper(bin2hex((string)$v)))) {throw new RuntimeException('Dictionary digest mismatch');}
        }
        return self::uint($rows[0]['id']);
    }
    private static function dirty($day) {
        self::query('INSERT INTO '.self::table('dirty_days').' (local_day) VALUES (%s) ON DUPLICATE KEY UPDATE local_day=VALUES(local_day)',array($day));
    }
    /** Queue only if unresolved identities actually exist in the dictionary.
     * An imported legacy row is not linked until a subsequent live identity request.
     * No event-table UPDATE is performed on the hot path.
     */
    private static function queue_link($kind,$hash,$portable) {
        if ($portable===null||$portable==='') {return;}
        $table=self::table($kind);$queue=self::table('identity_links');
        $fk=$kind==='visitors'?'visitor_id':'session_id';
        $events=self::table('events');$goals=self::table('goals');
        // Orphan dictionary tuples remain until GC. Do not repeatedly queue them.
        $rows=self::rows("SELECT d.id FROM {$table} d WHERE d.`hash`=UNHEX(%s) AND (d.portable IS NULL OR d.portable='') AND (EXISTS(SELECT 1 FROM {$events} e WHERE e.{$fk}=d.id) OR EXISTS(SELECT 1 FROM {$goals} g WHERE g.{$fk}=d.id)) LIMIT 1",array(bin2hex($hash)));
        if ($rows) {
            self::query("INSERT INTO {$queue} (kind,legacy_hash,portable) VALUES (%s,UNHEX(%s),UNHEX(%s)) ON DUPLICATE KEY UPDATE legacy_hash=VALUES(legacy_hash)",array($kind,bin2hex($hash),bin2hex($portable)));
        }
    }
    /** The caller supplies already privacy-checked / import-normalized event fields.
     * A unique event UID makes retries and repeated imports idempotent.
     * Return 1 inserted, 0 duplicate. Original row remains unchanged on duplicate.
     */
    public static function validate_record($kind,$r) {
        self::kind($kind);
        if (!is_array($r)) {throw new InvalidArgumentException('Invalid record');}
        $uid=self::hex(self::required($r,'event_uid'));
        $vh=self::hex(self::required($r,'visitor_hash'));$sh=self::hex(self::required($r,'session_hash'));
        $vk=self::hex(self::required($r,'visitor_key'),true);$sk=self::hex(self::required($r,'session_key'),true);
        $day=self::date(self::required($r,'local_day'),'Y-m-d');$created=self::date(self::required($r,'created_at'),'Y-m-d H:i:s');
        $page=array('post_id'=>self::uint(self::required($r,'post_id')),'path'=>self::str(self::required($r,'path'),255));
        $extra=array();
        if ($kind==='events') {
            foreach(array('ref_domain'=>190,'utm_source'=>80,'utm_medium'=>80,'utm_campaign'=>120,'device'=>20,'browser'=>30) as $field=>$len) {$extra[$field]=self::str(self::required($r,$field),$len);}
        } else {
            $extra['goal_name']=self::str(self::required($r,'goal_name'),80);
            if (!WPVS_Goals::valid_goal($extra['goal_name'])) {throw new InvalidArgumentException('Invalid goal');}
            $extra['counter_id']=self::uint(self::required($r,'counter_id'));
            $extra['source']=self::str(self::required($r,'source'),12);
            if (!in_array($extra['source'],array('manual','metrika'),true)) {throw new InvalidArgumentException('Invalid goal source');}
        }
        return compact('uid','vh','sh','vk','sk','day','created','page','extra');
    }
    public static function insert($kind,$r,$live=false) {
        self::active();$table=self::kind($kind);
        extract(self::validate_record($kind,$r),EXTR_SKIP);
        if (class_exists('WPVS_Storage_Archive')) {WPVS_Storage_Archive::assert_day_writable($day);}
        return self::transaction(function()use($kind,$table,$uid,$vh,$sh,$vk,$sk,$day,$created,$page,$extra,$live){
            $uidhex=bin2hex($uid);
            if (self::rows("SELECT id FROM {$table} WHERE event_uid=UNHEX(%s)",array($uidhex))) {return 0;}
            $v=self::dictionary('visitors',array('hash'=>$vh,'portable'=>$vk));
            $s=self::dictionary('sessions',array('hash'=>$sh,'portable'=>$sk));
            $p=self::dictionary('pages',$page);
            $cols='event_uid,created_at,local_day,visitor_id,session_id,page_id';
            $values='UNHEX(%s),%s,%s,CAST(%s AS UNSIGNED),CAST(%s AS UNSIGNED),CAST(%s AS UNSIGNED)';
            $args=array($uidhex,$created,$day,$v,$s,$p);
            if ($kind==='events') {
                $f=self::dictionary('sources',array_intersect_key($extra,array_flip(array('ref_domain','utm_source','utm_medium','utm_campaign'))));
                $a=self::dictionary('agents',array_intersect_key($extra,array_flip(array('device','browser'))));
                $cols.=',source_id,agent_id';$values.=',CAST(%s AS UNSIGNED),CAST(%s AS UNSIGNED)';$args[]=$f;$args[]=$a;
            } else {
                $g=self::dictionary('names',array('goal_name'=>$extra['goal_name']));
                $cols.=',name_id,counter_id,source';$values.=',CAST(%s AS UNSIGNED),CAST(%s AS UNSIGNED),%s';$args[]=$g;$args[]=$extra['counter_id'];$args[]=$extra['source'];
            }
            $n=self::query("INSERT INTO {$table} ({$cols}) VALUES ({$values}) ON DUPLICATE KEY UPDATE event_uid=event_uid",$args);
            if ($n===1) {
                self::dirty($day);
                if ($live) {self::queue_link('visitors',$vh,$vk);self::queue_link('sessions',$sh,$sk);}
            }
            return $n===1?1:0;
        });
    }
    /** Repoint at most limit old event rows per invocation, preserving exact hashes.
     * Worker holds one queue-row lock; retry deadlocks at caller. No dictionary GC here.
     */
    public static function link_batch($limit=250) {
        self::active();$limit=max(1,min(1000,(int)$limit));$q=self::table('identity_links');
        return self::transaction(function()use($limit,$q){
            $jobs=self::rows("SELECT kind,LOWER(HEX(legacy_hash)) legacy_hash,LOWER(HEX(portable)) portable FROM {$q} ORDER BY kind,legacy_hash LIMIT 1 FOR UPDATE");
            if (!$jobs) {return array('updated'=>0,'pending'=>false);}
            $job=$jobs[0];$kind=$job['kind'];
            if (!in_array($kind,array('visitors','sessions'),true)) {throw new RuntimeException('Invalid identity job');}
            $fk=$kind==='visitors'?'visitor_id':'session_id';$dict=self::table($kind);
            $id=self::dictionary($kind,array('hash'=>hex2bin($job['legacy_hash']),'portable'=>hex2bin($job['portable'])));
            $old=self::rows("SELECT id FROM {$dict} WHERE \x60hash\x60=UNHEX(%s) AND (portable IS NULL OR portable='')",array($job['legacy_hash']));
            $ids=array_map(array(__CLASS__,'uint'),array_column($old,'id'));$updated=0;
            if ($ids) {
                $in=implode(',',$ids);
                foreach(array('events','goals') as $type) {
                    $left=$limit-$updated;if ($left<=0) {break;}
                    $table=self::table($type);
                    $rows=self::rows("SELECT id,local_day FROM {$table} WHERE {$fk} IN ({$in}) ORDER BY id LIMIT {$left} FOR UPDATE");
                    if (!$rows) {continue;}
                    foreach(array_unique(array_column($rows,'local_day')) as $day) {self::dirty($day);}
                    $pk=implode(',',array_map(array(__CLASS__,'uint'),array_column($rows,'id')));
                    $updated+=(int)self::query("UPDATE {$table} SET {$fk}=CAST(%s AS UNSIGNED) WHERE id IN ({$pk}) AND {$fk} IN ({$in})",array($id));
                }
            }
            // If limit reached, retain the job and confirm completion in next batch.
            if ($updated<$limit) {self::query("DELETE FROM {$q} WHERE kind=%s AND legacy_hash=UNHEX(%s)",array($kind,$job['legacy_hash']));}
            return array('updated'=>$updated,'pending'=>true);
        });
    }
    /** Bounded raw retention. Dirty-day markers survive deletions. No dictionary GC. */
    public static function cleanup($kind,$before,$limit=1000) {
        self::active();$table=self::kind($kind);self::date($before,'Y-m-d');$limit=max(1,min(5000,(int)$limit));
        return self::transaction(function()use($table,$before,$limit){
            $rows=self::rows("SELECT id,local_day FROM {$table} WHERE local_day<%s ORDER BY local_day,id LIMIT {$limit} FOR UPDATE",array($before));
            if (!$rows) {return 0;}
            foreach(array_unique(array_column($rows,'local_day')) as $day) {self::dirty($day);}
            $ids=implode(',',array_map(array(__CLASS__,'uint'),array_column($rows,'id')));
            return (int)self::query("DELETE FROM {$table} WHERE id IN ({$ids})");
        });
    }
    /** Lossless transfer adapter, bounded primary-key scan; not the analytical CSV. */
    public static function export_batch($kind,$cursor='0',$limit=1000) {
        self::active();$table=self::kind($kind);$cursor=self::uint($cursor);$limit=max(1,min(10000,(int)$limit));
        $cols='e.id,LOWER(HEX(e.event_uid)) event_uid,e.created_at,e.local_day,LOWER(HEX(v.hash)) visitor_hash,LOWER(HEX(s.hash)) session_hash,LOWER(HEX(v.portable)) visitor_key,LOWER(HEX(s.portable)) session_key,p.post_id,p.path';
        $joins=' JOIN '.self::table('visitors').' v ON v.id=e.visitor_id JOIN '.self::table('sessions').' s ON s.id=e.session_id JOIN '.self::table('pages').' p ON p.id=e.page_id';
        if ($kind==='events') {
            $cols.=',f.ref_domain,f.utm_source,f.utm_medium,f.utm_campaign,a.device,a.browser';
            $joins.=' JOIN '.self::table('sources').' f ON f.id=e.source_id JOIN '.self::table('agents').' a ON a.id=e.agent_id';
        } else {
            $cols.=',g.goal_name,e.counter_id,e.source';
            $joins.=' JOIN '.self::table('names').' g ON g.id=e.name_id';
        }
        return self::rows("SELECT {$cols} FROM {$table} e {$joins} WHERE e.id>CAST(%s AS UNSIGNED) ORDER BY e.id LIMIT {$limit}",array($cursor));
    }
}
