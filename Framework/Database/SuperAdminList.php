<?php

namespace WPStaging\Framework\Database;

use WPStaging\Framework\Traits\SerializeTrait;
use WPStaging\Framework\Utils\Strings;




class SuperAdminList
{
    use SerializeTrait;









    public function removeUserNamesStartingWith(\wpdb $database, string $siteMetaTable, array $userNamePrefixes): bool
    {
        if (!is_multisite()) {
            return true;
        }

        $foundTable = $database->get_var($database->prepare('SHOW TABLES LIKE %s', $database->esc_like($siteMetaTable)));
        if (!is_string($foundTable) || strcasecmp($foundTable, $siteMetaTable) !== 0) {
            return true;
        }

        $lists = $database->get_results("SELECT `meta_id`, `meta_value` FROM `{$siteMetaTable}` WHERE `meta_key` = 'site_admins'");
        if ($database->last_error !== '') {
            return false;
        }

        $userNamePrefixes = array_map('strtolower', $userNamePrefixes);
        foreach ((array)$lists as $list) {
            $userNames = $this->safeMaybeUnserialize($list->meta_value, [], $isRejected);
            if ($isRejected) {
                return false;
            }

            if (!is_array($userNames)) {
                continue;
            }

            $keptUserNames = array_values(array_filter($userNames, function ($userName) use ($userNamePrefixes) {
                return !is_string($userName) || !(new Strings())->startsWithAnyFromList($userNamePrefixes, strtolower($userName));
            }));

            if (count($keptUserNames) === count($userNames)) {
                continue;
            }

            if ($database->update($siteMetaTable, ['meta_value' => serialize($keptUserNames)], ['meta_id' => $list->meta_id]) === false) {
                return false;
            }
        }

        return true;
    }
}
