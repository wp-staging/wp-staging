<?php

 
 
 

namespace WPStaging\Framework\Utils\Cache;

use WPStaging\Core\WPStaging;
use WPStaging\Framework\Filesystem\FileObject;
use WPStaging\Framework\Filesystem\SharedStorageLock;

class Cache extends AbstractCache
{
 
    const PHP_HEADER = "<?php exit(); ?>\n";

 
    const FILE_EXTENSION = 'cache.php';




    public function get($default = null)
    {
        if (!$this->isValid()) {
            return $default;
        }

        WPStaging::make(SharedStorageLock::class)->dropCachedCopyOfFile($this->filePath);
        $content = file_get_contents($this->filePath);
        if (strpos($content, self::PHP_HEADER) !== 0) {
            return $default;
        }

        $content = substr($content, strlen(self::PHP_HEADER));
        return json_decode(trim($content), true);
    }




    public function save($value, $pretty = false)
    {
        $file    = new FileObject($this->filePath, FileObject::MODE_WRITE);
        $written = false;
        if ($pretty) {
            $written = $file->fwriteSafe(self::PHP_HEADER . json_encode($value, JSON_PRETTY_PRINT));
        } else {
            $written = $file->fwriteSafe(self::PHP_HEADER . json_encode($value));
        }

        $file = null;

        return $written;
    }






    public function initWithPhpHeader()
    {
        if (is_file($this->filePath)) {
            return;
        }

        $handle = fopen($this->filePath, FileObject::MODE_APPEND);
        if ($handle === false) {
            return;
        }

        if (fstat($handle)['size'] === 0) {
            fwrite($handle, self::PHP_HEADER);
        }

        fclose($handle);
    }




    protected function getFileExtension(): string
    {
        return self::FILE_EXTENSION;
    }
}
