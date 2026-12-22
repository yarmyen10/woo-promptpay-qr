<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Class JaiPay_Settings
 * Admin Settings Page: Settings → JaiPay
 *
 * ตั้งค่าได้ครบจากหน้านี้โดยไม่ต้องมีแอดมินภายนอก — เป็นเงื่อนไขให้เอาปลั๊กอินไปใช้ที่อื่นได้
 * ค่าเดียวกันแก้ผ่าน REST /config ได้ด้วย (ระบบที่มีหน้าแอดมินของตัวเองใช้ทางนั้น)
 *
 * ชื่อ option ยังเป็น promptpay_* ตามเดิม ตั้งใจไม่เปลี่ยน — เป็นค่าที่บันทึกไว้แล้ว
 * และไม่มีใครเห็น เปลี่ยนแล้วเสียของที่ตั้งไว้โดยไม่ได้อะไรกลับมา
 */
class JaiPay_Settings {

    private const OPTION_GROUP = 'jaipay_group';

    public static function register(): void {
        add_action( 'admin_menu', [ self::class, 'add_menu' ] );
        add_action( 'admin_init', [ self::class, 'register_options' ] );
        add_action( 'wp_ajax_jaipay_test_provider', [ self::class, 'test_provider' ] );
    }

    public static function add_menu(): void {
        add_options_page(
            'JaiPay Settings',
            'JaiPay',
            'manage_options',
            'jaipay-settings',
            [ self::class, 'render_page' ]
        );
    }

    public static function register_options(): void {
        $text = [ 'sanitize_callback' => 'sanitize_text_field' ];

        register_setting( self::OPTION_GROUP, 'promptpay_phone',            $text );
        register_setting( self::OPTION_GROUP, 'promptpay_qr_mode',          $text );
        register_setting( self::OPTION_GROUP, 'promptpay_biller_id',        $text );
        register_setting( self::OPTION_GROUP, 'promptpay_slipok_endpoint',      [ 'sanitize_callback' => 'esc_url_raw' ] );
        register_setting( self::OPTION_GROUP, 'jaipay_slip_primary',           $text );
        register_setting( self::OPTION_GROUP, 'jaipay_slip_backup',            [ 'sanitize_callback' => [ self::class, 'sanitize_backup' ] ] );
        register_setting( self::OPTION_GROUP, 'jaipay_slip2go_url',            [ 'sanitize_callback' => 'esc_url_raw' ] );
        register_setting( self::OPTION_GROUP, 'jaipay_slip2go_account_name',   $text );
        register_setting( self::OPTION_GROUP, 'jaipay_slip2go_account_number', $text );
        foreach ( [ 'promptpay_slipok_key', 'jaipay_slip2go_secret' ] as $option ) {
            // ช่อง key ส่งมาว่างเสมอถ้าไม่ได้เปลี่ยน — ว่าง = คงค่าเดิม (ล้างค่าทำผ่าน REST /config)
            register_setting( self::OPTION_GROUP, $option, [
                'sanitize_callback' => fn( $value ) => trim( (string) $value ) !== ''
                    ? sanitize_text_field( (string) $value )
                    : (string) get_option( $option, '' ),
            ]);
        }
        register_setting( self::OPTION_GROUP, KShop_QR_Generator::OPTION_PAYLOAD, [
            'sanitize_callback' => [ self::class, 'sanitize_payload' ],
        ]);
    }

    /** payload ที่ก๊อปมามักมีช่องว่างหรือขึ้นบรรทัดติดมา ตัดออกให้ */
    public static function sanitize_payload( $value ): string {
        return preg_replace( '/\s+/', '', sanitize_text_field( (string) $value ) );
    }

    /** ตัวสำรองต้องไม่ซ้ำกับตัวหลัก (ตัวหลักถูกบันทึกก่อนตามลำดับ register) */
    public static function sanitize_backup( $value ): string {
        $value = sanitize_text_field( (string) $value );
        return $value === get_option( 'jaipay_slip_primary', 'slipok' ) ? '' : $value;
    }

