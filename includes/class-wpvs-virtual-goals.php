<?php
if (!defined('ABSPATH')) { exit; }
require_once __DIR__.'/class-wpvs-storage-adapter.php';
/** Saved report predicates; no synthetic goal events are written. */
final class WPVS_Virtual_Goals {
    const OPTION = 'wpvs_virtual_goals';
    const PAGE = 'wp-visit-stats-virtual-goals';
    const MAX_GOALS = 20;
    const MAX_CONDITIONS = 6;
    public static function all() {
        $items=get_option(self::OPTION,array());
        return is_array($items)?$items:array();
    }
    public static function operators() {
        return array('equals'=>'Совпадает','contains'=>'Содержит','prefix'=>'Начинается с','suffix'=>'Заканчивается на','not_contains'=>'Не содержит');
    }
    private static function string_value($value) {
        return is_string($value)?$value:'';
    }
    /** Validate saved rule input. Names and conditions are independent of event identity. */
    public static function normalize($input) {
        $name=sanitize_text_field(self::string_value($input['name']??''));
        if ($name==='' || strlen($name)>240) {return new WP_Error('name','Укажите название (не более 240 байт).');}
        $conditions=array();
        $rows=$input['conditions']??array();
        if (!is_array($rows) || count($rows)>self::MAX_CONDITIONS) {return new WP_Error('conditions','Слишком много условий.');}
        foreach($rows as $row) {
            if (!is_array($row)) {return new WP_Error('conditions','Неверное условие.');}
            $op=self::string_value($row['op']??'');
            $value=trim(self::string_value($row['value']??''));
            if ($value==='') {continue;}
            if (!isset(self::operators()[$op]) || !WPVS_Goals::valid_goal($value)) {return new WP_Error('condition','Условия должны содержать от 1 до 80 символов a-z, A-Z, 0-9, _, ., :, - .');}
            $conditions[]=array('op'=>$op,'value'=>$value);
        }
        if (!$conditions) {return new WP_Error('conditions','Укажите хотя бы одно условие.');}
        $logic=self::string_value($input['logic']??'');
        if (!in_array($logic,array('all','any'),true)) {return new WP_Error('logic','Неверная логика условий.');}
        $source=self::string_value($input['source']??'');
        if (!in_array($source,array('','manual','metrika'),true)) {return new WP_Error('source','Неверный источник.');}
        $counter=trim(self::string_value($input['counter_id']??''));
        if ($counter!=='' && !preg_match('/^[0-9]{1,12}$/D',$counter)) {return new WP_Error('counter','Неверный номер счётчика.');}
        $path=sanitize_text_field(self::string_value($input['path']??''));
        if ($path!=='' && ($path[0]!=='/' || strlen($path)>255)) {return new WP_Error('path','Укажите точный путь страницы, начиная с / (до 255 байт).');}
        return array('name'=>$name,'logic'=>$logic,'conditions'=>$conditions,'source'=>$source,'counter_id'=>$counter,'path'=>$path);
    }
    /** Build only fixed SQL operators. LIKE special characters are always escaped. */
    public static function predicate($rule) {
        global $wpdb;
        $parts=array();$args=array();
        foreach($rule['conditions'] as $condition) {
            $value=$condition['value'];
            $op=$condition['op'];
            if ($op==='equals') {$parts[]='BINARY goal_name = %s';$args[]=$value;continue;}
            $literal=$wpdb->esc_like($value);
            switch($op) {
                case 'contains': $parts[]='BINARY goal_name LIKE %s';$args[]='%'.$literal.'%';break;
                case 'not_contains': $parts[]='BINARY goal_name NOT LIKE %s';$args[]='%'.$literal.'%';break;
                case 'prefix': $parts[]='BINARY goal_name LIKE %s';$args[]=$literal.'%';break;
                case 'suffix': $parts[]='BINARY goal_name LIKE %s';$args[]='%'.$literal;break;
                default: return array('1=0',array());
            }
        }
        if (!$parts) {return array('1=0',array());}
        $where='('.implode($rule['logic']==='any'?' OR ':' AND ',$parts).')';
        if ($rule['source']!=='') {$where.=' AND source = %s';$args[]=$rule['source'];}
        if ($rule['counter_id']!=='') {$where.=' AND counter_id = %s';$args[]=$rule['counter_id'];}
        if ($rule['path']!=='') {$where.=' AND BINARY path = %s';$args[]=$rule['path'];}
        return array($where,$args);
    }
    /** The WHERE predicate is evaluated once per row; OR never duplicates a row.
     * Each unique metric is calculated across the matching union, not summed.
     */
    public static function report($rule,$from,$to,$kind='summary') {
        if (WPVS_Storage_Adapter::compact()) {return WPVS_Storage_Adapter::reader()->virtual($rule,$from,$to,$kind);}
        global $wpdb;
        $metrics="COUNT(*) hits, COUNT(DISTINCT COALESCE(NULLIF(session_key,''),session_hash)) sessions, COUNT(DISTINCT COALESCE(NULLIF(visitor_key,''),visitor_hash)) visitors";
        $table=WPVS_Goals::table();
        list($predicate,$args)=self::predicate($rule);
        $where=' WHERE local_day BETWEEN %s AND %s AND '.$predicate;
        $args=array_merge(array($from,$to),$args);
        switch($kind) {
            case 'summary': $sql="SELECT {$metrics} FROM {$table}".$where;break;
            case 'daily': $sql="SELECT local_day AS day, {$metrics} FROM {$table}".$where.' GROUP BY local_day ORDER BY local_day';break;
            case 'names': $sql="SELECT goal_name, {$metrics} FROM {$table}".$where.' GROUP BY BINARY goal_name, goal_name ORDER BY hits DESC, goal_name LIMIT 300';break;
            default: return array();
        }
        $rows=$wpdb->get_results($wpdb->prepare($sql,$args),ARRAY_A);
        return is_array($rows)?$rows:array();
    }
    private static function url($args=array()) {
        return add_query_arg(array_merge(array('page'=>self::PAGE),$args),admin_url('admin.php'));
    }
    public static function save() {
        if (!current_user_can('manage_options')) {wp_die('Недостаточно прав',403);}
        check_admin_referer('wpvs_virtual_goal');
        $items=self::all();
        $id=sanitize_key(self::string_value(wp_unslash($_POST['id']??'')));
        $action=self::string_value(wp_unslash($_POST['operation']??''));
        if ($action==='delete') {
            if (!isset($items[$id])) {wp_die('Цель не найдена.');}
            unset($items[$id]);
        } elseif ($action==='save') {
            if ($id!=='' && !isset($items[$id])) {wp_die('Цель не найдена.');}
            if ($id==='' && count($items)>=self::MAX_GOALS) {wp_die('Достигнут лимит виртуальных целей.');}
            $rule=self::normalize(wp_unslash($_POST));
            if (is_wp_error($rule)) {wp_die(esc_html($rule->get_error_message()));}
            if ($id==='') {$id=wp_generate_uuid4();}
            $items[$id]=$rule;
        } else {wp_die('Неизвестная операция.');}
        update_option(self::OPTION,$items,false);
        wp_safe_redirect(self::url($action==='save'?array('wpvs_group'=>$id):array()));
        exit;
    }
    private static function metrics_table($rows,$label='',$field='') {
        echo '<table class="widefat striped"><thead><tr>';
        if ($label!=='') {echo '<th>'.esc_html($label).'</th>';}
        echo '<th>Достижения</th><th>Сеансы</th><th>Посетители</th></tr></thead><tbody>';
        if (!$rows) {echo '<tr><td colspan="'.($label!==''?'4':'3').'">Нет данных.</td></tr>';}
        foreach($rows as $row) {
            echo '<tr>';
            if ($label!=='') {echo '<td>'.esc_html($row[$field]).'</td>';}
            foreach(array('hits','sessions','visitors') as $key) {echo '<td>'.esc_html(number_format_i18n((int)$row[$key])).'</td>';}
            echo '</tr>';
        }
        echo '</tbody></table>';
    }
    public static function render($from,$to) {
        if (!current_user_can('manage_options')) {wp_die('Недостаточно прав',403);}
        $items=self::all();
        $selected=sanitize_key(self::string_value(wp_unslash($_GET['wpvs_group']??'')));
        if (!isset($items[$selected])) {$selected=(string)(array_key_first($items)??'');}
        $edit=sanitize_key(self::string_value(wp_unslash($_GET['wpvs_edit']??'')));
        $editing=isset($items[$edit]);
        $rule=$editing?$items[$edit]:array('name'=>'','logic'=>'all','conditions'=>array(),'source'=>'','counter_id'=>'','path'=>'');
        echo '<div class="wrap"><h1>Виртуальные цели</h1><p>Цель объединяет уже записанные события по правилам. Сырые события не копируются. Правила применяются и к накопленной истории. Регистр букв учитывается.</p>';
        echo '<h2>Сохранённые цели</h2>';
        if (!$items) {echo '<p>Создайте цель, например «Старт обработки» с условием «Содержит» и значением start.</p>';}
        foreach($items as $id=>$item) {
            echo '<p><strong>'.esc_html($item['name']).'</strong> · <a href="'.esc_url(self::url(array('wpvs_group'=>$id,'wpvs_from'=>$from,'wpvs_to'=>$to))).'">Отчёт</a> · <a href="'.esc_url(self::url(array('wpvs_group'=>$selected,'wpvs_edit'=>$id,'wpvs_from'=>$from,'wpvs_to'=>$to))).'">Изменить</a></p>';
        }
        echo '<h2>'.($editing?'Изменить виртуальную цель':'Создать виртуальную цель').'</h2><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('wpvs_virtual_goal');
        echo '<input type="hidden" name="action" value="wpvs_save_virtual_goal"><input type="hidden" name="id" value="'.esc_attr($editing?$edit:'').'">';
        echo '<p><label>Название <input type="text" name="name" class="regular-text" required maxlength="120" value="'.esc_attr($rule['name']).'"></label></p>';
        echo '<p><label>Логика <select name="logic"><option value="all" '.selected($rule['logic'],'all',false).'>Все условия (И)</option><option value="any" '.selected($rule['logic'],'any',false).'>Любое условие (ИЛИ)</option></select></label></p>';
        echo '<p>Условия по имени события. Пустые строки не учитываются.</p>';
        for($i=0;$i<self::MAX_CONDITIONS;$i++) {
            $condition=$rule['conditions'][$i]??array('op'=>'contains','value'=>'');
            echo '<p><select aria-label="Оператор условия '.($i+1).'" name="conditions['.$i.'][op]">';
            foreach(self::operators() as $op=>$label) {echo '<option value="'.esc_attr($op).'" '.selected($condition['op'],$op,false).'>'.esc_html($label).'</option>';}
            echo '</select> <input type="text" aria-label="Значение условия '.($i+1).'" name="conditions['.$i.'][value]" maxlength="80" placeholder="start" value="'.esc_attr($condition['value']).'"></p>';
        }
        echo '<h3>Дополнительные фильтры (И)</h3><p><label>Источник <select name="source">';
        foreach(array(''=>'Любой','metrika'=>'Яндекс Метрика','manual'=>'Собственное событие') as $value=>$label) {echo '<option value="'.esc_attr($value).'" '.selected($rule['source'],$value,false).'>'.esc_html($label).'</option>';}
        echo '</select></label></p><p><label>Номер счётчика <input type="text" name="counter_id" inputmode="numeric" maxlength="12" value="'.esc_attr($rule['counter_id']).'"></label> <span class="description">Пусто — любой.</span></p>';
        echo '<p><label>Точный путь страницы <input type="text" name="path" class="regular-text" maxlength="255" value="'.esc_attr($rule['path']).'" placeholder="/compress-jpg/"></label> <span class="description">Пусто — все страницы.</span></p>';
        echo '<p><button class="button button-primary" name="operation" value="save">Сохранить</button>';
        if ($editing) {echo ' <a class="button" href="'.esc_url(self::url()).'">Отмена</a>';}
        echo '</p></form>';
        if ($editing) {
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
            wp_nonce_field('wpvs_virtual_goal');
            echo '<input type="hidden" name="action" value="wpvs_save_virtual_goal"><input type="hidden" name="id" value="'.esc_attr($edit).'"><button class="button" name="operation" value="delete">Удалить правило (события сохранятся)</button></form>';
        }
        if (isset($items[$selected])) {
            echo '<hr><h2>Отчёт по виртуальной цели</h2><form method="get"><input type="hidden" name="page" value="'.esc_attr(self::PAGE).'"><label>Цель <select name="wpvs_group">';
            foreach($items as $id=>$item) {echo '<option value="'.esc_attr($id).'" '.selected($selected,$id,false).'>'.esc_html($item['name']).'</option>';}
            echo '</select></label> <label>С <input type="date" name="wpvs_from" value="'.esc_attr($from).'" required></label> <label>По <input type="date" name="wpvs_to" value="'.esc_attr($to).'" required></label> <button class="button">Показать</button></form>';
            $active=$items[$selected];
            echo '<h3>За выбранный период</h3>';
            self::metrics_table(self::report($active,$from,$to));
            echo '<h3>По дням</h3>';
            self::metrics_table(self::report($active,$from,$to,'daily'),'Дата','day');
            echo '<h3>Совпавшие имена событий (до 300)</h3>';
            self::metrics_table(self::report($active,$from,$to,'names'),'Событие','goal_name');
            echo '<p class="description">Уникальные посетители и сеансы считаются по объединению событий, а не суммируются по строкам. Разные виртуальные цели могут пересекаться. Результаты отдельных целей не следует складывать.</p>';
        }
        echo '</div>';
    }
}
