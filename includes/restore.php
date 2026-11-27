<?php

if ( !defined( 'YOURLS_ABSPATH' ) ) {
    die();
}

/**
 * Open a .sql or .sql.gz file for streaming reads.
 *
 * @param string $path File path.
 * @return array{handle:resource|false,gz:bool,error:string}
 */
function hl_dbbackup_open_read_stream( $path ) {
    $is_gz = substr( strtolower( $path ), -3 ) === '.gz';

    if ( $is_gz ) {
        if ( !hl_dbbackup_zlib_available() ) {
            return array( 'handle' => false, 'gz' => true, 'error' => 'Cannot restore .sql.gz file because PHP zlib extension is not enabled.' );
        }
        $h = @gzopen( $path, 'rb' );
        return array( 'handle' => $h, 'gz' => true, 'error' => $h ? '' : 'Could not open gzip backup file.' );
    }

    $h = @fopen( $path, 'rb' );
    return array( 'handle' => $h, 'gz' => false, 'error' => $h ? '' : 'Could not open SQL backup file.' );
}

/**
 * Read next line from a plain or gzip stream.
 *
 * @param resource $handle Stream handle.
 * @param bool     $is_gz  Whether handle is gzip.
 * @return string|false
 */
function hl_dbbackup_read_line( $handle, $is_gz ) {
    return $is_gz ? gzgets( $handle ) : fgets( $handle );
}

/**
 * Close a plain or gzip read stream.
 *
 * @param resource $handle Stream handle.
 * @param bool     $is_gz  Whether handle is gzip.
 */
function hl_dbbackup_close_read_stream( $handle, $is_gz ) {
    if ( is_resource( $handle ) ) {
        if ( $is_gz ) {
            @gzclose( $handle );
        } else {
            @fclose( $handle );
        }
    }
}

/**
 * Build a MySQL-safe temporary staging or swap table name (<= 64 chars).
 *
 * @param string $prefix Short prefix ('__hlr_' or '__hlo_').
 * @param string $token  4-char hex run token.
 * @param string $table  Original table name.
 * @return string
 */
function hl_dbbackup_temp_table_name( $prefix, $token, $table ) {
    $base = $prefix . $token . '_' . $table;
    if ( strlen( $base ) <= 64 ) {
        return $base;
    }

    return $prefix . $token . '_' . substr( md5( $table ), 0, 16 );
}

/**
 * Rewrite a table-targeting SQL statement to point at a temporary staging table.
 *
 * @param string               $sql           Single SQL statement.
 * @param string               $token         4-char hex run token.
 * @param array<string,string> $staged_tables Map of original_table => staging_table (by ref).
 * @return array{action:string,sql:string}
 */
function hl_dbbackup_rewrite_for_staging( $sql, $token, &$staged_tables ) {
    $trimmed = ltrim( $sql );

    // Skip LOCK/UNLOCK TABLES during staging load.
    if ( preg_match( '/^(LOCK\s+TABLES|UNLOCK\s+TABLES)\b/i', $trimmed ) ) {
        return array( 'action' => 'skip', 'sql' => '' );
    }

    // Rewrite DROP TABLE [IF EXISTS] `table`
    if ( preg_match( '/^DROP\s+TABLE\s+(?:IF\s+EXISTS\s+)?`?([a-zA-Z0-9_]+)`?/i', $trimmed, $m ) ) {
        $orig    = $m[1];
        $staging = hl_dbbackup_temp_table_name( '__hlr_', $token, $orig );
        $staged_tables[ $orig ] = $staging;
        return array(
            'action' => 'exec',
            'sql'    => 'DROP TABLE IF EXISTS `' . $staging . '`',
        );
    }

    // Rewrite CREATE TABLE [IF NOT EXISTS] `table`
    if ( preg_match( '/^(CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?)`?([a-zA-Z0-9_]+)`?(\s*[\(\s].*)$/is', $trimmed, $m ) ) {
        $orig    = $m[2];
        $staging = hl_dbbackup_temp_table_name( '__hlr_', $token, $orig );
        $staged_tables[ $orig ] = $staging;
        return array(
            'action' => 'exec',
            'sql'    => $m[1] . '`' . $staging . '`' . $m[3],
        );
    }

    // Rewrite INSERT [IGNORE] INTO `table`
    if ( preg_match( '/^(INSERT\s+(?:IGNORE\s+)?INTO\s+)`?([a-zA-Z0-9_]+)`?(.*)$/is', $trimmed, $m ) ) {
        $orig    = $m[2];
        $staging = isset( $staged_tables[ $orig ] )
            ? $staged_tables[ $orig ]
            : hl_dbbackup_temp_table_name( '__hlr_', $token, $orig );
        $staged_tables[ $orig ] = $staging;
        return array(
            'action' => 'exec',
            'sql'    => $m[1] . '`' . $staging . '`' . $m[3],
        );
    }

    // Allow safe session SET commands (e.g. SET NAMES, SET SQL_MODE, SET FOREIGN_KEY_CHECKS).
    if ( preg_match( '/^SET\s+/i', $trimmed ) ) {
        return array( 'action' => 'exec', 'sql' => $trimmed );
    }

    // Allow MySQL conditional comments (/*!40101 ... */).
    if ( strpos( $trimmed, '/*!' ) === 0 ) {
        return array( 'action' => 'exec', 'sql' => $trimmed );
    }

    return array( 'action' => 'skip', 'sql' => '' );
}