    /** ปุ่มทดสอบการเชื่อมต่อ — ใช้ค่าที่บันทึกไว้ ไม่เสียโควตาตรวจสลิป */
    public static function test_provider(): void {
        check_ajax_referer( 'jaipay_test_provider', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'ไม่มีสิทธิ์', 403 );

        if ( ( $_POST['provider'] ?? '' ) === 'slip2go' ) {
            $uri     = rtrim( (string) get_option( 'jaipay_slip2go_url', '' ), '/' ) . '/api/account/info';
            $secret  = (string) get_option( 'jaipay_slip2go_secret', '' );
            $headers = [ 'Authorization' => 'Bearer ' . $secret ];
        } else {
            $secret   = (string) get_option( 'promptpay_slipok_key', '' );
            $endpoint = (string) get_option( 'promptpay_slipok_endpoint', '' ) ?: JaiPay_Slip_Verify::SLIPOK_API_DEFAULT;
            $uri      = JaiPay_Slip_Verify::slipok_url( $endpoint, (string) get_option( 'promptpay_slipok_branch_id', $secret ) ) . '/quota';
            $headers  = [ 'x-authorization' => $secret ];
        }
        if ( $secret === '' || stripos( $uri, 'https://' ) !== 0 ) wp_send_json_error( 'กรอก URL (https) และ key แล้วบันทึกก่อน' );

        $response = wp_remote_get( $uri, [ 'headers' => $headers, 'timeout' => 20 ] );
        if ( is_wp_error( $response ) ) wp_send_json_error( 'เชื่อมต่อไม่ได้: ' . $response->get_error_message() );

        $code = wp_remote_retrieve_response_code( $response );
        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        $text = 'HTTP ' . $code . ' ' . ( $body['message'] ?? '' ) . ' ' . ( isset( $body['data'] ) ? wp_json_encode( $body['data'], JSON_UNESCAPED_UNICODE ) : '' );
        $code === 200 && is_array( $body ) ? wp_send_json_success( $text ) : wp_send_json_error( $text );
    }

