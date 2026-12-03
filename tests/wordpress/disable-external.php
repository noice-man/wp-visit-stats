<?php
// Acceptance-only: prevent telemetry and network update checks on the disposable site.
add_filter('pre_http_request', function($pre,$args,$url){return new WP_Error('wpvs_ci_network_disabled','External requests disabled in CI');},10,3);
