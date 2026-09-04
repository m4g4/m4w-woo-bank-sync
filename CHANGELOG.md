# Changelog

## 1.1.1
- Deduplicate email notifications — same error now sent only once
- Deduplicate event log — same event no longer shown multiple times in admin table
- Remove "Vymazať udalosti" button (events auto-managed with 100-item cap)
- Fix unmatched payment detection to require exact amount match instead of greater-than-or-equal

## 1.1.0
- Moved plugin submenu from Settings to WooCommerce menu
- Added per-event email notifications (wrong amount, unmatched payment, matched) with toggle, subject and body customization

## 1.0.1
- Changed bootstrap from `plugins_loaded` to `woocommerce_loaded` for reliable WooCommerce dependency
- Removed unnecessary `function_exists` guard and `did_action` check