/**
 * Stream-parse SQL statements from a backup file and execute them via callback.
 *
 * @param string   $path     Path to .sql or .sql.gz file.
 * @param callable $callback Function receiving each complete SQL statement string.
 * @return int Number of statements yielded.
 */
function hl_dbbackup_stream_sql_file( $path, $callback ) {
    $stream = hl_dbbackup_open_read_stream( $path );
    if ( !$stream['handle'] ) {
        throw new RuntimeException( $stream['error'] );
    }

    $handle    = $stream['handle'];
    $is_gz     = $stream['gz'];
    $buffer    = '';
    $in_single = false;
    $in_double = false;
    $escaped   = false;
    $count     = 0;

    try {
        while ( ( $line = hl_dbbackup_read_line( $handle, $is_gz ) ) !== false ) {
            // Skip pure comment lines when outside a string literal and buffer is empty.
            if ( !$in_single && !$in_double && trim( $buffer ) === '' ) {
                $ltrim = ltrim( $line );
                if ( $ltrim === '' || strpos( $ltrim, '--' ) === 0 || strpos( $ltrim, '#' ) === 0 ) {
                    continue;
                }
            }

            $len = strlen( $line );
            for ( $i = 0; $i < $len; $i++ ) {
                $ch = $line[ $i ];

                if ( $escaped ) {
                    $buffer .= $ch;
                    $escaped = false;
                    continue;
                }

                if ( $ch === '\\' && ( $in_single || $in_double ) ) {
                    $buffer .= $ch;
                    $escaped = true;
                    continue;
                }

                if ( $ch === "'" && !$in_double ) {
                    $in_single = !$in_single;
                    $buffer   .= $ch;
                    continue;
                }

                if ( $ch === '"' && !$in_single ) {
                    $in_double = !$in_double;
                    $buffer   .= $ch;
                    continue;
                }

                if ( $ch === ';' && !$in_single && !$in_double ) {
                    $stmt = trim( $buffer );
                    $buffer = '';
                    if ( $stmt !== '' ) {
                        $callback( $stmt );
                        $count++;
                    }
                    continue;
                }

                $buffer .= $ch;
            }
        }

        $tail = trim( $buffer );
        if ( $tail !== '' ) {
            $callback( $tail );
            $count++;
        }
    } finally {
        hl_dbbackup_close_read_stream( $handle, $is_gz );
    }

    return $count;
}

/**
 * Safely restore a backup file using a mandatory pre-restore snapshot and atomic staging-table swap.
 *
 * @param string $file_path Absolute path to .sql or .sql.gz file.
 * @return array{ok:bool,tables:int,statements:int,safety_backup:string,error:string}
 */
