<?php

namespace WPStaging\Backend\Modules\Jobs;

use Exception;
use RuntimeException;
use WPStaging\Core\WPStaging;
use WPStaging\Backend\Modules\Jobs\Cleaners\WpContentCleaner;
use WPStaging\Framework\Job\Exception\DiskNotWritableException;
use WPStaging\Core\Utils\Logger;
use WPStaging\Framework\Adapter\Directory;
use WPStaging\Framework\Exceptions\WPStagingException;
use WPStaging\Framework\Filesystem\Filesystem;
use WPStaging\Framework\Filesystem\SharedStorageLock;
use WPStaging\Framework\Filesystem\FilesystemExceptions;
use WPStaging\Framework\Filesystem\PathChecker;
use WPStaging\Framework\Filesystem\PathIdentifier;
use WPStaging\Framework\Filesystem\Permissions;
use WPStaging\Framework\Filesystem\WpUploadsFolderSymlinker;
use WPStaging\Framework\SiteInfo;
use WPStaging\Framework\Utils\Strings;
use WPStaging\Framework\Traits\EndOfLinePlaceholderTrait;
use WPStaging\Framework\Traits\WithUnfinishedCloneWpConfigGuard;
use WPStaging\Framework\Analytics\Actions\AnalyticsGenericEvent;






class Files extends JobExecutable
{
    use EndOfLinePlaceholderTrait;
    use WithUnfinishedCloneWpConfigGuard;

 
    protected $strUtil;




    protected $destination;




    private $indexReader;




    private $maxFilesPerRun;




    private $permissions;




    private $filesystem;

 
    private $pathAdapter;

 
    private $pathChecker;

 
    private $directory;




    private $rootPath;




    private $contentPath;




    private $siteInfo;





    public function initialize()
    {
        $this->permissions = new Permissions();

 
        $this->filesystem  = WPStaging::make(Filesystem::class);
 
        $this->directory   = WPStaging::make(Directory::class);
        $this->pathAdapter = WPStaging::make(PathIdentifier::class);
        $this->pathChecker = WPStaging::make(PathChecker::class);
        $this->siteInfo    = WPStaging::make(SiteInfo::class);
        $this->strUtil     = WPStaging::make(Strings::class);
        $this->rootPath    = rtrim($this->directory->getAbsPath(), '/');
        $this->contentPath = rtrim($this->directory->getWpContentDirectory(), '/');
        $this->destination = $this->filesystem->normalizePath($this->options->destinationDir);

        $filePath = $this->getFilesIndexCacheFilePath();

        WPStaging::make(SharedStorageLock::class)->dropCachedCopyOfFile($filePath);
        if (is_file($filePath)) {
            $this->indexReader = new FilesIndexReader($filePath, $this->options->fileOffset ?? 0);
        } elseif ($this->options->totalFiles !== 0) {
            $this->returnException(sprintf('Fatal Error: Files - File: %s is missing! Either the file was deleted after directory scanning or there is a permission issue with the file system.', $filePath));
        }

        $logStep = 0;
        if ($this->isUpdateOrResetJob()) {
            $logStep = 1;
        }

 
        if ($this->options->currentStep === $logStep) {
            $this->log("Copying files...");
        }

        $this->settings->batchSize = $this->settings->batchSize * 1000000;
        $this->maxFilesPerRun      = $this->settings->fileLimit;
    }







    protected function prepareResponse($status = false, $incrementCurrentStep = true)
    {
        parent::prepareResponse($status, $incrementCurrentStep);

        $this->response['filesTotal']  = (int)$this->options->totalFiles;
        $this->response['filesCopied'] = (int)$this->options->copiedFiles;
        $this->response['copiedBytes'] = (int)($this->options->copiedFileSize ?? 0);

        return $this->response;
    }





    protected function calculateTotalSteps()
    {
        $this->options->totalSteps = ceil($this->options->totalFiles / $this->maxFilesPerRun);
 
 
        if ($this->isUpdateOrResetJob()) {
            $this->options->totalSteps++;
        }

 
 
        if ($this->options->totalSteps == 0) {
            $this->options->totalSteps = 1;
        }
    }







