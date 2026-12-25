<?php

defined( 'ABSPATH' ) || exit;

/**
 * Video eki için kayıtlı thumbnail ID'sini döner, yoksa üretir.
 */
function bp_api_ensure_video_thumbnail( $video_id ) {
    $video_id = (int) $video_id;

    if ( $video_id <= 0 ) {
        return 0;
    }

    $existing_id = (int) get_post_meta( $video_id, '_bp_api_video_thumbnail', true );
    if ( $existing_id && get_post( $existing_id ) ) {
        bp_api_ensure_video_sidecar_jpeg( $video_id, $existing_id );
        return $existing_id;
    }

    $thumbnail_id = bp_api_create_video_thumbnail( $video_id );
    if ( $thumbnail_id ) {
        bp_api_ensure_video_sidecar_jpeg( $video_id, $thumbnail_id );
    }

    return $thumbnail_id;
}

/**
 * ffmpeg ile videodan kare alır ve WordPress görsel eki olarak kaydeder.
 */
function bp_api_create_video_thumbnail( $video_id ) {
    $video_id   = (int) $video_id;
    $video_path = get_attached_file( $video_id );

    if ( empty( $video_path ) || ! file_exists( $video_path ) ) {
        return 0;
    }

    $mime_type = get_post_mime_type( $video_id );
    if ( empty( $mime_type ) || strpos( $mime_type, 'video/' ) !== 0 ) {
        return 0;
    }

    $ffmpeg = bp_api_get_ffmpeg_binary();
    if ( empty( $ffmpeg ) ) {
        return 0;
    }

    $temp_path = wp_tempnam( 'bp-api-video-thumb' );
    if ( empty( $temp_path ) ) {
        return 0;
    }

    $jpeg_path = $temp_path . '.jpg';
    $captured  = bp_api_capture_video_frame( $ffmpeg, $video_path, $jpeg_path );

    if ( file_exists( $temp_path ) ) {
        wp_delete_file( $temp_path );
    }

    if ( ! $captured ) {
        if ( file_exists( $jpeg_path ) ) {
            wp_delete_file( $jpeg_path );
        }
        return 0;
    }

    $thumbnail_id = bp_api_save_video_thumbnail_attachment( $video_id, $jpeg_path );

    if ( file_exists( $jpeg_path ) ) {
        wp_delete_file( $jpeg_path );
    }

    if ( $thumbnail_id ) {
        update_post_meta( $video_id, '_bp_api_video_thumbnail', $thumbnail_id );
    }

    return (int) $thumbnail_id;
}

/**
 * Sunucudaki ffmpeg yolunu bulur.
 */
function bp_api_get_ffmpeg_binary() {
    static $ffmpeg = null;

    if ( $ffmpeg !== null ) {
        return $ffmpeg;
    }

    $ffmpeg = '';

    if ( ! bp_api_can_run_shell_command() ) {
        return $ffmpeg;
    }

    $candidates = array();

    if ( defined( 'BP_API_FFMPEG_PATH' ) && BP_API_FFMPEG_PATH ) {
        $candidates[] = BP_API_FFMPEG_PATH;
    }

    $candidates = array_merge(
        $candidates,
        array(
            'ffmpeg',
            '/usr/bin/ffmpeg',
            '/usr/local/bin/ffmpeg',
            '/opt/homebrew/bin/ffmpeg',
        )
    );

    foreach ( $candidates as $candidate ) {
        if ( $candidate !== 'ffmpeg' && ( ! file_exists( $candidate ) || ! is_executable( $candidate ) ) ) {
            continue;
        }

        $output = bp_api_run_command( escapeshellarg( $candidate ) . ' -version' );
        if ( $output !== false && stripos( $output, 'ffmpeg' ) !== false ) {
            $ffmpeg = $candidate;
            break;
        }
    }

    return $ffmpeg;
}

/**
 * Kabuk komutu çalıştırılabilir mi.
 */
function bp_api_can_run_shell_command() {
    $disabled = array_filter( array_map( 'trim', explode( ',', strtolower( (string) ini_get( 'disable_functions' ) ) ) ) );

    if ( function_exists( 'proc_open' ) && ! in_array( 'proc_open', $disabled, true ) ) {
        return true;
    }

    return function_exists( 'exec' ) && ! in_array( 'exec', $disabled, true );
}

