<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Class JaiPay_Gateway
 * ลงทะเบียน PromptPay QR เป็น Payment Method ใน WooCommerce
 * ปรากฏใน WooCommerce → Settings → Payments
 */
class JaiPay_Gateway extends WC_Payment_Gateway {

    public string $phone            = '';
    public string $slipok_key       = '';
    public string $slipok_endpoint  = '';

    public function __construct() {
        // ห้ามเปลี่ยน id — ถูกบันทึกเป็น _payment_method ของทุกออเดอร์ที่เคยสั่ง
        // และ WooCommerce ใช้ตั้งชื่อ option 'woocommerce_promptpay_qr_settings' จากค่านี้
        $this->id                 = JaiPay_Plugin::GATEWAY_ID;
        $this->icon               = '';
        $this->has_fields         = true;
        $this->method_title       = 'JaiPay';
        $this->method_description = 'ชำระเงินผ่าน QR Code (PromptPay / K-Shop) พร้อมแนบสลิปยืนยันอัตโนมัติ';

        $this->init_form_fields();
        $this->init_settings();

        $this->title       = $this->get_option( 'title' );
        $this->description = $this->get_option( 'description' );
        $this->phone            = $this->get_option( 'phone' );
        $this->slipok_key       = $this->get_option( 'slipok_key' );
        $this->slipok_endpoint  = $this->get_option( 'slipok_endpoint' );

        // Hook บันทึกจาก WooCommerce Admin
        add_action(
            'woocommerce_update_options_payment_gateways_' . $this->id,
            [ $this, 'process_admin_options' ]
        );

        // Hook หลัง WooCommerce Save → Sync ไป Custom Option
        add_action(
            'woocommerce_update_options_payment_gateways_' . $this->id,
            [ $this, 'sync_to_custom_options' ]
        );
    }

    /**
     * Sync ค่าจาก WooCommerce → Custom Options
     */
    public function sync_to_custom_options(): void {
        update_option( 'promptpay_phone',             $this->get_option('phone') );
        update_option( 'promptpay_slipok_key',        $this->get_option('slipok_key') );
        update_option( 'promptpay_slipok_endpoint',   $this->get_option('slipok_endpoint') );
    }

    public function get_title(): string {
        $icon = '<img src="' . plugin_dir_url(dirname( __FILE__ )) . 'assets/imgs/prompt-pay-logo.jpg"
            style="width:80px; height:auto; vertical-align:middle; margin-right:6px;" />';

        return $icon . $this->title;  // ใช้ $this->title แทน hardcode
    }

    public function get_icon(): string {
        return '';
    }

    // public function custom_icon( string $icon, string $gateway_id ): string {
    //     if ( $gateway_id !== $this->id ) return $icon;

    //     return '<img src="https://upload.wikimedia.org/wikipedia/commons/c/c5/PromptPay-logo.png"
    //                 alt="PromptPay"
    //                 width="80"
    //                 height="auto"
    //                 style="vertical-align:middle;" />';
    // }

    /**
     * ฟิลด์ตั้งค่าใน WooCommerce → Settings → Payments → PromptPay QR
     */
    public function init_form_fields(): void {
        $this->form_fields = [
            'enabled' => [
                'title'   => 'เปิดใช้งาน',
                'type'    => 'checkbox',
                'label'   => 'เปิดใช้ JaiPay',
                'default' => 'yes',
            ],
            'title' => [
                'title'       => 'ชื่อที่แสดงในหน้า Checkout',
                'type'        => 'text',
                'default'     => 'ชำระผ่าน QR Code',
                'description' => 'ชื่อที่ลูกค้าเห็นตอนเลือกวิธีชำระเงิน',
                'desc_tip'    => true,
            ],
            'description' => [
                'title'   => 'คำอธิบาย',
                'type'    => 'textarea',
                'default' => 'สแกน QR Code แล้วแนบสลิปเพื่อยืนยันการชำระเงิน',
            ],
            'phone' => [
                'title'       => 'เบอร์ PromptPay',
                'type'        => 'text',
                'placeholder' => '0812345678',
                'description' => 'เบอร์โทรที่ผูกกับบัญชี PromptPay',
                'desc_tip'    => true,
            ],
            'slipok_key' => [
                'title'       => 'SlipOK API Key',
                'type'        => 'text',
                'description' => 'รับได้ฟรีที่ <a href="https://slipok.com" target="_blank">slipok.com</a> (100 ครั้ง/เดือน) — ถ้าว่างจะรอ Admin อนุมัติแทน',
            ],
            'slipok_endpoint' => [
                'title'       => 'SlipOK API Endpoint',
                'type'        => 'text',
                'placeholder' => 'https://api.slipok.com/api/line/apikey/',
                'description' => 'URL ของ SlipOK API — เว้นว่างเพื่อใช้ค่าเริ่มต้น',
                'desc_tip'    => true,
            ],
        ];
    }

    /**
     * แสดง QR Code + Form Upload สลิป ในหน้า Checkout
     */
    public function payment_fields(): void {
        if ( $this->description ) {
            echo '<p>' . esc_html( $this->description ) . '</p>';
        }

        $amount   = (float) WC()->cart->get_total( 'edit' );
        $phone    = $this->phone;
        $order_id = (int) ( WC()->session ? WC()->session->get( 'order_awaiting_payment', 0 ) : 0 );
        $qr_url   = PromptPay_QR_Generator::generate( $phone, $amount );
        $nonce    = wp_create_nonce( 'promptpay_upload_slip' );
        $ajax_url = admin_url( 'admin-ajax.php' );

        // include JAIPAY_DIR . 'inc/templates/payment-form.php';
    }

    /**
     * Process payment เมื่อลูกค้ากด "Place Order"
     * — สลิปจะถูกตรวจผ่าน AJAX ก่อนกด Place Order อยู่แล้ว
     * — ตรงนี้เป็น fallback กรณีที่ยังไม่ได้ตรวจ
     */
    public function process_payment( $order_id ): array {
        $order = wc_get_order( $order_id );

        // ถ้าสลิปผ่านแล้ว (AJAX set status ไว้แล้ว) → redirect ไป thank you
        if ( in_array( $order->get_status(), [ 'processing', 'completed' ], true ) ) {
            return [
                'result'   => 'success',
                'redirect' => $this->get_return_url( $order ),
            ];
        }

        // ถ้ายังไม่ได้ตรวจ → ตรวจ slip ที่แนบมากับ $_FILES
        $slip_tmp = $_FILES['slip']['tmp_name'] ?? '';

        if ( $slip_tmp ) {
            $verifier = new JaiPay_Slip_Verify();
            $result   = $verifier->verify( $slip_tmp, (float) $order->get_total() );

            if ( $result['success'] ) {
                $order->payment_complete();
                $order->update_status( 'processing', 'ชำระเงินผ่าน PromptPay สำเร็จ' );
                return [
                    'result'   => 'success',
                    'redirect' => $this->get_return_url( $order ),
                ];
            }

            wc_add_notice( '❌ ' . $result['message'], 'error' );
            return [ 'result' => 'fail' ];
        }

        // ไม่มีสลิป → รอ Admin (on-hold)
        $order->update_status( 'on-hold', 'รอลูกค้าแนบสลิปการโอนเงิน' );
        return [
            'result'   => 'success',
            'redirect' => $this->get_return_url( $order ),
        ];
    }
}
