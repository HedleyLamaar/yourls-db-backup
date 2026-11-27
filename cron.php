<?php
/**
 * CLI Cron Runner for YOURLS Database Backup.
 *
 * Example (Docker host crontab):
 *   0 2 * * * docker exec tbgbz php /var/www/html/user/plugins/yourls-db-backup/cron.php
 *
 * Example (VPS / Shared Hosting crontab):
 *   0 2 * * * php /path/to/yourls/user/plugins/yourls-db-backup/cron.php
 */

if ( PHP_SAPI !== 'cli' ) {
    http_response_code( 403 );
    echo "CLI access only.\n";
    exit( 1 );
}

$yourls_root = dirname( __FILE__, 4 );
$loader      = $yourls_root . '/includes/load-yourls.php';

if ( !is_file( $loader ) ) {
    fwrite( STDERR, "ERROR: Could not locate YOURLS loader at {$loader}\n" );
    exit( 1 );
}

require_once $loader;

if ( !function_exists( 'hl_dbbackup_run_cron_backup' ) ) {
    fwrite( STDERR, "ERROR: YOURLS Database Backup plugin is not active.\n" );
    exit( 1 );
}

$force = in_array( '--force', $argv ?? array(), true );

if ( !$force && !hl_dbbackup_is_cron_enabled() ) {
    fwrite( STDERR, "SKIPPED: Automatic cron backups are disabled in YOURLS Admin -> Plugins -> Database Backup (pass --force to override).\n" );
    exit( 0 );
}

$res = hl_dbbackup_run_cron_backup( 'cli' );

if ( !$res['ok'] ) {
    fwrite( STDERR, "ERROR: Backup failed: {$res['error']}\n" );
    exit( 1 );
}

$summary = "OK: Created {$res['filename']} (" . hl_dbbackup_format_bytes( $res['size'] ) . ", {$res['tables']} tables, {$res['rows']} rows)";
if ( !empty( $res['pruned'] ) ) {
    $summary .= ' | Pruned ' . count( $res['pruned'] ) . ' oldest backup(s)';
}
fwrite( STDOUT, $summary . "\n" );
exit( 0 );
