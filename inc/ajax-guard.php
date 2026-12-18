<?php
if ( ! defined( 'ABSPATH' ) ) exit;

// ฟังก์ชันเปล่าแยกไฟล์ เพื่อให้ tests/test-ajax-guard.php include ทดสอบได้ตรงๆ
if ( ! function_exists( 'jaipay_slip_reject_reason' ) ) {
    /**
     * เช็กก่อนรับสลิป: ต้องเป็นเจ้าของออเดอร์ (หรือแอดมิน) และบิลนั้นต้องรอชำระ/รอตรวจอยู่
     *
     * @return string|null ข้อความปฏิเสธ หรือ null ถ้าผ่าน
     */
    function jaipay_slip_reject_reason( int $order_id, int $bill ): ?string {
        if ( $bill !== 1 && $bill !== 2 ) return 'บิลไม่ถูกต้อง';

        $order = $order_id && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
        if ( ! $order ) return 'ไม่พบคำสั่งซื้อ';

        $user_id  = get_current_user_id();
        $is_owner = $user_id > 0 && (int) $order->get_customer_id() === $user_id;   // > 0: ออเดอร์ guest มี customer_id 0
        if ( ! $is_owner && ! current_user_can( 'manage_options' ) ) return 'ไม่มีสิทธิ์ส่งสลิปของคำสั่งซื้อนี้';

        $waiting = [ "pending-payment-{$bill}", "wait-verify-{$bill}" ];
        // บิล 1: สถานะก่อนจ่ายแบบเก่า (waiting-transfer / pending / on-hold ของ gateway) ยังต้องแนบสลิปได้
        if ( $bill === 1 ) array_push( $waiting, 'waiting-transfer', 'pending', 'on-hold' );
        if ( ! in_array( $order->get_status(), $waiting, true ) ) {
            return 'บิลนี้ไม่ได้อยู่ในสถานะรอชำระ';
        }
        return null;
    }
}
