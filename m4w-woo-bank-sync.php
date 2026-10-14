<?php
/*
Plugin Name: M4W Bank Sync
Description: Automatically syncs FIO bank transactions with WooCommerce on-hold orders.
Version: 1.3.4
Author: m4g4
License: MIT
Text Domain: m4w-bank-sync
Domain Path: /languages
*/

if (!defined('ABSPATH')) {
    exit;
}

define('M4W_BANK_SYNC_VERSION', '1.3.4');

class M4W_Woo_Bank_Transaction_Sync {

    private $SETTINGS_PAGE = 'm4w_bank_sync_settings';
    const OPTION_GROUP  = 'm4w_bank_sync_options';
    const OPTION_ENABLED  = 'm4w_bank_sync_enabled';
    const OPTION_TOKENS   = 'm4w_bank_sync_fio_tokens';
    const OPTION_LOGGING   = 'm4w_bank_sync_enable_logging';
    const OPTION_TESTING = 'm4w_bank_sync_testing_mode';
    const OPTION_SCHEDULE = 'm4w_bank_sync_schedule';
    const OPTION_LOOK_BACK_DAYS = 'm4w_bank_sync_look_back_days';
    const DEFAULT_LOOK_BACK_DAYS = 7;
    const LOOK_BACK_DAYS_MAX = 3650;
    const CRON_HOOK       = 'm4w_bank_transaction_sync_cron';
    const LOG_OPTION      = 'm4w_bank_sync_log';
    const EVENTS_OPTION   = 'm4w_bank_sync_events';
    const OPTION_ERROR_EMAIL = 'm4w_bank_sync_error_email';
    const OPTION_EMAIL_EVENTS = 'm4w_bank_sync_email_events';
    const OPTION_EMAILED_TRANSACTION_EVENTS = 'm4w_bank_sync_emailed_transaction_events';
    const OPTION_MATCHED_TRANSACTIONS = 'm4w_bank_sync_matched_transactions';
    const MATCHED_TRANSACTIONS_MAX = 5000;
    const DEPRECATED_OPTION_EMAILED_EVENTS = 'm4w_bank_sync_emailed_events';
    const OPTION_EMAILED_EVENTS_DEPRECATION = 'm4w_bank_sync_emailed_events_deprecation';
    const API_URL         = 'https://fioapi.fio.cz/v1/rest/periods';
    const FILTER_HANDLE_TRANSACTION = 'm4w_bank_sync_handle_transaction';

    /*
     * Fio XML transaction columns: https://www.fio.cz/docs/cz/API_Bankovnictvi.pdf
     * Response schema: https://www.fio.cz/xsd/IBSchema.xsd
     *
     * The document is <AccountStatement> containing <Info> and <TransactionList>. There is no
     * <Account> element: 'own_account' is not a per-transaction column, it is the
     * <Info><accountId> element of the response, and is still a required field.
     */
    private static $tr_key = array(
        'id'           => 'column_22',
        'date'         => 'column_0',
        'amount'       => 'column_1',
        'currency'     => 'column_14',
        'account'      => 'column_2',
        'account_name' => 'column_10',
        'vs'           => 'column_5',
        'own_account'  => 'Info/accountId',
    );

    const SCHEDULE_TWICE_DAILY  = 'twice_daily';
    const SCHEDULE_HOURLY       = 'hourly';
    const SCHEDULE_TWICE_HOURLY = 'twice_hourly';
    const SCHEDULE_10_MINS_INTERVAL = 'ten_min_interval';
    const SCHEDULE_EVERY_4H     = 'every_4h';
    const SCHEDULE_EVERY_6H     = 'every_6h';
    const SCHEDULE_DAILY        = 'daily';

    public function __construct() {
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_init', array($this, 'ensure_cron_schedule'));
        add_action(self::CRON_HOOK, array($this, 'run_sync'));
        add_filter('cron_schedules', array($this, 'register_cron_schedules'));
        add_action('woocommerce_order_status_on-hold', array($this, 'maybe_start_cron_for_on_hold_order'), 10, 2);

        add_action('admin_menu', array($this, 'admin_menu'));

        add_action('update_option_' . self::OPTION_ENABLED, array($this, 'update_cron_schedule'));
        add_action('add_option_' . self::OPTION_ENABLED, array($this, 'update_cron_schedule'));
        add_action('update_option_' . self::OPTION_SCHEDULE, array($this, 'update_cron_schedule'));
        add_action('add_option_' . self::OPTION_SCHEDULE, array($this, 'update_cron_schedule'));
    }

    public function admin_menu() {
        add_submenu_page(
            'woocommerce',
            __('Synchronizácia FIO účtov', 'bank-sync'),
            __('FIO Bank Sync', 'bank-sync'),
            'manage_woocommerce',
            $this->SETTINGS_PAGE,
            array($this, 'settings')
        );
    }

    public function register_cron_schedules($schedules) {
        $schedules[self::SCHEDULE_TWICE_HOURLY] = array(
            'interval' => 30 * MINUTE_IN_SECONDS,
            'display'  => __('2x za hodinu', 'bank-sync'),
        );
        $schedules[self::SCHEDULE_10_MINS_INTERVAL] = array(
            'interval' => 10 * MINUTE_IN_SECONDS,
            'display'  => __('Každých 10 minút', 'bank-sync'),
        );
        $schedules[self::SCHEDULE_EVERY_4H] = array(
            'interval' => 4 * HOUR_IN_SECONDS,
            'display'  => __('Každé 4 hodiny', 'bank-sync'),
        );
        $schedules[self::SCHEDULE_EVERY_6H] = array(
            'interval' => 6 * HOUR_IN_SECONDS,
            'display'  => __('Každých 6 hodín', 'bank-sync'),
        );

        return $schedules;
    }

    public function ensure_cron_schedule() {
        if (!get_option(self::OPTION_ENABLED)) {
            return;
        }

        if (!$this->should_cron_be_active()) {
            wp_clear_scheduled_hook(self::CRON_HOOK);
            return;
        }

        $event = wp_get_scheduled_event(self::CRON_HOOK);
        if (!$event || $this->cron_event_needs_refresh($event)) {
            $this->update_cron_schedule();
        }
    }

    private function cron_event_needs_refresh($event) {
        $selected_schedule = get_option(self::OPTION_SCHEDULE, self::SCHEDULE_TWICE_DAILY);
        $expected_schedule = $this->get_expected_schedule_name($selected_schedule);

        if ($event->schedule !== $expected_schedule) {
            return true;
        }

        if ($selected_schedule === self::SCHEDULE_DAILY || $selected_schedule === self::SCHEDULE_TWICE_DAILY) {
            $allowed_times = $selected_schedule === self::SCHEDULE_DAILY ? array('21:00') : array('09:00', '21:00');
            $next_run_time = wp_date('H:i', $event->timestamp, wp_timezone());

            return !in_array($next_run_time, $allowed_times, true);
        }

        return false;
    }

    private function get_expected_schedule_name($selected_schedule) {
        switch ($selected_schedule) {
            case self::SCHEDULE_HOURLY:
                return 'hourly';
            case self::SCHEDULE_DAILY:
                return 'daily';
            case self::SCHEDULE_TWICE_HOURLY:
            case self::SCHEDULE_10_MINS_INTERVAL:
            case self::SCHEDULE_EVERY_4H:
            case self::SCHEDULE_EVERY_6H:
                return $selected_schedule;
            default:
                return 'twice_daily';
        }
    }

    public function update_cron_schedule() {
        wp_clear_scheduled_hook(self::CRON_HOOK);

        if (!get_option(self::OPTION_ENABLED)) {
            return;
        }

        if (!$this->should_cron_be_active()) {
            return;
        }

        $schedule = get_option(self::OPTION_SCHEDULE, self::SCHEDULE_TWICE_DAILY);

        switch ($schedule) {
            case self::SCHEDULE_HOURLY:
                wp_schedule_event(time(), 'hourly', self::CRON_HOOK);
                break;
            case self::SCHEDULE_TWICE_HOURLY:
                wp_schedule_event(time(), self::SCHEDULE_TWICE_HOURLY, self::CRON_HOOK);
                break;
            case self::SCHEDULE_10_MINS_INTERVAL:
                wp_schedule_event(time(), self::SCHEDULE_10_MINS_INTERVAL, self::CRON_HOOK);
                break;
            case self::SCHEDULE_EVERY_4H:
                wp_schedule_event(time(), self::SCHEDULE_EVERY_4H, self::CRON_HOOK);
                break;
            case self::SCHEDULE_EVERY_6H:
                wp_schedule_event(time(), self::SCHEDULE_EVERY_6H, self::CRON_HOOK);
                break;
            case self::SCHEDULE_DAILY:
                wp_schedule_event($this->get_next_timestamp_for_hours(array(21)), 'daily', self::CRON_HOOK);
                break;
            default:
                wp_schedule_event($this->get_next_timestamp_for_hours(array(9, 21)), 'twice_daily', self::CRON_HOOK);
        }

        $this->log(sprintf(__('Started FIO bank transaction sync schedule: %s', 'bank-sync'), $schedule));
    }

