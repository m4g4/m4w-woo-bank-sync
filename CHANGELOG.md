# Changelog

## 1.1.0
- Moved plugin submenu from Settings to WooCommerce menu
- Added per-event email notifications (wrong amount, unmatched payment, matched) with toggle, subject and body customization

## 1.0.1
- Changed bootstrap from `plugins_loaded` to `woocommerce_loaded` for reliable WooCommerce dependency
- Removed unnecessary `function_exists` guard and `did_action` check
