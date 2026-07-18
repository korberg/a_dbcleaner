<?php
/**
 * a_dbcleaner cron endpoint.
 *
 * URL: index.php?fc=module&module=a_dbcleaner&controller=cron&token=XXXX
 * Optional: &force=1 to bypass the frequency throttle (also finishes a
 * partial run whose time budget was hit).
 *
 * All work happens in init() and ends with die() — the normal front
 * controller template pipeline is never reached.
 *
 *  @author    Trilevik
 *  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class A_DbcleanerCronModuleFrontController extends ModuleFrontController
{
    public function init()
    {
        $stored = (string) Configuration::get('A_DBCLEANER_CRON_TOKEN');
        $given = (string) Tools::getValue('token');

        if ($stored === '' || $given === '' || !hash_equals($stored, $given)) {
            header('HTTP/1.1 403 Forbidden');
            die('a_dbcleaner: invalid token');
        }

        @set_time_limit(0);
        @ignore_user_abort(true);

        /** @var A_Dbcleaner $module */
        $module = $this->module;

        try {
            $result = $module->runCleaner((bool) Tools::getValue('force'), 'cron');
        } catch (\Throwable $e) {
            header('HTTP/1.1 500 Internal Server Error');
            header('Content-Type: text/plain; charset=utf-8');
            die('a_dbcleaner: FATAL — ' . $e->getMessage()
                . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
        }

        header('Content-Type: text/plain; charset=utf-8');
        die($module->formatRunResult($result) . "\n");
    }
}
