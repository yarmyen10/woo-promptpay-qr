<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Class JaiPay_Slip_Verify
 * ตรวจสอบสลิปผ่าน SlipOK API หรือบันทึกรอ Admin อนุมัติ
 */
class JaiPay_Slip_Verify {

    private const SLIPOK_API_DEFAULT = 'https://api.slipok.com/api/line/apikey/';
    public  const META_KEY   = '_promptpay_slip_bill';

    private string $api_key;
    private string $branch_id;

    public function __construct() {
        $this->api_key   = (string) get_option( 'promptpay_slipok_key', '' );
        $this->branch_id = (string) get_option( 'promptpay_slipok_branch_id', $this->api_key );
        $this->endpoint  = (string) get_option( 'promptpay_slipok_endpoint', self::SLIPOK_API_DEFAULT );
        if ( $this->endpoint === '' ) {
            $this->endpoint = self::SLIPOK_API_DEFAULT;
        }
    }

    /**
     * Entry point — verify อัตโนมัติผ่าน SlipOK ถ้ามี API key, ไม่งั้น return manual flag
     * $mock: WP_DEBUG เท่านั้น — true = สำเร็จ, false = ล้มเหลว, null = ปกติ
     *
     * @return array{ success: bool, message: string, manual?: bool, data?: array }
     */
    public function verify( string $tmp_file, float $amount, ?bool $mock = null ): array {
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG && $mock !== null ) {
            return $mock
                ? $this->ok( '[mock] ชำระเงินสำเร็จ' )
                : $this->fail( '[mock] สลิปไม่ผ่าน' );
        }

        // ตรวจก่อนส่ง จะได้ไม่เสียโควต้า SlipOK กับไฟล์ที่ไม่ใช่รูป
        if ( @getimagesize( $tmp_file ) === false ) {
            return $this->fail( 'ไฟล์ที่แนบไม่ใช่รูปภาพ' );
        }

        // ไม่รู้ยอดที่ต้องจ่าย = ตรวจยอดไม่ได้ ห้ามปล่อยผ่านอัตโนมัติ
        if ( $this->api_key && $amount > 0 ) {
            return $this->verify_via_slipok( $tmp_file, $amount );
        }

