<?php

if ( !defined( 'YOURLS_ABSPATH' ) ) {
    die();
}

/**
 * Register the Database Backup admin page.
 */
function hl_dbbackup_register_admin_page() {
    yourls_register_plugin_page(
        'hl_dbbackup',
        'Database Backup',
        'hl_dbbackup_display_admin_page'
    );
}

/**
 * Serve authenticated backup downloads before YOURLS outputs HTML headers.
 */
function hl_dbbackup_handle_download() {
    if ( ( $_GET['page'] ?? '' ) !== 'hl_dbbackup' ) {
        return;
    }

    if ( empty( $_GET['hl_dbbackup_download'] ) ) {
        return;
    }

    yourls_verify_nonce( 'hl_dbbackup_download' );

    $filename = (string) $_GET['hl_dbbackup_download'];
    if ( !hl_dbbackup_is_valid_filename( $filename ) ) {
        yourls_die( 'Invalid backup filename.', 'Database Backup', 400 );
    }

    $path = hl_dbbackup_get_backup_dir() . '/' . $filename;
    if ( !is_file( $path ) || !is_readable( $path ) ) {
        yourls_die( 'Backup file not found.', 'Database Backup', 404 );
    }

    while ( ob_get_level() > 0 ) {
        ob_end_clean();
    }

    $mime = substr( $filename, -3 ) === '.gz' ? 'application/gzip' : 'application/sql';
    header( 'Content-Description: File Transfer' );
    header( 'Content-Type: ' . $mime );
    header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
    header( 'Content-Length: ' . (string) filesize( $path ) );
    header( 'Cache-Control: no-store, no-cache, must-revalidate' );
    header( 'Pragma: no-cache' );

    readfile( $path );
    die();
}

/**
 * Render and process the Database Backup admin page.
 */
