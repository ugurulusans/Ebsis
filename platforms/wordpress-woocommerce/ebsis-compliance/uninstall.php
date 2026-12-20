<?php
defined('WP_UNINSTALL_PLUGIN') || exit;
delete_site_transient('ebsis_manifest');
// Keep historical records unless the network operator explicitly opts into erasure.
if (!defined('EBSIS_PURGE') || !EBSIS_PURGE) return;
delete_site_option('ebsis_global');
global $wpdb;
foreach (is_multisite() ? get_sites(['fields'=>'ids','number'=>0]) : [get_current_blog_id()] as $id) {
    if (is_multisite()) switch_to_blog($id);
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}ebsis_snapshots");
    delete_option('ebsis_schema');
    delete_option('ebsis_profiles');
    delete_option('ebsis_config');
    if (is_multisite()) restore_current_blog();
}
