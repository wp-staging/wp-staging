<?php

namespace WPStaging\Backup\Service\Database;

use WPStaging\Backup\Dto\Service\DatabaseImporterDto;
use WPStaging\Backup\Service\Database\Importer\Insert\QueryInserter;
use WPStaging\Backup\Service\Database\Importer\QueryCompatibility;
use WPStaging\Backup\Service\Database\Importer\SubsiteManagerInterface;
use WPStaging\Backup\Task\Tasks\JobRestore\RenameDatabaseTask;
use WPStaging\Framework\Adapter\DatabaseInterface;
use WPStaging\Framework\Adapter\Database\InterfaceDatabaseClient;
use WPStaging\Framework\Database\SearchReplace;
use WPStaging\Framework\Filesystem\FileObject;
use WPStaging\Framework\Traits\ApplyFiltersTrait;
use WPStaging\Framework\Traits\DebugLogTrait;
use WPStaging\Framework\Traits\SerializeTrait;




class DatabaseImporter
{
    use DebugLogTrait;
    use ApplyFiltersTrait;
    use SerializeTrait;

 
    const THRESHOLD_EXCEPTION_CODE = 2001;

 
    const FINISHED_QUEUE_EXCEPTION_CODE = 2002;

 
    const RETRY_EXCEPTION_CODE = 2003;







    const SHORT_NAME_MISSING_EXCEPTION_CODE = 2004;

 
    const FILTER_ALLOW_LEGACY_TIMESTAMPS = 'wpstg.database.importer.allow_legacy_timestamps';

 
    const CUSTOM_TMP_PREFIX_FILTER = 'wpstg.restore.tmp_database_prefix';




    const FILE_FORMAT = 'sql';

 
    const TMP_DATABASE_PREFIX = 'wpstgtmp_';







    const TMP_DATABASE_PREFIX_TO_DROP = 'wpstgbak_';








    const NULL_FLAG = "{WPSTG_NULL}";






    const BINARY_FLAG = "{WPSTG_BINARY}";

 
    const FILTER_BACKUP_RESTORE_INNODB_STRICT_MODE_OFF = 'wpstg.backup.restore.innodbStrictModeOff';

 
    const FILTER_DATABASE_IMPORT_EXCLUDED_QUERIES = 'wpstg.database.import.excludedQueries';

 
    private $file;

 
    private $totalLines;

 
    private $lineNumberBase = 0;

 
    private $hasBufferedLine = false;

 
    private $bufferedLineStartOffset = 0;

 
    private $currentLineStartOffset = 0;

 
    private $currentQueryOffset = 0;

 
    private $client;

 
    private $utf8mb4Tables = [];

 
    private $siteConnectionCharacterSet = null;

 
    private $databaseImporterDto;

 
    private $database;

 
    private $warningLogCallable;

 
    private $noticeLogCallable;

 
    private $skippedViewCallable;

 
    private $searchReplace;

 
    private $finalDatabasePrefix;

 
    protected $tmpDatabasePrefix;

 
    private $queryInserter;

 
    private $smallerSearchLength;

 
    private $binaryFlagLength;

 
    private $queryCompatibility;

 
    private $isSameSiteBackupRestore = false;

 
    private $tablesExcludedFromSearchReplace = [];

 
    private $binaryColumnPositionsByTable = [];

 
    private $subsiteManager;

 
    private $backupDbVersion;




    private $excludedTables = null;







    public function __construct(
        DatabaseInterface $database,
        QueryInserter $queryInserter,
        QueryCompatibility $queryCompatibility,
        SubsiteManagerInterface $subsiteManager
    ) {
        $this->client             = $database->getClient();
        $this->database           = $database;
        $this->queryInserter      = $queryInserter;
        $this->queryCompatibility = $queryCompatibility;
        $this->subsiteManager     = $subsiteManager;
        $this->binaryFlagLength   = strlen(self::BINARY_FLAG);
    }

    public function setDatabase(DatabaseInterface $database)
    {
        $this->database                   = $database;
        $this->client                     = $database->getClient();
        $this->siteConnectionCharacterSet = null;
    }






    public function setFile($filePath, int $knownTotalLines = 0)
    {
        $this->file = new FileObject($filePath);

 
 
 
        if ($knownTotalLines > 0) {
            $this->file->setTotalLines($knownTotalLines);
        }

        $this->totalLines             = $this->file->totalLines();
        $this->lineNumberBase         = 0;
        $this->hasBufferedLine        = false;
        $this->currentQueryOffset     = 0;
        $this->currentLineStartOffset = 0;

        return $this;
    }

    public function seekLine($line)
    {
        if (!$this->file) {
            throw new \RuntimeException('Restore file is not set');
        }

        $this->file->seek($line);
        $this->lineNumberBase         = 0;
        $this->currentQueryOffset     = 0;
        $this->currentLineStartOffset = 0;

 
 
 
 
        $this->hasBufferedLine         = $line > 0;
        $this->bufferedLineStartOffset = max(0, (int)$this->file->ftell() - strlen((string)$this->file->current()));

        return $this;
    }



















    public function seekToOffset(int $byteOffset, int $lineNumber): bool
    {
        if (!$this->file) {
            throw new \RuntimeException('Restore file is not set');
        }

        if ($byteOffset <= 0 || $lineNumber <= 0) {
            return false;
        }

        $fileSize = (int)$this->file->getSize();

        if ($byteOffset > $fileSize) {
            return false;
        }

 
 
 
 
        if ($byteOffset < $fileSize && !$this->isStatementBoundary($this->readLineAt($byteOffset))) {
            return false;
        }

        $this->file->fseek($byteOffset);
        $this->lineNumberBase         = $lineNumber - $this->file->key();
        $this->currentQueryOffset     = $byteOffset;
        $this->currentLineStartOffset = $byteOffset;
        $this->hasBufferedLine        = false;

        return true;
    }





    private function readLineAt(int $byteOffset): string
    {
        $this->file->fseek($byteOffset);

        return $this->file->readAndMoveNext();
    }














    private function isStatementBoundary(string $line): bool
    {
        $line = ltrim($line);

 
 
 
        if ($line === '') {
            return true;
        }

        return (bool)preg_match('/^(INSERT |REPLACE |CREATE |DROP |ALTER |SET |LOCK |UNLOCK |TRUNCATE |UPDATE |DELETE |START TRANSACTION|COMMIT;|--|#|\/\*)/i', $line);
    }






