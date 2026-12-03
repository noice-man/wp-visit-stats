<?php
if (!defined('ABSPATH')) {exit;}
/** Non-destructive, isolated compact-storage archive. One local day per gzip file.
 * No raw rows are purged by this class. External writers must be stopped throughout
 * capture/restore; the archive is not the standard additive NDJSON transfer format.
 */
final class WPVS_Storage_Archive {
    const FORMAT='wpvs-cold-day-v1';
    const POLICY='wpvs_v2_retention_policy';
    const CATALOG='wpvs_v2_cold_catalog';
    private static $restoring=null;
    private const MAX_LINE=65536;
    public static function policy() {
        $p=get_option(self::POLICY,array());
        if (!is_array($p)) {$p=array('mode'=>'keep');}
        $mode=$p['mode']??'rolling';
        return array('mode'=>in_array($mode,array('rolling','keep','archive'),true)?$mode:'keep','days'=>max(7,min(3650,(int)($p['days']??180))));
    }
    public static function set_policy($mode,$days) {
        self::assert_lab();
        if (!in_array($mode,array('rolling','keep','archive'),true)) {throw new InvalidArgumentException('Invalid retention mode');}
        $days=(int)$days;if ($days<7||$days>3650) {throw new InvalidArgumentException('Retention must be 7–3650 days');}
        $p=array('mode'=>$mode,'days'=>$days);update_option(self::POLICY,$p,false);return $p;
    }
    /** Preserve old behavior until explicitly configured. In archive mode no automated
     * purge is allowed: archival retention needs an independently verified cold copy. */
    public static function cleanup($kind,$before,$limit) {
        $raw=get_option(self::POLICY,false);
        if ($raw===false) {return WPVS_Storage_Writer::cleanup($kind,$before,$limit);}
        $p=self::policy();if ($p['mode']!=='rolling') {return 0;}
        $cut=(new DateTimeImmutable('now',wp_timezone()))->modify('-'.$p['days'].' days')->format('Y-m-d');
        return WPVS_Storage_Writer::cleanup($kind,$cut,$limit);
    }
    private static function assert_lab() {
        if (!WPVS_Storage_Adapter::compact()) {throw new RuntimeException('Compact test mode required');}
        WPVS_Storage_Adapter::assert_ready();WPVS_Storage_Adapter::assert_writable();
    }
    private static function stopped($yes) {
        self::assert_lab();if (!$yes) {throw new RuntimeException('Stop all writers externally for the entire archive/restore operation');}
    }
    private static function day($day) {
        if (!is_string($day)||!WPVS_Admin::valid_date($day)) {throw new InvalidArgumentException('Invalid local day');}
        return $day;
    }
    private static function rows($sql,$args=array()) {
        global $wpdb;$r=$wpdb->get_results($args?$wpdb->prepare($sql,$args):$sql,ARRAY_A);
        if ($wpdb->last_error||!is_array($r)) {throw new RuntimeException('Archive query failed: '.$wpdb->last_error);}
        return $r;
    }
    private static function view($kind) {
        if (!in_array($kind,array('events','goals'),true)) {throw new InvalidArgumentException('Invalid kind');}
        return WPVS_Storage_Adapter::raw_read_table($kind);
    }
    private static function columns($kind) {
        $cols='id,event_uid,created_at,local_day,visitor_hash,session_hash,visitor_key,session_key,post_id,path';
        return $cols.($kind==='events'?',ref_domain,utm_source,utm_medium,utm_campaign,device,browser':',goal_name,counter_id,source');
    }
    private static function row($r) {
        // Driver numeric types differ. Preserve NULL and empty strings exactly.
        $out=array();foreach($r as $k=>$v) {
            if ($v!==null&&!is_string($v)&&!is_int($v)) {throw new RuntimeException('Unexpected archived field type');}
            $out[$k]=$v===null?null:(string)$v;
        }
        ksort($out,SORT_STRING);return $out;
    }
    private static function stream($kind,$day) {
        $view=self::view($kind);$cols=self::columns($kind);$cursor='0';
        do {
            $rows=self::rows("SELECT {$cols} FROM {$view} WHERE local_day=%s AND id>CAST(%s AS UNSIGNED) ORDER BY id LIMIT 500",array($day,$cursor));
            foreach($rows as $r) {$cursor=(string)$r['id'];yield self::row($r);}
        }while(count($rows)===500);
    }
    private static function summary($day) {
        $out=array();
        foreach(array('events','goals') as $k) {
            $view=self::view($k);
            $out[$k]=self::row(self::rows("SELECT COUNT(*) hits,COUNT(DISTINCT COALESCE(visitor_key,visitor_hash)) visitors,COUNT(DISTINCT COALESCE(session_key,session_hash)) sessions FROM {$view} WHERE local_day=%s",array($day))[0]);
        }
        return $out;
    }
    private static function json($v) {
        $s=json_encode($v,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        if (strlen($s)>=self::MAX_LINE-1) {throw new RuntimeException('Archive line too long');}
        return $s."\n";
    }
    /** Require an existing private local directory, outside both WP and known document root.
     * Operator must also ensure the host does not serve the directory via aliases. */
    private static function directory($dir) {
        if (!is_string($dir)||$dir===''||strpos($dir,'://')!==false||is_link($dir)) {throw new InvalidArgumentException('Private local archive directory required');}
        $real=realpath($dir);
        if (!$real||!is_dir($real)||!is_writable($real)) {throw new RuntimeException('Archive directory not writable');}
        foreach(array(ABSPATH,$_SERVER['DOCUMENT_ROOT']??'') as $root) {
            if ($root==='') {continue;}$r=realpath($root);
            if ($r&&($real===$r||strpos($real,rtrim($r,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)===0)) {throw new RuntimeException('Archive directory must be outside web roots');}
        }
        $perm=fileperms($real);
        if ($perm===false||($perm&0077)!==0) {throw new RuntimeException('Archive directory must have private permissions (0700)');}
        return $real;
    }
    private static function write($h,$line) {
        if (gzwrite($h,$line)!==strlen($line)) {throw new RuntimeException('Archive write failed');}
    }
    /** Format: header, ordered row records, footer containing a digest of exact header+rows.
     * A truncated or altered stream fails verification. Private gzip, no overwrite. */
    public static function create($day,$dir,$writers_stopped=false) {
        self::stopped($writers_stopped);$day=self::day($day);self::require_hot($day,$day);$dir=self::directory($dir);
        if (!function_exists('gzopen')) {throw new RuntimeException('PHP zlib required');}
        $tag=bin2hex(random_bytes(12));$tmp=$dir.'/.wpvs-'.$tag.'.tmp';$path=$dir.'/wpvs-'.$day.'-'.$tag.'.ndjson.gz';
        $fp=fopen($tmp,'xb');if (!$fp) {throw new RuntimeException('Cannot reserve archive file');}
        fclose($fp);if (!chmod($tmp,0600)) {@unlink($tmp);throw new RuntimeException('Cannot protect archive file');}
        $h=null;
        try {
            $h=gzopen($tmp,'wb6');if (!$h) {throw new RuntimeException('Cannot open gzip');}
            $result=WPVS_Storage_Adapter::snapshot(function()use($h,$day){
                $header=array('format'=>self::FORMAT,'local_day'=>$day,'created_at_utc'=>gmdate('c'),'timezone'=>wp_timezone()->getName(),'summary'=>self::summary($day),'note'=>'Daily unique values are not additive across days; raw identity fields are private.');
                $hash=hash_init('sha256');$counts=array('events'=>0,'goals'=>0);
                $line=self::json($header);self::write($h,$line);hash_update($hash,$line);
                foreach(array('events','goals') as $k) {
                    foreach(self::stream($k,$day) as $row) {
                        $line=self::json(array('kind'=>$k,'row'=>$row));self::write($h,$line);hash_update($hash,$line);$counts[$k]++;
                    }
                    if ($counts[$k]!== (int)$header['summary'][$k]['hits']) {throw new RuntimeException('Archive count mismatch');}
                }
                $footer=array('footer'=>true,'counts'=>$counts,'sha256'=>hash_final($hash));
                self::write($h,self::json($footer));return $footer;
            });
            if (!gzclose($h)) {throw new RuntimeException('Gzip close failed');}$h=null;
            // Read back and compare the entire archive to source rows while writers are stopped.
            $verified=self::verify($tmp,true,true);
            if ($verified['sha256']!==$result['sha256']) {throw new RuntimeException('Archive verification mismatch');}
            if (!rename($tmp,$path)) {throw new RuntimeException('Archive publish failed');}
            return array_merge($verified,array('file'=>$path,'compressed_bytes'=>filesize($path)));
        } finally {if (is_resource($h)) {gzclose($h);}if (is_file($tmp)) {@unlink($tmp);}}
    }
    private static function input($path) {
        if (!is_string($path)||strpos($path,'://')!==false||is_link($path)||!is_file($path)) {throw new InvalidArgumentException('Local archive file required');}
        $h=gzopen($path,'rb');if (!$h) {throw new RuntimeException('Cannot read archive');}
        return $h;
    }
    private static function line($h) {
        $line=gzgets($h,self::MAX_LINE);
        if ($line===false) {return null;}
        if (substr($line,-1)!=="\n") {throw new RuntimeException('Truncated or oversized archive line');}
        return $line;
    }
    private static function parse($line) {
        $r=json_decode($line,true,32,JSON_THROW_ON_ERROR);
        if (!is_array($r)) {throw new RuntimeException('Invalid archive record');}
        return $r;
    }
    private static function validate_row($r,$kind,$day) {
        if (!is_array($r)||($r['local_day']??null)!==$day) {throw new RuntimeException('Invalid archived day');}
        $fields=explode(',',self::columns($kind));sort($fields,SORT_STRING);$keys=array_keys($r);sort($keys,SORT_STRING);
        if ($keys!==$fields||!preg_match('/^[1-9][0-9]{0,19}$/D',(string)$r['id'])) {throw new RuntimeException('Invalid archived row fields');}
        foreach($r as $v) {if ($v!==null&&!is_string($v)) {throw new RuntimeException('Invalid archived value type');}}
        return self::row($r);
    }
    /** Verify content integrity and optionally exact equality to all current rows. */
    public static function verify($path,$against_source=false,$writers_stopped=false) {
        if ($against_source) {self::stopped($writers_stopped);}
        $h=self::input($path);
        try {
            $first=self::line($h);if ($first===null) {throw new RuntimeException('Empty archive');}
            $header=self::parse($first);
            if (($header['format']??'')!==self::FORMAT) {throw new RuntimeException('Wrong archive format');}
            $day=self::day($header['local_day']??null);$hash=hash_init('sha256');hash_update($hash,$first);
            $counts=array('events'=>0,'goals'=>0);$cursor=array('events'=>'0','goals'=>'0');$kind_seen='events';
            $streams=$against_source?array('events'=>self::stream('events',$day),'goals'=>self::stream('goals',$day)):array();
            if ($against_source&&self::summary($day)!==($header['summary']??null)) {throw new RuntimeException('Archive daily summary differs from source');}
            while(($line=self::line($h))!==null) {
                $obj=self::parse($line);
                if (($obj['footer']??false)===true) {
                    $digest=hash_final($hash);
                    if ($counts!==($obj['counts']??null)||!hash_equals($digest,(string)($obj['sha256']??''))||self::line($h)!==null) {throw new RuntimeException('Archive footer or checksum mismatch');}
                    foreach($counts as $k=>$n) {
                        if ((string)$n!==($header['summary'][$k]['hits']??null)) {throw new RuntimeException('Archive header counts differ');}
                        if ($against_source&&$streams[$k]->valid()) {throw new RuntimeException('Archive missing source rows');}
                    }
                    return array('local_day'=>$day,'counts'=>$counts,'summary'=>$header['summary'],'sha256'=>$digest,'source_match'=>$against_source);
                }
                $k=$obj['kind']??'';self::view_name_guard($k);
                if ($kind_seen==='goals'&&$k==='events') {throw new RuntimeException('Invalid archive order');}$kind_seen=$k;
                $row=self::validate_row($obj['row']??null,$k,$day);$id=$row['id'];$prev=$cursor[$k];
                if (strlen($id)<strlen($prev)||(strlen($id)===strlen($prev)&&strcmp($id,$prev)<=0)) {throw new RuntimeException('Duplicate/out-of-order ID');}
                $cursor[$k]=$id;$counts[$k]++;hash_update($hash,$line);
                if ($against_source) {
                    if (!$streams[$k]->valid()||$streams[$k]->current()!==$row) {throw new RuntimeException('Archived source row mismatch');}
                    $streams[$k]->next();
                }
            }
            throw new RuntimeException('Archive footer missing');
        } finally {gzclose($h);}
    }
    private static function view_name_guard($k) {
        if (!in_array($k,array('events','goals'),true)) {throw new RuntimeException('Invalid archive kind');}
    }
    /** Additive restore to isolated compact storage, preserving UID and payload.
     * Destination IDs are allocated locally. Compare every restored row; never overwrite
     * conflicting existing UID. Repeat after interruption; no automatic deletion. */
    public static function restore($path,$writers_stopped=false) {
        self::stopped($writers_stopped);$verified=self::verify($path);
        if (self::$restoring!==$verified['local_day']) {self::require_hot($verified['local_day'],$verified['local_day']);}
        $h=self::input($path);$inserted=0;$duplicates=0;
        try {
            self::line($h);
            while(($line=self::line($h))!==null) {
                $obj=self::parse($line);if (($obj['footer']??false)===true) {break;}
                $k=$obj['kind'];self::view_name_guard($k);$r=self::validate_row($obj['row'],$k,$verified['local_day']);unset($r['id']);
                if (!is_string($r['event_uid'])||!preg_match('/^[0-9a-f]{64}$/D',$r['event_uid'])) {throw new RuntimeException('Restore requires valid event UID; archived raw row remains intact');}
                $view=self::view($k);$cols=self::columns($k);
                $existing=self::rows("SELECT {$cols} FROM {$view} WHERE event_uid=%s LIMIT 2",array($r['event_uid']));
                if (!$existing) {$n=WPVS_Storage_Writer::insert($k,$r,false);$inserted+=$n;$duplicates+=1-$n;}
                else {$duplicates++;}
                $existing=self::rows("SELECT {$cols} FROM {$view} WHERE event_uid=%s LIMIT 2",array($r['event_uid']));
                if (count($existing)!==1) {throw new RuntimeException('Restore UID lookup failed');}
                $actual=self::row($existing[0]);unset($actual['id']);
                if ($actual!==$r) {throw new RuntimeException('Restore conflict: existing UID has different payload');}
            }
        } finally {gzclose($h);}
        return array('inserted'=>$inserted,'duplicates'=>$duplicates,'sha256'=>$verified['sha256']);
    }
    /** Quiescent, explicitly requested GC. Scans a bounded dictionary-ID range;
     * reference checks may scan facts lacking a leading FK index. Never run on live data. */
    public static function gc($name,$cursor='0',$limit=100,$delete=false,$writers_stopped=false) {
        self::stopped($writers_stopped);
        if (class_exists('WPVS_Storage_Cutover')&&WPVS_Storage_Cutover::phase()!=='legacy') {throw new RuntimeException('GC unavailable while cutover/rollback history is retained');}
        if (get_option(WPVS_Storage_Online::OPTION,false)!==false) {throw new RuntimeException('GC requires standalone direct lab');}
        $refs=array(
            'visitors'=>array('events'=>'visitor_id','goals'=>'visitor_id'),
            'sessions'=>array('events'=>'session_id','goals'=>'session_id'),
            'pages'=>array('events'=>'page_id','goals'=>'page_id'),
            'sources'=>array('events'=>'source_id','day_sources'=>'source_id'),
            'agents'=>array('events'=>'agent_id','day_agents'=>'agent_id'),
            'names'=>array('goals'=>'name_id','day_goals'=>'name_id')
        );
        if (!isset($refs[$name])||!preg_match('/^(0|[1-9][0-9]{0,19})$/D',(string)$cursor)) {throw new InvalidArgumentException('Invalid dictionary or cursor');}
        global $wpdb;$p=$wpdb->prefix.'wpvs_v2_';$table=$p.$name;
        $limit=max(1,min(1000,(int)$limit));
        if (self::rows("SELECT 1 FROM {$p}identity_links LIMIT 1")) {throw new RuntimeException('Drain identity links before GC');}
        $rollups=get_option(WPVS_Storage_Rollups::OPTION,false);
        if ($rollups!==false&&$rollups!==WPVS_Storage_Rollups::VERSION) {throw new RuntimeException('Unknown rollup version');}
        // Discover rollup tables even if option initialization failed midway.
        $existing=array_column(self::rows('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE %s',array($wpdb->esc_like($p).'%')),'TABLE_NAME');
        if ($rollups!==false) {
            foreach(array_keys(WPVS_Storage_Rollups::schema()) as $n) {if (!in_array($p.$n,$existing,true)) {throw new RuntimeException('Missing rollup table');}}
        }
        if ($wpdb->query('START TRANSACTION')===false) {throw new RuntimeException('Cannot start GC transaction');}
        try {
            $ids=array_map('strval',array_column(self::rows("SELECT id FROM {$table} WHERE id>CAST(%s AS UNSIGNED) ORDER BY id LIMIT {$limit} FOR UPDATE",array((string)$cursor)),'id'));
            $orphans=$ids;
            if ($ids) {
                foreach($ids as $id) {if (!preg_match('/^[1-9][0-9]{0,19}$/D',$id)) {throw new RuntimeException('Invalid dictionary ID');}}
                $list=implode(',',$ids);$used=array();
                foreach($refs[$name] as $n=>$fk) {
                    if (strpos($n,'day_')===0&&!in_array($p.$n,$existing,true)) {continue;}
                    foreach(self::rows("SELECT DISTINCT {$fk} id FROM {$p}{$n} WHERE {$fk} IN ({$list})") as $row) {$used[(string)$row['id']]=true;}
                }
                $orphans=array_values(array_filter($ids,function($id)use($used){return !isset($used[$id]);}));
            }
            $removed=0;
            if ($delete&&$orphans) {
                $removed=$wpdb->query("DELETE FROM {$table} WHERE id IN (".implode(',',$orphans).')');
                if ($removed===false||$removed!==count($orphans)) {throw new RuntimeException('Dictionary delete mismatch');}
            }
            if ($wpdb->query('COMMIT')===false) {throw new RuntimeException('GC commit failed');}
            return array('dictionary'=>$name,'cursor'=>$ids?end($ids):(string)$cursor,'scanned'=>count($ids),'orphans'=>count($orphans),'removed'=>$removed,'done'=>count($ids)<$limit,'dry_run'=>!$delete);
        } catch(Throwable $e) {$wpdb->query('ROLLBACK');throw $e;}
    }
    private static function catalog_table() {global $wpdb;return $wpdb->prefix.'wpvs_v2_cold_days';}
    private static function installed() {return get_option(self::CATALOG,false)==='1';}
    private static function query($sql,$args=array()) {
        global $wpdb;$n=$wpdb->query($args?$wpdb->prepare($sql,$args):$sql);
        if ($n===false) {throw new RuntimeException('Cold catalog operation failed: '.$wpdb->last_error);}return $n;
    }
    private static function standalone() {
        self::assert_lab();
        if (get_option(WPVS_Storage_Online::OPTION,false)!==false || (class_exists('WPVS_Storage_Cutover')&&WPVS_Storage_Cutover::phase()!=='legacy')) {throw new RuntimeException('Cold removal requires standalone compact lab; rollback history is still protected.');}
    }
    public static function install_catalog($stopped=false) {
        self::stopped($stopped);self::standalone();
        if (self::installed()) {return;}
        global $wpdb;$t=self::catalog_table();
        if (self::rows('SHOW TABLES LIKE %s',array($wpdb->esc_like($t)))) {throw new RuntimeException('Unknown existing catalog; inspect before proceeding.');}
        self::query("CREATE TABLE {$t} (local_day DATE NOT NULL,sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,summary_json TEXT NOT NULL,archived_at DATETIME NOT NULL,PRIMARY KEY(local_day)) ENGINE=InnoDB");
        update_option(self::CATALOG,'1',false);
        if (!self::installed()) {throw new RuntimeException('Catalog initialization failed');}
    }
    /** Exact archived-day snapshots only; not multi-day unique totals. */
    public static function archived_days($from=null,$to=null) {
        if (!self::installed()) {return array();}
        $t=self::catalog_table();
        $sql="SELECT local_day,sha256,summary_json,archived_at FROM {$t}";$args=array();
        if ($from!==null&&$to!==null) {$sql.=' WHERE local_day BETWEEN %s AND %s';$args=array(self::day($from),self::day($to));}
        $rows=self::rows($sql.' ORDER BY local_day',$args);
        foreach($rows as &$r) {$r['summary']=json_decode($r['summary_json'],true,16,JSON_THROW_ON_ERROR);unset($r['summary_json']);}unset($r);
        return $rows;
    }
    public static function require_hot($from=null,$to=null) {
        if (!self::installed()) {return;}
        $t=self::catalog_table();$sql="SELECT local_day FROM {$t}";$args=array();
        if ($from!==null&&$to!==null) {$sql.=' WHERE local_day BETWEEN %s AND %s';$args=array($from,$to);}
        if (self::rows($sql.' LIMIT 1',$args)) {throw new RuntimeException('Период содержит архивные даты. Для полного отчёта восстановите исходные события.');}
    }
    public static function assert_day_writable($day) {
        if (self::$restoring===$day) {return;}
        self::require_hot($day,$day);
    }
    private static function clear_cache() {
        if (function_exists('delete_transient')) {delete_transient('wpvs_dashboard_cache_v112');}
    }
    private static function cutoff() {
        return (new DateTimeImmutable('now',wp_timezone()))->modify('-'.self::policy()['days'].' days')->format('Y-m-d');
    }
    private static function assert_restoreable($day) {
        foreach(array('events','goals') as $k) {
            foreach(self::stream($k,$day) as $row) {
                if (!is_string($row['event_uid'])||!preg_match('/^[a-f0-9]{64}$/D',$row['event_uid'])) {throw new RuntimeException('Cannot purge a row without a restorable UID');}
                $payload=$row;unset($payload['id']);
                WPVS_Storage_Writer::validate_record($k,$payload);
            }
        }
    }
    /** One quiesced day, explicit separate backup confirmation. No file removal.
     * Catalog insertion and both fact deletes are one DB transaction.
     * Filesystem durability and independent backup are the operator's responsibility. */
    public static function purge($path,$backup,$stopped=false) {
        self::stopped($stopped);self::standalone();
        if (self::policy()['mode']!=='archive') {throw new RuntimeException('Archive retention mode required');}
        if (!is_string($path)||!is_string($backup)||is_link($path)||is_link($backup)) {throw new RuntimeException('Local non-symlink archive files required');}
        $path=realpath($path);$backup=realpath($backup);
        if (!$path||!$backup||$path===$backup||!is_file($path)||!is_file($backup)) {throw new RuntimeException('Two independently retained archive files required');}
        $a=stat($path);$b=stat($backup);
        if (!$a||!$b||($a['dev']===$b['dev']&&$a['ino']===$b['ino'])) {throw new RuntimeException('Backup must not be a hard link');}
        self::directory(dirname($path));self::directory(dirname($backup));
        if (($a['mode']&0077)!==0||($b['mode']&0077)!==0) {throw new RuntimeException('Both archive files must have private permissions');}
        $v=self::verify($path,true,true);$copy=self::verify($backup);
        if ($v['sha256']!==$copy['sha256']) {throw new RuntimeException('Independent archive copy differs');}
        $day=$v['local_day'];if ($day>=self::cutoff()) {throw new RuntimeException('Day is not outside raw retention window');}
        self::install_catalog(true);self::require_hot($day,$day);
        global $wpdb;$p=$wpdb->prefix.'wpvs_v2_';$catalog=self::catalog_table();
        if (self::rows("SELECT 1 FROM {$p}identity_links LIMIT 1")) {throw new RuntimeException('Drain deferred identity links first');}
        self::assert_restoreable($day);
        self::query('START TRANSACTION');
        try {
            // External quiescence is mandatory; compare again immediately before delete.
            $current=self::verify($path,true,true);
            if ($current['sha256']!==$v['sha256']) {throw new RuntimeException('Source or archive changed');}
            self::query("INSERT INTO {$catalog} (local_day,sha256,summary_json,archived_at) VALUES (%s,%s,%s,%s)",array($day,$v['sha256'],trim(self::json($v['summary'])),gmdate('Y-m-d H:i:s')));
            foreach(array('events','goals') as $k) {
                $n=self::query("DELETE FROM {$p}{$k} WHERE local_day=%s",array($day));
                if ($n!==$v['counts'][$k]) {throw new RuntimeException('Delete count differs from verified archive');}
            }
            if (get_option(WPVS_Storage_Rollups::OPTION,false)===WPVS_Storage_Rollups::VERSION) {
                foreach(array_keys(WPVS_Storage_Rollups::schema()) as $n) {self::query("DELETE FROM {$p}{$n} WHERE local_day=%s",array($day));}
            }
            self::query("DELETE FROM {$p}dirty_days WHERE local_day=%s",array($day));
            self::query('COMMIT');
        } catch(Throwable $e) {self::query('ROLLBACK');throw $e;}
        self::clear_cache();
        return array('local_day'=>$day,'removed'=>$v['counts'],'sha256'=>$v['sha256'],'archive_retained'=>true);
    }
    /** Restore registered day; leave catalog in place until every row and summary
     * is confirmed. Interruption leaves the date blocked and can be retried. */
    public static function rehydrate($path,$stopped=false) {
        self::stopped($stopped);self::standalone();
        $v=self::verify($path);$day=$v['local_day'];$rows=self::archived_days($day,$day);
        if (count($rows)!==1||!hash_equals($rows[0]['sha256'],$v['sha256'])) {throw new RuntimeException('Archive does not match registered cold date');}
        self::$restoring=$day;
        try {
            $r=self::restore($path,true);
            if (self::summary($day)!==$v['summary']) {throw new RuntimeException('Restored day metrics differ; cold marker retained');}
            global $wpdb;$t=self::catalog_table();
            if (self::query("DELETE FROM {$t} WHERE local_day=%s AND sha256=%s",array($day,$v['sha256']))!==1) {throw new RuntimeException('Cold marker removal failed');}
            self::clear_cache();return $r;
        } finally {self::$restoring=null;}
    }
    /** Bounded scheduling unit: choose oldest eligible date and create a verified
     * archive. No purge or unattended live execution. */
    public static function next($dir,$stopped=false) {
        self::stopped($stopped);self::standalone();
        if (self::policy()['mode']!=='archive') {throw new RuntimeException('Archive retention mode required');}
        global $wpdb;$p=$wpdb->prefix.'wpvs_v2_';$cut=self::cutoff();
        $rows=self::rows("SELECT MIN(local_day) day FROM (SELECT MIN(local_day) local_day FROM {$p}events WHERE local_day<%s UNION ALL SELECT MIN(local_day) local_day FROM {$p}goals WHERE local_day<%s) d",array($cut,$cut));
        $day=$rows[0]['day']??null;
        if ($day===null) {return array('done'=>true);}
        self::require_hot($day,$day);
        return self::create($day,$dir,true);
    }
    public static function register_cli() {
        if (!defined('WP_CLI')||!WP_CLI) {return;}
        WP_CLI::add_command('wpvs archive-lab',function($args,$assoc){
            if (empty($assoc['isolated-copy'])) {WP_CLI::error('Isolated test clone only');}
            try {
                $stop=!empty($assoc['writers-stopped']);
                switch($args[0]??'policy') {
                    case 'policy':$r=self::policy();break;
                    case 'set-policy':$r=self::set_policy($assoc['mode']??'',(int)($assoc['days']??180));break;
                    case 'create':$r=self::create($assoc['day']??'',$assoc['dir']??'',$stop);break;
                    case 'verify':$r=self::verify($assoc['file']??'',!empty($assoc['against-source']),$stop);break;
                    case 'restore':$r=self::restore($assoc['file']??'',$stop);break;
                    case 'next':$r=self::next($assoc['dir']??'',$stop);break;
                    case 'catalog':$r=self::archived_days();break;
                    case 'purge':$r=self::purge($assoc['file']??'',$assoc['backup']??'',$stop);break;
                    case 'rehydrate':$r=self::rehydrate($assoc['file']??'',$stop);break;
                    case 'gc':$r=self::gc($assoc['dictionary']??'',(string)($assoc['cursor']??'0'),(int)($assoc['limit']??100),!empty($assoc['delete']),$stop);break;
                    default:throw new RuntimeException('Use policy, set-policy, create, verify, restore, next, catalog, purge, rehydrate, gc.');
                }
                WP_CLI::log(wp_json_encode($r,JSON_PRETTY_PRINT));
            } catch(Throwable $e) {WP_CLI::error($e->getMessage());}
        });
    }
}