    protected function execute()
    {
 
        if ($this->isFinished()) {
            $this->confirmArrivedFiles();
            $this->symlinkUploadFolder();
            $this->log("Copying files finished");
            $this->prepareResponse(true, false);
            return false;
        }

 
        if (!$this->cleanStagingDirectory()) {
            $this->prepareResponse(false, false);
            return false;
        }

 
        if (!$this->cleanWpContent()) {
            $this->prepareResponse(false, false);
            return false;
        }

 
        if (!$this->getFilesAndCopy()) {
            $this->prepareResponse(false, false);
            return false;
        }

 
        $this->prepareResponse();

 
        return true;
    }







    private function cleanStagingDirectory()
    {
        if ($this->options->mainJob !== Job::RESET) {
            return true;
        }

        if ($this->options->currentStep !== 0) {
            return true;
        }

        if (rtrim($this->destination, '/') === rtrim(get_home_path(), '/')) {
            $this->returnException('Can not delete directory: ' . $this->destination . '. This seems to be the root directory. Exclude this directory from deleting and try again.');
            throw new \Exception('Can not delete directory: ' . $this->destination . ' This seems to be the root directory. Exclude this directory from deleting and try again.');
        }

 
        if (empty($this->destination) || !is_dir($this->destination)) {
            $this->log(sprintf(__('Fail! Destination is not a directory! %s', 'wp-staging'), $this->destination));
            return true;
        }

        if (!isset($this->options->filesResettingStatus)) {
            $this->options->filesResettingStatus = 'pending';
            $this->saveOptions();
        }

        if ($this->options->filesResettingStatus === 'finished') {
            return true;
        }

        if ($this->options->filesResettingStatus === 'pending') {
            $this->log(sprintf(__('Files: Resetting staging site: %s.', 'wp-staging'), $this->destination));
            $this->options->filesResettingStatus = 'processing';
            $this->saveOptions();
        }

        $fs = new Filesystem();
        $fs->setShouldStop([$this, 'isOverThreshold'])
            ->shouldPermissionExceptionsBypass(true)
            ->setRecursive(true);
        try {
            if (!$this->deleteStagingSiteFilesWithWpConfigLast($fs, $this->destination, false)) {
                foreach ($fs->getLogs() as $log) {
                    $this->log($log, Logger::TYPE_WARNING);
                }

                return false;
            }
        } catch (RuntimeException $ex) {
            $this->log($ex->getMessage(), Logger::TYPE_WARNING);
        }

        foreach ($fs->getLogs() as $log) {
            $this->log($log, Logger::TYPE_WARNING);
        }

        $this->options->filesResettingStatus = 'finished';
        $this->saveOptions();

        $this->prepareResponse();
        return true;
    }






    private function cleanWpContent()
    {
        if ($this->options->mainJob !== Job::UPDATE) {
            return true;
        }

        if ($this->options->currentStep !== 0) {
            return true;
        }

 
        $contentCleaner = new WpContentCleaner($this);

        $result = $contentCleaner->tryCleanWpContent($this->destination);
        foreach ($contentCleaner->getLogs() as $log) {
            if ($log['type'] === Logger::TYPE_ERROR) {
                $this->log($log['msg'], $log['type']);
                $this->returnException($log['msg']);
            } else {
                $this->debugLog($log['msg'], $log['type']);
            }
        }

        if (!$result) {
            return false;
        }

        return true;
    }






    private function getFilesAndCopy()
    {
        if ($this->options->currentStep === 0 && ($this->isUpdateOrResetJob())) {
            return true;
        }

 
        if ($this->isOverThreshold()) {
 
            $this->prepareResponse(false, false);
            $this->saveOptions();
            return false;
        }

        if ($this->indexReader === null) {
            $this->options->isIndexFinished = true;
            return true;
        }

        $this->guardStagingSiteRootBeforeFilesArrive();

        if (empty($this->options->copiedFiles)) {
            $this->options->copiedFileSize = 0;
        }

        for ($i = 0; $i < $this->maxFilesPerRun; $i++) {
            $file = $this->indexReader->readNext();

            if ($file === null) {
                $this->options->isIndexFinished = true;
                break;
            }

            $this->options->copiedFiles++;
            $this->copyFile($this->replacePlaceholdersWithEOLs($file));
        }

        $this->options->fileOffset = $this->indexReader->getCursor();

        $totalFiles = $this->options->copiedFiles;
 
        if ($this->options->copiedFiles % 50 == 0) {
            $this->log("Total {$totalFiles} files processed");
        }

        return true;
    }





