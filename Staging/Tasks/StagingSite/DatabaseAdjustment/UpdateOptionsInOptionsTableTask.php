<?php

namespace WPStaging\Staging\Tasks\StagingSite\DatabaseAdjustment;

use WPStaging\Backup\BackupRetentionHandler;
use WPStaging\Backup\Storage\SftpProfileStore;
use WPStaging\Backup\Task\Tasks\JobBackup\FinishBackupTask;
use WPStaging\Framework\Adapter\Database;
use WPStaging\Framework\Adapter\WpAdapter;
use WPStaging\Framework\CloningProcess\ExcludedPlugins;
use WPStaging\Framework\Facades\Hooks;
use WPStaging\Framework\Job\Dto\StepsDto;
use WPStaging\Framework\Job\Dto\TaskResponseDto;
use WPStaging\Framework\Queue\SeekableQueueInterface;
use WPStaging\Framework\ThirdParty\FreemiusScript;
use WPStaging\Framework\Utils\Cache\Cache;
use WPStaging\Framework\Utils\Urls;
use WPStaging\Staging\CloneOptions;
use WPStaging\Staging\FirstRun;
use WPStaging\Staging\Service\StagingSetup;
use WPStaging\Staging\Service\StagingSitePermalinks;
use WPStaging\Staging\Sites;
use WPStaging\Staging\Tasks\DatabaseAdjustmentTask;
use WPStaging\Vendor\Psr\Log\LoggerInterface;




class UpdateOptionsInOptionsTableTask extends DatabaseAdjustmentTask
{



    const FILTER_CLONING_UPDATE_ACTIVE_PLUGINS = 'wpstg.cloning.update_active_plugins';

 
    const FILTER_CLONING_PRESERVE_UPLOAD_PATH = 'wpstg.cloning.preserve_upload_path';




    protected $excludedPlugins;




    protected $freemiusScript;









    public function __construct(LoggerInterface $logger, Cache $cache, StepsDto $stepsDto, SeekableQueueInterface $taskQueue, Urls $urls, Database $database, FreemiusScript $freemiusScript, ExcludedPlugins $excludedPlugins)
    {
        parent::__construct($logger, $cache, $stepsDto, $taskQueue, $urls, $database);
        $this->freemiusScript  = $freemiusScript;
        $this->excludedPlugins = $excludedPlugins;
    }




    public static function getTaskName()
    {
        return 'staging_update_options';
    }




    public static function getTaskTitle()
    {
        return 'Update options in options table';
    }




    public function execute()
    {
        $this->setup();
        $this->updateOptionsTable();

        return $this->generateResponse();
    }

