<?php

namespace WPStaging\Framework\Job;

use WPStaging\Backend\Modules\Jobs\Job;
use WPStaging\Core\WPStaging;
use WPStaging\Framework\Facades\Hooks;
use WPStaging\Framework\Utils\Cache\Cache;





class JobTransientCache
{






    const JOB_TRANSIENT_EXPIRY = 60 * 6; 







    const JOB_TRANSIENT_EXPIRY_ON_COMPLETE = 15;





    const LAST_JOB_OUTCOME_EXPIRY = 5 * 60;

 
    const ACTION_JOB_STARTED = 'wpstg.job.started';

 
    const ACTION_JOB_STOPPED = 'wpstg.job.stopped';





    const TRANSIENT_CURRENT_JOB = 'wpstg_current_job';




    const TRANSIENT_LAST_JOB_OUTCOME = 'wpstg_last_job_outcome';




    const STATUS_RUNNING = 'running';




    const STATUS_SUCCESS = 'success';




    const STATUS_FAILED  = 'failed';




    const STATUS_CANCELLED = 'cancelled';




    const STATUS_STALED = 'staled';




    const SEVERITY_ERROR = 'error';





    const SEVERITY_NOTICE = 'notice';




    const JOB_TYPE_BACKUP = 'Backup';




    const JOB_TYPE_RESTORE = 'Restore';




    const JOB_TYPE_EXTRACT = 'Extract';




    const JOB_TYPE_CANCEL = 'Cancel';




    const JOB_TYPE_PLUGINS_UPDATER = 'Plugins_Updater';




    const JOB_TYPE_STAGING_CREATE = 'Staging_Create';




    const JOB_TYPE_STAGING_UPDATE = 'Staging_Update';




    const JOB_TYPE_STAGING_RESET = 'Staging_Reset';




    const JOB_TYPE_STAGING_PUSH = 'Staging_Push';




    const JOB_TYPE_STAGING_DELETE = 'Staging_Delete';




    const JOB_TYPE_PULL_PREPARE = 'Pull_Prepare';




    const JOB_TYPE_PULL_RESTORE = 'Pull_Restore';




    const JOB_TYPE_REMOTE_UPLOAD = 'Remote_Upload';






    const SYNC_JOB_TYPES = [
        self::JOB_TYPE_PULL_PREPARE,
        self::JOB_TYPE_PULL_RESTORE,
    ];




    const CANCELABLE_JOBS = [
        self::JOB_TYPE_BACKUP,
        self::JOB_TYPE_RESTORE,
        self::JOB_TYPE_EXTRACT,
        self::JOB_TYPE_PULL_PREPARE,
        self::JOB_TYPE_PULL_RESTORE,
        self::JOB_TYPE_STAGING_CREATE,
        self::JOB_TYPE_STAGING_UPDATE,
        self::JOB_TYPE_STAGING_RESET,
        self::JOB_TYPE_REMOTE_UPLOAD,
    ];

 
    private $expectedJobId = null;

 
    private $expectedQueueId = '';

 
    public function forJob(string $jobId, string $queueId = ''): self
    {
        $cache = clone $this;
        $cache->expectedJobId = $jobId === '' && $queueId !== '' ? null : $jobId;
        $cache->expectedQueueId = $queueId;

        return $cache;
    }












    public function startJob(string $jobId, string $jobTitle, string $jobType = 'job', string $queueId = '', string $target = '', bool $doesNoWorkOfItsOwn = false, string $syncType = '', int $startedAt = 0)
    {
        $jobData = [
            'jobId'              => $jobId,
            'title'              => $jobTitle,
            'type'               => $jobType,
            'status'             => self::STATUS_RUNNING,
            'startedAt'          => $startedAt > 0 ? $startedAt : time(),
            'updatedAt'          => time(),
            'queueId'            => $queueId,
            'message'            => '',
            'target'             => $target,
            'doesNoWorkOfItsOwn' => $doesNoWorkOfItsOwn,
            'syncType'           => $syncType,
        ];

        delete_transient(self::TRANSIENT_CURRENT_JOB);
        set_transient(self::TRANSIENT_CURRENT_JOB, $jobData, $this->getRunningExpiry($jobData));

        Hooks::doAction(self::ACTION_JOB_STARTED, $jobData);
    }







    public function markAsPreInitialized()
    {
        $jobData = $this->getJob();
        if ($jobData === null) {
            return;
        }

        $jobData['preInitAt'] = time();
        delete_transient(self::TRANSIENT_CURRENT_JOB);
        set_transient(self::TRANSIENT_CURRENT_JOB, $jobData, $this->getRunningExpiry($jobData));
    }





