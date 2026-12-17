<?php
/**
 * Doğrudan çalıştırılan sağlık ucu. WordPress yüklenmez.
 * bp-api.php bu dosyayı dahil etmez.
 */

$script = realpath( $_SERVER['SCRIPT_FILENAME'] ?? '' );
$self   = realpath( __FILE__ );
if ( false === $script || false === $self || $script !== $self ) {
    return;
}

ini_set( 'display_errors', '0' );
ob_start();

/**
 * Tamponu temizleyip JSON cevap gönderir.
 *
 * @param bool $database
 * @param bool $buddypress
 * @return never
 */
function bp_api_health_send( $database, $buddypress ) {
    while ( ob_get_level() > 0 ) {
        ob_end_clean();
    }

    $ok = $database && $buddypress;
    http_response_code( $ok ? 200 : 503 );
    header( 'Content-Type: application/json; charset=utf-8' );
    header( 'Cache-Control: no-store' );
    echo json_encode(
        array(
            'status'     => $ok ? 'ok' : 'error',
            'database'   => (bool) $database,
            'buddypress' => (bool) $buddypress,
        )
    );
    exit;
}

/**
 * wp-config.php konumunu bulur.
 *
 * @return string|null
 */
function bp_api_health_find_wp_config() {
    $candidates = array(
        __DIR__ . '/wp-config.php',
        dirname( __DIR__ ) . '/wp-config.php',
        __DIR__ . '/../../../wp-config.php',
        __DIR__ . '/../../../../wp-config.php',
    );

    foreach ( $candidates as $candidate ) {
        if ( ! is_file( $candidate ) ) {
            continue;
        }
        $real = realpath( $candidate );
        if ( false !== $real && 'wp-config.php' === basename( $real ) ) {
            return $real;
        }
    }

    return null;
}

/**
 * wp-settings.php yüklenmeden çalıştırılacak kaynak metni üretir.
 * __DIR__ ve __FILE__ gerçek wp-config.php yoluna sabitlenir.
 *
 * @param string $source
 * @param string $config_path
 * @return string
 */
function bp_api_health_prepare_config_source( $source, $config_path ) {
    $tokens = token_get_all( $source );
    $count  = count( $tokens );
    $skip   = array();

    for ( $i = 0; $i < $count; $i++ ) {
        $token = $tokens[ $i ];
        if ( ! is_array( $token ) || ( T_REQUIRE !== $token[0] && T_REQUIRE_ONCE !== $token[0] ) ) {
            continue;
        }

        $statement = '';
        $j         = $i;
        while ( $j < $count ) {
            $piece      = $tokens[ $j ];
            $statement .= is_array( $piece ) ? $piece[1] : $piece;
            if ( ';' === $piece ) {
                break;
            }
            $j++;
        }
        if ( $j >= $count ) {
            $j = $count - 1;
        }

        if ( str_contains( $statement, 'wp-settings.php' ) ) {
            $start = $i;
            $k     = $i - 1;
            while ( $k >= 0 && is_array( $tokens[ $k ] ) && T_WHITESPACE === $tokens[ $k ][0] ) {
                $k--;
            }
            if ( $k >= 0 && '@' === $tokens[ $k ] ) {
                $start = $k;
            }
            for ( $s = $start; $s <= $j; $s++ ) {
                $skip[ $s ] = true;
            }
        }

        $i = $j;
    }

    $dir  = dirname( $config_path );
    $code = '';
    foreach ( $tokens as $index => $token ) {
        if ( isset( $skip[ $index ] ) ) {
            continue;
        }
        if ( ! is_array( $token ) ) {
            $code .= $token;
            continue;
        }
        if ( T_OPEN_TAG === $token[0] || T_CLOSE_TAG === $token[0] || T_INLINE_HTML === $token[0] ) {
            continue;
        }
        if ( T_DIR === $token[0] ) {
            $code .= var_export( $dir, true );
            continue;
        }
        if ( T_FILE === $token[0] ) {
            $code .= var_export( $config_path, true );
            continue;
        }
        $code .= $token[1];
    }

    return $code;
}

/**
 * wp-config.php sabitlerini ve tablo önekini okur.
 *
 * @param string $config_path
 * @return array<string,mixed>|null
 */
