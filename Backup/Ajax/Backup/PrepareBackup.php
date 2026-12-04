<?php

namespace WPStaging\Backup\Ajax\Backup;

use wpdb;
use WPStaging\Core\WPStaging;
use WPStaging\Backup\Dto\Job\JobBackupDataDto;
use WPStaging\Backup\Entity\BackupMetadata;
use WPStaging\Backup\Job\JobBackupProvider;
use WPStaging\Backup\Job\Jobs\JobBackup;
use WPStaging\Framework\Adapter\Directory;
use WPStaging\Framework\Analytics\ErrorCode;
use WPStaging\Framework\Facades\Hooks;
use WPStaging\Framework\Facades\Sanitize;
use WPStaging\Framework\Filesystem\Filesystem;
use WPStaging\Framework\Job\Ajax\PrepareJob;
use WPStaging\Framework\Job\Exception\ProcessLockedException;
use WPStaging\Framework\Job\JobTransientCache;
use WPStaging\Framework\Job\ProcessLock;
use WPStaging\Framework\Security\Auth;
use WPStaging\Framework\Utils\SlashMode;
use WPStaging\Backup\Service\Encryption\BackupEncryptionService;
use WPStaging\Framework\Utils\Urls;

 
class PrepareBackup extends PrepareJob
{
 
    private $jobDataDto;

 
    private $jobBackup;

 
    private $urls;

 
    private $wpdb;








    public function __construct(Filesystem $filesystem, Directory $directory, Auth $auth, ProcessLock $processLock, Urls $urls)
    {
        parent::__construct($filesystem, $directory, $auth, $processLock);

        global $wpdb;

        $this->wpdb = $wpdb;
        $this->urls = $urls;
    }





    public function prepare($data = null)
    {
        if (empty($data) && array_key_exists('wpstgBackupData', $_POST)) {
            $data = Sanitize::sanitizeArray($_POST['wpstgBackupData'], [
                'isExportingPlugins'             => 'bool',
                'isExportingMuPlugins'           => 'bool',
                'isExportingThemes'              => 'bool',
                'isExportingUploads'             => 'bool',
                'isExportingOtherWpContentFiles' => 'bool',
                'isExportingOtherWpRootFiles'    => 'bool',
                'isExportingDatabase'            => 'bool',
                'isAutomatedBackup'              => 'bool',
                'isBeforeUpdateBackup'           => 'bool',
                'repeatBackupOnSchedule'         => 'bool',
                'scheduleRotation'               => 'int',
                'isCreateScheduleBackupNow'      => 'bool',
                'isCreateBackupInBackground'     => 'bool',
                'isSmartExclusion'               => 'bool',
                'isExcludingSpamComments'        => 'bool',
                'isExcludingPostRevision'        => 'bool',
                'isExcludingDeactivatedPlugins'  => 'bool',
                'isExcludingUnusedThemes'        => 'bool',
                'isExcludingLogs'                => 'bool',
                'isExcludingCaches'              => 'bool',
                'isValidateBackupFiles'          => 'bool',
                'isLowDiskUpload'                => 'bool',
                'isEncrypted'                    => 'bool',
                'encryptionPassword'             => 'password',
                'backupType'                     => 'string',
                'backupExcludedDirectories'      => 'string',
            ]);
            $data['name'] = isset($_POST['wpstgBackupData']['name']) ? htmlentities(sanitize_text_field($_POST['wpstgBackupData']['name']), ENT_QUOTES) : '';
            $data         = $this->discardServerOwnedKeysSentWithTheRequest($data);
        }

        if ($this->isSchedulingWithoutValidProLicense($data)) {
            return new \WP_Error(400, __('You need a valid WP Staging Pro license to create a backup plan.', 'wp-staging'));
        }

        try {
            $sanitizedData = $this->setupInitialJob($data);
        } catch (\Exception $e) {
            return new \WP_Error(400, $e->getMessage());
        }

        if (!$this->jobDataDto->getIsSyncRequest()) {
            $this->deleteSseCacheFiles();
        }

        return $sanitizedData;
    }