    public function getCurrentLine(): int
    {
        return $this->file->key() + $this->lineNumberBase;
    }

    public function init(string $tmpDatabasePrefix)
    {
        $this->tmpDatabasePrefix = $tmpDatabasePrefix;
        $this->databaseImporterDto->setTmpPrefix($this->tmpDatabasePrefix);

        $this->finalDatabasePrefix = $this->database->getPrefix();

        if (!$this->file) {
            throw new \RuntimeException('Restore file is not set');
        }













        $this->exec("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");

 
        if ($this->applyFilters(self::FILTER_BACKUP_RESTORE_INNODB_STRICT_MODE_OFF, false) === true) {
            $this->exec("SET SESSION innodb_strict_mode=OFF");
        }
    }

    public function retryQuery()
    {
        $this->databaseImporterDto->setCurrentIndex($this->getCurrentLine() - 1);

 
 
 
        $this->databaseImporterDto->setFileOffset($this->currentQueryOffset);

 
        $this->queryInserter->commit();
    }

    public function updateIndex()
    {
 
 
 
 
        if ($this->queryInserter->commit() === false || $this->queryInserter->hasFailedFlush()) {
            return;
        }

 
 
        $this->databaseImporterDto->setCurrentIndex($this->getCurrentLine());
        $this->databaseImporterDto->setFileOffset($this->getCurrentOffset());
    }

    public function getCurrentOffset(): int
    {
 
 
 
 
 
        if ($this->hasBufferedLine) {
            return $this->bufferedLineStartOffset;
        }

        return (int)$this->file->ftell();
    }

    public function finish()
    {
 
 
 
        if ($this->queryInserter->commit() === false) {
            throw new \RuntimeException(sprintf('Could not restore the last rows of the database. MySQL has returned the error code %d, with message "%s".', $this->client->errno(), $this->client->error()));
        }

        $this->databaseImporterDto->finish();
    }

    public function getQueryCompatibility(): QueryCompatibility
    {
        return $this->queryCompatibility;
    }

 
    public function isSupportPageCompression(): bool
    {
        static $hasCompression;

        if ($hasCompression !== null) {
            return $hasCompression;
        }

        if (!$this->isMariaDB()) {
            return false;
        }

        $query  = "SHOW GLOBAL STATUS WHERE Variable_name IN ('Innodb_have_lz4', 'Innodb_have_lzo', 'Innodb_have_lzma', 'Innodb_have_bzip2', 'Innodb_have_snappy');";
        $result = $this->client->query($query);

        if (! ($result instanceof \mysqli_result)) {
            return false;
        }

        while ($row = $result->fetch_assoc()) {
            if ($row['Value'] === 'ON') {
                $hasCompression = true;
                return true;
            }
        }

        $hasCompression = false;
        return false;
    }

 
    public function isMariaDB(): bool
    {
        return stripos($this->serverInfo(), 'MariaDB') !== false;
    }





    public function removePageCompression(&$query): bool
    {
        if (!strpos($query, 'PAGE_COMPRESSED') || !(stripos($query, "CREATE TABLE") == 0)) {
            return false;
        }

        if ($this->isSupportPageCompression()) {
            return false;
        }

        $query = preg_replace("@`?PAGE_COMPRESSED`?='?(ON|OFF|0|1)'?@", '', $query);
        if (strpos($query, 'PAGE_COMPRESSION_LEVEL') !== false) {
            $query = preg_replace("@`?PAGE_COMPRESSION_LEVEL`?='?\d+'?@", '', $query);
        }

        return true;
    }







    public function setup(DatabaseImporterDto $databaseImporterDto, bool $isSameSiteBackupRestore, string $backupDbVersion)
    {
        $this->databaseImporterDto     = $databaseImporterDto;
        $this->isSameSiteBackupRestore = $isSameSiteBackupRestore;
        $this->backupDbVersion         = $backupDbVersion;
        $this->queryInserter->setDbVersions($this->serverVersion(), $this->backupDbVersion);
        $this->queryInserter->initialize($this->client, $this->databaseImporterDto);

        $this->subsiteManager->initialize($this->databaseImporterDto);
    }

    public function setupNonWpTables(array $nonWpTables)
    {
        $this->tablesExcludedFromSearchReplace = $nonWpTables;
    }

 
    public function setUtf8mb4Tables(array $tables)
    {
        $this->utf8mb4Tables = array_fill_keys($tables, true);
    }






    public function setSearchReplace(SearchReplace $searchReplace)
    {
        $this->searchReplace = $searchReplace;

 
        if ($searchReplace->hasSearch()) {
            $this->isSameSiteBackupRestore = false;
        }

 
        $this->smallerSearchLength = min($searchReplace->getSmallerSearchLength(), $this->binaryFlagLength);

        return $this;
    }




    public function getTotalLines()
    {
        return $this->totalLines;
    }




    public function setWarningLogCallable(callable $callable)
    {
        $this->warningLogCallable = $callable;
    }




    public function setNoticeLogCallable(callable $callable)
    {
        $this->noticeLogCallable = $callable;
    }






    public function setSkippedViewCallable(callable $callable)
    {
        $this->skippedViewCallable = $callable;
    }








    public function leaveOutRowsWithTakenUniqueKey(callable $logRowsLeftOut, array $tablesStoppingAtATakenKey)
    {
        $this->exec('SET SESSION max_error_count = 65535');
        $this->queryInserter->leaveOutRowsWithTakenUniqueKey($logRowsLeftOut, $tablesStoppingAtATakenKey);
    }





