<?php






namespace WPStaging\Staging\Dto\Task\Response;

use WPStaging\Framework\Job\Dto\TaskResponseDto;

class FinishStagingSiteResponseDto extends TaskResponseDto
{



    private $cloneId = '';

 
    private $stagingSiteUrl = '';

 
    private $permalinkNotice = ['type' => '', 'text' => '', 'advice' => '', 'rule' => ''];





    public function setPermalinkNotice(array $permalinkNotice)
    {
        $this->permalinkNotice = $permalinkNotice;
    }




    public function getPermalinkNotice(): array
    {
        return $this->permalinkNotice;
    }





    public function setCloneId(string $cloneId)
    {
        $this->cloneId = $cloneId;
    }

    public function getCloneId(): string
    {
        return $this->cloneId;
    }

    public function setStagingSiteUrl(string $stagingSiteUrl)
    {
        $this->stagingSiteUrl = $stagingSiteUrl;
    }

    public function getStagingSiteUrl(): string
    {
        return $this->stagingSiteUrl;
    }
}
