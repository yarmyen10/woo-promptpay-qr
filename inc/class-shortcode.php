<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Class JaiPay_Shortcode
 * ลงทะเบียนและ render [jaipay_qr]
 */
class JaiPay_Shortcode {

    /** tag หลัก */
    private const TAG = 'jaipay_qr';

    /** tag เดิมก่อนเปลี่ยนชื่อปลั๊กอิน — ยังใช้ได้ ห้ามลบ อาจมีหน้าที่วางไว้แล้ว */
    private const TAG_LEGACY = 'promptpay_qr';

    public static function register(): void {
        add_shortcode( self::TAG,        [ self::class, 'render' ] );
        add_shortcode( self::TAG_LEGACY, [ self::class, 'render' ] );
    }

    /**
     * Render shortcode
     * [jaipay_qr]
     * [jaipay_qr phone="0812345678" amount="500"]
     */
    public static function render( array $atts ): string {
        $atts = shortcode_atts([
            'phone'  => '',
            'amount' => '',
        ], $atts, self::TAG );

        // ดึงยอดจาก WooCommerce Cart ถ้าไม่ได้ระบุ
        if ( $atts['amount'] === '' && function_exists( 'WC' ) && WC()->cart ) {
            $atts['amount'] = WC()->cart->get_total( 'edit' );
        }

        $amount = (float) $atts['amount'];
        $forced = sanitize_text_field( $atts['phone'] );

        // ระบุ phone มาเอง = บังคับใช้ PromptPay ตามที่เขียนไว้ใน shortcode
        // ไม่ระบุ = ให้ปลั๊กอินเลือก provider ตาม setting
        $qr = $forced !== ''
            ? jaipay_qr( $amount, [ 'mode' => 'phone', 'target' => $forced ] )
            : jaipay_qr( $amount );

        $qr_url = $qr['url'];

        // เทมเพลตโชว์บรรทัด "โอนมาที่ <เบอร์>" ซึ่งมีความหมายแค่กับ PromptPay
        // โหมด K-Shop ผู้รับเงินอยู่ใน QR ไม่มีเบอร์จะโชว์ ปล่อยว่างให้เทมเพลตซ่อนบรรทัดนั้น
        $phone = $qr['mode'] === 'phone' ? $qr['target'] : '';

        if ( $qr_url === '' ) {
            return '<p class="pp-error">⚠️ กรุณาตั้งค่าช่องทางรับเงินใน Settings → JaiPay</p>';
        }

        $order_id = self::get_pending_order_id();
        $nonce    = wp_create_nonce( 'promptpay_upload_slip' );
        $ajax_url = admin_url( 'admin-ajax.php' );

        ob_start();
        include JAIPAY_DIR . 'inc/templates/payment-form.php';
        return ob_get_clean();
    }

    /**
     * ดึง Order ID ที่รอชำระจาก WooCommerce Session
     */
    private static function get_pending_order_id(): int {
        if ( function_exists( 'WC' ) && WC()->session ) {
            return (int) WC()->session->get( 'order_awaiting_payment', 0 );
        }
        return 0;
    }
}
