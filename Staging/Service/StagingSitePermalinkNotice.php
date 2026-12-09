<?php

namespace WPStaging\Staging\Service;

use WPStaging\Core\WPStaging;
use WPStaging\Framework\Utils\ServerVars;




class StagingSitePermalinkNotice
{
 
    const DOCS_URL = 'https://wp-staging.com/docs/activate-permalinks-staging-site/';

 
    const TYPE_WORKING = 'success';

 
    const TYPE_PROBLEM = 'warning';

 
    const TYPE_UPGRADE = 'info';

 
    private $serverVars;

    public function __construct(ServerVars $serverVars)
    {
        $this->serverVars = $serverVars;
    }






    public function getNotice(string $result, string $stagingSiteUrl): array
    {
        $notice = ['type' => '', 'text' => '', 'advice' => '', 'rule' => ''];
        if (WPStaging::isBasic()) {
            return is_multisite() || (string)get_option('permalink_structure') === '' ? $notice : [
                'type' => self::TYPE_UPGRADE,
                'text' => __('WP Staging Pro gives this staging site the permalinks of your live site.', 'wp-staging'),
            ] + $notice;
        }

        $folder = trim((string)parse_url($stagingSiteUrl, PHP_URL_PATH), '/');
        $rule   = '';
        $advice = __('Ask your host to enable mod_rewrite and "AllowOverride All" for this staging site, then click "Re-Check health".', 'wp-staging');
        if ($this->serverVars->isNginx() && $folder === '') {
            $rule   = 'try_files $uri $uri/ /index.php?$args;';
            $advice = __('Put this line into the "location /" block of this staging site\'s nginx configuration, reload nginx and click "Re-Check health".', 'wp-staging');
        } elseif ($this->serverVars->isNginx()) {
            $rule   = "location /{$folder}/ {\n    try_files \$uri \$uri/ /{$folder}/index.php?\$args;\n}";
            $advice = __('Add this rule to the nginx configuration of your site, reload nginx and click "Re-Check health".', 'wp-staging');
        }

        $texts = [
            StagingSitePermalinks::RESULT_WORKING     => [self::TYPE_WORKING, __('This staging site uses the same permalinks as your live site.', 'wp-staging'), '', ''],
            StagingSitePermalinks::RESULT_UNSUPPORTED => [
                self::TYPE_PROBLEM,
                __('Your server does not serve pretty permalinks for this staging site.', 'wp-staging'),
                $advice,
                $rule,
            ],
            StagingSitePermalinks::RESULT_REDIRECTED  => [
                self::TYPE_PROBLEM,
                __('A page of this staging site redirects to another site.', 'wp-staging'),
                __('Switch off the redirect on this staging site, then click "Re-Check health".', 'wp-staging'),
                '',
            ],
            StagingSitePermalinks::RESULT_UNKNOWN     => [
                self::TYPE_PROBLEM,
                __('The permalinks of this staging site could not be checked.', 'wp-staging'),
                __('Click "Re-Check health" to check them again.', 'wp-staging'),
                '',
            ],
        ];

        return isset($texts[$result]) ? array_combine(array_keys($notice), $texts[$result]) : $notice;
    }
}