/**
 * Komutu çalıştırır, çıktıyı döner. Başarısızsa false.
 */
function bp_api_run_command( $command ) {
    if ( function_exists( 'proc_open' ) ) {
        $descriptor = array(
            0 => array( 'pipe', 'r' ),
            1 => array( 'pipe', 'w' ),
            2 => array( 'pipe', 'w' ),
        );

        $process = proc_open( $command, $descriptor, $pipes );
        if ( ! is_resource( $process ) ) {
            return false;
        }

        fclose( $pipes[0] );
        $stdout = stream_get_contents( $pipes[1] );
        $stderr = stream_get_contents( $pipes[2] );
        fclose( $pipes[1] );
        fclose( $pipes[2] );

        $exit_code = proc_close( $process );
        $output    = trim( $stdout . "\n" . $stderr );

        return $exit_code === 0 ? $output : false;
    }

    if ( ! function_exists( 'exec' ) ) {
        return false;
    }

    $lines     = array();
    $exit_code = 1;
    exec( $command . ' 2>&1', $lines, $exit_code );

    return $exit_code === 0 ? implode( "\n", $lines ) : false;
}

/**
 * Videodan kullanılabilir bir JPEG kare çıkarır.
 */
function bp_api_capture_video_frame( $ffmpeg, $video_path, $jpeg_path ) {
    $seek_points = array( '1', '0.1', '2', '3', '0' );
    $fallback    = false;

    foreach ( $seek_points as $seek ) {
        if ( file_exists( $jpeg_path ) ) {
            wp_delete_file( $jpeg_path );
        }

        $command = implode(
            ' ',
            array(
                escapeshellarg( $ffmpeg ),
                '-y',
                '-ss',
                escapeshellarg( $seek ),
                '-i',
                escapeshellarg( $video_path ),
                '-frames:v',
                '1',
                '-q:v',
                '2',
                '-an',
                escapeshellarg( $jpeg_path ),
            )
        );

        if ( bp_api_run_command( $command ) === false || ! file_exists( $jpeg_path ) || filesize( $jpeg_path ) < 100 ) {
            continue;
        }

        $fallback = true;

        if ( bp_api_thumbnail_is_usable( $jpeg_path ) ) {
            return true;
        }
    }

    return $fallback && file_exists( $jpeg_path );
}

/**
 * Tamamen siyah veya bozuk kareleri eler.
 */
function bp_api_thumbnail_is_usable( $jpeg_path ) {
    if ( ! function_exists( 'imagecreatefromjpeg' ) ) {
        return filesize( $jpeg_path ) > 1000;
    }

    $image = @imagecreatefromjpeg( $jpeg_path );
    if ( ! $image ) {
        return false;
    }

    $width  = imagesx( $image );
    $height = imagesy( $image );

    if ( $width < 1 || $height < 1 ) {
        imagedestroy( $image );
        return false;
    }

    $brightness = 0;
    $samples    = 0;

    for ( $i = 1; $i <= 8; $i++ ) {
        for ( $j = 1; $j <= 8; $j++ ) {
            $rgb = imagecolorat( $image, (int) ( $width * $i / 9 ), (int) ( $height * $j / 9 ) );
            $brightness += ( ( ( $rgb >> 16 ) & 0xFF ) + ( ( $rgb >> 8 ) & 0xFF ) + ( $rgb & 0xFF ) ) / 3;
            $samples++;
        }
    }

    imagedestroy( $image );

    return $samples > 0 && ( $brightness / $samples ) > 12;
}

/**
 * JPEG kareyi video ile aynı klasöre kaydeder ve attachment oluşturur.
 */
