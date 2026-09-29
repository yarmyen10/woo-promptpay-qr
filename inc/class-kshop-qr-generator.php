<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * KShop_QR_Generator
 *
 * สร้าง dynamic K-Shop QR โดยเอา static payload ของร้านมาเปลี่ยน initiation 11→12
 * แทรก tag 54 (amount) แล้ว recalculate CRC — ไม่ rebuild จาก scratch เพื่อรักษา
 * structure ของ K-Shop ไว้ครบถ้วน
 *
 * payload ของร้านเก็บใน option 'jaipay_kshop_payload' ไม่ได้ฝังในโค้ด
 * เพราะในนั้นมีชื่อร้านและ biller id ของบัญชีผู้ใช้ — ฝังไว้แล้วใครติดตั้งต่อ
 * เงินจะวิ่งเข้าบัญชีเจ้าของโค้ด
 */
class KShop_QR_Generator {

    public const OPTION_PAYLOAD = 'jaipay_kshop_payload';

    private const QR_API = 'https://api.qrserver.com/v1/create-qr-code/';

    /**
     * @param string $biller_id ไม่ใช้ — ข้อมูลผู้รับเงินอยู่ใน payload ทั้งหมดแล้ว
     *                          คงพารามิเตอร์ไว้ให้ signature ตรงกับ PromptPay_QR_Generator
     * @param float  $amount    ยอดเงิน THB
     * @param string $ref       ยังไม่ใช้ เผื่อใส่ tag 62 (reference) ในอนาคต
     * @return string           URL รูป QR — คืนค่าว่างถ้าร้านยังไม่ได้ตั้ง payload
     */
    public static function generate( string $biller_id, float $amount, string $ref = '' ): string {
        $base = self::base_payload();
        if ( $base === '' ) {
            return '';
        }

        // static → dynamic
        $payload = str_replace( '010211', '010212', $base );

        // แทรก tag 54 (amount) ก่อน tag 58 (country)
        $amount_str = number_format( $amount, 2, '.', '' );
        $amount_tlv = '54' . str_pad( strlen( $amount_str ), 2, '0', STR_PAD_LEFT ) . $amount_str;
        $payload    = str_replace( '5802TH', $amount_tlv . '5802TH', $payload );

        // คำนวณ CRC ใหม่
        $crc      = self::crc16( $payload );
        $payload .= strtoupper( str_pad( dechex( $crc ), 4, '0', STR_PAD_LEFT ) );

        return add_query_arg( [ 'size' => '300x300', 'data' => $payload ], self::QR_API );
    }

    /**
     * payload ของร้านที่พร้อมต่อ CRC — คือตัดค่า CRC เดิมออกแล้ว เหลือลงท้ายด้วย '6304'
     *
     * ร้านมักก๊อป payload เต็มใบมาจาก QR ของตัวเอง (มี CRC 4 ตัวท้าย) จึงตัดให้เอง
     * ponytail: ไม่ได้ parse TLV ทั้งสาย แค่หา '6304' ตัวท้ายแล้วตัด — พอสำหรับ Thai QR
     * ที่ tag 63 อยู่ท้ายสุดตามสเปก ถ้าเจอ payload ที่ผิดสเปกจะได้ QR ที่สแกนไม่ผ่าน
     * ไม่ใช่ข้อมูลผิดพลาดเงียบๆ
     */
    private static function base_payload(): string {
        $raw = trim( (string) get_option( self::OPTION_PAYLOAD, '' ) );
        if ( $raw === '' ) {
            return '';
        }

        $raw = preg_replace( '/\s+/', '', $raw );

        $pos = strrpos( $raw, '6304' );
        return $pos === false ? $raw : substr( $raw, 0, $pos + 4 );
    }

    /**
     * ร้านตั้ง payload ไว้แล้วหรือยัง — ใช้เช็คก่อนเสนอโหมด K-Shop
     */
    public static function is_configured(): bool {
        return self::base_payload() !== '';
    }

    private static function crc16( string $data ): int {
        $crc = 0xFFFF;
        for ( $i = 0; $i < strlen( $data ); $i++ ) {
            $crc ^= ( ord( $data[ $i ] ) << 8 );
            for ( $j = 0; $j < 8; $j++ ) {
                $crc = ( $crc & 0x8000 ) ? ( ( $crc << 1 ) ^ 0x1021 ) : ( $crc << 1 );
                $crc &= 0xFFFF;
            }
        }
        return $crc;
    }
}