    public function execute()
    {
        $query = $this->findExecutableQuery();

        if (!$query) {
            throw new \Exception("", self::FINISHED_QUEUE_EXCEPTION_CODE);
        }

        if ($this->isTableExcluded($query)) {
            $tableName = $this->extractTableNameFromQuery($query);
            if (__NAMESPACE__ !== 'WpstgRestorer') {
                $this->logWarning(sprintf('The table "%s" is excluded from restore by filter "%s". Query skipped.', $tableName, RenameDatabaseTask::FILTER_EXCLUDE_TABLES_DURING_RESTORE));
            }

            return false;
        }




        $query = $this->replacePrefixPlaceholders($query, $this->tmpDatabasePrefix, $this->finalDatabasePrefix);

        $query = $this->maybeShorterTableNameForDropTableQuery($query);
        $query = $this->maybeShorterTableNameForCreateTableQuery($query);
        $query = $this->maybeFixReplaceTableConstraints($query);

 
        if (strpos($query, 'INSERT INTO') === 0) {
            if ($this->isExcludedInsertQuery($query)) {
                $this->debugLog('processQuery - This query has been skipped from inserting by using a custom filter: ' . $query);
                $this->logWarning(sprintf('The query has been skipped from inserting by using a custom filter: %s.', esc_html($query)));
                return false;
            }

            if ($this->subsiteManager->isTableFromDifferentSubsite($query)) {
                $this->subsiteManager->updateSubsiteId();
                throw new \Exception("", self::RETRY_EXCEPTION_CODE);
            }

 
            if (
                !$this->isSameSiteBackupRestore
                || (strpos($query, self::BINARY_FLAG) !== false)
                || (strpos($query, self::NULL_FLAG) !== false)
            ) {
                $this->searchReplaceInsertQuery($query);
            } else {
                $query = $this->maybeShorterTableNameForInsertQuery($query);
            }

            $hasFlushFailed = $this->utf8mb4Tables !== [] && $this->syncConnectionCharsetForQuery($query);

 
 
 
 
            $this->queryInserter->setCurrentLinePosition($this->getCurrentLine());

            try {
                $result = $this->queryInserter->processQuery($query);
            } catch (\Exception $e) {
 
                throw $e;
            }

            if ($result === null && $this->queryInserter->getLastError() !== false) {
                $this->logWarning($this->queryInserter->getLastError());
            }

            $isInsertQuery = true;
        } else {
            $isInsertQuery = false;

 
 
 
            $hasFlushFailed = $this->queryInserter->commit() === false;
            $this->restoreSiteConnectionCharacterSet();

            $this->replaceTableCollations($query);
            $this->queryCompatibility->removeDefiner($query);
            $this->queryCompatibility->removeSqlSecurity($query);
            $this->queryCompatibility->removeAlgorithm($query);

            $result = $this->exec($query);
        }

        $errorNo          = $this->client->errno();
        $errorMsg         = $this->client->error();
        $currentDbVersion = $this->database->getSqlVersion($compact = true);
        $backupDbVersion  = $this->backupDbVersion;

        if ($result === false) {
            $probedForReplay = false;







            switch ($errorNo) {
                case 1030:
                    $this->queryCompatibility->replaceTableEngineIfUnsupported($query);
                    $result = $this->exec($query);

                    if ($result) {
                        $this->logWarning('Engine changed to InnoDB, as it your MySQL server does not support MyISAM.');
                    }

                    break;
                case 1071:
                case 1709:
                    $this->queryCompatibility->replaceTableRowFormat($query);
                    $replaceUtf8Mb4 = ($errorNo === 1071 && version_compare($currentDbVersion, '5.7', '<'));
                    if ($replaceUtf8Mb4) {
                        $this->queryCompatibility->convertUtf8Mb4toUtf8($query);
                    }

                    $result = $this->exec($query);

                    if ($result) {
                        $this->logWarning('Row format changed to DYNAMIC, as it would exceed the maximum length according to your MySQL settings. To not see this message anymore, please upgrade your MySQL version or increase the row format.');
                    }

                    if ($replaceUtf8Mb4 && $result) {
                        $this->logWarning('Encoding changed to UTF8 from UTF8MB4, as your current MySQL version max key length support is 767 bytes');
                    }

                    break;
                case 1214:
                    $this->queryCompatibility->removeFullTextIndexes($query);
                    $result = $this->exec($query);

                    if ($result) {
                        $this->logWarning('FULLTEXT removed from query, as your current MySQL version does not support it. To not see this message anymore, please upgrade your MySQL version.');
                    }

                    break;
                case 1293:
                    if ($this->applyFilters(self::FILTER_ALLOW_LEGACY_TIMESTAMPS, false) !== true) {
                        break;
                    }

                    $columns = $this->queryCompatibility->removeAdditionalAutomaticTimestamps($query);
                    if (empty($columns)) {
                        break;
                    }

                    $result = $this->exec($query);
                    if ($result) {
                        $this->logWarning(sprintf(
                            'Legacy timestamp compatibility changed table "%s", columns: %s. Their automatic timestamp initialization and updates were removed; CURRENT_TIMESTAMP defaults became zero dates. Saved timestamp values are preserved. Future inserts and updates must supply these values explicitly. Upgrade the database server to restore the original table behavior.',
                            htmlspecialchars($this->extractTableNameFromQuery($query), ENT_QUOTES),
                            htmlspecialchars(implode(', ', $columns), ENT_QUOTES)
                        ), ['method' => __METHOD__]);
                    }

                    break;
                case 1226:




                    if (stripos($errorMsg, 'max_queries_per_hour') !== false) {
                        throw new \RuntimeException('Your server has reached the maximum allowed queries per hour set by your admin or hosting provider. Please increase MySQL max_queries_per_hour_limit. <a href="https://wp-staging.com/docs/mysql-database-error-codes/" target="_blank">Technical details</a>');
                    } elseif (stripos($errorMsg, 'max_updates_per_hour') !== false) {
                        throw new \RuntimeException('Your server has reached the maximum allowed updates per hour set by your admin or hosting provider. Please increase MySQL max_updates_per_hour. <a href="https://wp-staging.com/docs/mysql-database-error-codes/" target="_blank">Technical details</a>');
                    } elseif (stripos($errorMsg, 'max_connections_per_hour') !== false) {
                        throw new \RuntimeException('Your server has reached the maximum allowed connections per hour set by your admin or hosting provider. Please increase MySQL max_connections_per_hour. <a href="https://wp-staging.com/docs/mysql-database-error-codes/" target="_blank">Technical details</a>');
                    } elseif (stripos($errorMsg, 'max_user_connections') !== false) {
                        throw new \RuntimeException('Your server has reached the maximum allowed connections per hour set by your admin or hosting provider. Please increase MySQL max_user_connections. <a href="https://wp-staging.com/docs/mysql-database-error-codes/" target="_blank">Technical details</a>');
                    }

                    break;
                case 1118:
                    throw new \RuntimeException('Your server has reached the maximum row size of the table. Please refer to the documentation on how to fix it. <a href="https://wp-staging.com/docs/mysql-database-error-codes" target="_blank">Technical details</a>');
                case 1059:
                    $shortIdentifiers = $this->queryCompatibility->shortenKeyIdentifiers($query);
                    $result           = $this->exec($query);

                    if ($result) {
                        foreach ($shortIdentifiers as $shortIdentifier => $identifier) {
                            $this->logWarning(sprintf('Key identifier `%s` exceeds the characters limits, it is now shortened to `%s` to continue restoring.', $identifier, $shortIdentifier));
                        }
                    }

                    break;
                case 1064:
                    $tableName = $this->queryCompatibility->pageCompressionMySQL($query, $errorMsg);
                    if (!empty($tableName)) {
                        $result = $this->exec($query);
                    }

                    if (!empty($tableName) && $result) {
                        $this->logWarning(sprintf('PAGE_COMPRESSED removed from Table: %s, as it is not a supported syntax in MySQL.', $tableName));
                    }

                    break;
                case 1146:
                    $viewName = $this->extractViewNameFromQuery($query);
                    if ($viewName === '') {
                        break;
                    }

                    if ($this->tmpDatabasePrefix === self::TMP_DATABASE_PREFIX) {
                        $viewName = str_replace(self::TMP_DATABASE_PREFIX, $this->database->getPrefix(), $viewName);
                        $errorMsg = str_replace(self::TMP_DATABASE_PREFIX, $this->database->getPrefix(), $errorMsg);
                    }

                    $warning = 'The database view "%1$s" was skipped because it depends on a table or view that is not present. MySQL returned error %2$d: "%3$s". The remaining database statements will continue.';
                    if (__NAMESPACE__ !== 'WpstgRestorer') {
                        /* translators: 1: database view name, 2: MySQL error code, 3: MySQL error message. */
                        $warning = __('The database view "%1$s" was skipped because it depends on a table or view that is not present. MySQL returned error %2$d: "%3$s". The remaining database statements will continue.', 'wp-staging');
                    }

                    $this->logWarning(sprintf($warning, $viewName, $errorNo, $errorMsg), [
                        'method'     => __METHOD__,
                        'DbFileLine' => $this->getCurrentLine(),
                        'DbQuery'    => $query,
                    ]);
                    if (is_callable($this->skippedViewCallable)) {
                        call_user_func($this->skippedViewCallable, $viewName);
                    }

                    $result = true;

                    break;
                case 1050:
                    $probedForReplay = true;
                    $replayedTable   = $this->findReplayedEmptyTemporaryTable($query);
                    if ($replayedTable === '') {
                        break;
                    }

                    $result = true;
 
 
                    $this->logWarning(sprintf('Table %s was left behind by a restore that did not finish. It is empty, so the restore continues with it instead of creating it again.', htmlspecialchars($replayedTable, ENT_QUOTES)));

                    break;
                case 1813:
                    throw new \RuntimeException('Could not restore the database. MySQL returned the error code 1813, which is related to a tablespace error that WP STAGING can\'t handle. Please contact your hosting company.');
                case 1273:
                    $tableCollation = $this->queryCompatibility->replaceCollation($query, $errorMsg);
                    $result         = $this->exec($query);

                    if ($result) {
                        $this->logWarning(sprintf('"The collation of the table `%s` has been changed from `%s` to `%s`, as the collation `%s` is missing from current MySQL version. To prevent this warning in the future, please restore the backup on a database using the same MySQL version as the one used during the backup.', $tableCollation['tableName'], $tableCollation['collationBefore'], $tableCollation['collationAfter'], $tableCollation['collationBefore']));
                    }

                    break;
            }

            if ($result) {
                $this->publishCommittedPosition($isInsertQuery, $hasFlushFailed);
                return true;
            }

            if (defined('WPSTG_DEBUG') && WPSTG_DEBUG) {
                $this->logWarning(sprintf('Database Restorer - Failed Query: %s', substr($query, 0, 1000)));
                $this->debugLog(sprintf('Database Restorer Failed Query: %s', substr($query, 0, 1000)));
                if (isset($this->client->isSQLite) && $this->client->isSQLite) {
                    $this->debugLog($errorMsg);
                }
            }

 
 
            if (!$probedForReplay && $this->client->errno() !== 0) {
                $errorNo  = $this->client->errno();
                $errorMsg = $this->client->error();
            }

            $additionalInfo = '';
            if ($errorNo === 1293) {
                $additionalInfo = ' This database server supports only one automatic TIMESTAMP column per table. Ask your hosting provider to upgrade MySQL or MariaDB, then restore the backup again.';
            } elseif ($backupDbVersion !== $currentDbVersion) {
                $additionalInfo = sprintf(' Your current MySQL version is %s. If this issue persists, try using the same MySQL version used to create this Backup (%s).', $currentDbVersion, $backupDbVersion);
            }

            throw new \RuntimeException(sprintf('Could not restore query. MySQL has returned the error code %d, with message "%s".', $errorNo, $errorMsg) . $additionalInfo);
        }

        $this->publishCommittedPosition($isInsertQuery, $hasFlushFailed);

        return $result;
    }

