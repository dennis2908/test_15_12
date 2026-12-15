<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use RuntimeException;

final class PreviewTokenService
{
    public function __construct(
        private readonly string $secret,
        private readonly int $ttlSeconds = 3600,
    ) {
    }

    public function issueToken(string $filePath): string
    {
        $fileHash = $this->hashFile($filePath);
        $expiresAt = time() + $this->ttlSeconds;
        $payload = $fileHash . ':' . $expiresAt;
        $sig = hash_hmac('sha256', $payload, $this->secret);
        return base64_encode($payload . ':' . $sig);
    }

    public function verifyToken(string $token, string $filePath): bool
    {
        $decoded = base64_decode($token, true);
        if ($decoded === false) {
            return false;
        }
        $parts = explode(':', $decoded);
        if (count($parts) !== 3) {
            return false;
        }
        [$tokenHash, $expiresAtStr, $sig] = $parts;
        if (!ctype_digit($expiresAtStr) || (int) $expiresAtStr < time()) {
            return false;
        }

        $expectedPayload = $tokenHash . ':' . $expiresAtStr;
        $expectedSig = hash_hmac('sha256', $expectedPayload, $this->secret);
        if (!hash_equals($expectedSig, $sig)) {
            return false;
        }

        $actualFileHash = $this->hashFile($filePath);
        return hash_equals($tokenHash, $actualFileHash);
    }

    private function hashFile(string $filePath): string
    {
        $hash = @hash_file('sha256', $filePath);
        if ($hash === false) {
            throw new RuntimeException(sprintf('Unable to hash file: %s', $filePath));
        }
        return $hash;
    }
}
