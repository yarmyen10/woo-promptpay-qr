<?php
// php tests/test-slip-amount.php — ไม่ต้องมี WordPress
define( 'ABSPATH', __DIR__ );
require __DIR__ . '/../inc/class-slip-verify.php';

$cases = [
    'พอดี'           => [ [ 'amount' => 100 ],      100.0,  true,  '' ],
    'ทศนิยมคลาด'     => [ [ 'amount' => 0.3 ],      0.1 + 0.2, true, '' ],
    'เกิน'           => [ [ 'amount' => 150.5 ],    100.0,  true,  'โอนเกิน 50.50 บาท' ],
    'ขาด 1 สตางค์'   => [ [ 'amount' => 99.99 ],    100.0,  false, '' ],
    'ไม่มียอด'       => [ [],                       100.0,  false, '' ],
];
$failed = 0;
foreach ( $cases as $name => [ $data, $expected, $ok, $note ] ) {
    $r = JaiPay_Slip_Verify::check_amount( $data, $expected );
    $pass = $r['success'] === $ok && ( $r['note'] ?? '' ) === $note;
    $failed += $pass ? 0 : 1;
    echo ( $pass ? 'PASS ' : 'FAIL ' ) . $name . PHP_EOL;
}

// เบอร์ผู้รับบนสลิป: SlipOK ปิดเลขบางส่วน ("xxx-xxx-5678") — เบอร์ร้านสมมติ 0812345678
$phones = [
    'ปิดเลข ตรง 4 หลักท้าย'     => [ 'xxx-xxx-5678',    true ],
    'ปิดเลข คนละเบอร์'          => [ 'xxx-xxx-8799',    false ],
    'เบอร์เต็ม'                 => [ '0812345678',      true ],
    'รหัสประเทศ 66'             => [ '66812345678',     true ],
    'รหัสประเทศ +66 มีขีด'       => [ '+66-81-234-5678', true ],
    'เบอร์เต็ม คนละเบอร์'        => [ '0899999999',      false ],
    'เห็นแค่ 3 หลัก'            => [ 'xxx-xxx-x678',    false ],
    'ว่าง'                      => [ '',                false ],
];
foreach ( $phones as $name => [ $slip, $ok ] ) {
    $pass = JaiPay_Slip_Verify::phones_match( '081-234-5678', $slip ) === $ok;
    $failed += $pass ? 0 : 1;
    echo ( $pass ? 'PASS ' : 'FAIL ' ) . 'phone: ' . $name . PHP_EOL;
}
$pass = JaiPay_Slip_Verify::phones_match( '', 'xxx-xxx-5678' ) === false;   // ร้านยังไม่ตั้งเบอร์
$failed += $pass ? 0 : 1;
echo ( $pass ? 'PASS ' : 'FAIL ' ) . 'phone: เบอร์ร้านว่าง' . PHP_EOL;

// สลิป Biller: SlipOK ปิดเลขผู้รับ รหัสร้าน K-Shop อยู่ใน ref1 — รหัสสมมติ
$masked = [ "type" => "BILLERID", "value" => "XXXXXXXXXXX1501" ];
$billers = [
    "K-Shop ref1 ตรงร้าน"         => [ [ "ref1" => "KB000000000001", "receiver" => [ "proxy" => $masked ] ], true ],
    "ref1 ตัวพิมพ์เล็ก"            => [ [ "ref1" => "kb000000000001", "receiver" => [ "proxy" => $masked ] ], true ],
    "ref1 ร้านอื่น เลขท้ายเดียวกัน" => [ [ "ref1" => "KB000000000002", "receiver" => [ "proxy" => $masked ] ], false ],
    "ref1 ว่าง"                  => [ [ "ref1" => "",               "receiver" => [ "proxy" => $masked ] ], false ],
    "ไม่มี ref1"                  => [ [ "receiver" => [ "proxy" => $masked ] ], false ],
    "Biller ID เต็มตรงกัน"         => [ [ "receiver" => [ "proxy" => [ "type" => "BILLERID", "value" => "KB000000000001" ] ] ], true ],
];
foreach ( $billers as $name => [ $data, $ok ] ) {
    $pass = JaiPay_Slip_Verify::biller_match( "KB000000000001", $data ) === $ok;
    $failed += $pass ? 0 : 1;
    echo ( $pass ? "PASS " : "FAIL " ) . "biller: " . $name . PHP_EOL;
}

// URL ของ SlipOK: ปลั๊กอินต่อ branch id เอง แม้ endpoint จะมีเลขสาขาติดมาแล้ว
$base  = "https://api.slipok.com/api/line/apikey";
$urls  = [
    "endpoint ปกติ"            => [ "$base/", "84301" ],
    "ไม่มี / ท้าย"               => [ $base, "84301" ],
    "เลขสาขาติดมาแล้ว"          => [ "$base/84301", "84301" ],
    "เลขสาขาติดมา มี / ท้าย"     => [ "$base/84301/", "84301" ],
    "เลขสาขาเก่าค้าง"            => [ "$base/67642", "84301" ],
];
foreach ( $urls as $name => [ $endpoint, $branch ] ) {
    $pass = JaiPay_Slip_Verify::slipok_url( $endpoint, $branch ) === "$base/84301";
    $failed += $pass ? 0 : 1;
    echo ( $pass ? "PASS " : "FAIL " ) . "url: " . $name . PHP_EOL;
}
$pass = JaiPay_Slip_Verify::slipok_url( "$base/84301", "" ) === "$base/84301/"; // ไม่ตั้ง branch: ไม่ตัดอะไร (เหมือนเดิม)
$failed += $pass ? 0 : 1;
echo ( $pass ? "PASS " : "FAIL " ) . "url: ไม่มี branch id" . PHP_EOL;
exit( $failed ? 1 : 0 );
