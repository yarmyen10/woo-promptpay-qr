<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Class JaiPay_Assets
 * Enqueue CSS และ JS
 */
class JaiPay_Assets {

    public static function register(): void {
        add_action( 'wp_enqueue_scripts', [ self::class, 'enqueue' ] );
    }

    public static function enqueue(): void {
        wp_enqueue_style(
            'jaipay',
            JAIPAY_URL . 'assets/css/jaipay.css',
            [],
            JAIPAY_VERSION
        );

        wp_enqueue_script(
            'jaipay',
            JAIPAY_URL . 'assets/js/jaipay.js',
            [ 'jquery' ],
            JAIPAY_VERSION,
            true // load in footer
        );

        // ส่ง ajax_url เข้า JS
        wp_localize_script( 'jaipay', 'JaiPayData', [
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
        ]);
    }
}