    private function symlinkUploadFolder()
    {
 
        if ($this->options->mainJob === Job::UPDATE) {
            return true;
        }

        if (!$this->options->uploadsSymlinked) {
            $this->log(__("Skipped symlinking WP Uploads Folder", 'wp-staging'));
            return true;
        }

        $symlinker = WPStaging::make(WpUploadsFolderSymlinker::class);
        $symlinker->setStagingPath($this->options->destinationDir);
        if ($symlinker->trySymlink()) {
            $this->log(__("Uploads Folder symlinked with the production site", 'wp-staging'));
            return true;
        }

        $this->returnException($symlinker->getError());
        return false;
    }





    private function isFinished()
    {
        return !$this->isRunning() || !empty($this->options->isIndexFinished) || ((int)$this->options->totalFiles === 0 && !$this->indexListsAnyFile());
    }





    private function indexListsAnyFile(): bool
    {
        return $this->indexReader !== null && (new FilesIndexReader($this->getFilesIndexCacheFilePath()))->readNext() !== null;
    }





    private function confirmArrivedFiles()
    {
        if ($this->options->copiedFiles < $this->options->totalFiles) {
            $this->stopForShortCopy(sprintf('Fatal Error: Files - The file list holds fewer files than the %d the scan counted, so the staging site would miss files. Please start again.', $this->options->totalFiles));
        }

        if (!empty($this->options->failedFiles)) {
            $this->stopForShortCopy(sprintf('Fatal Error: Files - %d of %d files did not arrive at the staging site. Please start again.', $this->options->failedFiles, $this->options->copiedFiles));
        }
    }





    private function stopForShortCopy(string $message)
    {
        $this->log($message, Logger::TYPE_ERROR);
        AnalyticsGenericEvent::logEvent('clone_files_short', 'staging', [
            'expected' => (int)$this->options->totalFiles,
            'read'     => (int)$this->options->copiedFiles,
            'failed'   => (int)($this->options->failedFiles ?? 0),
        ]);
        $this->returnException($message);
    }




    private function countFailedFile(): bool
    {
        $this->options->failedFiles = ($this->options->failedFiles ?? 0) + 1;
        return false;
    }





