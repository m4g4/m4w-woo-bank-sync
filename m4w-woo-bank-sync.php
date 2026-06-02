<?php
/*
Plugin Name: M4W Bank Sync
Description: Syncs bank transactions automatically.
Version: 1.0
*/

if (!defined('ABSPATH')) {
    exit;
}

class M4W_Woo_Bank_Transaction_Sync {

    private $SETTINGS_PAGE = 'm4w_bank_sync_settings';
    const OPTION_GROUP  = 'm4w_bank_sync_options';
    const OPTION_ENABLED  = 'm4w_bank_sync_enabled';
    const OPTION_TOKENS   = 'm4w_bank_sync_fio_tokens';
    const OPTION_LOGGING   = 'm4w_bank_sync_enable_logging';
    const OPTION_TESTING = 'm4w_bank_sync_testing_mode';
    const OPTION_SCHEDULE = 'm4w_bank_sync_schedule';
    const CRON_HOOK       = 'm4w_bank_transaction_sync_cron';
    const LOG_OPTION      = 'm4w_bank_sync_log';
    const API_URL         = 'https://fioapi.fio.cz/v1/rest/periods';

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
        add_options_page(
            __('Synchronizácia FIO účtov', 'bank-sync'),
            __('FIO Bank Sync', 'bank-sync'),
            'manage_options',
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

        if (!$this->has_on_hold_orders()) {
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

        if (!$this->has_on_hold_orders()) {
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

            <h3><?php _e('Log', 'bank-sync'); ?></h3>
            <textarea readonly style="width: 100%; height: 400px; font-family: monospace;"><?php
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

        $on_hold_orders = $this->get_on_hold_order_ids();

        if (empty($on_hold_orders)) {
            $this->log(__('No on-hold orders found. Stopping FIO bank transaction sync schedule.', 'bank-sync'));
            wp_clear_scheduled_hook(self::CRON_HOOK);
            return;
        }

        $this->log(__('Starting FIO bank transaction sync...', 'bank-sync'));

        $tokens = get_option(self::OPTION_TOKENS, array());
        $processed_total = 0;

        $last_run = get_option('m4w_bank_sync_last_run', false);
        if ($last_run) {
            $last_run_date = date('Y-m-d', strtotime($last_run));
            $seven_days_ago = date('Y-m-d', strtotime('-7 days'));
            $date_from = ($last_run_date > $seven_days_ago) ? $seven_days_ago : $last_run_date;
        } else {
            $date_from = date('Y-m-d', strtotime('-7 days'));
        }

        $this->log(sprintf(__('Fetching from %s', 'bank-sync'), $date_from));

        $date_to = date('Y-m-d');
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

            $processed = $this->process_on_hold_orders($transactions, $on_hold_orders);
            $processed_total += $processed;

            $summary['tx_count'] = count($transactions);
            $summary['matched'] = $processed;
            $account_summary[] = $summary;
        }

        $this->log($this->format_accounts_summary($account_summary));

        update_option('m4w_bank_sync_last_run', current_time('mysql'));
        $this->log(sprintf(__('Sync completed. Total orders processed: %d', 'bank-sync'), $processed_total));

        if (!$this->has_on_hold_orders()) {
            $this->log(__('No on-hold orders remain. Stopping FIO bank transaction sync schedule.', 'bank-sync'));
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

        $transactions = array();

        foreach ($xml->TransactionList->Transaction as $tx) {
            $columns = $tx->children();

            $column_data = array();
            foreach ($columns as $column) {
                $name = $column->getName();
                $column_data[$name] = (string) $column;
            }

            $amount = isset($column_data['column_1']) ? floatval(str_replace(',', '.', $column_data['column_1'])) : 0;
            $vs = isset($column_data['column_5']) ? trim($column_data['column_5']) : '';

            if ($amount > 0 && !empty($vs)) {
                $transactions[] = array(
                    'amount' => $amount,
                    'vs'    => $vs,
                );
            }
        }

        return $transactions;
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

    protected function process_on_hold_orders($transactions, $orders = null) {
        $is_testing = get_option(self::OPTION_TESTING, 0);

        if ($is_testing) {
            $this->log(__('Testovací režim: Kontrola objednávok...', 'bank-sync'));
        }

        if ($orders === null) {
            $orders = $this->get_on_hold_order_ids();
        }

        if (empty($orders)) {
            return 0;
        }

        $processed = 0;

        foreach ($orders as $order_id) {
            $order = wc_get_order($order_id);

            if (!$order) {
                continue;
            }

            if (!$order->has_status('on-hold')) {
                continue;
            }

            $order_total = $order->get_total();
            $vs = $order->get_meta('_order_variable_symbol') ?: (string) $order->get_id();

            foreach ($transactions as $tx) {
                $tx_vs = $tx['vs'] ?? '';
                $tx_amount = $tx['amount'] ?? 0;

                if ($tx_vs === $vs && $tx_amount >= $order_total) {
                    if ($is_testing) {
                        $this->log(sprintf(
                            __('TEST: Order #%d by sa zmenil na "processing". VS: %s, Amount: %s', 'bank-sync'),
                            $order_id,
                            $vs,
                            number_format($tx_amount, 2, ',', ' ')
                        ));
                    } else {
                        $order->update_status('processing', sprintf(
                            __('Paid via FIO bank sync. VS: %s, Amount: %s', 'bank-sync'),
                            $vs,
                            number_format($tx_amount, 2, ',', ' ')
                        ));
                        $this->log(sprintf(
                            __('Order #%d: zmenený na "processing". VS: %s, Amount: %s', 'bank-sync'),
                            $order_id,
                            $vs,
                            number_format($tx_amount, 2, ',', ' ')
                        ));
                    }
                    $processed++;
                    break;
                }
            }
        }

        if ($is_testing && $processed > 0) {
            $this->log(sprintf(__('Testovací režim: Celkom by sa spracovalo %d objednávok.', 'bank-sync'), $processed));
        }

        return $processed;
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

    protected function log($message) {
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

        error_log('FIO Sync: ' . $message);
    }

    public static function get_log() {
        return get_option(self::LOG_OPTION, array());
    }

    public static function clear_log() {
        update_option(self::LOG_OPTION, array());
    }
}

if (!function_exists('m4w_woo_bank_sync_bootstrap')) {
    function m4w_woo_bank_sync_bootstrap() {
        static $loaded = false;

        if ($loaded || (!class_exists('WooCommerce') && !function_exists('WC'))) {
            return;
        }

        $loaded = true;
        new M4W_Woo_Bank_Transaction_Sync();
    }
}

if (did_action('plugins_loaded')) {
    m4w_woo_bank_sync_bootstrap();
} else {
    add_action('plugins_loaded', 'm4w_woo_bank_sync_bootstrap', 0);
}
