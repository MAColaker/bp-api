<?php

defined( 'ABSPATH' ) || exit;

/**
 * BuddyPress aktivite tablosunun adını döner.
 */
function bp_api_get_activity_table_name() {
    global $wpdb, $bp;

    if ( ! empty( $bp->activity->table_name ) ) {
        return $bp->activity->table_name;
    }

    return $wpdb->prefix . 'bp_activity';
}

/**
 * Aktivite videosunun Youzify thumbnail kaydı eksik mi.
 */
function bp_api_activity_video_needs_thumbnail_repair( $activity_id ) {
    $activity_id = (int) $activity_id;
    $media_id    = bp_api_get_activity_video_media_id( $activity_id );

    if ( ! $media_id ) {
        return false;
    }

    $attachments = bp_activity_get_meta( $activity_id, 'youzify_attachments' );
    $meta_data   = ( is_array( $attachments ) && isset( $attachments[ $media_id ] ) ) ? $attachments[ $media_id ] : null;

    if ( bp_api_is_embed_video_attachment( $meta_data ) ) {
        return false;
    }

    if ( ! bp_api_video_attachment_has_thumbnail( $meta_data ) ) {
        return true;
    }

    $row_data = bp_api_get_youzify_media_video_data( $activity_id, $media_id );

    if ( bp_api_is_embed_video_attachment( $row_data ) ) {
        return false;
    }

    if ( ! bp_api_video_attachment_has_thumbnail( $row_data ) ) {
        return true;
    }

    return get_post_meta( $media_id, '_bp_hidden_file', true ) && ! bp_api_video_has_sidecar_jpeg( $media_id );
}

/**
 * Onarılması gereken video aktivitelerini döner.
 */
function bp_api_get_video_activities_needing_repair( $limit = 100, $activity_id = 0 ) {
    global $wpdb;

    $limit       = max( 1, (int) $limit );
    $activity_id = (int) $activity_id;
    $table       = bp_api_get_activity_table_name();

    if ( $activity_id ) {
        $type = $wpdb->get_var( $wpdb->prepare( "SELECT type FROM {$table} WHERE id = %d", $activity_id ) );
        if ( $type !== 'activity_video' ) {
            return array();
        }

        return bp_api_activity_video_needs_thumbnail_repair( $activity_id ) ? array( $activity_id ) : array();
    }

    $activity_ids = $wpdb->get_col( "SELECT id FROM {$table} WHERE type = 'activity_video' ORDER BY id DESC" );
    $needed       = array();
    $failures     = bp_api_get_video_thumbnail_repair_failures();

    foreach ( $activity_ids as $id ) {
        $id = (int) $id;

        if ( isset( $failures[ $id ] ) ) {
            continue;
        }

        if ( ! bp_api_activity_video_needs_thumbnail_repair( $id ) ) {
            continue;
        }

        $needed[] = $id;

        if ( count( $needed ) >= $limit ) {
            break;
        }
    }

    return $needed;
}

/**
 * Eksik thumbnail kalan video aktivitesi sayısını döner.
 */
function bp_api_count_video_activities_needing_repair() {
    global $wpdb;

    $activity_ids = $wpdb->get_col( 'SELECT id FROM ' . bp_api_get_activity_table_name() . " WHERE type = 'activity_video'" );
    $count        = 0;

    $failures     = bp_api_get_video_thumbnail_repair_failures();

    foreach ( $activity_ids as $id ) {
        $id = (int) $id;

        if ( isset( $failures[ $id ] ) ) {
            continue;
        }

        if ( bp_api_activity_video_needs_thumbnail_repair( $id ) ) {
            $count++;
        }
    }

    return $count;
}

/**
 * Daha önce onarılamayan video aktivitelerini döner.
 */
function bp_api_get_video_thumbnail_repair_failures() {
    $failures = get_option( 'bp_api_video_thumbnail_repair_failures', array() );

    return is_array( $failures ) ? $failures : array();
}

