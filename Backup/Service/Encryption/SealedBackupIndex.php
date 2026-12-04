<?php

namespace WPStaging\Backup\Service\Encryption;

use RuntimeException;
use WPStaging\Backup\Entity\BackupMetadata;
use WPStaging\Framework\Adapter\Directory;
use WPStaging\Framework\Filesystem\FileObject;





class SealedBackupIndex
{
 
    const LINE_PREFIX = 'wpstgsi1';

 
    private $encryptionService;

 
    private $keyRing;

 
    private $directory;

    public function __construct(BackupEncryptionService $encryptionService, BackupKeyRing $keyRing, Directory $directory)
    {
        $this->encryptionService = $encryptionService;
        $this->keyRing           = $keyRing;
        $this->directory         = $directory;
    }











    public function sealIndexFile(string $indexPath, string $key, string $macKey)
    {
        $plainIndex = fopen($indexPath, 'rb');
        if ($plainIndex === false) {
            throw new RuntimeException('Could not open the files index of the backup to seal it.');
        }

        $isSealed = fread($plainIndex, strlen(self::LINE_PREFIX)) === self::LINE_PREFIX;
        if ($isSealed) {
            fclose($plainIndex);
            return;
        }

        rewind($plainIndex);
        $sealedPath  = $indexPath . '.sealed';
        $sealedIndex = fopen($sealedPath, 'wb');
        if ($sealedIndex === false) {
            fclose($plainIndex);
            throw new RuntimeException('Could not create the sealed files index of the backup.');
        }

        $this->sealIndexStream($plainIndex, $sealedIndex, $key, $macKey);
        fclose($plainIndex);
        fclose($sealedIndex);
        if (!rename($sealedPath, $indexPath)) {
            throw new RuntimeException('Could not replace the files index of the backup with its sealed lines.');
        }
    }








    public function sealIndexStream($plainIndex, $sealedIndex, string $key, string $macKey)
    {
        $chunkCount = max(1, (int)ceil((fstat($plainIndex)['size'] - ftell($plainIndex)) / BackupEncryptionService::CHUNK_SIZE));
        for ($ordinal = 0; $ordinal < $chunkCount; $ordinal++) {
            $label = $ordinal === $chunkCount - 1 ? BackupEncryptionService::RECORD_LABEL_INDEX_END : BackupEncryptionService::RECORD_LABEL_INDEX;
            $this->writeIndex($sealedIndex, self::LINE_PREFIX . $this->encryptionService->sealRecord((string)fread($plainIndex, BackupEncryptionService::CHUNK_SIZE), $key, $macKey, $label, $ordinal) . "\n");
        }
    }










    public function openIndexToTemporaryFile(string $backupFilePath, BackupMetadata $metadata, string $directory = ''): string
    {
        $keys = $this->keyRing->findKeysForToken((string)$metadata->getEncryptionVerificationToken());
        if ($keys === null) {
            throw new RuntimeException('This backup is encrypted. Enter its password to read its contents.');
        }

        clearstatcache();
        $directory      = $directory === '' ? $this->directory->getTmpDirectory() : $directory;
        $plainIndexPath = trailingslashit($directory) . 'sealed-index-' . md5($backupFilePath . '|' . filemtime($backupFilePath) . '|' . filesize($backupFilePath)) . '.tmp';
        if (file_exists($plainIndexPath)) {
            return $plainIndexPath;
        }

        wp_mkdir_p($directory);
        $this->writePlainIndex(new FileObject($backupFilePath), (int)$metadata->getHeaderStart(), (int)$metadata->getHeaderEnd(), $plainIndexPath . '.part', $keys[0], $keys[1]);
        if (!rename($plainIndexPath . '.part', $plainIndexPath)) {
            throw new RuntimeException('Could not write the files index of the backup to the temporary folder.');
        }

        return $plainIndexPath;
    }











    public function writePlainIndex(FileObject $backupFile, int $indexStart, int $indexEnd, string $plainIndexPath, string $key, string $macKey)
    {
        $plainIndex = fopen($plainIndexPath, 'wb');
        if ($plainIndex === false) {
            throw new RuntimeException('Could not write the files index of the backup to the temporary folder.');
        }

        try {
            $ordinal       = 0;
            $pendingRecord = null;
            $backupFile->fseek($indexStart);
            while ($backupFile->valid() && $backupFile->ftell() < $indexEnd) {
                $record = $this->readSealedIndexLine($backupFile);
                if ($record === null) {
                    continue;
                }

                if ($pendingRecord !== null) {
                    $this->writeIndex($plainIndex, $this->encryptionService->openRecord($pendingRecord, $key, $macKey, BackupEncryptionService::RECORD_LABEL_INDEX, $ordinal++));
                }

                $pendingRecord = $record;
            }

            if ($pendingRecord === null) {
                throw new RuntimeException('The files index of this encrypted backup is missing.');
            }

            $this->writeIndex($plainIndex, $this->encryptionService->openRecord($pendingRecord, $key, $macKey, BackupEncryptionService::RECORD_LABEL_INDEX_END, $ordinal));
            fclose($plainIndex);
        } catch (RuntimeException $exception) {
            fclose($plainIndex);
            unlink($plainIndexPath);
            throw $exception;
        }
    }









    private function writeIndex($index, string $data)
    {
        if (fwrite($index, $data) !== strlen($data)) {
            throw new RuntimeException('Could not write the files index of the backup. Check the free disk space.');
        }
    }






    private function readSealedIndexLine(FileObject $backupFile)
    {
        $line = rtrim($backupFile->readAndMoveNext(), "\r\n");
        if ($line === '') {
            return null;
        }

        if (strpos($line, self::LINE_PREFIX) !== 0) {
            throw new RuntimeException('The files index of this encrypted backup is damaged.');
        }

        return substr($line, strlen(self::LINE_PREFIX));
    }
}
