<?php
/**
 * Plugin Name: VayuTech Inquiries
 * Description: Saves contact inquiries and emails the VayuTech team.
 */
defined( 'ABSPATH' ) || exit;

add_action( 'init', static function () {
    register_post_type( 'vts_inquiry', array(
        'label' => 'Inquiries', 'public' => false, 'show_ui' => false,
        'show_in_rest' => false, 'rewrite' => false, 'query_var' => false,
        'supports' => array(), 'map_meta_cap' => false,
        'capabilities' => array(
            'edit_post' => 'manage_options', 'read_post' => 'manage_options',
            'delete_post' => 'manage_options', 'edit_posts' => 'manage_options',
            'edit_others_posts' => 'manage_options', 'publish_posts' => 'manage_options',
            'read_private_posts' => 'manage_options', 'delete_posts' => 'manage_options',
            'create_posts' => 'do_not_allow',
        ),
    ) );
} );

add_action( 'wp_enqueue_scripts', static function () {
    $file = __DIR__ . '/vayutech-inquiries/contact-form.js';
    wp_enqueue_script( 'vts-inquiries', wp_make_link_relative( plugins_url( 'vayutech-inquiries/contact-form.js', __FILE__ ) ), array(), filemtime( $file ), true );
    wp_localize_script( 'vts-inquiries', 'vtsInquiries', array(
        'url' => wp_make_link_relative( admin_url( 'admin-ajax.php' ) ),
        'nonce' => wp_create_nonce( 'vts_submit_inquiry' ),
    ) );
}, 100 );

add_filter( 'script_loader_src', static function ( $src, $handle ) {
    return $handle === 'vts-inquiries' ? wp_make_link_relative( $src ) : $src;
}, 100, 2 );

// Replace both ways the theme can enqueue its original submission script.
add_action( 'wp_footer', static function () {
    wp_dequeue_script( 'hostinger-contact-form-block' );
    wp_dequeue_script( 'hostinger-ai-theme-contact-form-block-view-script' );
}, 1 );

function vts_inquiry_submit() {
    if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' ) {
        wp_send_json_error( array( 'message' => 'Please submit the contact form.' ), 405 );
    }
    $value = static function ( $key ) {
        return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : '';
    };
    $nonce = $value( 'nonce' );
    if ( ! wp_verify_nonce( $nonce, 'vts_submit_inquiry' ) && ! wp_verify_nonce( $nonce, 'submit_contactform' ) ) {
        wp_send_json_error( array( 'message' => 'This form has expired. Refresh the page and try again.' ), 403 );
    }
    if ( $value( 'website' ) !== '' ) {
        wp_send_json_error( array( 'message' => 'Unable to submit this inquiry.' ), 400 );
    }
    $name = sanitize_text_field( $value( 'name' ) );
    $email = trim( $value( 'email' ) );
    $message = sanitize_textarea_field( $value( 'message' ) );
    if ( $name === '' || strlen( $name ) > 200 || ! is_email( $email ) || strlen( $email ) > 254 || $message === '' || strlen( $message ) > 10000 ) {
        wp_send_json_error( array( 'message' => 'Enter your name, a valid email, and a message of up to 10,000 characters.' ), 400 );
    }
    if ( $value( 'privacy_policy' ) !== 'on' ) {
        wp_send_json_error( array( 'message' => 'Please agree to the privacy policy.' ), 400 );
    }
    $request = $value( 'request_id' );
    if ( ! preg_match( '/^[a-zA-Z0-9-]{16,80}$/', $request ) ) {
        $request = wp_generate_uuid4();
    }
    $fingerprint = hash_hmac( 'sha256', $request . '|' . $email . '|' . $name . '|' . $message, wp_salt( 'nonce' ) );
    $existing = get_posts( array( 'post_type' => 'vts_inquiry', 'post_status' => 'private', 'numberposts' => 1, 'fields' => 'ids', 'meta_key' => '_vts_request', 'meta_value' => $fingerprint ) );
    if ( $existing ) {
        wp_send_json_success( array( 'message' => 'Thank you. Your inquiry has been received.' ) );
    }
    // Store only a salted hash for the short-lived rate limit, not the visitor IP.
    $rate_key = 'vts_rate_' . hash_hmac( 'sha256', $_SERVER['REMOTE_ADDR'] ?? 'unknown', wp_salt( 'auth' ) );
    $attempts = (int) get_transient( $rate_key );
    if ( $attempts >= 5 ) {
        wp_send_json_error( array( 'message' => 'Too many submissions. Please try again in 10 minutes.' ), 429 );
    }
    set_transient( $rate_key, $attempts + 1, 10 * MINUTE_IN_SECONDS );
    $id = wp_insert_post( wp_slash( array(
        'post_type' => 'vts_inquiry', 'post_status' => 'private',
        'post_title' => $name, 'post_content' => $message,
        'meta_input' => array( '_vts_email' => $email, '_vts_mail' => 'pending', '_vts_consent' => 'yes', '_vts_request' => $fingerprint ),
    ) ), true );
    if ( is_wp_error( $id ) || ! $id ) {
        wp_send_json_error( array( 'message' => 'Your inquiry could not be saved. Please try again.' ), 500 );
    }
    $body = "New VayuTech inquiry #{$id}\n\nName: {$name}\nEmail: {$email}\n\nMessage:\n{$message}\n\nReceived: " . current_time( 'mysql' ) . "\nPrivacy consent: Yes\n";
    try {
        $sent = wp_mail( 'info@vayutechsolutions.net', 'New website inquiry #' . $id, $body, array(
            'Content-Type: text/plain; charset=UTF-8',
            'Reply-To: ' . sanitize_email( $email ),
        ) );
    } catch ( Throwable $error ) {
        $sent = false;
    }
    update_post_meta( $id, '_vts_mail', $sent ? 'accepted' : 'failed' );
    // Receiving the inquiry succeeds even when the mail transport is unavailable.
    wp_send_json_success( array( 'message' => 'Thank you. Your inquiry has been received. Our team will get back to you.' ) );
}
add_action( 'wp_ajax_vts_submit_inquiry', 'vts_inquiry_submit' );
add_action( 'wp_ajax_nopriv_vts_submit_inquiry', 'vts_inquiry_submit' );
// Also handle already-open pages using the old form script without double emails.
add_action( 'wp_ajax_submit_contactform', 'vts_inquiry_submit', 0 );
add_action( 'wp_ajax_nopriv_submit_contactform', 'vts_inquiry_submit', 0 );

