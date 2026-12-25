<?php

add_action('rest_api_init', function () {
    register_rest_route('bp-api/v1', '/activity/', array(
        'methods' => 'POST',
        'callback' => 'custom_bp_activity_add',
        'permission_callback' => function () {
            return is_user_logged_in();
        }
    ));

    register_rest_route('bp-api/v1', '/activity/(?P<activity_id>\d+)/file-url/', array(
        'methods' => 'GET',
        'callback' => 'get_file_url',
        'permission_callback' => function () {
            return is_user_logged_in();
        }
    ));

    register_rest_route('bp-api/v1', '/activity/(?P<activity_id>\d+)/favorites/', array(
        'methods' => 'GET',
        'callback' => 'get_activity_favorites_count',
        'permission_callback' => function () {
            return is_user_logged_in();
        }
    ));

    register_rest_route('bp-api/v1', '/activity/(?P<activity_id>\d+)/favorited-users/', array(
        'methods' => 'GET',
        'callback' => 'get_favorited_users',
        'permission_callback' => function () {
            return is_user_logged_in();
        }
    ));

    register_rest_route('bp-api/v1', '/activity/(?P<activity_id>\d+)/comment-count/', array(
        'methods' => 'GET',
        'callback' => 'get_activity_comment_count',
        'permission_callback' => function () {
            return is_user_logged_in();
        }
    ));

    register_rest_route('bp-api/v1', '/activity/(?P<activity_id>\d+)/comments/', array(
        'methods' => 'GET',
        'callback' => 'get_activity_comments',
        'permission_callback' => function () {
            return is_user_logged_in();
        }
    ));

    register_rest_route('bp-api/v1', '/activity/bookmarks', array(
        'methods' => 'GET',
        'callback' => 'bp_api_get_bookmarked_activities',
        'permission_callback' => function () {
            return is_user_logged_in();
        },
        'args' => array(
            'page' => array(
                'default' => 1,
                'sanitize_callback' => 'absint',
            ),
            'per_page' => array(
                'default' => 20,
                'sanitize_callback' => 'absint',
            ),
        ),
    ));

    register_rest_route('bp-api/v1', '/activity/(?P<activity_id>\d+)/bookmark', array(
        array(
            'methods' => 'GET',
            'callback' => 'bp_api_get_activity_bookmark_status',
            'permission_callback' => function () {
                return is_user_logged_in();
            },
        ),
        array(
            'methods' => 'POST',
            'callback' => 'bp_api_add_activity_bookmark',
            'permission_callback' => function () {
                return is_user_logged_in();
            },
        ),
        array(
            'methods' => 'DELETE',
            'callback' => 'bp_api_remove_activity_bookmark',
            'permission_callback' => function () {
                return is_user_logged_in();
            },
        ),
    ));
});

function custom_bp_activity_add( $request ) {
    // Giriş yapmış kullanıcının ID'si
    $user_id = get_current_user_id();

    // İstekten gelen diğer veriler
    $content    = sanitize_text_field( $request['content'] );
    $media_id   = (int) sanitize_text_field( $request['file_id'] ); // Yüklenen dosyanın ID'si
    $media_type = sanitize_text_field( $request['file_type'] ); // 'photo', 'video', 'audio'

    $activity = '';
    if ($media_type == 'image') {
        $activity = 'activity_photo';
    } elseif ($media_type == 'video') {
        $activity = 'activity_video';
    } elseif ($media_type == 'audio') {
        $activity = 'activity_audio';
    }
    
    // 1. Aktiviteyi ekleme (bp_activity_add kullanarak)
    $activity_id = bp_activity_add( array(
        'user_id'   => $user_id,
        'action'    => '',
        'content'   => $content,
        'type'      => $activity,
        'component' => 'activity', // BuddyPress aktivite bileşeni
    ));

    if ( ! $activity_id ) {
        return new WP_Error( 'activity_add_failed', 'Aktivite eklenemedi.', array( 'status' => 500 ) );
    }

    // 2. Aktiviteye dosya bilgisi ekleme (bp_activity_add_meta kullanarak)
    $attachment_meta = array( $media_id => 1 );
    $media_data      = 0;

    if ( $media_type == 'video' ) {
        $video_data      = bp_api_get_video_attachment_meta( $media_id );
        $attachment_meta = array( $media_id => $video_data );
        $media_data      = serialize( $video_data );
    }

    bp_activity_add_meta( $activity_id, 'youzify_attachments', $attachment_meta );

    // 3. Yüklenen dosya bilgilerini wp_youzify_media tablosuna ekleme
    global $wpdb;
    $table_name = $wpdb->prefix . 'youzify_media'; // Tablo adı
    $insert_data = array(
        'user_id'   => $user_id,
        'media_id'  => $media_id,
        'item_id'   => $activity_id, // Aktivitenin ID'si
        'type'      => $media_type, // 'photo', 'video', 'audio'
        'component' => 'activity',
        'source'    => $activity,
        'time'      => new DateTime(),
        'privacy'   => 'public',
        'data'      => $media_data,
    );

    $wpdb->insert( $table_name, $insert_data );

    if ( ! $wpdb->insert_id ) {
        return new WP_Error( 'media_add_failed', 'Medya bilgisi eklenemedi.', array( 'status' => 500 ) );
    }

    // Başarılı yanıt
    return rest_ensure_response( array(
        'activity_id' => $activity_id,
        'media_id'    => $media_id,
        'status'      => 'success',
    ));
}


