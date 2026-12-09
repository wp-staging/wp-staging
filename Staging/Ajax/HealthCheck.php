<?php

namespace WPStaging\Staging\Ajax;

use WPStaging\Core\WPStaging;
use WPStaging\Framework\Component\AbstractTemplateComponent;
use WPStaging\Framework\Facades\Sanitize;
use WPStaging\Framework\Hosting\StagingSiteHttpDetector;
use WPStaging\Framework\TemplateEngine\TemplateEngine;
use WPStaging\Staging\Service\StagingSitePermalinks;




class HealthCheck extends AbstractTemplateComponent
{
 
    private $stagingSiteHttpDetector;





    public function __construct(TemplateEngine $templateEngine, StagingSiteHttpDetector $stagingSiteHttpDetector)
    {
        parent::__construct($templateEngine);
        $this->stagingSiteHttpDetector = $stagingSiteHttpDetector;
    }




    public function ajaxCheck()
    {
        if (!$this->canRenderStagingAjax() || !current_user_can('manage_options')) {
            wp_send_json_error(['message' => esc_html__('You are not allowed to perform this action.', 'wp-staging')], 403);
        }

        $cloneId = isset($_POST['clone']) ? Sanitize::sanitizeString($_POST['clone']) : '';
        if (empty($cloneId)) {
            wp_send_json_error(['message' => esc_html__('Missing staging site id', 'wp-staging')], 400);
        }

        $health      = $this->stagingSiteHttpDetector->checkStagingSite($cloneId, true);
        $isPostponed = $health === StagingSiteHttpDetector::HEALTH_POSTPONED;
        if (!$isPostponed) {
            WPStaging::make(StagingSitePermalinks::class)->recheckPermalinksThatDidNotWork($cloneId);
        }

        wp_send_json_success([
            'health'    => $isPostponed ? StagingSiteHttpDetector::HEALTH_UNKNOWN : $health,
            'postponed' => $isPostponed,
            'message'   => $isPostponed ? esc_html__('A staging job is running, so the health check has been postponed and will retry shortly.', 'wp-staging') : '',
        ]);
    }
}
