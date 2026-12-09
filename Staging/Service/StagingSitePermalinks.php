<?php

namespace WPStaging\Staging\Service;





class StagingSitePermalinks
{
 
    const RESULT_WORKING = 'working';

 
    const RESULT_UNSUPPORTED = 'unsupported';

 
    const RESULT_REDIRECTED = 'redirected';

 
    const RESULT_UNKNOWN = 'unknown';

 
    const SWITCH_OPTION_NAME = 'wpstg_permalink_switch';





    public static function readStoredSwitch(string $storedSwitch): array
    {
        $switch = json_decode($storedSwitch, true);

        return [
            'token'           => isset($switch['token']) && is_string($switch['token']) ? $switch['token'] : '',
            'structure'       => isset($switch['structure']) && is_string($switch['structure']) ? $switch['structure'] : '',
            'pageCheckEndsAt' => isset($switch['pageCheckEndsAt']) && is_int($switch['pageCheckEndsAt']) ? $switch['pageCheckEndsAt'] : 0,
            'result'          => isset($switch['result']) && is_string($switch['result']) ? $switch['result'] : '',
        ];
    }






    public static function getResultOfLiveSiteCheck(): string
    {
        return self::readStoredSwitch((string)get_option(self::SWITCH_OPTION_NAME, ''))['result'];
    }





    public function checkAndRecordPermalinks(string $cloneId): string
    {
        return '';
    }







    public function recheckPermalinksThatDidNotWork(string $cloneId): string
    {
        return '';
    }
}
