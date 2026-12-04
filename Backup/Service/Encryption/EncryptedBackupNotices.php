<?php

namespace WPStaging\Backup\Service\Encryption;




class EncryptedBackupNotices
{
    public static function getReadableMetadataLayoutMessage(): string
    {
        return __('This encrypted backup was made by a development version of WP STAGING and cannot be restored. Create a new backup.', 'wp-staging');
    }

    public static function getLockedActionMessage(): string
    {
        return __('This is not available for encrypted backups yet.', 'wp-staging');
    }
}
