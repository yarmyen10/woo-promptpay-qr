<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Class JaiPay_Slip_Verify
 * ตรวจสอบสลิปผ่าน SlipOK / Slip2Go หรือบันทึกรอ Admin อนุมัติ
 */
class JaiPay_Slip_Verify {

    public  const SLIPOK_API_DEFAULT = 'https://api.slipok.com/api/line/apikey/';
    public  const META_KEY   = '_promptpay_slip_bill';

    private string $api_key;
    private string $branch_id;
    private string $endpoint;

    public function __construct() {
        $this->api_key   = (string) get_option( 'promptpay_slipok_key', '' );
        $this->branch_id = (string) get_option( 'promptpay_slipok_branch_id', $this->api_key );
        $this->endpoint  = (string) get_option( 'promptpay_slipok_endpoint', self::SLIPOK_API_DEFAULT );
        if ( $this->endpoint === '' ) {
            $this->endpoint = self::SLIPOK_API_DEFAULT;
        }
    }

    /**
     * Entry point — ลองตัวหลัก แล้วตัวสำรองเฉพาะตอนตัวหลักใช้งานไม่ได้ ไม่เหลือใครให้ถาม = รอเจ้าหน้าที่
     * $mock: WP_DEBUG เท่านั้น — true = สำเร็จ, false = ล้มเหลว, null = ปกติ
     *
     * @return array{ success: bool, message: string, manual?: bool, data?: array, note?: string, provider?: string }
     */
    public function verify( string $tmp_file, float $amount, ?bool $mock = null, int $order_id = 0, int $bill = 1 ): array {
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG && $mock !== null ) {
            return $mock
                ? $this->ok( '[mock] ชำระเงินสำเร็จ' )
                : $this->fail( '[mock] สลิปไม่ผ่าน' );
        }

        // ตรวจก่อนส่ง จะได้ไม่เสียโควต้ากับไฟล์ที่ไม่ใช่รูป
        if ( @getimagesize( $tmp_file ) === false ) {
            return $this->fail( 'ไฟล์ที่แนบไม่ใช่รูปภาพ' );
        }

        $manual = [ 'success' => false, 'manual' => true, 'message' => 'รอเจ้าหน้าที่ตรวจสอบสลิป' ];

        // ไม่รู้ยอดที่ต้องจ่าย = ตรวจยอดไม่ได้ ห้ามปล่อยผ่านอัตโนมัติ
        if ( $amount <= 0 ) return $manual;

        $providers = self::providers(
            (string) get_option( 'jaipay_slip_primary', 'slipok' ),
            (string) get_option( 'jaipay_slip_backup', '' )
        );
        foreach ( $providers as $provider ) {
            $result = $provider === 'slip2go'
                ? $this->verify_via_slip2go( $tmp_file, $amount, $order_id )
                : $this->verify_via_slipok( $tmp_file, $amount );
            if ( ! empty( $result['unavailable'] ) ) continue;

            $result['provider'] = $provider;
            if ( ! $result['success'] ) return $result;

            $label = $provider === 'slip2go' ? 'Slip2Go' : 'SlipOK';
            $ref = (string) ( $result['data']['transRef'] ?? '' );
            // Slip2Go ไม่มีเลขอ้างอิง = กันสลิปซ้ำไม่ได้ ให้เจ้าหน้าที่ดู
            if ( $ref === '' && $provider === 'slip2go' ) return $manual + [ 'provider' => $provider ];
            if ( ! self::claim_transref( $ref, $order_id, $bill, (string) md5_file( $tmp_file ) ) ) {
                return [ 'success' => false, 'message' => 'สลิปนี้ถูกใช้ไปแล้ว', 'provider' => $provider ];
            }
            $result['note'] = trim( ( $result['note'] ?? '' ) . ' (ตรวจด้วย ' . $label . ')' );
            return $result;
        }