// Uç nokta için callback fonksiyonu
function get_file_url(WP_REST_Request $request) {
    global $wpdb;

    // Aktivite ID'yi al
    $activity_id = $request['activity_id'];

    // wp_youzify_media tablosundan media_id'yi al
    $media_id = $wpdb->get_var($wpdb->prepare(
        "SELECT media_id FROM wp_youzify_media WHERE item_id = %d",
        $activity_id
    ));

    // Eğer media_id yoksa hata döndür
    if (empty($media_id)) {
        return new WP_Error('no_media_found', 'No media found for this activity ID.', array('status' => 404));
    }

    // wp_posts tablosundan dosya bağlantısını al
    $file_link = $wpdb->get_var($wpdb->prepare(
        "SELECT guid FROM wp_posts WHERE ID = %d",
        $media_id
    ));

    // Eğer dosya bağlantısı yoksa hata döndür
    if (empty($file_link)) {
        return new WP_Error('no_file_found', 'No file found for this media ID.', array('status' => 404));
    }

    // Dosya bağlantısını döndür
    return new WP_REST_Response(array('file_link' => $file_link), 200);
}

// Aktivite beğeni (favori) sayısını dönen callback fonksiyonu
function get_activity_favorites_count(WP_REST_Request $request) {
    $activity_id = intval($request['activity_id']);
    
    if (!$activity_id) {
        return new WP_REST_Response(array('status' => 'invalid_activity_id'), 400);
    }
    
    // Favorited meta key kullanılarak beğeni sayısını bulma (örnek meta key: 'favorite_count')
    $favorite_count = bp_activity_get_meta($activity_id, 'favorite_count', true);

    // Beğeni sayısı yoksa 0 döndür
    if (!$favorite_count) {
        $favorite_count = 0;
    }

    // Sonuç JSON formatında döndürülür
    return new WP_REST_Response(array('activity_id' => $activity_id, 'favorites' => $favorite_count), 200);
}

// Favori eden kullanıcıların listesini dönen callback fonksiyonu
function get_favorited_users( WP_REST_Request $request ) {
    $activity_id = intval( $request['activity_id'] );

    if ( ! $activity_id ) {
        return new WP_REST_Response( array( 'status' => 'invalid_activity_id' ), 400 );
    }

    // PHP serialize: tam sayı i:123; veya string s:3:"123";
    $user_query = new WP_User_Query( array(
        'meta_query' => array(
            array(
                'key'     => 'bp_favorite_activities',
                'value'   => ':"' . $activity_id . '";|i:' . $activity_id . ';',
                'compare' => 'REGEXP',
            ),
        ),
        'fields' => array( 'ID', 'display_name', 'user_login' ),
    ) );

    $favorited_users_data = array();

    foreach ( $user_query->get_results() as $user ) {
        $favorites = get_user_meta( (int) $user->ID, 'bp_favorite_activities', true );

        if ( ! is_array( $favorites ) || ! in_array( $activity_id, array_map( 'intval', $favorites ), true ) ) {
            continue;
        }

        $favorited_users_data[] = array(
            'ID'           => (int) $user->ID,
            'username'     => $user->user_login,
            'display_name' => $user->display_name,
            'avatar_url'   => get_avatar_url( $user->ID ),
        );
    }

    return new WP_REST_Response(
        array(
            'activity_id'     => $activity_id,
            'favorited_users' => $favorited_users_data,
        ),
        200
    );
}