    public static function render_page(): void {
        if ( ! current_user_can( 'manage_options' ) ) return;

        $mode    = get_option( 'promptpay_qr_mode', 'phone' );
        $payload = get_option( KShop_QR_Generator::OPTION_PAYLOAD, '' );
        $primary = get_option( 'jaipay_slip_primary', 'slipok' );
        $backup  = get_option( 'jaipay_slip_backup', '' );
        // ช่อง API โชว์ URL เต็มที่ใช้จริง รวมเลขสาขาที่เคยบันทึกแยกไว้
        $endpoint = (string) get_option( 'promptpay_slipok_endpoint', '' );
        $branch   = (string) get_option( 'promptpay_slipok_branch_id', '' );
        $slipok   = $endpoint === '' && $branch === '' ? '' : JaiPay_Slip_Verify::slipok_url( $endpoint ?: JaiPay_Slip_Verify::SLIPOK_API_DEFAULT, $branch );
        ?>
        <div class="wrap">
            <h1>⚙️ JaiPay Settings</h1>
            <p class="description">QR payment + ตรวจสลิปอัตโนมัติ สำหรับ WooCommerce</p>

            <form method="post" action="options.php" id="jaipay-form">
                <?php settings_fields( self::OPTION_GROUP ); ?>

                <details <?php echo get_option( 'promptpay_phone' ) || $payload ? '' : 'open'; ?>>
                    <summary><strong style="font-size:1.2em">1. ช่องทางรับเงิน</strong></summary>
                    <table class="form-table">
                        <tr>
                            <th scope="row">รูปแบบ QR</th>
                            <td>
                                <label><input type="radio" name="promptpay_qr_mode" value="phone" <?php checked( $mode, 'phone' ); ?>> PromptPay (เบอร์โทร)</label><br>
                                <label><input type="radio" name="promptpay_qr_mode" value="biller" <?php checked( $mode, 'biller' ); ?>> K-Shop / Thai QR</label>
                                <?php if ( $mode === 'biller' && $payload === '' ) : ?>
                                    <p><strong style="color:#b32d2e">⚠️ เลือก K-Shop ไว้แต่ยังไม่ได้วาง payload — ระบบจะถอยไปใช้ PromptPay</strong></p>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr data-mode="phone">
                            <th scope="row"><label for="promptpay_phone">เบอร์ PromptPay</label></th>
                            <td><input type="text" id="promptpay_phone" name="promptpay_phone" value="<?php echo esc_attr( get_option( 'promptpay_phone' ) ); ?>" placeholder="0812345678" class="regular-text"></td>
                        </tr>
                        <tr data-mode="biller">
                            <th scope="row"><label for="<?php echo esc_attr( KShop_QR_Generator::OPTION_PAYLOAD ); ?>">QR payload ของร้าน</label></th>
                            <td>
                                <textarea id="<?php echo esc_attr( KShop_QR_Generator::OPTION_PAYLOAD ); ?>" name="<?php echo esc_attr( KShop_QR_Generator::OPTION_PAYLOAD ); ?>" rows="4" class="large-text code" placeholder="00020101021102..."><?php echo esc_textarea( $payload ); ?></textarea>
                                <p class="description">สแกน static QR ที่ธนาคารออกให้ร้านคุณ แล้ววางข้อความที่ได้ ระบบแทรกยอดเงินให้เอง</p>
                            </td>
                        </tr>
                        <tr data-mode="biller">
                            <th scope="row"><label for="promptpay_biller_id">รหัสร้าน K-Shop</label></th>
                            <td>
                                <input type="text" id="promptpay_biller_id" name="promptpay_biller_id" value="<?php echo esc_attr( get_option( 'promptpay_biller_id' ) ); ?>" class="regular-text">
                                <p class="description">แสดงใต้ QR และใช้เช็กว่าสลิปโอนเข้าร้านนี้</p>
                            </td>
                        </tr>
                    </table>
                </details>

                <h2>2. ตรวจสลิปอัตโนมัติ</h2>
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="jaipay_slip_primary">ตัวหลัก</label></th>
                        <td>
                            <select id="jaipay_slip_primary" name="jaipay_slip_primary">
                                <option value="slipok"  <?php selected( $primary, 'slipok' ); ?>>SlipOK</option>
                                <option value="slip2go" <?php selected( $primary, 'slip2go' ); ?>>Slip2Go</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="jaipay_slip_backup">ตัวสำรอง</label></th>
                        <td>
                            <select id="jaipay_slip_backup" name="jaipay_slip_backup">
                                <option value="">ไม่ใช้</option>
                                <option value="slipok"  <?php selected( $backup, 'slipok' ); ?>>SlipOK</option>
                                <option value="slip2go" <?php selected( $backup, 'slip2go' ); ?>>Slip2Go</option>
                            </select>
                            <p class="description">ใช้ตัวสำรองเมื่อตัวหลักใช้งานไม่ได้เท่านั้น สลิปที่ไม่ผ่านจะไม่ถูกส่งไปตรวจซ้ำ</p>
                        </td>
                    </tr>
                </table>

                <div id="jaipay-cards">
                    <div data-provider="slipok">
                        <h3>SlipOK <span class="description jaipay-role"></span></h3>
                        <table class="form-table">
                            <tr>
                                <th scope="row"><label for="promptpay_slipok_endpoint">API</label></th>
                                <td><input type="url" id="promptpay_slipok_endpoint" name="promptpay_slipok_endpoint" value="<?php echo esc_attr( $slipok ); ?>" class="regular-text" placeholder="<?php echo esc_attr( JaiPay_Slip_Verify::SLIPOK_API_DEFAULT . '12345' ); ?>"></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="promptpay_slipok_key">API Key</label></th>
                                <td><input type="password" id="promptpay_slipok_key" name="promptpay_slipok_key" value="" autocomplete="new-password" class="regular-text" placeholder="<?php echo get_option( 'promptpay_slipok_key' ) ? esc_attr( 'บันทึกแล้ว (เว้นว่าง = ใช้ค่าเดิม)' ) : ''; ?>"></td>
                            </tr>
                        </table>
                        <p><button type="button" class="button" data-test="slipok">ทดสอบการเชื่อมต่อ</button> <span role="status"></span></p>
                    </div>
                    <div data-provider="slip2go">
                        <h3>Slip2Go <span class="description jaipay-role"></span></h3>
                        <table class="form-table">
                            <tr>
                                <th scope="row"><label for="jaipay_slip2go_url">API URL</label></th>
                                <td><input type="url" id="jaipay_slip2go_url" name="jaipay_slip2go_url" value="<?php echo esc_attr( get_option( 'jaipay_slip2go_url' ) ); ?>" class="regular-text" placeholder="https://"><p class="description">คัดลอกจาก dashboard ของ Slip2Go</p></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="jaipay_slip2go_secret">Secret key</label></th>
                                <td><input type="password" id="jaipay_slip2go_secret" name="jaipay_slip2go_secret" value="" autocomplete="new-password" class="regular-text" placeholder="<?php echo get_option( 'jaipay_slip2go_secret' ) ? esc_attr( 'บันทึกแล้ว (เว้นว่าง = ใช้ค่าเดิม)' ) : ''; ?>"></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="jaipay_slip2go_account_name">ชื่อบัญชีผู้รับ</label></th>
                                <td><input type="text" id="jaipay_slip2go_account_name" name="jaipay_slip2go_account_name" value="<?php echo esc_attr( get_option( 'jaipay_slip2go_account_name' ) ); ?>" class="regular-text"></td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="jaipay_slip2go_account_number">เลขบัญชีผู้รับ</label></th>
                                <td>
                                    <input type="text" id="jaipay_slip2go_account_number" name="jaipay_slip2go_account_number" value="<?php echo esc_attr( get_option( 'jaipay_slip2go_account_number' ) ); ?>" class="regular-text">
                                    <p class="description">ระบบเลือกประเภทบัญชีตามรูปแบบ QR ร้าน K-Shop ต้องกรอกทั้งชื่อและเลขบัญชี ไม่งั้นสลิปจะรอเจ้าหน้าที่ตรวจ</p>
                                </td>
                            </tr>
                        </table>
                        <p><button type="button" class="button" data-test="slip2go">ทดสอบการเชื่อมต่อ</button> <span role="status"></span></p>
                    </div>
                </div>

                <?php submit_button( 'บันทึกการตั้งค่า' ); ?>
            </form>
            <script>
            (function () {
                const form = document.getElementById('jaipay-form');
                const primary = form.jaipay_slip_primary, backup = form.jaipay_slip_backup;
                const cards = document.getElementById('jaipay-cards');
                function update() {
                    Array.from(backup.options).forEach(o => o.disabled = o.value === primary.value);
                    if (backup.value === primary.value) backup.value = '';
                    cards.querySelectorAll('[data-provider]').forEach(card => {
                        const id = card.dataset.provider;
                        card.hidden = id !== primary.value && id !== backup.value;
                        card.querySelector('.jaipay-role').textContent = id === primary.value ? 'ตัวหลัก' : 'ตัวสำรอง';
                    });
                    cards.prepend(cards.querySelector('[data-provider="' + primary.value + '"]'));
                    const mode = form.querySelector('[name=promptpay_qr_mode]:checked');
                    form.querySelectorAll('[data-mode]').forEach(row => row.hidden = !!mode && row.dataset.mode !== mode.value);
                }
                form.addEventListener('change', update);
                update();
                form.querySelectorAll('[data-test]').forEach(button => button.addEventListener('click', () => {
                    const out = button.nextElementSibling;
                    out.textContent = 'กำลังทดสอบ...';
                    fetch(ajaxurl, { method: 'POST', body: new URLSearchParams({
                        action: 'jaipay_test_provider', provider: button.dataset.test,
                        nonce: <?php echo wp_json_encode( wp_create_nonce( 'jaipay_test_provider' ) ); ?>,
                    }) })
                        .then(r => r.json())
                        .then(r => out.textContent = (r.success ? '✅ ' : '❌ ') + r.data)
                        .catch(() => out.textContent = '❌ เรียกเซิร์ฟเวอร์ไม่สำเร็จ');
                }));
            })();
            </script>

            <hr>
            <h3>📋 Shortcode</h3>
            <table class="widefat" style="max-width:640px;">
                <thead><tr><th>Shortcode</th><th>การทำงาน</th></tr></thead>
                <tbody>
                    <tr>
                        <td><code>[jaipay_qr]</code></td>
                        <td>ดึงยอดจาก WooCommerce Cart และเลือก provider ตามที่ตั้งค่าไว้</td>
                    </tr>
                    <tr>
                        <td><code>[jaipay_qr phone="0812345678" amount="500"]</code></td>
                        <td>บังคับใช้ PromptPay ด้วยเบอร์และยอดที่ระบุ</td>
                    </tr>
                    <tr>
                        <td><code>[promptpay_qr]</code></td>
                        <td>ชื่อเดิมก่อนเปลี่ยนเป็น JaiPay — ยังใช้ได้เหมือนกันทุกอย่าง</td>
                    </tr>
                </tbody>
            </table>

            <h3>🔌 เรียกจากโค้ด</h3>
            <p>
                ธีมหรือปลั๊กอินอื่นเรียก <code>jaipay_qr_url( float $amount, array $ctx = [] )</code>
                ไม่ต้องรู้ว่ามี provider กี่ตัวหรือเก็บค่าไว้ใน option ไหน
            </p>
        </div>
        <?php
    }
}
