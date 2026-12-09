<?php

namespace WPStaging\Staging\Tasks\StagingSiteUpdate;

use WPStaging\Core\WPStaging;
use WPStaging\Framework\Analytics\Actions\AnalyticsStagingUpdate;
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

class FinishStagingSiteUpdateTask extends StagingTask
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
        return 'staging_site_update_finish';
    }




    public static function getTaskTitle()
    {
        return 'Finishing Staging Site Update';
    }




    public function execute()
    {
        $this->getJobTransientCache()->completeJob();
        $stagingSites = $this->sites->tryGettingStagingSites();
        $stagingSite  = $this->buildStagingSite();
        $stagingSites[$this->jobDataDto->getCloneId()] = $stagingSite->toArray();
        $this->sites->updateStagingSites($stagingSites);
        $this->stagingSiteHttpDetector->scheduleCheck($this->jobDataDto->getCloneId());
        $permalinkNotice = $this->jobDataDto->getIsResetJob() ? WPStaging::make(StagingSitePermalinkNotice::class)->getNotice(
            WPStaging::make(StagingSitePermalinks::class)->checkAndRecordPermalinks($this->jobDataDto->getCloneId()),
            $this->jobDataDto->getStagingSiteUrl()
        ) : [];

        $this->logFinishHeader($stagingSite->getSiteName());
        $this->triggerOnStagingSiteCreatedEvent($stagingSite);
        $this->enqueueFinishEvent();

        return $this->overrideGenerateResponse($permalinkNotice);
    }




    protected function enqueueFinishEvent()
    {
        WPStaging::make(AnalyticsStagingUpdate::class)->enqueueFinishEvent($this->jobDataDto->getId(), $this->jobDataDto);
    }





    protected function logFinishHeader(string $stagingSiteName)
    {
        $this->logger->info(sprintf(
            'Staging Site "%s" updated.',
            $stagingSiteName
        ));
    }

    protected function buildStagingSite(): StagingSiteDto
    {
        $stagingSite = $this->jobDataDto->getStagingSite();
        $stagingSite->setStatus(StagingSiteDto::STATUS_FINISHED);
        if (StagingSiteDto::doCopiedTablesHoldShopOrders($this->jobDataDto->getSelectedTables(), $stagingSite->getNetworkClone())) {
            $stagingSite->setSyncedAt($stagingSite->getDatetime());
        }

        $stagingSite->setDatetime(time());
        $stagingSite->setVersion(WPStaging::getVersion());
        $stagingSite->setOwnerId(get_current_user_id());
        if ($this->jobDataDto->getDiscoveredFiles() === 0) {
            return $stagingSite;
        }

        $stagingSite->setExcludedDirectories($this->jobDataDto->getExcludedDirectories());
        $stagingSite->setExtraDirectories($this->jobDataDto->getExtraDirectories());

        return $stagingSite;
    }

    protected function triggerOnStagingSiteCreatedEvent(StagingSiteDto $stagingSite)
    {
        Hooks::doAction(StagingSiteCreate::ACTION_CLONING_COMPLETE, $stagingSite->toArray());
    }

    protected function getResponseDto()
    {
        return new FinishStagingSiteResponseDto();
    }




    private function overrideGenerateResponse(array $permalinkNotice)
    {
        add_filter('wpstg.task.response', function ($response) use ($permalinkNotice) {
            if ($response instanceof FinishStagingSiteResponseDto) {
                $response->setCloneId($this->jobDataDto->getCloneId());
                $response->setStagingSiteUrl($this->jobDataDto->getStagingSiteUrl());
                if (!empty($permalinkNotice)) {
                    $response->setPermalinkNotice($permalinkNotice);
                }
            } else {
                debug_log('Fail to finalize response for staging site update process! Response content: ' . print_r($response, true));
            }

            return $response;
        });

        return $this->generateResponse();
    }
}