    private function syncConnectionCharsetForQuery(string $query): bool
    {
        $needsUtf8mb4 = isset($this->utf8mb4Tables[$this->extractTableNameFromQuery($query)]);
        if ($needsUtf8mb4 === ($this->siteConnectionCharacterSet !== null)) {
            return false;
        }

        $hasFlushFailed = $this->queryInserter->commit() === false;
        if (!$needsUtf8mb4) {
            $this->restoreSiteConnectionCharacterSet();
            return $hasFlushFailed;
        }

        $result = $this->client->query('SELECT @@character_set_client, @@collation_connection');
        $row    = $result ? $this->client->fetchRow($result) : null;
        if (is_array($row) && count($row) === 2 && preg_match('/^[A-Za-z0-9_]+:[A-Za-z0-9_]+$/', $row[0] . ':' . $row[1]) === 1) {
            $this->siteConnectionCharacterSet = [(string)$row[0], (string)$row[1]];
            $this->exec("SET NAMES 'utf8mb4'");
        }

        return $hasFlushFailed;
    }

 
    public function restoreSiteConnectionCharacterSet()
    {
        if ($this->siteConnectionCharacterSet === null) {
            return;
        }

        list($charset, $collation)        = $this->siteConnectionCharacterSet;
        $this->siteConnectionCharacterSet = null;
        $this->exec("SET NAMES '$charset' COLLATE '$collation'");
    }
















