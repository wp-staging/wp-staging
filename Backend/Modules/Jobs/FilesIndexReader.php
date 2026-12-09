<?php

namespace WPStaging\Backend\Modules\Jobs;

use RuntimeException;
use WPStaging\Core\WPStaging;
use WPStaging\Framework\Filesystem\Filesystem;
use WPStaging\Framework\Utils\Cache\Cache;




class FilesIndexReader
{
 
    private $handle;






    public function __construct(string $filePath, int $offset = 0)
    {
        $handle = WPStaging::make(Filesystem::class)->isReadableFile($filePath) ? fopen($filePath, 'rb') : false;
        if ($handle === false) {
            throw new RuntimeException(sprintf('Cannot open files index cache file for reading: %s', $filePath));
        }

        $this->handle = $handle;
        fseek($this->handle, $offset);
    }




    public function readNext()
    {
        while (($line = fgets($this->handle)) !== false) {
            $line = trim($line);
            if ($line !== '' && $line !== trim(Cache::PHP_HEADER)) {
                return $line;
            }
        }

        return null;
    }




    public function getCursor(): int
    {
        return (int)ftell($this->handle);
    }
}