    private function copyFile($file)
    {
        $basePath  = $this->rootPath;
        $isContent = false;
        if ($this->pathAdapter->getIdentifierFromPath($file) === PathIdentifier::IDENTIFIER_WP_CONTENT) {
            $basePath  = $this->contentPath;
            $isContent = true;
        }

        $filePath  = $this->pathAdapter->transformIdentifiableToPath($file);
        $file      = $this->filesystem->maybeNormalizePath($filePath);
        $directory = dirname($file);

 
        if ($this->isDirectoryExcluded($directory)) {
            $this->debugLog("Skipping directory by rule: {$file}", Logger::TYPE_INFO);
            return false;
        }

 
        if ($this->isFileExcluded($file)) {
            $this->debugLog("Skipping file by rule: {$file}", Logger::TYPE_INFO);
            return false;
        }

 
        if ($this->isFileExcludedFullPath($file)) {
            $this->options->tmpExcludedFilesFullPath[] = $file;
            $this->debugLog("Skipping file by rule: {$file}", Logger::TYPE_INFO);
            return false;
        }

 
        if (!is_file($file) && !is_dir($file)) {
            $this->log("File doesn't exist {$file}", Logger::TYPE_WARNING);
            return true;
        }

 
        if (!$this->filesystem->isReadableFile($file)) {
            $this->log("Can't read file {$file}", Logger::TYPE_WARNING);
            return $this->countFailedFile();
        }

 
        $fileSize = filesize($file);

 
        if ($fileSize >= $this->settings->maxFileSize * 1000000) {
            $this->log("Skipping big file: {$file}", Logger::TYPE_INFO);
            return false;
        }

 
        if (($destination = $this->getDestination($file, $basePath, $isContent)) === false) {
            $this->log("Can't get the destination of {$file}", Logger::TYPE_WARNING);
            return $this->countFailedFile();
        }

        if ($file === $destination) {
            $this->log("Skipping file copying: Destination same as source: {$destination}", Logger::TYPE_INFO);
            return false;
        }

 
        if ($fileSize >= $this->settings->batchSize && !$this->isStagingSiteRootWpConfig($destination)) {
            return $this->countCopiedBytes($this->copyBig($file, $destination, $this->settings->batchSize), $fileSize) || $this->countFailedFile();
        }

 
        try {
            if (is_dir($file)) {
                $this->filesystem->copy($file, $destination);
 
                @chmod($destination, $this->permissions->getDirectoryOctal());
            } else {
                $this->copyFileGuardingStagingSiteRootWpConfig($file, $destination);
 
                @chmod($destination, $this->permissions->getFilePermission($destination));
            }
        } catch (RuntimeException $ex) {
            $this->log('Files: ' . $ex->getMessage(), Logger::TYPE_ERROR);
            return $this->countFailedFile();
        }

        if (!file_exists($destination) || is_dir($file) !== is_dir($destination)) {
            return $this->countFailedFile();
        }

        $this->setDirPermissions($destination);

        return $this->countCopiedBytes(true, is_dir($file) ? 0 : $fileSize);
    }

    private function countCopiedBytes(bool $isCopied, int $fileSize): bool
    {
        if ($isCopied) {
            $this->options->copiedFileSize = (int)($this->options->copiedFileSize ?? 0) + $fileSize;
        }

        return $isCopied;
    }





    private function isStagingSiteRootWpConfig(string $destination): bool
    {
        return strcasecmp($destination, $this->filesystem->normalizePath(trailingslashit($this->destination) . 'wp-config.php')) === 0;
    }







    private function copyFileGuardingStagingSiteRootWpConfig(string $file, string $destination)
    {
        if (!$this->isStagingSiteRootWpConfig($destination)) {
            $this->filesystem->copyFile($file, $destination);
            return;
        }

        if ($this->copyWpConfigWithUnfinishedCloneGuard($this->filesystem, $file, $destination)) {
            return;
        }

        $message = "Refused to copy a wp-config.php that cannot be guarded against an unfinished clone: {$file} -> {$destination}";
        $this->returnException($message);

        throw new WPStagingException($message);
    }





    private function guardStagingSiteRootBeforeFilesArrive()
    {
        if ($this->options->mainJob === Job::UPDATE) {
            return;
        }

        if ($this->createGuardOnlyWpConfigWhenMissing($this->filesystem, $this->destination)) {
            return;
        }

        $message = "Cannot copy files into a staging site whose wp-config.php cannot be guarded: {$this->destination}";
        $this->returnException($message);

        throw new WPStagingException($message);
    }









    private function setDirPermissions($file)
    {
        $dir = dirname($file);
        if (is_dir($dir)) {
            @chmod($dir, $this->permissions->getDirectoryOctal());
        }

        return false;
    }









    protected function getDestination($file, $basePath, $isContent = false)
    {
        $file            = $this->filesystem->normalizePath($file);
        $relativePath    = $this->strUtil->replaceStartWith($basePath, '', $file);
        $destinationPath = $this->destination . $relativePath;

        if ($isContent && $this->shouldUseDefaultWpContentPath()) {
            $destinationPath = $this->destination . 'wp-content/' . $relativePath;
        } elseif ($isContent) {
            $absPath         = $this->filesystem->normalizePath(ABSPATH);
            $destinationPath = $this->strUtil->replaceStartWith($absPath, $this->destination, $file);
        }

        $destinationDirectory = dirname($destinationPath);

        $isDirectoryNotCreated = !is_dir($destinationDirectory) && !$this->filesystem->mkdir($destinationDirectory) && !is_dir($destinationDirectory);
        if ($isDirectoryNotCreated) {
            $this->log("Files: Can not create directory {$destinationDirectory}." . $this->filesystem->getLogs()[0], Logger::TYPE_ERROR);
            return false;
        }

        return $this->filesystem->normalizePath($destinationPath);
    }