// Aktiviteye yapılan yorum sayısını dönen callback fonksiyonu
function get_activity_comment_count(WP_REST_Request $request) {
    global $wpdb;

    $activity_id = intval($request['activity_id']);
    
    if (!$activity_id) {
        return new WP_REST_Response(array('status' => 'invalid_activity_id'), 400);
    }

    // Veritabanı sorgusu ile aktiviteye yapılan yorumları say
    $comment_count = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(id) FROM {$wpdb->prefix}bp_activity WHERE item_id = %d AND type = 'activity_comment'",
        $activity_id
    ));

    // Sonuç JSON formatında döndürülür
    return new WP_REST_Response(array('activity_id' => $activity_id, 'count' => intval($comment_count)), 200);
}

// Aktiviteye yapılan yorumları dönen callback fonksiyonu
function get_activity_comments(WP_REST_Request $request) {
    global $wpdb;

    $activity_id = intval($request['activity_id']);
    
    if (!$activity_id) {
        return new WP_REST_Response(array('status' => 'invalid_activity_id'), 400);
    }

    // Aktiviteye yapılan yorumları al
    $comments = $wpdb->get_results($wpdb->prepare(
        "SELECT id, user_id, content, date_recorded FROM {$wpdb->prefix}bp_activity WHERE item_id = %d AND type = 'activity_comment' ORDER BY date_recorded ASC",
        $activity_id
    ));

    $comments_with_user_data = array();

    // Eğer yorum varsa user bilgilerini doldur
    if (!empty($comments)) {
        foreach ($comments as $comment) {
            $user_info = get_userdata($comment->user_id);
            if ($user_info) {
                $comments_with_user_data[] = array(
                    'id' => $comment->id,
                    'user_id' => $comment->user_id,
                    'user_name' => $user_info->user_login,
                    'display_name' => $user_info->display_name,
                    'avatar_url' => get_avatar_url($comment->user_id),
                    'comment' => $comment->content,
                    'date' => $comment->date_recorded
                );
            }
        }
    }

    // Yorumları JSON formatında döndür
    return new WP_REST_Response(array('activity_id' => $activity_id, 'comments' => $comments_with_user_data), 200);
}

function bp_api_activity_exists($activity_id) {
    $activity = bp_activity_get_specific(array(
        'activity_ids' => array($activity_id),
        'show_hidden' => true,
    ));

    return !empty($activity['activities'][0]);
}

function bp_api_user_bookmark_id($user_id, $activity_id) {
    global $wpdb;

    return $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}youzify_bookmarks WHERE user_id = %d AND item_id = %d AND item_type = %s LIMIT 1",
        $user_id,
        $activity_id,
        'activity'
    ));
}

function bp_api_bookmark_response($activity_id, $bookmarked) {
    return new WP_REST_Response(array(
        'activity_id' => (int) $activity_id,
        'bookmarked' => (bool) $bookmarked,
    ), 200);
}

// Giriş yapan kullanıcının aktiviteyi yer imine ekleyip eklemediğini döner
function bp_api_get_activity_bookmark_status(WP_REST_Request $request) {
    $activity_id = (int) $request['activity_id'];

    if (!bp_api_activity_exists($activity_id)) {
        return new WP_Error('activity_not_found', 'Aktivite bulunamadı.', array('status' => 404));
    }

    $bookmarked = (bool) bp_api_user_bookmark_id(get_current_user_id(), $activity_id);

    return bp_api_bookmark_response($activity_id, $bookmarked);
}