function bp_api_health_load_wp_config( $config_path ) {
    $source = file_get_contents( $config_path );
    if ( ! is_string( $source ) || '' === $source ) {
        return null;
    }

    $code = bp_api_health_prepare_config_source( $source, $config_path );
    if ( '' === trim( $code ) ) {
        return null;
    }

    try {
        eval( $code );
    } catch ( Throwable $e ) {
        return null;
    }

    foreach ( array( 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST' ) as $constant ) {
        if ( ! defined( $constant ) || ! is_string( constant( $constant ) ) ) {
            return null;
        }
    }
    if ( '' === DB_NAME || '' === DB_HOST ) {
        return null;
    }

    $prefix = null;
    if ( isset( $table_prefix ) && is_string( $table_prefix ) ) {
        $prefix = $table_prefix;
    } elseif ( isset( $GLOBALS['table_prefix'] ) && is_string( $GLOBALS['table_prefix'] ) ) {
        $prefix = $GLOBALS['table_prefix'];
    }

    return array(
        'name'      => DB_NAME,
        'user'      => DB_USER,
        'password'  => DB_PASSWORD,
        'host'      => DB_HOST,
        'prefix'    => $prefix,
        'multisite' => defined( 'MULTISITE' ) && MULTISITE,
    );
}

/**
 * DB_HOST değerini WordPress ile aynı kurallarla ayırır.
 * p: öneki kalıcı bağlantı açmasın diye atılır.
 *
 * @param string $db_host
 * @return array{host:string,port:?int,socket:?string}|null
 */
function bp_api_health_parse_db_host( $db_host ) {
    $host    = $db_host;
    $port    = null;
    $socket  = null;
    $is_ipv6 = false;

    if ( str_starts_with( $host, 'p:' ) ) {
        $host = substr( $host, 2 );
    }

    $socket_pos = strpos( $host, ':/' );
    if ( false !== $socket_pos ) {
        $socket = substr( $host, $socket_pos + 1 );
        $host   = substr( $host, 0, $socket_pos );
    }

    if ( substr_count( $host, ':' ) > 1 ) {
        $matches = array();
        if ( 1 === preg_match( '#^(?:\[)?(?P<host>[0-9a-fA-F:]+)(?:\]:(?P<port>[\d]+))?#', $host, $matches ) ) {
            $host    = $matches['host'];
            $is_ipv6 = true;
            if ( isset( $matches['port'] ) && '' !== $matches['port'] ) {
                $port = (int) $matches['port'];
            }
        }
    } elseif ( str_contains( $host, ':' ) ) {
        $matches = array();
        if ( 1 === preg_match( '#^(?P<host>[^:]*):(?P<port>[\d]+)?$#', $host, $matches ) ) {
            $host = $matches['host'];
            if ( isset( $matches['port'] ) && '' !== $matches['port'] ) {
                $port = (int) $matches['port'];
            }
        }
    }

    if ( '' === $host && ( null === $socket || '' === $socket ) ) {
        return null;
    }

    if ( $is_ipv6 && extension_loaded( 'mysqlnd' ) ) {
        $host = '[' . $host . ']';
    }

    return array(
        'host'   => $host,
        'port'   => $port,
        'socket' => ( null !== $socket && '' !== $socket ) ? $socket : null,
    );
}

/**
 * @param string $prefix
 * @return bool
 */
function bp_api_health_valid_prefix( $prefix ) {
    return is_string( $prefix ) && '' !== $prefix && 1 === preg_match( '/^[A-Za-z0-9_]+$/', $prefix );
}

/**
 * @param string|null $value
 * @return array<mixed>
 */
function bp_api_health_unserialize_array( $value ) {
    if ( ! is_string( $value ) || '' === $value ) {
        return array();
    }

    $data = @unserialize( $value, array( 'allowed_classes' => false ) );
    return is_array( $data ) ? $data : array();
}

/**
 * @param array<mixed> $data
 * @return bool
 */
function bp_api_health_contains_buddypress( $data ) {
    $plugin = 'buddypress/bp-loader.php';
    return array_key_exists( $plugin, $data ) || in_array( $plugin, $data, true );
}

/**
 * @param mysqli_stmt $stmt
 * @return array<string,string>|null
 */
function bp_api_health_collect_pairs( $stmt ) {
    if ( ! $stmt->execute() ) {
        $stmt->close();
        return null;
    }

    $key   = null;
    $value = null;
    $stmt->bind_result( $key, $value );
    $rows = array();
    while ( true === $stmt->fetch() ) {
        $rows[ $key ] = $value;
    }
    $stmt->close();

    return $rows;
}

/**
 * BuddyPress eklentisi ve activity bileşeni açık mı.
 *
 * @param mysqli      $mysqli
 * @param string|null $prefix
 * @param bool        $multisite
 * @return bool
 */
function bp_api_health_buddypress_active( $mysqli, $prefix, $multisite ) {
    if ( ! bp_api_health_valid_prefix( $prefix ) ) {
        return false;
    }

    $options_stmt = $mysqli->prepare(
        'SELECT option_name, option_value FROM `' . $prefix . 'options` WHERE option_name IN (?, ?)'
    );
    if ( false === $options_stmt ) {
        return false;
    }
    $active_plugins_key = 'active_plugins';
    $components_key     = 'bp-active-components';
    if ( ! $options_stmt->bind_param( 'ss', $active_plugins_key, $components_key ) ) {
        $options_stmt->close();
        return false;
    }
    $options = bp_api_health_collect_pairs( $options_stmt );
    if ( null === $options ) {
        return false;
    }

    $plugin_active = bp_api_health_contains_buddypress(
        bp_api_health_unserialize_array( $options['active_plugins'] ?? null )
    );

    if ( ! $plugin_active && $multisite ) {
        $sitewide_stmt = $mysqli->prepare(
            'SELECT meta_key, meta_value FROM `' . $prefix . 'sitemeta` WHERE meta_key = ? LIMIT 1'
        );
        $sitewide = null;
        if ( false !== $sitewide_stmt ) {
            $sitewide_key = 'active_sitewide_plugins';
            if ( $sitewide_stmt->bind_param( 's', $sitewide_key ) ) {
                $sitewide = bp_api_health_collect_pairs( $sitewide_stmt );
            } else {
                $sitewide_stmt->close();
            }
        }
        if ( is_array( $sitewide ) ) {
            $plugin_active = bp_api_health_contains_buddypress(
                bp_api_health_unserialize_array( $sitewide['active_sitewide_plugins'] ?? null )
            );
        }
    }

    if ( ! $plugin_active ) {
        return false;
    }

    // Kayıt yoksa BuddyPress activity bileşenini varsayılan olarak açık sayar.
    if ( ! array_key_exists( 'bp-active-components', $options ) ) {
        return true;
    }

    $components = bp_api_health_unserialize_array( $options['bp-active-components'] );
    return array_key_exists( 'activity', $components );
}

/**
 * @param array<string,mixed> $config
 * @return array{database:bool,mysqli:?mysqli}
 */
function bp_api_health_connect( $config ) {
    $failed = array(
        'database' => false,
        'mysqli'   => null,
    );

    if ( ! extension_loaded( 'mysqli' ) ) {
        return $failed;
    }

    $parsed = bp_api_health_parse_db_host( $config['host'] );
    if ( null === $parsed ) {
        return $failed;
    }

    mysqli_report( MYSQLI_REPORT_OFF );
    $mysqli = mysqli_init();
    if ( false === $mysqli ) {
        return $failed;
    }

    $mysqli->options( MYSQLI_OPT_CONNECT_TIMEOUT, 2 );
    if ( defined( 'MYSQLI_OPT_READ_TIMEOUT' ) ) {
        $mysqli->options( MYSQLI_OPT_READ_TIMEOUT, 2 );
    }

    $connected = @$mysqli->real_connect(
        $parsed['host'],
        $config['user'],
        $config['password'],
        $config['name'],
        $parsed['port'],
        $parsed['socket']
    );
    if ( ! $connected ) {
        return $failed;
    }

    $result   = $mysqli->query( 'SELECT 1' );
    $database = $result instanceof mysqli_result;
    if ( $result instanceof mysqli_result ) {
        $result->free();
    }
    if ( ! $database ) {
        $mysqli->close();
        return $failed;
    }

    return array(
        'database' => true,
        'mysqli'   => $mysqli,
    );
}

/**
 * @return never
 */
function bp_api_health_main() {
    $config_path = bp_api_health_find_wp_config();
    if ( null === $config_path ) {
        bp_api_health_send( false, false );
    }

    $config = bp_api_health_load_wp_config( $config_path );
    if ( null === $config ) {
        bp_api_health_send( false, false );
    }

    $connection = bp_api_health_connect( $config );
    if ( ! $connection['database'] || ! $connection['mysqli'] instanceof mysqli ) {
        bp_api_health_send( false, false );
    }

    $buddypress = bp_api_health_buddypress_active(
        $connection['mysqli'],
        $config['prefix'],
        $config['multisite']
    );
    $connection['mysqli']->close();
    bp_api_health_send( true, $buddypress );
}

bp_api_health_main();
