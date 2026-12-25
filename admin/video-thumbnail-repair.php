<?php

defined( 'ABSPATH' ) || exit;

add_action( 'admin_menu', 'bp_api_register_video_thumbnail_repair_page' );

/**
 * Video thumbnail onarım sayfasını Araçlar menüsüne ekler.
 */
function bp_api_register_video_thumbnail_repair_page() {
    add_management_page(
        'Video Thumbnail Onar',
        'Video Thumbnail Onar',
        'manage_options',
        'bp-api-video-thumbnail-repair',
        'bp_api_render_video_thumbnail_repair_page'
    );
}

add_action( 'admin_init', 'bp_api_handle_video_thumbnail_repair_request' );

/**
 * Onarım ve başarısız kayıt sıfırlama isteklerini işler.
 */
function bp_api_handle_video_thumbnail_repair_request() {
    if ( ! isset( $_POST['bp_api_video_thumbnail_repair_action'] ) ) {
        return;
    }

    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'Bu işlem için yetkiniz yok.', 'bp-api' ) );
    }

    check_admin_referer( 'bp_api_video_thumbnail_repair' );

    $action = sanitize_key( wp_unslash( $_POST['bp_api_video_thumbnail_repair_action'] ) );
    $result = array();

    if ( $action === 'clear_failures' ) {
        bp_api_clear_video_thumbnail_repair_failures();
        $result = array(
            'type'    => 'success',
            'message' => 'Başarısız kayıt listesi temizlendi.',
        );
    } elseif ( $action === 'repair' ) {
        if ( ! function_exists( 'bp_activity_get_meta' ) ) {
            $result = array(
                'type'    => 'error',
                'message' => 'BuddyPress aktivite fonksiyonları yüklenemedi.',
            );
        } elseif ( ! bp_api_get_ffmpeg_binary() ) {
            $result = array(
                'type'    => 'error',
                'message' => 'ffmpeg bulunamadı veya PHP komut çalıştıramıyor. BP_API_FFMPEG_PATH tanımlayın.',
            );
        } else {
            if ( function_exists( 'set_time_limit' ) ) {
                set_time_limit( 900 );
            }

            $batch  = bp_api_repair_video_thumbnail_batch( 100, false );
            $result = array(
                'type'    => $batch['failed'] ? 'warning' : 'success',
                'message' => sprintf(
                    '%d video onarıldı, %d başarısız, kalan: %d.',
                    $batch['repaired'],
                    $batch['failed'],
                    $batch['remaining']
                ),
                'batch'   => $batch,
            );
        }
    }

    set_transient( 'bp_api_video_thumbnail_repair_result_' . get_current_user_id(), $result, 5 * MINUTE_IN_SECONDS );
    wp_safe_redirect( admin_url( 'tools.php?page=bp-api-video-thumbnail-repair' ) );
    exit;
}

/**
 * Video thumbnail onarım sayfasını çizer.
 */
