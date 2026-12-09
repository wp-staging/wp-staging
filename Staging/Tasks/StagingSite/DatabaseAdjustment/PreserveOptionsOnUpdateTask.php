<?php

namespace WPStaging\Staging\Tasks\StagingSite\DatabaseAdjustment;

use WPStaging\Backup\Service\Database\DatabaseImporter;
use WPStaging\Framework\Adapter\Database;
use WPStaging\Framework\Database\OptionPreservationHandler;
use WPStaging\Framework\Facades\Hooks;
use WPStaging\Framework\Job\Dto\StepsDto;
use WPStaging\Framework\Job\Dto\TaskResponseDto;
use WPStaging\Framework\Queue\SeekableQueueInterface;
use WPStaging\Framework\Settings\SettingsTable;
use WPStaging\Framework\Utils\Cache\Cache;
use WPStaging\Framework\Utils\Urls;
use WPStaging\Staging\CloneOptions;
use WPStaging\Staging\Tasks\DatabaseAdjustmentTask;
use WPStaging\Vendor\Psr\Log\LoggerInterface;











class PreserveOptionsOnUpdateTask extends DatabaseAdjustmentTask
{
 
    const FILTER_PRESERVED_OPTIONS = 'wpstg_preserved_options';

 
    protected $optionPreservationHandler;

    public function __construct(LoggerInterface $logger, Cache $cache, StepsDto $stepsDto, SeekableQueueInterface $taskQueue, Urls $urls, Database $database, OptionPreservationHandler $optionPreservationHandler)
    {
        parent::__construct($logger, $cache, $stepsDto, $taskQueue, $urls, $database);
        $this->optionPreservationHandler = $optionPreservationHandler;
    }

    public static function getTaskName()
    {
        return 'staging_preserve_options_on_update';
    }

    public static function getTaskTitle()
    {
        return 'Preserving staging-site-only options';
    }

    public function execute(): TaskResponseDto
    {
        $this->setup();

        $this->preserveSettingsTableRows();

        if ($this->isOptionsTableExcluded()) {
            return $this->generateResponse();
        }

        $destOptionsTable = $this->getOptionsTableName();
        $bakOptionsTable  = DatabaseImporter::TMP_DATABASE_PREFIX_TO_DROP . 'options';

        if (!$this->isTableExists($bakOptionsTable)) {
 
            return $this->generateResponse();
        }

        $optionsToPreserve = Hooks::applyFilters(self::FILTER_PRESERVED_OPTIONS, array_merge($this->getPreservedOptions(), [CloneOptions::WPSTG_CLONE_SETTINGS_KEY], $this->getStagingSitePermalinkOption()));
        if (empty($optionsToPreserve)) {
            return $this->generateResponse();
        }

        $optionsToPreserve = $this->escapeLiteralOptionsForLike($optionsToPreserve);

        $this->optionPreservationHandler->setProductionDb($this->wpdb);
        $likeStatement  = $this->optionPreservationHandler->getLikeStatement($optionsToPreserve);
        $preservedRows  = $this->completePreservedRows((array)$this->optionPreservationHandler->getOptionsDataToPreserve($likeStatement, $bakOptionsTable));

        if (empty($preservedRows)) {
            return $this->generateResponse();
        }

 
 
        $this->optionPreservationHandler->deleteFromTable($likeStatement, $destOptionsTable);

        $sql = $this->optionPreservationHandler->createInsertQuery($preservedRows, $destOptionsTable);
        $this->executeBulk($sql);

        $this->logger->info(sprintf('Preserved %d staging-only option(s) across update.', count($preservedRows)));

        return $this->generateResponse();
    }







    protected function completePreservedRows(array $preservedRows): array
    {
        return $preservedRows;
    }






    private function preserveSettingsTableRows()
    {
        $destTable = $this->getPrefixedStagingTableName(SettingsTable::TABLE_NAME);
        $bakTable  = DatabaseImporter::TMP_DATABASE_PREFIX_TO_DROP . SettingsTable::TABLE_NAME;

        if (!$this->isTableExists($bakTable) || $this->isTableExcluded(SettingsTable::TABLE_NAME)) {
            return;
        }

        $this->executeBulk(
            "INSERT INTO `{$destTable}` (setting_key, setting_value, created_at, updated_at) "
            . "SELECT setting_key, setting_value, created_at, updated_at FROM `{$bakTable}` "
            . "ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at)"
        );

        $this->logger->info('Preserved the staging site\'s own storage settings across update.');
    }







    protected function getPreservedOptions(): array
    {
        return [
            'wpstg_optimizer_excluded',
            'wpstg_version_upgraded_from',
            'wpstg_version',
            'wpstg_installDate',
            'wpstg_free_install_date',
            'upload_path',
            'wpstg_free_upgrade_date',
            'wpstg_googledrive',
            'wpstg_google-drive',
            'wpstg_amazons3',
            'wpstg_amazon-s3',
            'wpstg_sftp',
            'wpstg_digitalocean',
            'wpstg_digitalocean-spaces',
            'wpstg_wasabi',
            'wpstg_wasabi-s3',
            'wpstg_generic-s3',
            'wpstg_dropbox',
            'wpstg_one-drive',
            'wpstg_pcloud',
        ];
    }







    protected function getStagingSitePermalinkOption(): array
    {
        return $this->jobDataDto->getIsKeepPermalinks() ? [] : ['permalink_structure'];
    }







    protected function escapeLiteralOptionsForLike(array $optionsToPreserve): array
    {
        return array_map(function ($optionName) {
            return $this->wpdb->esc_like((string)$optionName);
        }, $optionsToPreserve);
    }





    protected function executeBulk(string $sqlbatch)
    {
        $queries = array_filter(explode(";\n", $sqlbatch));

        foreach ($queries as $query) {
            if ($this->wpdb->query($query) === false) {
                $this->logger->warning("Preserve Options: Could not execute query: {$query}");
            }
        }
    }
}
