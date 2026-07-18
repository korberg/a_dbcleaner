<?php
/**
 * a_dbcleaner — scheduled retention cleanup for PrestaShop stats tables.
 *
 * Purges ps_connections / ps_connections_source / ps_connections_page rows
 * older than a configurable retention window and removes orphaned ps_guest
 * rows, via a token-protected cron front controller. Optionally runs
 * OPTIMIZE TABLE on its own interval. See BACKLOG.md for planned additions.
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 *
 *  @author    Trilevik
 *  @copyright 2026 Trilevik
 *  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 */

if (!defined('_PS_VERSION_')) {
    exit;
}
use SafeTools\Logging\SafeLogger;

$sl_autoload = _PS_MODULE_DIR_ . 'safe_logger/bootstrap.php';
if (!class_exists(SafeLogger::class) && file_exists($sl_autoload)) {
    require_once $sl_autoload;
}
require_once _PS_MODULE_DIR_ . 'a_dbcleaner/classes/ADbCleanerService.php';

class A_Dbcleaner extends Module
{
    /** SafeLogger module prefix (declared to avoid PHP 8.2 dynamic-property deprecation) */
    public $safe_module_name = '';

    public function __construct()
    {
        $this->name = 'a_dbcleaner';
        $this->tab = 'administration';
        $this->version = '1.0.0';
        $this->author = 'Trilevik';
        $this->need_instance = 0;
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->l('AK Database Cleaner');
        $this->description = $this->l('Scheduled retention cleanup for connections, connections_source and guest tables, with periodic OPTIMIZE TABLE.');
        $this->ps_versions_compliancy = array('min' => '8.0', 'max' => _PS_VERSION_);
        $this->safe_module_name = 'A_DBCLEANER';
        if (class_exists(SafeLogger::class) && method_exists(SafeLogger::class, 'registerModuleToggle')) {
            SafeLogger::registerModuleToggle($this->name, $this->safe_module_name . '_LOGS_ON');
        }
    }

    public function install()
    {
        return parent::install()
            && Configuration::updateValue('A_DBCLEANER_RETENTION_DAYS', 90)
            && Configuration::updateValue('A_DBCLEANER_FREQUENCY_DAYS', 30)
            && Configuration::updateValue('A_DBCLEANER_OPTIMIZE_DAYS', 90)
            && Configuration::updateValue('A_DBCLEANER_LOGS_ON', false)
            && Configuration::updateValue('A_DBCLEANER_CRON_TOKEN', Tools::passwdGen(32));
    }

    public function uninstall()
    {
        return parent::uninstall()
            && Configuration::deleteByName('A_DBCLEANER_RETENTION_DAYS')
            && Configuration::deleteByName('A_DBCLEANER_FREQUENCY_DAYS')
            && Configuration::deleteByName('A_DBCLEANER_OPTIMIZE_DAYS')
            && Configuration::deleteByName('A_DBCLEANER_LOGS_ON')
            && Configuration::deleteByName('A_DBCLEANER_CRON_TOKEN')
            && Configuration::deleteByName('A_DBCLEANER_LAST_RUN')
            && Configuration::deleteByName('A_DBCLEANER_LAST_OPTIMIZE')
            && Configuration::deleteByName('A_DBCLEANER_LAST_REPORT');
    }

    /* ---------------------------------------------------------------------
     * Cleaner entry point — shared by the cron controller and the BO button
     * ------------------------------------------------------------------- */

