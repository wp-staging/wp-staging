<?php

namespace WPStaging\Framework\Settings;

use WPStaging\Backend\Optimizer\Optimizer;
use WPStaging\Core\WPStaging;
use WPStaging\Core\DTO\Settings as SettingsDTO;
use WPStaging\Framework\Facades\Sanitize as SanitizeFacade;
use WPStaging\Framework\BackgroundProcessing\Queue;
use WPStaging\Framework\Job\Exception\ProcessLockedException;
use WPStaging\Framework\Job\ProcessLock;
use WPStaging\Framework\Network\HttpBasicAuth;
use WPStaging\Backup\Service\UpdateProtectionSettings;
use WPStaging\Framework\SiteInfo;
use WPStaging\Framework\Utils\Sanitize;
use WPStaging\Backup\BackupScheduler;
use WPStaging\Framework\Security\Auth;
use WPStaging\Framework\Security\DataEncryption;
use WPStaging\Notifications\Notifications;




class Settings
{
    use HttpBasicAuth;

 
    const ACTION_WPSTG_PRO_SETTINGS = 'wpstg.views.pro.settings';





    private $optionsToSanitize = [
        'queryLimit'               => 'sanitizeInt',
        'querySRLimit'             => 'sanitizeInt',
        'fileLimit'                => 'sanitizeInt',
        'maxFileSize'              => 'sanitizeInt',
        'batchSize'                => 'sanitizeInt',
        'delayRequest'             => 'sanitizeInt',
        'cpuLoad'                  => 'sanitizeString',
        'unInstallOnDelete'        => 'sanitizeBool',
        'optimizer'                => 'sanitizeBool',
        'disableAdminLogin'        => 'sanitizeBool',
        'keepPermalinks'           => 'sanitizeString',
        'debugMode'                => 'sanitizeBool',
        'enableBackupBeforeUpdate' => 'sanitizeBool',
        'recordJobHistory'         => 'sanitizeBool',
    ];




    private $siteInfo;




    private $sanitize;

 
    private $queue;

 
    private $auth;

 
    private $dataEncryption;

 
    private $processLock;









    public function __construct(SiteInfo $siteInfo, Sanitize $sanitize, Queue $queue, Auth $auth, DataEncryption $dataEncryption, ProcessLock $processLock)
    {
        $this->siteInfo       = $siteInfo;
        $this->sanitize       = $sanitize;
        $this->queue          = $queue;
        $this->auth           = $auth;
        $this->dataEncryption = $dataEncryption;
        $this->processLock    = $processLock;
    }




    public function registerSettings()
    {
        register_setting("wpstg_settings", "wpstg_settings", [$this, "sanitizeOptions"]);
    }











    public function sanitizeOptions($data = []): array
    {
        if (!is_array($data) && !is_object($data)) {
            return (array)get_option('wpstg_settings', []);
        }

        $data                              = $this->toArrayDeep($data);
        $isFormSubmission                  = $this->isSettingsFormSubmission();
        $showErrorToggleStagingSiteCloning = false;

        if ($isFormSubmission) {
            $showErrorToggleStagingSiteCloning = $this->applySideEffects($data);
        }

        $sanitized = $this->sanitizeData($data);

 
        if ($isFormSubmission && !empty($sanitized['optimizer']) && get_option(Optimizer::OPTION_OPTIMIZER_DISABLED_AFTER_FATAL) === '1') {
 
            $optimizer = WPStaging::make(Optimizer::class);
            $optimizer->clearDisabledAfterFatalFlag();
        }

        if ($isFormSubmission && function_exists('add_settings_error')) {
            if ($showErrorToggleStagingSiteCloning) {
                add_settings_error("wpstg-notices", '', __("Settings updated. But unable to activate/deactivate the site cloneable status!", "wp-staging"), "warning");
            } else {
                add_settings_error("wpstg-notices", '', __("Settings updated.", "wp-staging"), "updated");
            }
        }

        return $sanitized;
    }




