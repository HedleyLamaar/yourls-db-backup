<?php
/*
Plugin Name: YOURLS Database Backup
Plugin URI: https://github.com/HedleyLamaar/yourls-db-backup
Description: Pure-PHP database backup, atomic staging-table restore, oldest-first retention manager, and automatic cron backup support for YOURLS.
Version: 1.0.0
Author: HedleyLamaar
Author URI: https://github.com/HedleyLamaar
*/

// Prevent direct script execution outside YOURLS.
if ( !defined( 'YOURLS_ABSPATH' ) ) {
    die();
}

define( 'HL_DBBACKUP_VERSION', '1.0.0' );
define( 'HL_DBBACKUP_DIR_PLUGIN', dirname( __FILE__ ) );
define( 'HL_DBBACKUP_CRON_SLUG', 'db-backup-cron' );

// Option keys stored in the YOURLS options table.
define( 'HL_DBBACKUP_OPT_PATH', 'hl_dbbackup_path' );
define( 'HL_DBBACKUP_OPT_MAX_BACKUPS', 'hl_dbbackup_max_backups' );
define( 'HL_DBBACKUP_OPT_SCOPE', 'hl_dbbackup_scope' );
define( 'HL_DBBACKUP_OPT_COMPRESS', 'hl_dbbackup_compress' );
define( 'HL_DBBACKUP_OPT_CRON_ENABLED', 'hl_dbbackup_cron_enabled' );
define( 'HL_DBBACKUP_OPT_CRON_TOKEN', 'hl_dbbackup_cron_token' );
define( 'HL_DBBACKUP_OPT_CRON_FREQ', 'hl_dbbackup_cron_freq' );
define( 'HL_DBBACKUP_OPT_CRON_HOUR', 'hl_dbbackup_cron_hour' );
define( 'HL_DBBACKUP_OPT_CRON_MINUTE', 'hl_dbbackup_cron_minute' );
define( 'HL_DBBACKUP_OPT_CRON_DOW', 'hl_dbbackup_cron_dow' );
define( 'HL_DBBACKUP_OPT_CRON_DOM', 'hl_dbbackup_cron_dom' );
define( 'HL_DBBACKUP_OPT_CRON_CUSTOM', 'hl_dbbackup_cron_custom' );
define( 'HL_DBBACKUP_OPT_CRON_CONTAINER', 'hl_dbbackup_cron_container' );
define( 'HL_DBBACKUP_OPT_CRON_LAST_RUN', 'hl_dbbackup_cron_last_run' );
define( 'HL_DBBACKUP_OPT_CRON_LAST_STATUS', 'hl_dbbackup_cron_last_status' );
define( 'HL_DBBACKUP_OPT_CRON_LAST_MSG', 'hl_dbbackup_cron_last_msg' );

require_once HL_DBBACKUP_DIR_PLUGIN . '/includes/storage.php';
require_once HL_DBBACKUP_DIR_PLUGIN . '/includes/backup.php';
require_once HL_DBBACKUP_DIR_PLUGIN . '/includes/restore.php';
require_once HL_DBBACKUP_DIR_PLUGIN . '/includes/cron.php';
require_once HL_DBBACKUP_DIR_PLUGIN . '/includes/admin.php';

// Register the admin page under Plugins.
yourls_add_action( 'plugins_loaded', 'hl_dbbackup_register_admin_page' );

// Handle authenticated backup downloads before admin HTML headers are sent.
yourls_add_action( 'load-plugins.php', 'hl_dbbackup_handle_download' );

// Intercept secret-token cron endpoint requests before fallback/404 plugins run.
yourls_add_action( 'pre_load_template', 'hl_dbbackup_handle_cron_request', 1 );

// Reserve the cron endpoint slug so no short link can claim it.
yourls_add_filter( 'keyword_is_reserved', 'hl_dbbackup_reserve_cron_slug' );