    protected function shouldUseDefaultWpContentPath(): bool
    {
 
        return $this->siteInfo->isWpContentOutsideAbspath();
    }








    private function copyBig($src, $dst, $bufferSize)
    {
        $src  = fopen($src, 'rb');
        $dest = fopen($dst, 'wb');

        if (!$src || !$dest) {
            return false;
        }

 
        while (!feof($src)) {
            if (fwrite($dest, fread($src, $bufferSize)) === false) {
                $error = true;
            }
        }
 
        if (isset($error) && ($error === true)) {
            while (!feof($src)) {
                if (stream_copy_to_stream($src, $dest, 1024) === false) {
                    $this->log("Can not copy file; {$src} -> {$dest}");
                    fclose($src);
                    fclose($dest);
                    return false;
                }
            }
        }

 
        fclose($src);
        fclose($dest);
        return true;
    }







    private function isFileExcluded($file)
    {
        $excludedFiles = (array)$this->options->excludedFiles;

 
 
        if ($this->isIdenticalHostname() === false && $this->options->mainJob !== Job::UPDATE) {
            $excludedFiles = \array_diff(
                $excludedFiles,
                ["web.config", ".htaccess"]
            );
        }

        $isExcluded = $this->filesystem->isFilenameExcluded($file, $excludedFiles, true);
        if ($isExcluded !== false) {
            $this->options->tmpExcludedFilesFullPath[] = $isExcluded;
            return true;
        }

 
 
        if (
            isset($this->options->mainJob) && $this->options->mainJob === Job::UPDATE
            && stripos(strrev($file), strrev("wp-config.php")) === 0
        ) {
            return true;
        }

        return false;
    }






    private function isIdenticalHostname()
    {
 
        $siteurl            = get_site_url();
        $url                = parse_url($siteurl);
        $productionHostname = $url['host'];

 
        $cloneUrl       = empty($this->options->cloneHostname) ? $url : parse_url($this->options->cloneHostname);
        $targetHostname = $cloneUrl['host'];

 
 
        if (wpstg_starts_with($productionHostname, $targetHostname)) {
            return true;
        }

        return false;
    }







    private function isFileExcludedFullPath($file)
    {
 
        foreach ($this->options->excludedFilesFullPath as $excludedFile) {
 
            try {
                $excludedFileFullPath = $this->pathAdapter->transformIdentifiableToPath($excludedFile);
            } catch (Exception $ex) {
                $excludedFileFullPath = $excludedFile;
            }

            if ($file === $excludedFileFullPath) {
                return true;
            }
        }

        return false;
    }










    private function sanitizeDirectorySeparator($path)
    {
        return preg_replace('/[\\\\]+/', '/', $path);
    }








    private function isDirectoryExcluded($directory)
    {
        $abspath   = $this->sanitizeDirectorySeparator(ABSPATH);
        $directory = $this->sanitizeDirectorySeparator($directory);

        if ($abspath === $directory . '/') {
            return false;
        }

 
        if (strpos($directory, 'wp-staging') !== false || strpos($directory, 'wp-staging-pro') !== false) {
            return false;
        }

        if ($this->isExtraDirectory($directory)) {
            return false;
        }

        return $this->pathChecker->isPathInPathsList($directory, $this->options->excludedDirectories, false);
    }






    private function isExtraDirectory($directory)
    {
        $directory = $this->sanitizeDirectorySeparator($directory);

        foreach ($this->options->extraDirectories as $extraDirectory) {
            $extraDirectory = trim($extraDirectory);

            if (empty($extraDirectory)) {
                continue;
            }

            if (strpos($directory, $this->sanitizeDirectorySeparator($extraDirectory)) === 0) {
                return true;
            }
        }

        return false;
    }
}