    protected function sendProcessLockedError(ProcessLockedException $exception)
    {
        wp_send_json_error([
            'message' => esc_html__('A backup or restore process is already running.', 'wp-staging') . ' ' . $exception->getMessage(),
            'title'   => esc_html__('Backup in Progress', 'wp-staging'),
            'code'    => ErrorCode::PROCESS_LOCKED,
        ], $exception->getCode());
    }










    private function discardServerOwnedKeysSentWithTheRequest(array $data): array
    {
        unset($data['scheduleId'], $data['isStartedByRunNow'], $data['isWpCliRequest'], $data['isRestRequest'], $data['excludedPaths'], $data['excludedTables']);

        return $data;
    }





    protected function setupInitialData($sanitizedData): array
    {
        $sanitizedData = $this->validateAndSanitizeData($sanitizedData);
        $this->assertCallerMayBackupSelectedScope($sanitizedData);
        $this->clearCacheFolder();

 
        $services = WPStaging::getInstance()->getContainer();
 
        $this->jobDataDto = $services->get(JobBackupDataDto::class);
 
        $this->jobBackup = $services->get(JobBackupProvider::class)->getJob();

        $this->jobDataDto->hydrate($sanitizedData);
        $this->jobDataDto->setInit(true);
        $this->jobDataDto->setFinished(false);
        $this->jobDataDto->setStartTime(time());
        $this->jobDataDto->setIsOnlyUpload(false);

        if (!$this->jobDataDto->getIsSyncRequest() || !$this->jobDataDto->hasId()) {
            $this->jobDataDto->generateId();
        }

        if (!$this->jobDataDto->getIsSyncRequest()) {
            $this->jobBackup->getTransientCache()->startJob($this->jobDataDto->getId(), esc_html__('Backup in Progress', 'wp-staging'), JobTransientCache::JOB_TYPE_BACKUP, $this->queueId, (string)$this->jobDataDto->getName(), $this->jobDataDto->writesNoBackupFile());
        }

        $this->jobBackup->setJobDataDto($this->jobDataDto);

        return $sanitizedData;
    }





