<?php
/**
 * เทสด่านกั้นก่อนรับสลิป (jaipay_slip_reject_reason) — รันกับ WordPress จริงบน Local เท่านั้น
 *
 *   php tests/test-ajax-guard.php /path/to/wordpress
 *
 * สร้างออเดอร์ + ผู้ใช้ชั่วคราว แล้วลบทิ้ง (force) ตอนจบเสมอ
 * JAIPAY_TEST_NO_GUARD=1 = จำลองโค้ดเดิมที่ไม่มีด่าน (เคสที่ต้องปฏิเสธต้อง FAIL)
 */

$wp_root = rtrim( $argv[1] ?? getenv( 'JAIPAY_TEST_WP' ) ?: '', '/\\' );
if ( $wp_root === '' || ! file_exists( $wp_root . '/wp-load.php' ) ) {
    fwrite( STDERR, "usage: php tests/test-ajax-guard.php /path/to/wordpress\n" );
    exit( 2 );
}

$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'jaonaichan-local-fixed.local';
$_SERVER['HTTPS']     = 'on';
define( 'WP_USE_THEMES', false );
if ( $db_host = getenv( 'JAIPAY_TEST_DB_HOST' ) ) define( 'DB_HOST', $db_host );
require $wp_root . '/wp-load.php';

if ( ! str_ends_with( (string) wp_parse_url( home_url(), PHP_URL_HOST ), '.local' ) ) {
    fwrite( STDERR, "refuse: home_url is not a .local site\n" );
    exit( 2 );
}

require_once __DIR__ . '/../inc/ajax-guard.php';
$guard = getenv( 'JAIPAY_TEST_NO_GUARD' ) ? fn() => null : 'jaipay_slip_reject_reason';
echo 'guard from: ' . ( new ReflectionFunction( 'jaipay_slip_reject_reason' ) )->getFileName() . PHP_EOL;

$fail = 0;
function check( string $name, bool $ok, string $detail = '' ): void {
    global $fail;
    if ( ! $ok ) $fail++;
    printf( "%s %s%s\n", $ok ? '  PASS' : '  FAIL', $name, $detail !== '' ? "  ($detail)" : '' );
}

$orders = [];
$other  = 0;
try {
    $me    = get_user_by( 'login', 'e2e_customer' ) ?: throw new RuntimeException( 'user e2e_customer not found' );
    $admin = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] )[0] ?? 0;
    if ( ! $admin ) throw new RuntimeException( 'no administrator user' );
    remove_action( 'user_register', 'jaonaichan_block_new_user_register', 1 );   // ธีมลบ user ที่สร้างนอก wp-admin แล้ว exit
    $other = wp_insert_user( [ 'user_login' => 'jaipay_guard_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password( 24 ), 'role' => 'customer' ] );
    if ( is_wp_error( $other ) ) throw new RuntimeException( $other->get_error_message() );

    $make = function ( int $customer, string $status ) use ( &$orders ): int {
        $o = wc_create_order( [ 'customer_id' => $customer ] );
        $o->set_status( $status );
        $o->save();
        $orders[] = $o->get_id();
        if ( wc_get_order( $o->get_id() )->get_status() !== $status ) throw new RuntimeException( "status $status not registered" );
        return $o->get_id();
    };
    $mine_pp1   = $make( $me->ID, 'pending-payment-1' );
    $mine_paid1 = $make( $me->ID, 'paid-1' );
    $mine_wv2   = $make( $me->ID, 'wait-verify-2' );
    $others_pp1 = $make( $other, 'pending-payment-1' );
    $mine_wt    = $make( $me->ID, 'waiting-transfer' );

    $as = function ( int $user, int $order_id, int $bill ) use ( $guard ): ?string {
        wp_set_current_user( $user );
        return $guard( $order_id, $bill );
    };

    check( 'own order pending-payment-1 bill 1 allowed', $as( $me->ID, $mine_pp1, 1 ) === null );
    check( 'own order wait-verify-2 bill 2 allowed',     $as( $me->ID, $mine_wv2, 2 ) === null );
    check( 'admin allowed on someone else\'s order',      $as( $admin, $others_pp1, 1 ) === null );
    check( 'other customer\'s order rejected',            $as( $me->ID, $others_pp1, 1 ) !== null );
    check( 'logged out rejected',                         $as( 0, $mine_pp1, 1 ) !== null );
    check( 'paid-1 bill 1 rejected',                      $as( $me->ID, $mine_paid1, 1 ) !== null );
    check( 'pending-payment-1 but bill 2 rejected',       $as( $me->ID, $mine_pp1, 2 ) !== null );
    check( 'bill 3 rejected',                             $as( $me->ID, $mine_pp1, 3 ) !== null );
    check( 'own waiting-transfer (old pre-bill-1 status) bill 1 allowed', $as( $me->ID, $mine_wt, 1 ) === null );
    check( 'waiting-transfer but bill 2 rejected',        $as( $me->ID, $mine_wt, 2 ) !== null );
    check( 'missing order rejected',                     $as( $me->ID, 0, 1 ) !== null );
    check( 'no nopriv registration', ! str_contains( file_get_contents( __DIR__ . '/../inc/class-ajax.php' ), 'wp_ajax_nopriv_' ) );
} catch ( Throwable $e ) {
    check( 'setup', false, $e->getMessage() );
} finally {
    wp_set_current_user( 0 );
    foreach ( $orders as $id ) {
        if ( $o = wc_get_order( $id ) ) $o->delete( true );
    }
    if ( $other ) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user( $other );
    }
}

echo $fail ? "$fail FAILED\n" : "all passed\n";
exit( $fail ? 1 : 0 );