    private function publishCommittedPosition(bool $isInsertQuery, bool $hasFlushFailed)
    {
 
 
        $hasFlushFailed = $hasFlushFailed || $this->queryInserter->hasFailedFlush();

        $committedPosition = $this->queryInserter->getCommittedLinePosition();
        if (!$isInsertQuery && !$hasFlushFailed) {
            $committedPosition = $this->getCurrentLine();
        }

        if ($committedPosition <= $this->databaseImporterDto->getCurrentIndex()) {
            return;
        }

        $this->databaseImporterDto->setCurrentIndex($committedPosition);
    }

    protected function maybeShorterTableNameForDropTableQuery(&$query)
    {
        if (strpos($query, "DROP TABLE IF EXISTS") !== 0) {
            return $query;
        }

        preg_match('#^DROP TABLE IF EXISTS `(.+?(?=`))`;$#', $query, $dropTableExploded);
        if (!isset($dropTableExploded[1])) {
            return $query;
        }

        $tableName = $dropTableExploded[1];
        if (strlen($tableName) > 64) {
            $tableName = $this->databaseImporterDto->addShortNameTable($tableName, $this->tmpDatabasePrefix);
        }

        return "DROP TABLE IF EXISTS `$tableName`;";
    }









    protected function findReplayedEmptyTemporaryTable(string $query): string
    {
        if (stripos($query, 'CREATE TABLE') !== 0) {
            return '';
        }

        $tableName = $this->extractTableNameFromQuery($query);
        if ($tableName === '' || strpos($tableName, $this->tmpDatabasePrefix) !== 0) {
            return '';
        }

        $rows = $this->client->query("SELECT 1 FROM `$tableName` LIMIT 1");
        if ($rows === false) {
            return '';
        }

        $isEmpty = $this->client->numRows($rows) === 0;
        $this->client->freeResult($rows);

        if (!$isEmpty) {
            return '';
        }

        if (!$this->hasSameSchemaAs($tableName, $query)) {
            return '';
        }

        return $tableName;
    }










    private function hasSameSchemaAs(string $tableName, string $query): bool
    {
        $result = $this->client->query("SHOW CREATE TABLE `$tableName`");
        if ($result === false) {
            return false;
        }

        $row = $this->client->fetchAssoc($result);
        $this->client->freeResult($result);

        if (empty($row['Create Table'])) {
            return false;
        }

        $existing = $row['Create Table'];
        $columns  = $this->columnsOf($existing);

        if ($columns === [] || $columns !== $this->columnsOf($query)) {
            return false;
        }

        return $this->engineOf($existing) === $this->engineOf($query);
    }














    private function columnsOf(string $createTableQuery): array
    {
        preg_match_all('#[(,]\s*`([^`]+)`\s+([a-zA-Z]+)#', $createTableQuery, $matches, PREG_SET_ORDER);

        $columns = [];
        foreach ($matches as $match) {
            $columns[] = $match[1] . ' ' . $this->canonicalType($match[2]);
        }

        return $columns;
    }








    private function canonicalType(string $type): string
    {
        $synonyms = [
            'bool'      => 'tinyint',
            'boolean'   => 'tinyint',
            'integer'   => 'int',
            'dec'       => 'decimal',
            'numeric'   => 'decimal',
            'fixed'     => 'decimal',
            'real'      => 'double',
            'character' => 'char',
        ];

        $type = strtolower($type);

        return isset($synonyms[$type]) ? $synonyms[$type] : $type;
    }








    private function engineOf(string $createTableQuery): string
    {
        if (!preg_match('#\sENGINE\s*=\s*([a-zA-Z0-9_]+)#i', $createTableQuery, $matches)) {
            return '';
        }

        return strtolower($matches[1]);
    }

    protected function maybeShorterTableNameForCreateTableQuery(&$query)
    {
        if (strpos($query, "CREATE TABLE") !== 0) {
            return $query;
        }

        preg_match('#^CREATE TABLE `(.+?(?=`))`#', $query, $createTableExploded);
        if (!isset($createTableExploded[1])) {
            return $query;
        }

        $tableName = $createTableExploded[1];
        if (strlen($tableName) > 64) {
            $shortName = $this->databaseImporterDto->getShortNameTable($tableName, $this->tmpDatabasePrefix);
            return str_replace($tableName, $shortName, $query);
        }

        return $query;
    }

    protected function maybeShorterTableNameForInsertQuery(&$query)
    {
        if (strpos($query, 'INSERT INTO') !== 0) {
            return $query;
        }

        preg_match('#^INSERT INTO `(.+?(?=`))`#', $query, $insertIntoExploded);
        if (!isset($insertIntoExploded[1])) {
            return $query;
        }

        $tableName = $insertIntoExploded[1];
        if (strlen($tableName) <= 64) {
            return $query;
        }

        $shortName = $this->databaseImporterDto->getShortNameTable($tableName, $this->tmpDatabasePrefix);
        $query     = 'INSERT INTO `' . $shortName . '`' . substr($query, strlen('INSERT INTO `' . $tableName . '`'));

        return $query;
    }

    protected function maybeFixReplaceTableConstraints(&$query)
    {
        if (strpos($query, "CREATE TABLE") !== 0) {
            return $query;
        }














        if (preg_match('@KEY\s+\`.*\`\s+?\(.*\)(,(\s+)?\`.*`\)\s+ON\s+(DELETE|UPDATE).*?)\)@i', $query, $matches)) {
 
 
            $query = str_replace($matches[1], '', $query);
        }






        $patterns = [







            '/\s+CONSTRAINT(.+)REFERENCES(.+)(\s+)?,/i',








            '/,(\s+)?(KEY(.+))?CONSTRAINT(.+)REFERENCES(.+)\`\)(\s+)?\)/i',
        ];

        $replace = ['', ')'];

        $query = preg_replace($patterns, $replace, $query);













        if ($this->isCorruptedCreateTableQuery($query)) {
            $query = $this->replaceLastMatch("`);", "`) );", $query);
        }

        return $query;
    }