    public function validateAndSanitizeData($data): array
    {
 
 
        if (isset($data['schedule']) && !empty($data['schedule'])) {
            $data['scheduleRecurrence'] = $data['schedule'];
            unset($data['schedule']); 
        }

        $suppliedSubsiteBlogId = $this->suppliedSubsiteBlogId($data);

 
        foreach ($data as $key => $value) {
            if (empty($value)) {
                unset($data[$key]);
            }
        }

        $sites = [];

        if (is_multisite()) {
 
            $sites = $this->wpdb->get_results("SELECT blog_id, site_id, domain, path FROM {$this->wpdb->base_prefix}blogs");
        }

        foreach ($sites as $site) {
            switch_to_blog($site->blog_id);
            $site->site_url = site_url();
            $site->home_url = home_url();
            restore_current_blog();
        }

        $defaults = [
            'id'                             => null,
            'name'                           => $this->urls->getBaseUrlWithoutScheme(),
            'isExportingPlugins'             => false,
            'isExportingMuPlugins'           => false,
            'isExportingThemes'              => false,
            'isExportingUploads'             => false,
            'isExportingOtherWpContentFiles' => false,
            'isExportingOtherWpRootFiles'    => false,
            'isExportingDatabase'            => false,
            'isAutomatedBackup'              => false,
            'isBeforeUpdateBackup'           => false,
            'isBeforePushBackup'             => false,
            'repeatBackupOnSchedule'         => false,
            'scheduleRecurrence'             => '',
            'scheduleTime'                   => [0, 0],
            'scheduleRotation'               => 1,
 
            'scheduleId'                     => null,
            'storages'                       => [],
            'isCreateScheduleBackupNow'      => false,
            'isStartedByRunNow'              => false,
            'isCreateBackupInBackground'     => false,
            'sitesToBackup'                  => $sites,
            'backupType'                     => is_multisite() ? BackupMetadata::BACKUP_TYPE_MULTISITE : BackupMetadata::BACKUP_TYPE_SINGLE,
            'subsiteBlogId'                  => get_current_blog_id(),
            'isSmartExclusion'               => false,
            'isExcludingSpamComments'        => false,
            'isExcludingPostRevision'        => false,
            'isExcludingDeactivatedPlugins'  => false,
            'isExcludingUnusedThemes'        => false,
            'isExcludingLogs'                => false,
            'isExcludingCaches'              => false,
            'isValidateBackupFiles'          => false,
            'isLowDiskUpload'                => false,
            'isEncrypted'                    => false,
            'encryptionPassword'             => '',
            'encryptionSalt'                 => '',
            'encryptionVerificationToken'    => '',
            'encryptionKey'                  => '',
            'hmacKey'                        => '',
            'isWpCliRequest'                 => false,
            'isRestRequest'                  => false,
            'isSyncRequest'                  => false,
            'backupExcludedDirectories'      => '',
            'pushPrepareData'                => [],
            'excludedPaths'                  => [],
            'excludedTables'                 => [],
        ];

        $data = wp_parse_args($data, $defaults);

 
        $data = array_intersect_key($data, $defaults);

 
        foreach ($defaults as $expectedKey => $value) {
            if (!array_key_exists($expectedKey, $data)) {
                throw new \UnexpectedValueException("Invalid request. Missing '$expectedKey'.");
            }
        }

 
        $data['name'] = mb_substr(sanitize_text_field(html_entity_decode($data['name'])), 0, 100);

 
        $data['name'] = str_replace('\\\'', '\'', $data['name']);

 
        $data['isExportingPlugins']             = $this->jsBoolean($data['isExportingPlugins']);
        $data['isExportingMuPlugins']           = $this->jsBoolean($data['isExportingMuPlugins']);
        $data['isExportingThemes']              = $this->jsBoolean($data['isExportingThemes']);
        $data['isExportingUploads']             = $this->jsBoolean($data['isExportingUploads']);
        $data['isExportingOtherWpContentFiles'] = $this->jsBoolean($data['isExportingOtherWpContentFiles']);
        $data['isExportingOtherWpRootFiles']    = $this->jsBoolean($data['isExportingOtherWpRootFiles']);
        $data['isExportingDatabase']            = $this->jsBoolean($data['isExportingDatabase']);

 
        $data['repeatBackupOnSchedule']    = $this->jsBoolean($data['repeatBackupOnSchedule']);
        $data['scheduleRecurrence']        = sanitize_text_field(html_entity_decode($data['scheduleRecurrence']));
        $data['scheduleRotation']          = absint($data['scheduleRotation']);
        $data['scheduleTime']              = $this->createScheduleTimeArray($data['scheduleTime']);
        $data['isCreateScheduleBackupNow'] = $this->jsBoolean($data['isCreateScheduleBackupNow']);

 
        $data['isValidateBackupFiles'] = $this->jsBoolean($data['isValidateBackupFiles']);
        $data['isLowDiskUpload']       = $this->jsBoolean($data['isLowDiskUpload']);

        $data['isEncrypted'] = $this->jsBoolean($data['isEncrypted']);
        if ($data['isEncrypted']) {
            $this->prepareEncryptionData($data);
        } else {
            $data['encryptionPassword']          = '';
            $data['encryptionSalt']              = '';
            $data['encryptionVerificationToken'] = '';
            $data['encryptionKey']               = '';
            $data['hmacKey']                     = '';
        }

 
        $data['backupType']          = $this->validateAndSanitizeBackupType($data['backupType']);
        $data['isNetworkSiteBackup'] = (is_multisite() && $data['backupType'] !== BackupMetadata::BACKUP_TYPE_MULTISITE) ? true : false;
        if (is_multisite() && $data['backupType'] === BackupMetadata::BACKUP_TYPE_MULTISITE) {
            $data['sitesToBackup'] = $sites;
        }

        if ($data['isNetworkSiteBackup']) {
            $subsiteBlogId = $suppliedSubsiteBlogId === null ? $data['subsiteBlogId'] : $suppliedSubsiteBlogId;
            $data['subsiteBlogId'] = $this->validateAndSanitizeSubsiteBlogId($subsiteBlogId);
        }

        if (is_string($data['backupExcludedDirectories'])) {
            $data['backupExcludedDirectories'] = $this->directory->getExcludedDirectories($data['backupExcludedDirectories'], SlashMode::BOTH_SLASHES);
        }

        $isOnlySchedule = $data['repeatBackupOnSchedule'] && !$data['isCreateScheduleBackupNow'];
        $data['isCreateBackupInBackground'] = !$isOnlySchedule && $this->jsBoolean($data['isCreateBackupInBackground']);

        if (!is_array($data['pushPrepareData'])) {
            $data['pushPrepareData'] = [];
        }

        $data['excludedPaths']  = array_values(array_filter((array)$data['excludedPaths'], 'is_string'));
        $data['excludedTables'] = array_values(array_filter((array)$data['excludedTables'], 'is_string'));

        return $data;
    }





