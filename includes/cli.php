<?php

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    return;
}

/**
 * BuddyPress API WP-CLI komutları.
 */
class BP_API_CLI_Command {

    /**
     * Thumbnail'i eksik aktivite videolarını onarır.
     *
     * ## OPTIONS
     *
     * [--limit=<limit>]
     * : Bu çalıştırmada işlenecek en fazla kayıt sayısı.
     * ---
     * default: 100
     * ---
     *
     * [--activity-id=<activity-id>]
     * : Yalnızca belirtilen aktiviteyi onarır.
     *
     * [--dry-run]
     * : Kayıtları değiştirmeden listeler.
     *
     * ## EXAMPLES
     *
     *     wp bp-api repair-video-thumbnails --limit=100
     *     wp bp-api repair-video-thumbnails --activity-id=123 --dry-run
     *
     * @when after_wp_load
     */
    public function repair_video_thumbnails( $args, $assoc_args ) {
        if ( ! function_exists( 'bp_activity_get_meta' ) ) {
            WP_CLI::error( 'BuddyPress aktivite fonksiyonları yüklenemedi.' );
        }

        $limit       = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 100;
        $activity_id = isset( $assoc_args['activity-id'] ) ? (int) $assoc_args['activity-id'] : 0;
        $dry_run     = ! empty( $assoc_args['dry-run'] );

        if ( ! $dry_run && ! bp_api_get_ffmpeg_binary() ) {
            WP_CLI::error( 'ffmpeg bulunamadı. BP_API_FFMPEG_PATH ile yolu tanımlayın.' );
        }

        if ( $activity_id ) {
            $activity_ids = bp_api_get_video_activities_needing_repair( 1, $activity_id );

            if ( empty( $activity_ids ) ) {
                WP_CLI::success( 'Onarılacak video aktivitesi yok.' );
                return;
            }

            $result = bp_api_repair_activity_video_thumbnail( $activity_id, $dry_run );

            if ( is_wp_error( $result ) ) {
                if ( ! $dry_run ) {
                    bp_api_record_video_thumbnail_repair_failure( $activity_id, $result->get_error_message() );
                }
                WP_CLI::error( sprintf( 'Aktivite %d: %s', $activity_id, $result->get_error_message() ) );
            }

            if ( ! $dry_run ) {
                bp_api_clear_video_thumbnail_repair_failure( $activity_id );
            }

            $action = $dry_run ? 'incelendi' : 'onarıldı';
            WP_CLI::success(
                sprintf(
                    'Aktivite %d %s. video=%d thumbnail=%d',
                    $result['activity_id'],
                    $action,
                    $result['media_id'],
                    $result['thumbnail_id']
                )
            );
            return;
        }

        $batch = bp_api_repair_video_thumbnail_batch( $limit, $dry_run );

        if ( empty( $batch['items'] ) ) {
            WP_CLI::success( 'Onarılacak video aktivitesi yok.' );
            return;
        }

        foreach ( $batch['items'] as $item ) {
            if ( $item['status'] === 'failed' ) {
                WP_CLI::warning( sprintf( 'Aktivite %d: %s', $item['activity_id'], $item['message'] ) );
                continue;
            }

            $action = $dry_run ? 'incelendi' : 'onarıldı';
            WP_CLI::log(
                sprintf(
                    'Aktivite %d %s. video=%d thumbnail=%d',
                    $item['activity_id'],
                    $action,
                    $item['media_id'],
                    $item['thumbnail_id']
                )
            );
        }

        if ( $dry_run ) {
            WP_CLI::success( sprintf( '%d kayıt listelendi, %d başarısız, toplam eksik: %d.', $batch['repaired'], $batch['failed'], $batch['remaining'] ) );
            return;
        }

        WP_CLI::success( sprintf( '%d video onarıldı, %d başarısız, kalan: %d.', $batch['repaired'], $batch['failed'], $batch['remaining'] ) );
    }
}

WP_CLI::add_command( 'bp-api', 'BP_API_CLI_Command' );
