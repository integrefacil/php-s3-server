<?php
declare(strict_types=1);

namespace S3Gateway\S3;

use S3Gateway\Exception\S3Exception;

/**
 * Validação do header Content-MD5 (base64 do MD5 binário do corpo).
 *
 * O ETag de um objeto/parte já é o MD5 do conteúdo; a validação reaproveita
 * esse digest para não ler o corpo uma segunda vez.
 */
final class ContentMd5
{
    public static function verify(?string $header, string $actualMd5Hex): void
    {
        if ($header === null) {
            return;
        }

        $encoded = trim($header);
        $decoded = base64_decode($encoded, true);

        // Um Content-MD5 vazio ou que não decodifica para 16 bytes é inválido
        // (diferente de ausente), como no S3 real.
        if ($decoded === false || strlen($decoded) !== 16) {
            throw S3Exception::invalidDigest();
        }

        if (!hash_equals(bin2hex($decoded), strtolower($actualMd5Hex))) {
            throw S3Exception::badDigest();
        }
    }
}