    private function prepareEncryptionData(array &$data)
    {
        if (WPStaging::isBasic()) {
            throw new \UnexpectedValueException(__('Encrypted backups require WP Staging Pro.', 'wp-staging'));
        }

        if ($data['repeatBackupOnSchedule']) {
            throw new \UnexpectedValueException(__('Encrypted backups cannot be scheduled yet. Choose Run once now.', 'wp-staging'));
        }

        if ($this->jsBoolean($data['isCreateBackupInBackground'])) {
            throw new \UnexpectedValueException(__('Encrypted backups cannot run in the background yet. Clear Continue backup in background.', 'wp-staging'));
        }

        if (Hooks::applyFilters(BackupMetadata::FILTER_BACKUP_FORMAT_V1, false)) {
            throw new \UnexpectedValueException(__('Encrypted backups need the current backup format.', 'wp-staging'));
        }

 
        $encryptionService = WPStaging::make(BackupEncryptionService::class);
        if (!$encryptionService->isBackupEncryptionEnabled()) {
            throw new \UnexpectedValueException(__('Encrypted backups are switched off on this site.', 'wp-staging'));
        }

        if ($data['encryptionPassword'] === '') {
            throw new \UnexpectedValueException(__('Please enter a password to encrypt this backup.', 'wp-staging'));
        }

        if (mb_strlen($data['encryptionPassword']) < BackupEncryptionService::MIN_PASSWORD_LENGTH) {
            throw new \UnexpectedValueException(__('Use at least 8 characters for the encryption password.', 'wp-staging'));
        }

        if (!$encryptionService->isEncryptionAvailable()) {
            throw new \UnexpectedValueException(__('Backup encryption is not available on this site.', 'wp-staging'));
        }

        $salt = $encryptionService->generateSalt();
        list($encKey, $macKey) = $encryptionService->deriveKeys($data['encryptionPassword'], $salt);
        $verificationIv = $encryptionService->generateIv();

        $data['encryptionSalt']              = base64_encode($salt);
        $data['encryptionVerificationToken'] = $encryptionService->createVerificationToken($encKey, $verificationIv);
        $data['encryptionKey']               = base64_encode($encKey);
        $data['hmacKey']                     = base64_encode($macKey);
        $data['encryptionPassword']          = '';
    }





    private function suppliedSubsiteBlogId($data)
    {
        if (!isset($data['subsiteBlogId']) || $data['subsiteBlogId'] === '') {
            return null;
        }

        return $data['subsiteBlogId'];
    }










