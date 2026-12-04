<?php
/**
 * Plugin Name: WP Visit Stats
 * Plugin URI: https://ворд-пресс.рф/plugins/wp-visit-stats/
 * Update URI: false
 * Description: Автономная статистика WordPress: посетители, сеансы, просмотры и посещаемость материалов. Резервная базовая аналитика при сбоях Яндекс Метрики.
 * Version: 1.2.0-rc.1
 * Author: Valery Molodtsov
 * Author URI: https://ворд-пресс.рф/
 * License: GPL-2.0-or-later
 * Text Domain: wp-visit-stats
 * Requires at least: 6.0
 * Requires PHP: 8.2
 */
if (!defined('ABSPATH')) { exit; }
define('WPVS_VERSION', '1.2.0-rc.1');
define('WPVS_FILE', __FILE__);
define('WPVS_DIR', plugin_dir_path(__FILE__));
define('WPVS_URL', plugin_dir_url(__FILE__));
require_once WPVS_DIR . 'includes/class-wpvs-core.php';
require_once WPVS_DIR . 'includes/class-wpvs-traffic.php';
require_once WPVS_DIR . 'includes/class-wpvs-goals.php';
require_once WPVS_DIR . 'includes/class-wpvs-virtual-goals.php';
require_once WPVS_DIR . 'includes/class-wpvs-funnels.php';
require_once WPVS_DIR . 'includes/class-wpvs-analytics-export.php';
require_once WPVS_DIR . 'includes/class-wpvs-storage-v2.php';
require_once WPVS_DIR . 'includes/class-wpvs-storage-rollups.php';
require_once WPVS_DIR . 'includes/class-wpvs-storage-reports.php';
require_once WPVS_DIR . 'includes/class-wpvs-storage-online.php';
require_once WPVS_DIR . 'includes/class-wpvs-storage-writer.php';
WPVS_Storage_V2::register_cli();
WPVS_Storage_Online::register_cli();
WPVS_Storage_Adapter::register_cli();
require_once WPVS_DIR . 'includes/class-wpvs-storage-cutover.php';
WPVS_Storage_Cutover::register_cli();
require_once WPVS_DIR . 'includes/class-wpvs-storage-archive.php';
WPVS_Storage_Archive::register_cli();
require_once WPVS_DIR . 'includes/class-wpvs-storage-worker.php';
WPVS_Storage_Worker::register_cli();
WPVS_Storage_Worker::boot();
require_once WPVS_DIR . 'includes/class-wpvs-migration-admin.php';
WPVS_Migration_Admin::register_cli();
require_once WPVS_DIR . 'includes/class-wpvs-transfer.php';
require_once WPVS_DIR . 'includes/class-wpvs-admin.php';
register_activation_hook(__FILE__, array('WPVS_Core','activate'));
register_deactivation_hook(__FILE__, array('WPVS_Core','deactivate'));
add_action('plugins_loaded', function () {
    WPVS_Core::boot();
    WPVS_Transfer::boot();
    if (is_admin()) { WPVS_Admin::boot(); }
});
// Release candidate: manual isolated-site installation only. No WPR Hub
// registration or telemetry. Prevent an existing cached update offer or
// automatic updater from replacing the candidate during migration.
add_filter('auto_update_plugin',function($update,$item){
    return isset($item->plugin)&&$item->plugin===plugin_basename(WPVS_FILE)?false:$update;
},PHP_INT_MAX,2);
function wpvs_rc_filter_update($value) {
    if (is_object($value)&&isset($value->response)&&is_array($value->response)) {
        unset($value->response[plugin_basename(WPVS_FILE)]);
    }
    return $value;
}
add_filter('site_transient_update_plugins','wpvs_rc_filter_update',PHP_INT_MAX);
add_filter('pre_set_site_transient_update_plugins','wpvs_rc_filter_update',PHP_INT_MAX);
add_action('admin_notices',function(){
    if (current_user_can('manage_options')) {
        echo '<div class="notice notice-warning"><p>WP Visit Stats 1.2.0-rc.1: тестовая сборка. Используйте только на изолированной копии сайта. Автоматическое обновление WP Visit Stats отключено. Не заменяйте файлы плагина старой версией после переключения хранилища.</p></div>';
    }
});
