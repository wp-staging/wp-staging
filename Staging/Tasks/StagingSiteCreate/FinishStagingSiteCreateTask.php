<?php

namespace WPStaging\Staging\Tasks\StagingSiteCreate;

use WPStaging\Core\WPStaging;
use WPStaging\Framework\Analytics\Actions\AnalyticsStagingCreate;
use WPStaging\Framework\Facades\Hooks;
use WPStaging\Framework\Hosting\StagingSiteHttpDetector;
use WPStaging\Framework\Queue\SeekableQueueInterface;
use WPStaging\Framework\Job\Dto\StepsDto;
use WPStaging\Framework\Job\Dto\TaskResponseDto;
use WPStaging\Framework\Utils\Cache\Cache;
use WPStaging\Staging\Dto\Job\StagingSiteJobsDataDto;
use WPStaging\Staging\Dto\StagingSiteDto;
use WPStaging\Staging\Dto\Task\Response\FinishStagingSiteResponseDto;
use WPStaging\Staging\Jobs\StagingSiteCreate;
use WPStaging\Staging\Service\StagingSitePermalinkNotice;
use WPStaging\Staging\Service\StagingSitePermalinks;
use WPStaging\Staging\Sites;
use WPStaging\Staging\Tasks\StagingTask;
use WPStaging\Vendor\Psr\Log\LoggerInterface;

use function WPStaging\functions\debug_log;

class FinishStagingSiteCreateTask extends StagingTask
{
 
    protected $jobDataDto;

 
    private $sites;

 
    private $stagingSiteHttpDetector;









    public function __construct(LoggerInterface $logger, Cache $cache, StepsDto $stepsDto, SeekableQueueInterface $taskQueue, Sites $sites, StagingSiteHttpDetector $stagingSiteHttpDetector)
    {
        parent::__construct($logger, $cache, $stepsDto, $taskQueue);
        $this->sites                   = $sites;
        $this->stagingSiteHttpDetector = $stagingSiteHttpDetector;
    }




    public static function getTaskName()
    {
        return 'staging_site_create_finish';
    }




    public static function getTaskTitle()
    {
        return 'Finishing Staging Site Creation';
    }




    public function execute()
    {
        $this->getJobTransientCache()->completeJob();
        $stagingSites = $this->sites->tryGettingStagingSites();
        $stagingSite  = $this->buildStagingSite();
        $stagingSites[$this->jobDataDto->getCloneId()] = $stagingSite->toArray();
        $this->sites->updateStagingSites($stagingSites);
        $this->stagingSiteHttpDetector->scheduleCheckOfNewStagingSite($this->jobDataDto->getCloneId());
        $this->logger->info('Checking the permalinks of the staging site.');
        $permalinkNotice = WPStaging::make(StagingSitePermalinkNotice::class)->getNotice(
            WPStaging::make(StagingSitePermalinks::class)->checkAndRecordPermalinks($this->jobDataDto->getCloneId()),
            $this->jobDataDto->getStagingSiteUrl()
        );
        $this->logger->info(sprintf(
            'Staging Site "%s" created.',
            $stagingSite->getSiteName()
        ));

        $this->triggerOnStagingSiteCreatedEvent($stagingSite);
        $this->enqueueFinishEvent();

        return $this->overrideGenerateResponse($permalinkNotice);
    }




    protected function enqueueFinishEvent()
    {
        WPStaging::make(AnalyticsStagingCreate::class)->enqueueFinishEvent($this->jobDataDto->getId(), $this->jobDataDto);
    }

    protected function buildStagingSite(): StagingSiteDto
    {
        $stagingSite = $this->jobDataDto->getStagingSite();
        $stagingSite->setStatus(StagingSiteDto::STATUS_FINISHED);
        if (!$stagingSite->getIsBlankSite()) {
            $stagingSite->setSyncedAt($stagingSite->getDatetime());
        }

        $stagingSite->setDatetime(time());
        $stagingSite->setVersion(WPStaging::getVersion());
        $stagingSite->setOwnerId(get_current_user_id());
        $stagingSite->setExcludedDirectories($this->jobDataDto->getExcludedDirectories());
        $stagingSite->setExtraDirectories($this->jobDataDto->getExtraDirectories());

        return $stagingSite;
    }

    protected function triggerOnStagingSiteCreatedEvent(StagingSiteDto $stagingSite)
    {
        Hooks::doAction(StagingSiteCreate::ACTION_CLONING_COMPLETE, $stagingSite->toArray());
        Hooks::doAction(StagingSiteCreate::ACTION_STAGING_SITE_CREATED, $stagingSite->toArray());
    }

    protected function getResponseDto()
    {
        return new FinishStagingSiteResponseDto();
    }




    private function overrideGenerateResponse(array $permalinkNotice)
    {
        add_filter(self::FILTER_TASK_RESPONSE, function ($response) use ($permalinkNotice) {
            if ($response instanceof FinishStagingSiteResponseDto) {
                $response->setCloneId($this->jobDataDto->getCloneId());
                $response->setStagingSiteUrl($this->jobDataDto->getStagingSiteUrl());
                $response->setPermalinkNotice($permalinkNotice);
            } else {
                debug_log('Fail to finalize response for staging site creation process! Response content: ' . print_r($response, true));
            }

            return $response;
        });

        return $this->generateResponse();
    }
}
