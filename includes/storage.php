<?php

if ( !defined( 'YOURLS_ABSPATH' ) ) {
    die();
}

/**
 * Detect whether YOURLS is running inside a Docker/OCI container.
 *
 * @return bool
 */
function hl_dbbackup_is_docker() {
    if ( file_exists( '/.dockerenv' ) || file_exists( '/run/.containerenv' ) ) {
        return true;
    }

    if ( is_readable( '/proc/1/cgroup' ) ) {
        $cgroup = (string) @file_get_contents( '/proc/1/cgroup' );
        if ( preg_match( '/docker|containerd|kubepods|podman/i', $cgroup ) ) {
            return true;
        }
    }

    return false;
}

/**
 * Return the recommended outside-webroot backup directory path.
 *
 * @return string
 */
function hl_dbbackup_recommended_outside_dir() {
    return '/var/backups/yourls';
}

/**
 * Check whether the recommended outside-webroot directory is mounted and writable.
 *
 * @return bool
 */
function hl_dbbackup_outside_dir_ready() {
    $outside = hl_dbbackup_recommended_outside_dir();
    return is_dir( $outside ) && is_writable( $outside );
}

/**
 * Return the default backup directory.
 * Prefers /var/backups/yourls when mounted/writable, otherwise falls back to user/backups.
 *
 * @return string
 */
function hl_dbbackup_default_dir() {
    if ( hl_dbbackup_outside_dir_ready() ) {
        return hl_dbbackup_recommended_outside_dir();
    }

    return rtrim( YOURLS_USERDIR, '/\\' ) . '/backups';
}

/**
 * Check whether the backup directory is locked via config.php constant.
 *
 * @return bool
 */
function hl_dbbackup_is_path_locked() {
    return defined( 'HL_DBBACKUP_DIR' ) && trim( (string) HL_DBBACKUP_DIR ) !== '';
}

/**
 * Resolve the active backup directory path.
 *
 * @return string
 */
function hl_dbbackup_get_backup_dir() {
    if ( hl_dbbackup_is_path_locked() ) {
        return rtrim( trim( (string) HL_DBBACKUP_DIR ), '/\\' );
    }

    $saved = trim( (string) yourls_get_option( HL_DBBACKUP_OPT_PATH, '' ) );
    if ( $saved === '' ) {
        return hl_dbbackup_default_dir();
    }

    return rtrim( $saved, '/\\' );
}

/**
 * Return configured maximum number of regular backups (0 = unlimited).
 *
 * @return int
 */
function hl_dbbackup_get_max_backups() {
    $raw = yourls_get_option( HL_DBBACKUP_OPT_MAX_BACKUPS, '10' );
    $val = (int) $raw;
    return $val < 0 ? 0 : $val;
}

/**
 * Return configured table scope ('prefix' or 'all').
 *
 * @return string
 */
function hl_dbbackup_get_scope() {
    $scope = (string) yourls_get_option( HL_DBBACKUP_OPT_SCOPE, 'prefix' );
    return $scope === 'all' ? 'all' : 'prefix';
}

/**
 * Check whether gzip compression is available and enabled.
 *
 * @return bool
 */
function hl_dbbackup_zlib_available() {
    return function_exists( 'gzopen' ) && function_exists( 'gzwrite' ) && function_exists( 'gzclose' );
}

/**
 * Return whether new backups should be gzip-compressed.
 *
 * @return bool
 */
function hl_dbbackup_use_compression() {
    if ( !hl_dbbackup_zlib_available() ) {
        return false;
    }

    return yourls_get_option( HL_DBBACKUP_OPT_COMPRESS, '1' ) === '1';
}

/**
 * Detect whether a directory path resides inside the YOURLS webroot.
 *
 * @param string $dir Directory path.
 * @return bool
 */
function hl_dbbackup_is_inside_webroot( $dir ) {
    $root = realpath( YOURLS_ABSPATH );
    $real = realpath( $dir );

    if ( $root === false ) {
        return true;
    }

    if ( $real === false ) {
        $norm_root = rtrim( str_replace( '\\', '/', YOURLS_ABSPATH ), '/' ) . '/';
        $norm_dir  = rtrim( str_replace( '\\', '/', $dir ), '/' ) . '/';
        return strpos( $norm_dir, $norm_root ) === 0;
    }

    $norm_root = rtrim( str_replace( '\\', '/', $root ), '/' ) . '/';
    $norm_real = rtrim( str_replace( '\\', '/', $real ), '/' ) . '/';

    return strpos( $norm_real, $norm_root ) === 0;
}

/**
 * Ensure the backup directory exists, is writable, and has webroot guards if inside YOURLS_ABSPATH.
 *
 * @param string|null $dir Optional directory override.
 * @return array{ok:bool,error:string,path:string}
 */