    /**
     * @param bool   $force   bypass the frequency throttle
     * @param string $trigger 'cron' | 'manual' (report/log labelling only)
     *
     * @return array ['ran' => bool, 'reason' => string] or ['ran' => true, 'report' => array]
     */
    public function runCleaner(bool $force, string $trigger): array
    {
        $retention = (int) Configuration::get('A_DBCLEANER_RETENTION_DAYS');
        $retention = max(30, $retention ?: 90);
        $frequency = (int) Configuration::get('A_DBCLEANER_FREQUENCY_DAYS');
        $frequency = min(365, max(1, $frequency ?: 30));

        // Self-throttle: the hosting cron may fire more often than the
        // configured frequency (e.g. daily) — extra hits are cheap no-ops.
        // 6h grace so a cron firing slightly early doesn't slip a whole cycle.
        $lastRun = Configuration::get('A_DBCLEANER_LAST_RUN');
        if (!$force && $lastRun) {
            $nextDue = strtotime($lastRun) + ($frequency * 86400) - 21600;
            if (time() < $nextDue) {
                return array(
                    'ran' => false,
                    'reason' => sprintf(
                        'Skipped — frequency is %d days, next run due %s. Add &force=1 to override.',
                        $frequency,
                        date('Y-m-d H:i', $nextDue)
                    ),
                );
            }
        }

        // Optimize on its own (longer) interval, piggybacking on the same run.
        $optimizeDays = (int) Configuration::get('A_DBCLEANER_OPTIMIZE_DAYS');
        $doOptimize = false;
        if ($optimizeDays > 0) {
            $lastOptimize = Configuration::get('A_DBCLEANER_LAST_OPTIMIZE');
            $doOptimize = !$lastOptimize
                || strtotime($lastOptimize) <= (time() - $optimizeDays * 86400);
        }

        @set_time_limit(0);
        $this->safeLog('Cleaner run start (' . $trigger . ($force ? ', forced' : '') . ')');

        $service = new ADbCleanerService(function ($message, $type = 'debug') {
            $this->safeLog($message, $type);
        });

        try {
            $report = $service->run($retention, $doOptimize);
        } catch (\Throwable $e) {
            // Surface the failure in the response instead of a naked 500;
            // LAST_RUN is intentionally NOT updated so the next cron retries.
            $where = basename($e->getFile()) . ':' . $e->getLine();
            $this->safeLog('Cleaner run FAILED: ' . $e->getMessage() . ' @ ' . $where, 'error');
            Configuration::updateValue('A_DBCLEANER_LAST_REPORT', json_encode(array(
                'trigger' => $trigger,
                'time' => date('Y-m-d H:i:s'),
                'error' => $e->getMessage() . ' @ ' . $where,
            )));
            return array(
                'ran' => false,
                'reason' => 'ERROR: ' . $e->getMessage() . ' @ ' . $where,
            );
        }

        Configuration::updateValue('A_DBCLEANER_LAST_RUN', date('Y-m-d H:i:s'));
        if ($doOptimize && empty($report['optimize_skipped'])) {
            Configuration::updateValue('A_DBCLEANER_LAST_OPTIMIZE', date('Y-m-d H:i:s'));
        }
        Configuration::updateValue('A_DBCLEANER_LAST_REPORT', json_encode(
            array('trigger' => $trigger, 'time' => date('Y-m-d H:i:s')) + $report
        ));

        return array('ran' => true, 'report' => $report);
    }

    /**
     * Plain-text summary of a runCleaner() result — cron HTTP response and
     * BO confirmation share this.
     */
    public function formatRunResult(array $result): string
    {
        if (empty($result['ran'])) {
            return 'a_dbcleaner: ' . ($result['reason'] ?? 'skipped');
        }
        $r = $result['report'];
        if (isset($r['error'])) {
            return 'a_dbcleaner: ERROR — ' . $r['error'];
        }
        $lines = array(
            'a_dbcleaner run complete' . (!empty($r['partial']) ? ' (PARTIAL — time budget hit, rerun with force=1)' : ''),
            'Cutoff: ' . $r['cutoff'] . ' (' . $r['retention_days'] . ' days)',
            'Deleted connections_source: ' . $r['connections_source'],
            'Deleted connections_page:   ' . $r['connections_page'],
            'Deleted connections:        ' . $r['connections'],
            'Deleted guest (orphans):    ' . $r['guest'],
            'Deleted ts_guest_source:    ' . ($r['ts_guest_source'] ?? 0),
        );
        if (isset($r['optimize'])) {
            foreach ($r['optimize'] as $table => $msg) {
                $lines[] = 'Optimize ' . $table . ': ' . $msg;
            }
        } elseif (!empty($r['optimize_skipped'])) {
            $lines[] = 'Optimize: skipped (partial run) — stays due for the next run';
        }
        $lines[] = 'Duration: ' . $r['duration_s'] . 's';
        return implode("\n", $lines);
    }

    /* ---------------------------------------------------------------------
     * BO configuration page
     * ------------------------------------------------------------------- */

    public function getContent()
    {
        $output = '';

        if (Tools::isSubmit('submitADbcleanerModule')) {
            $output .= $this->postProcess();
        }

        if (Tools::isSubmit('submitADbcleanerRunNow')) {
            $result = $this->runCleaner(true, 'manual');
            $text = nl2br(htmlspecialchars($this->formatRunResult($result)));
            $output .= (!empty($result['ran']) && empty($result['report']['partial']))
                ? $this->displayConfirmation($text)
                : $this->displayWarning($text);
        }

        return $output . $this->renderInfoBlock() . $this->renderForm();
    }

