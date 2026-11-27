<?php

if ( !defined( 'YOURLS_ABSPATH' ) ) {
    die();
}

/**
 * Reserve the cron endpoint slug as a protected keyword.
 *
 * @param bool   $reserved Current reserved status.
 * @param string $keyword  Sanitized keyword being checked.
 * @return bool
 */
function hl_dbbackup_reserve_cron_slug( $reserved, $keyword ) {
    if ( strtolower( (string) $keyword ) === HL_DBBACKUP_CRON_SLUG ) {
        return true;
    }

    return $reserved;
}

/**
 * Check whether automatic cron backups are enabled.
 *
 * @return bool
 */
function hl_dbbackup_is_cron_enabled() {
    return yourls_get_option( HL_DBBACKUP_OPT_CRON_ENABLED, '0' ) === '1';
}

/**
 * Return the saved cron secret token, generating one automatically if missing.
 *
 * @return string
 */
function hl_dbbackup_get_cron_token() {
    $token = trim( (string) yourls_get_option( HL_DBBACKUP_OPT_CRON_TOKEN, '' ) );
    if ( $token === '' ) {
        $token = hl_dbbackup_regenerate_cron_token();
    }

    return $token;
}

/**
 * Generate and store a new random secret token for the HTTP cron endpoint.
 *
 * @return string
 */
function hl_dbbackup_regenerate_cron_token() {
    $token = bin2hex( random_bytes( 24 ) );
    yourls_update_option( HL_DBBACKUP_OPT_CRON_TOKEN, $token );
    return $token;
}

/**
 * Return allowed cron frequency options.
 *
 * @return array<string,string>
 */
function hl_dbbackup_cron_frequencies() {
    return array(
        'daily'       => 'Daily',
        'twice_daily' => 'Every 12 Hours',
        'every_6h'    => 'Every 6 Hours',
        'weekly'      => 'Weekly',
        'monthly'     => 'Monthly',
        'hourly'      => 'Hourly',
        'custom'      => 'Custom Cron Expression',
    );
}

/**
 * Return saved cron schedule configuration.
 *
 * @return array{freq:string,hour:int,minute:int,dow:int,dom:int,custom:string,container:string}
 */
function hl_dbbackup_get_cron_config() {
    $freqs = hl_dbbackup_cron_frequencies();
    $freq  = (string) yourls_get_option( HL_DBBACKUP_OPT_CRON_FREQ, 'daily' );
    if ( !isset( $freqs[ $freq ] ) ) {
        $freq = 'daily';
    }

    $hour   = max( 0, min( 23, (int) yourls_get_option( HL_DBBACKUP_OPT_CRON_HOUR, '2' ) ) );
    $minute = max( 0, min( 59, (int) yourls_get_option( HL_DBBACKUP_OPT_CRON_MINUTE, '0' ) ) );
    $dow    = max( 0, min( 6, (int) yourls_get_option( HL_DBBACKUP_OPT_CRON_DOW, '0' ) ) );
    $dom    = max( 1, min( 28, (int) yourls_get_option( HL_DBBACKUP_OPT_CRON_DOM, '1' ) ) );
    $custom = trim( (string) yourls_get_option( HL_DBBACKUP_OPT_CRON_CUSTOM, '0 2 * * *' ) );
    if ( $custom === '' ) {
        $custom = '0 2 * * *';
    }

    // Keep container name empty by default (never prefill a placeholder string).
    $container = trim( (string) yourls_get_option( HL_DBBACKUP_OPT_CRON_CONTAINER, '' ) );
    if ( $container === 'YOUR_CONTAINER_NAME' ) {
        $container = '';
    }

    return array(
        'freq'      => $freq,
        'hour'      => $hour,
        'minute'    => $minute,
        'dow'       => $dow,
        'dom'       => $dom,
        'custom'    => $custom,
        'container' => $container,
    );
}

/**
 * Build a 5-field cron expression from the schedule configuration.
 *
 * @param array $cfg Schedule config from hl_dbbackup_get_cron_config().
 * @return string
 */
function hl_dbbackup_build_cron_expression( $cfg ) {
    $min  = (int) $cfg['minute'];
    $hour = (int) $cfg['hour'];

    switch ( $cfg['freq'] ) {
        case 'hourly':
            return $min . ' * * * *';

        case 'twice_daily':
            $h2    = ( $hour + 12 ) % 24;
            $hours = array( $hour, $h2 );
            sort( $hours );
            return $min . ' ' . implode( ',', $hours ) . ' * * *';

        case 'every_6h':
            $base  = $hour % 6;
            $hours = array( $base, $base + 6, $base + 12, $base + 18 );
            return $min . ' ' . implode( ',', $hours ) . ' * * *';

        case 'weekly':
            return $min . ' ' . $hour . ' * * ' . (int) $cfg['dow'];

        case 'monthly':
            return $min . ' ' . $hour . ' ' . (int) $cfg['dom'] . ' * *';

        case 'custom':
            return $cfg['custom'] !== '' ? $cfg['custom'] : '0 2 * * *';

        case 'daily':
        default:
            return $min . ' ' . $hour . ' * * *';
    }
}