    public function updateTitle(string $title)
    {
        $jobData = $this->getJob();
        if ($jobData === null) {
            return;
        }

        $jobData['title']     = $title;
        $jobData['updatedAt'] = time();

        set_transient(self::TRANSIENT_CURRENT_JOB, $jobData, $this->getRunningExpiry($jobData));
    }







    public function completeJob(string $title = '', string $message = '', array $data = [])
    {
        $this->stopJob(self::STATUS_SUCCESS, $title, $message, '', $data);
    }






    public function cancelJob(string $jobTitle, string $message = '')
    {
        $this->stopJob(self::STATUS_CANCELLED, $jobTitle, $message);
    }










    public function failJob(string $title = '', string $message = '', string $severity = '')
    {
        $this->stopJob(self::STATUS_FAILED, $title, $message, $severity);
    }







    public function getJob(bool $fresh = false)
    {
        $fresh = $fresh || $this->expectedJobId !== null || $this->expectedQueueId !== '';
        if ($fresh && !wp_using_ext_object_cache()) {
            wp_cache_delete('_transient_' . self::TRANSIENT_CURRENT_JOB, 'options');
            wp_cache_delete('_transient_timeout_' . self::TRANSIENT_CURRENT_JOB, 'options');
            wp_cache_delete('notoptions', 'options');
        }

        $jobData = $fresh && wp_using_ext_object_cache()
            ? wp_cache_get(self::TRANSIENT_CURRENT_JOB, 'transient', true)
            : get_transient(self::TRANSIENT_CURRENT_JOB);
        if (empty($jobData['jobId'])) {
            return null;
        }

        if ($this->expectedJobId !== null && $this->expectedJobId !== (string)$jobData['jobId']) {
            return null;
        }

        $queueId = (string)($jobData['queueId'] ?? '');
        if ($this->expectedQueueId !== '' && $this->expectedQueueId !== $queueId && ($queueId !== '' || $this->expectedJobId === null)) {
            return null;
        }

        return $jobData;
    }

    public function getJobId(): string
    {
        $jobData = $this->getJob();
        if (empty($jobData['jobId'])) {
            return '';
        }

        return $jobData['jobId'];
    }

    public function getJobStatus(): string
    {
        $jobData = $this->getJob();
        if (empty($jobData['status'])) {
            return '';
        }

        return $jobData['status'];
    }






    public function getJobType(): string
    {
        $jobData = $this->getJob();
        if (empty($jobData['type'])) {
            return '';
        }

        return $jobData['type'];
    }







    public function getJobTitle(): string
    {
        $jobData = $this->getJob();
        if (empty($jobData['title'])) {
            return '';
        }

        return $jobData['title'];
    }





    public function findJobById(string $jobId)
    {
        if ($jobId === '') {
            return null;
        }

        $job = $this->getJob();
        if (!empty($job['jobId']) && hash_equals((string) $job['jobId'], $jobId)) {
            return $job;
        }

        $lastFinishedJob = get_transient(self::TRANSIENT_LAST_JOB_OUTCOME);
        if (!empty($lastFinishedJob['jobId']) && hash_equals((string) $lastFinishedJob['jobId'], $jobId)) {
            return $lastFinishedJob;
        }

        return null;
    }

 
    public function deferUpload(int $retryAt, int $budgetExpiresAt)
    {
        $jobData = $this->getJob();
        if ($jobData === null || $jobData['status'] !== self::STATUS_RUNNING) {
            return;
        }

        $jobData['uploadRetryAt'] = $retryAt;
        $jobData['uploadRetryExpiresAt'] = $budgetExpiresAt;
        set_transient(self::TRANSIENT_CURRENT_JOB, $jobData, $this->getRunningExpiry($jobData));
    }

 
    public function clearUploadWait()
    {
        $jobData = $this->getJob();
        if ($jobData === null || !isset($jobData['uploadRetryAt'])) {
            return;
        }

        unset($jobData['uploadRetryAt']);
        set_transient(self::TRANSIENT_CURRENT_JOB, $jobData, $this->getRunningExpiry($jobData));
    }




