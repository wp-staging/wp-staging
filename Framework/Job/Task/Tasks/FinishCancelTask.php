<?php

namespace WPStaging\Framework\Job\Task\Tasks;

use WPStaging\Framework\Job\Dto\JobCancelDataDto;
use WPStaging\Framework\Job\Dto\TaskResponseDto;
use WPStaging\Framework\Job\Task\AbstractTask;




class FinishCancelTask extends AbstractTask
{
 
    public function usesTaskQueue(): bool
    {
        return false;
    }




    public static function getTaskName()
    {
        return "finish_cancel_task";
    }




    public static function getTaskTitle()
    {
        return esc_html__('Finishing...', 'wp-staging');
    }




    public function execute()
    {
        if ($this->jobDataDto instanceof JobCancelDataDto && $this->jobDataDto->getCancelReason() !== '') {
            $this->getJobTransientCache()->cancelJob(
                esc_html__('Job is cancelled', 'wp-staging'),
                $this->jobDataDto->getCancelReason()
            );
        } else {
            $this->getJobTransientCache()->completeJob();
        }

        $this->stepsDto->finish();
        return $this->generateResponse(false);
    }
}