    public function searchReplaceInsertQuery(&$query)
    {
        if (!$this->searchReplace) {
            throw new \RuntimeException('SearchReplace not set');
        }

 
        $querySize = strlen($query);
        if ($querySize > ini_get('pcre.backtrack_limit')) {
            $this->logSkippedSearchReplace($query, $querySize);
            return;
        }






        preg_match('#^INSERT INTO `(.+?(?=`))` VALUES (\(.+\));$#', $query, $insertIntoExploded);

        if (count($insertIntoExploded) !== 3) {
            $this->debugLog($query);
            throw new \OutOfBoundsException('Skipping insert query. The query was logged....');
        }

        $tableName = $insertIntoExploded[1];
        if (strlen($tableName) > 64) {
            $tableName = $this->databaseImporterDto->getShortNameTable($tableName, $this->tmpDatabasePrefix);
        }

        $values = $insertIntoExploded[2];






        preg_match_all("#'(?:[^'\\\]++|\\\.)*+'#s", $values, $valueMatches);

        if (count($valueMatches) !== 1) {
            throw new \RuntimeException('Value match in query does not match.');
        }

        $valueMatches = $valueMatches[0];
        unset($insertIntoExploded, $values);

        $query = "INSERT INTO `$tableName` VALUES (";

        foreach ($valueMatches as $position => $value) {
            if (empty($value) || $value === "''") {
                $query .= "'', ";
                continue;
            }

 
            if ($value === "'" . self::NULL_FLAG . "'") {
                $query .= "NULL, ";
                continue;
            }





            if ($this->smallerSearchLength > strlen($value) - 2) {
                $query .= "{$value}, ";
                continue;
            }











            $value = substr($value, 1, -1);

            if ($this->isExportedBinaryValue($value) && isset($this->binaryColumnPositionsOf($tableName)[$position])) {
                $query .= "UNHEX('" . substr($value, $this->binaryFlagLength) . "'), ";
                continue;
            }

 
            if ($this->isSameSiteBackupRestore || !$this->shouldSearchReplace($query)) {
                $query .= "'{$value}', ";
                continue;
            }

            if ($this->isSerialized($value)) {
                $value = $this->undoMySqlRealEscape($value);
                $value = $this->searchReplace->replaceExtended($value);
                $value = $this->mySqlRealEscape($value);
            } else {
                $value = $this->searchReplace->replaceExtended($value);
            }

            $query .= "'{$value}', ";
        }

        $query = rtrim($query, ', ');

        $query .= ');';
    }





    public function rememberBinaryColumnsOf(string $createTableQuery)
    {
        $positions = [];
        $position  = 0;
        foreach ($this->tableDefinitionsOf($createTableQuery) as list($definition, $definitionWithoutLiterals)) {
            if (strpos($definitionWithoutLiterals, '`') !== 0) {
                $positions = $this->isTableClause($definitionWithoutLiterals) ? $positions : [];
                break;
            }

            if (preg_match('#\bINVISIBLE\b#i', $definitionWithoutLiterals)) {
                continue;
            }

            if (
                preg_match('#^`(?:[^`]|``)*`\s+([a-zA-Z]+(?:\([^)]*\))?)#', $definitionWithoutLiterals, $type, PREG_OFFSET_CAPTURE)
                && $this->isBinaryColumnType(substr($definition, $type[1][1], strlen($type[1][0])))
            ) {
                $positions[$position] = true;
            }

            $position++;
        }

        $tableName = $this->extractTableNameFromQuery(preg_replace('#^CREATE TABLE\s+IF NOT EXISTS\s+#i', 'CREATE TABLE ', $createTableQuery));

        $this->binaryColumnPositionsByTable[$tableName] = $positions;
    }





    private function isTableClause(string $definition): bool
    {
        return preg_match('#^(?:PRIMARY|UNIQUE|KEY|INDEX|FULLTEXT|SPATIAL|CONSTRAINT|CHECK|FOREIGN|PERIOD)\b#i', $definition) === 1;
    }





    private function tableDefinitionsOf(string $createTableQuery): array
    {
        if (!preg_match('#^CREATE TABLE\s+(?:IF NOT EXISTS\s+)?(?:`(?:[^`]|``)+`|[a-zA-Z0-9_$]+)\s*\(#i', $createTableQuery, $tableHead)) {
            return [];
        }

        $definitions               = [];
        $definition                = '';
        $definitionWithoutLiterals = '';
        $depth                     = 0;
        $quote                     = '';
        $length                    = strlen($createTableQuery);
        for ($i = strlen($tableHead[0]); $i < $length; $i++) {
            $char = $createTableQuery[$i];

            if ($quote !== '') {
                $definition .= $char;
                if ($char === '\\' && $quote !== '`' && $i + 1 < $length) {
                    $definition                .= $createTableQuery[++$i];
                    $definitionWithoutLiterals .= '__';
                    continue;
                }

                $definitionWithoutLiterals .= $char === $quote ? $char : '_';
                $quote                      = $char === $quote ? '' : $quote;
                continue;
            }

            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')' && $depth === 0) {
                break;
            } elseif ($char === ')') {
                $depth--;
            } elseif ($char === ',' && $depth === 0) {
                $definitions[]             = [trim($definition), trim($definitionWithoutLiterals)];
                $definition                = '';
                $definitionWithoutLiterals = '';
                continue;
            }

            $definition                .= $char;
            $definitionWithoutLiterals .= $char;
        }

        $definitions[] = [trim($definition), trim($definitionWithoutLiterals)];