    private function get_next_timestamp_for_hours($hours) {
        sort($hours);

        $timezone = wp_timezone();
        $now = new DateTimeImmutable('now', $timezone);

        foreach ($hours as $hour) {
            $candidate = $now->setTime((int) $hour, 0, 0);

            if ($candidate->getTimestamp() > $now->getTimestamp()) {
                return $candidate->getTimestamp();
            }
        }

        return $now->modify('+1 day')->setTime((int) $hours[0], 0, 0)->getTimestamp();
    }

    public function maybe_start_cron_for_on_hold_order($order_id, $order = null) {
        $this->update_cron_schedule();
    }

    public function settings() {
        if (isset($_POST['clear_log'])) {
            check_admin_referer('wcs_bank_sync_debug_action');
            self::clear_log();
            echo '<div class="updated"><p>' . __('Log cleared.', 'bank-sync') . '</p></div>';
        }

        if (isset($_POST['run_sync'])) {
            check_admin_referer('wcs_bank_sync_debug_action');
            $this->run_sync();
            echo '<div class="updated notice notice-success is-dismissible"><p>' . __('Sync completed.', 'bank-sync') . '</p></div>';
        }

        $logs = self::get_log();
        $events = self::get_events();
        $event = wp_get_scheduled_event(self::CRON_HOOK);
        $next_run = $event ? wp_date('Y-m-d H:i:s', $event->timestamp, wp_timezone()) : __('Not scheduled', 'bank-sync');
        ?>
        <div class="wrap">
            <h1><?php _e('Synchronizácia FIO účtov', 'bank-sync'); ?></h1>

            <form method="post" action="options.php">
                <?php
                settings_fields(self::OPTION_GROUP);
                do_settings_sections($this->SETTINGS_PAGE);
                submit_button();
                ?>
            </form>

            <hr>

            <h2><?php _e('Log a ladenie', 'bank-sync'); ?></h2>

            <p>
                <strong><?php _e('Enabled:', 'bank-sync'); ?></strong> <?php echo get_option(self::OPTION_ENABLED) ? __('Yes', 'bank-sync') : __('No', 'bank-sync'); ?><br>
                <strong><?php _e('Testing mode:', 'bank-sync'); ?></strong> <?php echo get_option(self::OPTION_TESTING) ? __('Yes', 'bank-sync') : __('No', 'bank-sync'); ?><br>
                <strong><?php _e('Logging:', 'bank-sync'); ?></strong> <?php echo get_option(self::OPTION_LOGGING, 1) ? __('Yes', 'bank-sync') : __('No', 'bank-sync'); ?><br>
                <strong><?php _e('Next scheduled sync:', 'bank-sync'); ?></strong> <?php echo esc_html($next_run); ?>
            </p>

            <form method="post" action="">
                <?php wp_nonce_field('wcs_bank_sync_debug_action'); ?>
                <p>
                    <button type="submit" name="run_sync" class="button button-primary"><?php _e('Spustiť synchronizáciu', 'bank-sync'); ?></button>
                    <button type="submit" name="clear_log" class="button"><?php _e('Vymazať log', 'bank-sync'); ?></button>
                </p>
            </form>

            <hr>

            <h2><?php _e('Udalosti', 'bank-sync'); ?></h2>

            <?php if (empty($events)) : ?>
                <p><?php _e('Žiadne udalosti.', 'bank-sync'); ?></p>
            <?php else : ?>
                <style>
                .m4w-bank-sync-events-table {
                    margin-top: 10px;
                }
                .m4w-bank-sync-events-table .event-type-badge {
                    display: inline-block;
                    padding: 2px 8px;
                    border-radius: 3px;
                    color: #fff;
                    font-size: 12px;
                }
                .m4w-bank-sync-events-table .event-type-wrong_amount {
                    background: #d63638;
                }
                .m4w-bank-sync-events-table .event-type-unmatched_payment {
                    background: #dba617;
                }
                .m4w-bank-sync-events-table .event-type-matched {
                    background: #46b450;
                }
                .m4w-bank-sync-events-table .event-type-duplicate_payment {
                    background: #826eb4;
                }
                </style>
                <table class="widefat striped m4w-bank-sync-events-table">
                    <thead>
                        <tr>
                            <th><?php _e('Čas', 'bank-sync'); ?></th>
                            <th><?php _e('Typ', 'bank-sync'); ?></th>
                            <th><?php _e('Objednávka', 'bank-sync'); ?></th>
                            <th><?php _e('VS', 'bank-sync'); ?></th>
                            <th><?php _e('Suma', 'bank-sync'); ?></th>
                            <th><?php _e('Očakávaná suma', 'bank-sync'); ?></th>
                            <th><?php _e('Správa', 'bank-sync'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach (array_reverse($events) as $event) : ?>
                            <?php
                            if ($event['type'] === 'wrong_amount') {
                                $type_label = __('Nesprávna suma', 'bank-sync');
                            } elseif ($event['type'] === 'unmatched_payment') {
                                $type_label = __('Nepárovaná platba', 'bank-sync');
                            } elseif ($event['type'] === 'matched') {
                                $type_label = __('Úspešne spárované', 'bank-sync');
                            } elseif ($event['type'] === 'duplicate_payment') {
                                $type_label = __('Duplicitná platba', 'bank-sync');
                            } else {
                                $type_label = esc_html($event['type']);
                            }
                            $order_id = !empty($event['order_id']) ? $event['order_id'] : '-';
                            $vs_label = !empty($event['tx_vs']) ? $event['tx_vs'] : '-';
                            $amount_label = !empty($event['tx_amount']) ? number_format((float) $event['tx_amount'], 2, ',', ' ') : '-';
                            $expected_label = !empty($event['expected']) ? $event['expected'] : '-';
                            ?>
                            <tr>
                                <td><?php echo esc_html($event['timestamp']); ?></td>
                                <td><span class="event-type-badge event-type-<?php echo esc_attr($event['type']); ?>"><?php echo $type_label; ?></span></td>
                                <td><?php echo esc_html($order_id); ?></td>
                                <td><?php echo esc_html($vs_label); ?></td>
                                <td><?php echo esc_html($amount_label); ?></td>
                                <td><?php echo esc_html($expected_label); ?></td>
                                <td><?php echo esc_html($event['message']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>

            <hr>

            <h2><?php _e('Log', 'bank-sync'); ?></h2>
            <textarea readonly style="width: 100%; height: 150px; font-family: monospace;"><?php
                if (empty($logs)) {
                    _e('No logs yet.', 'bank-sync');
                } else {
                    echo esc_textarea(implode("\n", $logs));
                }
            ?></textarea>
        </div>
        <?php
    }

    public function register_settings() {
        $this->maybe_retire_deprecated_emailed_events();

        register_setting(
            self::OPTION_GROUP,
            self::OPTION_ENABLED,
            array('type' => 'boolean', 'sanitize_callback' => 'absint')
        );
        register_setting(
            self::OPTION_GROUP,
            self::OPTION_TOKENS,
            array('sanitize_callback' => array($this, 'sanitize_tokens'), 'default' => array())
        );
        register_setting(
            self::OPTION_GROUP,
            self::OPTION_SCHEDULE,
            array('sanitize_callback' => 'sanitize_text_field', 'default' => self::SCHEDULE_TWICE_DAILY)
        );
        register_setting(
            self::OPTION_GROUP,
            self::OPTION_LOGGING,
            array('type' => 'boolean', 'sanitize_callback' => 'absint', 'default' => 1)
        );
        register_setting(
            self::OPTION_GROUP,
            self::OPTION_TESTING,
            array('type' => 'boolean', 'sanitize_callback' => 'absint', 'default' => 0)
        );
        register_setting(
            self::OPTION_GROUP,
            self::OPTION_LOOK_BACK_DAYS,
            array(
                'type' => 'integer',
                'sanitize_callback' => array($this, 'sanitize_look_back_days'),
                'default' => self::DEFAULT_LOOK_BACK_DAYS,
            )
        );
        register_setting(
            self::OPTION_GROUP,
            self::OPTION_ERROR_EMAIL,
            array('sanitize_callback' => 'sanitize_email', 'default' => '')
        );
        register_setting(
            self::OPTION_GROUP,
            self::OPTION_EMAIL_EVENTS,
            array('sanitize_callback' => array($this, 'sanitize_email_events'), 'default' => array())
        );

        add_settings_section(
            'm4w_bank_sync_section',
            __('FIO Bank Transaction Sync', 'bank-sync'),
            array($this, 'render_section_info'),
            $this->SETTINGS_PAGE
        );

        add_settings_field(
            self::OPTION_ENABLED,
            __('Povoliť synchronizáciu', 'bank-sync'),
            array($this, 'render_enabled_field'),
            $this->SETTINGS_PAGE,
            'm4w_bank_sync_section'
        );

        add_settings_field(
            self::OPTION_SCHEDULE,
            __('Frekvencia spúšťania', 'bank-sync'),
            array($this, 'render_schedule_field'),
            $this->SETTINGS_PAGE,
            'm4w_bank_sync_section'
        );

        add_settings_field(
            self::OPTION_TOKENS,
            __('FIO API Tokeny', 'bank-sync'),
            array($this, 'render_tokens_field'),
            $this->SETTINGS_PAGE,
            'm4w_bank_sync_section'
        );

        add_settings_field(
            self::OPTION_LOGGING,
            __('Povoliť logovanie', 'bank-sync'),
            array($this, 'render_logging_field'),
            $this->SETTINGS_PAGE,
            'm4w_bank_sync_section'
        );

        add_settings_field(
            self::OPTION_TESTING,
            __('Testovací režim', 'bank-sync'),
            array($this, 'render_testing_field'),
            $this->SETTINGS_PAGE,
            'm4w_bank_sync_section'
        );

        add_settings_field(
            self::OPTION_LOOK_BACK_DAYS,
            __('História skenovania (dní)', 'bank-sync'),
            array($this, 'render_look_back_days_field'),
            $this->SETTINGS_PAGE,
            'm4w_bank_sync_section'
        );

        add_settings_field(
            self::OPTION_ERROR_EMAIL,
            __('Email pre chyby', 'bank-sync'),
            array($this, 'render_error_email_field'),
            $this->SETTINGS_PAGE,
            'm4w_bank_sync_section'
        );

        add_settings_field(
            self::OPTION_EMAIL_EVENTS,
            __('Emailové notifikácie', 'bank-sync'),
            array($this, 'render_email_events_field'),
            $this->SETTINGS_PAGE,
            'm4w_bank_sync_section'
        );
    }

    public function render_section_info() {
        ?>
        <p class="description">
            <?php _e('Nastavte FIO tokeny pre bankové účty. Synchronizácia skontroluje všetky tokeny a nájde-platené objednávky.', 'bank-sync'); ?>
        </p>
        <?php
    }

    public function render_enabled_field() {
        ?>
        <label>
            <input type="checkbox"
                   name="<?php echo esc_attr(self::OPTION_ENABLED); ?>"
                   value="1"
                <?php checked(1, get_option(self::OPTION_ENABLED)); ?>
            />
            <?php _e('Automaticky synchronizovať transakcie s FIO bankou', 'bank-sync'); ?>
        </label>
        <?php
    }

    public function render_schedule_field() {
        $schedule = get_option(self::OPTION_SCHEDULE, self::SCHEDULE_TWICE_DAILY);

        if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) {
            $wp_cron_enabled = false;
        } elseif (defined('ALTERNATE_WP_CRON') && ALTERNATE_WP_CRON) {
            $wp_cron_enabled = false;
        } else {
            $wp_cron_enabled = true;
        }
        ?>
        <select name="<?php echo esc_attr(self::OPTION_SCHEDULE); ?>">
            <option value="<?php echo esc_attr(self::SCHEDULE_TWICE_DAILY); ?>" <?php selected($schedule, self::SCHEDULE_TWICE_DAILY); ?>>
                <?php _e('2x denne (09:00 a 21:00)', 'bank-sync'); ?>
            </option>
            <option value="<?php echo esc_attr(self::SCHEDULE_DAILY); ?>" <?php selected($schedule, self::SCHEDULE_DAILY); ?>>
                <?php _e('1x denne (21:00)', 'bank-sync'); ?>
            </option>
            <option value="<?php echo esc_attr(self::SCHEDULE_EVERY_6H); ?>" <?php selected($schedule, self::SCHEDULE_EVERY_6H); ?>>
                <?php _e('Každých 6 hodín', 'bank-sync'); ?>
            </option>
            <option value="<?php echo esc_attr(self::SCHEDULE_EVERY_4H); ?>" <?php selected($schedule, self::SCHEDULE_EVERY_4H); ?>>
                <?php _e('Každé 4 hodiny', 'bank-sync'); ?>
            </option>
            <option value="<?php echo esc_attr(self::SCHEDULE_HOURLY); ?>" <?php selected($schedule, self::SCHEDULE_HOURLY); ?>>
                <?php _e('Každú hodinu', 'bank-sync'); ?>
            </option>
            <option value="<?php echo esc_attr(self::SCHEDULE_TWICE_HOURLY); ?>" <?php selected($schedule, self::SCHEDULE_TWICE_HOURLY); ?>>
                <?php _e('2x za hodinu', 'bank-sync'); ?>
            </option>
            <option value="<?php echo esc_attr(self::SCHEDULE_10_MINS_INTERVAL); ?>" <?php selected($schedule, self::SCHEDULE_10_MINS_INTERVAL); ?>>
                <?php _e('Každých 10 minut', 'bank-sync'); ?>
            </option>
        </select>

        <?php if (!$wp_cron_enabled) : ?>
        <div style="margin-top: 10px; padding: 10px; background: #e8f5e9; border-left: 4px solid #46b450;">
            <strong><?php _e('Info:', 'bank-sync'); ?></strong>
            <?php _e('WordPress cron (DISABLE_WP_CRON) je vypnutý. Synchronizácia bude spúšťaná cez systémový cron (shell).', 'bank-sync'); ?>
        </div>
        <?php endif; ?>
        <?php
    }

public function render_logging_field() {
        ?>
        <label>
            <input type="checkbox"
                   name="<?php echo esc_attr(self::OPTION_LOGGING); ?>"
                   value="1"
                <?php checked(1, get_option(self::OPTION_LOGGING, 1)); ?>
            />
            <?php _e('Povoliť logovanie synchronizácie', 'bank-sync'); ?>
        </label>
        <p class="description">
            <?php _e('Logy sa zobrazujú nižšie na tejto stránke.', 'bank-sync'); ?>
        </p>
        <?php
    }

    public function render_testing_field() {
        ?>
        <label>
            <input type="checkbox"
                   name="<?php echo esc_attr(self::OPTION_TESTING); ?>"
                   value="1"
                <?php checked(1, get_option(self::OPTION_TESTING, 0)); ?>
            />
            <?php _e('Testovací režim - len čítať dáta a zapísať do logu čo by sa vykonalo', 'bank-sync'); ?>
        </label>
        <p class="description">
            <?php _e('V testovacom režime sa nevykonávajú žiadne zmeny objednávok.', 'bank-sync'); ?>
        </p>
        <?php
    }

    public function sanitize_look_back_days($value) {
        $days = absint($value);
        if ($days < 1) {
            $days = self::DEFAULT_LOOK_BACK_DAYS;
        }
        return min($days, self::LOOK_BACK_DAYS_MAX);
    }

    private function get_look_back_days() {
        $days = absint(get_option(self::OPTION_LOOK_BACK_DAYS, self::DEFAULT_LOOK_BACK_DAYS));

        if ($days < 1) {
            $days = self::DEFAULT_LOOK_BACK_DAYS;
        }

        return min($days, self::LOOK_BACK_DAYS_MAX);
    }

    public function render_look_back_days_field() {
        $days = absint(get_option(self::OPTION_LOOK_BACK_DAYS, self::DEFAULT_LOOK_BACK_DAYS));
        ?>
        <input type="number"
               name="<?php echo esc_attr(self::OPTION_LOOK_BACK_DAYS); ?>"
               value="<?php echo esc_attr($days); ?>"
               min="1"
               max="<?php echo esc_attr(self::LOOK_BACK_DAYS_MAX); ?>"
               step="1"
               class="small-text"
        />
        <p class="description">
            <?php _e('Koľko dní do minulosti má synchronizácia prehľadávať bankový účet. Predvolené: 7.', 'bank-sync'); ?>
        </p>
        <?php
    }

    public function render_error_email_field() {
        $email = get_option(self::OPTION_ERROR_EMAIL, '');
        ?>
        <input type="email"
               name="<?php echo esc_attr(self::OPTION_ERROR_EMAIL); ?>"
               value="<?php echo esc_attr($email); ?>"
               class="regular-text"
               placeholder="sprava@priklad.sk"
        />
        <p class="description">
            <?php _e('Ak je vyplnený, pri každej novej chybe sa na tento email odošle upozornenie. Ak je prázdny, emaily sa neodosielajú.', 'bank-sync'); ?>
        </p>
        <?php
    }

    public function render_email_events_field() {
        $settings = get_option(self::OPTION_EMAIL_EVENTS, array());

        $defaults = $this->email_event_defaults();

        $enabled = $settings['enabled'] ?? array();
        ?>
        <p class="description">
            <?php _e('Začiarknutím každej udalosti aktivujete emailovú notifikáciu a môžete upraviť jej obsah a predmet.', 'bank-sync'); ?>
        </p>

        <?php foreach ($defaults as $key => $event) :
            $is_checked = in_array($key, (array) $enabled, true);
            $subject = $settings['subjects'][$key] ?? $event['subject'];
            $body = $settings['bodies'][$key] ?? $event['body'];
            ?>
            <div class="m4w-bank-sync-email-event" style="margin-bottom:16px; padding:12px; background:#f9f9f9; border:1px solid #ddd;">
                <label>
                    <input type="checkbox"
                           name="<?php echo esc_attr(self::OPTION_EMAIL_EVENTS); ?>[enabled][]"
                           value="<?php echo esc_attr($key); ?>"
                        <?php checked(true, $is_checked); ?>
                           class="m4w-email-event-toggle"
                           data-target="m4w-email-event-<?php echo esc_attr($key); ?>"
                    />
                    <?php echo esc_html($event['label']); ?>
                </label>

                <div id="m4w-email-event-<?php echo esc_attr($key); ?>" class="m4w-email-event-fields" <?php echo $is_checked ? '' : 'style="display:none;"'; ?>>
                    <p>
                        <input type="text"
                               name="<?php echo esc_attr(self::OPTION_EMAIL_EVENTS); ?>[subjects][<?php echo esc_attr($key); ?>]"
                               value="<?php echo esc_attr($subject); ?>"
                               class="regular-text"
                               placeholder="<?php esc_attr_e('Predmet emailu', 'bank-sync'); ?>"
                        />
                    </p>
                    <p>
                        <textarea name="<?php echo esc_attr(self::OPTION_EMAIL_EVENTS); ?>[bodies][<?php echo esc_attr($key); ?>]"
                                  rows="8"
                                  style="width:100%;"
                                  placeholder="<?php esc_attr_e('Obsah emailu', 'bank-sync'); ?>"
                        ><?php echo esc_textarea($body); ?></textarea>
                    </p>
                    <p class="description">
                        <?php _e('Dostupné zástupné symboly: %time%, %site%, %type%, %message%, %order%, %vs%, %amount%, %expected%', 'bank-sync'); ?>
                    </p>
                </div>
            </div>
        <?php endforeach; ?>

        <script>
        jQuery(document).ready(function($) {
            $(document).on('change', '.m4w-email-event-toggle', function() {
                var target = $('#' + $(this).data('target'));
                if ($(this).is(':checked')) {
                    target.show();
                } else {
                    target.hide();
                }
            });
        });
        </script>
        <?php
    }

    public function sanitize_email_events($input) {
        $clean = array();

        if (!is_array($input)) {
            return $clean;
        }

        $allowed = array('wrong_amount', 'unmatched_payment', 'matched', 'duplicate_payment');

        $enabled = array();
        foreach ((array) ($input['enabled'] ?? array()) as $key) {
            if (in_array($key, $allowed, true)) {
                $enabled[] = $key;
            }
        }
        $clean['enabled'] = $enabled;

        foreach ($allowed as $key) {
            if (isset($input['subjects'][$key])) {
                $clean['subjects'][$key] = sanitize_text_field($input['subjects'][$key]);
            }
            if (isset($input['bodies'][$key])) {
                $clean['bodies'][$key] = sanitize_textarea_field($input['bodies'][$key]);
            }
        }

        return $clean;
    }

    public function render_tokens_field() {
        $tokens = get_option(self::OPTION_TOKENS, array());

        if (empty($tokens)) {
            $tokens = array(array(
                'name' => '',
                'token' => '',
                'enabled' => 0
            ));
        }
        ?>
        <style>
        .fio-token-row {
            margin-bottom: 12px;
            padding: 14px;
            background: #f9f9f9;
            border: 1px solid #ddd;
        }
        .fio-token-row input.regular-text {
            display: block;
            margin-bottom: 8px;
            width: 100%;
            max-width: 420px;
        }
        .fio-token-row .fio-token-display,
        .fio-token-row .fio-token-input {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 8px;
        }
        .fio-token-row .fio-token-display input.regular-text,
        .fio-token-row .fio-token-input input.regular-text {
            margin-bottom: 0;
        }
        .fio-token-actions {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-top: 4px;
        }
        </style>
        <div id="fio-tokens-wrapper">
            <?php foreach ($tokens as $index => $tok) : ?>
            <div class="fio-token-row">
                <input type="text"
                       name="<?php echo esc_attr(self::OPTION_TOKENS); ?>[<?php echo $index; ?>][name]"
                       value="<?php echo esc_attr($tok['name'] ?? ''); ?>"
                       class="regular-text"
                       placeholder="Názov účtu"
                />

                <?php if (!empty($tok['token'])) : ?>
                <input type="hidden"
                       name="<?php echo esc_attr(self::OPTION_TOKENS); ?>[<?php echo $index; ?>][token_current]"
                       value="<?php echo esc_attr($tok['token']); ?>"
                />
                <div class="fio-token-display">
                    <input type="text" value="••••••••••••" class="regular-text" readonly placeholder="FIO token" />
                    <button type="button" class="button fio-change-token">
                        <?php _e('Zmeniť', 'bank-sync'); ?>
                    </button>
                </div>
                <div class="fio-token-input" style="display:none;">
                    <input type="text"
                           name="<?php echo esc_attr(self::OPTION_TOKENS); ?>[<?php echo $index; ?>][token]"
                           value=""
                           class="regular-text"
                           placeholder="<?php esc_attr_e('Nový FIO token', 'bank-sync'); ?>"
                    />
                    <button type="button" class="button fio-cancel-change">
                        <?php _e('Zrušiť', 'bank-sync'); ?>
                    </button>
                </div>
                <?php else : ?>
                <input type="text"
                       name="<?php echo esc_attr(self::OPTION_TOKENS); ?>[<?php echo $index; ?>][token]"
                       value=""
                       class="regular-text"
                       placeholder="FIO token"
                />
                <?php endif; ?>

                <div class="fio-token-actions">
                    <label>
                        <input type="checkbox"
                               name="<?php echo esc_attr(self::OPTION_TOKENS); ?>[<?php echo $index; ?>][enabled]"
                               value="1"
                            <?php checked(1, $tok['enabled'] ?? 0); ?>
                        />
                        <?php _e('Aktívny', 'bank-sync'); ?>
                    </label>
                    <button type="button" class="button wcs-remove-token" <?php echo (count($tokens) <= 1) ? 'style="display:none;"' : ''; ?>>
                        <?php _e('Odstrániť', 'bank-sync'); ?>
                    </button>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <button type="button" class="button wcs-add-token">
            <?php _e('Pridať ďalší token', 'bank-sync'); ?>
        </button>
        <script>
        jQuery(document).ready(function($) {
            $('.wcs-add-token').on('click', function() {
                var count = $('.fio-token-row').length;
                var html = '<div class="fio-token-row">' +
                    '<input type="text" name="<?php echo esc_attr(self::OPTION_TOKENS); ?>[' + count + '][name]" value="" class="regular-text" placeholder="Názov účtu" />' +
                    '<input type="text" name="<?php echo esc_attr(self::OPTION_TOKENS); ?>[' + count + '][token]" value="" class="regular-text" placeholder="FIO token" />' +
                    '<div class="fio-token-actions">' +
                    '<label><input type="checkbox" name="<?php echo esc_attr(self::OPTION_TOKENS); ?>[' + count + '][enabled]" value="1" /> Aktívny</label>' +
                    '<button type="button" class="button wcs-remove-token">Odstrániť</button></div></div>';
                $('#fio-tokens-wrapper').append(html);
                update_remove_buttons();
            });

            $(document).on('click', '.wcs-remove-token', function() {
                $(this).closest('.fio-token-row').remove();
                update_remove_buttons();
            });

            $(document).on('click', '.fio-change-token', function() {
                var row = $(this).closest('.fio-token-row');
                row.find('.fio-token-display').hide();
                row.find('.fio-token-input').show();
            });

            $(document).on('click', '.fio-cancel-change', function() {
                var row = $(this).closest('.fio-token-row');
                row.find('.fio-token-input').hide().find('input[type="text"]').val('');
                row.find('.fio-token-display').show();
            });

            function update_remove_buttons() {
                $('.wcs-remove-token').toggle($('.fio-token-row').length > 1);
            }
        });
        </script>
        <?php
    }

    public function sanitize_tokens($input) {
        $clean = array();

        if (!is_array($input)) {
            return $clean;
        }

        foreach ($input as $item) {
            if (!empty($item['token'])) {
                $clean[] = array(
                    'name'    => sanitize_text_field($item['name'] ?? ''),
                    'token'   => $this->encrypt(sanitize_text_field($item['token'])),
                    'enabled' => !empty($item['enabled']) ? 1 : 0,
                );
            } elseif (!empty($item['token_current'])) {
                $clean[] = array(
                    'name'    => sanitize_text_field($item['name'] ?? ''),
                    'token'   => $this->encrypt(sanitize_text_field($item['token_current'])),
                    'enabled' => !empty($item['enabled']) ? 1 : 0,
                );
            }
        }

        return empty($clean) ? array(array(
            'name' => '',
            'token' => '',
            'enabled' => 0
        )) : $clean;
    }

    public function run_sync() {
        if (!get_option(self::OPTION_ENABLED)) {
            return;
        }

        if (!$this->should_cron_be_active()) {
            $this->log(__('No on-hold orders or transaction handler found. Stopping FIO bank transaction sync schedule.', 'bank-sync'));
            wp_clear_scheduled_hook(self::CRON_HOOK);
            return;
        }

        $on_hold_orders = $this->get_on_hold_order_ids();

        $this->log(__('Starting FIO bank transaction sync...', 'bank-sync'));

        $tokens = get_option(self::OPTION_TOKENS, array());
        $processed_total = 0;

        $look_back_date = $this->look_back_cutoff_date();

        $last_run = get_option('m4w_bank_sync_last_run', false);
        if ($last_run) {
            // Stored as site-local wall time by current_time('mysql'), so its date part is
            // already the site-local date: no timezone conversion needed.
            $last_run_date = substr((string) $last_run, 0, 10);
            $date_from = ($last_run_date > $look_back_date) ? $look_back_date : $last_run_date;
        } else {
            $date_from = $look_back_date;
        }

        $this->log(sprintf(__('Fetching from %s', 'bank-sync'), $date_from));
        $this->prepare_matched_transactions($date_from);

        $date_to = $this->today_date_string();
        $account_summary = array();

        foreach ($tokens as $index => $tok) {
            if (empty($tok['enabled'])) {
                continue;
            }

            $account_name = $tok['name'] ?: 'Účet #' . ($index + 1);
            $summary = array('name' => $account_name, 'error' => false);

            $transactions = $this->fetch_fio_transactions($tok['token'], $date_from, $date_to);

            if (is_wp_error($transactions)) {
                $summary['error'] = $transactions->get_error_message();
                $account_summary[] = $summary;
                continue;
            }

            if (empty($transactions)) {
                $account_summary[] = $summary;
                continue;
            }

            $processed = $this->process_transactions($transactions, $on_hold_orders, $date_from);
            $processed_total += $processed;

            $summary['tx_count'] = count($transactions);
            $summary['matched'] = $processed;
            $account_summary[] = $summary;
        }

        $this->log($this->format_accounts_summary($account_summary));

        update_option('m4w_bank_sync_last_run', current_time('mysql'));
        $this->log(sprintf(__('Sync completed. Total orders processed: %d', 'bank-sync'), $processed_total));

        if (!$this->should_cron_be_active()) {
            $this->log(__('Stopping FIO bank transaction sync schedule.', 'bank-sync'));
            wp_clear_scheduled_hook(self::CRON_HOOK);
        }
    }

    protected function fetch_fio_transactions($token, $date_from, $date_to) {
        if (empty($token)) {
            $this->log(__('Token je prázdny!', 'bank-sync'));
            return array();
        }

        $token = $this->decrypt($token);

        if (empty($token)) {
            $this->log(__('Nepodarilo sa dešifrovať token!', 'bank-sync'));
            return new WP_Error('decrypt_error', __('Failed to decrypt FIO token', 'bank-sync'));
        }

        $url = self::API_URL . '/' . $token . '/' . $date_from . '/' . $date_to . '/transactions.xml';

        $response = wp_remote_get($url, array('timeout' => 60));

        if (is_wp_error($response)) {
            $this->log('FIO Error: ' . $response->get_error_message());
            return $response;
        }

        $code = wp_remote_retrieve_response_code($response);
        if ($code !== 200) {
            return new WP_Error('fio_error', 'FIO API returned status: ' . $code);
        }

        $body = wp_remote_retrieve_body($response);

        return $this->parse_fio_xml($body);
    }

    protected function parse_fio_xml($xml_content) {
        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xml_content);

        if (!$xml) {
            return array();
        }

        if (!isset($xml->TransactionList->Transaction)) {
            return array();
        }

        // <Info> holds the account the whole statement belongs to. Validated once for the
        // document: it is not a per-transaction field, so checking it inside the loop would
        // repeat the same error once per transaction.
        $own_account = isset($xml->Info->accountId) ? trim((string) $xml->Info->accountId) : '';

        if ($own_account === '') {
            $this->log(sprintf(
                __('FATAL: FIO response is missing required field %1$s (%2$s); no transactions processed.', 'bank-sync'),
                'own_account',
                self::$tr_key['own_account']
            ));

            return array();
        }

        $transactions = array();

        foreach ($xml->TransactionList->Transaction as $tx) {
            $columns = $tx->children();

            $column_data = array();
            foreach ($columns as $column) {
                $name = $column->getName();
                $column_data[$name] = (string) $column;
            }

            // Only the columns the FIO schema marks as mandatory, and the ones matching
            // cannot work without: column_1 amount, column_0 date, column_22 movement ID.
            $required_values = array();
            foreach (array('amount', 'date', 'id') as $field) {
                $required_values[$field] = $this->transaction_column_value($column_data, $field);

                if ($required_values[$field] === '') {
                    $this->log(sprintf(
                        __('FATAL: FIO transaction is missing required field %1$s (%2$s); transaction skipped.', 'bank-sync'),
                        $field,
                        self::$tr_key[$field]
                    ));
                    continue 2;
                }
            }

            $normalized_amount = str_replace(',', '.', $required_values['amount']);
            if (!is_numeric($normalized_amount)) {
                $this->log(sprintf(
                    __('FATAL: FIO transaction has an invalid amount "%s"; transaction skipped.', 'bank-sync'),
                    $required_values['amount']
                ));
                continue;
            }

            $amount = (float) $normalized_amount;
            $vs = $this->transaction_column_value($column_data, 'vs');
            // Counterparty account: optional in the FIO schema and not used for matching.
            // Cash deposits and withdrawals leave it empty, so requiring it would discard
            // real payments that carry a usable VS.
            $account = $this->transaction_column_value($column_data, 'account');

            // A variable symbol is only needed for matching against an order. Transactions
            // without one are still handed to the transaction filter (e.g. the wholesale
            // plugin, which identifies customers by IBAN) — so they cannot be dropped here.
            if ($amount > 0) {
                $transactions[] = array(
                    'amount'       => $amount,
                    'vs'           => $vs,
                    'account'      => $account,
                    'own_account'  => $own_account,
                    'account_name' => $this->transaction_column_value($column_data, 'account_name'),
                    'iban'         => self::extract_iban($account),
                    'date'         => $required_values['date'],
                    'id'           => $required_values['id'],
                );
            }
        }

        return $transactions;
    }

