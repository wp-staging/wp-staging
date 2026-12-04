<?php

namespace WPStaging\Framework\Job\Dto;

class JobCancelDataDto extends JobDataDto
{



    private $type = '';




    private $jobIdBeingCancelled = '';




    private $cancelReason = '';

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type)
    {
        $this->type = $type;
    }

    public function getJobIdBeingCancelled(): string
    {
        return $this->jobIdBeingCancelled;
    }

    public function setJobIdBeingCancelled(string $jobIdBeingCancelled)
    {
        $this->jobIdBeingCancelled = $jobIdBeingCancelled;
    }

    public function getCancelReason(): string
    {
        return $this->cancelReason;
    }

    public function setCancelReason(string $cancelReason)
    {
        $this->cancelReason = $cancelReason;
    }
}
