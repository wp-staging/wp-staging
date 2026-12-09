<?php

namespace WPStaging\Framework\Analytics;

use Throwable;
use WPStaging\Backup\Exceptions\MissingBackupPartException;
use WPStaging\Backup\Exceptions\TableLockGivenUpException;
use WPStaging\Backup\Exceptions\UntrustedConnectionException;
use WPStaging\Framework\Job\Exception\DiskNotWritableException;
use WPStaging\Framework\Job\Exception\FileSizeLimitException;
use WPStaging\Framework\Job\Exception\FileValidationException;
use WPStaging\Framework\Job\Exception\JobDataLostException;
use WPStaging\Framework\Job\Exception\ProcessLockedException;
use WPStaging\Framework\Job\Exception\TaskHealthException;
use WPStaging\Framework\Job\Exception\ThresholdException;







class ErrorCode
{
    const UNKNOWN             = 'unknown';
    const DISK_FULL           = 'disk_full';
    const FILE_SIZE_LIMIT     = 'file_size_limit';
    const FILE_VALIDATION     = 'file_validation';
    const PROCESS_LOCKED      = 'process_locked';
    const TASK_HEALTH         = 'task_health';
    const THRESHOLD_EXCEEDED  = 'threshold_exceeded';
    const MEMORY_EXHAUSTED    = 'memory_exhausted';
    const DB_RESTORE_QUERY    = 'db_restore_query';
    const REQUEST_FAILED      = 'request_failed';
    const SECURITY_CHECK      = 'security_check';
    const BACKUP_PART_MISSING = 'backup_part_missing';
    const TABLE_LOCK_GIVEN_UP = 'table_lock_given_up';
    const WORKER_STOPPED      = 'worker_stopped';
    const JOB_DATA_LOST       = 'job_data_lost';
    const UNTRUSTED_CONNECTION = 'untrusted_connection';





    const DB_RESTORE_QUERY_PREFIX = 'db_restore_query_';







    private static $exceptionMap = [
        MissingBackupPartException::class   => self::BACKUP_PART_MISSING,
        TableLockGivenUpException::class    => self::TABLE_LOCK_GIVEN_UP,
        UntrustedConnectionException::class => self::UNTRUSTED_CONNECTION,
        DiskNotWritableException::class     => self::DISK_FULL,
        FileSizeLimitException::class       => self::FILE_SIZE_LIMIT,
        FileValidationException::class      => self::FILE_VALIDATION,
        ProcessLockedException::class       => self::PROCESS_LOCKED,
        TaskHealthException::class          => self::TASK_HEALTH,
        ThresholdException::class           => self::THRESHOLD_EXCEEDED,
        JobDataLostException::class         => self::JOB_DATA_LOST,
    ];








    public static function fromThrowable(Throwable $throwable): string
    {
        for ($current = $throwable; $current !== null; $current = $current->getPrevious()) {
            foreach (self::$exceptionMap as $class => $code) {
                if ($current instanceof $class) {
                    return $code;
                }
            }
        }

        return self::UNKNOWN;
    }





    public static function forDatabaseRestoreQuery(int $mysqlErrorNumber): string
    {
        if ($mysqlErrorNumber <= 0) {
            return self::DB_RESTORE_QUERY;
        }

        return self::DB_RESTORE_QUERY_PREFIX . $mysqlErrorNumber;
    }





    public static function sanitize(string $code): string
    {
        $code = strtolower(preg_replace('/[^A-Za-z0-9_]/', '', $code));

        return $code === '' ? self::UNKNOWN : substr($code, 0, 64);
    }
}