function hl_dbbackup_restore_from_file( $file_path ) {
    $result = array(
        'ok'            => false,
        'tables'        => 0,
        'statements'    => 0,
        'safety_backup' => '',
        'error'         => '',
    );

    if ( function_exists( 'set_time_limit' ) ) {
        @set_time_limit( 300 );
    }

    if ( !is_file( $file_path ) || !is_readable( $file_path ) ) {
        $result['error'] = 'Backup file does not exist or is not readable.';
        return $result;
    }

    // Step 1: Mandatory pre-restore safety backup. Abort if it fails.
    $safety = hl_dbbackup_create_backup( 'pre-restore' );
    if ( !$safety['ok'] ) {
        $result['error'] = 'Restore aborted because the mandatory pre-restore safety backup failed: ' . $safety['error'];
        return $result;
    }
    $result['safety_backup'] = $safety['filename'];

    $ydb           = yourls_get_db();
    $token         = substr( bin2hex( random_bytes( 2 ) ), 0, 4 );
    $staged_tables = array();
    $executed      = 0;

    try {
        $ydb->exec( 'SET FOREIGN_KEY_CHECKS = 0' );

        // Step 2: Load dump into temporary staging tables.
        hl_dbbackup_stream_sql_file( $file_path, function ( $stmt ) use ( $ydb, $token, &$staged_tables, &$executed ) {
            $rewritten = hl_dbbackup_rewrite_for_staging( $stmt, $token, $staged_tables );
            if ( $rewritten['action'] === 'exec' && $rewritten['sql'] !== '' ) {
                $ydb->exec( $rewritten['sql'] );
                $executed++;
            }
        } );

        if ( empty( $staged_tables ) ) {
            throw new RuntimeException( 'No valid CREATE TABLE or INSERT statements were found in the backup file.' );
        }

        // Step 3: Verify which live tables currently exist so we can swap atomically.
        $existing_stmt = $ydb->query( "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'" );
        $existing_rows = $existing_stmt->fetchAll( PDO::FETCH_NUM );
        $existing_map  = array();
        foreach ( $existing_rows as $erow ) {
            if ( isset( $erow[0] ) ) {
                $existing_map[ (string) $erow[0] ] = true;
            }
        }

        $rename_pairs = array();
        $old_tables   = array();

        foreach ( $staged_tables as $orig => $staging ) {
            if ( !isset( $existing_map[ $staging ] ) ) {
                // Staging table was referenced by DROP/INSERT without being created.
                continue;
            }

            $safe_orig    = str_replace( '`', '``', $orig );
            $safe_staging = str_replace( '`', '``', $staging );

            if ( isset( $existing_map[ $orig ] ) ) {
                $old_name       = hl_dbbackup_temp_table_name( '__hlo_', $token, $orig );
                $safe_old       = str_replace( '`', '``', $old_name );
                $old_tables[]   = $old_name;
                $rename_pairs[] = "`{$safe_orig}` TO `{$safe_old}`, `{$safe_staging}` TO `{$safe_orig}`";
            } else {
                $rename_pairs[] = "`{$safe_staging}` TO `{$safe_orig}`";
            }
        }

        if ( empty( $rename_pairs ) ) {
            throw new RuntimeException( 'Staging tables were not created. Live database left untouched.' );
        }

        // Step 4: Single atomic RENAME TABLE swap.
        $ydb->exec( 'RENAME TABLE ' . implode( ', ', $rename_pairs ) );

        // Step 5: Clean up displaced old tables.
        foreach ( $old_tables as $old_table ) {
            $safe_old = str_replace( '`', '``', $old_table );
            $ydb->exec( "DROP TABLE IF EXISTS `{$safe_old}`" );
        }

        $ydb->exec( 'SET FOREIGN_KEY_CHECKS = 1' );

        $result['ok']         = true;
        $result['tables']     = count( $rename_pairs );
        $result['statements'] = $executed;
        return $result;
    } catch ( Throwable $e ) {
        // Clean up any partial staging tables; live tables remain untouched.
        foreach ( $staged_tables as $staging ) {
            $safe_staging = str_replace( '`', '``', $staging );
            try {
                $ydb->exec( "DROP TABLE IF EXISTS `{$safe_staging}`" );
            } catch ( Throwable $ignored ) {
                // Ignore cleanup error.
            }
        }
        try {
            $ydb->exec( 'SET FOREIGN_KEY_CHECKS = 1' );
        } catch ( Throwable $ignored ) {
            // Ignore cleanup error.
        }

        $result['error'] = 'Restore failed (live database was NOT modified): ' . $e->getMessage();
        return $result;
    }
}
