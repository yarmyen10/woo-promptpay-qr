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
        register_setting( self::OPTION_GROUP, 'promptpay_slipok_key',       $text );
        register_setting( self::OPTION_GROUP, 'promptpay_slipok_branch_id', $text );
        register_setting( self::OPTION_GROUP, KShop_QR_Generator::OPTION_PAYLOAD, [
            'sanitize_callback' => [ self::class, 'sanitize_payload' ],
        ]);
    }

    /** payload ที่ก๊อปมามักมีช่องว่างหรือขึ้นบรรทัดติดมา ตัดออกให้ */
    public static function sanitize_payload( $value ): string {
        return preg_replace( '/\s+/', '', sanitize_text_field( (string) $value ) );
    }

    public static function render_page(): void {
        if ( ! current_user_can( 'manage_options' ) ) return;

        $mode    = get_option( 'promptpay_qr_mode', 'phone' );
        $payload = get_option( KShop_QR_Generator::OPTION_PAYLOAD, '' );
        ?>
        <div class="wrap">
            <h1>⚙️ JaiPay Settings</h1>
            <p class="description">QR payment + ตรวจสลิปอัตโนมัติ สำหรับ WooCommerce</p>

            <form method="post" action="options.php">
                <?php settings_fields( self::OPTION_GROUP ); ?>

                <h2>ช่องทางรับเงิน</h2>
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="promptpay_qr_mode">รูปแบบ QR</label></th>
                        <td>
                            <select id="promptpay_qr_mode" name="promptpay_qr_mode">
                                <option value="phone"  <?php selected( $mode, 'phone' ); ?>>PromptPay (เบอร์โทร)</option>
                                <option value="biller" <?php selected( $mode, 'biller' ); ?>>K-Shop / Thai QR (static payload)</option>
                            </select>
                            <p class="description">เลือกว่าจะสร้าง QR ด้วยวิธีไหน</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="promptpay_phone">เบอร์ PromptPay</label></th>
                        <td>
                            <input type="text" id="promptpay_phone" name="promptpay_phone"
                                   value="<?= esc_attr( get_option( 'promptpay_phone' ) ) ?>"
                                   placeholder="0812345678" class="regular-text" />
                            <p class="description">ใช้เมื่อเลือกรูปแบบ PromptPay</p>
                        </td>
                    </tr>
                </table>

                <h2>K-Shop / Thai QR</h2>
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="<?= esc_attr( KShop_QR_Generator::OPTION_PAYLOAD ) ?>">Static QR payload</label></th>
                        <td>
                            <textarea id="<?= esc_attr( KShop_QR_Generator::OPTION_PAYLOAD ) ?>"
                                      name="<?= esc_attr( KShop_QR_Generator::OPTION_PAYLOAD ) ?>"
                                      rows="5" class="large-text code"
                                      placeholder="00020101021102..."><?= esc_textarea( $payload ) ?></textarea>
                            <p class="description">
                                เอา payload จาก <strong>static QR ของร้านคุณเอง</strong> มาวางที่นี่
                                (สแกน QR ที่ธนาคารออกให้แล้วก๊อปข้อความที่ได้)
                                ปลั๊กอินจะแปลงเป็น dynamic QR แล้วแทรกยอดเงินให้อัตโนมัติ<br>
                                มี CRC ต่อท้ายมาด้วยก็ได้ ระบบตัดให้เอง — และช่องว่างจะถูกตัดออกอัตโนมัติ
                                <?php if ( $mode === 'biller' && $payload === '' ) : ?>
                                    <br><strong style="color:#b32d2e">⚠️ เลือกโหมด K-Shop ไว้แต่ยังไม่ได้วาง payload — ระบบจะถอยไปใช้ PromptPay</strong>
                                <?php endif; ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="promptpay_biller_id">Biller ID</label></th>
                        <td>
                            <input type="text" id="promptpay_biller_id" name="promptpay_biller_id"
                                   value="<?= esc_attr( get_option( 'promptpay_biller_id' ) ) ?>"
                                   class="regular-text" />
                            <p class="description">ไว้อ้างอิง/แสดงผลเท่านั้น — ข้อมูลผู้รับเงินที่ใช้จริงอยู่ใน payload ด้านบนแล้ว</p>
                        </td>
                    </tr>
                </table>

                <h2>ตรวจสลิปอัตโนมัติ (SlipOK)</h2>
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="promptpay_slipok_branch_id">Branch ID</label></th>
                        <td>
                            <input type="text" id="promptpay_slipok_branch_id" name="promptpay_slipok_branch_id"
                                   value="<?= esc_attr( get_option( 'promptpay_slipok_branch_id' ) ) ?>"
                                   class="regular-text" />
                            <p class="description">Branch ID ที่ใช้ใน URL — ดูได้จาก dashboard ของ slipok.com</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="promptpay_slipok_key">API Key</label></th>
                        <td>
                            <input type="text" id="promptpay_slipok_key" name="promptpay_slipok_key"
                                   value="<?= esc_attr( get_option( 'promptpay_slipok_key' ) ) ?>"
                                   class="regular-text" />
                            <p class="description">
                                ใช้กับ header <code>x-authorization</code> —
                                สมัครฟรีได้ที่ <a href="https://slipok.com" target="_blank">slipok.com</a>
                                (ฟรี 100 ครั้ง/เดือน) — ถ้าไม่ใส่ ระบบจะรอ Admin อนุมัติแทน
                            </p>
                        </td>
                    </tr>
                </table>

                <?php submit_button( 'บันทึกการตั้งค่า' ); ?>
            </form>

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
