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
exit( $failed ? 1 : 0 );
