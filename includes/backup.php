<?php

if ( !defined( 'YOURLS_ABSPATH' ) ) {
    die();
}

/**
 * Return the list of base tables to include based on the configured scope.
 *
 * @param string $scope 'prefix' or 'all'.
 * @return array<int,string>
 */
function hl_dbbackup_get_target_tables( $scope = 'prefix' ) {
    $ydb  = yourls_get_db();
    $stmt = $ydb->query( "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'" );
    $rows = $stmt->fetchAll( PDO::FETCH_NUM );

    $tables = array();
    $prefix = defined( 'YOURLS_DB_PREFIX' ) ? (string) YOURLS_DB_PREFIX : '';

    foreach ( $rows as $row ) {
        if ( !isset( $row[0] ) ) {
            continue;
        }

        $table = (string) $row[0];

        // Skip any orphaned temporary staging tables from interrupted restores.
        if ( strpos( $table, '__hlr_' ) === 0 || strpos( $table, '__hlo_' ) === 0 ) {
            continue;
        }

        if ( $scope === 'prefix' && $prefix !== '' ) {
            if ( strpos( $table, $prefix ) !== 0 ) {
                continue;
            }
        }

        $tables[] = $table;
    }

    sort( $tables );
    return $tables;
}

/**
 * Write a string chunk to either a gzip or plain file handle.
 *
 * @param resource $handle     File or gz handle.
 * @param bool     $compressed Whether handle is gzip.
 * @param string   $data       Content to write.
 * @return bool
 */
function hl_dbbackup_write_chunk( $handle, $compressed, $data ) {
    $len = strlen( $data );
    if ( $len === 0 ) {
        return true;
    }

    if ( $compressed ) {
        $written = gzwrite( $handle, $data );
    } else {
        $written = fwrite( $handle, $data );
    }

    return $written !== false && $written === $len;
}

/**
 * Create a pure-PHP SQL database backup using YOURLS's PDO connection.
 *
 * @param string $type 'standard' or 'pre-restore'.
 * @return array{ok:bool,filename:string,path:string,size:int,tables:int,rows:int,pruned:array<int,string>,error:string}
 */
