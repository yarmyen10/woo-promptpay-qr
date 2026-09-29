<?php
/**
 * Regression test สำหรับการสร้าง QR — รันกับ WordPress จริง
 *
 *   php tests/test-jaipay.php /path/to/wordpress
 *
 * ถ้า PHP CLI ต่อฐานข้อมูลคนละทางกับเว็บ (เช่น Local by WP Engine ใช้พอร์ตเฉพาะ)
 * ตั้ง env ช่วย:  JAIPAY_TEST_DB_HOST=127.0.0.1:10005
 *
 * เทสนี้แก้ option ชั่วคราวระหว่างรันแล้วคืนค่าเดิมให้ — อย่ารันบน production
 */

$wp_root = $argv[1] ?? getenv( 'JAIPAY_TEST_WP' ) ?: '';
if ( $wp_root === '' || ! file_exists( rtrim( $wp_root, '/\\' ) . '/wp-load.php' ) ) {
    fwrite( STDERR, "usage: php tests/test-jaipay.php /path/to/wordpress\n" );
    exit( 2 );
}

define( 'WP_USE_THEMES', false );
if ( $db_host = getenv( 'JAIPAY_TEST_DB_HOST' ) ) {
    define( 'DB_HOST', $db_host );   // นิยามก่อน wp-config — PHP เก็บค่าแรกไว้
}
require rtrim( $wp_root, '/\\' ) . '/wp-load.php';

$fail = 0;
function check( string $name, bool $ok, string $detail = '' ): void {
    global $fail;
    if ( ! $ok ) { $fail++; }
    printf( "%s %s%s\n", $ok ? '  PASS' : '  FAIL', $name, $detail !== '' ? "  ($detail)" : '' );
}

/**
 * implementation เดิมก่อน refactor — ใช้เป็นค่าอ้างอิงว่าผลลัพธ์ต้องไม่เปลี่ยน
 * ถ้าแก้ตรรกะสร้าง QR โดยตั้งใจ ต้องมาแก้ตรงนี้ด้วยพร้อมเหตุผล
 */
function jaipay_test_legacy_kshop( string $base, float $amount ): string {
    $payload    = str_replace( '010211', '010212', $base );
    $amount_str = number_format( $amount, 2, '.', '' );
    $amount_tlv = '54' . str_pad( strlen( $amount_str ), 2, '0', STR_PAD_LEFT ) . $amount_str;
    $payload    = str_replace( '5802TH', $amount_tlv . '5802TH', $payload );

    $crc = 0xFFFF;
    for ( $i = 0; $i < strlen( $payload ); $i++ ) {
        $crc ^= ( ord( $payload[ $i ] ) << 8 );
        for ( $j = 0; $j < 8; $j++ ) {
            $crc = ( $crc & 0x8000 ) ? ( ( $crc << 1 ) ^ 0x1021 ) : ( $crc << 1 );
            $crc &= 0xFFFF;
        }
    }
    $payload .= strtoupper( str_pad( dechex( $crc ), 4, '0', STR_PAD_LEFT ) );
    return add_query_arg( [ 'size' => '300x300', 'data' => $payload ], 'https://api.qrserver.com/v1/create-qr-code/' );
}

echo "=== public API ===\n";
check( 'jaipay_qr()',      function_exists( 'jaipay_qr' ) );
check( 'jaipay_qr_url()',  function_exists( 'jaipay_qr_url' ) );
check( 'jaipay_resolve()', function_exists( 'jaipay_resolve' ) );

$payload     = (string) get_option( KShop_QR_Generator::OPTION_PAYLOAD, '' );
$mode_backup = get_option( 'promptpay_qr_mode', 'phone' );

if ( $payload === '' ) {
    echo "\n  ข้าม: ยังไม่ได้ตั้ง K-Shop payload — เทสเฉพาะฝั่ง PromptPay\n";
} else {
    echo "\n=== K-Shop: ผลต้องตรงกับ implementation เดิมทุกยอด ===\n";
    update_option( 'promptpay_qr_mode', 'biller' );
    foreach ( [ 1.0, 100.0, 1234.56, 99999.99 ] as $amt ) {
        check(
            sprintf( 'amount %.2f', $amt ),
            jaipay_qr_url( $amt ) === jaipay_test_legacy_kshop( $payload, $amt )
        );
    }

    echo "\n=== payload ที่มี CRC ต่อท้ายมา ต้องได้ผลเท่ากัน ===\n";
    update_option( KShop_QR_Generator::OPTION_PAYLOAD, $payload . 'ABCD' );
    check( 'ตัด CRC เดิมออกเอง', jaipay_qr_url( 100.0 ) === jaipay_test_legacy_kshop( $payload, 100.0 ) );
    update_option( KShop_QR_Generator::OPTION_PAYLOAD, $payload );

    echo "\n=== payload ว่าง → ถอยไป PromptPay ไม่ใช่ QR เปล่า ===\n";
    update_option( KShop_QR_Generator::OPTION_PAYLOAD, '' );
    $r = jaipay_qr( 100.0 );
    check( 'mode ถอยเป็น phone', $r['mode'] === 'phone', "ได้ {$r['mode']}" );
    check( 'url ไม่ว่าง',        $r['url'] !== '' );
    update_option( KShop_QR_Generator::OPTION_PAYLOAD, $payload );
}

echo "\n=== PromptPay ===\n";
update_option( 'promptpay_qr_mode', 'phone' );
$r = jaipay_qr( 250.0 );
check( 'mode = phone', $r['mode'] === 'phone' );
check( 'มียอดใน url', str_contains( $r['url'], '250.00' ), $r['url'] );

echo "\n=== snapshot ของออเดอร์ชนะ setting ปัจจุบัน ===\n";
$r = jaipay_qr( 100.0, [ 'mode' => 'biller', 'target' => 'X' ] );
check(
    'บังคับ biller ได้',
    $payload === '' ? $r['mode'] === 'phone' : $r['mode'] === 'biller',
    "ได้ {$r['mode']}" . ( $payload === '' ? ' (ไม่มี payload จึงถอยเป็น phone ถูกแล้ว)' : '' )
);

update_option( 'promptpay_qr_mode', $mode_backup );
echo "\n" . ( $fail === 0 ? 'ผ่านทั้งหมด' : "ไม่ผ่าน {$fail} ข้อ" ) . "\n";
exit( $fail === 0 ? 0 : 1 );