    protected function postProcess()
    {
        $output = '';

        $retention = (int) Tools::getValue('A_DBCLEANER_RETENTION_DAYS');
        if ($retention < 30) {
            $retention = 30;
            $output .= $this->displayWarning($this->l('Retention below 30 days would delete data inside the paid-attribution window — clamped to 30.'));
        }
        if ($retention < 90 && Module::isEnabled('trafficsources')) {
            $output .= $this->displayWarning($this->l('trafficsources is installed: its reports and order-time fallback read connections_source up to 90 days back. Retention below 90 days will shorten those reports.'));
        }

        $frequency = min(365, max(1, (int) Tools::getValue('A_DBCLEANER_FREQUENCY_DAYS')));

        $optimize = (int) Tools::getValue('A_DBCLEANER_OPTIMIZE_DAYS');
        if ($optimize !== 0) {
            $optimize = min(365, max(7, $optimize));
        }

        Configuration::updateValue('A_DBCLEANER_RETENTION_DAYS', $retention);
        Configuration::updateValue('A_DBCLEANER_FREQUENCY_DAYS', $frequency);
        Configuration::updateValue('A_DBCLEANER_OPTIMIZE_DAYS', $optimize);
        Configuration::updateValue('A_DBCLEANER_LOGS_ON', (bool) Tools::getValue('A_DBCLEANER_LOGS_ON'));

        return $output . $this->displayConfirmation($this->l('Settings updated'));
    }

    /**
     * Info panel above the form: cron URL, ready-to-paste crontab line,
     * last-run summary.
     */
    protected function renderInfoBlock(): string
    {
        $token = Configuration::get('A_DBCLEANER_CRON_TOKEN');
        $cronUrl = $this->context->link->getModuleLink($this->name, 'cron', array('token' => $token), true);
        $frequency = min(365, max(1, (int) Configuration::get('A_DBCLEANER_FREQUENCY_DAYS') ?: 30));

        // The module self-throttles to the configured frequency, so the server
        // cron only needs to fire at least that often; a tighter schedule is
        // harmless (extra hits return "Skipped").
        if ($frequency >= 28) {
            $cronExpr = '30 4 1 * *'; // monthly, 1st at 04:30
        } elseif ($frequency >= 7) {
            $cronExpr = '30 4 * * 1'; // weekly, Monday 04:30
        } else {
            $cronExpr = '30 4 * * *'; // daily 04:30
        }
        $cronLine = $cronExpr . ' curl -fsS "' . $cronUrl . '" >/dev/null 2>&1';

        $html = '<div class="panel"><h3><i class="icon icon-time"></i> ' . $this->l('Cron setup') . '</h3>'
            . '<p>' . $this->l('Cron URL (keep the token secret):') . '</p>'
            . '<p><code>' . htmlspecialchars($cronUrl) . '</code></p>'
            . '<p>' . $this->l('Crontab line matching the configured frequency:') . '</p>'
            . '<p><code>' . htmlspecialchars($cronLine) . '</code></p>'
            . '<p class="help-block">' . $this->l('The module skips runs closer together than the configured frequency, so a daily server cron is also safe. Append &force=1 to bypass the throttle (e.g. to finish a partial run).') . '</p>';

        $lastReport = json_decode((string) Configuration::get('A_DBCLEANER_LAST_REPORT'), true);
        if (is_array($lastReport)) {
            $html .= '<hr><h4>' . $this->l('Last run') . ' (' . htmlspecialchars($lastReport['time'] ?? '?')
                . ', ' . htmlspecialchars($lastReport['trigger'] ?? '?') . ')</h4>'
                . '<pre>' . htmlspecialchars($this->formatRunResult(array('ran' => true, 'report' => $lastReport))) . '</pre>';
        } else {
            $html .= '<hr><p class="help-block">' . $this->l('No run recorded yet.') . '</p>';
        }

        return $html . '</div>';
    }

    protected function renderForm()
    {
        $helper = new HelperForm();

        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $helper->module = $this;
        $helper->default_form_language = $this->context->language->id;
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG', 0);

        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitADbcleanerModule';
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false)
            . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');

        $helper->tpl_vars = array(
            'fields_value' => $this->getConfigFormValues(),
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id,
        );

