<?php
if (!defined('ABSPATH')) {exit;}
require_once __DIR__.'/class-wpvs-storage-adapter.php';
/** Read-only analytical exports, separate from the lossless transfer format. */
final class WPVS_Analytics_Export {
    private static function string($value) {return is_string($value)?$value:'';}
    public static function page() {
        if (!current_user_can('manage_options')) {wp_die('Недостаточно прав',403);}
        $today=new DateTimeImmutable('now',wp_timezone());
        echo '<div class="wrap wpvs-wrap"><h1>Экспорт аналитики</h1><p>ZIP с агрегированными CSV, правилами целей и описанием методики. Не предназначен для обратного импорта.</p>';
        if (!class_exists('ZipArchive')) {echo '<p>На сервере требуется расширение PHP ZipArchive.</p></div>';return;}
        echo '<section class="wpvs-panel"><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('wpvs_export_analytics');
        echo '<input type="hidden" name="action" value="wpvs_export_analytics"><p><label>С <input type="date" name="from" required value="'.esc_attr($today->modify('-29 days')->format('Y-m-d')).'"></label> <label>По <input type="date" name="to" required value="'.esc_attr($today->format('Y-m-d')).'"></label></p>';
        echo '<p><label><input type="checkbox" name="detailed" value="1" checked> Детализация страниц и целей по дням</label></p><p><label><input type="checkbox" name="virtual" value="1" checked> Виртуальные цели и воронки</label></p>';
        echo '<p class="description">До 365 календарных дней. Расчёт выполняется на сервере и может занимать время. Идентификаторы посетителей и сеансов не включаются. Проверьте названия целей, URL и UTM перед передачей архива третьим лицам.</p><p><button class="button button-primary">Скачать ZIP для анализа</button></p></form></section></div>';
    }
    public static function valid_range($from,$to,$today) {
        if (!WPVS_Admin::valid_date($from)||!WPVS_Admin::valid_date($to)||$from>$to||$to>$today) {return false;}
        $a=new DateTimeImmutable($from,wp_timezone());$b=new DateTimeImmutable($to,wp_timezone());
        return $a->diff($b)->days<=364;
    }
    /** Neutralize spreadsheet formula injection; numeric metrics remain numeric. */
    public static function csv_cell($value) {
        if (!is_string($value)) {return $value;}
        return preg_match('/^[\x00-\x20]*[=+\-@]|\A[\t\r\n]/',$value)?"'".$value:$value;
    }
    private static function query($sql,$args) {
        global $wpdb;
        $rows=$wpdb->get_results($wpdb->prepare($sql,$args),ARRAY_A);
        if ($wpdb->last_error||!is_array($rows)) {throw new RuntimeException('Analytics query failed');}
        return $rows;
    }
    private static function check_db() {
        global $wpdb;
        if ($wpdb->last_error) {throw new RuntimeException('Analytics query failed');}
    }
    private static function csv($dir,$name,$columns,$batches,$zip) {
        $path=$dir.'/'.$name;$fh=fopen($path,'xb');
        if (!$fh) {throw new RuntimeException('Unable to create CSV');}
        try {
            if(fputcsv($fh,$columns,',','"','')===false){throw new RuntimeException('CSV write failed');}
            foreach($batches as $rows) {
                foreach($rows as $row) {
                    $line=array();
                    foreach($columns as $c) {$line[]=self::csv_cell($row[$c]??'');}
                    if(fputcsv($fh,$line,',','"','')===false){throw new RuntimeException('CSV write failed');}
                }
            }
        } finally {fclose($fh);}
        if (!$zip->addFile($path,$name)) {throw new RuntimeException('ZIP add failed');}
    }
    private static function ranges($from,$to) {
        $a=new DateTimeImmutable($from,wp_timezone());$b=new DateTimeImmutable($to,wp_timezone());
        while($a<=$b) {
            $end=$a->modify('+6 days');if($end>$b){$end=$b;}
            yield array($a->format('Y-m-d'),$end->format('Y-m-d'));$a=$end->modify('+1 day');
        }
    }
    private static function batches($sql,$from,$to,$daily=false) {
        if (!$daily) {yield self::query($sql,array($from,$to));return;}
        foreach(self::ranges($from,$to) as $range) {yield self::query($sql,$range);}
    }
    private static function json_file($zip,$name,$data) {
        $json=wp_json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if ($json===false||!$zip->addFromString($name,$json)) {throw new RuntimeException('JSON write failed');}
    }
    public static function build($dir,$from,$to,$detailed,$virtual) {
        $zip=new ZipArchive();$path=$dir.'/analytics.zip';
        if ($zip->open($path,ZipArchive::CREATE|ZipArchive::EXCL)!==true) {throw new RuntimeException('ZIP open failed');}
        $closed=false;
        try {
            $events=WPVS_Storage_Adapter::read_table('events',$from,$to);$goals=WPVS_Storage_Adapter::read_table('goals',$from,$to);
            $distinct='COUNT(DISTINCT COALESCE(visitor_key,visitor_hash)) visitors,COUNT(DISTINCT COALESCE(session_key,session_hash)) sessions';
            $where=' WHERE local_day BETWEEN %s AND %s';
            $specs=array(
                array('period.csv',array('views','visitors','sessions'),"SELECT COUNT(*) views,{$distinct} FROM {$events}{$where}",false),
                array('daily.csv',array('day','views','visitors','sessions'),"SELECT local_day day,COUNT(*) views,{$distinct} FROM {$events}{$where} GROUP BY local_day ORDER BY local_day",true),
                array('pages.csv',array('post_id','path','views','visitors','sessions'),"SELECT post_id,path,COUNT(*) views,{$distinct} FROM {$events}{$where} GROUP BY post_id,path ORDER BY views DESC",false),
                array('sources.csv',array('ref_domain','utm_source','utm_medium','utm_campaign','views','visitors','sessions'),"SELECT ref_domain,utm_source,utm_medium,utm_campaign,COUNT(*) views,{$distinct} FROM {$events}{$where} GROUP BY ref_domain,utm_source,utm_medium,utm_campaign ORDER BY views DESC",false),
                array('sources_daily.csv',array('day','ref_domain','utm_source','utm_medium','utm_campaign','views','visitors','sessions'),"SELECT local_day day,ref_domain,utm_source,utm_medium,utm_campaign,COUNT(*) views,{$distinct} FROM {$events}{$where} GROUP BY local_day,ref_domain,utm_source,utm_medium,utm_campaign ORDER BY local_day",true),
                array('devices_daily.csv',array('day','device','views','visitors','sessions'),"SELECT local_day day,device,COUNT(*) views,{$distinct} FROM {$events}{$where} GROUP BY local_day,device ORDER BY local_day",true),
                array('browsers_daily.csv',array('day','browser','views','visitors','sessions'),"SELECT local_day day,browser,COUNT(*) views,{$distinct} FROM {$events}{$where} GROUP BY local_day,browser ORDER BY local_day",true),
                array('goals_summary.csv',array('hits','visitors','sessions'),"SELECT COUNT(*) hits,{$distinct} FROM {$goals}{$where}",false),
                array('goals.csv',array('goal_name','hits','visitors','sessions'),"SELECT goal_name,COUNT(*) hits,{$distinct} FROM {$goals}{$where} GROUP BY goal_name ORDER BY hits DESC",false),
                array('goals_daily.csv',array('day','goal_name','hits','visitors','sessions'),"SELECT local_day day,goal_name,COUNT(*) hits,{$distinct} FROM {$goals}{$where} GROUP BY local_day,goal_name ORDER BY local_day",true)
            );
            if ($detailed) {
                $specs[]=array('pages_daily.csv',array('day','post_id','path','views','visitors','sessions'),"SELECT local_day day,post_id,path,COUNT(*) views,{$distinct} FROM {$events}{$where} GROUP BY local_day,post_id,path ORDER BY local_day",true);
                $specs[]=array('goals_by_page_daily.csv',array('day','post_id','path','goal_name','hits','visitors','sessions'),"SELECT local_day day,post_id,path,goal_name,COUNT(*) hits,{$distinct} FROM {$goals}{$where} GROUP BY local_day,post_id,path,goal_name ORDER BY local_day",true);
            }
            foreach($specs as $spec) {self::csv($dir,$spec[0],$spec[1],self::batches($spec[2],$from,$to,$spec[3]),$zip);}
            $traffic=WPVS_Traffic::query($from,$to);self::check_db();$rows=array();
            foreach($traffic['channels'] as $channel) {foreach($channel['sources'] as $source=>$n) {$rows[]=array('channel'=>$channel['key'],'source'=>$source,'sessions'=>$n);}}
            self::csv($dir,'traffic_channels.csv',array('channel','source','sessions'),array($rows),$zip);
            if ($virtual) {
                $rules=WPVS_Virtual_Goals::all();$funnels=WPVS_Funnels::all();
                self::json_file($zip,'virtual_goals_config.json',$rules);self::json_file($zip,'funnels_config.json',$funnels);
                $summary=array();$daily=array();$frows=array();
                foreach($rules as $id=>$rule) {
                    foreach(WPVS_Virtual_Goals::report($rule,$from,$to) as $row) {$summary[]=array_merge(array('id'=>$id,'name'=>$rule['name']),$row);}self::check_db();
                    foreach(WPVS_Virtual_Goals::report($rule,$from,$to,'daily') as $row) {$daily[]=array_merge(array('id'=>$id,'name'=>$rule['name']),$row);}self::check_db();
                }
                foreach($funnels as $id=>$f) {
                    $result=WPVS_Funnels::report($f,$rules,$from,$to);
                    if (!empty($result['error'])) {$frows[]=array('id'=>$id,'name'=>$f['name'],'metric'=>$f['metric'],'error'=>$result['error']);continue;}
                    foreach($result['steps'] as $i=>$step) {$frows[]=array('id'=>$id,'name'=>$f['name'],'metric'=>$f['metric'],'stage'=>$i+1,'goal'=>$step['name'],'count'=>$step['count']);}
                }
                self::csv($dir,'virtual_goals.csv',array('id','name','hits','visitors','sessions'),array($summary),$zip);
                self::csv($dir,'virtual_goals_daily.csv',array('id','name','day','hits','visitors','sessions'),array($daily),$zip);
                self::csv($dir,'funnels.csv',array('id','name','metric','stage','goal','count','error'),array($frows),$zip);
            }
            self::json_file($zip,'metadata.json',array('format'=>'wpvs-analytics-zip','schema'=>1,'plugin_version'=>WPVS_VERSION,'site'=>home_url('/'),'from'=>$from,'to'=>$to,'timezone'=>wp_timezone()->getName(),'exported_at_utc'=>gmdate('c'),'detailed'=>$detailed,'virtual'=>$virtual,'snapshot'=>'non-atomic live queries','includes_visitor_ids'=>false));
            $readme="WP Visit Stats: analytical export\n\nDates are WordPress local days, inclusive. Views and hits count registered rows, not independent operations. Visitors/sessions count distinct portable keys or legacy hashes; old raw reports use COALESCE(key,hash), virtual goals use COALESCE(NULLIF(key,''),hash). Never sum distinct counts across rows or days. Sources CSV describes pageviews and can overlap by session; traffic_channels.csv is first recorded pageview per session within the selected period. Virtual goals can overlap; their rules are included when selected. Funnels show independent counts, not ordered cohort conversion. Missing daily rows mean no recorded events for that group. CSV strings beginning with spreadsheet formula characters are prefixed with an apostrophe. This export is not a transactionally consistent snapshot: new events may arrive between queries. Data are aggregated and omit raw visitor/session/event IDs; review free-text paths and UTM before sharing. Not an import format.\n";
            if (!$zip->addFromString('README.txt',$readme)) {throw new RuntimeException('README write failed');}
            $closed=$zip->close();if (!$closed) {throw new RuntimeException('ZIP close failed');}
        } finally {if (!$closed) {@$zip->close();}}
        return $path;
    }
    public static function download() {
        if (!current_user_can('manage_options')) {wp_die('Недостаточно прав',403);}
        check_admin_referer('wpvs_export_analytics');
        $from=self::string(wp_unslash($_POST['from']??''));$to=self::string(wp_unslash($_POST['to']??''));
        if (!self::valid_range($from,$to,wp_date('Y-m-d'))) {wp_die('Неверный период (до 365 дней).',400);}
        if (!class_exists('ZipArchive')) {wp_die('Требуется PHP ZipArchive.');}
        $dir=rtrim(sys_get_temp_dir(),DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'wpvs-'.bin2hex(random_bytes(16));
        if (!mkdir($dir,0700)) {wp_die('Не удалось создать временную папку.');}
        $cleanup=function()use($dir){foreach(glob($dir.'/*')?:array() as $file){if(is_file($file)){@unlink($file);}}@rmdir($dir);};
        register_shutdown_function($cleanup);
        try {
            $path=self::build($dir,$from,$to,!empty($_POST['detailed']),!empty($_POST['virtual']));
            if (headers_sent()) {throw new RuntimeException('Response headers already sent');}
            nocache_headers();header('Content-Type: application/zip');header('Content-Disposition: attachment; filename="wpvs-analytics-'.$from.'_'.$to.'.zip"');
            header('Content-Length: '.filesize($path));readfile($path);
        } catch(Throwable $e) {error_log('WPVS analytics export: '.$e->getMessage());wp_die('Не удалось сформировать аналитический архив. Проверьте журнал PHP.');}
        finally {$cleanup();}
        exit;
    }
}
