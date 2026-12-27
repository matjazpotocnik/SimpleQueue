<?php

declare(strict_types=1);

namespace ProcessWire;

use SimpleWire\Queue\DatabaseDriver;
use SimpleWire\Queue\Queue;

/** @property ProcessWire $wire */
class SimpleQueue extends WireData implements Module, ConfigurableModule
{
    /** @var Queue */
    protected $queue;

    /** @return array<string, mixed> */
    public static function getModuleInfo(): array
    {
        return [
            'title'    => 'SimpleQueue',
            'version'  => '0.2.2',
            'summary'  => 'Background job queue with priority, delayed execution, retries, LazyCron processing, and an admin dashboard.',
            'icon'     => 'tasks',
            'author'   => 'WireCodex, Matjaž Potočnik, AI',
            'href'     => 'https://github.com/matjazpotocnik/SimpleQueue',
            'autoload' => true,
            'singular' => true,
            'requires' => 'ProcessWire>=3.0.200,PHP>=8.1',
            'installs' => ['ProcessSimpleQueue'],
        ];
    }

    // ========================================
    // Lifecycle
    // ========================================

    private static function registerAutoloader(): void
    {
        static $registered = false;
        if ($registered) return;

        spl_autoload_register(static function (string $class): void {
            $prefix = 'SimpleWire\\Queue\\';
            if (!str_starts_with($class, $prefix)) return;
            $relative = substr($class, strlen($prefix));
            // Support drivers/ subfolder: e.g. SimpleWire\Queue\FileDriver → classes/drivers/FileDriver.php
            $file = __DIR__ . '/classes/' . str_replace('\\', '/', $relative) . '.php';
            if (!file_exists($file)) {
                $file = __DIR__ . '/classes/drivers/' . $relative . '.php';
            }
            if (file_exists($file)) require_once $file;
        });
        $registered = true;
    }

    public function init(): void
    {
        self::registerAutoloader();

        $config = array_merge(
            Queue::getDefaults(),
            (array) $this->wire('modules')->getConfig($this)
        );

        $this->queue = new Queue($this->wire, $config);

        $this->wire('simplequeue', $this->queue);

        require_once __DIR__ . '/functions.php';
    }

    // ========================================
    // Install / Uninstall
    // ========================================

    public function ___install(): void
    {
        $cachePath = $this->wire('config')->paths->cache . 'SimpleWire/Queue/';
        if (!is_dir($cachePath)) {
            wireMkdir($cachePath, true);
        }

        $jobsPath = $this->wire('config')->paths->site . 'jobs/';
        if (!is_dir($jobsPath)) {
            wireMkdir($jobsPath, true);
        }
    }

    public function ___upgrade(int|string $fromVersion, int|string $toVersion): void
    {
        self::registerAutoloader();
        DatabaseDriver::upgradePayloadStorage($this->wire());
    }

    public function ___uninstall(): void
    {
        $this->wire()->cache->delete('simplequeue_paused');

        // Remove file-driver cache directory
        $cacheDir = $this->wire('config')->paths->cache . 'SimpleWire/Queue/';
        if (is_dir($cacheDir)) {
            wireRmdir($cacheDir, true);
        }

        // Drop any existing database queue table without creating it first.
        try {
            self::registerAutoloader();
            $driver = new DatabaseDriver($this->wire, false);
            $driver->dropTable();
        } catch (\Throwable $e) {
            // Table may not exist — safe to ignore
        }
    }

    // ========================================
    // Config UI
    // ========================================

