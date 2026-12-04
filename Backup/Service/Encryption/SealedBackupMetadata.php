<?php

namespace WPStaging\Backup\Service\Encryption;

use RuntimeException;
use WPStaging\Backup\Entity\BackupMetadata;





class SealedBackupMetadata
{
 
    private $encryptionService;

 
    private $keyRing;

    public function __construct(BackupEncryptionService $encryptionService, BackupKeyRing $keyRing)
    {
        $this->encryptionService = $encryptionService;
        $this->keyRing           = $keyRing;
    }







    public function encodeLine(BackupMetadata $metadata): string
    {
        $encodedMetadata = json_encode($metadata);
        if ($encodedMetadata === false) {
            throw new \UnexpectedValueException('Could not encode the new metadata of the backup.');
        }

        if (!$metadata->getIsEncrypted()) {
            return $encodedMetadata;
        }

        $keys = $this->keyRing->findKeysForToken((string)$metadata->getEncryptionVerificationToken());
        if ($keys === null) {
            throw new RuntimeException('The encryption keys of this backup are not available, so its metadata cannot be written.');
        }

        return $this->sealMetadataJson($encodedMetadata, $metadata->getSealedEnvelope(), $keys);
    }










    public function sealMetadataJson(string $metadataJson, array $envelope, array $keys): string
    {
        $envelope[BackupMetadata::SEALED_FORMAT_FIELD]   = BackupMetadata::SEALED_FORMAT;
        $envelope[BackupMetadata::SEALED_METADATA_FIELD] = $this->encryptionService->sealRecord($metadataJson, $keys[0], $keys[1], BackupEncryptionService::RECORD_LABEL_METADATA, 0);

        return (string)json_encode($envelope, JSON_UNESCAPED_SLASHES);
    }






    public function openLine(array $metadataLine)
    {
        $keys = $this->keyRing->findKeysForToken((string)($metadataLine['encryptionVerificationToken'] ?? ''));
        if ($keys === null) {
            return null;
        }

        $metadata = json_decode($this->encryptionService->openRecord((string)$metadataLine[BackupMetadata::SEALED_METADATA_FIELD], $keys[0], $keys[1], BackupEncryptionService::RECORD_LABEL_METADATA, 0), true);
        if (!is_array($metadata)) {
            throw new RuntimeException('The sealed metadata of this backup could not be read.');
        }

        return $metadata;
    }
}