// Aktiviteyi yer imine ekler. Kayıt varsa yeniden eklemez.
function bp_api_add_activity_bookmark(WP_REST_Request $request) {
    global $wpdb;

    $activity_id = (int) $request['activity_id'];
    $user_id = get_current_user_id();

    if (!bp_api_activity_exists($activity_id)) {
        return new WP_Error('activity_not_found', 'Aktivite bulunamadı.', array('status' => 404));
    }

    if (bp_api_user_bookmark_id($user_id, $activity_id)) {
        return bp_api_bookmark_response($activity_id, true);
    }

    $inserted = $wpdb->insert(
        $wpdb->prefix . 'youzify_bookmarks',
        array(
            'user_id' => $user_id,
            'collection_id' => 0,
            'item_id' => $activity_id,
            'item_type' => 'activity',
            'time' => bp_core_current_time(),
        ),
        array('%d', '%d', '%d', '%s', '%s')
    );

    if (!$inserted) {
        return new WP_Error('bookmark_add_failed', 'Yer imi eklenemedi.', array('status' => 500));
    }

    return bp_api_bookmark_response($activity_id, true);
}

// Yer imini kaldırır. Youzify kaydı siler, durum kolonu tutmaz.
function bp_api_remove_activity_bookmark(WP_REST_Request $request) {
    global $wpdb;

    $activity_id = (int) $request['activity_id'];
    $user_id = get_current_user_id();

    if (!bp_api_activity_exists($activity_id)) {
        return new WP_Error('activity_not_found', 'Aktivite bulunamadı.', array('status' => 404));
    }

    $deleted = $wpdb->delete(
        $wpdb->prefix . 'youzify_bookmarks',
        array(
            'user_id' => $user_id,
            'item_id' => $activity_id,
            'item_type' => 'activity',
        ),
        array('%d', '%d', '%s')
    );

    if (false === $deleted) {
        return new WP_Error('bookmark_remove_failed', 'Yer imi kaldırılamadı.', array('status' => 500));
    }

    return bp_api_bookmark_response($activity_id, false);
}

// Giriş yapan kullanıcının yer imine eklediği aktiviteleri BuddyPress biçiminde döner
function bp_api_get_bookmarked_activities(WP_REST_Request $request) {
    global $wpdb;

    if (!class_exists('BP_REST_Activity_Endpoint')) {
        return new WP_Error('buddypress_unavailable', 'BuddyPress aktivite yanıtı hazırlanamadı.', array('status' => 500));
    }

    $user_id = get_current_user_id();
    $page = max(1, (int) $request->get_param('page'));
    $per_page = (int) $request->get_param('per_page');
    if ($per_page < 1) {
        $per_page = 20;
    }

    $offset = ($page - 1) * $per_page;
    $table = $wpdb->prefix . 'youzify_bookmarks';

    $total = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(id) FROM {$table} WHERE user_id = %d AND item_type = %s",
        $user_id,
        'activity'
    ));

    $activity_ids = array();
    if ($total > 0) {
        $activity_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT item_id FROM {$table} WHERE user_id = %d AND item_type = %s ORDER BY time DESC LIMIT %d OFFSET %d",
            $user_id,
            'activity',
            $per_page,
            $offset
        ));
    }

    $data = array();
    if (!empty($activity_ids)) {
        $activity_ids = array_map('intval', $activity_ids);
        $fetched = bp_activity_get(array(
            'in' => $activity_ids,
            'per_page' => count($activity_ids),
            'page' => 1,
            'display_comments' => 'threaded',
            'count_total' => false,
        ));

        $activities_by_id = array();
        if (!empty($fetched['activities'])) {
            foreach ($fetched['activities'] as $activity) {
                $activities_by_id[(int) $activity->id] = $activity;
            }
        }

        $controller = new BP_REST_Activity_Endpoint();
        $prepare_request = new WP_REST_Request('GET', '/buddypress/v1/activity');
        $prepare_request->set_param('context', 'view');

        foreach ($activity_ids as $activity_id) {
            if (empty($activities_by_id[$activity_id])) {
                continue;
            }

            $prepared = $controller->prepare_item_for_response($activities_by_id[$activity_id], $prepare_request);
            $data[] = $controller->prepare_response_for_collection($prepared);
        }
    }

    $response = new WP_REST_Response($data, 200);
    $response->header('X-WP-Total', $total);
    $response->header('X-WP-TotalPages', $per_page > 0 ? (int) ceil($total / $per_page) : 0);

    return $response;
}
