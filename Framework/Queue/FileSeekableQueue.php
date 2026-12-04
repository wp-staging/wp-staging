<?php

namespace WPStaging\Framework\Queue;

use RuntimeException;
use WPStaging\Core\WPStaging;
use WPStaging\Core\Utils\Logger;
use WPStaging\Framework\Adapter\Directory;
use WPStaging\Framework\Filesystem\FileObject;
use WPStaging\Framework\Filesystem\Filesystem;
use WPStaging\Framework\Filesystem\SharedStorageLock;
use WPStaging\Framework\Utils\Cache\Cache;

use function WPStaging\functions\debug_log;




class FileSeekableQueue implements SeekableQueueInterface, \SeekableIterator
{
 
    const FILE_EXTENSION = 'cache.php';

 
    protected $taskName;

 
    protected $handle;

 
    protected $fileGenerator;

 
    protected $directory;

 
    protected $filesystem;

 
    protected $offsetBefore;

 
    protected $needsUnlock = false;

 
    protected $isWriteOnly;

 
    protected $queuePath;

    public function __construct(Directory $directory, Filesystem $filesystem)
    {
        $this->directory  = $directory;
        $this->filesystem = $filesystem;
    }

    public function __destruct()
    {
        $this->shutdown();
    }






    public function setup($taskName, $queueMode = SeekableQueueInterface::MODE_READ_WRITE)
    {
        $this->shutdown();
        $this->taskName = $taskName;

        $extension = self::FILE_EXTENSION;
        $path      = "{$this->directory->getCacheDirectory()}$taskName.$extension";

        $this->queuePath = $path;

        $this->filesystem->mkdir(dirname($path), true);

        $isNewQueue = $this->createQueue($path);

 
        if ($queueMode !== SeekableQueueInterface::MODE_WRITE && $queueMode !== SeekableQueueInterface::MODE_READ_WRITE) {
            throw new \BadMethodCallException();
        }

        WPStaging::make(SharedStorageLock::class)->dropCachedCopyOfFile($path);
        $this->handle       = new FileObject($path, $queueMode);
        $this->offsetBefore = null;
        $this->handle->setFlags(FileObject::DROP_NEW_LINE);
        $this->fileGenerator = $this->initializeGenerator();

        $this->isWriteOnly = $queueMode === SeekableQueueInterface::MODE_WRITE;

        if ($this->isWriteOnly) {
            $waitedTimes = 0;
            do {
                $wouldBlock = false;





                $locked = $this->handle->flock(LOCK_EX | LOCK_NB, $wouldBlock) || (bool)!$wouldBlock;

                if (!$locked) {
                    usleep(250000); 
                    $waitedTimes++;
                    if ($waitedTimes > 5) {
                        throw new \RuntimeException(sprintf(esc_html__('Could not acquire exclusive lock for writing to Queue file: %s.task', 'wp-staging'), $this->taskName));
                    }
                }
            } while (!$locked);

            $this->needsUnlock = true;
        }

 
        if ($isNewQueue) {
            $this->enqueue(Cache::PHP_HEADER);
        }
    }




    protected function initializeGenerator()
    {
        while ($this->handle->valid()) {
            $this->offsetBefore = $this->handle->ftell();
            yield $this->handle->readAndMoveNext();
        }
    }

    #[\ReturnTypeWillChange]
    public function current()
    {
        return $this->fileGenerator->current();
    }

    #[\ReturnTypeWillChange]
    public function next()
    {
        $this->fileGenerator->next();
    }

    #[\ReturnTypeWillChange]
    public function key()
    {
        return $this->fileGenerator->key();
    }

    #[\ReturnTypeWillChange]
    public function valid()
    {
        return $this->fileGenerator->valid();
    }

    #[\ReturnTypeWillChange]
    public function rewind()
    {
        $this->handle->fseek(0);
    }

    #[\ReturnTypeWillChange]
    public function seek($offset)
    {
        $this->handle->fseek($offset);
    }




    public function isFinished(): bool
    {
        return $this->handle->eof();
    }





    public function retry($dequeue = true)
    {
        $this->seek($this->offsetBefore);

        if ($dequeue) {
            return $this->dequeue();
        }
    }





    public function enqueue($data)
    {
        $trimmedData = trim($data);
 
        if ($this->isWriteOnly) {
            $this->handle->fwrite($trimmedData . PHP_EOL);

            return $this->handle->ftell();
        }

        $currentOffset = $this->handle->ftell();

        $this->handle->flock(LOCK_EX);
        $this->handle->fseek(0, SEEK_END);
        $this->handle->fwrite($trimmedData . PHP_EOL);
        $this->handle->flock(LOCK_UN);

        $offsetEndOfQueue = $this->handle->ftell();
        $this->handle->fseek($currentOffset);

        return $offsetEndOfQueue;
    }




    public function dequeue()
    {
        if ($this->isWriteOnly) {
            throw new \BadMethodCallException('Trying to read from read-only Queue');
        }

        $first = is_null($this->offsetBefore);

        if (!$first) {
            $this->next();
        }

        $current = $this->current();
        if ($current !== rtrim(Cache::PHP_HEADER)) {
            return $current;
        }

        $this->next();
        return $this->current();
    }





    public function enqueueMany(array $data = [])
    {
        foreach ($data as $item) {
            if (is_scalar($item)) {
                $this->enqueue((string)$item);
            }
        }

        return $this->handle->ftell();
    }




    public function reset()
    {
        $this->handle->ftruncate(0);
    }




    public function getOffset()
    {
        if (!isset($this->handle) || !$this->handle instanceof FileObject) {
            return false;
        }

        return $this->handle->ftell();
    }




    public function shutdown()
    {
        if ($this->needsUnlock && $this->handle instanceof FileObject) {
            $this->unlockObject();
        }

        $this->needsUnlock = false;
        $this->fileGenerator = null;
        $this->offsetBefore  = null;
        $this->handle        = null;
    }









    public function delete()
    {
        $queuePath = $this->queuePath;
        $this->shutdown();

        if ($queuePath === null) {
            return;
        }

        if (!file_exists($queuePath)) {
            $this->queuePath = null;
            return;
        }

        if ((!is_file($queuePath) && !is_link($queuePath)) || !$this->filesystem->delete($queuePath)) {
            throw new RuntimeException(sprintf('Could not delete Queue file: %s', $queuePath));
        }

        $this->queuePath = null;
    }




    protected function unlockObject()
    {
        try {
            $this->handle->flock(LOCK_UN);
        } catch (\Throwable $e) {
            $message = $e->getMessage();
            if ($message !== 'Object not initialized') {
                debug_log("Unable to unlock handle " . $this->taskName . '.task : ' . $message, Logger::TYPE_DEBUG);
            }
        }
    }






    protected function createQueue(string $path): bool
    {
        if (file_exists($path)) {
            return false;
        }

        if (!touch($path)) {
            debug_log("Check if there is enough free space and the file permissions are 644 or 755. Could not create file: $path");
            throw new RuntimeException(sprintf(esc_html__("Check if there is enough free space and the file permissions are 644 or 755. Could not create file: %s", 'wp-staging'), $path));
        }

        return true;
    }
}
