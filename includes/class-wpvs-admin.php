<?php
if (!defined('ABSPATH')) { exit; }
require_once __DIR__.'/class-wpvs-storage-adapter.php';
require_once __DIR__.'/class-wpvs-migration-admin.php';
final class WPVS_Admin {
    private static $counts=array();
    private static $counts_loaded=false;
    public static function boot() {
        add_action('admin_menu',array(__CLASS__,'menu'));
        add_action('admin_enqueue_scripts',array(__CLASS__,'assets'));
        add_action('admin_post_wpvs_save_settings',array(__CLASS__,'save_settings'));
        add_action('admin_post_wpvs_save_virtual_goal',array('WPVS_Virtual_Goals','save'));
        add_action('admin_post_wpvs_save_funnel',array('WPVS_Funnels','save'));
        add_action('admin_post_wpvs_export_analytics',array('WPVS_Analytics_Export','download'));
        WPVS_Migration_Admin::boot();
        add_action('wp_ajax_wpvs_dashboard_report',array(__CLASS__,'ajax_dashboard'));
        add_action('restrict_manage_posts',array(__CLASS__,'list_period'));
        add_filter('the_posts',array(__CLASS__,'preload_counts'),10,2);
        add_action('load-edit.php',array(__CLASS__,'repair_old_attribution'));
        add_filter('posts_clauses',array(__CLASS__,'sort_clauses'),20,2);
        add_filter('manage_posts_columns',array(__CLASS__,'columns'));
        add_filter('manage_pages_columns',array(__CLASS__,'columns'));
        add_action('manage_posts_custom_column',array(__CLASS__,'cell'),10,2);
        add_action('manage_pages_custom_column',array(__CLASS__,'cell'),10,2);
        foreach (get_post_types(array('public'=>true,'show_ui'=>true),'names') as $type) {
            add_filter("manage_{$type}_posts_columns",array(__CLASS__,'columns'));
            add_filter("manage_edit-{$type}_sortable_columns",array(__CLASS__,'sortable'));
            add_action("manage_{$type}_posts_custom_column",array(__CLASS__,'cell'),10,2);
        }
    }
    public static function menu() {
        add_menu_page('WP Visit Stats','Статистика визитов','manage_options','wp-visit-stats',array(__CLASS__,'dashboard'),'dashicons-chart-line',65);
        add_submenu_page('wp-visit-stats','Цели','Цели','manage_options','wp-visit-stats-goals',array(__CLASS__,'goals'));
        add_submenu_page('wp-visit-stats','Виртуальные цели','Виртуальные цели','manage_options','wp-visit-stats-virtual-goals',array(__CLASS__,'virtual_goals'));
        add_submenu_page('wp-visit-stats','Воронки','Воронки','manage_options','wp-visit-stats-funnels',array('WPVS_Funnels','page'));
        add_submenu_page('wp-visit-stats','Экспорт аналитики','Экспорт аналитики','manage_options','wp-visit-stats-analytics-export',array('WPVS_Analytics_Export','page'));
        WPVS_Migration_Admin::menu();
        add_submenu_page('wp-visit-stats','Настройки','Настройки','manage_options','wp-visit-stats-settings',array(__CLASS__,'settings'));
        add_submenu_page('wp-visit-stats','Перенос данных','Перенос данных','manage_options','wp-visit-stats-transfer',array('WPVS_Transfer','page'));
    }
    public static function assets($hook) {
        $screen=get_current_screen();
        if (!$screen || ($screen->id!=='toplevel_page_wp-visit-stats' && strpos($screen->id,'_page_wp-visit-stats-')===false && $screen->base!=='edit')) { return; }
        wp_enqueue_style('wpvs-admin', WPVS_URL.'assets/admin.css',array(),WPVS_VERSION);
        if ($screen->id==='toplevel_page_wp-visit-stats') {
            wp_enqueue_script('wpvs-admin',WPVS_URL.'assets/admin.js',array(),WPVS_VERSION,true);
        }
    }
    private static function dates() {
        $now=new DateTimeImmutable('now',wp_timezone());
        $today=$now->format('Y-m-d');
        $start=$now->modify('-29 days')->format('Y-m-d');
        $raw_from=isset($_GET['wpvs_from'])?sanitize_text_field(wp_unslash($_GET['wpvs_from'])):'';
        $raw_to=isset($_GET['wpvs_to'])?sanitize_text_field(wp_unslash($_GET['wpvs_to'])):'';
        if (self::valid_date($raw_from) && self::valid_date($raw_to) && $raw_from <= $raw_to && $raw_to <= $today) {
            $min=$now->modify('-364 days')->format('Y-m-d');
            if ($raw_from >= $min && $raw_to >= $min) { return array($raw_from,$raw_to); }
        }
        return array($start,$today);
    }
    public static function valid_date($date) {
        if (!is_string($date)||!preg_match('/^\d{4}-\d\d-\d\d$/D',$date)) { return false; }
        $x=DateTimeImmutable::createFromFormat('!Y-m-d',$date,wp_timezone());
        return $x && $x->format('Y-m-d')===$date;
    }
    public static function columns($columns) {
        $columns['wpvs_visitors']='Посетители';
        $columns['wpvs_views']='Просмотры';
        return $columns;
    }
    public static function sortable($columns) {
        $columns['wpvs_visitors']='wpvs_visitors';
        $columns['wpvs_views']='wpvs_views';
        return $columns;
    }
    public static function list_period($post_type) {
        if (!in_array($post_type,get_post_types(array('public'=>true,'show_ui'=>true),'names'),true)) { return; }
        list($from,$to)=self::dates();
        echo '<label for="wpvs_from" class="screen-reader-text">Дата статистики с</label>';
        echo '<input type="date" id="wpvs_from" name="wpvs_from" value="'.esc_attr($from).'" title="Статистика с" />';
        echo '<label for="wpvs_to" class="screen-reader-text">Дата статистики по</label>';
        echo '<input type="date" id="wpvs_to" name="wpvs_to" value="'.esc_attr($to).'" title="Статистика по" />';
        echo '<span class="wpvs-range-label">Статистика материалов</span>';
    }
    /** Restores links between historical pageviews and published posts in small batches. */
    public static function repair_old_attribution() {
        if (WPVS_Storage_Adapter::compact() || !current_user_can('edit_posts')) {return;}
        // Low-bounded repair, performed before the list query so counts and sorting agree.
        $cursor=(int)get_option('wpvs_attribution_cursor_v101',PHP_INT_MAX);
        if ($cursor===0) {return;} // The existing historical scan finished.
        $result=WPVS_Core::repair_attribution_batch($cursor,150);
        if ($result['cursor']!==$cursor) {
            update_option('wpvs_attribution_cursor_v101',$result['cursor'],false);
        }
    }
    private static function permalink_paths($id) {
        $url=get_permalink($id);
        if (!$url || wp_parse_url($url,PHP_URL_QUERY)) {return array();}
        $path=wp_parse_url($url,PHP_URL_PATH) ?: '/';
        $decoded=rawurldecode($path);
        $encoded=implode('/',array_map('rawurlencode',explode('/',$decoded)));
        $variants=array();
        foreach (array($path,$decoded,$encoded) as $variant) {
            $base=rtrim($variant,'/');
            if ($base==='') {$base='/';}
            $variants[]=$base;
            if ($base!=='/') {$variants[]=$base.'/';}
        }
        return array_values(array_unique($variants));
    }
    private static function load_counts($posts) {
        $ids=array();
        foreach ((array)$posts as $p) {
            if (is_object($p) && isset($p->ID)) {$ids[]=(int)$p->ID;}
        }
        $ids=array_values(array_unique(array_filter($ids)));
        if (!$ids) {return;}
        global $wpdb;
        list($from,$to)=self::dates();
        try {WPVS_Storage_Adapter::require_hot($from,$to);}catch(RuntimeException $e){self::$counts=array();self::$counts_loaded=true;return;}
        // Include legacy rows that were recorded with post_id=0. CASE maps them
        // to exactly one public permalink and counts distinct visitors correctly.
        $path_owner=array();
        foreach ($ids as $id) {
            foreach (self::permalink_paths($id) as $path) {
                if (!isset($path_owner[$path])) {$path_owner[$path]=$id;}
            }
        }
        $args=array();
        $by_id=array();
        foreach ($path_owner as $path=>$id) {
            if (!isset($by_id[$id])) {$by_id[$id]=array();}
            $by_id[$id][]=$path;
        }
        $case=$by_id ? 'CASE' : 'post_id';
        foreach ($by_id as $id=>$paths) {
            $case.=' WHEN post_id=0 AND path IN ('.implode(',',array_fill(0,count($paths),'%s')).') THEN %d';
            $args=array_merge($args,$paths,array($id));
        }
        if ($by_id) {$case.=' ELSE post_id END';}
        $sql='SELECT '.$case.' effective_id, COUNT(*) views, COUNT(DISTINCT COALESCE(visitor_key,visitor_hash)) visitors FROM '.WPVS_Storage_Adapter::read_table('events',$from,$to).
            ' WHERE local_day BETWEEN %s AND %s AND (post_id IN ('.implode(',',array_fill(0,count($ids),'%d')).')';
        $args=array_merge($args,array($from,$to),$ids);
        if ($path_owner) {
            $sql.=' OR (post_id=0 AND path IN ('.implode(',',array_fill(0,count($path_owner),'%s')).'))';
            $args=array_merge($args,array_keys($path_owner));
        }
        $sql.=') GROUP BY effective_id';
        $rows=$wpdb->get_results($wpdb->prepare($sql,...$args),ARRAY_A);
        self::$counts=array();
        foreach ((array)$rows as $row) {
            $id=(int)$row['effective_id'];
            self::$counts[$id]=array('views'=>(int)$row['views'],'visitors'=>(int)$row['visitors']);
        }
        self::$counts_loaded=true;
    }
    public static function preload_counts($posts,$query) {
        if (!is_admin() || !$query->is_main_query() || !$posts || !function_exists('get_current_screen')) {return $posts;}
        $screen=get_current_screen();
        if (!$screen || $screen->base!=='edit') {return $posts;}
        self::load_counts($posts);
        return $posts;
    }
    public static function cell($column,$post_id) {
        if ($column!=='wpvs_visitors' && $column!=='wpvs_views') {return;}
        // Some admin queries suppress the_posts or run before the screen is ready.
        // Read the current list on first render, not one SQL query per table cell.
        if (!self::$counts_loaded) {
            global $wp_query;
            $posts=isset($wp_query->posts) && is_array($wp_query->posts) ? $wp_query->posts : array();
            if (!$posts) {$posts=array((object)array('ID'=>(int)$post_id));}
            self::load_counts($posts);
        }
        list($from,$to)=self::dates();
        try {WPVS_Storage_Adapter::require_hot($from,$to);}catch(RuntimeException $e){echo '— (архив)';return;}
        $metric=$column==='wpvs_views'?'views':'visitors';
        echo '<span class="wpvs-numeric">'.esc_html(number_format_i18n((int)(self::$counts[$post_id][$metric]??0))).'</span>';
    }
    public static function sort_clauses($clauses,$query) {
        if (!is_admin() || !$query->is_main_query() || !function_exists('get_current_screen')) {return $clauses;}
        $screen=get_current_screen();
        if (!$screen || $screen->base!=='edit') {return $clauses;}
        $order_by=$query->get('orderby');
        if (!in_array($order_by,array('wpvs_visitors','wpvs_views'),true)) {return $clauses;}
        list($from,$to)=self::dates();
        global $wpdb;
        $field=$order_by==='wpvs_visitors'?'visitors':'views';
        $direction=strtoupper((string)$query->get('order'))==='ASC'?'ASC':'DESC';
        try {WPVS_Storage_Adapter::require_hot($from,$to);}catch(RuntimeException $e){return $clauses;}
        $table=WPVS_Storage_Adapter::read_table('events',$from,$to);
        $subquery=$wpdb->prepare('SELECT post_id, COUNT(*) views, COUNT(DISTINCT visitor_hash) visitors FROM '.$table.' WHERE local_day BETWEEN %s AND %s GROUP BY post_id',$from,$to);
        $clauses['join'].=' LEFT JOIN ('.$subquery.') wpvs_summary ON '.$wpdb->posts.'.ID = wpvs_summary.post_id ';
        $clauses['orderby']='COALESCE(wpvs_summary.'.$field.',0) '.$direction.', '.$wpdb->posts.'.ID DESC';
        return $clauses;
    }
    private static function summary($from,$to) {
        if (WPVS_Storage_Adapter::compact()) {return WPVS_Storage_Adapter::reader()->summary($from,$to);}
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT COUNT(DISTINCT COALESCE(visitor_key,visitor_hash)) visitors, COUNT(DISTINCT COALESCE(session_key,session_hash)) sessions, COUNT(*) views FROM '.WPVS_Storage_Adapter::read_table('events',$from,$to).' WHERE local_day BETWEEN %s AND %s',$from,$to),ARRAY_A);
    }
    private static function by_day($from,$to) {
        global $wpdb;
        if (WPVS_Storage_Adapter::compact()) {
            $rows=WPVS_Storage_Adapter::reader()->daily($from,$to);
            foreach($rows as &$row) {$row['local_day']=$row['day'];}unset($row);
        } else {$rows=$wpdb->get_results($wpdb->prepare('SELECT local_day, COUNT(DISTINCT COALESCE(visitor_key,visitor_hash)) visitors, COUNT(DISTINCT COALESCE(session_key,session_hash)) sessions, COUNT(*) views FROM '.WPVS_Storage_Adapter::read_table('events',$from,$to).' WHERE local_day BETWEEN %s AND %s GROUP BY local_day ORDER BY local_day ASC',$from,$to),ARRAY_A);}
        $indexed=array(); foreach($rows as $row){ $indexed[$row['local_day']]=$row; }
        $days=array(); $dt=new DateTimeImmutable($from,wp_timezone()); $end=new DateTimeImmutable($to,wp_timezone());
        for($i=0;$dt<=$end && $i<365;$i++,$dt=$dt->modify('+1 day')){
            $date=$dt->format('Y-m-d');
            $days[]=array('date'=>$date,'visitors'=>(int)($indexed[$date]['visitors']??0),'sessions'=>(int)($indexed[$date]['sessions']??0),'views'=>(int)($indexed[$date]['views']??0));
        }
        return $days;
    }
    private static function top_pages($from,$to) {
        if (WPVS_Storage_Adapter::compact()) {return WPVS_Storage_Adapter::reader()->pages($from,$to);}
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare('SELECT post_id, COUNT(DISTINCT COALESCE(visitor_key,visitor_hash)) visitors, COUNT(*) views FROM '.WPVS_Storage_Adapter::read_table('events',$from,$to).' WHERE local_day BETWEEN %s AND %s AND post_id > 0 GROUP BY post_id ORDER BY views DESC LIMIT 20',$from,$to),ARRAY_A);
    }
    private static function breakdown($field,$from,$to) {
        if (WPVS_Storage_Adapter::compact()) {return WPVS_Storage_Adapter::reader()->breakdown($field,$from,$to);}
        global $wpdb;
        if (!in_array($field,array('device','browser','ref_domain','utm_source'),true)) {return array();}
        return $wpdb->get_results($wpdb->prepare('SELECT '.$field.' label, COUNT(*) views FROM '.WPVS_Storage_Adapter::read_table('events',$from,$to).' WHERE local_day BETWEEN %s AND %s GROUP BY '.$field.' ORDER BY views DESC LIMIT 8',$from,$to),ARRAY_A);
    }
    private static function recent($from,$to) {
        if (WPVS_Storage_Adapter::compact()) {return WPVS_Storage_Adapter::reader()->recent($from,$to);}
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare('SELECT created_at, post_id, path, ref_domain, device, browser FROM '.WPVS_Storage_Adapter::read_table('events',$from,$to).' WHERE local_day BETWEEN %s AND %s ORDER BY id DESC LIMIT 20',$from,$to),ARRAY_A);
    }
    public static function dashboard() {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Недостаточно прав.')); }
        list($from,$to)=self::dates();
        echo '<div class="wrap wpvs-wrap"><h1>WP Visit Stats</h1><p class="description">Собственная резервная аналитика WordPress. Данные хранятся на этом сайте и не зависят от Яндекс Метрики.</p>';
        echo '<form method="get" class="wpvs-filter"><input type="hidden" name="page" value="wp-visit-stats" />';
        echo '<label>С <input type="date" required name="wpvs_from" value="'.esc_attr($from).'" /></label> <label>По <input type="date" required name="wpvs_to" value="'.esc_attr($to).'" /></label> ';
        echo '<button type="submit" class="button button-primary">Показать</button> ';
        $today=(new DateTimeImmutable('now',wp_timezone()))->format('Y-m-d');
        $today_url=add_query_arg(array('page'=>'wp-visit-stats','wpvs_from'=>$today,'wpvs_to'=>$today),admin_url('admin.php'));
        echo '<a class="button'.($from===$today && $to===$today?' button-primary':'').'" href="'.esc_url($today_url).'">Сегодня</a> ';
        foreach (array(7,30,90) as $count) {
            $dt=new DateTimeImmutable('now',wp_timezone());
            $url=add_query_arg(array('page'=>'wp-visit-stats','wpvs_from'=>$dt->modify('-'.($count-1).' days')->format('Y-m-d'),'wpvs_to'=>$dt->format('Y-m-d')),admin_url('admin.php'));
            echo '<a class="button" href="'.esc_url($url).'">'.$count.' дней</a> ';
        }
        echo '</form>';
        echo '<p><a class="button" href="'.esc_url(admin_url('admin.php?page=wp-visit-stats-funnels')).'">Настроить воронки</a> <button type="button" class="button" id="wpvs-report-refresh">Пересчитать статистику</button></p>';
        echo '<div id="wpvs-dashboard-report" data-url="'.esc_url(admin_url('admin-ajax.php')).'" data-nonce="'.esc_attr(wp_create_nonce('wpvs_dashboard_report')).'" data-from="'.esc_attr($from).'" data-to="'.esc_attr($to).'">';
        if (isset($_GET['wpvs_sync']) && $_GET['wpvs_sync']==='1') {
            try {self::dashboard_report($from,$to,false);} catch (RuntimeException $e) {echo '<p>Не удалось рассчитать статистику. Проверьте журнал MySQL.</p>';}
        } else {
            echo '<p role="status">Загрузка отчётов за выбранный период…</p><noscript><p><a href="'.esc_url(add_query_arg(array('page'=>'wp-visit-stats','wpvs_from'=>$from,'wpvs_to'=>$to,'wpvs_sync'=>1),admin_url('admin.php'))).'">Загрузить без JavaScript</a></p></noscript>';
        }
        echo '</div></div>';
    }
    public static function ajax_dashboard() {
        if (!current_user_can('manage_options')) {wp_send_json_error(array('message'=>'Недостаточно прав'),403);}
        check_ajax_referer('wpvs_dashboard_report','nonce');
        list($from,$to)=self::dates();
        ob_start();
        try {
            self::dashboard_report($from,$to,isset($_GET['refresh']) && $_GET['refresh']==='1');
            $html=ob_get_clean();
        } catch (RuntimeException $e) {
            ob_end_clean();
            wp_send_json_error(array('message'=>'Не удалось рассчитать статистику. Проверьте журнал MySQL.'),500);
            return;
        }
        wp_send_json_success(array('html'=>$html));
    }
    /** Cache report results, not raw events or HTML. Bounded to the last four ranges. */
    private static function dashboard_snapshot($from,$to,$refresh) {
        WPVS_Storage_Adapter::require_hot($from,$to);
        global $wpdb;
        $rules=WPVS_Virtual_Goals::all();
        $funnels=WPVS_Funnels::all();
        $key=hash('sha256',serialize(array(WPVS_VERSION,WPVS_Storage_Adapter::compact(),$from,$to,$rules,$funnels,wp_timezone()->getName())));
        $cache=get_transient('wpvs_dashboard_cache_v112');
        if (!is_array($cache)) {$cache=array();}
        if (!$refresh && isset($cache[$key]) && time()-$cache[$key]['generated']<300) {return $cache[$key];}
        $data=array('timings'=>array());
        $tasks=array(
            'summary'=>function()use($from,$to){return self::summary($from,$to);},
            'days'=>function()use($from,$to){return self::by_day($from,$to);},
            'funnels'=>function()use($from,$to,$rules,$funnels){return WPVS_Funnels::pinned_reports($from,$to,$rules,$funnels);},
            'goals'=>function()use($from,$to){return WPVS_Goals::overview_top($from,$to,12);},
            'pages'=>function()use($from,$to){return self::top_pages($from,$to);},
            'traffic'=>function()use($from,$to){return WPVS_Traffic::query($from,$to);},
            'recent'=>function()use($from,$to){return self::recent($from,$to);}
        );
        foreach(array('device','browser','ref_domain','utm_source') as $field) {
            $tasks[$field]=function()use($from,$to,$field){return self::breakdown($field,$from,$to);};
        }
        WPVS_Storage_Adapter::snapshot(function()use(&$data,$tasks,$wpdb){
        foreach($tasks as $name=>$task) {
            $start=microtime(true);
            $data[$name]=$task();
            $data['timings'][$name]=round((microtime(true)-$start)*1000,1);
            if ($wpdb->last_error) {throw new RuntimeException('WPVS report query failed: '.$name);}
        }
        });
        // Metadata only; do not COUNT(*) just to estimate physical storage.
        $data['storage']=array();
        foreach(WPVS_Storage_Adapter::storage_tables() as $table) {
            $row=$wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s',$wpdb->esc_like($table)),ARRAY_A);
            if (is_array($row) && isset($row['Data_length'],$row['Index_length'])) {
                $data['storage'][]=array('name'=>$table,'data'=>(int)$row['Data_length'],'indexes'=>(int)$row['Index_length']);
            }
        }
        $data['generated']=time();
        unset($cache[$key]);
        $cache[$key]=$data;
        $cache=array_slice($cache,-4,null,true);
        set_transient('wpvs_dashboard_cache_v112',$cache,600);
        return $data;
    }
    private static function dashboard_report($from,$to,$refresh) {
        if (WPVS_Storage_Adapter::compact()&&class_exists('WPVS_Storage_Archive')) {
            $cold=WPVS_Storage_Archive::archived_days($from,$to);
            if ($cold) {
                echo '<section class="wpvs-panel"><h2>Архивные даты</h2><p>Полный отчёт недоступен: восстановите детализацию всех архивных дней выбранного периода. Ниже только сохранённые дневные показатели архивных дат, не итоги периода.</p><table class="widefat striped"><thead><tr><th>Дата</th><th>Просмотры</th><th>Посетители (день)</th><th>Сеансы (день)</th><th>Цели</th></tr></thead><tbody>';
                foreach($cold as $r) {echo '<tr><td>'.esc_html($r['local_day']).'</td><td>'.esc_html($r['summary']['events']['hits']).'</td><td>'.esc_html($r['summary']['events']['visitors']).'</td><td>'.esc_html($r['summary']['events']['sessions']).'</td><td>'.esc_html($r['summary']['goals']['hits']).'</td></tr>';}
                echo '</tbody></table><p>Дневные уникальные значения не суммируются. Сводка за весь период, воронки, источники и экспорт требуют восстановления.</p></section>';return;
            }
        }
        $snapshot=self::dashboard_snapshot($from,$to,$refresh);
        $summary=$snapshot['summary'];$days=$snapshot['days'];
        echo '<p class="description">Отчёт рассчитан: '.esc_html(wp_date('d.m.Y H:i:s',$snapshot['generated'])).'. Кеш до 5 минут.</p>';
        echo '<div class="wpvs-kpis">';
        foreach (array('visitors'=>'Посетители','sessions'=>'Сеансы','views'=>'Просмотры страниц') as $key=>$label) {
            echo '<div class="wpvs-kpi"><span>'.esc_html($label).'</span><strong>'.esc_html(number_format_i18n((int)($summary[$key]??0))).'</strong></div>';
        }
        echo '</div>';
        WPVS_Funnels::render_pinned($snapshot['funnels']);
        echo '<section class="wpvs-panel"><div class="wpvs-panel-top"><h2>Динамика</h2><div class="wpvs-segments" role="group" aria-label="Показатель графика">';
        echo '<button type="button" class="button is-active" data-wpvs-metric="visitors">Посетители</button>';
        echo '<button type="button" class="button" data-wpvs-metric="sessions">Сеансы</button>';
        echo '<button type="button" class="button" data-wpvs-metric="views">Просмотры</button>';
        echo '</div></div><div id="wpvs-chart" data-chart="'.esc_attr(wp_json_encode($days)).'" role="img" aria-label="Динамика статистики по дням"></div>';
        echo '<details class="wpvs-chart-data"><summary>Числа по дням</summary><table class="widefat striped"><thead><tr><th>Дата</th><th>Посетители</th><th>Сеансы</th><th>Просмотры</th></tr></thead><tbody>';
        foreach ($days as $d) {echo '<tr><td>'.esc_html($d['date']).'</td><td>'.(int)$d['visitors'].'</td><td>'.(int)$d['sessions'].'</td><td>'.(int)$d['views'].'</td></tr>';}
        echo '</tbody></table></details></section>';
        $goals=$snapshot['goals'];
        echo '<section class="wpvs-panel"><div class="wpvs-panel-top"><h2>Цели</h2><a class="button" href="'.esc_url(add_query_arg(array('page'=>'wp-visit-stats-goals','wpvs_from'=>$from,'wpvs_to'=>$to),admin_url('admin.php'))).'">Подробный отчёт</a></div>';
        echo '<p class="description">Вызовы целей на сайте: события WP Visit Stats и зеркалированные вызовы JavaScript API Метрики. Это не подтверждение успешной обработки события Яндексом.</p>';
        if (!$goals) {echo '<p>За выбранный период целей пока нет.</p>';} else {
            echo '<table class="widefat striped"><thead><tr><th>Цель</th><th>Достижения</th><th>Сеансы</th><th>Посетители</th></tr></thead><tbody>';
            foreach(array_slice($goals,0,12) as $g) {echo '<tr><td>'.esc_html($g['goal_name']).'</td><td>'.esc_html(number_format_i18n((int)$g['hits'])).'</td><td>'.esc_html(number_format_i18n((int)$g['sessions'])).'</td><td>'.esc_html(number_format_i18n((int)$g['visitors'])).'</td></tr>';}
            echo '</tbody></table>';
        }
        echo '</section>';
        echo '<section class="wpvs-panel"><h2>Посещаемость материалов</h2><table class="widefat striped"><thead><tr><th>Материал</th><th>Посетители</th><th>Просмотры</th></tr></thead><tbody>';
        foreach ($snapshot['pages'] as $item) {
            $id=(int)$item['post_id'];
            $title=get_the_title($id) ?: 'Материал #'.$id;
            $link=get_edit_post_link($id);
            echo '<tr><td>'.($link?'<a href="'.esc_url($link).'">'.esc_html($title).'</a>':esc_html($title)).'</td><td>'.esc_html(number_format_i18n((int)$item['visitors'])).'</td><td>'.esc_html(number_format_i18n((int)$item['views'])).'</td></tr>';
        }
        echo '</tbody></table></section>';
        // Sessions are assigned by the first registered hit in each session,
        // not by each pageview referrer (which would count internal navigation).
        $traffic=$snapshot['traffic'];
        echo '<section class="wpvs-panel wpvs-sources"><div class="wpvs-panel-top"><h2>Источники трафика</h2><span class="wpvs-sources-total">'.esc_html(number_format_i18n($traffic['total'])).' сеансов</span></div>';
        echo '<p class="description">Канал определяется по UTM-меткам и источнику первого зафиксированного просмотра сеанса. Данные за выбранный период, включая ранее накопленную историю.</p>';
        if (!$traffic['total']) {
            echo '<p class="wpvs-empty">За выбранный период пока нет сеансов.</p>';
        } else {
            echo '<div class="wpvs-source-list">';
            foreach ($traffic['channels'] as $channel) {
                $n=(int)$channel['sessions'];
                if (!$n) {continue;}
                $share=100*$n/$traffic['total'];
                $width=max(0,min(100,$share));
                echo '<div class="wpvs-source"><div class="wpvs-source-head"><strong>'.esc_html($channel['title']).'</strong><span>'.esc_html(number_format_i18n($n)).' сеансов · '.esc_html(number_format_i18n($share,1)).'%</span></div>';
                echo '<div class="wpvs-source-bar" role="meter" aria-label="'.esc_attr($channel['title']).'" aria-valuemin="0" aria-valuemax="100" aria-valuenow="'.esc_attr(round($width,1)).'"><span class="wpvs-source-fill wpvs-source-'.esc_attr($channel['key']).'" style="width:'.esc_attr(round($width,2)).'%"></span></div>';
                if (!empty($channel['sources']) && $channel['key']!=='direct') {
                    echo '<details class="wpvs-source-details"><summary>Показать источники</summary><table class="widefat striped"><thead><tr><th>Источник</th><th>Сеансы</th></tr></thead><tbody>';
                    foreach (array_slice($channel['sources'],0,15,true) as $source=>$count) {
                        echo '<tr><td>'.esc_html($source).'</td><td>'.esc_html(number_format_i18n((int)$count)).'</td></tr>';
                    }
                    echo '</tbody></table></details>';
                }
                echo '</div>';
            }
            echo '</div>';
        }
        echo '<p class="wpvs-small">Прямые заходы также включают переходы без переданного браузером Referrer. UTM-разметка может переопределять канал; поиск и соцсети определяются по известным доменам. Классификация старых событий не требует миграции БД.</p></section>';
        echo '<div class="wpvs-breakdowns">';
        foreach (array('device'=>'Устройства','browser'=>'Браузеры','ref_domain'=>'Домены Referrer (все просмотры)','utm_source'=>'UTM source') as $field=>$label) {
            echo '<section class="wpvs-panel"><h2>'.esc_html($label).'</h2><table class="widefat striped"><tbody>';
            foreach ($snapshot[$field] as $row) {
                echo '<tr><td>'.esc_html($row['label'] ?: (in_array($field,array('device','browser'),true)?'Не определено':'Прямые / не указано')).'</td><td class="wpvs-numeric">'.esc_html(number_format_i18n((int)$row['views'])).'</td></tr>';
            }
            echo '</tbody></table></section>';
        }
        echo '</div>';
        echo '<section class="wpvs-panel"><h2>Последние просмотры</h2><p>Без IP, полного User-Agent и идентификаторов посетителей. URL без GET-параметров.</p>';
        echo '<table class="widefat striped"><thead><tr><th>Время (UTC)</th><th>Страница</th><th>Источник</th><th>Устройство</th><th>Браузер</th></tr></thead><tbody>';
        foreach ($snapshot['recent'] as $row) {
            echo '<tr><td>'.esc_html($row['created_at']).'</td><td>'.esc_html($row['path']).'</td><td>'.esc_html($row['ref_domain']?:'—').'</td><td>'.esc_html($row['device']).'</td><td>'.esc_html($row['browser']).'</td></tr>';
        }
        echo '</tbody></table></section>';
        echo '<p class="wpvs-small">Уникальные посетители определяются по first-party cookie, сеансы — по 30 минутам отсутствия активности. Данные включают только успешно зарегистрированные браузерные просмотры. Отчёт не является полной заменой Яндекс Метрики.</p>';
        echo '<p><a href="'.esc_url(admin_url('admin.php?page=wp-visit-stats-settings')).'">Настройки</a> · <a target="_blank" rel="noopener noreferrer" href="https://ворд-пресс.рф/solutions/wp-visit-stats-wordpress-setup/">Инструкция</a></p>';
        echo '<details class="wpvs-panel"><summary>Диагностика расчёта отчёта</summary><table class="widefat striped"><thead><tr><th>Блок</th><th>Время расчёта, мс</th></tr></thead><tbody>';
        foreach($snapshot['timings'] as $key=>$ms) {echo '<tr><td>'.esc_html($key).'</td><td>'.esc_html(number_format_i18n($ms,1)).'</td></tr>';}
        echo '</tbody></table><p>Время последнего расчёта, не время загрузки кешированного отчёта.</p>';
        echo '<h3>Физический объём таблиц MySQL</h3>';
        if (empty($snapshot['storage'])) {echo '<p>Метаданные таблиц недоступны.</p>';} else {
            echo '<table class="widefat striped"><thead><tr><th>Таблица</th><th>Данные, МиБ</th><th>Индексы, МиБ</th><th>Всего, МиБ</th></tr></thead><tbody>';
            foreach($snapshot['storage'] as $s) {echo '<tr><td>'.esc_html($s['name']).'</td><td>'.esc_html(number_format_i18n($s['data']/1048576,1)).'</td><td>'.esc_html(number_format_i18n($s['indexes']/1048576,1)).'</td><td>'.esc_html(number_format_i18n(($s['data']+$s['indexes'])/1048576,1)).'</td></tr>';}
            echo '</tbody></table><p>Приблизительные значения MySQL по метаданным таблиц.</p>';
        }
        echo '</details>';
    }
    public static function virtual_goals() {
        if (!current_user_can('manage_options')) { wp_die('Недостаточно прав',403); }
        list($from,$to)=self::dates();
        try {WPVS_Storage_Adapter::require_hot($from,$to);}catch(RuntimeException $e){echo '<div class="wrap"><p>Период содержит архивные даты. Восстановите детализацию или выберите другой период.</p><p><a href="'.esc_url(admin_url('admin.php?page=wp-visit-stats')).'">К статистике</a></p></div>';return;}
        WPVS_Virtual_Goals::render($from,$to);
    }
    public static function goals() {
        if (!current_user_can('manage_options')) {wp_die(esc_html__('Недостаточно прав.'));}
        list($from,$to)=self::dates();
        try {WPVS_Storage_Adapter::require_hot($from,$to);}catch(RuntimeException $e){echo '<div class="wrap"><p>Период содержит архивные даты. Восстановите детализацию или выберите другой период.</p><p><a href="'.esc_url(admin_url('admin.php?page=wp-visit-stats')).'">К статистике</a></p></div>';return;}
        $raw=isset($_GET['wpvs_goal'])?sanitize_text_field(wp_unslash($_GET['wpvs_goal'])):'';
        $selected=WPVS_Goals::valid_goal($raw)?$raw:'';
        $items=WPVS_Goals::overview($from,$to);
        echo '<div class="wrap wpvs-wrap"><h1>WP Visit Stats — цели</h1><p><a class="button" href="'.esc_url(admin_url('admin.php?page=wp-visit-stats-virtual-goals')).'">Виртуальные цели по правилам</a></p>';
        echo '<p class="description">Учитываются события, полученные нашим сервером, а не подтверждённые конверсии Яндекс Метрики. Уникальность сеансов и посетителей — по cookie WP Visit Stats.</p>';
        echo '<form class="wpvs-filter" method="get"><input type="hidden" name="page" value="wp-visit-stats-goals" />';
        echo '<label>С <input type="date" name="wpvs_from" value="'.esc_attr($from).'" required /></label>';
        echo '<label>По <input type="date" name="wpvs_to" value="'.esc_attr($to).'" required /></label>';
        echo '<label>Цель <select name="wpvs_goal"><option value="">Все</option>';
        foreach($items as $g) {echo '<option value="'.esc_attr($g['goal_name']).'" '.selected($selected,$g['goal_name'],false).'>'.esc_html($g['goal_name']).'</option>';}
        echo '</select></label><button class="button button-primary">Показать</button></form>';
        echo '<section class="wpvs-panel"><h2>Достижения за период</h2><table class="widefat striped"><thead><tr><th>Цель</th><th>Достижения</th><th>Сеансы</th><th>Посетители</th><th>Последнее событие (UTC)</th></tr></thead><tbody>';
        foreach ($items as $g) {echo '<tr><td>'.esc_html($g['goal_name']).'</td><td>'.esc_html(number_format_i18n((int)$g['hits'])).'</td><td>'.esc_html(number_format_i18n((int)$g['sessions'])).'</td><td>'.esc_html(number_format_i18n((int)$g['visitors'])).'</td><td>'.esc_html($g['last_hit']).'</td></tr>';}
        if (!$items) {echo '<tr><td colspan="5">События не обнаружены.</td></tr>';}
        echo '</tbody></table></section>';
        echo '<section class="wpvs-panel"><h2>Способ регистрации</h2><table class="widefat striped"><thead><tr><th>Источник</th><th>Счётчик Метрики</th><th>События</th></tr></thead><tbody>';
        foreach(WPVS_Goals::by_source($from,$to) as $source) {echo '<tr><td>'.esc_html($source['source']==='metrika'?'Зеркалирование Метрики':'Собственное событие').'</td><td>'.esc_html($source['counter_id'] ?: '—').'</td><td>'.esc_html(number_format_i18n((int)$source['hits'])).'</td></tr>';}
        echo '</tbody></table></section>';
        echo '<section class="wpvs-panel"><h2>Динамика целей по дням</h2><table class="widefat striped"><thead><tr><th>Дата</th><th>Достижения</th><th>Сеансы с целью</th></tr></thead><tbody>';
        foreach(WPVS_Goals::by_day($from,$to,$selected) as $day) {echo '<tr><td>'.esc_html($day['day']).'</td><td>'.esc_html(number_format_i18n((int)$day['hits'])).'</td><td>'.esc_html(number_format_i18n((int)$day['sessions'])).'</td></tr>';}
        echo '</tbody></table><p class="description">При выборе «Все» число сеансов считается уникально за день по всем целям, а не суммируется по отдельным целям.</p></section>';
        echo '<p><a href="'.esc_url(admin_url('admin.php?page=wp-visit-stats-settings')).'">Настройки целей и зеркалирования</a></p></div>';
    }
    public static function settings() {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Недостаточно прав.')); }
        $o=WPVS_Core::options();
        echo '<div class="wrap wpvs-wrap"><h1>WP Visit Stats — настройки</h1>';
        if (isset($_GET['updated'])) {echo '<div class="notice notice-success"><p>Настройки сохранены.</p></div>';}
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="wpvs_save_settings" />';
        wp_nonce_field('wpvs_save_settings');
        echo '<table class="form-table" role="presentation">';
        $flags=array('enabled'=>'Включить сбор статистики','exclude_logged_in'=>'Не учитывать авторизованных пользователей','exclude_bots'=>'Исключать известные боты','respect_dnt'=>'Уважать сигнал Do Not Track','consent_required'=>'Собирать статистику только после согласия пользователя', 'goal_tracking'=>'Учитывать цели WP Visit Stats', 'mirror_metrika'=>'Зеркалировать вызовы ym(..., reachGoal, ...) из Яндекс Метрики');
        foreach ($flags as $key=>$label) {
            echo '<tr><th scope="row">'.esc_html($label).'</th><td><label><input type="checkbox" name="'.esc_attr($key).'" value="1" '.checked(!empty($o[$key]),true,false).' /> Включено</label></td></tr>';
        }
        if (WPVS_Storage_Adapter::compact()&&class_exists('WPVS_Storage_Archive')) {
            $p=WPVS_Storage_Archive::policy();
            if (get_option(WPVS_Storage_Archive::POLICY,false)===false) {$p['days']=(int)$o['retention_days'];}
            echo '<tr><th scope="row">Хранение компактных событий (тестовый режим)</th><td><select name="wpvs_v2_retention_mode">';
            foreach(array('rolling'=>'Удалять по истечении срока','keep'=>'Хранить без автоматического удаления','archive'=>'Архивировать (удаление заблокировано)') as $mode=>$label) {
                echo '<option value="'.esc_attr($mode).'" '.selected($p['mode'],$mode,false).'>'.esc_html($label).'</option>';
            }
            echo '</select> <input type="number" min="7" max="3650" name="wpvs_v2_retention_days" value="'.esc_attr($p['days']).'"> дней <input type="hidden" name="retention_days" value="'.esc_attr((int)$o['retention_days']).'"><p class="description">Архив создаётся через WP-CLI. Удаление архивного дня — только отдельной подтверждённой операцией на остановленной тестовой копии. Дневные значения уникальности не суммируются за период.</p></td></tr>';
        } else {
        echo '<tr><th scope="row"><label for="wpvs_retention">Хранение событий</label></th><td><input type="number" id="wpvs_retention" min="7" max="730" name="retention_days" value="'.esc_attr((int)$o['retention_days']).'" /> дней <p class="description">По умолчанию 180. Очистка работает через WP-Cron и не требует внешнего сервиса.</p></td></tr>';
        }
        echo '<tr><td colspan="2"><p class="description">Зеркалирование по умолчанию отключено. Перехват только публичных вызовов <code>ym(..., \'reachGoal\', ...)</code>; параметры цели (включая email, суммы и персональные данные) не копируются. В зависимости от порядка загрузки скриптов некоторые вызовы могут быть пропущены. Автоматические цели Метрики (например, клики/скроллы) не зеркалируются.</p></td></tr>';
        echo '</table><p class="submit"><button type="submit" class="button button-primary">Сохранить настройки</button></p></form>';
        echo '<div class="wpvs-panel"><h2>Согласие и конфиденциальность</h2><p>Плагин использует first-party cookie посетителя и сеанса, фиксирует путь страницы, домен источника, UTM и категории устройства/браузера. Сырые IP-адреса и User-Agent не сохраняются. Для целей дополнительно сохраняются только код цели, номер счётчика и признак источника без параметров <code>reachGoal</code>.</p>';
        echo '<p>При включении требования согласия запись начинается только после вызова <code>window.WPVisitStats.grantConsent()</code> в браузере. Для отзыва согласия: <code>window.WPVisitStats.denyConsent()</code>. Для собственной цели: <code>window.WPVisitStats.goal(\'zayavka\')</code>. Подключите эти вызовы к собственному баннеру согласия. Без этой интеграции при требовании согласия событий не будет.</p>';
        echo '<p>Отзыв согласия останавливает будущий сбор и удаляет браузерные идентификаторы. Ранее собранные события остаются до окончания установленного срока хранения.</p>';
        echo '<p><a href="https://ворд-пресс.рф/solutions/wp-visit-stats-wordpress-setup/" target="_blank" rel="noopener noreferrer">Подробная инструкция на ворд-пресс.рф</a></p></div></div>';
    }
    public static function save_settings() {
        if (!current_user_can('manage_options')) {wp_die('Недостаточно прав',403);}
        check_admin_referer('wpvs_save_settings');
        $opts=array();
        foreach(array('enabled','exclude_logged_in','exclude_bots','respect_dnt','consent_required','goal_tracking','mirror_metrika') as $key){$opts[$key]=empty($_POST[$key])?0:1;}
        $opts['retention_days']=max(7,min(730,isset($_POST['retention_days'])?absint($_POST['retention_days']):180));
        if (WPVS_Storage_Adapter::compact()&&class_exists('WPVS_Storage_Archive')&&isset($_POST['wpvs_v2_retention_mode'])) {
            $mode=is_string($_POST['wpvs_v2_retention_mode'])?sanitize_key(wp_unslash($_POST['wpvs_v2_retention_mode'])):'';
            $days=isset($_POST['wpvs_v2_retention_days'])&&is_scalar($_POST['wpvs_v2_retention_days'])?(int)$_POST['wpvs_v2_retention_days']:0;
            try {WPVS_Storage_Archive::set_policy($mode,$days);}
            catch(Throwable $e) {wp_die('Некорректная политика хранения.','',array('response'=>400));}
        }
        update_option(WPVS_Core::OPTIONS,$opts,false);
        wp_safe_redirect(add_query_arg('updated',1,admin_url('admin.php?page=wp-visit-stats-settings')));
        exit;
    }
}
