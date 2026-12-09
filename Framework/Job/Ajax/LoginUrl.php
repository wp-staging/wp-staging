<?php

namespace WPStaging\Framework\Job\Ajax;

use WPStaging\Framework\Component\AbstractTemplateComponent;
use WPStaging\Framework\Security\LoginNoticeToken;
use WPStaging\Framework\TemplateEngine\TemplateEngine;




class LoginUrl extends AbstractTemplateComponent
{
 
    private $loginNoticeToken;

    public function __construct(TemplateEngine $templateEngine, LoginNoticeToken $loginNoticeToken)
    {
        parent::__construct($templateEngine);
        $this->loginNoticeToken = $loginNoticeToken;
    }




    public function ajaxLoginUrl()
    {
        if (!$this->canRenderAjax()) {
            wp_send_json_error(null, 401);
        }

        $this->loginNoticeToken->mint();

        wp_send_json_success(['loginUrl' => wp_login_url('', true)]);
    }
}