function hl_dbbackup_display_admin_page() {
    $notices = array();

    // Handle POST actions.
    if ( $_SERVER['REQUEST_METHOD'] === 'POST' ) {
        if ( isset( $_POST['hl_dbbackup_save_settings'] ) ) {
            yourls_verify_nonce( 'hl_dbbackup_settings' );
            $notices[] = hl_dbbackup_process_save_settings();
        } elseif ( isset( $_POST['hl_dbbackup_use_outside_dir'] ) ) {
            yourls_verify_nonce( 'hl_dbbackup_settings' );
            if ( hl_dbbackup_is_path_locked() ) {
                $notices[] = array( 'type' => 'error', 'html' => 'Backup directory is locked via <code>HL_DBBACKUP_DIR</code> in <code>user/config.php</code>.' );
            } elseif ( !hl_dbbackup_outside_dir_ready() ) {
                $notices[] = array( 'type' => 'error', 'html' => '<code>' . yourls_esc_html( hl_dbbackup_recommended_outside_dir() ) . '</code> is not currently mounted or writable.' );
            } else {
                yourls_update_option( HL_DBBACKUP_OPT_PATH, hl_dbbackup_recommended_outside_dir() );
                $notices[] = array( 'type' => 'success', 'html' => 'Switched Backup Directory to <code>' . yourls_esc_html( hl_dbbackup_recommended_outside_dir() ) . '</code> (outside webroot). You may safely delete any old backups left in <code>user/backups</code>.' );
            }
        } elseif ( isset( $_POST['hl_dbbackup_save_cron'] ) ) {
            yourls_verify_nonce( 'hl_dbbackup_cron' );
            $notices[] = hl_dbbackup_process_save_cron();
        } elseif ( isset( $_POST['hl_dbbackup_regen_token'] ) ) {
            yourls_verify_nonce( 'hl_dbbackup_cron' );
            hl_dbbackup_regenerate_cron_token();
            $notices[] = array( 'type' => 'success', 'html' => 'Generated a new cron secret token. Update any external <code>curl</code> or web-cron URLs with the new token.' );
        } elseif ( isset( $_POST['hl_dbbackup_run_backup'] ) ) {
            yourls_verify_nonce( 'hl_dbbackup_run' );
            $res = hl_dbbackup_create_backup( 'standard' );
            if ( $res['ok'] ) {
                $msg = 'Backup created: <code>' . yourls_esc_html( $res['filename'] ) . '</code> ('
                    . yourls_esc_html( hl_dbbackup_format_bytes( $res['size'] ) ) . ', '
                    . (int) $res['tables'] . ' tables, ' . (int) $res['rows'] . ' rows).';
                if ( !empty( $res['pruned'] ) ) {
                    $msg .= ' Pruned ' . count( $res['pruned'] ) . ' oldest backup(s) per retention limit.';
                }
                $notices[] = array( 'type' => 'success', 'html' => $msg );
            } else {
                $notices[] = array( 'type' => 'error', 'html' => 'Backup failed: ' . yourls_esc_html( $res['error'] ) );
            }
        } elseif ( isset( $_POST['hl_dbbackup_delete_file'] ) ) {
            yourls_verify_nonce( 'hl_dbbackup_delete' );
            $file = (string) ( $_POST['hl_dbbackup_filename'] ?? '' );
            $del  = hl_dbbackup_delete_backup( $file );
            if ( $del['ok'] ) {
                $notices[] = array( 'type' => 'success', 'html' => 'Deleted backup: <code>' . yourls_esc_html( $file ) . '</code>.' );
            } else {
                $notices[] = array( 'type' => 'error', 'html' => yourls_esc_html( $del['error'] ) );
            }
        } elseif ( isset( $_POST['hl_dbbackup_restore_file'] ) ) {
            yourls_verify_nonce( 'hl_dbbackup_restore' );
            $confirm = trim( (string) ( $_POST['hl_dbbackup_confirm'] ?? '' ) );
            $file    = (string) ( $_POST['hl_dbbackup_filename'] ?? '' );

            if ( $confirm !== 'RESTORE' ) {
                $notices[] = array( 'type' => 'error', 'html' => 'Restore cancelled: you must type <code>RESTORE</code> in all caps to confirm.' );
            } elseif ( !hl_dbbackup_is_valid_filename( $file ) ) {
                $notices[] = array( 'type' => 'error', 'html' => 'Invalid backup filename.' );
            } else {
                $res = hl_dbbackup_restore_from_file( hl_dbbackup_get_backup_dir() . '/' . $file );
                if ( $res['ok'] ) {
                    $notices[] = array(
                        'type' => 'success',
                        'html' => 'Database restored from <code>' . yourls_esc_html( $file ) . '</code> ('
                            . (int) $res['tables'] . ' tables swapped atomically). Pre-restore safety snapshot saved as <code>'
                            . yourls_esc_html( $res['safety_backup'] ) . '</code>.',
                    );
                } else {
                    $notices[] = array( 'type' => 'error', 'html' => yourls_esc_html( $res['error'] ) );
                }
            }
        } elseif ( isset( $_POST['hl_dbbackup_restore_upload'] ) ) {
            yourls_verify_nonce( 'hl_dbbackup_upload' );
            $notices[] = hl_dbbackup_process_upload_restore();
        }
    }

    $storage       = hl_dbbackup_ensure_storage_dir();
    $backup_dir    = hl_dbbackup_get_backup_dir();
    $outside_dir   = hl_dbbackup_recommended_outside_dir();
    $outside_ready = hl_dbbackup_outside_dir_ready();
    $is_docker     = hl_dbbackup_is_docker();
    $in_webroot    = hl_dbbackup_is_inside_webroot( $backup_dir );
    $zlib_ok       = hl_dbbackup_zlib_available();
    $max_backups   = hl_dbbackup_get_max_backups();
    $scope         = hl_dbbackup_get_scope();
    $use_compress  = hl_dbbackup_use_compression();
    $path_locked   = hl_dbbackup_is_path_locked();
    $backups       = hl_dbbackup_list_backups();

    $cron_status   = hl_dbbackup_get_cron_status();
    $cron_token    = hl_dbbackup_get_cron_token();
    $cron_freqs    = hl_dbbackup_cron_frequencies();
    $cron_cfg      = hl_dbbackup_get_cron_config();
    $cron_expr     = hl_dbbackup_build_cron_expression( $cron_cfg );
    $cron_endpoint = yourls_link( HL_DBBACKUP_CRON_SLUG );
    $cron_cli_path = HL_DBBACKUP_DIR_PLUGIN . '/cron.php';

    $nonce_settings = yourls_create_nonce( 'hl_dbbackup_settings' );
    $nonce_cron     = yourls_create_nonce( 'hl_dbbackup_cron' );
    $nonce_run      = yourls_create_nonce( 'hl_dbbackup_run' );
    $nonce_delete   = yourls_create_nonce( 'hl_dbbackup_delete' );
    $nonce_restore  = yourls_create_nonce( 'hl_dbbackup_restore' );
    $nonce_upload   = yourls_create_nonce( 'hl_dbbackup_upload' );
    $nonce_download = yourls_create_nonce( 'hl_dbbackup_download' );
    $page_url       = yourls_admin_url( 'plugins.php?page=hl_dbbackup' );

    // Reusable alternating section card styles & Docker-only callout styles.
    $card_alt   = 'padding:16px 18px;margin:16px 0;background:#f4f7fa;border:1px solid #d4dde7;border-radius:6px;';
    $card_light = 'padding:16px 18px;margin:16px 0;background:#ffffff;border:1px solid #d4dde7;border-radius:6px;';
    $docker_box = 'border:1.5px dashed #3b82f6;background:#eff6ff;border-radius:5px;padding:10px 12px;';
    $docker_tag = '<span style="display:inline-block;background:#dbeafe;color:#1d4ed8;font-size:11px;font-weight:bold;padding:1px 6px;border-radius:3px;vertical-align:middle;margin-right:6px;">Docker Only</span>';

    echo '<div style="max-width:960px;">';
    echo '<h2>YOURLS Database Backup &amp; Restore</h2>';

    foreach ( $notices as $n ) {
        $bg     = $n['type'] === 'success' ? '#e8f7ee' : '#fdecec';
        $border = $n['type'] === 'success' ? '#2e8b57' : '#c0392b';
        echo '<div style="padding:10px 14px;margin:12px 0;background:' . $bg . ';border-left:4px solid ' . $border . ';border-radius:4px;">'
            . $n['html'] . '</div>';
    }

    // =========================================================================
    // SECTION 1: Environment Status (alt card)
    // =========================================================================
    $runtime_html = '🟢 <strong>Runtime Environment:</strong> '
        . ( $is_docker ? 'Docker / Container detected' : 'Standard Host / Bare Metal detected' );

    $dir_status_html = $storage['ok']
        ? '🟢 <strong>Backup Directory:</strong> Writable (<code>' . yourls_esc_html( $backup_dir ) . '</code>)'
        : '🔴 <strong>Backup Directory:</strong> Not Writable (<code>' . yourls_esc_html( $backup_dir ) . '</code>)';

    $web_status_html = $in_webroot
        ? '🟡 <strong>Webroot Exposure:</strong> Inside Webroot (<code>.htaccess</code> + <code>index.php</code> applied — may be ignored by Nginx, Caddy, IIS, or PHP-FPM)'
        : '🟢 <strong>Webroot Exposure:</strong> Outside Webroot (Recommended)';

    if ( $zlib_ok && $use_compress ) {
        $gz_status_html = '🟢 <strong>Gzip Compression (<code>zlib</code>):</strong> Available &amp; Enabled (<code>.sql.gz</code>)';
    } elseif ( $zlib_ok ) {
        $gz_status_html = '🟡 <strong>Gzip Compression (<code>zlib</code>):</strong> Available but Disabled in Settings (plain <code>.sql</code>)';
    } else {
        $gz_status_html = '🟡 <strong>Gzip Compression (<code>zlib</code>):</strong> Unavailable — falling back to plain <code>.sql</code>';
    }

    if ( !$cron_status['enabled'] ) {
        $cron_status_html = '🟡 <strong>Automatic Cron Backups:</strong> Disabled — enable under <em>Automatic Backups (Cron Job)</em> below to schedule runs';
    } elseif ( $cron_status['last_run'] === 0 ) {
        $cron_status_html = '🟡 <strong>Automatic Cron Backups:</strong> Enabled — waiting for first scheduled run (add a cron command below)';
    } elseif ( $cron_status['last_status'] === 'ok' ) {
        $cron_status_html = '🟢 <strong>Automatic Cron Backups:</strong> Enabled — Last run succeeded on '
            . yourls_esc_html( gmdate( 'Y-m-d H:i:s', $cron_status['last_run'] ) ) . ' UTC (<code>'
            . yourls_esc_html( $cron_status['last_msg'] ) . '</code>)';
    } else {
        $cron_status_html = '🔴 <strong>Automatic Cron Backups:</strong> Enabled — Last run failed on '
            . yourls_esc_html( gmdate( 'Y-m-d H:i:s', $cron_status['last_run'] ) ) . ' UTC ('
            . yourls_esc_html( $cron_status['last_msg'] ) . ')';
    }

    $php_limits_html = '🟢 <strong>PHP Limits:</strong> <code>memory_limit=' . yourls_esc_html( (string) ini_get( 'memory_limit' ) ) . '</code>, '
        . '<code>max_execution_time=' . yourls_esc_html( (string) ini_get( 'max_execution_time' ) ) . 's</code>, '
        . '<code>upload_max_filesize=' . yourls_esc_html( (string) ini_get( 'upload_max_filesize' ) ) . '</code>, '
        . '<code>post_max_size=' . yourls_esc_html( (string) ini_get( 'post_max_size' ) ) . '</code>';

    echo '<div style="' . $card_alt . '">';
    echo '<h3 style="margin-top:0;">Environment Status</h3>';
    echo '<ul style="list-style:none;margin:8px 0 0 0;padding:0;line-height:1.7;">';
    echo '<li>' . $runtime_html . '</li>';
    echo '<li>' . $dir_status_html . '</li>';
    echo '<li>' . $web_status_html . '</li>';
    echo '<li>' . $gz_status_html . '</li>';
    echo '<li>' . $cron_status_html . '</li>';
    echo '<li>' . $php_limits_html . '</li>';
    echo '</ul>';

    // Actionable "How to Resolve" box whenever Webroot Exposure is yellow or Directory is red.
    if ( $in_webroot || !$storage['ok'] ) {
        echo '<div style="margin-top:12px;padding:12px 14px;background:#fff8e6;border:1px solid #f0c36d;border-left:4px solid #d97706;border-radius:4px;">';

        if ( !$storage['ok'] ) {
            echo '<strong>🔴 Why Backup Directory Is Red:</strong> PHP cannot write to <code>' . yourls_esc_html( $backup_dir ) . '</code>.<br />';
            echo '<small>Create the folder and grant write ownership to your PHP/web worker user (typically <code>www-data</code> / UID <code>33:33</code>), or choose another writable path under <strong>Backup Settings</strong>.</small>';
        }

        if ( $in_webroot ) {
            if ( !$storage['ok'] ) {
                echo '<hr style="border:none;border-top:1px solid #ecd39c;margin:10px 0;" />';
            }
            echo '<strong>🟡 Why Webroot Exposure Is Yellow &amp; How to Turn It Green:</strong><br />';
            echo '<p style="margin:6px 0;">Your backup directory (<code>' . yourls_esc_html( $backup_dir ) . '</code>) is physically inside the public webroot (<code>' . yourls_esc_html( YOURLS_ABSPATH ) . '</code>). Although this plugin adds <code>.htaccess</code>, <code>index.php</code>, and random filename tokens, web servers such as <strong>Nginx, Caddy, IIS, and some PHP-FPM / Docker setups ignore <code>.htaccess</code></strong>. Moving backups outside the webroot prevents browsers from ever accessing them directly.</p>';

            if ( $outside_ready && !$path_locked ) {
                echo '<form method="post" style="margin:8px 0 10px 0;">';
                echo '<input type="hidden" name="nonce" value="' . yourls_esc_attr( $nonce_settings ) . '" />';
                echo '<input type="submit" name="hl_dbbackup_use_outside_dir" value="Switch to ' . yourls_esc_attr( $outside_dir ) . ' (Detected &amp; Writable)" class="button primary" />';
                echo ' <small style="margin-left:6px;">Detected <code>' . yourls_esc_html( $outside_dir ) . '</code> already mounted and writable!</small>';
                echo '</form>';
            }

            if ( $is_docker ) {
                $docker_prep_cmd = 'mkdir -p ./backups && sudo chown 33:33 ./backups && sudo chmod 750 ./backups';
                $docker_vol_line = '- ./backups:' . $outside_dir;
                $docker_up_cmd   = 'docker compose up -d --no-build';

                echo '<div style="' . $docker_box . 'margin-top:8px;">';
                echo $docker_tag . '<strong>Recommended Fix for Docker:</strong>';
                echo '<ol style="margin:6px 0 0 18px;padding:0;line-height:1.6;">';
                echo '<li>Create a host backup folder next to your <code>docker-compose.yml</code> and grant write access to <code>www-data</code> (UID <code>33:33</code>):';
                echo '<div style="display:flex;align-items:center;gap:6px;margin:4px 0 8px 0;"><pre style="margin:0;padding:6px 8px;background:#fff;border:1px solid #ddd;overflow-x:auto;flex:1;"><code id="hl_dbbackup_fix_docker_mkdir">' . yourls_esc_html( $docker_prep_cmd ) . '</code></pre><button type="button" class="button" onclick="hlDbbCopyFromEl(\'hl_dbbackup_fix_docker_mkdir\', this)">Copy</button></div></li>';

                echo '<li>Add this line under <code>volumes:</code> for your YOURLS service in <code>docker-compose.yml</code>:';
                echo '<div style="display:flex;align-items:center;gap:6px;margin:4px 0 8px 0;"><pre style="margin:0;padding:6px 8px;background:#fff;border:1px solid #ddd;overflow-x:auto;flex:1;"><code id="hl_dbbackup_fix_docker_vol">' . yourls_esc_html( $docker_vol_line ) . '</code></pre><button type="button" class="button" onclick="hlDbbCopyFromEl(\'hl_dbbackup_fix_docker_vol\', this)">Copy</button></div></li>';

                echo '<li>Recreate the container to attach the mount:';
                echo '<div style="display:flex;align-items:center;gap:6px;margin:4px 0 8px 0;"><pre style="margin:0;padding:6px 8px;background:#fff;border:1px solid #ddd;overflow-x:auto;flex:1;"><code id="hl_dbbackup_fix_docker_up">' . yourls_esc_html( $docker_up_cmd ) . '</code></pre><button type="button" class="button" onclick="hlDbbCopyFromEl(\'hl_dbbackup_fix_docker_up\', this)">Copy</button></div></li>';

                echo '<li>Set <strong>Backup Directory</strong> below to <code>' . yourls_esc_html( $outside_dir ) . '</code> and click <strong>Save Settings</strong> (or click the quick-switch button once mounted), then delete any old files in <code>user/backups</code>.</li>';
                echo '</ol>';
                echo '</div>';
            } else {
                $parent_outside = rtrim( dirname( rtrim( YOURLS_ABSPATH, '/\\' ) ), '/\\' ) . '/yourls-backups';
                $host_prep_cmd  = 'sudo mkdir -p ' . $outside_dir . ' && sudo chown www-data:www-data ' . $outside_dir . ' && sudo chmod 750 ' . $outside_dir;
                $nginx_deny     = "location ^~ /user/backups/ {\n    deny all;\n    return 403;\n}";

                echo '<p style="margin:8px 0 4px 0;"><strong>Recommended Fix for VPS / Bare Metal / Shared Hosting:</strong></p>';
                echo '<ol style="margin:4px 0 0 18px;padding:0;line-height:1.6;">';
                echo '<li>Create a writable directory outside your webroot (such as <code>' . yourls_esc_html( $outside_dir ) . '</code> or <code>' . yourls_esc_html( $parent_outside ) . '</code>):';
                echo '<div style="display:flex;align-items:center;gap:6px;margin:4px 0 8px 0;"><pre style="margin:0;padding:6px 8px;background:#fff;border:1px solid #ddd;overflow-x:auto;flex:1;"><code id="hl_dbbackup_fix_host_mkdir">' . yourls_esc_html( $host_prep_cmd ) . '</code></pre><button type="button" class="button" onclick="hlDbbCopyFromEl(\'hl_dbbackup_fix_host_mkdir\', this)">Copy</button></div></li>';
                echo '<li>Set <strong>Backup Directory</strong> below to <code>' . yourls_esc_html( $outside_dir ) . '</code> and click <strong>Save Settings</strong>, then delete any old files in <code>user/backups</code>.</li>';
                echo '<li><em>Alternative (if shared hosting restricts paths outside webroot):</em> Verify that direct file URLs inside <code>user/backups/</code> return <code>403 Forbidden</code>. On Nginx, add this rule to your server block:';
                echo '<div style="display:flex;align-items:center;gap:6px;margin:4px 0 0 0;"><pre style="margin:0;padding:6px 8px;background:#fff;border:1px solid #ddd;overflow-x:auto;flex:1;"><code id="hl_dbbackup_fix_nginx">' . yourls_esc_html( $nginx_deny ) . '</code></pre><button type="button" class="button" onclick="hlDbbCopyFromEl(\'hl_dbbackup_fix_nginx\', this)">Copy</button></div></li>';
                echo '</ol>';
            }
        }

        echo '</div>';
    }
    echo '</div>';

    // Security & Storage notes callout.
    echo '<div style="padding:12px 16px;margin:16px 0;background:#fff8e6;border:1px solid #f0c36d;border-left:4px solid #d97706;border-radius:4px;">';
    echo '<strong>Security &amp; Storage Notes:</strong>';
    echo '<ul style="margin:6px 0 0 18px;padding:0;">';
    echo '<li><strong>Sensitive Data:</strong> Backups contain your entire YOURLS database, including links, click logs, and plugin tokens/secrets stored in <code>yourls_options</code>.</li>';
    echo '<li><strong>Default Outside-Webroot Support:</strong> If <code>' . yourls_esc_html( $outside_dir ) . '</code> exists and is writable, this plugin uses it automatically; otherwise it falls back to <code>user/backups</code>.</li>';
    echo '<li><strong>Off-Site Copies:</strong> Local backups protect against accidental edits or bad updates, not disk or server failure. Download backups or sync them off-site periodically.</li>';
    echo '</ul>';
    echo '</div>';

    // =========================================================================
    // SECTION 2: Create Backup (light card)
    // =========================================================================
    echo '<div style="' . $card_light . '">';
    echo '<h3 style="margin-top:0;">Create Backup</h3>';
    echo '<form method="post" style="margin:0;">';
    echo '<input type="hidden" name="nonce" value="' . yourls_esc_attr( $nonce_run ) . '" />';
    echo '<input type="submit" name="hl_dbbackup_run_backup" value="Create Backup Now" class="button primary"' . ( $storage['ok'] ? '' : ' disabled="disabled"' ) . ' />';
    echo ' <small style="margin-left:8px;">Scope: <code>' . ( $scope === 'all' ? 'All tables in database' : YOURLS_DB_PREFIX . '* tables only' ) . '</code> | Retention: <code>' . ( $max_backups === 0 ? 'Unlimited' : 'Keep newest ' . $max_backups ) . '</code></small>';
    echo '</form>';
    echo '</div>';

    // =========================================================================
    // SECTION 3: Stored Backups (alt card)
    // =========================================================================
    echo '<div style="' . $card_alt . '">';
    echo '<h3 style="margin-top:0;">Stored Backups (' . count( $backups ) . ')</h3>';
    if ( empty( $backups ) ) {
        echo '<p style="margin-bottom:0;">No backups found in <code>' . yourls_esc_html( $backup_dir ) . '</code>.</p>';
    } else {
        echo '<table style="width:100%;border-collapse:collapse;background:#ffffff;border:1px solid #dce3ec;">';
        echo '<thead><tr style="border-bottom:2px solid #cbd5e1;background:#eef2f6;text-align:left;">';
        echo '<th style="padding:8px;">Filename</th>';
        echo '<th style="padding:8px;">Type</th>';
        echo '<th style="padding:8px;">Created (UTC)</th>';
        echo '<th style="padding:8px;">Size</th>';
        echo '<th style="padding:8px;">Actions</th>';
        echo '</tr></thead><tbody>';

        foreach ( $backups as $item ) {
            $dl_url = $page_url
                . '&hl_dbbackup_download=' . rawurlencode( $item['filename'] )
                . '&nonce=' . rawurlencode( $nonce_download );
            $type_label = $item['type'] === 'pre-restore'
                ? '<span style="color:#1d4ed8;font-weight:bold;">Pre-Restore Safety</span>'
                : 'Backup';

            echo '<tr style="border-bottom:1px solid #e5e7eb;">';
            echo '<td style="padding:8px;"><code>' . yourls_esc_html( $item['filename'] ) . '</code></td>';
            echo '<td style="padding:8px;">' . $type_label . '</td>';
            echo '<td style="padding:8px;">' . yourls_esc_html( gmdate( 'Y-m-d H:i:s', $item['mtime'] ) ) . '</td>';
            echo '<td style="padding:8px;">' . yourls_esc_html( hl_dbbackup_format_bytes( $item['size'] ) ) . '</td>';
            echo '<td style="padding:8px;white-space:nowrap;">';

            echo '<a href="' . yourls_esc_attr( $dl_url ) . '" class="button" style="margin-right:6px;">Download</a>';

            echo '<form method="post" style="display:inline;margin-right:6px;" onsubmit="return confirm(\'Delete backup ' . yourls_esc_attr( $item['filename'] ) . '?\');">';
            echo '<input type="hidden" name="nonce" value="' . yourls_esc_attr( $nonce_delete ) . '" />';
            echo '<input type="hidden" name="hl_dbbackup_filename" value="' . yourls_esc_attr( $item['filename'] ) . '" />';
            echo '<input type="submit" name="hl_dbbackup_delete_file" value="Delete" class="button" />';
            echo '</form>';

            echo '<form method="post" style="display:inline;" onsubmit="return confirm(\'WARNING: This will overwrite your live YOURLS database with ' . yourls_esc_attr( $item['filename'] ) . '. A pre-restore safety backup will be created first. Continue?\');">';
            echo '<input type="hidden" name="nonce" value="' . yourls_esc_attr( $nonce_restore ) . '" />';
            echo '<input type="hidden" name="hl_dbbackup_filename" value="' . yourls_esc_attr( $item['filename'] ) . '" />';
            echo '<input type="text" name="hl_dbbackup_confirm" size="8" placeholder="RESTORE" style="margin-right:4px;" required="required" />';
            echo '<input type="submit" name="hl_dbbackup_restore_file" value="Restore" class="button" />';
            echo '</form>';

            echo '</td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
    }
    echo '</div>';

    // =========================================================================
    // SECTION 4: Upload & Restore Backup File (light card)
    // =========================================================================
    echo '<div style="' . $card_light . '">';
    echo '<h3 style="margin-top:0;">Upload &amp; Restore Backup File</h3>';

    echo '<div style="padding:10px 14px;margin:10px 0 14px 0;background:#fdecec;border:1px solid #f5c2c2;border-left:4px solid #c0392b;border-radius:4px;">';
    echo '<strong>Restore Warnings:</strong>';
    echo '<ul style="margin:6px 0 0 18px;padding:0;">';
    echo '<li><strong>Overwrites Live Data:</strong> Restoring replaces your current links, click statistics, and options with the backup contents. Any links or changes created since that backup will be lost.</li>';
    echo '<li><strong>Safety Mechanism:</strong> Before restoring, the plugin automatically creates a <code>pre-restore-</code> safety backup (never auto-pruned), loads the SQL into temporary staging tables, and swaps live tables atomically only if every statement succeeds.</li>';
    echo '<li><strong>Version Compatibility:</strong> Restoring a backup taken on a different YOURLS major/minor version may cause schema mismatches if core tables changed.</li>';
    echo '</ul>';
    echo '</div>';

    echo '<form method="post" enctype="multipart/form-data" style="margin:0;" onsubmit="return confirm(\'WARNING: This will overwrite your live YOURLS database with the uploaded SQL file. A pre-restore safety backup will be created first. Continue?\');">';
    echo '<input type="hidden" name="nonce" value="' . yourls_esc_attr( $nonce_upload ) . '" />';
    echo '<p style="margin:0;">';
    echo '<input type="file" name="hl_dbbackup_file" accept=".sql,.gz" required="required" /> ';
    echo '<input type="text" name="hl_dbbackup_confirm" size="10" placeholder="Type RESTORE" required="required" /> ';
    echo '<input type="submit" name="hl_dbbackup_restore_upload" value="Upload &amp; Restore" class="button" />';
    echo '<br /><small>Accepts <code>.sql</code> or <code>.sql.gz</code> files up to PHP\'s <code>upload_max_filesize</code> (' . yourls_esc_html( (string) ini_get( 'upload_max_filesize' ) ) . ').</small>';
    echo '</p>';
    echo '</form>';
    echo '</div>';

    // =========================================================================
    // SECTION 5: Automatic Backups / Cron Job (alt card)
    // =========================================================================
    echo '<div style="' . $card_alt . '">';
    echo '<h3 style="margin-top:0;">Automatic Backups (Cron Job)</h3>';
    echo '<p style="margin:0 0 12px 0;font-size:12px;color:#334155;">'
        . $docker_tag
        . 'Settings and commands inside a <strong>blue dashed border</strong> apply only if you run YOURLS in Docker. Bare-metal, VPS, and shared-hosting users can leave them blank and skip them.</p>';

    echo '<form method="post" style="margin-bottom:14px;">';
    echo '<input type="hidden" name="nonce" value="' . yourls_esc_attr( $nonce_cron ) . '" />';
    echo '<table style="border-collapse:separate;border-spacing:0 10px;width:100%;max-width:820px;">';

    echo '<tr>';
    echo '<th style="text-align:left;padding-right:16px;vertical-align:top;width:190px;">Enable Cron Backups</th>';
    echo '<td>';
    echo '<label><input type="checkbox" name="hl_dbbackup_cron_enabled" value="1"' . ( $cron_status['enabled'] ? ' checked="checked"' : '' ) . ' /> Allow scheduled backups via CLI (<code>cron.php</code>) and secret-token HTTP endpoint</label>';
    echo '<br /><small>Scheduled backups respect your Table Scope, Compression, and Maximum Stored Backups settings.</small>';
    echo '</td>';
    echo '</tr>';

    echo '<tr>';
    echo '<th style="text-align:left;padding-right:16px;vertical-align:top;"><label for="hl_dbbackup_cron_freq">Frequency</label></th>';
    echo '<td>';
    echo '<select id="hl_dbbackup_cron_freq" name="hl_dbbackup_cron_freq">';
    foreach ( $cron_freqs as $key => $label ) {
        echo '<option value="' . yourls_esc_attr( $key ) . '"' . ( $cron_cfg['freq'] === $key ? ' selected="selected"' : '' ) . '>'
            . yourls_esc_html( $label ) . '</option>';
    }
    echo '</select>';
    echo '</td>';
    echo '</tr>';

    // Time of Day row (Hour & Minute).
    echo '<tr id="hl_dbbackup_row_time">';
    echo '<th style="text-align:left;padding-right:16px;vertical-align:top;">Time of Day (Server Time)</th>';
    echo '<td>';
    echo '<span id="hl_dbbackup_wrap_hour"><label for="hl_dbbackup_cron_hour">Hour:</label> ';
    echo '<select id="hl_dbbackup_cron_hour" name="hl_dbbackup_cron_hour" style="margin-right:10px;">';
    for ( $h = 0; $h <= 23; $h++ ) {
        $ampm  = $h === 0 ? '12 AM' : ( $h < 12 ? $h . ' AM' : ( $h === 12 ? '12 PM' : ( $h - 12 ) . ' PM' ) );
        $label = sprintf( '%02d (%s)', $h, $ampm );
        echo '<option value="' . $h . '"' . ( $cron_cfg['hour'] === $h ? ' selected="selected"' : '' ) . '>' . yourls_esc_html( $label ) . '</option>';
    }
    echo '</select></span>';

    echo '<span id="hl_dbbackup_wrap_minute"><label for="hl_dbbackup_cron_minute">Minute:</label> ';
    echo '<select id="hl_dbbackup_cron_minute" name="hl_dbbackup_cron_minute">';
    for ( $m = 0; $m <= 59; $m++ ) {
        $label = sprintf( '%02d', $m );
        echo '<option value="' . $m . '"' . ( $cron_cfg['minute'] === $m ? ' selected="selected"' : '' ) . '>' . yourls_esc_html( $label ) . '</option>';
    }
    echo '</select></span>';
    echo '<br /><small>Commands below update live as you change the schedule. Uses your host server\'s cron timezone.</small>';
    echo '</td>';
    echo '</tr>';

    // Day of Week row (Weekly).
    $days = array( 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday' );
    echo '<tr id="hl_dbbackup_row_dow">';
    echo '<th style="text-align:left;padding-right:16px;vertical-align:top;"><label for="hl_dbbackup_cron_dow">Day of Week</label></th>';
    echo '<td>';
    echo '<select id="hl_dbbackup_cron_dow" name="hl_dbbackup_cron_dow">';
    foreach ( $days as $idx => $day_name ) {
        echo '<option value="' . $idx . '"' . ( $cron_cfg['dow'] === $idx ? ' selected="selected"' : '' ) . '>' . yourls_esc_html( $day_name ) . '</option>';
    }
    echo '</select>';
    echo '</td>';
    echo '</tr>';

    // Day of Month row (Monthly).
    echo '<tr id="hl_dbbackup_row_dom">';
    echo '<th style="text-align:left;padding-right:16px;vertical-align:top;"><label for="hl_dbbackup_cron_dom">Day of Month</label></th>';
    echo '<td>';
    echo '<select id="hl_dbbackup_cron_dom" name="hl_dbbackup_cron_dom">';
    for ( $d = 1; $d <= 28; $d++ ) {
        echo '<option value="' . $d . '"' . ( $cron_cfg['dom'] === $d ? ' selected="selected"' : '' ) . '>' . $d . '</option>';
    }
    echo '</select> <small>(Days 1–28 work reliably across all months including February.)</small>';
    echo '</td>';
    echo '</tr>';

    // Custom cron expression row.
    echo '<tr id="hl_dbbackup_row_custom">';
    echo '<th style="text-align:left;padding-right:16px;vertical-align:top;"><label for="hl_dbbackup_cron_custom">Custom Cron Expression</label></th>';
    echo '<td>';
    echo '<input type="text" id="hl_dbbackup_cron_custom" name="hl_dbbackup_cron_custom" size="25" value="' . yourls_esc_attr( $cron_cfg['custom'] ) . '" placeholder="0 2 * * *" />';
    echo '<br /><small>Standard 5-field cron format: <code>minute hour day-of-month month day-of-week</code> (e.g. <code>30 3 * * 1,4</code>).</small>';
    echo '</td>';
    echo '</tr>';

    // Docker Container Name row (bordered Docker Only).
    echo '<tr>';
    echo '<td colspan="2" style="padding:4px 0;">';
    echo '<div style="' . $docker_box . '">';
    echo '<div style="margin-bottom:6px;">' . $docker_tag . '<label for="hl_dbbackup_cron_container"><strong>Docker Container Name</strong></label></div>';
    echo '<input type="text" id="hl_dbbackup_cron_container" name="hl_dbbackup_cron_container" size="34" value="' . yourls_esc_attr( $cron_cfg['container'] ) . '" placeholder="Enter your container name." />';
    echo '<br /><small>If you are running YOURLS in Docker, enter your container name here (e.g. <code>yourls</code>) to automatically build it into the Docker cron command below. Leave blank if you are not using Docker.</small>';
    echo '</div>';
    echo '</td>';
    echo '</tr>';

    // Cron Secret Token row.
    echo '<tr>';
    echo '<th style="text-align:left;padding-right:16px;vertical-align:top;">Cron Secret Token</th>';
    echo '<td>';
    echo '<input type="text" id="hl_dbbackup_cron_token_field" readonly="readonly" size="52" value="' . yourls_esc_attr( $cron_token ) . '" onclick="this.select();" /> ';
    echo '<button type="button" class="button" onclick="hlDbbCopyFromEl(\'hl_dbbackup_cron_token_field\', this)">Copy Token</button> ';
    echo '<input type="submit" name="hl_dbbackup_regen_token" value="Regenerate Token" class="button" onclick="return confirm(\'Regenerate cron token? Existing curl/web-cron jobs will need the new token.\');" />';
    echo '<br /><small>Required for the HTTP endpoint options below. Keep this token private.</small>';
    echo '</td>';
    echo '</tr>';

    echo '</table>';
    echo '<p style="margin-bottom:0;"><input type="submit" name="hl_dbbackup_save_cron" value="Save Cron Settings" class="button primary" /></p>';
    echo '</form>';

    $cmd_container = $cron_cfg['container'] !== '' ? $cron_cfg['container'] : 'YOUR_CONTAINER_NAME';
    $cmd_docker    = $cron_expr . ' docker exec ' . $cmd_container . ' php ' . $cron_cli_path . ' >/dev/null 2>&1';
    $cmd_cli       = $cron_expr . ' php ' . $cron_cli_path . ' >/dev/null 2>&1';
    $cmd_curl      = $cron_expr . ' curl -fsS -H "X-YOURLS-Backup-Token: ' . $cron_token . '" "' . $cron_endpoint . '" >/dev/null 2>&1';
    $url_query     = $cron_endpoint . '?token=' . $cron_token;

    $docker_rec_label = $is_docker ? ' (Recommended for your detected Docker environment; bypasses Cloudflare)' : ' (For Docker installs only)';
    $cli_rec_label    = !$is_docker ? ' (Recommended for your detected host environment; bypasses Cloudflare)' : ' (For VPS / Bare Metal / Shared Hosting)';

    echo '<div style="padding:14px;margin:14px 0 0 0;background:#ffffff;border:1px solid #d4dde7;border-radius:5px;">';
    echo '<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px;">';
    echo '<div><strong>Ready-to-Use Cron Commands</strong> &mdash; Active schedule: <code id="hl_dbbackup_expr_preview">' . yourls_esc_html( $cron_expr ) . '</code></div>';
    echo '<button type="button" class="button primary" onclick="hlDbbCopyAll(this)">Copy All Commands</button>';
    echo '</div>';

    // Render Docker command block helper.
    $docker_cmd_block = '<div style="' . $docker_box . 'margin:10px 0;">'
        . '<p style="margin:0 0 6px 0;display:flex;justify-content:space-between;align-items:center;gap:8px;"><span>' . $docker_tag . '<strong>Docker Host Crontab' . $docker_rec_label . ':</strong></span> <button type="button" class="button" onclick="hlDbbCopyFromEl(\'hl_dbbackup_cmd_docker\', this)">Copy</button></p>'
        . '<pre style="margin:0;padding:8px;background:#fff;border:1px solid #bfdbfe;overflow-x:auto;"><code id="hl_dbbackup_cmd_docker">' . yourls_esc_html( $cmd_docker ) . '</code></pre>'
        . '</div>';

    // Render Bare-Metal / VPS CLI command block helper.
    $cli_cmd_block = '<div style="margin:10px 0;">'
        . '<p style="margin:0 0 4px 0;display:flex;justify-content:space-between;align-items:center;gap:8px;"><strong>PHP CLI Crontab' . $cli_rec_label . ':</strong> <button type="button" class="button" onclick="hlDbbCopyFromEl(\'hl_dbbackup_cmd_cli\', this)">Copy</button></p>'
        . '<pre style="margin:0;padding:8px;background:#f9fafb;border:1px solid #ddd;overflow-x:auto;"><code id="hl_dbbackup_cmd_cli">' . yourls_esc_html( $cmd_cli ) . '</code></pre>'
        . '</div>';

    // Put the detected environment's recommended CLI command first.
    if ( $is_docker ) {
        echo $docker_cmd_block;
        echo $cli_cmd_block;
    } else {
        echo $cli_cmd_block;
        echo $docker_cmd_block;
    }

    echo '<div style="margin:10px 0;">';
    echo '<p style="margin:0 0 4px 0;display:flex;justify-content:space-between;align-items:center;gap:8px;"><strong>HTTP Endpoint via <code>curl</code> (header auth, keeps token out of access logs):</strong> <button type="button" class="button" onclick="hlDbbCopyFromEl(\'hl_dbbackup_cmd_curl\', this)">Copy</button></p>';
    echo '<pre style="margin:0;padding:8px;background:#f9fafb;border:1px solid #ddd;overflow-x:auto;"><code id="hl_dbbackup_cmd_curl">' . yourls_esc_html( $cmd_curl ) . '</code></pre>';
    echo '</div>';

    echo '<div style="margin:10px 0 0 0;">';
    echo '<p style="margin:0 0 4px 0;display:flex;justify-content:space-between;align-items:center;gap:8px;"><strong>URL-Only Web Cron Services (e.g. cron-job.org):</strong> <button type="button" class="button" onclick="hlDbbCopyFromEl(\'hl_dbbackup_cmd_url\', this)">Copy</button></p>';
    echo '<pre style="margin:0;padding:8px;background:#f9fafb;border:1px solid #ddd;overflow-x:auto;"><code id="hl_dbbackup_cmd_url">' . yourls_esc_html( $url_query ) . '</code></pre>';
    echo '</div>';

    echo '<p style="margin:10px 0 0 0;"><small><strong>Note:</strong> Add your chosen line to your host <code>crontab -e</code>, cPanel Cron Jobs, or external web-cron service. If your YOURLS site is behind Cloudflare Free plan with Bot Fight Mode enabled, HTTP cron requests may be challenged—use a CLI command instead.</small></p>';
    echo '</div>';
    echo '</div>';

    // =========================================================================
    // SECTION 6: Backup Settings (light card)
    // =========================================================================
    echo '<div style="' . $card_light . '">';
    echo '<h3 style="margin-top:0;">Backup Settings</h3>';
    echo '<form method="post" style="margin:0;">';
    echo '<input type="hidden" name="nonce" value="' . yourls_esc_attr( $nonce_settings ) . '" />';
    echo '<table style="border-collapse:separate;border-spacing:0 10px;width:100%;max-width:820px;">';

    echo '<tr>';
    echo '<th style="text-align:left;padding-right:16px;vertical-align:top;width:190px;"><label for="hl_dbbackup_path">Backup Directory</label></th>';
    echo '<td>';
    echo '<input type="text" id="hl_dbbackup_path" name="hl_dbbackup_path" size="55" value="' . yourls_esc_attr( $backup_dir ) . '"' . ( $path_locked ? ' readonly="readonly"' : '' ) . ' />';
    if ( $path_locked ) {
        echo '<br /><small>Locked via <code>HL_DBBACKUP_DIR</code> constant in <code>user/config.php</code>.</small>';
    } else {
        echo '<br /><small>Leave blank to reset to auto-detected default (<code>' . yourls_esc_html( hl_dbbackup_default_dir() ) . '</code>). Recommended outside-webroot path: <code>' . yourls_esc_html( $outside_dir ) . '</code>. You can also lock this path by defining <code>HL_DBBACKUP_DIR</code> in <code>user/config.php</code>.</small>';
    }
    echo '</td>';
    echo '</tr>';

    echo '<tr>';
    echo '<th style="text-align:left;padding-right:16px;vertical-align:top;"><label for="hl_dbbackup_max_backups">Maximum Stored Backups</label></th>';
    echo '<td>';
    echo '<input type="number" id="hl_dbbackup_max_backups" name="hl_dbbackup_max_backups" min="0" max="1000" value="' . (int) $max_backups . '" style="width:90px;" />';
    echo '<br /><small>Set to <code>0</code> for unlimited. When a limit is set, the oldest standard backups are automatically deleted after each new backup succeeds. Lowering this number prunes older backups on the next backup run. <code>pre-restore-</code> safety snapshots are never auto-deleted.</small>';
    echo '</td>';
    echo '</tr>';

    echo '<tr>';
    echo '<th style="text-align:left;padding-right:16px;vertical-align:top;">Table Scope</th>';
    echo '<td>';
    echo '<label><input type="radio" name="hl_dbbackup_scope" value="prefix"' . ( $scope === 'prefix' ? ' checked="checked"' : '' ) . ' /> Only tables with prefix <code>' . yourls_esc_html( YOURLS_DB_PREFIX ) . '</code> (Recommended)</label><br />';
    echo '<label><input type="radio" name="hl_dbbackup_scope" value="all"' . ( $scope === 'all' ? ' checked="checked"' : '' ) . ' /> All tables in database <code>' . yourls_esc_html( YOURLS_DB_NAME ) . '</code></label>';
    echo '<br /><small>Prefix-only mode is safe on shared databases. Only choose "All tables" if a third-party YOURLS plugin stores data in unprefixed tables and this database is dedicated to YOURLS.</small>';
    echo '</td>';
    echo '</tr>';

    echo '<tr>';
    echo '<th style="text-align:left;padding-right:16px;vertical-align:top;">Compression</th>';
    echo '<td>';
    echo '<label><input type="checkbox" name="hl_dbbackup_compress" value="1"' . ( $use_compress ? ' checked="checked"' : '' ) . ( $zlib_ok ? '' : ' disabled="disabled"' ) . ' /> Compress backups with gzip (<code>.sql.gz</code>)</label>';
    echo '<br /><small>Reduces backup file size significantly when PHP\'s <code>zlib</code> extension is available.</small>';
    echo '</td>';
    echo '</tr>';

    echo '</table>';
    echo '<p style="margin-bottom:0;"><input type="submit" name="hl_dbbackup_save_settings" value="Save Settings" class="button primary" /></p>';
    echo '</form>';
    echo '</div>';

    echo '<p style="margin-top:16px;color:#555;"><small><strong>Performance Note:</strong> Pure-PHP backups and restores are subject to PHP\'s execution time, memory, and upload limits shown above. For very large YOURLS databases (hundreds of thousands of click log rows), use CLI <code>mysqldump</code> instead.</small></p>';
    echo '</div>';

    // Dynamic cron builder + clipboard JavaScript.
    $js_flags    = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
    $js_cli_path = json_encode( $cron_cli_path, $js_flags );
    $js_endpoint = json_encode( $cron_endpoint, $js_flags );
    $js_token    = json_encode( $cron_token, $js_flags );

    echo '<script>
(function() {
    var cliPath  = ' . $js_cli_path . ';
    var endpoint = ' . $js_endpoint . ';
    var token    = ' . $js_token . ';

    function byId(id) {
        return document.getElementById(id);
    }

    function computeCronExpr() {
        var freq = byId("hl_dbbackup_cron_freq").value;
        var hour = parseInt(byId("hl_dbbackup_cron_hour").value, 10) || 0;
        var min  = parseInt(byId("hl_dbbackup_cron_minute").value, 10) || 0;
        var dow  = parseInt(byId("hl_dbbackup_cron_dow").value, 10) || 0;
        var dom  = parseInt(byId("hl_dbbackup_cron_dom").value, 10) || 1;

        if (freq === "hourly") {
            return min + " * * * *";
        }
        if (freq === "twice_daily") {
            var h2 = (hour + 12) % 24;
            var pair = [hour, h2].sort(function(a, b) { return a - b; });
            return min + " " + pair.join(",") + " * * *";
        }
        if (freq === "every_6h") {
            var base = hour % 6;
            return min + " " + [base, base + 6, base + 12, base + 18].join(",") + " * * *";
        }
        if (freq === "weekly") {
            return min + " " + hour + " * * " + dow;
        }
        if (freq === "monthly") {
            return min + " " + hour + " " + dom + " * *";
        }
        if (freq === "custom") {
            var raw = (byId("hl_dbbackup_cron_custom").value || "").trim();
            return raw !== "" ? raw : "0 2 * * *";
        }
        return min + " " + hour + " * * *";
    }

    function updateCronUI() {
        var freq = byId("hl_dbbackup_cron_freq").value;
        byId("hl_dbbackup_row_time").style.display   = (freq === "custom") ? "none" : "";
        byId("hl_dbbackup_wrap_hour").style.display  = (freq === "hourly") ? "none" : "";
        byId("hl_dbbackup_row_dow").style.display    = (freq === "weekly") ? "" : "none";
        byId("hl_dbbackup_row_dom").style.display    = (freq === "monthly") ? "" : "none";
        byId("hl_dbbackup_row_custom").style.display = (freq === "custom") ? "" : "none";

        var expr = computeCronExpr();
        var container = (byId("hl_dbbackup_cron_container").value || "").trim();
        var cmdContainer = container !== "" ? container : "YOUR_CONTAINER_NAME";

        byId("hl_dbbackup_expr_preview").textContent = expr;
        byId("hl_dbbackup_cmd_docker").textContent   = expr + " docker exec " + cmdContainer + " php " + cliPath + " >/dev/null 2>&1";
        byId("hl_dbbackup_cmd_cli").textContent      = expr + " php " + cliPath + " >/dev/null 2>&1";
        byId("hl_dbbackup_cmd_curl").textContent     = expr + " curl -fsS -H \"X-YOURLS-Backup-Token: " + token + "\" \"" + endpoint + "\" >/dev/null 2>&1";
        byId("hl_dbbackup_cmd_url").textContent      = endpoint + "?token=" + token;
    }

    function copyText(text, btn) {
        var origLabel = btn.textContent;
        function showDone() {
            btn.textContent = "Copied!";
            setTimeout(function() { btn.textContent = origLabel; }, 1600);
        }
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(showDone, function() {
                fallbackCopy(text, showDone);
            });
        } else {
            fallbackCopy(text, showDone);
        }
    }

    function fallbackCopy(text, onDone) {
        var ta = document.createElement("textarea");
        ta.value = text;
        ta.style.position = "fixed";
        ta.style.opacity = "0";
        document.body.appendChild(ta);
        ta.focus();
        ta.select();
        try {
            document.execCommand("copy");
            onDone();
        } catch (e) {}
        document.body.removeChild(ta);
    }

    window.hlDbbCopyFromEl = function(elId, btn) {
        var el = byId(elId);
        if (!el) return;
        var val = (typeof el.value === "string") ? el.value : el.textContent;
        copyText(val, btn);
    };

    window.hlDbbCopyAll = function(btn) {
        var all = [
            "# YOURLS Database Backup — Cron Commands (Schedule: " + byId("hl_dbbackup_expr_preview").textContent + ")",
            "# Docker Host Crontab (Docker Only):",
            byId("hl_dbbackup_cmd_docker").textContent,
            "",
            "# VPS / Bare Metal / Shared Hosting PHP CLI Crontab:",
            byId("hl_dbbackup_cmd_cli").textContent,
            "",
            "# HTTP Endpoint via curl (header auth):",
            byId("hl_dbbackup_cmd_curl").textContent,
            "",
            "# URL-Only Web Cron Services (e.g. cron-job.org):",
            byId("hl_dbbackup_cmd_url").textContent
        ].join("\n");
        copyText(all, btn);
    };

    var watchIds = [
        "hl_dbbackup_cron_freq",
        "hl_dbbackup_cron_hour",
        "hl_dbbackup_cron_minute",
        "hl_dbbackup_cron_dow",
        "hl_dbbackup_cron_dom",
        "hl_dbbackup_cron_custom",
        "hl_dbbackup_cron_container"
    ];
    for (var i = 0; i < watchIds.length; i++) {
        var el = byId(watchIds[i]);
        if (el) {
            el.addEventListener("change", updateCronUI);
            el.addEventListener("input", updateCronUI);
        }
    }

    updateCronUI();
})();
</script>';
}

/**
 * Save sanitized backup settings from the admin form.
 *
 * @return array{type:string,html:string}
 */
function hl_dbbackup_process_save_settings() {
    if ( !hl_dbbackup_is_path_locked() ) {
        $path = isset( $_POST['hl_dbbackup_path'] ) ? trim( (string) $_POST['hl_dbbackup_path'] ) : '';
        if ( $path === '' ) {
            $path = hl_dbbackup_default_dir();
        }
        yourls_update_option( HL_DBBACKUP_OPT_PATH, rtrim( $path, '/\\' ) );
    }

    $max = isset( $_POST['hl_dbbackup_max_backups'] ) ? (int) $_POST['hl_dbbackup_max_backups'] : 10;
    if ( $max < 0 ) {
        $max = 0;
    }
    yourls_update_option( HL_DBBACKUP_OPT_MAX_BACKUPS, (string) $max );

    $scope = ( isset( $_POST['hl_dbbackup_scope'] ) && $_POST['hl_dbbackup_scope'] === 'all' ) ? 'all' : 'prefix';
    yourls_update_option( HL_DBBACKUP_OPT_SCOPE, $scope );

    $compress = !empty( $_POST['hl_dbbackup_compress'] ) ? '1' : '0';
    yourls_update_option( HL_DBBACKUP_OPT_COMPRESS, $compress );

    $check = hl_dbbackup_ensure_storage_dir();
    if ( !$check['ok'] ) {
        return array( 'type' => 'error', 'html' => 'Settings saved, but directory check failed: ' . yourls_esc_html( $check['error'] ) );
    }

    return array( 'type' => 'success', 'html' => 'Settings saved.' );
}

/**
 * Save cron settings from the admin form.
 *
 * @return array{type:string,html:string}
 */
function hl_dbbackup_process_save_cron() {
    $enabled = !empty( $_POST['hl_dbbackup_cron_enabled'] ) ? '1' : '0';
    yourls_update_option( HL_DBBACKUP_OPT_CRON_ENABLED, $enabled );

    $freqs = hl_dbbackup_cron_frequencies();
    $freq  = (string) ( $_POST['hl_dbbackup_cron_freq'] ?? 'daily' );
    if ( !isset( $freqs[ $freq ] ) ) {
        $freq = 'daily';
    }
    yourls_update_option( HL_DBBACKUP_OPT_CRON_FREQ, $freq );

    $hour   = max( 0, min( 23, (int) ( $_POST['hl_dbbackup_cron_hour'] ?? 2 ) ) );
    $minute = max( 0, min( 59, (int) ( $_POST['hl_dbbackup_cron_minute'] ?? 0 ) ) );
    $dow    = max( 0, min( 6, (int) ( $_POST['hl_dbbackup_cron_dow'] ?? 0 ) ) );
    $dom    = max( 1, min( 28, (int) ( $_POST['hl_dbbackup_cron_dom'] ?? 1 ) ) );
    $custom = trim( (string) ( $_POST['hl_dbbackup_cron_custom'] ?? '0 2 * * *' ) );
    if ( $custom === '' ) {
        $custom = '0 2 * * *';
    }

    $container = trim( (string) ( $_POST['hl_dbbackup_cron_container'] ?? '' ) );
    $container = preg_replace( '/[^a-zA-Z0-9_.-]/', '', $container );
    if ( $container === 'YOUR_CONTAINER_NAME' ) {
        $container = '';
    }

    yourls_update_option( HL_DBBACKUP_OPT_CRON_HOUR, (string) $hour );
    yourls_update_option( HL_DBBACKUP_OPT_CRON_MINUTE, (string) $minute );
    yourls_update_option( HL_DBBACKUP_OPT_CRON_DOW, (string) $dow );
    yourls_update_option( HL_DBBACKUP_OPT_CRON_DOM, (string) $dom );
    yourls_update_option( HL_DBBACKUP_OPT_CRON_CUSTOM, $custom );
    yourls_update_option( HL_DBBACKUP_OPT_CRON_CONTAINER, $container );

    hl_dbbackup_get_cron_token();

    return array( 'type' => 'success', 'html' => 'Cron settings saved.' );
}

/**
 * Validate and process an uploaded .sql / .sql.gz file for restore.
 *
 * @return array{type:string,html:string}
 */
function hl_dbbackup_process_upload_restore() {
    $confirm = trim( (string) ( $_POST['hl_dbbackup_confirm'] ?? '' ) );
    if ( $confirm !== 'RESTORE' ) {
        return array( 'type' => 'error', 'html' => 'Restore cancelled: you must type <code>RESTORE</code> in all caps to confirm.' );
    }

    if ( empty( $_FILES['hl_dbbackup_file'] ) || !isset( $_FILES['hl_dbbackup_file']['error'] ) ) {
        return array( 'type' => 'error', 'html' => 'No file was uploaded.' );
    }

    $upload = $_FILES['hl_dbbackup_file'];
    if ( (int) $upload['error'] !== UPLOAD_ERR_OK ) {
        return array( 'type' => 'error', 'html' => 'File upload failed with PHP upload error code ' . (int) $upload['error'] . '.' );
    }

    $orig_name = strtolower( (string) ( $upload['name'] ?? '' ) );
    $is_sql    = substr( $orig_name, -4 ) === '.sql';
    $is_gz     = substr( $orig_name, -7 ) === '.sql.gz';

    if ( !$is_sql && !$is_gz ) {
        return array( 'type' => 'error', 'html' => 'Invalid file type. Only <code>.sql</code> and <code>.sql.gz</code> files are allowed.' );
    }

    $tmp_ext  = $is_gz ? '.sql.gz' : '.sql';
    $tmp_file = sys_get_temp_dir() . '/hl_dbbackup_upload_' . bin2hex( random_bytes( 8 ) ) . $tmp_ext;

    if ( !@move_uploaded_file( $upload['tmp_name'], $tmp_file ) ) {
        return array( 'type' => 'error', 'html' => 'Could not move uploaded file for processing.' );
    }

    try {
        $res = hl_dbbackup_restore_from_file( $tmp_file );
    } finally {
        if ( file_exists( $tmp_file ) ) {
            @unlink( $tmp_file );
        }
    }

    if ( $res['ok'] ) {
        return array(
            'type' => 'success',
            'html' => 'Database restored from uploaded file <code>' . yourls_esc_html( (string) $upload['name'] ) . '</code> ('
                . (int) $res['tables'] . ' tables swapped atomically). Pre-restore safety snapshot saved as <code>'
                . yourls_esc_html( $res['safety_backup'] ) . '</code>.',
        );
    }

    return array( 'type' => 'error', 'html' => yourls_esc_html( $res['error'] ) );
}