function bp_api_save_video_thumbnail_attachment( $video_id, $jpeg_path ) {
    $video_path = get_attached_file( $video_id );
    $directory  = dirname( $video_path );

    if ( empty( $directory ) || ! wp_mkdir_p( $directory ) ) {
        return 0;
    }

    $filename  = wp_unique_filename( $directory, pathinfo( $video_path, PATHINFO_FILENAME ) . '.jpg' );
    $dest_path = trailingslashit( $directory ) . $filename;

    if ( ! copy( $jpeg_path, $dest_path ) ) {
        return 0;
    }

    $author_id = (int) get_post_field( 'post_author', $video_id );
    if ( ! $author_id ) {
        $author_id = get_current_user_id();
    }

    $attachment_id = wp_insert_attachment(
        array(
            'post_title'     => $filename,
            'post_status'    => 'inherit',
            'post_mime_type' => 'image/jpeg',
            'post_parent'    => $video_id,
            'post_author'    => $author_id,
        ),
        $dest_path,
        $video_id
    );

    if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
        wp_delete_file( $dest_path );
        return 0;
    }

    add_filter( 'intermediate_image_sizes_advanced', 'bp_api_video_thumbnail_sizes' );
    $metadata = wp_generate_attachment_metadata( $attachment_id, $dest_path );
    remove_filter( 'intermediate_image_sizes_advanced', 'bp_api_video_thumbnail_sizes' );

    wp_update_attachment_metadata( $attachment_id, $metadata );
    update_post_meta( $attachment_id, '_bp_hidden_file', true );
    update_post_meta( $attachment_id, '_bp_api_video_thumbnail_for', $video_id );

    return (int) $attachment_id;
}

/**
 * Youzify medya sekmesinin beklediği küçük görselleri üretir.
 */
function bp_api_video_thumbnail_sizes( $sizes ) {
    $sizes['youzify-thumbnail'] = array(
        'width'  => 150,
        'height' => 150,
        'crop'   => true,
    );
    $sizes['youzify-medium'] = array(
        'width'  => 300,
        'height' => 300,
        'crop'   => true,
    );

    return $sizes;
}

/**
 * Mobil uygulamanın beklediği, video ile aynı adlı JPG dosyasının yolunu döner.
 */
function bp_api_get_video_sidecar_jpeg_path( $video_id ) {
    $video_path = get_attached_file( $video_id );

    if ( empty( $video_path ) ) {
        return '';
    }

    return dirname( $video_path ) . '/' . pathinfo( $video_path, PATHINFO_FILENAME ) . '.jpg';
}

/**
 * Video ile aynı klasörde {video}.jpg dosyası var mı.
 */
function bp_api_video_has_sidecar_jpeg( $video_id ) {
    $sidecar_path = bp_api_get_video_sidecar_jpeg_path( $video_id );

    return ! empty( $sidecar_path ) && file_exists( $sidecar_path );
}

/**
 * Mevcut thumbnail görselini mobil uygulamanın okuduğu {video}.jpg adına kopyalar.
 */
function bp_api_ensure_video_sidecar_jpeg( $video_id, $thumbnail_id = 0 ) {
    $video_id     = (int) $video_id;
    $thumbnail_id = (int) $thumbnail_id;
    $sidecar_path = bp_api_get_video_sidecar_jpeg_path( $video_id );

    if ( empty( $sidecar_path ) ) {
        return false;
    }

    if ( file_exists( $sidecar_path ) ) {
        return true;
    }

    if ( ! $thumbnail_id ) {
        $thumbnail_id = (int) get_post_meta( $video_id, '_bp_api_video_thumbnail', true );
    }

    $thumbnail_path = $thumbnail_id ? get_attached_file( $thumbnail_id ) : '';
    if ( empty( $thumbnail_path ) || ! file_exists( $thumbnail_path ) ) {
        return false;
    }

    if ( realpath( $thumbnail_path ) === realpath( $sidecar_path ) ) {
        return true;
    }

    return (bool) copy( $thumbnail_path, $sidecar_path );
}

/**
 * Youzify'nin yerel video için beklediği ek meta yapısını döner.
 */
function bp_api_get_video_attachment_meta( $video_id ) {
    $data = array(
        'provider' => 'local',
    );

    $thumbnail_id = bp_api_ensure_video_thumbnail( $video_id );
    if ( $thumbnail_id ) {
        $data['thumbnail'] = $thumbnail_id;
    }

    return $data;
}