    /** @param array<string, mixed> $data */
    public static function getModuleConfigInputfields(array $data): InputfieldWrapper
    {
        $data += Queue::getDefaults();
        $modules = wire()->modules;

        /** @var InputfieldWrapper $wrapper */
        $wrapper = $modules->get('InputfieldWrapper');

        if (wire()->user->isSuperuser()) {
            $adminUrl = wire()->config->urls->admin;
            $dashboard = $modules->get('InputfieldButton');
            $dashboard->setSecondary(true);
            $dashboard->wrapAttr('style', 'margin-top: 0 !important; margin-right: 0 !important; margin-bottom: 20px !important; margin-left: 0 !important');
            $dashboard->icon = 'dashboard';
            if ($modules->isInstalled('ProcessSimpleQueue')) {
                $dashboard->value = 'Open dashboard';
                $dashboard->href = $adminUrl . 'setup/simple-queue/';
            } elseif ($modules->isInstallable('ProcessSimpleQueue', true)) {
                $dashboard->value = 'Install dashboard';
                $dashboard->href = $adminUrl . 'module/installConfirm?name=ProcessSimpleQueue';
            } else {
                $dashboard->value = 'Dashboard not found';
                $dashboard->href = $adminUrl . 'module/';
            }
            $wrapper->add($dashboard);
        }

        // ---- Driver & Throughput ----

        /** @var InputfieldFieldset $fieldset */
        $fieldset        = $modules->get('InputfieldFieldset');
        $fieldset->label = 'Driver & Throughput';
        $fieldset->icon  = 'tasks';

        /** @var InputfieldSelect $field */
        $field              = $modules->get('InputfieldSelect');
        $field->name        = 'queue_driver';
        $field->label       = 'Queue Driver';
        $field->description = 'Storage driver for the queue';
        $field->addOption('FileDriver', 'File Driver (JSON files)');
        $field->addOption('DatabaseDriver', 'Database Driver (ProcessWire database)');
        $field->value       = $data['queue_driver'] ?? 'FileDriver';
        $field->columnWidth = 50;
        $fieldset->add($field);

        /** @var InputfieldInteger $field */
        $field              = $modules->get('InputfieldInteger');
        $field->name        = 'queue_jobsPerRun';
        $field->label       = 'Jobs Per Run';
        $field->description = 'Maximum number of jobs to process in each LazyCron run';
        $field->value       = $data['queue_jobsPerRun'] ?? 10;
        $field->min         = 1;
        $field->max         = 100;
        $field->columnWidth = 50;
        $fieldset->add($field);

        $wrapper->add($fieldset);

        // ---- LazyCron Settings ----

        /** @var InputfieldFieldset $fieldset */
        $fieldset        = $modules->get('InputfieldFieldset');
        $fieldset->label = 'LazyCron Settings';
        $fieldset->icon  = 'clock-o';
        if (!$modules->isInstalled('LazyCron')) {
            $fieldset->notes = 'Install LazyCron to run jobs and prune completed jobs automatically. Manual processing does not require it.';
        }

        /** @var InputfieldCheckbox $field */
        $field              = $modules->get('InputfieldCheckbox');
        $field->name        = 'queue_processOnLazyCron';
        $field->label       = 'Process via LazyCron';
        $field->description = 'Automatically process the queue using ProcessWire LazyCron';
        $field->set('checked', !empty($data['queue_processOnLazyCron']));
        $field->columnWidth = 50;
        $fieldset->add($field);

        /** @var InputfieldSelect $field */
        $field              = $modules->get('InputfieldSelect');
        $field->name        = 'queue_lazyCronInterval';
        $field->label       = 'LazyCron Interval';
        $field->description = 'How often to process the queue automatically';
        $field->addOption('every30Seconds', 'Every 30 seconds');
        $field->addOption('everyMinute', 'Every minute');
        $field->addOption('every2Minutes', 'Every 2 minutes');
        $field->addOption('every5Minutes', 'Every 5 minutes');
        $field->addOption('every15Minutes', 'Every 15 minutes');
        $field->addOption('every30Minutes', 'Every 30 minutes');
        $field->addOption('everyHour', 'Every hour');
        $field->value       = $data['queue_lazyCronInterval'] ?? 'everyMinute';
        $field->showIf      = 'queue_processOnLazyCron=1';
        $field->columnWidth = 50;
        $fieldset->add($field);

        $wrapper->add($fieldset);

        // ---- Pruning ----

        /** @var InputfieldFieldset $fieldset */
        $fieldset        = $modules->get('InputfieldFieldset');
        $fieldset->label = 'Pruning';
        $fieldset->icon  = 'trash';

        /** @var InputfieldCheckbox $field */
        $field              = $modules->get('InputfieldCheckbox');
        $field->name        = 'queue_autoPrune';
        $field->label       = 'Auto-Prune Completed Jobs';
        $field->description = 'Check once per day and remove completed jobs after the selected retention period';
        $field->set('checked', !empty($data['queue_autoPrune']));
        $field->columnWidth = 50;
        $fieldset->add($field);

        /** @var InputfieldSelect $field */
        $field              = $modules->get('InputfieldSelect');
        $field->name        = 'queue_pruneAfter';
        $field->label       = 'Keep Completed Jobs';
        $field->description = 'Remove completed jobs older than this period';
        $field->addOption('86400', '1 day');
        $field->addOption('259200', '3 days');
        $field->addOption('604800', '1 week');
        $field->addOption('1209600', '2 weeks');
        $field->addOption('2592000', '30 days');
        $field->addOption('7776000', '90 days');
        $field->value       = $data['queue_pruneAfter'] ?? 604800;
        $field->showIf      = 'queue_autoPrune=1';
        $field->columnWidth = 50;
        $fieldset->add($field);

        $wrapper->add($fieldset);

        return $wrapper;
    }
}