        return $definitions;
    }




    public function getBinaryColumnPositionsByTable(): array
    {
        return $this->binaryColumnPositionsByTable;
    }





    public function setBinaryColumnPositionsByTable(array $binaryColumnPositionsByTable)
    {
        $this->binaryColumnPositionsByTable = $binaryColumnPositionsByTable;
    }





    private function binaryColumnPositionsOf(string $tableName): array
    {
        if (isset($this->binaryColumnPositionsByTable[$tableName])) {
            return $this->binaryColumnPositionsByTable[$tableName];
        }

        $positions = $this->readBinaryColumnPositionsOf($tableName);
        if ($positions === null) {
            return [];
        }

        $this->binaryColumnPositionsByTable[$tableName] = $positions;

        return $positions;
    }





    private function readBinaryColumnPositionsOf(string $tableName)
    {
        try {
            $result = $this->client->query("SHOW COLUMNS FROM `$tableName`");
        } catch (\Exception $e) {
            return null;
        }

        if ($result === false) {
            return null;
        }

        $positions = [];
        $position  = 0;
        while ($column = $this->client->fetchAssoc($result)) {
            if (isset($column['Extra']) && stripos($column['Extra'], 'INVISIBLE') !== false) {
                continue;
            }

            if ($this->isBinaryColumnType($column['Type'])) {
                $positions[$position] = true;
            }

            $position++;
        }

        $this->client->freeResult($result);

        return $positions;
    }





    private function isBinaryColumnType(string $columnType): bool
    {
        $columnType = strtolower($columnType);

        return strpos($columnType, 'binary') !== false || strpos($columnType, 'blob') !== false;
    }





    private function isExportedBinaryValue(string $value): bool
    {
        if (strpos($value, self::BINARY_FLAG) !== 0) {
            return false;
        }

        $hexLength = strlen($value) - $this->binaryFlagLength;

        return $hexLength % 2 === 0 && strspn($value, '0123456789abcdefABCDEF', $this->binaryFlagLength) === $hexLength;
    }













    protected function undoMySqlRealEscape(&$query)
    {
        $replacementMap = [
            "\\0"  => "\0",
            "\\n"  => "\n",
            "\\r"  => "\r",
            "\\t"  => "\t",
            "\\Z"  => chr(26),
            "\\b"  => chr(8),
            '\"'   => '"',
            "\'"   => "'",
            '\\\\' => '\\',
        ];

        return strtr($query, $replacementMap);
    }












    protected function mySqlRealEscape(&$query)
    {
        $replacementMap = [
            "\0"    => "\\0",
            "\n"    => "\\n",
            "\r"    => "\\r",
            "\t"    => "\\t",
            chr(26) => "\\Z",
            chr(8)  => "\\b",
            '"'     => '\"',
            "'"     => "\'",
            '\\'    => '\\\\',
        ];

        return strtr($query, $replacementMap);
    }







    public function replacePrefixPlaceholders(string $query, string $temporaryPrefix, string $finalPrefix): string
    {
        $placeholders = ['{WPSTG_TMP_PREFIX}', '{WPSTG_FINAL_PREFIX}'];
        $prefixes     = [$temporaryPrefix, $finalPrefix];
        $valuesOffset = strpos($query, 'INSERT INTO') === 0 ? strpos($query, ' VALUES (') : false;
        if ($valuesOffset === false) {
            return str_replace($placeholders, $prefixes, $query);
        }

        $query = substr_replace($query, str_replace($placeholders, $prefixes, substr($query, 0, $valuesOffset)), 0, $valuesOffset);
        if (strpos($query, '{WPSTG_FINAL_PREFIX}') === false) {
            return $query;
        }

        $exporterPrefixedKeyPattern = "#(?<=[(,]')(?=[\w-]{0,255}+\{WPSTG_FINAL_PREFIX\})(?:[\w-]|\{WPSTG_FINAL_PREFIX\}){1,255}+(?='[,)])#";

        return preg_replace_callback($exporterPrefixedKeyPattern, function (array $exporterPrefixedKey) use ($finalPrefix) {
            return str_replace('{WPSTG_FINAL_PREFIX}', $finalPrefix, $exporterPrefixedKey[0]);
        }, $query);
    }

    protected function shouldSearchReplace($query)
    {
 
        if (empty($this->tablesExcludedFromSearchReplace)) {
            return true;
        }

        preg_match('#^INSERT INTO `(.+?(?=`))` VALUES#', $query, $insertIntoExploded);
        $tableName = $insertIntoExploded[0];

        return !in_array($tableName, $this->tablesExcludedFromSearchReplace);
    }

    private function findExecutableQuery()
    {
        while (!$this->file->eof()) {
            $line = $this->getLine();
            if ($this->isExecutableQuery($line)) {
                $this->currentQueryOffset = $this->currentLineStartOffset;
                return $line;
            }
        }

        return;
    }

    private function getLine()
    {
        if ($this->file->eof()) {
            return;
        }

        $line = $this->file->readAndMoveNext();

 
 
 
        $this->currentLineStartOffset = (int)$this->file->ftell() - strlen($line);
        $this->hasBufferedLine        = false;

        return trim($line);
    }











    public function isExecutableQuery($query = null)
    {
        if (!$query) {
            return false;
        }

 
        $first2Chars = substr($query, 0, 2);
        if ($first2Chars === '--' || strpos($query, '#') === 0) {
            return false;
        }

        if ($first2Chars === '/*') {
            return false;
        }

        if (stripos($query, 'start transaction;') === 0) {
            return false;
        }

        if (stripos($query, 'commit;') === 0) {
            return false;
        }

 
 
        if (substr($query, -1) !== ';') {
            $this->logWarning(
                'Skipping query because it does not end with a semi-colon.',
                [
                    'method'     => __METHOD__,
                    'DbFileLine' => is_object($this->file) ? $this->getCurrentLine() : 0,
                    'DbQuery'    => $query,
                ]
            );

            $this->debugLog($query);

            return false;
        }

        return true;
    }

    private function exec($query)
    {
        $result = $this->client->query($query);

        return $result !== false;
    }






    private function replaceTableCollations(string &$input)
    {
        static $search  = [];
        static $replace = [];

 
        if (!empty($search) && !empty($replace)) {
            $input = str_replace($search, $replace, $input);
            return;
        }

        if ($this->hasCapabilities('utf8mb4_520')) {
            $search  = ['utf8mb4_0900_ai_ci'];
            $replace = ['utf8mb4_unicode_520_ci'];
            $input   = str_replace($search, $replace, $input);
            return;
        }

        if (!$this->hasCapabilities('utf8mb4')) {
            $search  = ['utf8mb4_0900_ai_ci', 'utf8mb4_unicode_520_ci', 'utf8mb4'];
            $replace = ['utf8_unicode_ci', 'utf8_unicode_ci', 'utf8'];
        } else {
            $search  = ['utf8mb4_0900_ai_ci', 'utf8mb4_unicode_520_ci'];
            $replace = ['utf8mb4_unicode_ci', 'utf8mb4_unicode_ci'];
        }

        $input = str_replace($search, $replace, $input);
    }

















    private function isExcludedInsertQuery($query)
    {
        $excludedQueries = $this->applyFilters(self::FILTER_DATABASE_IMPORT_EXCLUDED_QUERIES, []);

        if (empty($excludedQueries)) {
            return false;
        }

        foreach ($excludedQueries as $excludedQuery) {
            if (strpos($query, $excludedQuery) === 0) {
                return true;
            }
        }

        return false;
    }









    private function replaceLastMatch(string $needle, string $replace, string $haystack): string
    {
        $result = $haystack;
        $pos    = strrpos($haystack, $needle);
        if ($pos !== false) {
            $result = substr_replace($haystack, $replace, $pos, strlen($needle));
        }

        return $result;
    }










    protected function isCorruptedCreateTableQuery(string $query): bool
    {
        if (strpos($query, "ENGINE") !== false) {
            return false;
        }

        if (strpos($query, "CHARSET") !== false) {
            return false;
        }

        if (strpos($query, "COLLATE") !== false) {
            return false;
        }

        return true;
    }






    protected function logWarning(string $message, array $data = [])
    {



        $callable = $this->warningLogCallable;

 
        if (__NAMESPACE__ === 'WpstgRestorer') {
 
            if (empty($data) || !is_callable($callable)) {
                return;
            }

            $message = array_merge([
                'method'  => '', 
                'message' => $message,
            ], $data);
        }

        $callable($message);
    }





    protected function logNotice(string $message)
    {
        $callable = $this->noticeLogCallable;
        if (!is_callable($callable)) {
            return;
        }

        $callable($message);
    }











    private function logSkippedSearchReplace(string $query, int $querySize)
    {
        $tableName     = $this->extractTableNameFromQuery($query);
        $humanSize     = size_format($querySize);
        $backtrackSize = size_format((int)ini_get('pcre.backtrack_limit'));

        if (strpos($query, self::BINARY_FLAG) !== false) {
            $this->logNotice(sprintf(
                'Skipped search & replace for a row in `%s` because it stores binary data (e.g. cache or serialized values), where search & replace does not apply. No action is required.',
                $tableName
            ));
            return;
        }

        $this->logWarning(sprintf(
            'Could not run search & replace on a large row in `%s` — its size (%s) exceeds PHP\'s pcre.backtrack_limit (%s). The row was copied unchanged; if it contains site URLs, increase pcre.backtrack_limit and re-run so they get updated.',
            $tableName,
            $humanSize,
            $backtrackSize
        ));
    }






    protected function isTableExcluded(string $query): bool
    {
        if (__NAMESPACE__ === 'WpstgRestorer') {
            return false;
        }

        $tableName = $this->extractTableNameFromQuery($query);
        if (empty($tableName)) {
            return false;
        }

        $excludedTables = $this->getExcludedTables();
        $baseTableName  = $tableName;
        if ($this->tmpDatabasePrefix && strpos($tableName, $this->tmpDatabasePrefix) === 0) {
            $baseTableName = substr($tableName, strlen($this->tmpDatabasePrefix));
        }

        return in_array($baseTableName, $excludedTables, true);
    }





    protected function getExcludedTables(): array
    {
        if (__NAMESPACE__ === 'WpstgRestorer') {
            return [];
        }

        if ($this->excludedTables === null) {
            $this->excludedTables = $this->applyFilters(RenameDatabaseTask::FILTER_EXCLUDE_TABLES_DURING_RESTORE, []);
        }

        return $this->excludedTables;
    }





    protected function extractTableNameFromQuery(string $query): string
    {
        return $this->extractIdentifierFromQuery($query, '(?:CREATE TABLE|INSERT INTO|DROP TABLE IF EXISTS)');
    }

    private function extractViewNameFromQuery(string $query): string
    {
        return $this->extractIdentifierFromQuery($query, 'CREATE\s+(?:OR\s+REPLACE\s+)?VIEW');
    }

    private function extractIdentifierFromQuery(string $query, string $statementPattern): string
    {
        if (!preg_match('#^' . $statementPattern . '\s+(?:`([^`]+)`|"([^"]+)"|([a-zA-Z0-9_]+))#i', $query, $matches)) {
            return '';
        }

        foreach ([$matches[1], $matches[2] ?? '', $matches[3] ?? ''] as $identifier) {
            if ($identifier !== '') {
                return $identifier;
            }
        }

        return '';
    }

    private function hasCapabilities(string $capabilities): bool
    {
        $serverVersion = $this->serverVersion();
        $serverInfo    = $this->serverInfo();

        if ($serverVersion === '5.5.5' && strpos($serverInfo, 'MariaDB') !== false && PHP_VERSION_ID < 80016) {
            $serverInfo    = preg_replace('@^5\.5\.5-(.*)@', '$1', $serverInfo);
            $serverVersion = preg_replace('@[^0-9.].*@', '', $serverInfo);
        }

        switch (strtolower($capabilities)) {
            case 'collation':
                return version_compare($serverVersion, '4.1', '>=');
            case 'set_charset':
                return version_compare($serverVersion, '5.0.7', '>=');
            case 'utf8mb4':
                if (version_compare($serverVersion, '5.5.3', '<')) {
                    return false;
                }

                $clienVersion = $this->clientInfo();
                if (false !== strpos($clienVersion, 'mysqlnd')) {
                    $clienVersion = preg_replace('@^\D+([\d.]+).*@', '$1', $clienVersion);
                    return version_compare($clienVersion, '5.0.9', '>=');
                } else {
                    return version_compare($clienVersion, '5.5.3', '>=');
                }
            case 'utf8mb4_520':
                return version_compare($serverVersion, '5.6', '>=');
        }

        return false;
    }

    private function clientInfo(): string
    {
        return !empty($this->client->getLink()->host_info) ? $this->client->getLink()->host_info : '';
    }

    private function serverInfo(): string
    {
        return !empty($this->client->getLink()->server_info) ? $this->client->getLink()->server_info : '';
    }

    private function serverVersion(): string
    {
        $serverInfo = $this->serverInfo();
        if (stripos($serverInfo, 'MariaDB') !== false && preg_match('@^([0-9\.]+)\-([0-9\.]+)\-MariaDB@i', $serverInfo, $match)) {
            return $match[2];
        }

        return preg_replace('@[^0-9\.].*@', '', $serverInfo);
    }
}
