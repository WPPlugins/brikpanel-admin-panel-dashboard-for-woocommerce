<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function brik82ad_pro_wc_settings_init() {
    add_action( 'admin_footer', 'brik82ad_render_loading_indicator' );
    add_action( 'admin_footer', 'brik82ad_render_store_info' );
    add_action( 'admin_footer', 'brik82ad_render_user_info' );
}

function brik82ad_render_loading_indicator() {
    echo '<div class="brik82ad-loading-container">';
    echo '    <div class="brik82ad-loader"></div>';
    echo '</div>';
}

function brik82ad_render_store_info() {
    $store_name = esc_html(get_bloginfo('name')); // Mağaza adı kaçış yapıldı
    $url = esc_html(get_bloginfo('url')); // URL kaçış yapıldı
    $url = str_replace(parse_url($url, PHP_URL_SCHEME) . '://', '', $url);
    $url = esc_html($url); // Str_replace sonrası tekrar kaçış yapıldı

    $icon_url = esc_url(get_site_icon_url()); // Güvenli URL oluşturuldu
    $img = $icon_url ? '<img src="' . $icon_url . '" height="30" width="30" alt="Site Icon">' : '';

    echo '<div id="brik82ad-store-info">';
    echo     wp_kses_post( $img );
    echo '    <div>';
    echo '        <h3>' . wp_kses_post($store_name) . '</h3>';
    echo '        <div>' . wp_kses_post($url) . '</div>';
    echo '    </div>';
    echo '</div>';
}


function brik82ad_render_user_info() {
    $wp_user = wp_get_current_user();
    $avatar_url = esc_url(get_avatar_url($wp_user)); // Avatar URL güvenli hale getirildi
    $edit_profile_url = esc_url(get_edit_profile_url()); // Profil düzenleme URL güvenli hale getirildi

    // Kullanıcı adı oluşturma (boş değilse ad + soyadı göster)
    $name = !empty($wp_user->first_name) || !empty($wp_user->last_name) 
        ? trim($wp_user->first_name . ' ' . $wp_user->last_name) 
        : $wp_user->user_login;
    $name = esc_html($name); // XSS koruması için kaçış yapıldı

    // E-posta adresini güvenli hale getir
    $email = esc_html($wp_user->user_email);

    // Avatar etiketi (escape gerektirmez, çünkü `esc_url()` ile kaçış yapıldı)
    $img = $avatar_url ? '<img src="' . $avatar_url . '" height="30" width="30" alt="User Avatar">' : '';

    echo '<div id="brik82ad-user-info">';
    echo '    <a href="' . wp_kses_post($edit_profile_url) . '">';
    echo          wp_kses_post($img);
    echo '        <div>';
    echo '            <div class="brik82ad-user-info-name">' . wp_kses_post($name) . '</div>';
    echo '            ' . wp_kses_post($email);
    echo '        </div>';
    echo '    </a>';
    echo '</div>';
}

add_action( 'admin_enqueue_scripts', 'brik82ad_pro_wc_settings_init' );