    protected function assertCallerMayBackupSelectedScope(array $data)
    {
        if (!is_multisite() || !is_user_logged_in() || !empty($data['isWpCliRequest']) || !empty($data['isRestRequest']) || is_super_admin()) {
            return;
        }

        if ($data['backupType'] !== BackupMetadata::BACKUP_TYPE_NETWORK_SUBSITE) {
            throw new \UnexpectedValueException(esc_html__('Only a network super admin can back up more than the current subsite.', 'wp-staging'));
        }

        if ((int)$data['subsiteBlogId'] !== get_current_blog_id()) {
            throw new \UnexpectedValueException(esc_html__('You can only back up the subsite you are currently on.', 'wp-staging'));
        }
    }






    protected function validateAndSanitizeSubsiteBlogId($subsiteBlogId): int
    {
        if (!is_multisite()) {
            return get_current_blog_id();
        }

        $isWholeNumber = (is_int($subsiteBlogId) || is_string($subsiteBlogId)) && ctype_digit((string)$subsiteBlogId);

        if (!$isWholeNumber || (int)$subsiteBlogId < 1) {
            throw new \UnexpectedValueException(esc_html__('Subsite Blog ID must be a whole number greater than 0.', 'wp-staging'));
        }

        $subsiteBlogId = (int)$subsiteBlogId;

        $subsite = get_site($subsiteBlogId);
        if (!$subsite instanceof \WP_Site || (int)$subsite->site_id !== get_current_network_id()) {
            throw new \UnexpectedValueException(sprintf(esc_html__('Subsite with blog ID %d does not exist on this network.', 'wp-staging'), $subsiteBlogId));
        }

        if ($subsite->archived || $subsite->spam || $subsite->deleted) {
            throw new \UnexpectedValueException(sprintf(esc_html__('Subsite with blog ID %d is archived, suspended or deleted, so it cannot be backed up.', 'wp-staging'), $subsiteBlogId));
        }

        return $subsiteBlogId;
    }





    protected function validateAndSanitizeBackupType($backupType): string
    {
        if (in_array($backupType, [BackupMetadata::BACKUP_TYPE_SINGLE, BackupMetadata::BACKUP_TYPE_NETWORK_SUBSITE, BackupMetadata::BACKUP_TYPE_MAIN_SITE, BackupMetadata::BACKUP_TYPE_MULTISITE])) {
            return $backupType;
        }

 
 
        if (!is_multisite()) {
            return BackupMetadata::BACKUP_TYPE_SINGLE;
        }

 
        if (!is_main_site()) {
            return BackupMetadata::BACKUP_TYPE_NETWORK_SUBSITE;
        }

 
        return BackupMetadata::BACKUP_TYPE_MULTISITE;
    }






    private function createScheduleTimeArray($scheduleTime): array
    {
        if (empty($scheduleTime)) {
            return [0, 0];
        }

 
        if (is_array($scheduleTime)) {
            $scheduleTime = implode(':', $scheduleTime);
        }

 
        if (preg_match('#\d+:\d+#', $scheduleTime)) {
            $scheduleTime = explode(':', $scheduleTime);
        } else {
            $scheduleTime = [0, 0];
        }

        return $scheduleTime;
    }






    public function getJob()
    {
        return $this->jobBackup;
    }






    public function persist(): bool
    {
        if (!$this->jobBackup instanceof JobBackup) {
            return false;
        }

        $this->jobBackup->persist();

        return true;
    }





    private function isSchedulingWithoutValidProLicense($data): bool
    {
        if (!is_array($data) || empty($data['repeatBackupOnSchedule'])) {
            return false;
        }

        return $this->jsBoolean($data['repeatBackupOnSchedule'])
            && WPStaging::isPro()
            && class_exists('\WPStaging\Pro\WPStagingPro')
            && !\WPStaging\Pro\WPStagingPro::isValidLicense();
    }
}
