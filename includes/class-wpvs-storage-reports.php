<?php
if (!defined('ABSPATH')) {exit;}
/**
 * Read-only query layer for the frozen-clone storage laboratory.
 * Both engines share the report contract. Production tracking and reports remain untouched.
 */
final class WPVS_Storage_Reports {
    private $compact;
    private $columns=array();
    private $rollups=false;
    private $coverage=array();
    private $goal_strategy;
    private $is_maria=null;
    public function __construct($compact=true,$rollups=false,$goal_strategy='auto') {
        if (!in_array($goal_strategy,array('auto','split','joined','per_name'),true)) {throw new InvalidArgumentException('Unknown goal query strategy');}
        $this->compact=(bool)$compact;$this->rollups=$this->compact&&(bool)$rollups;
        $this->goal_strategy=$goal_strategy;
    }
    /** Auto per-name is restricted to snapshot/frozen callers and top-12.
     * Adapter enables the rollup flag only inside a consistent read snapshot.
     * Outside that scope, retain the joined aggregate and fewer round trips.
     */
    public function goal_strategy_for($limit=12) {
        if (!$this->compact) {return 'joined';}
        if ($this->goal_strategy!=='auto') {return $this->goal_strategy;}
        if (!$this->rollups||(int)$limit>12) {return 'joined';}
        if ($this->is_maria===null) {
            $row=self::query('SELECT VERSION() version')[0];
            $this->is_maria=stripos($row['version'],'MariaDB')!==false;
        }
        return $this->is_maria?'per_name':'joined';
    }
    private function ready($from,$to) {
        if (!$this->rollups) {return false;}
        $key=$from.':'.$to;
        if (!array_key_exists($key,$this->coverage)) {$this->coverage[$key]=WPVS_Storage_Rollups::ready($from,$to);}
        return $this->coverage[$key];
    }
    private static function table($suffix) {
        global $wpdb;
        return $wpdb->prefix.'wpvs_v2_'.$suffix;
    }
    private static function legacy($kind) {
        return $kind==='events'?WPVS_Core::table():WPVS_Goals::table();
    }
    private static function query($sql,$args=array()) {
        global $wpdb;
        $rows=$wpdb->get_results($args?$wpdb->prepare($sql,$args):$sql,ARRAY_A);
        if ($wpdb->last_error||!is_array($rows)) {throw new RuntimeException('Report query failed: '.$wpdb->last_error);}
        return $rows;
    }
    /** Preserve legacy column grouping/ordering semantics, including non-binary collations. */
    private function text($kind,$column,$expr) {
        if (!$this->compact) {return $expr;}
        if (!isset($this->columns[$kind])) {
            $this->columns[$kind]=array();
            $rows=self::query('SELECT COLUMN_NAME, CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',array(self::legacy($kind)));
            foreach($rows as $row) {$this->columns[$kind][$row['COLUMN_NAME']]=$row;}
        }
        $r=$this->columns[$kind][$column]??array();
        $charset=$r['CHARACTER_SET_NAME']??'';$collation=$r['COLLATION_NAME']??'';
        if (!preg_match('/^[a-zA-Z0-9_]+$/D',$charset)||!preg_match('/^[a-zA-Z0-9_]+$/D',$collation)) {
            throw new RuntimeException('Unsupported or unknown legacy text collation: '.$kind.'.'.$column);
        }
        return "CONVERT({$expr} USING {$charset}) COLLATE {$collation}";
    }
    private function from($kind,$joins=array()) {
        if (!$this->compact) {return self::legacy($kind).' e';}
        $sql=self::table($kind).' e';
        $map=array('v'=>array('visitors','visitor_id'),'s'=>array('sessions','session_id'),'p'=>array('pages','page_id'),
            'f'=>array('sources','source_id'),'a'=>array('agents','agent_id'),'g'=>array('names','name_id'));
        foreach(array_unique($joins) as $alias) {
            list($name,$fk)=$map[$alias];
            $sql.=' JOIN '.self::table($name)." {$alias} ON {$alias}.id=e.{$fk}";
        }
        return $sql;
    }
    /** Pair IDs are NOT effective identities. Canonical lowercase SHA256 bytes preserve
     * equality of legacy keys and hashes. Empty portable keys are intentionally distinct
     * in old raw reports; virtual goals and funnels use NULLIF on empty keys.
     */
    private function identity($alias,$virtual=false) {
        if ($this->compact) {
            $key="{$alias}.portable";$hash="{$alias}.hash";
        } else {
            $prefix=$alias==='v'?'visitor':'session';
            $key="e.{$prefix}_key";$hash="e.{$prefix}_hash";
        }
        if ($virtual) {$key="NULLIF({$key},'')";}
        return "COALESCE({$key},{$hash})";
    }
    private function metrics($count,$virtual=false) {
        return "COUNT(*) {$count},COUNT(DISTINCT ".$this->identity('v',$virtual).") visitors,COUNT(DISTINCT ".$this->identity('s',$virtual).") sessions";
    }
    private static function date_where() {return 'e.local_day BETWEEN %s AND %s';}
    private function column($kind,$name) {
        if (!$this->compact) {return 'e.'.$name;}
        $map=array('post_id'=>'p.post_id','path'=>'p.path','ref_domain'=>'f.ref_domain','utm_source'=>'f.utm_source','utm_medium'=>'f.utm_medium','utm_campaign'=>'f.utm_campaign','device'=>'a.device','browser'=>'a.browser','goal_name'=>'g.goal_name','source'=>'e.source');
        $expr=$map[$name]??'e.'.$name;
        return in_array($name,array('post_id','counter_id'),true)?$expr:$this->text($kind,$name,$expr);
    }
    /** Deterministic representative for case-insensitive groups and stable ties. */
    private static function label($expr) {return "MIN(CAST({$expr} AS BINARY))";}
    public function summary($from,$to) {
        if ($this->compact&&class_exists('WPVS_Storage_Archive')) {WPVS_Storage_Archive::require_hot($from,$to);}
        if ($this->compact) {
            // Reduce facts to referenced dictionary IDs before resolving effective identity.
            // Different pairs can still represent the same portable key: DISTINCT after JOIN.
            $events=self::table('events');$args=array($from,$to);
            $ready=$this->ready($from,$to);
            if ($ready&&$from===$to) {
                // A daily snapshot already contains exact unique counts for that day.
                return self::query('SELECT COALESCE(SUM(views),0) views,COALESCE(SUM(visitors),0) visitors,COALESCE(SUM(sessions),0) sessions FROM '.self::table('day_summary').' WHERE local_day=%s',array($from))[0];
            }
            $result=$ready
                ?self::query('SELECT COALESCE(SUM(views),0) views FROM '.self::table('day_summary').' WHERE local_day BETWEEN %s AND %s',$args)[0]
                :self::query("SELECT COUNT(*) views FROM {$events} e WHERE ".self::date_where(),$args)[0];
            $visitors=self::table('visitors');
            $result['visitors']=self::query("SELECT COUNT(DISTINCT COALESCE(v.portable,v.hash)) n FROM (SELECT DISTINCT visitor_id FROM {$events} WHERE local_day BETWEEN %s AND %s) x JOIN {$visitors} v ON v.id=x.visitor_id",$args)[0]['n'];
            if ($ready) {
                $result['sessions']=self::query('SELECT COUNT(DISTINCT identity_key) n FROM '.self::table('day_sessions').' WHERE local_day BETWEEN %s AND %s',$args)[0]['n'];
            } else {
                $sessions=self::table('sessions');
                $result['sessions']=self::query("SELECT COUNT(DISTINCT COALESCE(s.portable,s.hash)) n FROM (SELECT DISTINCT session_id FROM {$events} WHERE local_day BETWEEN %s AND %s) x JOIN {$sessions} s ON s.id=x.session_id",$args)[0]['n'];
            }
            return $result;
        }
        return self::query('SELECT '.$this->metrics('views').' FROM '.$this->from('events',array('v','s')).' WHERE '.self::date_where(),array($from,$to))[0];
    }
    public function daily($from,$to) {
        if ($this->compact&&class_exists('WPVS_Storage_Archive')) {WPVS_Storage_Archive::require_hot($from,$to);}
        if ($this->ready($from,$to)) {
            return self::query('SELECT local_day day,views,visitors,sessions FROM '.self::table('day_summary').' WHERE local_day BETWEEN %s AND %s AND views>0 ORDER BY local_day',array($from,$to));
        }
        return self::query('SELECT e.local_day day,'.$this->metrics('views').' FROM '.$this->from('events',array('v','s')).' WHERE '.self::date_where().' GROUP BY e.local_day ORDER BY e.local_day',array($from,$to));
    }
    public function pages($from,$to) {
        if ($this->compact&&class_exists('WPVS_Storage_Archive')) {WPVS_Storage_Archive::require_hot($from,$to);}
        $post=$this->column('events','post_id');
        return self::query("SELECT {$post} post_id,COUNT(*) views,COUNT(DISTINCT ".$this->identity('v').') visitors FROM '.$this->from('events',array('v','p')).' WHERE '.self::date_where()." AND {$post}>0 GROUP BY {$post} ORDER BY views DESC,post_id LIMIT 20",array($from,$to));
    }
    public function breakdown($field,$from,$to) {
        if ($this->compact&&class_exists('WPVS_Storage_Archive')) {WPVS_Storage_Archive::require_hot($from,$to);}
        if (!in_array($field,array('device','browser','ref_domain','utm_source'),true)) {throw new InvalidArgumentException('Invalid breakdown');}
        $col=$this->column('events',$field);
        $join=in_array($field,array('device','browser'),true)?'a':'f';
        if ($this->ready($from,$to)) {
            $name=$join==='a'?'agents':'sources';$fk=$join==='a'?'agent_id':'source_id';$daily=$join==='a'?'day_agents':'day_sources';
            return self::query('SELECT '.self::label($col).' label,SUM(e.hits) views FROM '.self::table($daily).' e JOIN '.self::table($name)." {$join} ON {$join}.id=e.{$fk} WHERE ".self::date_where()." GROUP BY {$col} ORDER BY views DESC,label LIMIT 8",array($from,$to));
        }
        return self::query('SELECT '.self::label($col).' label,COUNT(*) views FROM '.$this->from('events',array($join)).' WHERE '.self::date_where()." GROUP BY {$col} ORDER BY views DESC,label LIMIT 8",array($from,$to));
    }
    public function recent($from,$to) {
        if ($this->compact&&class_exists('WPVS_Storage_Archive')) {WPVS_Storage_Archive::require_hot($from,$to);}
        $cols=array('e.created_at');
        foreach(array('post_id','path','ref_domain','device','browser') as $c) {$cols[]=$this->column('events',$c).' '.$c;}
        return self::query('SELECT '.implode(',',$cols).' FROM '.$this->from('events',array('p','f','a')).' WHERE '.self::date_where().' ORDER BY e.id DESC LIMIT 20',array($from,$to));
    }
    public function goals($from,$to,$limit=12) {
        if ($this->compact&&class_exists('WPVS_Storage_Archive')) {WPVS_Storage_Archive::require_hot($from,$to);}
        $limit=max(1,min(300,(int)$limit));
        $strategy=$this->goal_strategy_for($limit);
        $name=$this->column('goals','goal_name');
        if ($this->ready($from,$to)) {
            $rank=self::query('SELECT '.self::label($name).' goal_name,SUM(e.hits) hits FROM '.self::table('day_goals').' e JOIN '.self::table('names').' g ON g.id=e.name_id WHERE '.self::date_where()." GROUP BY {$name} ORDER BY hits DESC,goal_name LIMIT {$limit}",array($from,$to));
        } else {
            $rank=self::query('SELECT '.self::label($name).' goal_name,COUNT(*) hits FROM '.$this->from('goals',array('g')).' WHERE '.self::date_where()." GROUP BY {$name} ORDER BY hits DESC,goal_name LIMIT {$limit}",array($from,$to));
        }
        if (!$rank) {return array();}
        $names=array_column($rank,'goal_name');
        $slots=implode(',',array_fill(0,count($names),'%s'));
        // Filter using only the compact name dictionary, before joining identity rows.
        $filter=$this->compact?"e.name_id IN (SELECT g.id FROM ".self::table('names')." g WHERE {$name} IN ({$slots}))":"{$name} IN ({$slots})";
        if ($this->compact&&$strategy==='per_name') {
            // Resolve all byte-distinct dictionary names in each ranked collation
            // group. Count exact effective keys, not pair IDs or daily uniques.
            $out=array();$dict=self::table('names');$facts=self::table('goals');
            foreach($rank as $entry) {
                $label=$entry['goal_name'];
                $ids=self::query("SELECT g.id FROM {$dict} g WHERE {$name}=%s",array($label));
                $numeric=array();
                foreach($ids as $id) {
                    $v=(string)$id['id'];
                    if (!preg_match('/^[1-9][0-9]{0,19}$/D',$v)) {throw new RuntimeException('Invalid goal dictionary ID');}
                    $numeric[]=$v;
                }
                if (!$numeric) {throw new RuntimeException('Ranked goal missing dictionary group');}
                $filter_ids=implode(',',$numeric);
                $row=self::query('SELECT '.$this->metrics('hits').',MAX(e.created_at) last_hit FROM '.$this->from('goals',array('v','s'))." WHERE e.name_id IN ({$filter_ids}) AND ".self::date_where(),array($from,$to))[0];
                if ((string)$row['hits']!==(string)$entry['hits']) {throw new RuntimeException('Ranked goal count changed; use a consistent snapshot');}
                $out[]=array_merge(array('goal_name'=>$label),$row);
            }
            return $out;
        }
        if ($this->compact&&$strategy==='split') {
            // Numeric preaggregation shrinks the two distinct sets before resolving
            // aliases. Final grouping uses the original column collation, not name_id.
            $facts=self::table('goals');$dict=self::table('names');$args=array_merge(array($from,$to),$names);
            $base=" FROM {$facts} e WHERE ".self::date_where()." AND {$filter}";
            $rows=self::query('SELECT '.self::label($name)." goal_name,SUM(x.hits) hits,MAX(x.last_hit) last_hit FROM (SELECT name_id,COUNT(*) hits,MAX(created_at) last_hit{$base} GROUP BY name_id) x JOIN {$dict} g ON g.id=x.name_id GROUP BY {$name} ORDER BY hits DESC,goal_name",$args);
            $metrics=array();
            foreach(array('visitor'=>'v','session'=>'s') as $key=>$alias) {
                $id=$key.'_id';$table=self::table($key==='visitor'?'visitors':'sessions');
                $metric=$key==='visitor'?'visitors':'sessions';
                $values=self::query('SELECT '.self::label($name)." goal_name,COUNT(DISTINCT COALESCE({$alias}.portable,{$alias}.hash)) n FROM (SELECT DISTINCT name_id,{$id}{$base}) x JOIN {$dict} g ON g.id=x.name_id JOIN {$table} {$alias} ON {$alias}.id=x.{$id} GROUP BY {$name}",$args);
                foreach($values as $v) {$metrics[$v['goal_name']][$metric]=$v['n'];}
            }
            foreach($rows as &$row) {
                $label=$row['goal_name'];
                if (!isset($metrics[$label]['visitors'],$metrics[$label]['sessions'])) {throw new RuntimeException('Goal metric group mismatch');}
                $row=array_merge($row,$metrics[$label]);
            }unset($row);
            return $rows;
        }
        return self::query('SELECT '.self::label($name).' goal_name,'.$this->metrics('hits').',MAX(e.created_at) last_hit FROM '.$this->from('goals',array('g','v','s')).' WHERE '.self::date_where()." AND {$filter} GROUP BY {$name} ORDER BY hits DESC,goal_name",array_merge(array($from,$to),$names));
    }
    public function traffic($from,$to) {
        if ($this->compact&&class_exists('WPVS_Storage_Archive')) {WPVS_Storage_Archive::require_hot($from,$to);}
        // First hit WITHIN selected period. Timestamp precedes ID; imported IDs may be out of order.
        $session=$this->identity('s');
        $first="SELECT CAST(RIGHT(MIN(CONCAT(e.created_at,LPAD(e.id,20,'0'))),20) AS UNSIGNED) first_id FROM ".$this->from('events',array('s')).' WHERE '.self::date_where()." GROUP BY {$session}";
        if ($this->ready($from,$to)) {
            $first="SELECT CAST(RIGHT(MIN(CONCAT(first_created,LPAD(first_id,20,'0'))),20) AS UNSIGNED) first_id FROM ".self::table('day_sessions').' WHERE local_day BETWEEN %s AND %s GROUP BY identity_key';
        }
        $cols=array();$groups=array();
        foreach(array('ref_domain','utm_source','utm_medium') as $c) {
            $col=$this->column('events',$c);$groups[]=$col;$cols[]=self::label($col).' '.$c;
        }
        if ($this->compact) {
            // First-touch selection is unchanged, including timestamp/ID ties.
            // Aggregate by numeric source_id BEFORE converting source strings and
            // merging legacy-collation groups (campaign is not part of attribution).
            $facts=self::table('events');$sources=self::table('sources');
            $numeric="SELECT e.source_id,COUNT(*) n FROM ({$first}) first_hits JOIN {$facts} e ON e.id=first_hits.first_id GROUP BY e.source_id";
            $sql='SELECT '.implode(',',$cols).",SUM(x.n) sessions FROM ({$numeric}) x JOIN {$sources} f ON f.id=x.source_id GROUP BY ".implode(',',$groups);
        } else {
            $sql='SELECT '.implode(',',$cols).',COUNT(*) sessions FROM '.$this->from('events',array('f'))." JOIN ({$first}) first_hits ON first_hits.first_id=e.id GROUP BY ".implode(',',$groups);
        }
        $rows=self::query($sql,array($from,$to));
        return WPVS_Traffic::aggregate($rows,wp_parse_url(home_url('/'),PHP_URL_HOST)?:'');
    }
    /** Resolve string matches once against goal names, not against each event. */
    private function predicate($rule) {
        if (!$this->compact) {
            return WPVS_Virtual_Goals::predicate($rule);
        }
        $only=$rule;$only['source']='';$only['counter_id']='';$only['path']='';
        list($pred,$args)=WPVS_Virtual_Goals::predicate($only);
        $where='e.name_id IN (SELECT id FROM '.self::table('names').' WHERE '.$pred.')';
        if ($rule['source']!=='') {$where.=' AND '.$this->column('goals','source').' = %s';$args[]=$rule['source'];}
        if ($rule['counter_id']!=='') {$where.=' AND e.counter_id = %s';$args[]=$rule['counter_id'];}
        if ($rule['path']!=='') {$where.=' AND e.page_id IN (SELECT id FROM '.self::table('pages').' WHERE BINARY path = %s)';$args[]=$rule['path'];}
        return array($where,$args);
    }
    public function virtual($rule,$from,$to,$kind='summary') {
        if ($this->compact&&class_exists('WPVS_Storage_Archive')) {WPVS_Storage_Archive::require_hot($from,$to);}
        list($pred,$args)=$this->predicate($rule);
        $joins=array('v','s');$cols=$this->metrics('hits',true);$group='';
        if ($kind==='daily') {$cols='e.local_day day,'.$cols;$group=' GROUP BY e.local_day ORDER BY e.local_day';}
        elseif ($kind==='names') {
            $joins[]='g';$name=$this->column('goals','goal_name');
            $cols="{$name} goal_name,".$cols;$group=" GROUP BY CAST(({$name}) AS BINARY),{$name} ORDER BY hits DESC,CAST(({$name}) AS BINARY) LIMIT 300";
        } elseif ($kind!=='summary') {throw new InvalidArgumentException('Unknown virtual report');}
        return self::query("SELECT {$cols} FROM ".$this->from('goals',$joins).' WHERE '.self::date_where()." AND ({$pred})".$group,array_merge(array($from,$to),$args));
    }
    public function funnel($config,$goals,$from,$to) {
        if ($this->compact&&class_exists('WPVS_Storage_Archive')) {WPVS_Storage_Archive::require_hot($from,$to);}
        $fields=array();$args=array();$steps=array();
        $use_daily=$config['metric']==='hits'&&$this->ready($from,$to);
        foreach($config['steps'] as $id) {
            $r=$goals[$id]??null;
            if (!$r||$r['source']!==''||$r['counter_id']!==''||$r['path']!=='') {$use_daily=false;break;}
        }
        foreach($config['steps'] as $i=>$id) {
            if (!isset($goals[$id])) {return array('config'=>$config,'error'=>'Одна из виртуальных целей удалена. Измените воронку.','steps'=>array());}
            list($pred,$values)=$this->predicate($goals[$id]);$alias='step_'.$i;
            $fields[]=$config['metric']==='sessions'?"COUNT(DISTINCT CASE WHEN {$pred} THEN ".$this->identity('s',true)." END) {$alias}":"COALESCE(SUM(CASE WHEN {$pred} THEN ".($use_daily?'e.hits':'1')." ELSE 0 END),0) {$alias}";
            $args=array_merge($args,$values);$steps[]=array('name'=>$goals[$id]['name'],'count'=>0);
        }
        if (!$fields) {throw new InvalidArgumentException('Empty funnel');}
        $row=self::query('SELECT '.implode(',',$fields).' FROM '.($use_daily?self::table('day_goals').' e':$this->from('goals',$config['metric']==='sessions'?array('s'):array())).' WHERE '.self::date_where(),array_merge($args,array($from,$to)))[0];
        foreach($steps as $i=>&$step) {$step['count']=(int)$row['step_'.$i];}unset($step);
        return array('config'=>$config,'steps'=>$steps);
    }
    /** Compare associative values irrespective of driver integer/string output and map ordering.
     * Lists retain order except where SQL explicitly uses a deterministic tie breaker.
     */
    public static function canonical($value) {
        if (!is_array($value)) {return is_int($value)?(string)$value:$value;}
        if (array_keys($value)!==range(0,count($value)-1)) {ksort($value);}
        foreach($value as &$item) {$item=self::canonical($item);}unset($item);
        return $value;
    }
    public static function benchmark($from,$to,$rules,$funnels) {
        $state=get_option(WPVS_Storage_V2::STATE,array());
        foreach(array('events','goals') as $kind) {
            if (empty($state['tables'][$kind]['done'])) {throw new RuntimeException('Complete the frozen-copy migration before benchmarking.');}
        }
        $tasks=array(
            'summary'=>function($r)use($from,$to){return $r->summary($from,$to);},
            'days'=>function($r)use($from,$to){return $r->daily($from,$to);},
            'goals'=>function($r)use($from,$to){return $r->goals($from,$to);},
            'pages'=>function($r)use($from,$to){return $r->pages($from,$to);},
            'traffic'=>function($r)use($from,$to){return $r->traffic($from,$to);},
            'recent'=>function($r)use($from,$to){return $r->recent($from,$to);}
        );
        foreach(array('device','browser','ref_domain','utm_source') as $field) {$tasks[$field]=function($r)use($field,$from,$to){return $r->breakdown($field,$from,$to);};}
        foreach($rules as $id=>$rule) {foreach(array('summary','daily','names') as $kind) {
            $tasks['virtual:'.$id.':'.$kind]=function($r)use($rule,$from,$to,$kind){return $r->virtual($rule,$from,$to,$kind);};
        }}
        foreach($funnels as $id=>$f) {$tasks['funnel:'.$id]=function($r)use($f,$rules,$from,$to){return $r->funnel($f,$rules,$from,$to);};}
        $old=new self(false);$new=new self(true);$roll=WPVS_Storage_Rollups::ready($from,$to)?new self(true,true):null;$out=array();$ok=true;
        foreach($tasks as $name=>$task) {
            $start=microtime(true);$a=$task($old);$old_ms=round((microtime(true)-$start)*1000,2);
            $start=microtime(true);$b=$task($new);$new_ms=round((microtime(true)-$start)*1000,2);
            $equal=self::canonical($a)===self::canonical($b);$ok=$ok&&$equal;
            $out[$name]=array('match'=>$equal,'legacy_ms'=>$old_ms,'compact_ms'=>$new_ms);
            if ($roll!==null) {
                $start=microtime(true);$c=$task($roll);$out[$name]['rollup_ms']=round((microtime(true)-$start)*1000,2);
                $out[$name]['rollup_match']=self::canonical($a)===self::canonical($c);
                $ok=$ok&&$out[$name]['rollup_match'];
            }
        }
        return array('from'=>$from,'to'=>$to,'all_match'=>$ok,'rollups_covered'=>$roll!==null,'reports'=>$out,'note'=>'Single pass; cache warmth and query order affect timings. Frozen verified copy only.');
    }
}