add_action( 'admin_menu', static function () {
    add_menu_page( 'Inquiries', 'Inquiries', 'manage_options', 'vts-inquiries', 'vts_inquiries_admin', 'dashicons-email-alt', 26 );
} );

function vts_inquiries_mail_label( $id ) {
    $status = get_post_meta( $id, '_vts_mail', true );
    return array( 'accepted' => 'Accepted by mail system', 'failed' => 'Failed — check mail configuration', 'pending' => 'Pending / interrupted' )[ $status ] ?? 'Unknown';
}

function vts_inquiries_admin() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( 'You are not allowed to view inquiries.', '', array( 'response' => 403 ) );
    }
    $base = admin_url( 'admin.php?page=vts-inquiries' );
    $id = isset( $_GET['inquiry'] ) ? absint( $_GET['inquiry'] ) : 0;
    echo '<div class="wrap"><h1>Inquiries</h1>';
    if ( $id ) {
        $inquiry = get_post( $id );
        if ( ! $inquiry || $inquiry->post_type !== 'vts_inquiry' || $inquiry->post_status !== 'private' ) {
            echo '<p>Inquiry not found.</p></div>';
            return;
        }
        echo '<p><a href="' . esc_url( $base ) . '">&larr; All inquiries</a></p><table class="widefat striped"><tbody>';
        $fields = array(
            'Name' => $inquiry->post_title,
            'Email' => get_post_meta( $id, '_vts_email', true ),
            'Received' => get_the_date( 'Y-m-d H:i:s', $inquiry ) . ' (' . wp_timezone_string() . ')',
            'Email notification' => vts_inquiries_mail_label( $id ),
            'Recipient' => 'info@vayutechsolutions.net',
            'Privacy consent' => get_post_meta( $id, '_vts_consent', true ),
        );
        foreach ( $fields as $label => $text ) {
            echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $text ) . '</td></tr>';
        }
        echo '</tbody></table><h2>Message</h2><div style="white-space:pre-wrap;overflow-wrap:anywhere;background:#fff;padding:20px;border:1px solid #c3c4c7">' . esc_html( $inquiry->post_content ) . '</div></div>';
        return;
    }
    $page = max( 1, absint( $_GET['paged'] ?? 1 ) );
    $query = new WP_Query( array( 'post_type' => 'vts_inquiry', 'post_status' => 'private', 'posts_per_page' => 20, 'paged' => $page, 'orderby' => 'ID', 'order' => 'DESC' ) );
    echo '<p>Notifications go to <strong>info@vayutechsolutions.net</strong>. Every accepted inquiry is saved here, including when email fails. Mail acceptance does not confirm inbox delivery.</p>';
    echo '<table class="widefat striped"><thead><tr><th>Name</th><th>Email</th><th>Message</th><th>Received</th><th>Email notification</th></tr></thead><tbody>';
    foreach ( $query->posts as $inquiry ) {
        echo '<tr><td><a href="' . esc_url( add_query_arg( 'inquiry', $inquiry->ID, $base ) ) . '">' . esc_html( $inquiry->post_title ) . '</a></td><td>' . esc_html( get_post_meta( $inquiry->ID, '_vts_email', true ) ) . '</td><td>' . esc_html( wp_trim_words( $inquiry->post_content, 16 ) ) . '</td><td>' . esc_html( get_the_date( 'Y-m-d H:i', $inquiry ) ) . '</td><td>' . esc_html( vts_inquiries_mail_label( $inquiry->ID ) ) . '</td></tr>';
    }
    if ( ! $query->posts ) {
        echo '<tr><td colspan="5">No inquiries yet.</td></tr>';
    }
    echo '</tbody></table>';
    echo wp_kses_post( paginate_links( array( 'base' => add_query_arg( 'paged', '%#%', $base ), 'format' => '', 'current' => $page, 'total' => $query->max_num_pages ) ) );
    echo '</div>';
}