    public function ajaxPurgeQueueTable()
    {
        if ($this->auth->isAuthenticatedRequest() === false) {
            wp_send_json([
                'success' => false,
                'message' => esc_html__('Error 403: Unauthorized Request', 'wp-staging'),
            ]);
        }

        try {
            $this->processLock->lockProcess();
        } catch (ProcessLockedException $e) {
            wp_send_json([
                'success' => false,
                'message' => esc_html__('A WP Staging job is running and would add its next step back to the queue. Wait for it to finish or cancel it, then purge the queue.', 'wp-staging'),
            ]);
        }

        $result = $this->queue->purgeQueueTable();
        $this->processLock->unlockProcess();

        if ($result === false) {
            wp_send_json([
                'success' => false,
                'message' => esc_html__('Unable to purge queue table', 'wp-staging'),
            ]);
        }

        if ($result === 0) {
            wp_send_json([
                'success' => true,
                'message' => sprintf(esc_html__('Table %s is already empty.', 'wp-staging'), esc_html($this->queue->getTableName())),
            ]);
        }

        wp_send_json([
            'success' => true,
            'message' => sprintf(esc_html__('Purged queue table! Removed %s action(s)', 'wp-staging'), esc_html((string)$result)),
        ]);

        return null;
    }










    public function ajaxHttpAuthPing()
    {
        wp_send_json_success(['ping' => true]);
    }







    public function ajaxTestHttpAuth()
    {
        if ($this->auth->isAuthenticatedRequest() === false) {
            wp_send_json_error(['message' => esc_html__('Error 403: Unauthorized Request', 'wp-staging')]);
            return;
        }

        $headers = $this->getHttpAuthHeaders();
        if (empty($headers)) {
            wp_send_json_error(['message' => esc_html__('No HTTP Basic Auth credentials are saved yet. Save your settings first, then test the connection.', 'wp-staging')]);
            return;
        }

        $url = admin_url('admin-ajax.php');

        $response = wp_remote_post($url, [
            'timeout'   => 15,
            'sslverify' => $this->shouldVerifySslForHttpAuthHeaders($headers),
            'headers'   => $headers,
            'body'      => [
                'action' => 'wpstg_http_auth_ping',
            ],
        ]);

        if (is_wp_error($response)) {
            wp_send_json_error([
                'message' => sprintf(
                    esc_html__('Connection failed: %s', 'wp-staging'),
                    esc_html($response->get_error_message())
                ),
            ]);
            return;
        }

        $statusCode = wp_remote_retrieve_response_code($response);
        $body       = json_decode(wp_remote_retrieve_body($response), true);

        if ($statusCode === 401) {
            wp_send_json_error(['message' => esc_html__('Authentication failed (401). The username or password is incorrect.', 'wp-staging')]);
            return;
        }

        if ($statusCode === 403) {
            wp_send_json_error(['message' => esc_html__('Access denied (403). The request was blocked, possibly by a firewall or security plugin.', 'wp-staging')]);
            return;
        }

        if ($statusCode !== 200 || empty($body['success'])) {
            wp_send_json_error([
                'message' => sprintf(
                    esc_html__('Unexpected response (HTTP %s). The loopback request did not succeed.', 'wp-staging'),
                    esc_html((string)$statusCode)
                ),
            ]);
            return;
        }

        wp_send_json_success(['message' => esc_html__('Connection successful! Background tasks will be able to reach wp-admin.', 'wp-staging')]);
    }





    private function toArrayDeep($data): array
    {
        if (is_object($data)) {
            $data = get_object_vars($data);
        }

        if (!is_array($data)) {
            return [];
        }

        foreach ($data as $key => $value) {
            if (is_object($value) || is_array($value)) {
                $data[$key] = $this->toArrayDeep($value);
            }
        }

        return $data;
    }