/**
 * Onarılamayan aktiviteyi sonraki turlarda atlamak için kaydeder.
 */
function bp_api_record_video_thumbnail_repair_failure( $activity_id, $message ) {
    $failures                 = bp_api_get_video_thumbnail_repair_failures();
    $failures[ (int) $activity_id ] = (string) $message;
    update_option( 'bp_api_video_thumbnail_repair_failures', $failures, false );
}

/**
 * Başarılı onarımdan sonra hata kaydını siler.
 */
function bp_api_clear_video_thumbnail_repair_failure( $activity_id ) {
    $failures = bp_api_get_video_thumbnail_repair_failures();
    $activity_id = (int) $activity_id;

    if ( ! isset( $failures[ $activity_id ] ) ) {
        return;
    }

    unset( $failures[ $activity_id ] );
    update_option( 'bp_api_video_thumbnail_repair_failures', $failures, false );
}

/**
 * Başarısız kayıt listesini temizler.
 */
function bp_api_clear_video_thumbnail_repair_failures() {
    delete_option( 'bp_api_video_thumbnail_repair_failures' );
}

/**
 * Eksik thumbnail kayıtlarını toplu onarır.
 */
function bp_api_repair_video_thumbnail_batch( $limit = 100, $dry_run = false ) {
    $activity_ids = bp_api_get_video_activities_needing_repair( $limit );
    $items        = array();
    $repaired     = 0;
    $failed       = 0;

    foreach ( $activity_ids as $activity_id ) {
        $result = bp_api_repair_activity_video_thumbnail( $activity_id, $dry_run );

        if ( is_wp_error( $result ) ) {
            $failed++;
            $items[] = array(
                'activity_id' => (int) $activity_id,
                'status'      => 'failed',
                'message'     => $result->get_error_message(),
            );

            if ( ! $dry_run ) {
                bp_api_record_video_thumbnail_repair_failure( $activity_id, $result->get_error_message() );
            }

            continue;
        }

        $repaired++;
        $items[] = array(
            'activity_id'  => (int) $result['activity_id'],
            'media_id'     => (int) $result['media_id'],
            'thumbnail_id' => (int) $result['thumbnail_id'],
            'status'       => $dry_run ? 'preview' : 'repaired',
            'message'      => '',
        );

        if ( ! $dry_run ) {
            bp_api_clear_video_thumbnail_repair_failure( $activity_id );
        }
    }

    return array(
        'repaired'  => $repaired,
        'failed'    => $failed,
        'items'     => $items,
        'remaining' => bp_api_count_video_activities_needing_repair(),
        'failures'  => count( bp_api_get_video_thumbnail_repair_failures() ),
    );
}

/**
 * Tek bir video aktivitesinin thumbnail ve Youzify kayıtlarını onarır.
 */
function bp_api_repair_activity_video_thumbnail( $activity_id, $dry_run = false ) {
    $activity_id = (int) $activity_id;
    $media_id    = bp_api_get_activity_video_media_id( $activity_id );

    if ( ! $media_id ) {
        return new WP_Error( 'missing_media', 'Video eki bulunamadı.' );
    }

    $video_path = get_attached_file( $media_id );
    if ( empty( $video_path ) || ! file_exists( $video_path ) ) {
        return new WP_Error( 'missing_file', 'Video dosyası bulunamadı.' );
    }

    if ( $dry_run ) {
        return array(
            'activity_id'  => $activity_id,
            'media_id'     => $media_id,
            'thumbnail_id' => (int) get_post_meta( $media_id, '_bp_api_video_thumbnail', true ),
            'dry_run'      => true,
        );
    }

    $video_data = bp_api_get_video_attachment_meta( $media_id );
    if ( empty( $video_data['thumbnail'] ) ) {
        return new WP_Error( 'thumbnail_failed', 'Thumbnail üretilemedi.' );
    }

    if ( ! bp_api_ensure_video_sidecar_jpeg( $media_id, (int) $video_data['thumbnail'] ) ) {
        return new WP_Error( 'sidecar_failed', 'Mobil uygulama için JPG dosyası oluşturulamadı.' );
    }

    bp_activity_update_meta( $activity_id, 'youzify_attachments', array( $media_id => $video_data ) );
    bp_api_update_youzify_media_video_data( $activity_id, $media_id, $video_data );

    return array(
        'activity_id'  => $activity_id,
        'media_id'     => $media_id,
        'thumbnail_id' => (int) $video_data['thumbnail'],
        'dry_run'      => false,
    );
}

