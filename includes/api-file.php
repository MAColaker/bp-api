<?php

require_once(ABSPATH . 'wp-admin/includes/file.php');
require_once(ABSPATH . 'wp-admin/includes/image.php');
require_once(ABSPATH . 'wp-admin/includes/media.php');

add_action('rest_api_init', function () {
    register_rest_route('bp-api/v1', '/file/upload', [
        'methods' => 'POST',
        'callback' => 'custom_file_upload',
        'permission_callback' => function () {
            return is_user_logged_in(); // Sadece giriş yapan kullanıcılar yükleyebilir
        }
    ]);
});

function custom_file_upload(WP_REST_Request $request) {
    if (empty($_FILES['file'])) {
        return new WP_REST_Response(['message' => 'Dosya yüklenmedi!'], 400);
    }

    $file = $_FILES['file'];
    
    // Dosya boyutunu kontrol et (örneğin 10 MB sınırı)
    $max_size = 1024 * 1024 * 1024; // 1 GB
    if ($file['size'] > $max_size) {
        return new WP_REST_Response(['message' => 'Dosya çok büyük!'], 413);
    }

    // Dosya adını temizle
    $file_name = sanitize_file_name($file['name']);

    // İzin verilen uzantıları, finfo tarafından raporlanabilecek MIME türleriyle eşleştir.
    $allowed_file_types = [
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'gif'  => ['image/gif'],
        'webp' => ['image/webp'],
        'bmp'  => ['image/bmp', 'image/x-ms-bmp'],
        'tif'  => ['image/tiff'],
        'tiff' => ['image/tiff'],
        'avif' => ['image/avif'],
        'mp3'  => ['audio/mpeg', 'audio/mp3'],
        'wav'  => ['audio/wav', 'audio/x-wav', 'audio/vnd.wave'],
        'ogg'  => ['audio/ogg', 'application/ogg'],
        'oga'  => ['audio/ogg', 'application/ogg'],
        'm4a'  => ['audio/mp4', 'audio/x-m4a'],
        'aac'  => ['audio/aac', 'audio/x-aac'],
        'flac' => ['audio/flac', 'audio/x-flac'],
        'wma'  => ['audio/x-ms-wma'],
        'mp4'  => ['video/mp4'],
        'm4v'  => ['video/x-m4v', 'video/mp4'],
        'mov'  => ['video/quicktime'],
        'webm' => ['video/webm'],
        'avi'  => ['video/x-msvideo', 'video/avi'],
        'mkv'  => ['video/x-matroska'],
        'mpg'  => ['video/mpeg'],
        'mpeg' => ['video/mpeg'],
        '3gp'  => ['video/3gpp'],
        'ogv'  => ['video/ogg', 'application/ogg'],
    ];

    // PHP tarafından tespit edilen MIME türünü al
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $real_mime_type = $finfo->file($file['tmp_name']);

    // Hem PHP tarafından bildirilen hem de gerçekteki MIME türünü kontrol et
    // Dosya uzantısının tespit edilen MIME türüyle eşleştiğini kontrol et.
    $file_ext = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
    if (
        !isset($allowed_file_types[$file_ext]) ||
        !in_array($real_mime_type, $allowed_file_types[$file_ext], true)
    ) {
        return new WP_REST_Response(['message' => 'Bu dosya uzantısına izin verilmiyor!'], 403);
    }

    // Kullanıcı ID'si ve dizin yolu
    $user_id = get_current_user_id();
    $year = date('Y');
    $month = date('m');
    $custom_dir = WP_CONTENT_DIR . "/uploads/bp-api/members/{$user_id}/{$year}/{$month}";

    // Dizin yoksa oluştur
    if (!wp_mkdir_p($custom_dir)) {
        return new WP_REST_Response(['message' => 'Yükleme dizini oluşturulamadı!'], 500);
    }

    // Aynı ada sahip dosya varsa benzersiz bir isim ver
    $file_path = $custom_dir . '/' . wp_unique_filename($custom_dir, $file_name);

    // Dosyayı taşı
    if (!move_uploaded_file($file['tmp_name'], $file_path)) {
        return new WP_REST_Response(['message' => 'Dosya taşınırken hata oluştu!'], 500);
    }

    // Dosya URL'si
    $file_url = content_url(str_replace(WP_CONTENT_DIR, '', $file_path));

    // Dosyayı wp_posts tablosuna ekle
    $post_data = [
        'post_title'   => $file_name,
        'post_status'  => 'inherit',
        'post_type'    => 'attachment',
        'post_mime_type' => $real_mime_type,
        'guid'         => $file_url
    ];

    $post_id = wp_insert_post($post_data);

    if (is_wp_error($post_id)) {
        return new WP_REST_Response(['message' => 'Dosya veritabanına eklenemedi!'], 500);
    }

    // Medya dosyası için gerekli meta verileri oluştur
    $attachment_metadata = wp_generate_attachment_metadata($post_id, $file_path);
    wp_update_attachment_metadata($post_id, $attachment_metadata);

    // Özel meta veriler
    update_post_meta($post_id, '_wp_attached_file', "bp-api/members/{$user_id}/{$year}/{$month}/" . basename($file_path));
    update_post_meta($post_id, '_bp_hidden_file', true);

    $response = [
        'message' => 'Dosya başarıyla yüklendi!',
        'url'     => $file_url,
        'id'      => $post_id
    ];

    if ( strpos( $real_mime_type, 'video/' ) === 0 ) {
        $thumbnail_id = bp_api_ensure_video_thumbnail( $post_id );
        if ( $thumbnail_id ) {
            $response['thumbnail_id']  = $thumbnail_id;
            $response['thumbnail_url'] = wp_get_attachment_url( $thumbnail_id );
        }
    }

    return new WP_REST_Response( $response, 200 );
}

// Ortam Kütüphanesi'nde _bp_hidden_file meta verisine göre filtrele
add_action('pre_get_posts', 'hide_bp_hidden_files_from_media_library');

function hide_bp_hidden_files_from_media_library($query) {
    if (is_admin() && $query->get('post_type') === 'attachment') {
        $query->set('meta_query', [
            [
                'key'     => '_bp_hidden_file',
                'compare' => 'NOT EXISTS', // Eğer bu meta anahtarı varsa dosyayı gösterme
            ]
        ]);
    }
}