        return $manual;
    }

    /** ลำดับผู้ให้บริการที่จะลอง */
    public static function providers( string $primary, string $backup ): array {
        $known = [ 'slipok', 'slip2go' ];
        $list  = [ in_array( $primary, $known, true ) ? $primary : 'slipok' ];
        if ( in_array( $backup, $known, true ) && $backup !== $list[0] ) $list[] = $backup;
        return $list;
    }

    /** ผลของ Slip2Go: pass | fail | manual | unavailable */
    public static function slip2go_outcome( ?int $http, ?array $body, string $curl_error ): string {
        if ( $curl_error !== '' ) return 'unavailable';
        $code = (string) ( $body['code'] ?? '' );
        // 200000 = แค่เจอสลิป ไม่ยืนยันว่าเช็กผู้รับแล้ว ห้ามนับว่าผ่าน
        if ( $code === '200200' ) return 'pass';
        if ( in_array( $code, [ '200401', '200402', '200403', '200404', '200406', '200500', '200501' ], true ) ) return 'fail';
        if ( $code === '200502' || preg_match( '/^(401|429|500)\d{3}$/', $code ) ) return 'unavailable';
        if ( $code === '' && in_array( $http, [ 401, 403, 404, 429 ], true ) ) return 'unavailable';
        if ( $code === '' && $http >= 500 ) return 'unavailable';
        return 'manual';
    }

    /** SlipOK ใช้งานไม่ได้ (ไม่ใช่สลิปไม่ผ่าน): 1001 สาขา, 1002 key, 1003 แพ็กเกจหมดอายุ, 1004 โควตาหมด, 1009 ธนาคารล่ม */
    public static function slipok_unavailable( ?int $http, ?int $code, string $curl_error ): bool {
        return $curl_error !== ''
            || in_array( $code, [ 1001, 1002, 1003, 1004, 1009 ], true )
            || in_array( $http, [ 401, 403, 404, 429 ], true )
            || $http >= 500;
    }

    /** เงื่อนไขผู้รับที่ส่งให้ Slip2Go — null = ข้อมูลไม่พอ ห้ามตรวจอัตโนมัติ */
    public static function slip2go_receiver( string $qr_mode, string $target, string $name, string $number ): ?array {
        if ( $qr_mode === 'biller' ) {
            if ( $name === '' || $number === '' ) return null;
            return [ 'accountType' => '03000', 'accountNameTH' => $name, 'accountNumber' => $number ];
        }
        if ( $target === '' ) return null;
        return array_filter( [ 'accountType' => '02001', 'accountNameTH' => $name, 'accountNumber' => $target ], 'strlen' );
    }

    /** ผู้รับในผลของ Slip2Go ตรงกับร้านจริงไหม — ไม่พึ่ง checkReceiver ฝั่งเดียว */
    public static function slip2go_receiver_ok( string $qr_mode, string $target, string $shop_code, array $data ): bool {
        $account = (string) ( $data['receiver']['account']['proxy']['account'] ?? '' );
        if ( $qr_mode !== 'biller' ) return self::phones_match( $target, $account );
        return $shop_code !== ''
            && ( strcasecmp( $shop_code, (string) ( $data['ref1'] ?? '' ) ) === 0 || $shop_code === $account );
    }

    /** transRef ถูกใช้แล้วหรือยัง — ยกเว้นตรวจซ้ำไฟล์เดิมของบิลเดิม (re-verify); บิลที่ถูกรีเซ็ตแล้วส่งรูปใหม่ไม่นับ */
    public static function transref_taken( array $store, string $ref, int $order_id, int $bill, string $hash ): bool {
        if ( $ref === '' || ! isset( $store[ $ref ] ) ) return false;
        $row = $store[ $ref ];
        return $order_id === 0 || $row['order'] !== $order_id || $row['bill'] !== $bill || $row['hash'] !== $hash;
    }

    /** กันใช้สลิปซ้ำข้ามผู้ให้บริการ (เก็บ 90 วัน) — false = ซ้ำ */
    private static function claim_transref( string $ref, int $order_id, int $bill, string $hash ): bool {
        $store = (array) get_option( 'jaipay_slip_transrefs', [] );
        if ( self::transref_taken( $store, $ref, $order_id, $bill, $hash ) ) return false;
        if ( $ref === '' || ! $order_id ) return true;

        $cutoff = time() - ( 90 * DAY_IN_SECONDS );
        $store  = array_filter( $store, fn( $row ) => $row['time'] > $cutoff );
        $store[ $ref ] = [ 'order' => $order_id, 'bill' => $bill, 'hash' => $hash, 'time' => time() ];
        update_option( 'jaipay_slip_transrefs', $store, false );
        return true;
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
        if ( $this->api_key === '' ) return [ 'unavailable' => true ];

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
            CURLOPT_TIMEOUT        => 20,
        ]);
        $raw_body  = curl_exec( $ch );
        $http_code = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
        $curl_err  = curl_error( $ch );
        curl_close( $ch );

        $req_log = array_diff_key( $fields, [ 'files' => null ] );

        $body = $raw_body === false ? null : json_decode( $raw_body, true );
        $this->log_call( 'slipok', $uri, $req_log, $http_code, $body, $curl_err );

        $code = isset( $body['code'] ) ? (int) $body['code'] : null;
        if ( self::slipok_unavailable( $http_code, $code, $curl_err ) ) return [ 'unavailable' => true ];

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

        $data = (array) ( $body['data'] ?? [] );
        if ( ! self::slip2go_receiver_ok( $mode, $target, (string) get_option( 'promptpay_biller_id', '' ), $data ) ) return $manual;

        return self::check_amount( $data, $expected_amount );
    }

    /**
     * ตรวจสอบสลิปผ่าน Slip2Go — ให้ Slip2Go เช็กผู้รับกับสลิปซ้ำ ส่วนยอดเช็กเอง
     */
    private function verify_via_slip2go( string $tmp_file, float $expected_amount, int $order_id ): array {
        $url    = rtrim( (string) get_option( 'jaipay_slip2go_url', '' ), '/' );
        $secret = (string) get_option( 'jaipay_slip2go_secret', '' );
        if ( stripos( $url, 'https://' ) !== 0 || $secret === '' ) return [ 'unavailable' => true ];

        $manual = [ 'success' => false, 'manual' => true, 'message' => 'รอเจ้าหน้าที่ตรวจสอบสลิป' ];
        $order  = $order_id && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
        if ( ! $order ) return $manual;

        // ใช้ค่าที่จดไว้ตอนสั่ง; ออเดอร์ที่ไม่มีค่าจดไว้ใช้ตั้งค่าปัจจุบัน
        $mode   = (string) $order->get_meta( '_qr_mode', true ) ?: (string) get_option( 'promptpay_qr_mode', 'phone' );
        $target = (string) $order->get_meta( '_qr_target', true ) ?: jaipay_default_phone();
        $receiver = self::slip2go_receiver(
            $mode,
            $target,
            (string) get_option( 'jaipay_slip2go_account_name', '' ),
            (string) get_option( 'jaipay_slip2go_account_number', '' )
        );
        if ( $receiver === null ) return $manual;

        $uri     = $url . '/api/verify-slip/qr-image/info';
        $payload = [ 'checkDuplicate' => true, 'checkReceiver' => [ $receiver ] ];

        $ch = curl_init( $uri );
        curl_setopt_array( $ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => [
                'file'    => new CURLFile( $tmp_file, mime_content_type( $tmp_file ) ?: 'image/jpeg', 'slip.jpg' ),
                'payload' => wp_json_encode( $payload ),
            ],
            CURLOPT_HTTPHEADER     => [ 'Authorization: Bearer ' . $secret ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
        ]);
        $raw_body  = curl_exec( $ch );
        $http_code = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
        $curl_err  = curl_error( $ch );
        curl_close( $ch );

        $body = $raw_body === false ? null : json_decode( $raw_body, true );
        $this->log_call( 'slip2go', $uri, $payload, $http_code, $body, $curl_err );

        $outcome = self::slip2go_outcome( $http_code, $body, $curl_err );
        if ( $outcome === 'unavailable' ) return [ 'unavailable' => true ];
        if ( $outcome === 'manual' ) return $manual;
        if ( $outcome === 'fail' ) return $this->fail( 'สลิปไม่ถูกต้อง: ' . ( $body['message'] ?? '' ) );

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

    private function log_call( string $provider, string $uri, array $request, ?int $http_code, ?array $body, string $curl_error ): void {
        // เก็บนอก uploads เพราะ log มีชื่อผู้โอน/เลขอ้างอิง และ uploads เปิดอ่านได้จากภายนอก
        $log_dir = WP_CONTENT_DIR . '/jaipay-logs';

        if ( ! is_dir( $log_dir ) ) {
            wp_mkdir_p( $log_dir );
            file_put_contents( $log_dir . '/index.php', "<?php // silence\n" );
            file_put_contents( $log_dir . '/.htaccess', "Deny from all\n" );
        }

        $log_file = $log_dir . '/slip-log-' . wp_date( 'Y-m-d' ) . '.log';

        $entry = [
            'time'     => wp_date( 'Y-m-d H:i:s' ),
            'provider' => $provider,
            'method'  => 'POST',
            'uri'     => $uri,
            'request' => $request,
        ];

        if ( $curl_error !== '' ) {
            $entry['curl_error'] = $curl_error;
        } else {
            $entry['http_code'] = $http_code;
            $entry['body']      = $body;
        }

        file_put_contents( $log_file, json_encode( $entry, JSON_UNESCAPED_UNICODE ) . "\n", FILE_APPEND | LOCK_EX );
    }
}
