<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Class JaiPay_REST_API
 *
 * Endpoints (ใช้ jaipay/v1 หรือ promptpay/v1 ก็ได้ ผลลัพธ์เหมือนกัน):
 *   GET    /wp-json/jaipay/v1/config
 *   POST   /wp-json/jaipay/v1/config
 *   GET    /wp-json/jaipay/v1/qr?amount=500
 *   POST   /wp-json/jaipay/v1/verify-slip
 *   GET    /wp-json/jaipay/v1/slip/{order_id}/{bill}
 *   DELETE /wp-json/jaipay/v1/slip/{order_id}/{bill}
 */
class JaiPay_REST_API {

    /**
     * ลงทะเบียน route ชุดเดียวกันไว้ทั้ง 2 namespace
     *
     * 'promptpay/v1' คือชื่อก่อนเปลี่ยนมาเป็น JaiPay — **ห้ามลบ** เพราะมีของที่ยิงอยู่จริง
     * (เช่น bigboss SPA เรียก 5 endpoint และ thank-you.php เรียก /slip) ลบแล้วพังทันที
     * ของใหม่ควรเรียก 'jaipay/v1'
     */
    private const NAMESPACES = [ 'jaipay/v1', 'promptpay/v1' ];

    /** namespace ที่กำลังลงทะเบียนอยู่ในรอบปัจจุบัน */
    private static string $ns = 'jaipay/v1';

    public static function register(): void {
        add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
    }

    public static function register_routes(): void {
        foreach ( self::NAMESPACES as $ns ) {
            self::$ns = $ns;
            self::register_routes_in_namespace();
        }
    }

