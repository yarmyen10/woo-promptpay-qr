<?php
/**
 * Plugin Name: JaiPay
 * Description: QR payment + slip verification for WooCommerce — รองรับ PromptPay และ K-Shop (Thai QR) พร้อมตรวจสลิปอัตโนมัติผ่าน SlipOK
 * Version:     1.1.0
 * Text Domain: jaipay
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'JAIPAY_DIR',     plugin_dir_path( __FILE__ ) );
define( 'JAIPAY_URL',     plugin_dir_url( __FILE__ ) );
define( 'JAIPAY_VERSION', '1.1.0' );

// Autoload classes
spl_autoload_register( function( $class ) {
    $map = [
        // ระดับปลั๊กอิน
        'JaiPay_Settings'         => 'inc/class-settings.php',
        'JaiPay_Assets'           => 'inc/class-assets.php',
        'JaiPay_Shortcode'        => 'inc/class-shortcode.php',
        'JaiPay_Ajax'             => 'inc/class-ajax.php',
        'JaiPay_REST_API'         => 'inc/class-rest-api.php',
        'JaiPay_Gateway'          => 'inc/class-gateway.php',
        'JaiPay_Slip_Verify'      => 'inc/class-slip-verify.php',
        // ระดับ provider — ชื่อคงไว้ตามผู้ให้บริการที่รองรับ
        'PromptPay_QR_Generator'  => 'inc/class-qr-generator.php',
        'KShop_QR_Generator'      => 'inc/class-kshop-qr-generator.php',
    ];
    if ( isset( $map[ $class ] ) ) {
        require_once JAIPAY_DIR . $map[ $class ];
    }
});

// Declare HPOS (custom_order_tables) compatibility — slip meta is stored via $order->update_meta_data()
add_action( 'before_woocommerce_init', function() {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables', __FILE__, true
        );
    }
});

// Boot plugin
add_action( 'plugins_loaded', [ 'JaiPay_Plugin', 'init' ] );

/**
 * Main Plugin Bootstrap
 */
final class JaiPay_Plugin {

    private static ?self $instance = null;

    /**
     * Gateway id — ห้ามเปลี่ยน ค่านี้ถูกบันทึกเป็น _payment_method ของทุกออเดอร์ที่เคยสั่ง
     * และ WooCommerce ใช้ตั้งชื่อ option 'woocommerce_promptpay_qr_settings' จากค่านี้
     * เปลี่ยนแล้วออเดอร์เก่าจะไม่รู้ว่าจ่ายด้วยวิธีไหน และตั้งค่าที่บันทึกไว้จะหาย
     */
    public const GATEWAY_ID = 'promptpay_qr';

    public static function init(): void {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
    }

    private function __construct() {
        JaiPay_Settings::register();
        JaiPay_Assets::register();
        JaiPay_Shortcode::register();
        JaiPay_Ajax::register();
        JaiPay_REST_API::register();
        self::register_gateway();
    }

    /**
     * ลงทะเบียน Payment Gateway กับ WooCommerce
     */
    private static function register_gateway(): void {
        if ( ! class_exists( 'WC_Payment_Gateway' ) ) return;

        add_filter( 'woocommerce_payment_gateways', function( $gateways ) {
            $gateways[] = 'JaiPay_Gateway';
            return $gateways;
        });
    }
}