        return [
            'success' => false,
            'manual'  => true,
            'message' => 'รอเจ้าหน้าที่ตรวจสอบสลิป',
        ];
    }

    /**
     * Rate limit — max 5 uploads per order per 60 min
     */
    public static function is_rate_limited( int $order_id ): bool {
        $order = wc_get_order( $order_id );
        if ( ! $order ) return false;

        $now       = time();
        $window    = 3600;
        $max       = 5;
        $attempts  = (array) json_decode( $order->get_meta( '_slip_attempts', true ) ?: '[]', true );
        $attempts  = array_filter( $attempts, fn( $t ) => ( $now - $t ) < $window );

        if ( count( $attempts ) >= $max ) return true;

        $attempts[] = $now;
        $order->update_meta_data( '_slip_attempts', wp_json_encode( array_values( $attempts ) ) );
        $order->save();
        return false;
    }

    /**
     * Dedup — ตรวจว่า hash สลิปนี้เคยใช้แล้วหรือยัง
     */
    public static function is_duplicate_slip( string $hash ): bool {
        $hashes = (array) get_option( 'promptpay_slip_hashes', [] );
        return isset( $hashes[ $hash ] );
    }

    /**
     * บันทึก hash สลิปที่ผ่านแล้ว (เก็บ 90 วัน)
     */
    public static function mark_slip_used( string $hash ): void {
        $hashes = (array) get_option( 'promptpay_slip_hashes', [] );
        $cutoff = time() - ( 90 * DAY_IN_SECONDS );
        // prune old entries
        $hashes = array_filter( $hashes, fn( $t ) => $t > $cutoff );
        $hashes[ $hash ] = time();
        update_option( 'promptpay_slip_hashes', $hashes, false );
    }

    /**
     * บันทึกไฟล์สลิปลง disk + เก็บ relative path ใน order meta (HPOS-compatible)
     * Returns false ถ้า move_uploaded_file ล้มเหลว หรือหา order ไม่เจอ
     */
    public static function save_slip_file( string $tmp_file, int $order_id, int $bill ): bool {
        $order = wc_get_order( $order_id );
        if ( ! $order ) return false;

        $upload_dir   = wp_upload_dir();
        $relative_dir = 'slips/' . date( 'Y/m' );
        $custom_dir   = $upload_dir['basedir'] . '/' . $relative_dir;
        wp_mkdir_p( $custom_dir );

        // ป้องกันเข้าถึงตรงๆ ผ่าน URL
        $htaccess = $custom_dir . '/.htaccess';
        if ( ! file_exists( $htaccess ) ) {
            file_put_contents( $htaccess, 'deny from all' );
        }

        $filename = 'slip-' . $order_id . '-bill' . $bill . '-' . time() . '.jpg';
        $filepath = $custom_dir . '/' . $filename;

        if ( ! move_uploaded_file( $tmp_file, $filepath ) ) return false;

        $relative = $relative_dir . '/' . $filename;
        $order->update_meta_data( self::META_KEY . $bill, $relative );
        $order->save();

        return true;
    }

    /**
     * อ่าน relative path ของสลิปจาก order meta
     */
    public static function get_slip_path( int $order_id, int $bill ): string {
        $order = wc_get_order( $order_id );
        return $order ? (string) $order->get_meta( self::META_KEY . $bill, true ) : '';
    }

    /**
     * ยอดของบิลนั้นๆ จาก order meta _bill{N}_amount — fallback เป็นยอดรวมออเดอร์
     * ทุกทางที่ตรวจสลิป (AJAX, REST, re-verify) ต้องใช้ตัวนี้ตัวเดียว อย่าให้ client กำหนดยอดเอง
     */
    public static function get_bill_amount( int $order_id, int $bill ): float {
        if ( ! $order_id || ! function_exists( 'wc_get_order' ) ) return 0.0;
        $order = wc_get_order( $order_id );
        if ( ! $order ) return 0.0;
        $meta = $order->get_meta( "_bill{$bill}_amount", true );
        if ( $meta !== '' && $meta !== false && (float) $meta > 0 ) return (float) $meta;
        return (float) $order->get_total();
    }

    /**
     * ตรวจสอบสลิปผ่าน SlipOK API
     */
    private function verify_via_slipok( string $tmp_file, float $expected_amount ): array {
        $uri    = self::slipok_url( $this->endpoint, $this->branch_id );
        $fields = [
            'files' => new CURLFile( $tmp_file ),
            'log'   => 'true',
        ];
        // ไม่ส่ง amount ให้ SlipOK: มันเทียบแบบตรงตัว (1013) แต่ร้านรับยอดที่ >= บิล — เทียบเองใน check_amount()

        $ch = curl_init( $uri );
        curl_setopt_array( $ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $fields,
            CURLOPT_HTTPHEADER     => [ 'x-authorization: ' . $this->api_key ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
        ]);
        $raw_body  = curl_exec( $ch );
        $http_code = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
        $curl_err  = curl_error( $ch );
        curl_close( $ch );

        $req_log = array_diff_key( $fields, [ 'files' => null ] );

        if ( $raw_body === false || $curl_err ) {
            $this->log_slipok( $uri, $req_log, null, null, $curl_err );
            return $this->fail( 'เชื่อมต่อ SlipOK API ไม่ได้: ' . $curl_err );
        }

        $body = json_decode( $raw_body, true );
        $this->log_slipok( $uri, $req_log, $http_code, $body, null );

        if ( empty( $body['success'] ) ) {
            $reason = $body['message'] ?? 'อ่านสลิปไม่ได้';
            return $this->fail( 'สลิปไม่ถูกต้อง: ' . $reason );
        }

        $receiver_proxy = $body['data']['receiver']['proxy'] ?? [];
        $proxy_type     = $receiver_proxy['type']  ?? '';
        $proxy_value    = $receiver_proxy['value'] ?? '';

        if ( $proxy_type === 'MSISDN' && $proxy_value ) {
            $our_phone = (string) get_option( 'promptpay_phone', '' );
            if ( $our_phone && ! self::phones_match( $our_phone, $proxy_value ) ) {
                return $this->fail( 'สลิปโอนไปยังบัญชีอื่น ไม่ใช่บัญชีของร้าน' );
            }
        }

        if ( $proxy_type === 'BILLERID' && $proxy_value ) {
            $our_biller = (string) get_option( 'promptpay_biller_id', '' );
            if ( $our_biller && ! self::biller_match( $our_biller, (array) $body['data'] ) ) {
                return $this->fail( 'สลิปโอนไปยัง Biller อื่น ไม่ใช่บัญชีของร้าน' );
            }
        }

        return self::check_amount( (array) ( $body['data'] ?? [] ), $expected_amount );
    }

    /**
     * ยอดบนสลิป (data.amount) ต้อง >= ยอดบิล — เทียบเป็นสตางค์กันทศนิยมคลาด
     * note ใช้ต่อท้ายหมายเหตุออเดอร์เมื่อโอนเกิน
     */
    public static function check_amount( array $data, float $expected ): array {
        if ( ! is_numeric( $data['amount'] ?? null ) ) {
            return [ 'success' => false, 'message' => 'อ่านยอดเงินจากสลิปไม่ได้' ];
        }

        $paid = (float) $data['amount'];
        $diff = (int) round( $paid * 100 ) - (int) round( $expected * 100 );

        if ( $diff < 0 ) {
            return [
                'success' => false,
                'message' => sprintf( 'ยอดในสลิป %s บาท น้อยกว่ายอดที่ต้องชำระ %s บาท', number_format( $paid, 2 ), number_format( $expected, 2 ) ),
            ];
        }

        return [
            'success' => true,
            'message' => 'ชำระเงินสำเร็จ! ขอบคุณครับ',
            'data'    => $data,
            'note'    => $diff > 0 ? sprintf( 'โอนเกิน %s บาท', number_format( $diff / 100, 2 ) ) : '',
        ];
    }

    // ---- Helpers ----

    /**
     * URL ตรวจสลิป = endpoint + branch id
     * ตัดเลขท้าย endpoint ออกก่อน: เคยมีคนวางเลขสาขาติดมา ได้ .../84301/84301 แล้วทุกสลิปขึ้น 404
     */
    public static function slipok_url( string $endpoint, string $branch_id ): string {
        $base = rtrim( $endpoint, '/' );
        if ( $branch_id !== '' ) $base = preg_replace( '~/\d+$~', '', $base );
        return $base . '/' . $branch_id;
    }

    /**
     * รหัสร้าน ($ours) ตรงกับผู้รับบนสลิป Biller ไหม
     * SlipOK ปิดเลขผู้รับ ("XXXXXXXXXXX1501") รหัสร้าน K-Shop อยู่ใน ref1 แทน
     * ห้ามเทียบแค่เลขท้าย: หลายร้านอาจลงท้ายเหมือนกัน
     */
    public static function biller_match( string $ours, array $data ): bool {
        return strcasecmp( $ours, (string) ( $data['ref1'] ?? '' ) ) === 0
            || $ours === ( $data['receiver']['proxy']['value'] ?? '' );
    }

    /**
     * เบอร์ร้าน ($ours) ตรงกับเบอร์ผู้รับบนสลิป ($slip) ไหม
     * SlipOK ส่งเบอร์ผู้รับแบบปิดบางส่วน เช่น "xxx-xxx-8799" — เทียบเฉพาะเลขท้ายที่สลิปเปิดให้เห็น
     * (อย่างน้อย 4 หลัก, มากสุด 9 หลักท้าย เพื่อตัด 0 / รหัสประเทศ 66 ออก)
     */
    public static function phones_match( string $ours, string $slip ): bool {
        $a = preg_replace( '/\D/', '', $ours );
        $b = preg_match( '/(\d+)$/', preg_replace( '/[\s\-]/', '', $slip ), $m ) ? $m[1] : '';
        $n = min( 9, strlen( $b ) );
        return $n >= 4 && strlen( $a ) >= $n && substr( $a, -$n ) === substr( $b, -$n );
    }

    private function ok( string $message, array $data = [] ): array {
        return [ 'success' => true, 'message' => $message, 'data' => $data ];
    }

    private function fail( string $message ): array {
        return [ 'success' => false, 'message' => $message ];
    }

    private function log_slipok( string $uri, array $request, ?int $http_code, ?array $body, ?string $curl_error ): void {
        // เก็บนอก uploads เพราะ log มีชื่อผู้โอน/เลขอ้างอิง และ uploads เปิดอ่านได้จากภายนอก
        $log_dir = WP_CONTENT_DIR . '/jaipay-logs';

        if ( ! is_dir( $log_dir ) ) {
            wp_mkdir_p( $log_dir );
            file_put_contents( $log_dir . '/index.php', "<?php // silence\n" );
            file_put_contents( $log_dir . '/.htaccess', "Deny from all\n" );
        }

        $log_file = $log_dir . '/slip-log-' . wp_date( 'Y-m-d' ) . '.log';

        $entry = [
            'time'    => wp_date( 'Y-m-d H:i:s' ),
            'method'  => 'POST',
            'uri'     => $uri,
            'request' => $request,
        ];

        if ( $curl_error !== null ) {
            $entry['curl_error'] = $curl_error;
        } else {
            $entry['http_code'] = $http_code;
            $entry['body']      = $body;
        }

        file_put_contents( $log_file, json_encode( $entry, JSON_UNESCAPED_UNICODE ) . "\n", FILE_APPEND | LOCK_EX );
    }
}
