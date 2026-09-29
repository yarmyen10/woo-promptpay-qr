# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

**JaiPay** — a WooCommerce payment plugin: shows a QR code, takes a slip upload, and verifies it
automatically through SlipOK. Supports two ways of producing the QR (PromptPay by phone number, or a
merchant's own K-Shop / Thai QR static payload).

It is meant to be reusable across sites. **No consuming site's identity may appear in the code** —
merchant name, phone, biller id and the K-Shop payload all live in settings.

## Architecture

Entry point `jaipay.php` bootstraps a singleton `JaiPay_Plugin::init()` that registers service classes
via `spl_autoload_register` (maps class names to `inc/class-*.php`).

```
JaiPay_Plugin
├── JaiPay_Settings     → Admin settings UI (Settings → JaiPay)
├── JaiPay_Assets       → Enqueue CSS/JS
├── JaiPay_Shortcode    → [jaipay_qr] → inc/templates/payment-form.php
├── JaiPay_Ajax         → AJAX slip upload handler
├── JaiPay_REST_API     → REST endpoints (see below)
└── JaiPay_Gateway      → WooCommerce WC_Payment_Gateway subclass

providers (ชื่อคงตามผู้ให้บริการ ไม่ใช่ชื่อปลั๊กอิน)
├── PromptPay_QR_Generator
└── KShop_QR_Generator
```

**HPOS compatible** — declares `custom_order_tables` feature support.

## Public API — call this, not the classes

```php
jaipay_qr( float $amount, array $ctx = [] ): array   // ['mode','target','url']
jaipay_qr_url( float $amount, array $ctx = [] ): string
jaipay_resolve( array $ctx = [] ): array             // ['mode','target'] ไม่สร้าง QR
```

`$ctx` รับ `mode` ('phone'|'biller'), `target`, `order_id` — ปล่อยว่างให้อ่านจาก setting

**ห้ามให้ธีมหรือปลั๊กอินอื่นเรียก `PromptPay_QR_Generator` / `KShop_QR_Generator` ตรงๆ**
หรือไปอ่าน option เองเพื่อเลือก provider — เคยเป็นแบบนั้นแล้วตรรกะซ้ำอยู่ 2 ที่ในธีม
เพิ่ม provider ตัวใหม่ให้แก้ที่ `jaipay_resolve()` + `jaipay_qr()` ที่เดียว

`jaipay_resolve()` ใช้ตอน snapshot ช่องทางไว้กับออเดอร์ (ยังไม่ต้องใช้รูป QR) —
ค่าที่ snapshot ต้องมาจากที่เดียวกับตอน render ไม่งั้นออเดอร์เก่าจะโชว์ QR ผิดช่องทาง

## REST Endpoints

**Namespace**: `/wp-json/jaipay/v1/` — และ `/wp-json/promptpay/v1/` ซึ่งเป็นชื่อเดิม
**ห้ามลบ namespace เก่า** มีของที่ยิงอยู่จริง (SPA ภายนอก + หน้า thank-you)

| Method | Path | Purpose |
|--------|------|---------|
| GET | `/config` | phone, slipok key/branch/endpoint, qr_mode, biller_id, kshop_payload |
| POST | `/config` | Update settings |
| GET | `/qr?amount=N` | Generate QR URL ตาม provider ที่ตั้งไว้ |
| POST | `/verify-slip` | Verify payment slip via SlipOK API |
| GET | `/slip/{id}/{bill}` | Retrieve slip object |

## ชื่อที่ห้ามเปลี่ยน

ค่าพวกนี้อยู่ในฐานข้อมูลหรือมีคนนอกเรียกอยู่ — เปลี่ยนแล้วของเก่าพัง ไม่ใช่แค่ดูไม่สวย

| ชื่อ | ทำไม |
|---|---|
| gateway id `promptpay_qr` | ถูกบันทึกเป็น `_payment_method` ของทุกออเดอร์ที่เคยสั่ง และ WooCommerce ตั้งชื่อ option `woocommerce_promptpay_qr_settings` จากค่านี้ |
| option `promptpay_*` | ค่าที่ร้านตั้งไว้แล้ว |
| AJAX action `promptpay_verify_slip` · nonce `promptpay_upload_slip` | หน้า checkout ของธีมเรียกอยู่ |
| REST namespace `promptpay/v1` | เพิ่มใหม่ได้ ลบไม่ได้ |

## Key Files

| File | Purpose |
|------|---------|
| `jaipay.php` | Bootstrap + public API (`jaipay_qr`, `jaipay_resolve`) |
| `inc/class-qr-generator.php` | PromptPay QR URL |
| `inc/class-kshop-qr-generator.php` | แปลง static K-Shop payload ของร้าน → dynamic QR + แทรกยอด + CRC |
| `inc/class-slip-verify.php` | เรียก SlipOK ตรวจรูปสลิป |
| `inc/class-gateway.php` | WooCommerce `WC_Payment_Gateway` subclass |
| `inc/templates/payment-form.php` | Shortcode HTML (QR + drag-drop upload) |
| `assets/js/jaipay.js` | Frontend: drag-drop, preview, AJAX submit |
| `tests/test-jaipay.php` | Regression test — รันบน WP จริง ดูหัวข้อถัดไป |

## Testing

```bash
php tests/test-jaipay.php /path/to/wordpress
```

เทสว่า QR ที่สร้างออกมาตรงกับ implementation เดิม byte ต่อ byte, fallback ทำงาน,
และ snapshot ของออเดอร์ชนะ setting ปัจจุบัน — **รันทุกครั้งที่แตะโค้ดสร้าง QR**

## Conventions

- AJAX ทุกตัวใช้ nonce (`wp_verify_nonce`)
- SlipOK API key เก็บใน WP options ห้าม hardcode
- เพิ่มฟีเจอร์: สร้าง `inc/class-*.php` ใหม่ + register ใน `JaiPay_Plugin::__construct()`