/**
 * Aktiviteye bağlı video ek ID'sini bulur.
 */
function bp_api_get_activity_video_media_id( $activity_id ) {
    $attachments = bp_activity_get_meta( $activity_id, 'youzify_attachments' );

    if ( is_array( $attachments ) && ! empty( $attachments ) ) {
        $media_ids = array_map( 'intval', array_keys( $attachments ) );
        $media_ids = array_filter( $media_ids );

        if ( ! empty( $media_ids ) ) {
            return (int) reset( $media_ids );
        }
    }

    global $wpdb;

    return (int) $wpdb->get_var(
        $wpdb->prepare(
            "SELECT media_id FROM {$wpdb->prefix}youzify_media WHERE item_id = %d AND component = %s ORDER BY id DESC LIMIT 1",
            $activity_id,
            'activity'
        )
    );
}

/**
 * Youzify data alanında thumbnail var mı.
 */
function bp_api_video_attachment_has_thumbnail( $data ) {
    if ( ! is_array( $data ) || empty( $data['thumbnail'] ) ) {
        return false;
    }

    $thumbnail_id = (int) $data['thumbnail'];

    return $thumbnail_id > 0 && (bool) wp_get_attachment_url( $thumbnail_id );
}

/**
 * YouTube/Vimeo gibi gömülü video mu.
 */
function bp_api_is_embed_video_attachment( $data ) {
    return is_array( $data ) && ! empty( $data['provider'] ) && $data['provider'] !== 'local';
}

/**
 * youzify_media satırındaki video data alanını döner.
 */
function bp_api_get_youzify_media_video_data( $activity_id, $media_id ) {
    global $wpdb;

    $raw = $wpdb->get_var(
        $wpdb->prepare(
            "SELECT data FROM {$wpdb->prefix}youzify_media WHERE item_id = %d AND media_id = %d ORDER BY id DESC LIMIT 1",
            $activity_id,
            $media_id
        )
    );

    if ( $raw === null || $raw === '' || $raw === '0' ) {
        return null;
    }

    $data = maybe_unserialize( $raw );

    return is_array( $data ) ? $data : null;
}

/**
 * youzify_media satırına yerel video data yazar. Satır yoksa ekler.
 */
function bp_api_update_youzify_media_video_data( $activity_id, $media_id, $video_data ) {
    global $wpdb;

    $table   = $wpdb->prefix . 'youzify_media';
    $row_id  = (int) $wpdb->get_var(
        $wpdb->prepare(
            "SELECT id FROM {$table} WHERE item_id = %d AND media_id = %d ORDER BY id DESC LIMIT 1",
            $activity_id,
            $media_id
        )
    );
    $payload = serialize( $video_data );

    if ( $row_id ) {
        $wpdb->update(
            $table,
            array( 'data' => $payload ),
            array( 'id' => $row_id ),
            array( '%s' ),
            array( '%d' )
        );
        return;
    }

    $activity = new BP_Activity_Activity( $activity_id );

    $wpdb->insert(
        $table,
        array(
            'user_id'   => (int) $activity->user_id,
            'media_id'  => $media_id,
            'item_id'   => $activity_id,
            'type'      => 'video',
            'component' => 'activity',
            'source'    => 'activity_video',
            'time'      => bp_core_current_time(),
            'privacy'   => 'public',
            'data'      => $payload,
        )
    );
}