    private function transaction_column_value($column_data, $field) {
        if (!isset(self::$tr_key[$field])) {
            return '';
        }

        $column = self::$tr_key[$field];

        return isset($column_data[$column]) ? trim($column_data[$column]) : '';
    }

    public static function extract_iban($account) {
        if (!is_string($account) || trim($account) === '') {
            return '';
        }

        foreach (preg_split('/[\s\/\-]+/', $account) as $token) {
            $token = strtoupper(trim($token));
            if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $token)) {
                return $token;
            }
        }

        return '';
    }

    protected function get_on_hold_order_ids($limit = -1) {
        return wc_get_orders(array(
            'status' => 'on-hold',
            'limit' => $limit,
            'return' => 'ids',
        ));
    }

    protected function has_on_hold_orders() {
        return !empty($this->get_on_hold_order_ids(1));
    }

    protected function should_cron_be_active() {
        if ($this->has_on_hold_orders()) {
            return true;
        }

        return (bool) has_filter(self::FILTER_HANDLE_TRANSACTION);
    }

    protected function process_transactions($transactions, $orders = null, $retention_cutoff_date = null) {
        $is_testing = get_option(self::OPTION_TESTING, 0);

        if ($is_testing) {
            $this->log(__('Testovací režim: Kontrola objednávok...', 'bank-sync'));
        }

        if ($orders === null) {
            $orders = $this->get_on_hold_order_ids();
        }

        if (empty($orders)) {
            $orders = array();
        }

        $handled_by_filter = array();
        foreach ($transactions as $idx => $tx) {
            $handled_by_filter[$idx] = $this->is_transaction_handled_by_filter($tx, $orders);
        }

        $processed = 0;
        $logged_wrong_amount = array();
        $logged_duplicate = array();
        $matched_vs = array();
        $order_cache = array();
        $matched_transactions = $this->get_matched_transactions();
        $matched_added = false;

        foreach ($orders as $order_id) {
            $order = $this->get_order_from_cache($order_id, $order_cache);

            if (!$order || !$order->has_status('on-hold')) {
                continue;
            }

            $order_total = $order->get_total();
            $vs = $order->get_meta('_order_variable_symbol') ?: (string) $order_id;

            foreach ($transactions as $idx => $tx) {
                if (!empty($handled_by_filter[$idx])) {
                    continue;
                }

                $tx_vs = $tx['vs'] ?? '';
                $tx_amount = $tx['amount'] ?? 0;
                $tx_id = (string) $tx['id'];
                $tx_own_account = (string) ($tx['own_account'] ?? '');

                if ($tx_vs === $vs && $tx_amount >= $order_total) {
                    $this->mark_order_as_processing($order, $tx_amount, $tx_own_account, $tx_id);
                    if ($this->remember_matched_transaction($matched_transactions, $tx_own_account, $tx_id, $tx['date'] ?? '')) {
                        $matched_added = true;
                    }
                    $matched_vs[$vs][] = array(
                        'order_id' => $order_id,
                        'tx_idx'   => $idx,
                        'total'    => $order_total,
                    );
                    $processed++;
                    break;
                }

                // Keyed by transaction, not by content: two real payments of the same amount
                // against the same VS are two separate problems. log_event() still collapses
                // the case where one transaction is judged against several orders.
                $wrong_key = $this->transaction_event_key($tx_own_account, $tx_id);
                if ($tx_vs === $vs && $tx_amount != $order_total && !isset($logged_wrong_amount[$wrong_key])) {
                    $logged_wrong_amount[$wrong_key] = true;
                    $this->log_wrong_amount($tx_own_account, $tx_id, $order_id, $vs, $tx_amount, $order_total);
                }
            }
        }

        if ($is_testing && $processed > 0) {
            $this->log(sprintf(__('Testovací režim: Celkom by sa spracovalo %d objednávok.', 'bank-sync'), $processed));
        }

        // Write once per batch instead of once per matched order.
        if ($matched_added) {
            $matched_transactions = $this->prune_matched_transactions($matched_transactions, $retention_cutoff_date);
            update_option(self::OPTION_MATCHED_TRANSACTIONS, $matched_transactions);
        }

        $order_vs_map = array();
        $order_totals = array();

        foreach ($orders as $order_id) {
            $order = $this->get_order_from_cache($order_id, $order_cache);

            if (!$order) {
                continue;
            }

            // Every order in the batch owns its VS, even if an earlier transaction in
            // this run has already moved it to processing. Otherwise that matched
            // payment loses its VS here and falls through to the unmatched pass,
            // where it can be blamed on an unrelated order that happens to have the
            // same total.
            $order_vs_map[$order->get_meta('_order_variable_symbol') ?: (string) $order_id] = $order_id;

            if (!$order->has_status('on-hold')) {
                continue;
            }

            $order_totals[] = array(
                'order_id'    => $order_id,
                'total'       => $order->get_total(),
                'created_date' => $this->get_order_created_date($order),
            );
        }

        $logged_unmatched = array();

        foreach ($transactions as $idx => $tx) {
            if (!empty($handled_by_filter[$idx])) {
                continue;
            }

            $tx_vs = $tx['vs'] ?? '';
            $tx_amount = $tx['amount'] ?? 0;
            $tx_date = $this->get_transaction_date($tx['date'] ?? '');
            $tx_id = (string) $tx['id'];
            $tx_own_account = (string) ($tx['own_account'] ?? '');

            // A transaction that matched an order in an earlier run must never be blamed on an
            // unrelated order here. The satisfied order has since left the on-hold set, so it
            // is gone from $order_vs_map, and this pass would otherwise pair the payment with
            // any other order that happens to carry the same total.
            if (isset($matched_transactions[$this->transaction_event_key($tx_own_account, $tx_id)])) {
                continue;
            }

            if ($this->is_duplicate_payment($tx_own_account, $tx_id, $tx_vs, $tx_amount, $idx, $matched_vs, $logged_duplicate)) {
                continue;
            }

            if (!empty($tx_vs) && isset($order_vs_map[$tx_vs])) {
                continue;
            }

            $tx_key = $this->transaction_event_key($tx_own_account, $tx_id);

            if (isset($logged_unmatched[$tx_key])) {
                continue;
            }

            foreach ($order_totals as $ot) {
                // FIO reports a booking date with no time of day, so a payment on the same day
                // as the order cannot be ordered against it. Same day is treated as "paid after
                // ordering" (a missed payment is worse than a spurious notification); only an
                // order created on a strictly later day is discarded as a coincidence.
                if (
                    $tx_amount == $ot['total']
                    && $tx_date !== ''
                    && $ot['created_date'] !== ''
                    && $ot['created_date'] <= $tx_date
                ) {
                    $logged_unmatched[$tx_key] = true;
                    $this->log_unmatched_payment($tx_own_account, $tx_id, $tx_vs, $tx_amount, $ot['order_id'], $ot['total']);

                    break;
                }
            }
        }

        return $processed;
    }

    private function get_order_created_date($order) {
        $created = $order->get_date_created();

        return $created ? $created->format('Y-m-d') : '';
    }

    private function get_transaction_date($date) {
        if (!is_string($date) || $date === '') {
            return '';
        }

        $transaction_date = date_create_immutable($date);

        return $transaction_date ? $transaction_date->format('Y-m-d') : '';
    }

    private function is_duplicate_payment($own_account, $tx_id, $tx_vs, $tx_amount, $tx_idx, $matched_vs, &$logged_duplicate) {
        if (empty($tx_vs) || empty($matched_vs[$tx_vs])) {
            return false;
        }

        if (in_array($tx_idx, array_column($matched_vs[$tx_vs], 'tx_idx'), true)) {
            return false;
        }

        $dup_key = $this->transaction_event_key($own_account, $tx_id);
        if (isset($logged_duplicate[$dup_key])) {
            return true;
        }

        $logged_duplicate[$dup_key] = true;
        $entry = $matched_vs[$tx_vs][0];

        $this->log_duplicate_payment($own_account, $tx_id, $entry['order_id'], $tx_vs, $tx_amount, $entry['total']);

        return true;
    }

    private function mark_order_as_processing($order, $amount, $own_account, $tx_id) {
        $is_testing = get_option(self::OPTION_TESTING, 0);

        $order_id = $order->get_id();
        $order_total = $order->get_total();
        $vs = $order->get_meta('_order_variable_symbol') ?: (string) $order_id;
        $amount_label = number_format($amount, 2, ',', ' ');

        if ($is_testing) {
            $this->log(sprintf(
                __('TEST: Order #%d by sa zmenil na "processing". VS: %s, Amount: %s', 'bank-sync'),
                $order_id,
                $vs,
                $amount_label
            ));
        } else {
            $order->update_status('processing', sprintf(
                __('Paid via FIO bank sync. VS: %s, Amount: %s', 'bank-sync'),
                $vs,
                $amount_label
            ));
            $this->log(sprintf(
                __('Order #%d: zmenený na "processing". VS: %s, Amount: %s', 'bank-sync'),
                $order_id,
                $vs,
                $amount_label
            ));
        }

        $this->log_matched_event($own_account, $tx_id, $order_id, $vs, $amount, $order_total);
    }

    private function log_wrong_amount($own_account, $tx_id, $order_id, $vs, $tx_amount, $order_total) {
        $this->log_event('wrong_amount', sprintf(
            __('VS %s: zaplatená suma %s sa nezhoduje s požadovanou sumou %s pre objednávku #%d', 'bank-sync'),
            $vs,
            number_format($tx_amount, 2, ',', ' '),
            number_format($order_total, 2, ',', ' '),
            $order_id
        ), array(
            'own_account' => $own_account,
            'transaction_id' => $tx_id,
            'tx_amount'  => $tx_amount,
            'tx_vs'      => $vs,
            'order_id'   => $order_id,
            'expected'   => number_format($order_total, 2, ',', ' '),
        ));
    }

    private function log_matched_event($own_account, $tx_id, $order_id, $vs, $amount, $order_total) {
        $this->log_event('matched', sprintf(
            __('Platba pre objednávku #%d bola úspešne spárovaná. VS: %s, Suma: %s', 'bank-sync'),
            $order_id,
            $vs,
            number_format($amount, 2, ',', ' ')
        ), array(
            'own_account' => $own_account,
            'transaction_id' => $tx_id,
            'tx_amount'  => $amount,
            'tx_vs'      => $vs,
            'order_id'   => $order_id,
            'expected'   => number_format($order_total, 2, ',', ' '),
        ));
    }

    private function log_unmatched_payment($own_account, $tx_id, $tx_vs, $tx_amount, $order_id, $order_total) {
        $vs_label = !empty($tx_vs) ? $tx_vs : __(' prázdny', 'bank-sync');

        $this->log_event('unmatched_payment', sprintf(
            __('Platba %s (VS: %s) zodpovedá sume objednávky #%d (%s), ale VS sa nezhoduje', 'bank-sync'),
            number_format($tx_amount, 2, ',', ' '),
            $vs_label,
            $order_id,
            number_format($order_total, 2, ',', ' ')
        ), array(
            'own_account' => $own_account,
            'transaction_id' => $tx_id,
            'tx_amount'  => $tx_amount,
            'tx_vs'      => $tx_vs,
            'order_id'   => $order_id,
            'expected'   => number_format($order_total, 2, ',', ' '),
        ));
    }

    private function log_duplicate_payment($own_account, $tx_id, $order_id, $tx_vs, $tx_amount, $order_total) {
        $this->log_event('duplicate_payment', sprintf(
            __('Duplicitná platba pre objednávku #%d. VS: %s, Suma: %s — platba pre toto VS už bola spárovaná.', 'bank-sync'),
            $order_id,
            $tx_vs,
            number_format($tx_amount, 2, ',', ' ')
        ), array(
            'own_account' => $own_account,
            'transaction_id' => $tx_id,
            'tx_amount'  => $tx_amount,
            'tx_vs'      => $tx_vs,
            'order_id'   => $order_id,
            'expected'   => number_format($order_total, 2, ',', ' '),
        ));
    }

    protected function is_transaction_handled_by_filter($tx, $orders) {
        if (!has_filter(self::FILTER_HANDLE_TRANSACTION)) {
            return false;
        }

        return (bool) apply_filters(self::FILTER_HANDLE_TRANSACTION, false, $tx, $orders, $this);
    }

    protected function get_order_from_cache($order_id, &$order_cache) {
        if (!array_key_exists($order_id, $order_cache)) {
            $order_cache[$order_id] = wc_get_order($order_id);
        }

        return $order_cache[$order_id];
    }

    private function format_accounts_summary($accounts) {
        $parts = array();
        foreach ($accounts as $acc) {
            if (!empty($acc['error'])) {
                $parts[] = sprintf('%s: ERR', $acc['name']);
            } elseif (isset($acc['tx_count'])) {
                $parts[] = sprintf('%s: %d tx, %d matched', $acc['name'], $acc['tx_count'], $acc['matched']);
            } else {
                $parts[] = sprintf('%s: 0 tx', $acc['name']);
            }
        }
        return __('Accounts: ', 'bank-sync') . implode(' | ', $parts);
    }

    private function get_encryption_key() {
        return hash('sha256', defined('AUTH_KEY') ? AUTH_KEY : wp_salt('auth'), true);
    }

    private function encrypt($plaintext) {
        if ($this->is_encrypted($plaintext)) {
            return $plaintext;
        }
        $iv = openssl_random_pseudo_bytes(16);
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-cbc', $this->get_encryption_key(), OPENSSL_RAW_DATA, $iv);
        return 'fioenc:' . base64_encode($iv . $ciphertext);
    }

    private function decrypt($value) {
        if (!$this->is_encrypted($value)) {
            return $value;
        }
        $data = base64_decode(substr($value, 7));
        $iv = substr($data, 0, 16);
        $ciphertext = substr($data, 16);
        return openssl_decrypt($ciphertext, 'aes-256-cbc', $this->get_encryption_key(), OPENSSL_RAW_DATA, $iv);
    }

    private function is_encrypted($value) {
        return strpos((string) $value, 'fioenc:') === 0;
    }

    public function log($message) {
        if (!get_option(self::OPTION_LOGGING, 1)) {
            return;
        }

        $timestamp = current_time('mysql');
        $entry = sprintf('[%s] %s', $timestamp, $message);

        $logs = get_option(self::LOG_OPTION, array());

        if (!is_array($logs)) {
            $logs = array();
        }

        if (strlen($entry) > 1000) {
            $entry = substr($entry, 0, 1000) . '... (truncated)';
        }

        $logs[] = $entry;

        if (count($logs) > 100) {
            $logs = array_slice($logs, -100);
        }

        update_option(self::LOG_OPTION, $logs);
    }

    public static function get_log() {
        return get_option(self::LOG_OPTION, array());
    }

    public static function clear_log() {
        update_option(self::LOG_OPTION, array());
    }

    protected function log_event($type, $message, $data = array()) {
        $timestamp = current_time('mysql');
        $entry = array(
            'timestamp' => $timestamp,
            'type'      => $type,
            'message'   => $message,
            'tx_amount' => $data['tx_amount'] ?? 0,
            'tx_vs'     => $data['tx_vs'] ?? '',
            'own_account' => $data['own_account'] ?? '',
            'transaction_id' => $data['transaction_id'] ?? '',
            'order_id'  => $data['order_id'] ?? null,
            'expected'  => $data['expected'] ?? '',
        );

        $events = get_option(self::EVENTS_OPTION, array());

        if (!is_array($events)) {
            $events = array();
        }

        $entry_key = $this->transaction_event_key($entry['own_account'], $entry['transaction_id']);

        foreach ($events as $existing_entry) {
            $existing_key = $this->transaction_event_key(
                $existing_entry['own_account'] ?? '',
                $existing_entry['transaction_id'] ?? ''
            );

            if (($existing_entry['type'] ?? '') === $type && $existing_key === $entry_key) {
                $this->notify_error_recipient($entry);
                return;
            }
        }

        $events[] = $entry;

        if (count($events) > 100) {
            $events = array_slice($events, -100);
        }

        update_option(self::EVENTS_OPTION, $events);

        $this->notify_error_recipient($entry);
    }

    protected function notify_error_recipient($entry) {
        $to = get_option(self::OPTION_ERROR_EMAIL, '');

        if (empty($to) || !is_email($to)) {
            return;
        }

        $type = $entry['type'];

        $email_events = get_option(self::OPTION_EMAIL_EVENTS, array());
        $enabled = (array) ($email_events['enabled'] ?? array());

        if (!in_array($type, $enabled, true)) {
            return;
        }

        $own_account = $entry['own_account'] ?? '';
        $transaction_id = $entry['transaction_id'] ?? '';

        if ($this->has_emailed_transaction_event($entry)) {
            return;
        }

        $defaults = $this->email_event_defaults();

        $subject = !empty($email_events['subjects'][$type]) ? $email_events['subjects'][$type] : $defaults[$type]['subject'];
        $body    = !empty($email_events['bodies'][$type])    ? $email_events['bodies'][$type]    : $defaults[$type]['body'];

        $type_label = $defaults[$type]['label'];

        $replacements = array(
            '%time%'     => $entry['timestamp'],
            '%site%'     => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            '%type%'     => $type_label,
            '%message%'  => $entry['message'],
            '%order%'    => !empty($entry['order_id']) ? $entry['order_id'] : '-',
            '%vs%'       => !empty($entry['tx_vs']) ? $entry['tx_vs'] : '-',
            '%amount%'   => !empty($entry['tx_amount']) ? number_format((float) $entry['tx_amount'], 2, ',', ' ') : '-',
            '%expected%' => !empty($entry['expected']) ? $entry['expected'] : '-',
        );

        $subject = str_replace(array_keys($replacements), array_values($replacements), $subject);
        $body    = str_replace(array_keys($replacements), array_values($replacements), $body);

        if (wp_mail($to, $subject, $body)) {
            $this->remember_emailed_transaction_event($own_account, $transaction_id, $type);
        }
    }

    private function transaction_event_key($own_account, $transaction_id) {
        return $own_account . '|' . $transaction_id;
    }

    /**
     * Transactions that have already been matched to an order, keyed like the event map. This
     * survives across syncs (the matched order leaves the on-hold set, so its VS disappears
     * from the batch) and is independent of email settings and of the 100-entry event log, so
     * a payment can never be matched first and reported as unmatched on a later run.
     */
    private function get_matched_transactions() {
        $matched = get_option(self::OPTION_MATCHED_TRANSACTIONS, array());

        if (!is_array($matched)) {
            return array();
        }

        $normalized = array();
        foreach ($matched as $key => $entry) {
            $normalized[$key] = $this->normalize_matched_transaction_entry($entry);
        }

        return $normalized;
    }

    private function remember_matched_transaction(&$matched, $own_account, $transaction_id, $date = '') {
        if ($transaction_id === '') {
            return false;
        }

        $key = $this->transaction_event_key($own_account, $transaction_id);
        $date = $this->normalize_date_string($date);

        if (isset($matched[$key])) {
            if ($date !== '' && empty($matched[$key]['date'])) {
                $matched[$key]['date'] = $date;

                return true;
            }

            return false;
        }

        $matched[$key] = array(
            'date' => $date !== '' ? $date : $this->today_date_string(),
        );

        return true;
    }

    private function prepare_matched_transactions($retention_cutoff_date = null) {
        $matched = $this->get_matched_transactions();
        $original = $matched;
        $events = get_option(self::EVENTS_OPTION, array());

        if (is_array($events)) {
            foreach ($events as $event) {
                if (($event['type'] ?? '') !== 'matched') {
                    continue;
                }

                $transaction_id = (string) ($event['transaction_id'] ?? '');
                if ($transaction_id === '') {
                    continue;
                }

                $key = $this->transaction_event_key($event['own_account'] ?? '', $transaction_id);
                if (isset($matched[$key])) {
                    continue;
                }

                $matched[$key] = array(
                    'date' => $this->normalize_date_string($event['timestamp'] ?? '') ?: $this->today_date_string(),
                );
            }
        }

        $pruned_original = $this->prune_matched_transactions($original, $retention_cutoff_date);
        $matched = $this->prune_matched_transactions($matched, $retention_cutoff_date);

        // Persist real cleanup, but avoid rewriting when old backfilled events are pruned
        // immediately and the stored option is already in its pruned form.
        if ($pruned_original !== $original || $matched !== $pruned_original) {
            update_option(self::OPTION_MATCHED_TRANSACTIONS, $matched);
        }
    }

    private function prune_matched_transactions($matched, $retention_cutoff_date = null) {
        $cutoff = $this->normalize_date_string($retention_cutoff_date ?? '') ?: $this->look_back_cutoff_date();

        foreach ($matched as $key => $entry) {
            $date = $entry['date'] ?? '';

            if ($date !== '' && $date < $cutoff) {
                unset($matched[$key]);
            }
        }

        // Backstop against a very large look-back window: the date prune is the primary bound,
        // but this keeps the autoloaded option from growing without limit. Insertion order is
        // preserved, so the oldest entries drop first.
        if (count($matched) > self::MATCHED_TRANSACTIONS_MAX) {
            $matched = array_slice($matched, -self::MATCHED_TRANSACTIONS_MAX, null, true);
        }

        return $matched;
    }

    private function normalize_matched_transaction_entry($entry) {
        if (is_array($entry)) {
            return array(
                'date' => $this->normalize_date_string($entry['date'] ?? ''),
            );
        }

        return array(
            'date' => $this->today_date_string(),
        );
    }

    private function normalize_date_string($date) {
        if (!is_string($date) || $date === '') {
            return '';
        }

        $parsed = date_create_immutable($date);

        return $parsed ? $parsed->format('Y-m-d') : '';
    }

    private function today_date_string() {
        return wp_date('Y-m-d');
    }

    private function look_back_cutoff_date() {
        return wp_date('Y-m-d', time() - $this->get_look_back_days() * DAY_IN_SECONDS);
    }

    /**
     * The superseded list stores "type|vs|amount|order_id" fingerprints, which cannot be
     * translated into the per-transaction map. It stays in use for as long as it can still
     * describe something FIO will hand back: the configured look-back window. Only once that
     * window has fully elapsed without being widened is the list dropped, so upgrading does
     * not re-notify about payments the merchant was already told about.
     */
    private function maybe_retire_deprecated_emailed_events() {
        $deprecated = get_option(self::DEPRECATED_OPTION_EMAILED_EVENTS, null);
        $state = get_option(self::OPTION_EMAILED_EVENTS_DEPRECATION, array());
        $state = is_array($state) ? $state : array();
        $look_back_days = $this->get_look_back_days();

        if (empty($deprecated)) {
            if (!empty($state)) {
                delete_option(self::OPTION_EMAILED_EVENTS_DEPRECATION);
            }
            return;
        }

        $started = isset($state['started']) ? (int) $state['started'] : 0;
        $granted = isset($state['days']) ? (int) $state['days'] : 0;

        if ($started < 1) {
            update_option(self::OPTION_EMAILED_EVENTS_DEPRECATION, array(
                'started' => current_time('timestamp'),
                'days'    => $look_back_days,
            ));
            return;
        }

        // A wider history setting extends the window rather than cutting it short.
        if ($look_back_days > $granted) {
            update_option(self::OPTION_EMAILED_EVENTS_DEPRECATION, array(
                'started' => $started,
                'days'    => $look_back_days,
            ));
            return;
        }

        if ((current_time('timestamp') - $started) >= $granted * DAY_IN_SECONDS) {
            delete_option(self::DEPRECATED_OPTION_EMAILED_EVENTS);
            delete_option(self::OPTION_EMAILED_EVENTS_DEPRECATION);
        }
    }

    /**
     * Consumes one entry from the deprecated list, reporting whether it suppressed this
     * event. Each legacy entry stands for exactly one notification that was already sent,
     * so it may suppress exactly one event in total. It is removed as it is used, otherwise
     * its content-based match would keep silencing every later payment that happens to share
     * the same VS and amount for as long as the list is kept.
     */
    private function consume_deprecated_emailed_event($entry) {
        $deprecated = get_option(self::DEPRECATED_OPTION_EMAILED_EVENTS, array());

        if (!is_array($deprecated) || empty($deprecated)) {
            return false;
        }

        $position = array_search($this->deprecated_event_fingerprint($entry), $deprecated, true);

        if ($position === false) {
            return false;
        }

        unset($deprecated[$position]);
        update_option(self::DEPRECATED_OPTION_EMAILED_EVENTS, array_values($deprecated));

        return true;
    }

    private function deprecated_event_fingerprint($entry) {
        return sprintf('%s|%s|%s|%s',
            $entry['type'],
            $entry['tx_vs'] ?? '',
            $entry['tx_amount'] ?? 0,
            $entry['order_id'] ?? 0
        );
    }

    private function get_emailed_transaction_events() {
        $emailed = get_option(self::OPTION_EMAILED_TRANSACTION_EVENTS, array());

        return is_array($emailed) ? $emailed : array();
    }

    private function has_emailed_transaction_event($entry) {
        $own_account = $entry['own_account'] ?? '';
        $transaction_id = $entry['transaction_id'] ?? '';
        $type = $entry['type'];

        $emailed = $this->get_emailed_transaction_events();
        $key = $this->transaction_event_key($own_account, $transaction_id);

        if (isset($emailed[$key]) && in_array($type, (array) $emailed[$key], true)) {
            return true;
        }

        // Absorbed by the deprecated list. The transaction is recorded in the per-transaction
        // map straight away, so every later sync identifies it exactly and never has to
        // consult the legacy list for it again.
        if ($this->consume_deprecated_emailed_event($entry)) {
            $this->remember_emailed_transaction_event($own_account, $transaction_id, $type);

            return true;
        }

        return false;
    }

    private function remember_emailed_transaction_event($own_account, $transaction_id, $type) {
        $emailed = $this->get_emailed_transaction_events();
        $key = $this->transaction_event_key($own_account, $transaction_id);

        $types = isset($emailed[$key]) && is_array($emailed[$key]) ? $emailed[$key] : array();

        if (in_array($type, $types, true)) {
            return;
        }

        $types[] = $type;
        $emailed[$key] = $types;

        // Insertion order is preserved, so the oldest transaction drops out first.
        if (count($emailed) > 500) {
            $emailed = array_slice($emailed, -500, null, true);
        }

        update_option(self::OPTION_EMAILED_TRANSACTION_EVENTS, $emailed);
    }

    private function email_event_defaults() {
        return array(
            'wrong_amount' => array(
                'label'   => __('Nesprávna suma', 'bank-sync'),
                'subject' => __('[%site%] FIO Bank Sync: Nesprávna suma', 'bank-sync'),
                'body'    => __("Čas: %time%\nTyp: Nesprávna suma\nSpráva: %message%\nObjednávka: %order%\nVS: %vs%\nSuma: %amount%\nOčakávaná suma: %expected%\n\nTáto správa bola odoslaná automaticky systémom M4W Bank Sync.", 'bank-sync'),
            ),
            'unmatched_payment' => array(
                'label'   => __('Nepárovaná platba', 'bank-sync'),
                'subject' => __('[%site%] FIO Bank Sync: Nepárovaná platba', 'bank-sync'),
                'body'    => __("Čas: %time%\nTyp: Nepárovaná platba\nSpráva: %message%\nObjednávka: %order%\nVS: %vs%\nSuma: %amount%\nOčakávaná suma: %expected%\n\nTáto správa bola odoslaná automaticky systémom M4W Bank Sync.", 'bank-sync'),
            ),
            'matched' => array(
                'label'   => __('Úspešne spárované', 'bank-sync'),
                'subject' => __('[%site%] FIO Bank Sync: Úspešne spárované', 'bank-sync'),
                'body'    => __("Čas: %time%\nTyp: Úspešne spárované\nSpráva: %message%\nObjednávka: %order%\nVS: %vs%\nSuma: %amount%\n\nTáto správa bola odoslaná automaticky systémom M4W Bank Sync.", 'bank-sync'),
            ),
            'duplicate_payment' => array(
                'label'   => __('Duplicitná platba', 'bank-sync'),
                'subject' => __('[%site%] FIO Bank Sync: Duplicitná platba', 'bank-sync'),
                'body'    => __("Čas: %time%\nTyp: Duplicitná platba\nSpráva: %message%\nObjednávka: %order%\nVS: %vs%\nSuma: %amount%\n\nTáto správa bola odoslaná automaticky systémom M4W Bank Sync.", 'bank-sync'),
            ),
        );
    }

    public static function get_events() {
        return get_option(self::EVENTS_OPTION, array());
    }
}

add_action('woocommerce_loaded', 'm4w_woo_bank_sync_bootstrap');

function m4w_woo_bank_sync_bootstrap() {
    new M4W_Woo_Bank_Transaction_Sync();
}