    public function update()
    {
        $jobData = $this->getJob();
        if ($jobData === null) {
            return;
        }

        $jobData['updatedAt'] = time();

        delete_transient(self::TRANSIENT_CURRENT_JOB);
        set_transient(self::TRANSIENT_CURRENT_JOB, $jobData, $this->getRunningExpiry($jobData));
    }

 
    public function claimForCurrentUser()
    {
        $jobData = $this->getJob(true);
        if ($jobData === null) {
            return;
        }

        set_transient(self::TRANSIENT_CURRENT_JOB, array_merge($jobData, $this->getRequestOwner()), $this->getRunningExpiry($jobData));
    }

 
    public function getRequestOwner(): array
    {
        $userId = get_current_user_id();

        return $userId === 0 ? [] : ['ownerId' => $userId, 'ownerCookieHash' => $this->getLoggedInCookieHash(), 'startedBy' => wp_get_current_user()->display_name];
    }

 
    public function refuseRequestUnlessOwner(int $httpCode = 409)
    {
        $refusal = $this->getOwnerRefusal();
        if ($refusal !== '') {
            wp_send_json_error($refusal, $httpCode);
        }
    }

 
    public function getOwnerRefusal(): string
    {
        return $this->getRefusalUnlessRequestOwns($this->getOwnedRunningJob()) ?: $this->getRefusalUnlessRequestOwns($this->getClassicPushOwner());
    }

 
    public function getOwnedRunningJob(): array
    {
        $jobData = $this->getJob(true);

        return !empty($jobData['ownerId']) && in_array($jobData['status'], [self::STATUS_RUNNING, self::STATUS_CANCELLED], true) ? $jobData : [];
    }

 
    private function getClassicPushOwner(): array
    {
        $cloneOptionsCache = $this->getCloneOptionsCache();
        $cloneOptions      = $cloneOptionsCache->get([]);
        if (empty($cloneOptions['owner']) || ($cloneOptions['mainJob'] ?? '') !== Job::PUSH || filemtime($cloneOptionsCache->getFilePath()) < time() - self::JOB_TRANSIENT_EXPIRY) {
            return [];
        }

        return $cloneOptions['owner'];
    }

    public function getCloneOptionsCache(): Cache
    {
        $cloneOptionsCache = WPStaging::make(Cache::class);
        $cloneOptionsCache->setLifetime(-1);
        $cloneOptionsCache->setPath(WPStaging::getContentDir());
        $cloneOptionsCache->setFilename(Job::CLONE_OPTIONS_KEY);

        return $cloneOptionsCache;
    }

 
    public function getRefusalUnlessRequestOwns(array $jobData): string
    {
        if (empty($jobData['ownerId']) || $this->isRequestFromOwner($jobData)) {
            return '';
        }

        $startedBy = esc_html($jobData['startedBy'] ?? '');
        if (($jobData['type'] ?? '') === self::JOB_TYPE_RESTORE) {
            /* translators: %s: user name */
            return sprintf(__('This restore was started by %s, so only they can stop it.', 'wp-staging'), $startedBy);
        }

        /* translators: %s: user name */
        return sprintf(__('This push was started by %s, so only they can stop it.', 'wp-staging'), $startedBy);
    }

 
    private function isRequestFromOwner(array $jobData): bool
    {
        if (is_user_logged_in()) {
            return get_current_user_id() === (int)$jobData['ownerId'];
        }

        return $this->getLoggedInCookieHash() !== '' && hash_equals((string)($jobData['ownerCookieHash'] ?? ''), $this->getLoggedInCookieHash());
    }

    private function getLoggedInCookieHash(): string
    {
        return empty($_COOKIE[LOGGED_IN_COOKIE]) ? '' : hash('sha256', sanitize_text_field(wp_unslash($_COOKIE[LOGGED_IN_COOKIE])));
    }

 
    private function getRunningExpiry(array $jobData): int
    {
        return self::JOB_TRANSIENT_EXPIRY + max(0, ($jobData['uploadRetryExpiresAt'] ?? 0) - time());
    }







    private function stopJob(string $status, string $title = '', string $message = '', string $severity = '', array $data = [])
    {
        $jobData = $this->getJob(true);
        if ($jobData === null) {
            return;
        }

        unset($jobData['uploadRetryAt'], $jobData['uploadRetryExpiresAt']);
        $jobData['status']    = $status;
        $jobData['updatedAt'] = time();
        if (!empty($title)) {
            $jobData['title'] = $title;
        }

        if (!empty($message)) {
            $jobData['message'] = $message;
        }

 
 
 
 
        if ($severity !== '') {
            $jobData['severity'] = $severity;
        }

        if (!empty($data)) {
            $jobData['data'] = $data;
        }

 
        delete_transient(self::TRANSIENT_CURRENT_JOB);
        set_transient(self::TRANSIENT_CURRENT_JOB, $jobData, self::JOB_TRANSIENT_EXPIRY_ON_COMPLETE);

        if ($status === self::STATUS_FAILED) {
            do_action('wpstg_job_failed', $jobData);
        }

        Hooks::doAction(self::ACTION_JOB_STOPPED, $jobData);

        set_transient(self::TRANSIENT_LAST_JOB_OUTCOME, $jobData, self::LAST_JOB_OUTCOME_EXPIRY);
    }
}