function bp_api_render_video_thumbnail_repair_page() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'Bu sayfayı görüntülemek için yetkiniz yok.', 'bp-api' ) );
    }

    $ffmpeg     = function_exists( 'bp_api_get_ffmpeg_binary' ) ? bp_api_get_ffmpeg_binary() : '';
    $remaining  = function_exists( 'bp_api_count_video_activities_needing_repair' ) ? bp_api_count_video_activities_needing_repair() : 0;
    $preview    = function_exists( 'bp_api_get_video_activities_needing_repair' ) ? bp_api_get_video_activities_needing_repair( 100 ) : array();
    $failures   = function_exists( 'bp_api_get_video_thumbnail_repair_failures' ) ? bp_api_get_video_thumbnail_repair_failures() : array();
    $result_key = 'bp_api_video_thumbnail_repair_result_' . get_current_user_id();
    $result     = get_transient( $result_key );

    if ( $result ) {
        delete_transient( $result_key );
    }

    echo '<div class="wrap">';
    echo '<h1>Video Thumbnail Onar</h1>';
    echo '<p>API ile yüklenmiş ve thumbnail kaydı eksik aktivite videolarını onarır. Her çalıştırmada en fazla 100 kayıt işlenir.</p>';

    if ( ! empty( $result['message'] ) ) {
        $class = 'notice notice-success';
        if ( $result['type'] === 'error' ) {
            $class = 'notice notice-error';
        } elseif ( $result['type'] === 'warning' ) {
            $class = 'notice notice-warning';
        }

        echo '<div class="' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $result['message'] ) . '</p></div>';
    }

    echo '<table class="widefat striped" style="max-width:720px;margin:16px 0;">';
    echo '<tbody>';
    echo '<tr><td>ffmpeg</td><td>' . ( $ffmpeg ? esc_html( $ffmpeg ) : 'Bulunamadı' ) . '</td></tr>';
    echo '<tr><td>Onarılacak video</td><td>' . (int) $remaining . '</td></tr>';
    echo '<tr><td>Başarısız kayıt</td><td>' . count( $failures ) . '</td></tr>';
    echo '</tbody>';
    echo '</table>';

    if ( ! empty( $result['batch']['items'] ) ) {
        echo '<h2>Son işlem</h2>';
        echo '<table class="wp-list-table widefat fixed striped">';
        echo '<thead><tr><th>Aktivite</th><th>Video</th><th>Thumbnail</th><th>Durum</th></tr></thead><tbody>';

        foreach ( $result['batch']['items'] as $item ) {
            echo '<tr>';
            echo '<td>' . (int) $item['activity_id'] . '</td>';
            echo '<td>' . ( isset( $item['media_id'] ) ? (int) $item['media_id'] : '-' ) . '</td>';
            echo '<td>' . ( ! empty( $item['thumbnail_id'] ) ? (int) $item['thumbnail_id'] : '-' ) . '</td>';
            echo '<td>' . esc_html( $item['status'] === 'failed' ? $item['message'] : 'Onarıldı' ) . '</td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
    }

    echo '<h2>Sıradaki kayıtlar</h2>';

    if ( empty( $preview ) ) {
        echo '<p>Onarılacak video aktivitesi yok.</p>';
    } else {
        echo '<table class="wp-list-table widefat fixed striped">';
        echo '<thead><tr><th>Aktivite ID</th><th>Video ID</th></tr></thead><tbody>';

        foreach ( $preview as $activity_id ) {
            echo '<tr>';
            echo '<td>' . (int) $activity_id . '</td>';
            echo '<td>' . (int) bp_api_get_activity_video_media_id( $activity_id ) . '</td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
    }

    echo '<form method="post" style="margin-top:16px;">';
    wp_nonce_field( 'bp_api_video_thumbnail_repair' );
    echo '<input type="hidden" name="bp_api_video_thumbnail_repair_action" value="repair">';
    submit_button( '100 kaydı onar', 'primary', 'submit', false, $remaining > 0 && $ffmpeg ? array() : array( 'disabled' => 'disabled' ) );
    echo '</form>';

    if ( ! empty( $failures ) ) {
        echo '<h2>Başarısız kayıtlar</h2>';
        echo '<table class="wp-list-table widefat fixed striped">';
        echo '<thead><tr><th>Aktivite ID</th><th>Hata</th></tr></thead><tbody>';

        foreach ( $failures as $activity_id => $message ) {
            echo '<tr>';
            echo '<td>' . (int) $activity_id . '</td>';
            echo '<td>' . esc_html( $message ) . '</td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
        echo '<form method="post" style="margin-top:16px;">';
        wp_nonce_field( 'bp_api_video_thumbnail_repair' );
        echo '<input type="hidden" name="bp_api_video_thumbnail_repair_action" value="clear_failures">';
        submit_button( 'Başarısız kayıtları yeniden dene', 'secondary', 'submit', false );
        echo '</form>';
    }

    echo '</div>';
}