/**
 * Return the cron status metadata for the Environment Status panel.
 *
 * @return array{enabled:bool,last_run:int,last_status:string,last_msg:string}
 */
function hl_dbbackup_get_cron_status() {
    return array(
        'enabled'     => hl_dbbackup_is_cron_enabled(),
        'last_run'    => (int) yourls_get_option( HL_DBBACKUP_OPT_CRON_LAST_RUN, '0' ),
        'last_status' => (string) yourls_get_option( HL_DBBACKUP_OPT_CRON_LAST_STATUS, '' ),
        'last_msg'    => (string) yourls_get_option( HL_DBBACKUP_OPT_CRON_LAST_MSG, '' ),
    );
}

/**
 * Execute a scheduled backup and record telemetry for the admin status bar.
 *
 * @param string $source 'http' or 'cli'.
 * @return array{ok:bool,filename:string,size:int,tables:int,rows:int,pruned:array<int,string>,error:string}
 */
function hl_dbbackup_run_cron_backup( $source = 'http' ) {
    $res = hl_dbbackup_create_backup( 'standard' );
    $now = time();

    yourls_update_option( HL_DBBACKUP_OPT_CRON_LAST_RUN, (string) $now );

    if ( $res['ok'] ) {
        $msg = $res['filename'] . ' (' . hl_dbbackup_format_bytes( $res['size'] ) . ', via ' . strtoupper( $source ) . ')';
        if ( !empty( $res['pruned'] ) ) {
            $msg .= ', pruned ' . count( $res['pruned'] );
        }
        yourls_update_option( HL_DBBACKUP_OPT_CRON_LAST_STATUS, 'ok' );
        yourls_update_option( HL_DBBACKUP_OPT_CRON_LAST_MSG, $msg );
    } else {
        yourls_update_option( HL_DBBACKUP_OPT_CRON_LAST_STATUS, 'error' );
        yourls_update_option( HL_DBBACKUP_OPT_CRON_LAST_MSG, $res['error'] . ' (via ' . strtoupper( $source ) . ')' );
    }

    return $res;
}

/**
 * Read the cron token from the X-YOURLS-Backup-Token header or ?token= query param.
 *
 * @return string
 */
function hl_dbbackup_extract_request_token() {
    if ( !empty( $_SERVER['HTTP_X_YOURLS_BACKUP_TOKEN'] ) ) {
        return trim( (string) $_SERVER['HTTP_X_YOURLS_BACKUP_TOKEN'] );
    }

    if ( function_exists( 'getallheaders' ) ) {
        foreach ( getallheaders() as $name => $value ) {
            if ( strtolower( (string) $name ) === 'x-yourls-backup-token' ) {
                return trim( (string) $value );
            }
        }
    }

    if ( isset( $_GET['token'] ) ) {
        return trim( (string) $_GET['token'] );
    }

    return '';
}

/**
 * Send a JSON response using YOURLS core header helpers and halt execution.
 *
 * @param int   $status_code HTTP status code.
 * @param array $payload     JSON-serializable array.
 */
function hl_dbbackup_cron_json_exit( $status_code, $payload ) {
    yourls_status_header( (int) $status_code );
    yourls_no_cache_headers();
    yourls_content_type_header( 'application/json' );
    echo json_encode( $payload, JSON_UNESCAPED_SLASHES );
    die();
}

/**
 * Handle incoming HTTP cron requests to /db-backup-cron.
 *
 * @param array $args Hook arguments from pre_load_template ($args[0] = $request).
 */
function hl_dbbackup_handle_cron_request( $args ) {
    $request = isset( $args[0] ) ? trim( (string) $args[0], '/' ) : '';
    if ( $request !== HL_DBBACKUP_CRON_SLUG ) {
        return;
    }

    $method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) );
    if ( $method !== 'GET' && $method !== 'POST' ) {
        hl_dbbackup_cron_json_exit( 405, array( 'ok' => false, 'error' => 'Method Not Allowed' ) );
    }

    if ( !hl_dbbackup_is_cron_enabled() ) {
        hl_dbbackup_cron_json_exit( 403, array( 'ok' => false, 'error' => 'Automatic cron backups are disabled in plugin settings.' ) );
    }

    $expected = trim( (string) yourls_get_option( HL_DBBACKUP_OPT_CRON_TOKEN, '' ) );
    $received = hl_dbbackup_extract_request_token();

    if ( $expected === '' || $received === '' || !hash_equals( $expected, $received ) ) {
        hl_dbbackup_cron_json_exit( 403, array( 'ok' => false, 'error' => 'Forbidden: invalid or missing backup token.' ) );
    }

    $res = hl_dbbackup_run_cron_backup( 'http' );

    if ( $res['ok'] ) {
        hl_dbbackup_cron_json_exit( 200, array(
            'ok'       => true,
            'filename' => $res['filename'],
            'size'     => $res['size'],
            'tables'   => $res['tables'],
            'rows'     => $res['rows'],
            'pruned'   => $res['pruned'],
        ) );
    }

    hl_dbbackup_cron_json_exit( 500, array(
        'ok'    => false,
        'error' => $res['error'],
    ) );
}
