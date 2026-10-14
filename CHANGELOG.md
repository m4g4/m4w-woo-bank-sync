# Changelog

## 1.3.4

- A payment that was already matched to an order is no longer reported as an unmatched payment on a later sync. Once an order is paid it leaves the on-hold set, so the previous run's match was invisible to the next run, which could blame the same payment on any other order that happened to carry the same total. Matched transactions are now remembered per account, recent matched events are backfilled into that memory, and entries are kept for the configured FIO look-back window up to a 5000-entry safety cap.

## 1.3.3

- Transactions without a variable symbol are no longer dropped. A VS is only needed for matching against an order, so transactions without one are now still handed to the `m4w_bank_sync_handle_transaction` filter — the wholesale plugin, which identifies customers by their IBAN, can now record payments that arrive without a VS.


## 1.3.2

- The counterparty account (`column_2`) is no longer treated as a mandatory field. FIO marks it optional and leaves it empty for cash deposits and withdrawals, so requiring it silently discarded real payments that carried a usable variable symbol. It was never used for matching anyway. Only the fields the FIO schema actually requires are enforced now: amount (`column_1`), date (`column_0`) and movement ID (`column_22`).

## 1.3.1

Fixed
- The own account is now read from the statement's `<Info><accountId>` element. The FIO response schema has no `<Account>` element, so the previous lookup was always empty and every transaction was discarded with a `FATAL` error. A missing or empty account is now reported once per response instead of once per transaction.
- Unmatched payment events now carry the matched order ID, so the "Objednávka" column and the `%order%` email placeholder are populated instead of showing "-".
- A payment that was already matched is no longer reported again as an unmatched payment just because an unrelated order happens to have the same total. This mis-attribution existed in earlier versions.

Changed
- Notifications and the event log are deduplicated per bank transaction instead of per message content: each event type is tracked under your own account plus the FIO transaction ID, so two real payments of the same amount for the same VS are reported separately while the same payment is never reported twice. Tracking is per FIO account, so equal transaction IDs on different accounts stay independent.
- An unmatched payment is now reported when the matching total belongs to an order created on the same day as the payment or an earlier day. FIO exposes a booking date with no time of day, so a same-day order cannot be ordered against the payment; treating same-day as "paid after ordering" avoids missing a real payment. Only an order created on a strictly later day is discarded as a coincidence. No new setting is introduced.
- The notification email is retried for an event that is already in the log but whose previous send failed, for every notifiable event type.
- The superseded `m4w_bank_sync_emailed_events` list is still honoured after the update: it is checked when deciding whether to send a notification, for as long as FIO can still return the transactions it describes — that is, for the "História skenovania (dní)" window. Widening that setting extends the window, and the list is deleted on the first admin page load after the whole window has elapsed. A legacy entry stands for one notification that was already sent, so it suppresses exactly one event and is then removed; the transaction is recorded in the new map straight away, so a later payment that happens to match the same VS and amount is still reported.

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