    protected function updateOptionsTable(): bool
    {
        if ($this->isOptionsTableExcluded()) {
            $this->logger->warning("Table {$this->getOptionsTableName()} is excluded. Skipping.");
            return true;
        }

        $updateOrInsert = [
            'wpstg_is_staging_site' => 'true',
            'blog_public'           => 0,
            FirstRun::FIRST_RUN_KEY => 'true',
        ];

        $jobType      = $this->jobDataDto->getJobType();
        $cloneOptions = [
            FirstRun::MAILS_DISABLED_KEY          => !((bool) $this->jobDataDto->getIsEmailsAllowed()),
            ExcludedPlugins::EXCLUDED_PLUGINS_KEY => $this->excludedPlugins->getFilteredPluginsToExclude(),
            FirstRun::WOO_SCHEDULER_ENABLED_KEY   => (bool) $this->jobDataDto->getIsWooSchedulerEnabled(),
        ];

        $this->adjustCloneOptions($cloneOptions);

 
 
        if ($jobType !== StagingSetup::JOB_UPDATE) {
            $updateOrInsert[CloneOptions::WPSTG_CLONE_SETTINGS_KEY] = serialize((object) $cloneOptions);
        }

        $updateOrInsert['rewrite_rules'] = '';

        if (!$this->jobDataDto->getIsKeepPermalinks() && !$this->jobDataDto->getIsUpdateJob()) {
            $updateOrInsert['permalink_structure'] = '';
        }

        if ($this->jobDataDto->getIsKeepPermalinks() || $this->jobDataDto->getIsUpdateOrResetJob()) {
            $updateOrInsert['wpstg_rmpermalinks_executed'] = 'true';
        }

 
 
        if (!$this->jobDataDto->getIsStagingNetwork() && $this->freemiusScript->hasFreemiusOptions()) {
            $updateOrInsert[FreemiusScript::NOTICE_OPTION] = true;
        }

        if (!empty($this->jobDataDto->getTmpExcludedFullPaths())) {
            $updateOrInsert[Sites::STAGING_EXCLUDED_FILES_OPTION] = serialize(array_unique($this->jobDataDto->getTmpExcludedFullPaths()));
        }

        if (!empty($this->jobDataDto->getTmpExcludedHostingFiles())) {
            $updateOrInsert[Sites::STAGING_EXCLUDED_HOSTING_FILES_OPTION] = serialize(array_unique($this->jobDataDto->getTmpExcludedHostingFiles()));
        }

        $this->updateOrInsertOptions($updateOrInsert);

        $update = [
            'wpstg_connection'          => json_encode(['prodHostname' => get_site_url()]),
            Sites::STAGING_SITES_OPTION => serialize([]),
        ];

        if ($this->shouldResetUploadPath()) {
            $update['upload_path'] = '';
        }

        if ($jobType === StagingSetup::JOB_NEW_STAGING_SITE) {
            $activePluginsToUpdate = $this->getActivePluginsToUpdate();
            if (is_array($activePluginsToUpdate)) {
                $update['active_plugins'] = serialize($activePluginsToUpdate);
            }
        }

        $this->updateOptions($update);

 
        $toDelete = [
            '_transient_wp_core_block_css_files', 
            'wpstg_tmp_data',
        ];

        if (!$this->jobDataDto->getIsStagingNetwork() && $this->freemiusScript->hasFreemiusOptions()) {
            $toDelete = array_merge($toDelete, $this->freemiusScript->getFreemiusOptions());
        }

 
        if ($jobType !== StagingSetup::JOB_UPDATE) {
 
            $toDelete[] = 'wpstg_google-drive';
            $toDelete[] = 'wpstg_googledrive'; 
            $toDelete[] = 'wpstg_dropbox';
            $toDelete[] = 'wpstg_one-drive';
            $toDelete[] = 'wpstg_pcloud';
            $toDelete[] = SftpProfileStore::LEGACY_OPTION_NAME;
 
            $toDelete[] = FinishBackupTask::OPTION_LAST_BACKUP;
        }

        if ($jobType === StagingSetup::JOB_NEW_STAGING_SITE) {
            $toDelete[] = BackupRetentionHandler::OPTION_BACKUPS_RETENTION;
            $toDelete[] = 'wpstg_resave_permalinks_executed';
            $toDelete[] = StagingSitePermalinks::SWITCH_OPTION_NAME;
        }

        $this->deleteOptions($toDelete);

        $optionTable = $this->getOptionsTableName();
        if (!$this->executeQuery("DELETE FROM `{$optionTable}` WHERE `option_name` LIKE %s;", $this->wpdb->esc_like(Sites::BACKUP_STAGING_SITES_OPTION) . '%')) {
            $this->logger->warning("Failed to delete the backups of " . Sites::STAGING_SITES_OPTION . ". Error: {$this->lastError()}");
        }

        return true;
    }

    protected function shouldResetUploadPath(): bool
    {
        return !(bool)Hooks::applyFilters(self::FILTER_CLONING_PRESERVE_UPLOAD_PATH, false);
    }





    protected function updateOrInsertOptions(array $options)
    {
        foreach ($options as $name => $value) {
            $this->logger->debug("Updating/inserting $name to $value");
            if ($this->insertOption($name, $value) === false) {
                $this->logger->warning("Failed to update/insert $name. Error: {$this->lastError()}");
            }
        }
    }

    protected function updateOptions($options)
    {
        foreach ($options as $name => $value) {
            $this->logger->debug("Updating $name to $value");
            if ($this->updateOption($name, $value) === false) {
                $this->logger->warning("Failed to update $name. Error: {$this->lastError()}");
            }
        }
    }






    protected function deleteOptions($options)
    {
        foreach ($options as $option) {
            $this->logger->debug("Deleting $option");
            if ($this->deleteOption($option) === false) {
                $this->logger->warning("Failed to delete $option. Error: {$this->lastError()}");
            }
        }
    }




    protected function getActivePluginsToUpdate(): array
    {
 
        remove_all_filters(WpAdapter::FILTER_OPTION_ACTIVE_PLUGINS);

        $activePlugins = $this->getActivePlugins();

        $activePlugins = Hooks::applyFilters(self::FILTER_CLONING_UPDATE_ACTIVE_PLUGINS, $activePlugins);
        if (!is_array($activePlugins)) {
            $activePlugins = [];
        }

        return $activePlugins;
    }

    protected function getActivePlugins(): array
    {
        $activePlugins = get_option('active_plugins');

        return is_array($activePlugins) ? $activePlugins : [];
    }




    protected function adjustCloneOptions(array &$cloneOptions)
    {
 
    }
}
