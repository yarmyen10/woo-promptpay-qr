<?php
// php tests/test-slip-verify-flow.php — เรียก verify() ทั้งเส้นกับ SlipOK ปลอม ไม่ต้องมี WordPress
if ( PHP_SAPI === 'cli-server' ) {   // ตัวไฟล์นี้เองเป็น SlipOK ปลอม
    header( 'Content-Type: application/json' );
    echo json_encode( [ 'success' => true, 'data' => [
        'transRef' => 'T1', 'amount' => 1,
        'receiver' => [ 'proxy' => [ 'type' => 'MSISDN', 'value' => 'xxx-xxx-8799' ] ],
    ] ] );
    return;
}
define( 'ABSPATH', __DIR__ );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/jaipay-test-' . getmypid() );
$port    = 8123;
$options = [
    'promptpay_slipok_key'      => 'test-key',
    'promptpay_slipok_endpoint' => "http://127.0.0.1:$port/api/12345",
    'promptpay_phone'           => '0810008799',
];
function get_option( $name, $default = false ) { global $options; return $options[ $name ] ?? $default; }
function update_option( $name, $value ) { global $options; $options[ $name ] = $value; return true; }
function wp_mkdir_p( $dir ) { return is_dir( $dir ) || mkdir( $dir, 0777, true ); }
function wp_date( $format ) { return date( $format ); }
require __DIR__ . '/../inc/class-slip-verify.php';

$server = proc_open( [ PHP_BINARY, '-S', "127.0.0.1:$port", __FILE__ ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
for ( $i = 0; $i < 50 && ! @fsockopen( '127.0.0.1', $port ); $i++ ) usleep( 100000 );

$img = tempnam( sys_get_temp_dir(), 's' );
file_put_contents( $img, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' ) );

$failed = 0;
foreach ( [ 'ยอดพอ = ผ่าน' => [ 1.0, true ], 'ยอดขาด = ไม่ผ่าน' => [ 2.0, false ] ] as $name => [ $amount, $want ] ) {
    try {
        $got = ( new JaiPay_Slip_Verify() )->verify( $img, $amount, null, 0, 1 )['success'];
    } catch ( Throwable $e ) {
        $got = get_class( $e ) . ': ' . $e->getMessage();
    }
    $pass = $got === $want;
    $failed += $pass ? 0 : 1;
    echo ( $pass ? 'PASS ' : 'FAIL ' ) . 'slipok ' . $name . ( $pass ? '' : ' => ' . var_export( $got, true ) ) . PHP_EOL;
}
proc_terminate( $server );
unlink( $img );
exit( $failed ? 1 : 0 );