function hl_dbbackup_ensure_storage_dir( $dir = null ) {
    $path = $dir !== null ? rtrim( (string) $dir, '/\\' ) : hl_dbbackup_get_backup_dir();

    if ( $path === '' ) {
        return array( 'ok' => false, 'error' => 'Backup directory path is empty.', 'path' => $path );
    }

    if ( !is_dir( $path ) ) {
        if ( !@mkdir( $path, 0750, true ) && !is_dir( $path ) ) {
            return array(
                'ok'    => false,
                'error' => 'Could not create backup directory: ' . $path . '. Create it manually and ensure PHP/web server has write permission.',
                'path'  => $path,
            );
        }
    }

    if ( !is_writable( $path ) ) {
        return array(
            'ok'    => false,
            'error' => 'Backup directory is not writable by PHP: ' . $path,
            'path'  => $path,
        );
    }

    // Only write .htaccess and index.php guards when the folder sits inside the webroot.
    if ( hl_dbbackup_is_inside_webroot( $path ) ) {
        $htaccess = $path . '/.htaccess';
        if ( !file_exists( $htaccess ) ) {
            $rules = "# Deny direct HTTP access to YOURLS database backups (Apache)\n"
                . "<IfModule mod_authz_core.c>\n"
                . "    Require all denied\n"
                . "</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\n"
                . "    Order deny,allow\n"
                . "    Deny from all\n"
                . "</IfModule>\n";
            @file_put_contents( $htaccess, $rules );
        }

        $index = $path . '/index.php';
        if ( !file_exists( $index ) ) {
            @file_put_contents( $index, "<?php\n// Silence is golden.\n" );
        }
    }

    return array( 'ok' => true, 'error' => '', 'path' => $path );
}

/**
 * Validate a backup filename strictly to prevent directory traversal.
 * Supports both legacy timestamp-only filenames and randomized-token filenames.
 *
 * @param string $filename Raw filename.
 * @return bool
 */
function hl_dbbackup_is_valid_filename( $filename ) {
    $base = basename( (string) $filename );
    if ( $base !== $filename ) {
        return false;
    }

    return (bool) preg_match( '/^(yourls-backup|pre-restore)-\d{8}-\d{6}(-[a-f0-9]{12})?\.sql(\.gz)?$/', $base );
}

/**
 * List stored backups sorted newest-first.
 *
 * @return array<int,array{filename:string,path:string,size:int,mtime:int,type:string,compressed:bool}>
 */
function hl_dbbackup_list_backups() {
    $dir = hl_dbbackup_get_backup_dir();
    if ( !is_dir( $dir ) || !is_readable( $dir ) ) {
        return array();
    }

    $entries = @scandir( $dir );
    if ( !is_array( $entries ) ) {
        return array();
    }

    $backups = array();
    foreach ( $entries as $entry ) {
        if ( !hl_dbbackup_is_valid_filename( $entry ) ) {
            continue;
        }

        $full = $dir . '/' . $entry;
        if ( !is_file( $full ) ) {
            continue;
        }

        $backups[] = array(
            'filename'   => $entry,
            'path'       => $full,
            'size'       => (int) @filesize( $full ),
            'mtime'      => (int) @filemtime( $full ),
            'type'       => strpos( $entry, 'pre-restore-' ) === 0 ? 'pre-restore' : 'standard',
            'compressed' => substr( $entry, -3 ) === '.gz',
        );
    }

    usort( $backups, function ( $a, $b ) {
        if ( $a['mtime'] === $b['mtime'] ) {
            return strcmp( $b['filename'], $a['filename'] );
        }
        return $b['mtime'] <=> $a['mtime'];
    } );

    return $backups;
}

/**
 * Delete oldest standard backups exceeding the configured retention limit.
 * Pre-restore safety snapshots are never auto-deleted.
 *
 * @return array{deleted:array<int,string>,failed:array<int,string>}
 */
function hl_dbbackup_prune_old_backups() {
    $limit   = hl_dbbackup_get_max_backups();
    $deleted = array();
    $failed  = array();

    if ( $limit <= 0 ) {
        return array( 'deleted' => $deleted, 'failed' => $failed );
    }

    $all      = hl_dbbackup_list_backups();
    $standard = array();

    foreach ( $all as $item ) {
        if ( $item['type'] === 'standard' ) {
            $standard[] = $item;
        }
    }

    if ( count( $standard ) <= $limit ) {
        return array( 'deleted' => $deleted, 'failed' => $failed );
    }

    $to_remove = array_slice( $standard, $limit );
    foreach ( $to_remove as $item ) {
        if ( @unlink( $item['path'] ) ) {
            $deleted[] = $item['filename'];
        } else {
            $failed[] = $item['filename'];
        }
    }

    return array( 'deleted' => $deleted, 'failed' => $failed );
}

/**
 * Delete a single validated backup file.
 *
 * @param string $filename Backup filename.
 * @return array{ok:bool,error:string}
 */
function hl_dbbackup_delete_backup( $filename ) {
    if ( !hl_dbbackup_is_valid_filename( $filename ) ) {
        return array( 'ok' => false, 'error' => 'Invalid backup filename.' );
    }

    $path = hl_dbbackup_get_backup_dir() . '/' . $filename;
    if ( !is_file( $path ) ) {
        return array( 'ok' => false, 'error' => 'Backup file not found.' );
    }

    if ( !@unlink( $path ) ) {
        return array( 'ok' => false, 'error' => 'Could not delete backup file. Check file permissions.' );
    }

    return array( 'ok' => true, 'error' => '' );
}

/**
 * Format byte sizes into human-readable strings.
 *
 * @param int $bytes Size in bytes.
 * @return string
 */
function hl_dbbackup_format_bytes( $bytes ) {
    $bytes = max( 0, (int) $bytes );
    $units = array( 'B', 'KB', 'MB', 'GB' );
    $i     = 0;
    $value = (float) $bytes;

    while ( $value >= 1024 && $i < count( $units ) - 1 ) {
        $value /= 1024;
        $i++;
    }

    return $i === 0 ? $bytes . ' B' : number_format( $value, 2 ) . ' ' . $units[ $i ];
}
