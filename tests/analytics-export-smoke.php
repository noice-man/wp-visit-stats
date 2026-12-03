<?php
define('ABSPATH',__DIR__.'/');
function wp_timezone(){return new DateTimeZone('Europe/Moscow');}
require dirname(__DIR__).'/includes/class-wpvs-admin.php';
require dirname(__DIR__).'/includes/class-wpvs-analytics-export.php';
function same($a,$b){if($a!==$b)throw new RuntimeException(var_export($b,true));}
same("'=SUM(A1)",WPVS_Analytics_Export::csv_cell('=SUM(A1)'));
same("'  @x",WPVS_Analytics_Export::csv_cell('  @x'));
same('/test/',WPVS_Analytics_Export::csv_cell('/test/'));
same(12,WPVS_Analytics_Export::csv_cell(12));
same(true,WPVS_Analytics_Export::valid_range('2026-01-01','2026-12-31','2026-12-31'));
same(false,WPVS_Analytics_Export::valid_range('2025-12-31','2026-12-31','2026-12-31'));
same(false,WPVS_Analytics_Export::valid_range('2026-02-30','2026-03-01','2026-12-31'));
echo "OK: analytical export range and formula injection checks\n";
