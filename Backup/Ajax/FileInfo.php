<?php

namespace WPStaging\Backup\Ajax;

use Exception;
use WPStaging\Backup\Entity\BackupMetadata;
use WPStaging\Backup\Service\Encryption\BackupKeyRing;
use WPStaging\Backup\Service\Encryption\EncryptedBackupNotices;
use WPStaging\Backup\Service\RestoreExcludedSizeCalculator;
use WPStaging\Backup\Task\RestoreTask;
use WPStaging\Backup\Task\Tasks\JobRestore\CleanExistingMediaTask;
use WPStaging\Backup\Task\Tasks\JobRestore\RestoreMuPluginsTask;
use WPStaging\Backup\Task\Tasks\JobRestore\RestoreOtherFilesInWpContentTask;
use WPStaging\Backup\Task\Tasks\JobRestore\RestorePluginsTask;
use WPStaging\Backup\Task\Tasks\JobRestore\RestoreThemesTask;
use WPStaging\Core\WPStaging;
use WPStaging\Framework\Component\AbstractTemplateComponent;
use WPStaging\Framework\Facades\Sanitize;
use WPStaging\Framework\TemplateEngine\TemplateEngine;
use WPStaging\Framework\Facades\Hooks;
use WPStaging\Framework\Filesystem\PartIdentifier;
use WPStaging\Framework\Utils\Strings;
use WPStaging\Backup\Utils\BackupPathResolver;




class FileInfo extends AbstractTemplateComponent
{
 
    private $backupPathResolver;

 
    private $excludedBackupParts;

    public function __construct(TemplateEngine $templateEngine, BackupPathResolver $backupPathResolver)
    {
        parent::__construct($templateEngine);
        $this->backupPathResolver = $backupPathResolver;
    }




    public function render()
    {
        if (!$this->canRenderAjax()) {
            return;
        }

        $filePath = isset($_POST['filePath']) ? sanitize_text_field($_POST['filePath']) : '';
        $file     = $this->backupPathResolver->resolveBackupPath($filePath);
        if ($file === '') {
            wp_send_json([
                'error'   => true,
                'message' => 'Invalid backup file path!',
            ]);
        }

        try {
            $info = $this->hydrateMetadataOrSendUnlockStep($file);
        } catch (Exception $e) {
            wp_send_json([
                'error'   => true,
                'message' => $e->getMessage(),
            ]);
        }

        $excludedBackupParts       = Hooks::applyFilters(RestoreTask::FILTER_EXCLUDE_BACKUP_PARTS, []);
        $this->excludedBackupParts = is_array($excludedBackupParts) ? $excludedBackupParts : [];

        $excluded = [
            'database'  => $this->isBackupPartExcluded(PartIdentifier::DATABASE_PART_IDENTIFIER),
            'plugins'   => $this->isBackupPartExcluded(PartIdentifier::PLUGIN_PART_IDENTIFIER),
            'themes'    => $this->isBackupPartExcluded(PartIdentifier::THEME_PART_IDENTIFIER),
            'muPlugins' => $this->isBackupPartExcluded(PartIdentifier::MU_PLUGIN_PART_IDENTIFIER),
            'uploads'   => $this->isBackupPartExcluded(PartIdentifier::UPLOAD_PART_IDENTIFIER),
            'lang'      => $this->isBackupPartExcluded(PartIdentifier::LANGUAGE_PART_IDENTIFIER),
            'wpContent' => $this->isBackupPartExcluded(PartIdentifier::WP_CONTENT_PART_IDENTIFIER),
            'wpRoot'    => $this->isBackupPartExcluded(PartIdentifier::WP_ROOT_PART_IDENTIFIER),
        ];

        $replaced = [
            'plugins'   => $this->isBackupPartReplaced(RestorePluginsTask::FILTER_KEEP_EXISTING_PLUGINS, $info),
            'themes'    => $this->isBackupPartReplaced(RestoreThemesTask::FILTER_KEEP_EXISTING_THEMES, $info),
            'muPlugins' => $this->isBackupPartReplaced(RestoreMuPluginsTask::FILTER_KEEP_EXISTING_MUPLUGINS, $info),
            'wpContent' => $this->isBackupPartReplaced(RestoreOtherFilesInWpContentTask::FILTER_KEEP_EXISTING_OTHER_FILES, $info),
            'wpRoot'    => false,
 
            'uploads'   => !Hooks::applyFilters(CleanExistingMediaTask::FILTER_KEEP_EXISTING_MEDIA, false),
        ];

        $viewData = [
            'info'                 => $info,
            'excluded'             => $excluded,
            'excludedSize'         => (new RestoreExcludedSizeCalculator())->calculate($info->getIndexPartSize(), $this->excludedBackupParts),
            'replaced'             => $replaced,
            'maskedBackupFileName' => (new Strings())->maskBackupFilename($file),
            'isMultipartBackup'    => $info->getIsMultipartBackup(),
        ];

        $result = $this->templateEngine->render(
            'backup/modal/confirm-restore.php',
            $viewData
        );

        wp_send_json($result);
    }







    private function hydrateMetadataOrSendUnlockStep(string $file): BackupMetadata
    {
        $info = (new BackupMetadata())->hydrateByFilePath($file);
        if ($info->isEncryptedWithReadableMetadata()) {
            throw new \UnexpectedValueException(EncryptedBackupNotices::getReadableMetadataLayoutMessage());
        }

        if (!$info->isLocked()) {
            return $info;
        }

        $password = Sanitize::sanitizePassword($_POST['encryptionPassword'] ?? '');
        if (!WPStaging::make(BackupKeyRing::class)->unlock($info, $password)) {
            wp_send_json($this->templateEngine->render('backup/modal/unlock-restore.php', [
                'maskedBackupFileName' => (new Strings())->maskBackupFilename($file),
                'isPasswordWrong'      => $password !== '',
            ]));
        }

        return (new BackupMetadata())->hydrateByFilePath($file);
    }

    protected function isBackupPartExcluded(string $partName): bool
    {
        if (empty($this->excludedBackupParts)) {
            return false;
        }

        return in_array($partName, $this->excludedBackupParts);
    }

    protected function isBackupPartReplaced(string $filter, BackupMetadata $metadata): bool
    {
 
        if (!is_multisite() || $metadata->getBackupType() === BackupMetadata::BACKUP_TYPE_MULTISITE) {
 
            return !Hooks::applyFilters($filter, false);
        }

        return false;
    }
}
