<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/ajax-guard.php';

/**
 * Class JaiPay_Ajax
 * จัดการ AJAX request รับสลิปและตรวจสอบ
 */
class JaiPay_Ajax {

    public static function register(): void {
        // ไม่มี nopriv: ร้านบังคับ login ก่อนสั่งซื้อ
        add_action( 'wp_ajax_promptpay_verify_slip', [ self::class, 'handle' ] );
    }

    /**
     * Handle AJAX — ตรวจสอบสลิปที่ส่งมา
     *
     * เมื่อตั้งสถานะออเดอร์แล้ว (ผ่านหรือไม่ผ่าน) จะยิง action:
     *   do_action( 'jaipay_slip_result', int $order_id, int $bill, array $result )
     *   $result = ผลจาก JaiPay_Slip_Verify::verify() — success bool, manual bool (อาจไม่มี), message, note
     */
    public static function handle(): void {
        check_ajax_referer( 'promptpay_upload_slip', 'nonce' );

        $order_id = intval( $_POST['order_id'] ?? 0 );
        $bill     = intval( $_POST['bill'] ?? 1 );

        // เช็กก่อน rate limit / SlipOK เพื่อไม่ให้คำขอที่ถูกปฏิเสธกินโควตา
        $reject = jaipay_slip_reject_reason( $order_id, $bill );
        if ( $reject !== null ) {
            wp_send_json_error( [ 'message' => $reject ], 403 );
        }

        // ตรวจสอบไฟล์
        if ( empty( $_FILES['slip']['tmp_name'] ) ) {
            wp_send_json_error([ 'message' => 'ไม่พบไฟล์สลิป' ]);
        }

        $slip_tmp = $_FILES['slip']['tmp_name'];
        $amount   = JaiPay_Slip_Verify::get_bill_amount( $order_id, $bill );

        $mock = ( defined( 'WP_DEBUG' ) && WP_DEBUG && isset( $_POST['mock_result'] ) )
                    ? filter_var( $_POST['mock_result'], FILTER_VALIDATE_BOOLEAN )
                    : null;

        $slip_hash = '';
        if ( $mock === null ) {
            if ( $order_id && JaiPay_Slip_Verify::is_rate_limited( $order_id ) ) {
                wp_send_json_error([ 'message' => 'อัปโหลดสลิปบ่อยเกินไป กรุณารอสักครู่' ]);
            }
            $slip_hash = md5_file( $slip_tmp ) ?: '';
            if ( $slip_hash && JaiPay_Slip_Verify::is_duplicate_slip( $slip_hash ) ) {
                wp_send_json_error([ 'message' => 'สลิปนี้ถูกใช้ไปแล้ว' ]);
            }
        }

        $verifier = new JaiPay_Slip_Verify();
        $result   = $verifier->verify( $slip_tmp, $amount, $mock, $order_id, $bill );

        // Save the slip in every case so admins can review it later.
        JaiPay_Slip_Verify::save_slip_file( $slip_tmp, $order_id, $bill );

        if ( $result['success'] ) {
            if ( $slip_hash ) JaiPay_Slip_Verify::mark_slip_used( $slip_hash );
            self::set_status(
                $order_id,
                'paid-' . $bill,
                trim( sprintf( 'ตรวจสอบสลิปบิลที่ %d ผ่าน %s', $bill, $result['note'] ?? '' ) )
            );
            do_action( 'jaipay_slip_result', $order_id, $bill, $result );
            wp_send_json_success([
                'verify'   => true,
                'message'  => $result['message'],
                'redirect' => self::get_thankyou_url( $order_id ),
            ]);
        }

        self::set_status(
            $order_id,
            'wait-verify-' . $bill,
            sprintf( 'รอเจ้าหน้าที่ตรวจสอบสลิปบิลที่ %d (%s)', $bill, trim( $result['message'] . ' ' . ( $result['provider'] ?? '' ) ) )
        );
        do_action( 'jaipay_slip_result', $order_id, $bill, $result );

        if ( ! empty( $result['manual'] ) ) {
            wp_send_json_success([
                'verify'  => false,
                'message' => $result['message'],
            ]);
        }

        wp_send_json_error([
            'verify'  => false,
            'message' => $result['message'],
        ]);
    }

    /**
     * อัปเดต status ของ order — ใช้ slug แบบไม่มี wc- prefix (Woo จะเติมให้เอง)
     */
    private static function set_status( int $order_id, string $status, string $note ): void {
        if ( ! $order_id || ! function_exists( 'wc_get_order' ) ) return;

        $order = wc_get_order( $order_id );
        if ( ! $order ) return;

        $order->update_status( $status, $note );
    }

    /**
     * URL หน้าขอบคุณ
     */
    private static function get_thankyou_url( int $order_id ): string {
        if ( $order_id && function_exists( 'wc_get_checkout_url' ) ) {
            return wc_get_endpoint_url( 'order-received', $order_id, wc_get_checkout_url() );
        }
        return home_url();
    }

}
