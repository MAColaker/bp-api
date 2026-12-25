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
     * default: 20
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
     *     wp bp-api repair-video-thumbnails --limit=20
     *     wp bp-api repair-video-thumbnails --activity-id=123 --dry-run
     *
     * @when after_wp_load
     */
    public function repair_video_thumbnails( $args, $assoc_args ) {
        if ( ! function_exists( 'bp_activity_get_meta' ) ) {
            WP_CLI::error( 'BuddyPress aktivite fonksiyonları yüklenemedi.' );
        }

        $limit       = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 20;
        $activity_id = isset( $assoc_args['activity-id'] ) ? (int) $assoc_args['activity-id'] : 0;
        $dry_run     = ! empty( $assoc_args['dry-run'] );

        if ( ! $dry_run && ! bp_api_get_ffmpeg_binary() ) {
            WP_CLI::error( 'ffmpeg bulunamadı. BP_API_FFMPEG_PATH ile yolu tanımlayın.' );
        }

        $activity_ids = bp_api_get_video_activities_needing_repair( $activity_id ? 1 : $limit, $activity_id );

        if ( empty( $activity_ids ) ) {
            WP_CLI::success( 'Onarılacak video aktivitesi yok.' );
            return;
        }

        $repaired = 0;
        $failed   = 0;

        foreach ( $activity_ids as $id ) {
            $result = bp_api_repair_activity_video_thumbnail( $id, $dry_run );

            if ( is_wp_error( $result ) ) {
                $failed++;
                WP_CLI::warning( sprintf( 'Aktivite %d: %s', $id, $result->get_error_message() ) );
                continue;
            }

            $repaired++;
            $action = $dry_run ? 'incelendi' : 'onarıldı';
            WP_CLI::log(
                sprintf(
                    'Aktivite %d %s. video=%d thumbnail=%d',
                    $result['activity_id'],
                    $action,
                    $result['media_id'],
                    $result['thumbnail_id']
                )
            );
        }

        $remaining = bp_api_count_video_activities_needing_repair();

        if ( $dry_run ) {
            WP_CLI::success( sprintf( '%d kayıt listelendi, %d başarısız, toplam eksik: %d.', $repaired, $failed, $remaining ) );
            return;
        }

        WP_CLI::success( sprintf( '%d video onarıldı, %d başarısız, kalan: %d.', $repaired, $failed, $remaining ) );
    }
}

WP_CLI::add_command( 'bp-api', 'BP_API_CLI_Command' );