    private static function register_routes_in_namespace(): void {

        // GET /config — ดึง phone + slipok_key
        register_rest_route( self::$ns, '/config', [
            'methods'             => 'GET',
            'callback'            => [ self::class, 'get_config' ],
            'permission_callback' => [ self::class, 'is_admin' ],
        ]);

        // POST /config — อัปเดต phone + slipok_key + slipok_endpoint + qr_mode + biller_id
        register_rest_route( self::$ns, '/config', [
            'methods'             => 'POST',
            'callback'            => [ self::class, 'update_config' ],
            'permission_callback' => [ self::class, 'is_admin' ],
            'args'                => [
                'phone'            => [ 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
                'slipok_key'       => [ 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
                'slipok_branch_id' => [ 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
                'slipok_endpoint'  => [ 'type' => 'string', 'sanitize_callback' => 'esc_url_raw' ],
                'qr_mode'          => [ 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'enum' => [ 'phone', 'biller' ] ],
                'biller_id'        => [ 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
            ],
        ]);

        // GET /qr?amount=500 — สร้าง QR URL
        register_rest_route( self::$ns, '/qr', [
            'methods'             => 'GET',
            'callback'            => [ self::class, 'get_qr' ],
            'permission_callback' => '__return_true',
            'args'                => [
                'amount' => [ 'type' => 'number', 'default' => 0 ],
            ],
        ]);

        // POST /verify-slip — ตรวจสอบสลิป (แทน AJAX)
        register_rest_route( self::$ns, '/verify-slip', [
            'methods'             => 'POST',
            'callback'            => [ self::class, 'verify_slip' ],
            // admin เท่านั้น — ผู้เรียกจริงคือ bigboss (invoice); checkout/thank-you ใช้ AJAX + nonce
            'permission_callback' => [ self::class, 'is_admin' ],
        ]);

        // GET /slip/{order_id}/{bill} — ดูไฟล์สลิป
        register_rest_route( self::$ns, '/slip/(?P<order_id>\d+)/(?P<bill>\d+)', [
            'methods'             => 'GET',
            'callback'            => [ self::class, 'serve_slip' ],
            'permission_callback' => [ self::class, 'can_view_slip' ],
        ]);

        // DELETE /slip/{order_id}/{bill} — ลบไฟล์สลิปและ order meta
        register_rest_route( self::$ns, '/slip/(?P<order_id>\d+)/(?P<bill>\d+)', [
            'methods'             => 'DELETE',
            'callback'            => [ self::class, 'delete_slip' ],
            'permission_callback' => [ self::class, 'is_admin' ],
        ]);

        // POST /re-verify/{order_id}/{bill} — ส่งสลิปที่เก็บไว้ไปตรวจสอบ SlipOK อีกครั้ง
        register_rest_route( self::$ns, '/re-verify/(?P<order_id>\d+)/(?P<bill>\d+)', [
            'methods'             => 'POST',
            'callback'            => [ self::class, 're_verify_slip' ],
            'permission_callback' => [ self::class, 'is_admin' ],
        ]);

        register_rest_route( self::$ns, '/me', [
            'methods'             => 'GET',
            'callback'            => function() {
                return rest_ensure_response([
                    'user_id' => get_current_user_id(),
                    'is_admin' => current_user_can('manage_options'),
                ]);
            },
            'permission_callback' => '__return_true',
        ]);
    }

    // =========================================================
    // Handlers
    // =========================================================

    /** GET /config */
    public static function get_config(): WP_REST_Response {
        $gateway = self::gateway();
        return rest_ensure_response([
            'phone'            => get_option( 'promptpay_phone', $gateway ? $gateway->get_option('phone') : '' ),
            'slipok_key'       => get_option( 'promptpay_slipok_key', '' ),
            'slipok_branch_id' => get_option( 'promptpay_slipok_branch_id', '' ),
            'slipok_endpoint'  => get_option( 'promptpay_slipok_endpoint', '' ),
            'qr_mode'          => get_option( 'promptpay_qr_mode', 'phone' ),
            'biller_id'        => get_option( 'promptpay_biller_id', '' ),
            'kshop_payload'    => get_option( KShop_QR_Generator::OPTION_PAYLOAD, '' ),
        ]);
    }

    /** POST /config */
    public static function update_config( WP_REST_Request $req ): WP_REST_Response {
        $settings = get_option( 'woocommerce_promptpay_qr_settings', [] );

        if ( $req->has_param('phone') )           $settings['phone']           = $req->get_param('phone');
        if ( $req->has_param('slipok_key') )       $settings['slipok_key']      = $req->get_param('slipok_key');
        if ( $req->has_param('slipok_endpoint') )  $settings['slipok_endpoint'] = $req->get_param('slipok_endpoint');

        update_option( 'woocommerce_promptpay_qr_settings', $settings );

        // Sync standalone options — เขียนเฉพาะที่ส่งมา ค่าเก่าใน gateway ห้ามทับค่าที่ตั้งจากหน้า JaiPay
        if ( $req->has_param('phone') )              update_option( 'promptpay_phone',            $req->get_param('phone') );
        if ( $req->has_param('slipok_key') )         update_option( 'promptpay_slipok_key',       $req->get_param('slipok_key') );
        if ( $req->has_param('slipok_endpoint') )    update_option( 'promptpay_slipok_endpoint',  $req->get_param('slipok_endpoint') );
        if ( $req->has_param('slipok_branch_id') )   update_option( 'promptpay_slipok_branch_id', $req->get_param('slipok_branch_id') );
        if ( $req->has_param('qr_mode') )            update_option( 'promptpay_qr_mode',          $req->get_param('qr_mode') );
        if ( $req->has_param('biller_id') )          update_option( 'promptpay_biller_id',        $req->get_param('biller_id') );

        // static K-Shop QR payload ของร้าน — เก็บเฉพาะตัวเลข/ตัวอักษร ตัดช่องว่างที่ติดมาจากการก๊อป
        if ( $req->has_param('kshop_payload') ) {
            update_option(
                KShop_QR_Generator::OPTION_PAYLOAD,
                preg_replace( '/\s+/', '', sanitize_text_field( (string) $req->get_param('kshop_payload') ) )
            );
        }

        return rest_ensure_response([ 'success' => true, 'settings' => $settings ]);
    }

    /** GET /qr?amount=500 */
    public static function get_qr( WP_REST_Request $req ): WP_REST_Response {
        $amount  = (float) $req->get_param('amount');
        $qr_mode = get_option( 'promptpay_qr_mode', 'phone' );

        // เลือก provider ที่ jaipay_qr_url() ที่เดียว — ไม่ทำซ้ำตรงนี้
        $qr_url = jaipay_qr_url( $amount );

        // โหมด biller แต่ยังไม่ได้วาง payload → jaipay_qr_url() ถอยไป PromptPay ให้แล้ว
        // รายงาน mode ตามของที่ได้จริง ไม่ใช่ตามที่ตั้งค่าไว้
        if ( $qr_mode === 'biller' && KShop_QR_Generator::is_configured() ) {
            return rest_ensure_response([
                'mode'      => 'biller',
                'biller_id' => get_option( 'promptpay_biller_id', '' ),
                'amount'    => $amount,
                'qr_url'    => $qr_url,
            ]);
        }

        return rest_ensure_response([
            'mode'   => 'phone',
            'phone'  => jaipay_default_phone(),
            'amount' => $amount,
            'qr_url' => $qr_url,
        ]);
    }

    /** POST /verify-slip */
    public static function verify_slip( WP_REST_Request $req ): WP_REST_Response {
        $files = $req->get_file_params();

        if ( empty( $files['slip']['tmp_name'] ) ) {
            return new WP_REST_Response([ 'success' => false, 'message' => 'ไม่พบไฟล์สลิป' ], 400);
        }

        $slip_tmp = $files['slip']['tmp_name'];
        $order_id      = intval( $req->get_param('order_id') );
        $bill          = intval( $req->get_param('bill') ?? 1 );

        if ( $bill !== 1 && $bill !== 2 ) {
            return new WP_REST_Response([ 'success' => false, 'message' => 'bill ต้องเป็น 1 หรือ 2' ], 400);
        }

        // มี order_id = ยอดมาจากออเดอร์เสมอ (ห้ามเชื่อ amount จาก client)
        // ไม่มี order_id = โหมด invoice ของ bigboss ใช้ amount ที่ส่งมา
        if ( $order_id ) {
            if ( ! wc_get_order( $order_id ) ) {
                return new WP_REST_Response([ 'success' => false, 'message' => 'ไม่พบ Order' ], 404);
            }
            $amount = JaiPay_Slip_Verify::get_bill_amount( $order_id, $bill );
        } else {
            $amount = (float) ( $req->get_param('amount') ?? 0 );
        }

        $mock_param = $req->get_param('mock_result');
        $mock       = ( defined( 'WP_DEBUG' ) && WP_DEBUG && $mock_param !== null )
                        ? filter_var( $mock_param, FILTER_VALIDATE_BOOLEAN )
                        : null;

        $slip_hash = '';
        if ( $mock === null ) {
            if ( $order_id && JaiPay_Slip_Verify::is_rate_limited( $order_id ) ) {
                return new WP_REST_Response([ 'success' => false, 'message' => 'อัปโหลดสลิปบ่อยเกินไป กรุณารอสักครู่' ], 429);
            }
            $slip_hash = md5_file( $slip_tmp ) ?: '';
            if ( $slip_hash && JaiPay_Slip_Verify::is_duplicate_slip( $slip_hash ) ) {
                return new WP_REST_Response([ 'success' => false, 'message' => 'สลิปนี้ถูกใช้ไปแล้ว' ], 422);
            }
        }

        $verifier = new JaiPay_Slip_Verify();
        $result   = $verifier->verify( $slip_tmp, $amount, $mock, $order_id, $bill );

        if ( $result['success'] ) {
            if ( $slip_hash ) JaiPay_Slip_Verify::mark_slip_used( $slip_hash );
            JaiPay_Slip_Verify::save_slip_file( $slip_tmp, $order_id, $bill );
            self::complete_order( $order_id, $bill, $result['note'] ?? '' );
            return rest_ensure_response([
                'success'  => true,
                'message'  => $result['message'],
                'redirect' => self::get_thankyou_url( $order_id ),
            ]);
        }

        return new WP_REST_Response([ 'success' => false, 'message' => $result['message'] ], 422);
    }

    /** GET /slip/{order_id}/{bill} — streams ไฟล์โดยตรง (ไม่ใช่ JSON response) */
    public static function serve_slip( WP_REST_Request $req ) {
        $order_id = (int) $req->get_param('order_id');
        $bill     = (int) $req->get_param('bill');
        $relative = JaiPay_Slip_Verify::get_slip_path( $order_id, $bill );

        $upload_dir = wp_upload_dir();
        $filepath   = $upload_dir['basedir'] . '/' . $relative;

        if ( ! $relative || ! file_exists( $filepath ) ) {
            return new WP_Error( 'slip_not_found', 'ไม่พบไฟล์สลิป', [ 'status' => 404 ] );
        }

        // ล้าง output buffer ทั้งหมดที่ WordPress เปิดทิ้งไว้
        // (ถ้าไม่ล้าง buffered content จะ prefix ไปกับ binary ทำให้ image เสีย)
        while ( ob_get_level() ) {
            ob_end_clean();
        }

        $mime = mime_content_type( $filepath ) ?: 'application/octet-stream';

        header( 'Content-Type: '   . $mime );
        header( 'Content-Length: ' . filesize( $filepath ) );
        header( 'Cache-Control: private, no-transform' );
        readfile( $filepath );
        exit;
    }

    /** DELETE /slip/{order_id}/{bill} — ลบไฟล์สลิปจาก disk, ล้าง slip meta และ reset bill meta */
    public static function delete_slip( WP_REST_Request $req ): WP_REST_Response {
        $order_id = (int) $req->get_param('order_id');
        $bill     = (int) $req->get_param('bill');

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return new WP_REST_Response( [ 'success' => false, 'message' => 'ไม่พบ Order' ], 404 );
        }

        // ลบไฟล์สลิปจาก disk
        $relative = JaiPay_Slip_Verify::get_slip_path( $order_id, $bill );
        if ( $relative ) {
            $upload_dir = wp_upload_dir();
            $filepath   = $upload_dir['basedir'] . '/' . $relative;
            if ( file_exists( $filepath ) ) {
                wp_delete_file( $filepath );
            }
        }

        // ล้าง slip path meta (plugin)
        $order->delete_meta_data( JaiPay_Slip_Verify::META_KEY . $bill );

        // reset bill meta (child theme)
        $order->update_meta_data( "_bill{$bill}_status",  'pending' );
        $order->update_meta_data( "_bill{$bill}_paid_at", '' );

        $order->save();

        return rest_ensure_response( [ 'success' => true ] );
    }

    /** POST /re-verify/{order_id}/{bill} — ส่งสลิปที่เก็บไว้ไปตรวจสอบ SlipOK อีกครั้ง */
    public static function re_verify_slip( WP_REST_Request $req ): WP_REST_Response {
        $order_id = (int) $req->get_param('order_id');
        $bill     = (int) $req->get_param('bill');

        if ( $bill !== 1 && $bill !== 2 ) {
            return new WP_REST_Response( [ 'success' => false, 'message' => 'bill ต้องเป็น 1 หรือ 2' ], 400 );
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return new WP_REST_Response( [ 'success' => false, 'message' => 'ไม่พบ Order' ], 404 );
        }

        $relative = JaiPay_Slip_Verify::get_slip_path( $order_id, $bill );
        if ( ! $relative ) {
            return new WP_REST_Response( [ 'success' => false, 'message' => 'ไม่พบสลิปใน Order นี้' ], 404 );
        }

        $upload_dir = wp_upload_dir();
        $filepath   = $upload_dir['basedir'] . '/' . $relative;
        if ( ! file_exists( $filepath ) ) {
            return new WP_REST_Response( [ 'success' => false, 'message' => 'ไม่พบไฟล์สลิปบน server' ], 404 );
        }

        $amount   = JaiPay_Slip_Verify::get_bill_amount( $order_id, $bill );
        $verifier = new JaiPay_Slip_Verify();
        $result   = $verifier->verify( $filepath, $amount, null, $order_id, $bill );

        if ( $result['success'] ) {
            self::complete_order( $order_id, $bill, $result['note'] ?? '' );
            return rest_ensure_response( [
                'success' => true,
                'message' => $result['message'],
            ] );
        }

        return new WP_REST_Response( [
            'success' => false,
            'message' => $result['message'],
        ], 422 );
    }

    // =========================================================
    // Helpers
    // =========================================================

    /** Mark order complete ตาม bill */
    private static function complete_order( int $order_id, int $bill = 1, string $note = '' ): void {
        if ( ! $order_id || ! function_exists('wc_get_order') ) return;

        $order = wc_get_order( $order_id );
        if ( ! $order ) return;

        // สถานะเดียวกับ AJAX (paid-N) + sync bill meta เหมือน PATCH status ใน orders_api.php
        // (AJAX ไม่ทำ meta เอง หน้า thank-you PATCH ตามทีหลัง แต่ re-verify ไม่มีใครตามให้)
        $now = current_time( 'mysql' );
        foreach ( range( 1, $bill ) as $n ) {
            if ( $order->get_meta( "_bill{$n}_status", true ) !== 'paid' ) {
                $order->update_meta_data( "_bill{$n}_status", 'paid' );
                $order->update_meta_data( "_bill{$n}_paid_at", $now );
            }
        }
        $order->save();
        $order->update_status( 'paid-' . $bill, trim( sprintf( 'ตรวจสอบสลิปบิลที่ %d ผ่าน %s', $bill, $note ) ) );
    }

    /** URL หน้าขอบคุณ */
    private static function get_thankyou_url( int $order_id ): string {
        if ( $order_id && function_exists('wc_get_checkout_url') ) {
            return wc_get_endpoint_url( 'order-received', $order_id, wc_get_checkout_url() );
        }
        return home_url();
    }

    /** ดึง Gateway instance */
    private static function gateway(): ?object {
        if ( ! function_exists('WC') ) return null;
        return WC()->payment_gateways->payment_gateways()['promptpay_qr'] ?? null;
    }

    // =========================================================
    // Permissions
    // =========================================================

    public static function is_admin(): bool {
        return current_user_can('manage_options');
    }

    /** อ่าน Authorization header แบบ fallback (Apache บางตัว/php-fpm/proxy รบกวน $_SERVER) */
    private static function read_auth_header( WP_REST_Request $req ): string {
        $auth = (string) $req->get_header('Authorization');
        if ( $auth !== '' ) return $auth;

        if ( ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
            return (string) $_SERVER['HTTP_AUTHORIZATION'];
        }
        if ( ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
            return (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }
        if ( function_exists('apache_request_headers') ) {
            $headers = apache_request_headers();
            if ( is_array( $headers ) ) {
                return (string) ( $headers['Authorization'] ?? $headers['authorization'] ?? '' );
            }
        }
        return '';
    }

    /** Admin หรือเจ้าของ Order เท่านั้น */
    public static function can_view_slip( WP_REST_Request $req ): bool {

        // แบบที่ 1 — Nonce (เรียกจาก theme/WordPress page)
        $nonce = $req->get_header('X-WP-Nonce');
        if ( $nonce && wp_verify_nonce( $nonce, 'wp_rest' ) ) {
            $order = wc_get_order( $req->get_param('order_id') );
            if ( ! $order ) return false;

            // Admin หรือเจ้าของ order
            if ( current_user_can('manage_options') ) return true;
            return (int) $order->get_customer_id() === get_current_user_id();
        }

        // แบบที่ 2 — Application Password (เรียกจากระบบภายนอก)
        $auth = self::read_auth_header( $req );
        if ( $auth && str_starts_with( $auth, 'Basic ' ) ) {
            $credentials = base64_decode( substr( $auth, 6 ) );
            [ $username, $password ] = explode( ':', $credentials, 2 );

            $user = wp_authenticate_application_password( null, $username, $password );
            if ( is_wp_error( $user ) ) return false;

            return user_can( $user, 'manage_options' );
        }

        // แบบที่ 3 — JWT Bearer (เรียกจาก SPA ภายนอก)
        // JWT Auth plugin authenticate ผ่าน determine_current_user filter ไปแล้ว
        // gate ด้วย is_user_logged_in() อย่างเดียว ให้ตรงกับ REST ตัวอื่นของระบบที่เรียกมา
        if ( $auth && str_starts_with( $auth, 'Bearer ' ) && is_user_logged_in() ) {
            return true;
        }

        return false;
    }
}
