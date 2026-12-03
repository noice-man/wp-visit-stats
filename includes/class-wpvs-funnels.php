<?php
if (!defined('ABSPATH')) {exit;}
require_once __DIR__.'/class-wpvs-storage-adapter.php';
final class WPVS_Funnels {
    const OPTION='wpvs_funnels';
    const PAGE='wp-visit-stats-funnels';
    public static function all() {
        $items=get_option(self::OPTION,array());
        return is_array($items)?$items:array();
    }
    private static function url($args=array()) {
        return add_query_arg(array_merge(array('page'=>self::PAGE),$args),admin_url('admin.php'));
    }
    public static function normalize($input,$goals) {
        $name=sanitize_text_field(is_string($input['name']??null)?$input['name']:'');
        $steps=array();
        foreach((array)($input['steps']??array()) as $step) {
            if ($step==='') {continue;}
            if (!is_string($step)||!isset($goals[$step])||in_array($step,$steps,true)) {return new WP_Error('step','Выберите разные существующие виртуальные цели.');}
            $steps[]=$step;
        }
        $metric=$input['metric']??'hits';
        if ($name===''||strlen($name)>240||count($steps)<2||count($steps)>5||!in_array($metric,array('hits','sessions'),true)) {return new WP_Error('config','Укажите название, от двух до пяти этапов и показатель.');}
        return array('name'=>$name,'steps'=>$steps,'metric'=>$metric,'pinned'=>empty($input['pinned'])?0:1);
    }
    public static function save() {
        if (!current_user_can('manage_options')) {wp_die('Недостаточно прав',403);}
        check_admin_referer('wpvs_funnel');
        $input=wp_unslash($_POST);
        $id=sanitize_key(is_string($input['id']??null)?$input['id']:'');
        $items=self::all();$operation=$input['operation']??'';
        if ($id!==''&&!isset($items[$id])) {wp_die('Воронка не найдена.');}
        if ($operation==='delete'&&$id!=='') {unset($items[$id]);}
        elseif ($operation==='save') {
            $config=self::normalize($input,WPVS_Virtual_Goals::all());
            if (is_wp_error($config)) {wp_die(esc_html($config->get_error_message()));}
            if ($id===''&&count($items)>=10) {wp_die('Не более 10 воронок.');}
            if ($id==='') {$id=wp_generate_uuid4();}
            $items[$id]=$config;
            if (count(array_filter($items,function($f){return !empty($f['pinned']);}))>3) {wp_die('Можно закрепить не более трёх воронок.');}
        } else {wp_die('Неизвестная операция.');}
        update_option(self::OPTION,$items,false);
        wp_safe_redirect(self::url());exit;
    }
    /** One scan for all stages in the selected metric. No additional event writes. */
    public static function report($config,$goals,$from,$to) {
        if (WPVS_Storage_Adapter::compact()) {return WPVS_Storage_Adapter::reader()->funnel($config,$goals,$from,$to);}
        global $wpdb;
        $steps=array();$fields=array();$args=array();$index=0;
        foreach($config['steps'] as $id) {
            if (!isset($goals[$id])) {return array('config'=>$config,'error'=>'Одна из виртуальных целей удалена. Измените воронку.','steps'=>array());}
            $rule=$goals[$id];
            list($predicate,$values)=WPVS_Virtual_Goals::predicate($rule);
            $alias='step_'.$index++;
            $fields[]=$config['metric']==='sessions'?"COUNT(DISTINCT CASE WHEN {$predicate} THEN COALESCE(NULLIF(session_key,''),session_hash) END) {$alias}":"COALESCE(SUM(CASE WHEN {$predicate} THEN 1 ELSE 0 END),0) {$alias}";
            $args=array_merge($args,$values);
            $steps[]=array('name'=>$rule['name'],'alias'=>$alias,'count'=>0);
        }
        $sql='SELECT '.implode(', ',$fields).' FROM '.WPVS_Goals::table().' WHERE local_day BETWEEN %s AND %s';
        $row=$wpdb->get_row($wpdb->prepare($sql,array_merge($args,array($from,$to))),ARRAY_A);
        if ($wpdb->last_error||!is_array($row)) {throw new RuntimeException('WPVS funnel query failed');}
        foreach($steps as &$step) {$step['count']=(int)$row[$step['alias']];unset($step['alias']);}unset($step);
        return array('config'=>$config,'steps'=>$steps);
    }
    public static function pinned_reports($from,$to,$goals,$items) {
        $out=array();
        foreach($items as $item) {if (!empty($item['pinned'])) {$out[]=self::report($item,$goals,$from,$to);}}
        return $out;
    }
    public static function render_pinned($reports) {
        if (!$reports) {
            echo '<section class="wpvs-panel"><div class="wpvs-panel-top"><h2>Воронки</h2><a class="button" href="'.esc_url(self::url()).'">Создать воронку</a></div><p>Выберите виртуальные цели и закрепите воронку на главной странице.</p></section>';
            return;
        }
        foreach($reports as $report) {self::render($report);}
    }
    public static function render($report) {
        $config=$report['config'];
        echo '<section class="wpvs-panel"><div class="wpvs-panel-top"><h2>'.esc_html($config['name']).'</h2><a class="button" href="'.esc_url(self::url()).'">Настроить</a></div>';
        if (!empty($report['error'])) {echo '<p>'.esc_html($report['error']).'</p></section>';return;}
        $steps=$report['steps'];$max=max(1,...array_column($steps,'count'));$first=$steps[0]['count'];$previous=null;
        echo '<p class="description">'.($config['metric']==='sessions'?'Уникальные сеансы с каждым этапом':'Фактические достижения целей').'</p>';
        foreach($steps as $step) {
            $n=$step['count'];$width=100*$n/$max;
            echo '<div class="wpvs-funnel-step"><div class="wpvs-funnel-head"><span>'.esc_html($step['name']).'</span><strong>'.esc_html(number_format_i18n($n)).'</strong></div><div class="wpvs-funnel-track"><span style="width:'.esc_attr(round($width,2)).'%"></span></div>';
            if ($previous!==null) {
                echo '<small>От первого этапа: '.($first?esc_html(number_format_i18n(100*$n/$first,1)).'%':'—').' · От предыдущего: '.($previous?esc_html(number_format_i18n(100*$n/$previous,1)).'%':'—').'</small>';
            }
            echo '</div>';$previous=$n;
        }
        echo '<p class="description">Этапы считаются независимо, без проверки последовательности. Отношения могут превышать 100% и не являются когортной конверсией.</p></section>';
    }
    public static function page() {
        if (!current_user_can('manage_options')) {wp_die('Недостаточно прав',403);}
        $goals=WPVS_Virtual_Goals::all();$items=self::all();
        $edit=sanitize_key(is_string($_GET['edit']??null)?wp_unslash($_GET['edit']):'');
        $editing=isset($items[$edit]);
        $config=$editing?$items[$edit]:array('name'=>'','steps'=>array(),'metric'=>'hits','pinned'=>1);
        echo '<div class="wrap wpvs-wrap"><h1>Воронки</h1><p>Соберите воронку из существующих виртуальных целей. Закреплённые воронки учитывают период главной страницы.</p>';
        if(count($goals)<2) {echo '<p>Сначала создайте хотя бы две <a href="'.esc_url(admin_url('admin.php?page=wp-visit-stats-virtual-goals')).'">виртуальные цели</a>.</p>';}
        foreach($items as $id=>$item) {
            echo '<p><strong>'.esc_html($item['name']).'</strong> · '.(!empty($item['pinned'])?'На главной':'Не закреплена').' · <a href="'.esc_url(self::url(array('edit'=>$id))).'">Изменить</a></p>';
        }
        echo '<section class="wpvs-panel"><h2>'.($editing?'Изменить воронку':'Создать воронку').'</h2><form action="'.esc_url(admin_url('admin-post.php')).'" method="post">';
        wp_nonce_field('wpvs_funnel');
        echo '<input type="hidden" name="action" value="wpvs_save_funnel"><input type="hidden" name="id" value="'.esc_attr($editing?$edit:'').'"><p><label>Название <input type="text" name="name" class="regular-text" required maxlength="120" value="'.esc_attr($config['name']).'"></label></p>';
        for($i=0;$i<5;$i++) {
            $selected=$config['steps'][$i]??'';
            echo '<p><label>Этап '.($i+1).' <select name="steps[]" '.($i<2?'required':'').'><option value="">Не выбран</option>';
            if ($selected!==''&&!isset($goals[$selected])) {echo '<option value="'.esc_attr($selected).'" selected>Удалённая цель — замените</option>';}
            foreach($goals as $id=>$goal) {echo '<option value="'.esc_attr($id).'" '.selected($selected,$id,false).'>'.esc_html($goal['name']).'</option>';}
            echo '</select></label></p>';
        }
        echo '<p><label>Показатель <select name="metric"><option value="hits" '.selected($config['metric'],'hits',false).'>Достижения целей</option><option value="sessions" '.selected($config['metric'],'sessions',false).'>Уникальные сеансы с целью</option></select></label></p>';
        echo '<p><label><input type="checkbox" name="pinned" value="1" '.checked(!empty($config['pinned']),true,false).'> Показывать на главной странице статистики</label></p><p><button class="button button-primary" name="operation" value="save">Сохранить</button> <a class="button" href="'.esc_url(self::url()).'">Новая воронка</a></p></form>';
        if ($editing) {
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
            wp_nonce_field('wpvs_funnel');
            echo '<input type="hidden" name="action" value="wpvs_save_funnel"><input type="hidden" name="id" value="'.esc_attr($edit).'"><button class="button" name="operation" value="delete">Удалить воронку</button></form>';
        }
        echo '</section><p><a href="'.esc_url(admin_url('admin.php?page=wp-visit-stats')).'">К статистике</a></p></div>';
    }
}
