<?php
if (!defined('ABSPATH')) {exit;}
/** Admin controls for the isolated online migration lab; never authorizes cutover. */
final class WPVS_Migration_Admin {
    const PAGE='wp-visit-stats-migration';
    public static function enabled() {return defined('WPVS_STORAGE_LAB_ADMIN') && WPVS_STORAGE_LAB_ADMIN===true && !WPVS_Storage_Adapter::compact();}
    public static function boot() {if (self::enabled()) {add_action('admin_post_wpvs_migration_action',array(__CLASS__,'action'));}}
    public static function menu() {if (self::enabled()) {add_submenu_page('wp-visit-stats','Миграция хранилища','Миграция хранилища','manage_options',self::PAGE,array(__CLASS__,'page'));}}
    private static function rows($sql,$args=array()) {
        global $wpdb;$r=$wpdb->get_results($args?$wpdb->prepare($sql,$args):$sql,ARRAY_A);
        if ($wpdb->last_error||!is_array($r)) {throw new RuntimeException('Не удалось получить метаданные БД.');}
        return $r;
    }
    public static function preflight() {
        global $wpdb;
        $version=self::rows('SELECT VERSION() version')[0]['version'];
        $maria=stripos($version,'MariaDB')!==false;
        // Only these engine families have integration coverage; no promise for all versions.
        $family_ok=$maria?preg_match('/(?:^|-)10\.11\./',$version)===1:preg_match('/^8\.4\./',$version)===1;
        $legacy=array(WPVS_Core::table(),WPVS_Goals::table());
        $prefix=$wpdb->prefix.'wpvs_v2_';
        $tables=self::rows("SELECT TABLE_NAME,ENGINE,DATA_LENGTH,INDEX_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND (TABLE_NAME IN (%s,%s) OR TABLE_NAME LIKE %s) AND TABLE_TYPE='BASE TABLE'",array($legacy[0],$legacy[1],$wpdb->esc_like($prefix).'%'));
        $old=array();$new=array();
        foreach($tables as $t) {
            $entry=array('name'=>$t['TABLE_NAME'],'engine'=>$t['ENGINE'],'data'=>(int)$t['DATA_LENGTH'],'indexes'=>(int)$t['INDEX_LENGTH']);
            if (in_array($entry['name'],$legacy,true)) {$old[]=$entry;}
            elseif (strpos($entry['name'],$prefix)===0) {$new[]=$entry;}
        }
        $bytes=array_sum(array_column($old,'data'))+array_sum(array_column($old,'indexes'));
        $engines_ok=count($old)===2;
        foreach($old as $t) {$engines_ok=$engines_ok&&strcasecmp($t['engine'],'InnoDB')===0;}
        $state=get_option(WPVS_Storage_Online::OPTION,false);
        $clean=$state===false&&!$new&&get_option(WPVS_Storage_V2::STATE,false)===false&&get_option(WPVS_Storage_Writer::OPTION,false)===false&&get_option(WPVS_Storage_Rollups::OPTION,false)===false;
        return array('version'=>$version,'family_ok'=>$family_ok,'engines_ok'=>$engines_ok,'clean'=>$clean,'can_init'=>$family_ok&&$engines_ok&&$clean,'legacy'=>$old,'compact'=>$new,'legacy_bytes'=>$bytes,'recommended_extra_bytes'=>$bytes*2,'db_free_bytes'=>null,'privileges_verified'=>false);
    }
    public static function progress($part) {
        if (!empty($part['done'])) {return 100.0;}
        $max=(float)($part['max_id']??0);$cursor=(float)($part['cursor']??0);
        return $max>0?round(max(0,min(99.9,100*$cursor/$max)),1):0.0;
    }
    /** Explicit allowlist; caller must have checked capability and nonce. */
    public static function dispatch($op,$confirmed=false,$writers_stopped=false) {
        if (!self::enabled()) {throw new RuntimeException('Тестовый режим миграции не включён.');}
        switch($op) {
            case 'start':
                if (!$confirmed||!self::preflight()['can_init']) {throw new RuntimeException('Проверка готовности не пройдена или нет подтверждения.');}
                return WPVS_Storage_Online::init();
            case 'pause':return WPVS_Storage_Online::pause(true);
            case 'resume':return WPVS_Storage_Online::pause(false);
            case 'tick':return WPVS_Storage_Worker::tick();
            case 'verify_events':case 'verify_goals':
                if (!$writers_stopped) {throw new RuntimeException('Остановите все источники записи и подтвердите это.');}
                return WPVS_Storage_Online::verify_next($op==='verify_events'?'events':'goals',false,1000);
            case 'restart_events':case 'restart_goals':
                if (!$writers_stopped) {throw new RuntimeException('Остановите все источники записи и подтвердите это.');}
                return WPVS_Storage_Online::verify_next($op==='restart_events'?'events':'goals',true,1000);
            case 'abort':
                if (!$confirmed) {throw new RuntimeException('Подтвердите прекращение захвата изменений.');}
                return WPVS_Storage_Online::abort_capture();
            default:throw new InvalidArgumentException('Неизвестная операция.');
        }
    }
    public static function action() {
        if (!self::enabled()||!current_user_can('manage_options')) {wp_die('Недостаточно прав', '', array('response'=>403));}
        check_admin_referer('wpvs_migration_action');
        $op=isset($_POST['operation'])&&is_string($_POST['operation'])?sanitize_key(wp_unslash($_POST['operation'])):'';
        try {
            $result=self::dispatch($op,!empty($_POST['confirmed']),!empty($_POST['writers_stopped']));
            $message=isset($result['ok'])&&!$result['ok']?'Пакет не выполнен. Проверьте диагностику обработчика.':'Операция завершена. Проверьте состояние ниже.';
        } catch(Throwable $e) {
            error_log('WPVS migration lab operation failed: '.$op);
            $message='Операция не выполнена. Проверьте условия и состояние миграции, затем повторите. Подробности SQL не выводятся.';
        }
        set_transient('wpvs_migration_notice_'.get_current_user_id(),$message,300);
        wp_safe_redirect(admin_url('admin.php?page='.self::PAGE));exit;
    }
    private static function form($buttons,$checkbox=null) {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="margin:12px 0">';
        wp_nonce_field('wpvs_migration_action');
        echo '<input type="hidden" name="action" value="wpvs_migration_action">';
        if ($checkbox) {echo '<p><label><input type="checkbox" required name="'.esc_attr($checkbox[0]).'" value="1"> '.esc_html($checkbox[1]).'</label></p>';}
        foreach($buttons as $op=>$label) {echo '<button class="button" type="submit" name="operation" value="'.esc_attr($op).'">'.esc_html($label).'</button> ';}
        echo '</form>';
    }
    private static function mib($n) {return number_format_i18n($n/1048576,1).' МиБ';}
    private static function sizes($rows,$title) {
        echo '<h3>'.esc_html($title).'</h3><table class="widefat striped"><thead><tr><th>Таблица</th><th>Данные</th><th>Индексы</th><th>Всего</th></tr></thead><tbody>';
        foreach($rows as $t) {echo '<tr><td>'.esc_html($t['name']).'</td><td>'.esc_html(self::mib($t['data'])).'</td><td>'.esc_html(self::mib($t['indexes'])).'</td><td>'.esc_html(self::mib($t['data']+$t['indexes'])).'</td></tr>';}
        echo '</tbody></table><p>Итого: '.esc_html(self::mib(array_sum(array_column($rows,'data'))+array_sum(array_column($rows,'indexes')))).'</p>';
    }
    public static function page() {
        if (!self::enabled()||!current_user_can('manage_options')) {wp_die('Недостаточно прав','',array('response'=>403));}
        echo '<div class="wrap wpvs-wrap"><h1>Миграция хранилища</h1><div class="notice notice-warning inline"><p>Только изолированная копия сайта. Старые таблицы остаются основными. Переключение и удаление данных недоступны.</p></div>';
        $key='wpvs_migration_notice_'.get_current_user_id();$notice=get_transient($key);
        if (is_string($notice)) {delete_transient($key);echo '<div class="notice notice-info inline"><p>'.esc_html($notice).'</p></div>';}
        try {
            $p=self::preflight();$state=get_option(WPVS_Storage_Online::OPTION,false);
            echo '<section class="wpvs-panel"><h2>Проверка готовности</h2><p>СУБД: '.esc_html($p['version']).' — '.($p['family_ok']?'тестируемая ветка':'вне проверенной матрицы').'</p><p>Исходные таблицы InnoDB: '.($p['engines_ok']?'да':'нет').'</p><p>Свободное место на сервере MySQL: неизвестно. Рекомендуемый дополнительный резерв для испытания: '.esc_html(self::mib($p['recommended_extra_bytes'])).' (ориентир, не гарантия). Права CREATE/TRIGGER/DDL необходимо подтвердить у хостинга.</p>';
            if ($p['can_init']) {self::form(array('start'=>'Начать миграцию'),array('confirmed','Это изолированная копия; резервная копия, место и права проверены.'));}
            elseif ($state===false) {echo '<p>Подготовка заблокирована: неподдерживаемая СУБД, исходные таблицы или существующие v2-данные.</p>';}
            echo '</section><section class="wpvs-panel"><h2>Хранилище</h2>';
            self::sizes($p['legacy'],'Старые таблицы');self::sizes($p['compact'],'Новые таблицы');echo '<p class="description">Приблизительные метаданные MySQL; не размер свободного диска.</p></section>';
            if (is_array($state)&&($state['phase']??'')==='capturing') {
                $s=WPVS_Storage_Online::status();$paused=!empty($s['paused']);
                echo '<section class="wpvs-panel"><h2>Ход миграции</h2><p>'.($paused?'Обработка приостановлена; журнал продолжает фиксировать изменения.':'Обработка разрешена.').'</p>';
                foreach(array('events'=>'Просмотры','goals'=>'Цели') as $kind=>$label) {
                    $part=$s['tables'][$kind];$progress=self::progress($part);
                    echo '<h3>'.esc_html($label).'</h3><progress max="100" value="'.esc_attr($progress).'" style="width:100%"></progress><p>'.esc_html(number_format_i18n($progress,1)).'% диапазона ID (не точная доля строк). Курсор '.esc_html($part['cursor']).' / '.esc_html($part['max_id']).'. В очереди: '.esc_html(number_format_i18n($part['pending'])).'</p>';
                    $v=$s['verification'][$kind]??array();
                    if ($v) {echo '<p>Сверено записей: '.esc_html(number_format_i18n($v['checked_total']??0)).'. '.(!empty($v['done'])?'Пакетная сверка завершена.':'Сверка продолжается.').'</p>';}
                }
                echo '<p>Дней к пересчёту: '.esc_html(number_format_i18n($s['dirty_days'])).'. Автоматический обработчик: '.(defined('WPVS_STORAGE_LAB_CRON')&&WPVS_STORAGE_LAB_CRON===true?'разрешён конфигурацией':'не включён').'.</p>';
                self::form($paused?array('resume'=>'Возобновить'):array('tick'=>'Обработать пакет','pause'=>'Пауза'));
                $last=get_option(WPVS_Storage_Worker::STATUS,array());
                if (isset($last['finished_at'])) {echo '<p>Последний запуск: '.esc_html($last['finished_at']).' · '.esc_html((string)($last['elapsed_ms']??0)).' мс · '.(!empty($last['ok'])?'успешно':'ошибка').'</p>';}
                if ($paused&&!empty($s['tables']['events']['done'])&&!empty($s['tables']['goals']['done'])&&!$s['tables']['events']['pending']&&!$s['tables']['goals']['pending']) {
                    echo '<h3>Финальная пакетная сверка</h3><p>Остановите все записи извне на весь период сверки. Это не сертификат переключения.</p>';
                    self::form(array('verify_events'=>'Сверить просмотры (пакет)','verify_goals'=>'Сверить цели (пакет)','restart_events'=>'Начать сверку просмотров заново','restart_goals'=>'Начать сверку целей заново'),array('writers_stopped','Все источники записи остановлены и останутся остановленными до окончания сверки.'));
                }
                echo '</section>';
            }
            if (is_array($state)&&in_array($state['phase']??'',array('initializing','capturing','aborting'),true)) {
                echo '<section class="wpvs-panel"><h2>Прекратить испытание</h2><p>Снимает триггеры захвата, оставляет обе базы. Возобновить этот снимок после прекращения нельзя.</p>';
                self::form(array('abort'=>'Прекратить захват изменений'),array('confirmed','Подтверждаю прекращение захвата без удаления таблиц.'));echo '</section>';
            }
            if (is_array($state)&&($state['phase']??'')==='aborted') {echo '<p>Захват прекращён. Таблицы сохранены для анализа.</p>';}
        } catch(Throwable $e) {echo '<div class="notice notice-error inline"><p>Не удалось прочитать состояние. Проверьте конфигурацию и журнал БД.</p></div>';}
        echo '<p><a class="button" href="'.esc_url(admin_url('admin.php?page='.self::PAGE)).'">Обновить состояние</a></p></div>';
    }
}