    protected function sanitizeData(array $data = []): array
    {
        $sanitized = [];

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $sanitized[$key] = $this->sanitizeData($value);
                continue;
            }

            $val = htmlspecialchars($value);
            if (array_key_exists($key, $this->optionsToSanitize)) {
                $sanitizeMethod = $this->optionsToSanitize[$key];
                $val            = $this->sanitize->$sanitizeMethod($val);
            }

            if ($key === 'keepPermalinks' && !in_array($val, [SettingsDTO::PERMALINKS_SAME_AS_LIVE_SITE, SettingsDTO::PERMALINKS_PLAIN], true)) {
                $val = SettingsDTO::PERMALINKS_AUTOMATIC;
            }

            $sanitized[$key] = wp_filter_nohtml_kses($val);
        }

        return $sanitized;
    }








    protected function toggleStagingSiteCloning(bool $isCloneable): bool
    {
        if ($isCloneable && $this->siteInfo->enableStagingSiteCloning()) {
            return true;
        }

        if (!$isCloneable && $this->siteInfo->disableStagingSiteCloning()) {
            return true;
        }

        return false;
    }













    protected function setErrorReportOptions(
        string $optionBackupScheduleErrorReport,
        string $optionBackupScheduleWarningReport,
        string $optionBackupScheduleGeneralReport,
        string $optionBackupScheduleReportEmail,
        string $optionBackupScheduleSlackErrorReport,
        string $optionBackupScheduleReportSlackWebhook,
        string $optionSendEmailAsHTML
    ) {
        if (!class_exists('WPStaging\Backup\BackupScheduler')) {
            return;
        }

        update_option(BackupScheduler::OPTION_BACKUP_SCHEDULE_ERROR_REPORT, $optionBackupScheduleErrorReport, false);
        update_option(BackupScheduler::OPTION_BACKUP_SCHEDULE_WARNING_REPORT, $optionBackupScheduleWarningReport, false);
        update_option(BackupScheduler::OPTION_BACKUP_SCHEDULE_GENERAL_REPORT, $optionBackupScheduleGeneralReport, false);
        update_option(Notifications::OPTION_BACKUP_SCHEDULE_REPORT_EMAIL, $optionBackupScheduleReportEmail);
        update_option(BackupScheduler::OPTION_BACKUP_SCHEDULE_SLACK_ERROR_REPORT, $optionBackupScheduleSlackErrorReport, false);
        update_option(BackupScheduler::OPTION_BACKUP_SCHEDULE_REPORT_SLACK_WEBHOOK, $optionBackupScheduleReportSlackWebhook, false);
        update_option(Notifications::OPTION_SEND_EMAIL_AS_HTML, $optionSendEmailAsHTML);
    }









    protected function saveHttpAuthCredentials(array $data)
    {
        if (empty($data['httpAuthActive'])) {
            update_option(Queue::OPTION_HTTP_AUTH_CREDENTIALS, ['username' => '', 'password' => ''], false);
            return;
        }

        $username = isset($data['httpAuthUsername'])
            ? $this->sanitize->sanitizeString($data['httpAuthUsername'])
            : '';

        if (empty($username)) {
            update_option(Queue::OPTION_HTTP_AUTH_CREDENTIALS, ['username' => '', 'password' => ''], false);
            return;
        }

        $submittedPassword = isset($data['httpAuthPassword'])
            ? $this->sanitize->sanitizePassword($data['httpAuthPassword'])
            : '';

        if (!empty($submittedPassword)) {
            $password = $this->dataEncryption->encrypt($submittedPassword);
        } else {
            $existing = get_option(Queue::OPTION_HTTP_AUTH_CREDENTIALS, []);
            $password = !empty($existing['password']) ? $existing['password'] : '';
        }

        update_option(Queue::OPTION_HTTP_AUTH_CREDENTIALS, [
            'username' => $username,
            'password' => $password,
        ], false);
    }









    public function restoreDefaults()
    {
        delete_option('wpstg_settings');
        (new SettingsDTO())->setDefault();

        $data = [];
        $this->applySideEffects($data);
    }








    private function applySideEffects(array &$data): bool
    {
        $isStagingSite                     = $this->siteInfo->isStagingSite();
        $showErrorToggleStagingSiteCloning = false;
        if ($isStagingSite) {
            $isStagingCloneable = isset($data['isStagingSiteCloneable']) ? $data['isStagingSiteCloneable'] : 'false';
            unset($data['isStagingSiteCloneable']);
            $showErrorToggleStagingSiteCloning = !$this->toggleStagingSiteCloning($isStagingCloneable === 'true');
        }

        $optionBackupScheduleErrorReport = isset($data['schedulesErrorReport']) ? 'true' : '';
        $optionBackupScheduleWarningReport = isset($data['schedulesWarningReport']) ? 'true' : '';
        $optionBackupScheduleGeneralReport = isset($data['schedulesGeneralReport']) ? 'true' : '';
        $optionBackupScheduleReportEmail = !empty($data['schedulesReportEmail']) ? $this->sanitize->sanitizeEmail($data['schedulesReportEmail']) : '';

        if (empty($optionBackupScheduleReportEmail)) {
            $optionBackupScheduleErrorReport = '';
        }

        unset($data['schedulesErrorReport'], $data['schedulesReportEmail']);

        $optionBackupScheduleSlackErrorReport   = isset($data['schedulesSlackErrorReport']) ? 'true' : '';
        $optionBackupScheduleReportSlackWebhook = !empty($data['schedulesReportSlackWebhook']) ? $this->sanitize->sanitizeUrl($data['schedulesReportSlackWebhook']) : '';
        $optionSendEmailAsHTML                  = isset($data['emailAsHTML']) ? 'true' : '';

        if (empty($optionBackupScheduleReportSlackWebhook)) {
            $optionBackupScheduleSlackErrorReport = '';
        }

        unset($data['schedulesErrorSlackReport'], $data['schedulesReportSlackWebhook']);

        $this->setErrorReportOptions(
            $optionBackupScheduleErrorReport,
            $optionBackupScheduleWarningReport,
            $optionBackupScheduleGeneralReport,
            $optionBackupScheduleReportEmail,
            $optionBackupScheduleSlackErrorReport,
            $optionBackupScheduleReportSlackWebhook,
            $optionSendEmailAsHTML
        );

        $this->saveHttpAuthCredentials($data);
        unset($data['httpAuthActive'], $data['httpAuthUsername'], $data['httpAuthPassword']);

        $this->carryOverStoredJobHistoryRecordingChoice($data);

 
 
 
        $updateProtection = new UpdateProtectionSettings($this->siteInfo);
        if (!$updateProtection->isAvailableHere()) {
            $data['enableBackupBeforeUpdate'] = $updateProtection->isEnabled() ? '1' : '0';

            return $showErrorToggleStagingSiteCloning;
        }

        $data['enableBackupBeforeUpdate'] = $data['enableBackupBeforeUpdate'] ?? '0';

        return $showErrorToggleStagingSiteCloning;
    }








    private function carryOverStoredJobHistoryRecordingChoice(array &$data)
    {
        if (isset($data['recordJobHistory']) || (new SettingsDTO())->isJobHistoryRecordingEnabled()) {
            return;
        }

        $data['recordJobHistory'] = '0';
    }










    private function isSettingsFormSubmission(): bool
    {
        if (!isset($_POST['option_page']) || !isset($_POST['_wpnonce'])) {
            return false;
        }

        if (SanitizeFacade::sanitizeString(wp_unslash($_POST['option_page'])) !== 'wpstg_settings') {
            return false;
        }

        return (bool)wp_verify_nonce(SanitizeFacade::sanitizeString(wp_unslash($_POST['_wpnonce'])), 'wpstg_settings-options');
    }
}
