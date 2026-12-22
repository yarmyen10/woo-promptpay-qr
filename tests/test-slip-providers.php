<?php
// php tests/test-slip-providers.php — ไม่ต้องมี WordPress
define( 'ABSPATH', __DIR__ );
require __DIR__ . '/../inc/class-slip-verify.php';

$V = 'JaiPay_Slip_Verify';
$failed = 0;
function check( string $name, $got, $want ): void {
    global $failed;
    $pass = $got === $want;
    $failed += $pass ? 0 : 1;
    echo ( $pass ? 'PASS ' : 'FAIL ' ) . $name . ( $pass ? '' : ' => ' . var_export( $got, true ) ) . PHP_EOL;
}

check( 'providers: ค่าเริ่มต้น',     $V::providers( 'slipok', '' ),        [ 'slipok' ] );
check( 'providers: มีสำรอง',        $V::providers( 'slip2go', 'slipok' ), [ 'slip2go', 'slipok' ] );
check( 'providers: ซ้ำ',            $V::providers( 'slipok', 'slipok' ),  [ 'slipok' ] );
check( 'providers: ค่าแปลก',        $V::providers( 'x', 'y' ),            [ 'slipok' ] );

$go = fn( ?int $http, $code, string $err = '' ) => $V::slip2go_outcome( $http, $code === null ? null : [ 'code' => $code ], $err );
check( 'go 200200', $go( 200, '200200' ), 'pass' );
check( 'go 200000', $go( 200, '200000' ), 'manual' );
foreach ( [ '200401', '200402', '200403', '200404', '200406', '200500', '200501' ] as $c ) check( "go $c", $go( 200, $c ), 'fail' );
check( 'go 200502', $go( 200, '200502' ), 'unavailable' );
foreach ( [ '401001' => 401, '401005' => 401, '429000' => 429, '500500' => 500 ] as $c => $h ) check( "go $c", $go( $h, (string) $c ), 'unavailable' );
check( 'go curl error',        $go( null, null, 'timeout' ), 'unavailable' );
check( 'go 503 ไม่มี body',     $go( 503, null ), 'unavailable' );
check( 'go 404 ไม่มี body',     $go( 404, null ), 'unavailable' );
check( 'go 200 body ไม่ใช่ JSON', $go( 200, null ), 'manual' );
check( 'go code แปลก',          $go( 200, '999999' ), 'manual' );

// SlipOK: key/URL ผิด โควตาหมด หรือล่ม = ใช้สำรองได้; สลิปไม่ผ่าน = ไม่ได้
$ok = fn( ?int $http, ?int $code = null, string $err = '' ) => $V::slipok_unavailable( $http, $code, $err );
check( 'ok 404',      $ok( 404 ), true );
check( 'ok 500',      $ok( 500 ), true );
check( 'ok timeout',  $ok( null, null, 'timeout' ), true );
foreach ( [ 1001, 1002, 1003, 1004, 1009 ] as $c ) check( "ok 400 code $c", $ok( 400, $c ), true );
check( 'ok 400 ผิดบัญชี 1014', $ok( 400, 1014 ), false );
check( 'ok 400 ไม่มี code',    $ok( 400 ), false );
check( 'ok 200',              $ok( 200 ), false );

$r = $V::slip2go_receiver( 'biller', 'KB1', 'ร้าน', '1234' );
check( 'recv biller', $r, [ 'accountType' => '03000', 'accountNameTH' => 'ร้าน', 'accountNumber' => '1234' ] );
check( 'recv biller ไม่มีชื่อ',  $V::slip2go_receiver( 'biller', 'KB1', '', '1' ), null );
check( 'recv biller ไม่มีเลข',  $V::slip2go_receiver( 'biller', 'KB1', 'ร้าน', '' ), null );
check( 'recv phone', $V::slip2go_receiver( 'phone', '0810000000', 'ร้าน', '' ), [ 'accountType' => '02001', 'accountNameTH' => 'ร้าน', 'accountNumber' => '0810000000' ] );
check( 'recv phone ไม่มีเบอร์',  $V::slip2go_receiver( 'phone', '', 'ร้าน', '9' ), null );

$store = [ 'R1' => [ 'order' => 1, 'bill' => 1, 'time' => 1 ] ];
check( 'ref ออเดอร์อื่น',     $V::transref_taken( $store, 'R1', 2, 1 ), true );
check( 'ref บิลอื่น',        $V::transref_taken( $store, 'R1', 1, 2 ), true );
check( 'ref re-verify เดิม', $V::transref_taken( $store, 'R1', 1, 1 ), false );
check( 'ref ว่าง',           $V::transref_taken( $store, '', 2, 1 ), false );
check( 'ref ใหม่',           $V::transref_taken( $store, 'R2', 2, 1 ), false );
exit( $failed ? 1 : 0 );