/**
 * สร้าง QR สำหรับยอดเงินที่ระบุ — จุดเดียวที่ผู้ใช้ปลั๊กอินควรเรียก
 *
 * คืน [ 'mode' => 'phone'|'biller', 'target' => เบอร์/biller id, 'url' => URL รูป QR ]
 * mode กับ target ที่คืนมาคือค่าที่**ใช้จริง** ซึ่งอาจต่างจากที่ขอมาถ้าตั้งค่าไม่ครบ
 * เอาไปแสดงผลได้เลยโดยไม่ต้องคำนวณซ้ำ
 *
 * ธีมหรือปลั๊กอินอื่นไม่ต้องรู้ว่ามี provider กี่ตัว เลือกยังไง หรือเก็บค่าไว้ใน option ไหน
 * เพิ่ม provider ตัวใหม่แก้ที่ฟังก์ชันนี้ที่เดียว ผู้เรียกไม่ต้องแก้
 *
 * @param float $amount ยอดเงิน (บาท)
 * @param array $ctx    mode   — 'phone' | 'biller' ปล่อยว่างให้อ่านจาก setting
 *                      target — เบอร์หรือ biller id ปล่อยว่างให้อ่านจาก setting
 *                      order_id — ใช้เป็น reference ของ K-Shop QR
 *
 * ส่ง mode/target ที่ snapshot ไว้กับออเดอร์เข้ามาได้ เพื่อให้ QR ของออเดอร์เก่า
 * ยังตรงกับตอนที่ลูกค้าสั่ง แม้ร้านจะเปลี่ยน setting ไปแล้ว
 */
function jaipay_qr( float $amount, array $ctx = [] ): array {
    [ 'mode' => $mode, 'target' => $target ] = jaipay_resolve( $ctx );

    if ( $mode === 'biller' ) {
        return [
            'mode'   => 'biller',
            'target' => $target,
            'url'    => KShop_QR_Generator::generate( $target, $amount, (string) ( $ctx['order_id'] ?? '' ) ),
        ];
    }

    return [
        'mode'   => 'phone',
        'target' => $target,
        'url'    => PromptPay_QR_Generator::generate( $target, $amount ),
    ];
}

/**
 * ตัดสินว่าจะรับเงินด้วยช่องทางไหน โดยยังไม่สร้าง QR
 *
 * แยกจาก jaipay_qr() เพราะตอนสร้างออเดอร์ต้อง snapshot ช่องทางไว้กับออเดอร์
 * ซึ่งยังไม่ต้องใช้รูป QR — และการ snapshot ต้องได้ผลตรงกับตอนที่ render จริง
 *
 * @param array $ctx mode / target ที่อยากบังคับ ปล่อยว่างให้อ่านจาก setting
 * @return array{mode: string, target: string}
 */
function jaipay_resolve( array $ctx = [] ): array {
    $mode   = (string) ( $ctx['mode']   ?? '' );
    $target = (string) ( $ctx['target'] ?? '' );

    if ( $mode === '' ) {
        $mode = (string) get_option( 'promptpay_qr_mode', 'phone' );
    }

    if ( $target === '' ) {
        $target = $mode === 'biller'
            ? (string) get_option( 'promptpay_biller_id', '' )
            : jaipay_default_phone();
    }

    // เลือกโหมด K-Shop ไว้แต่ร้านยังไม่ได้วาง payload — ถอยไป PromptPay
    // ดีกว่าปล่อยให้ลูกค้าเจอ QR ที่สแกนไม่ได้
    if ( $mode === 'biller' && ! KShop_QR_Generator::is_configured() ) {
        $mode   = 'phone';
        $target = '';
    }

    if ( $target === '' ) {
        $mode   = 'phone';
        $target = jaipay_default_phone();
    }

    return [ 'mode' => $mode, 'target' => $target ];
}

/**
 * เอาแค่ URL รูป QR — ทางลัดของ jaipay_qr() สำหรับคนที่ไม่ต้องรู้ว่าใช้ provider ไหน
 */
function jaipay_qr_url( float $amount, array $ctx = [] ): string {
    return jaipay_qr( $amount, $ctx )['url'];
}

/**
 * เบอร์ PromptPay ที่ตั้งไว้ — ค่าใน gateway settings มาก่อน option ทั่วไป
 */
function jaipay_default_phone(): string {
    $gateway = ( function_exists( 'WC' ) && WC()->payment_gateways )
        ? ( WC()->payment_gateways->payment_gateways()[ JaiPay_Plugin::GATEWAY_ID ] ?? null )
        : null;

    return $gateway ? (string) $gateway->phone : (string) get_option( 'promptpay_phone', '' );
}
