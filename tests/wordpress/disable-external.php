<?php
// Acceptance-only: prevent telemetry and network update checks on the disposable site.
// Core update functions should not attempt requests that this test intentionally blocks.
// Keep all other PHP/SQL warning checks enabled.
add_filter('pre_http_request', function($pre,$args,$url){return new WP_Error('wpvs_ci_network_disabled','External requests disabled in CI');},10,3);
add_action('init',function(){
    remove_action('admin_init','_maybe_update_core');
    remove_action('admin_init','_maybe_update_plugins');
    remove_action('admin_init','_maybe_update_themes');
    remove_action('wp_version_check','wp_version_check');
    remove_action('wp_update_plugins','wp_update_plugins');
    remove_action('wp_update_themes','wp_update_themes');
    foreach(array('update_core','update_plugins','update_themes') as $key){
        add_filter('pre_site_transient_'.$key,function(){return (object)array('last_checked'=>time(),'version_checked'=>get_bloginfo('version'),'checked'=>array(),'updates'=>array(),'response'=>array(),'no_update'=>array(),'translations'=>array());});
    }
},1);
