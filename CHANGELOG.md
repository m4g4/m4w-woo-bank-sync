# Changelog

## 1.3.0
- Added "História skenovania (dní)" setting: how many days into the past the sync scans the bank account. Default 7 days, configurable as an integer between 1 and 3650.

## 1.2.0
- Added `m4w_bank_sync_handle_transaction` filter, fired per transaction. The callback does whatever it needs with the transaction itself and only returns `true` if it handled it; the plugin then skips the transaction. If the filter returns falsy, the plugin falls back to its default VS matching.
- Cron schedule is active while there is at least one on-hold order OR a `m4w_bank_sync_handle_transaction` callback is registered, so custom transaction handling can run even without on-hold orders.
- Unmatched-payment detection preserved as the original second pass inside `process_transactions` (matching and unmatched detection each run over the transactions exactly as before; the separate `detect_unmatched_payments` method was folded in).
- Added `duplicate_payment` event: when a second payment with a VS that already matched an order arrives, it is logged as a duplicate instead of being silently ignored; it no longer produces a misleading `unmatched_payment` entry either. Email notification for this event type can be enabled in settings.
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