function hl_dbbackup_create_backup( $type = 'standard' ) {
    $result = array(
        'ok'       => false,
        'filename' => '',
        'path'     => '',
        'size'     => 0,
        'tables'   => 0,
        'rows'     => 0,
        'pruned'   => array(),
        'error'    => '',
    );

    if ( function_exists( 'set_time_limit' ) ) {
        @set_time_limit( 300 );
    }

    $storage = hl_dbbackup_ensure_storage_dir();
    if ( !$storage['ok'] ) {
        $result['error'] = $storage['error'];
        return $result;
    }

    $scope      = hl_dbbackup_get_scope();
    $compressed = hl_dbbackup_use_compression();
    $ext        = $compressed ? '.sql.gz' : '.sql';
    $prefix_tag = $type === 'pre-restore' ? 'pre-restore' : 'yourls-backup';
    $timestamp  = gmdate( 'Ymd-His' );
    $rand_hex   = bin2hex( random_bytes( 6 ) );
    $filename   = $prefix_tag . '-' . $timestamp . '-' . $rand_hex . $ext;
    $final_path = $storage['path'] . '/' . $filename;

    $tmp_path = $final_path . '.tmp';
    $handle   = $compressed ? @gzopen( $tmp_path, 'wb9' ) : @fopen( $tmp_path, 'wb' );

    if ( !$handle ) {
        $result['error'] = 'Could not open temporary backup file for writing: ' . $tmp_path;
        return $result;
    }

    try {
        $ydb    = yourls_get_db();
        $tables = hl_dbbackup_get_target_tables( $scope );

        if ( empty( $tables ) ) {
            throw new RuntimeException( 'No database tables matched the selected backup scope.' );
        }

        $yourls_ver = defined( 'YOURLS_VERSION' ) ? YOURLS_VERSION : 'unknown';
        $db_prefix  = defined( 'YOURLS_DB_PREFIX' ) ? YOURLS_DB_PREFIX : '';

        $header = "-- YOURLS Database Backup\n"
            . "-- Plugin-Version: " . HL_DBBACKUP_VERSION . "\n"
            . "-- YOURLS-Version: " . $yourls_ver . "\n"
            . "-- Table-Prefix: " . $db_prefix . "\n"
            . "-- Scope: " . $scope . "\n"
            . "-- Generated-UTC: " . gmdate( 'Y-m-d H:i:s' ) . " UTC\n\n"
            . "SET NAMES utf8mb4;\n"
            . "SET FOREIGN_KEY_CHECKS = 0;\n\n";

        if ( !hl_dbbackup_write_chunk( $handle, $compressed, $header ) ) {
            throw new RuntimeException( 'Failed writing backup header.' );
        }

        $total_rows = 0;
        $batch_size = 250;

        foreach ( $tables as $table ) {
            $safe_table = str_replace( '`', '``', $table );

            $create_stmt = $ydb->query( "SHOW CREATE TABLE `{$safe_table}`" );
            $create_row  = $create_stmt->fetch( PDO::FETCH_NUM );

            if ( !$create_row || empty( $create_row[1] ) ) {
                throw new RuntimeException( 'Failed to read schema for table: ' . $table );
            }

            $ddl = "-- --------------------------------------------------------\n"
                . "-- Table structure for `{$safe_table}`\n"
                . "-- --------------------------------------------------------\n"
                . "DROP TABLE IF EXISTS `{$safe_table}`;\n"
                . $create_row[1] . ";\n\n";

            if ( !hl_dbbackup_write_chunk( $handle, $compressed, $ddl ) ) {
                throw new RuntimeException( 'Failed writing schema for table: ' . $table );
            }

            $data_stmt = $ydb->query( "SELECT * FROM `{$safe_table}`" );
            $col_list  = '';
            $batch     = array();

            while ( ( $row = $data_stmt->fetch( PDO::FETCH_ASSOC ) ) !== false ) {
                if ( $col_list === '' ) {
                    $escaped_cols = array();
                    foreach ( array_keys( $row ) as $col ) {
                        $escaped_cols[] = '`' . str_replace( '`', '``', (string) $col ) . '`';
                    }
                    $col_list = implode( ', ', $escaped_cols );
                }

                $vals = array();
                foreach ( $row as $val ) {
                    if ( $val === null ) {
                        $vals[] = 'NULL';
                    } else {
                        $vals[] = $ydb->quote( (string) $val );
                    }
                }

                $batch[] = '(' . implode( ', ', $vals ) . ')';
                $total_rows++;

                if ( count( $batch ) >= $batch_size ) {
                    $insert_sql = "INSERT INTO `{$safe_table}` ({$col_list}) VALUES\n"
                        . implode( ",\n", $batch ) . ";\n";
                    if ( !hl_dbbackup_write_chunk( $handle, $compressed, $insert_sql ) ) {
                        throw new RuntimeException( 'Failed writing data for table: ' . $table );
                    }
                    $batch = array();
                }
            }

            if ( !empty( $batch ) ) {
                $insert_sql = "INSERT INTO `{$safe_table}` ({$col_list}) VALUES\n"
                    . implode( ",\n", $batch ) . ";\n";
                if ( !hl_dbbackup_write_chunk( $handle, $compressed, $insert_sql ) ) {
                    throw new RuntimeException( 'Failed writing final data batch for table: ' . $table );
                }
            }

            hl_dbbackup_write_chunk( $handle, $compressed, "\n" );
        }

        $footer = "SET FOREIGN_KEY_CHECKS = 1;\n-- YOURLS-DB-BACKUP-EOF\n";
        if ( !hl_dbbackup_write_chunk( $handle, $compressed, $footer ) ) {
            throw new RuntimeException( 'Failed writing backup footer.' );
        }

        $closed = $compressed ? gzclose( $handle ) : fclose( $handle );
        $handle = null;

        if ( !$closed ) {
            throw new RuntimeException( 'Failed closing temporary backup file.' );
        }

        clearstatcache( true, $tmp_path );
        $size = (int) @filesize( $tmp_path );
        if ( $size <= 0 ) {
            throw new RuntimeException( 'Backup file was empty after writing.' );
        }

        if ( !@rename( $tmp_path, $final_path ) ) {
            throw new RuntimeException( 'Could not finalize backup file rename.' );
        }

        $pruned = array();
        if ( $type === 'standard' ) {
            $prune_res = hl_dbbackup_prune_old_backups();
            $pruned    = $prune_res['deleted'];
        }

        $result['ok']       = true;
        $result['filename'] = $filename;
        $result['path']     = $final_path;
        $result['size']     = $size;
        $result['tables']   = count( $tables );
        $result['rows']     = $total_rows;
        $result['pruned']   = $pruned;

        return $result;
    } catch ( Throwable $e ) {
        if ( is_resource( $handle ) ) {
            if ( $compressed ) {
                @gzclose( $handle );
            } else {
                @fclose( $handle );
            }
        }
        if ( file_exists( $tmp_path ) ) {
            @unlink( $tmp_path );
        }

        $result['error'] = $e->getMessage();
        return $result;
    }
}
