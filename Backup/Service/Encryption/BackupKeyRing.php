<?php

namespace WPStaging\Backup\Service\Encryption;

use WPStaging\Backup\Entity\BackupMetadata;






class BackupKeyRing
{
 
    private $encryptionService;

 
    private $keys = [];

    public function __construct(BackupEncryptionService $encryptionService)
    {
        $this->encryptionService = $encryptionService;
    }






    public function addKeys(string $key, string $macKey)
    {
        if ($key === '' || $macKey === '') {
            return;
        }

        $this->keys[$key . $macKey] = [$key, $macKey];
    }






    public function deriveKeysForPassword(BackupMetadata $metadata, string $password)
    {
        $salt  = base64_decode((string)$metadata->getEncryptionSalt(), true);
        $token = (string)$metadata->getEncryptionVerificationToken();
        if ($password === '' || $salt === false || $salt === '' || $token === '') {
            return null;
        }

        $keys = $this->encryptionService->deriveKeys($password, $salt);

        return $this->encryptionService->verifyKey($keys[0], $token) ? $keys : null;
    }

    public function unlock(BackupMetadata $metadata, string $password): bool
    {
        $keys = $this->deriveKeysForPassword($metadata, $password);
        if ($keys === null) {
            return false;
        }

        $this->addKeys($keys[0], $keys[1]);

        return true;
    }





    public function findKeysForToken(string $verificationToken)
    {
        foreach ($this->keys as $keys) {
            if ($this->encryptionService->verifyKey($keys[0], $verificationToken)) {
                return $keys;
            }
        }

        return null;
    }
}