        return $helper->generateForm(array($this->getConfigForm()));
    }

    protected function getConfigForm()
    {
        return array(
            'form' => array(
                'legend' => array(
                    'title' => $this->l('Settings'),
                    'icon' => 'icon-cogs',
                ),
                'input' => array(
                    array(
                        'type' => 'text',
                        'label' => $this->l('Retention period (days)'),
                        'name' => 'A_DBCLEANER_RETENTION_DAYS',
                        'class' => 'fixed-width-sm',
                        'suffix' => $this->l('days'),
                        'desc' => $this->l('Rows older than this are deleted. Minimum 30. Keep at 90 or above while trafficsources is installed (its reports read 90 days back).'),
                    ),
                    array(
                        'type' => 'text',
                        'label' => $this->l('Run frequency (days)'),
                        'name' => 'A_DBCLEANER_FREQUENCY_DAYS',
                        'class' => 'fixed-width-sm',
                        'suffix' => $this->l('days'),
                        'desc' => $this->l('Minimum days between runs. Cron hits arriving earlier are skipped (self-throttle).'),
                    ),
                    array(
                        'type' => 'text',
                        'label' => $this->l('OPTIMIZE TABLE interval (days)'),
                        'name' => 'A_DBCLEANER_OPTIMIZE_DAYS',
                        'class' => 'fixed-width-sm',
                        'suffix' => $this->l('days'),
                        'desc' => $this->l('Rebuild the purged tables to return freed disk space. 0 = never. Runs inside the same cron hit when due; InnoDB reports "does not support optimize, doing recreate + analyze" — that is normal.'),
                    ),
                    array(
                        'type' => 'switch',
                        'label' => $this->l('Logs on'),
                        'name' => 'A_DBCLEANER_LOGS_ON',
                        'is_bool' => true,
                        'desc' => $this->l('Save run logs via SafeLogger'),
                        'values' => array(
                            array(
                                'id' => 'logs_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ),
                            array(
                                'id' => 'logs_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ),
                        ),
                    ),
                ),
                'submit' => array(
                    'title' => $this->l('Save'),
                ),
                'buttons' => array(
                    array(
                        'title' => $this->l('Run cleanup now'),
                        'name' => 'submitADbcleanerRunNow',
                        'type' => 'submit',
                        'class' => 'btn btn-default pull-left',
                        'icon' => 'process-icon-refresh',
                    ),
                ),
            ),
        );
    }

    protected function getConfigFormValues()
    {
        // NB: Configuration::get()'s 2nd parameter is $idLang, NOT a default —
        // pass the key only.
        return array(
            'A_DBCLEANER_RETENTION_DAYS' => (int) Configuration::get('A_DBCLEANER_RETENTION_DAYS') ?: 90,
            'A_DBCLEANER_FREQUENCY_DAYS' => (int) Configuration::get('A_DBCLEANER_FREQUENCY_DAYS') ?: 30,
            'A_DBCLEANER_OPTIMIZE_DAYS' => (int) Configuration::get('A_DBCLEANER_OPTIMIZE_DAYS'),
            'A_DBCLEANER_LOGS_ON' => Configuration::get('A_DBCLEANER_LOGS_ON'),
        );
    }

    /* ---------------------------------------------------------------------
     * Logging (SafeLogger pattern shared across ak modules)
     * ------------------------------------------------------------------- */

    public function safeLog($message, string $type = 'debug'): void
    {
        static $safeLoggerMissingNotified = false;

        if (!class_exists(\SafeTools\Logging\SafeLogger::class)) {
            $bootstrap = _PS_MODULE_DIR_ . 'safe_logger/bootstrap.php';
            if (file_exists($bootstrap)) {
                require_once $bootstrap;
            }
        }

        if (
            class_exists(\SafeTools\Logging\SafeLogger::class)
            && method_exists(\SafeTools\Logging\SafeLogger::class, 'log')
        ) {
            \SafeTools\Logging\SafeLogger::log($message, $type);
            return;
        }

        if (!$safeLoggerMissingNotified) {
            $this->devLog(
                "ERR: SafeLogger method does not exist. File: '" . basename(__FILE__) . "'",
                'error'
            );
            $safeLoggerMissingNotified = true;
        }

        $this->devLog($message, $type);
    }

    protected function devLog($message, string $type = 'debug'): void
    {
        $logDir = _PS_ROOT_DIR_ . '/log';

        if (!file_exists($logDir)) {
            mkdir($logDir, 0755, true);
        }
        // The log dir sits inside the webroot — block direct HTTP access.
        if (!file_exists($logDir . '/.htaccess')) {
            @file_put_contents(
                $logDir . '/.htaccess',
                "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n"
            );
        }

        $logfile = $logDir . '/' . basename(__FILE__) . '_devlog_' . date('Y-m-d') . '.log';
        $timestamp = date('Y-m-d H:i:s');
        $level = strtoupper($type);

        if (is_array($message) || is_object($message)) {
            $out = sprintf("[%s] [%s] Array/Object:\n", $timestamp, $level);
            foreach (explode("\n", trim(print_r($message, true))) as $line) {
                $out .= $line . "\n";
            }
        } else {
            $out = sprintf("[%s] [%s] %s\n", $timestamp, $level, (string) $message);
        }

        file_put_contents($logfile, $out, FILE_APPEND);
    }
}
