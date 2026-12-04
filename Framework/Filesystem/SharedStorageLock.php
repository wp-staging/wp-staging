<?php

namespace WPStaging\Framework\Filesystem;

use WPStaging\Framework\Adapter\Directory;

use function WPStaging\functions\debug_log;







class SharedStorageLock
{
 
    private $cachedCopyNotDroppedReported = false;

 
    private $directory;




    public function __construct(Directory $directory)
    {
        $this->directory = $directory;
    }











    public function dropCachedCopyOfFile(string $filePath): bool
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            return false;
        }

        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            return false;
        }

        if (!flock($handle, LOCK_SH | LOCK_NB)) {
            $this->reportCachedCopyNotDropped($filePath);
            fclose($handle);
            return false;
        }

        flock($handle, LOCK_UN);
        fclose($handle);
        clearstatcache(true, $filePath);

        return true;
    }








    private function reportCachedCopyNotDropped(string $filePath)
    {
        if ($this->cachedCopyNotDroppedReported) {
            return;
        }

        $this->cachedCopyNotDroppedReported = true;

        debug_log($this->directory->redactWorkingFileNames(
            'Could not lock a job working file to refresh it from storage, in ' . dirname($filePath)
        ));
    }
}
