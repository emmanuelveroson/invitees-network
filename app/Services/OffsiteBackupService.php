<?php
declare(strict_types=1);

namespace DiMaria\Services;

use RuntimeException;

/** Push a local backup file to FTP or S3-compatible storage. */
final class OffsiteBackupService
{
    public function enabled(): bool
    {
        $mode = strtolower(trim((string) env('BACKUP_OFFSITE', '')));
        return in_array($mode, ['ftp', 's3', 's3compat'], true);
    }

    /**
     * @return array{ok:bool,mode:?string,message:string,remote?:string}
     */
    public function sync(string $localPath): array
    {
        if (!is_file($localPath)) {
            throw new RuntimeException('Backup file missing for off-site sync.');
        }
        if (!$this->enabled()) {
            return ['ok' => false, 'mode' => null, 'message' => 'Off-site backup not configured'];
        }
        $mode = strtolower(trim((string) env('BACKUP_OFFSITE', '')));
        return match ($mode) {
            'ftp' => $this->syncFtp($localPath),
            's3', 's3compat' => $this->syncS3($localPath),
            default => ['ok' => false, 'mode' => $mode, 'message' => 'Unknown BACKUP_OFFSITE mode'],
        };
    }

    private function syncFtp(string $localPath): array
    {
        $host = trim((string) env('BACKUP_FTP_HOST', ''));
        $user = (string) env('BACKUP_FTP_USER', '');
        $pass = (string) env('BACKUP_FTP_PASS', '');
        $remoteDir = trim((string) env('BACKUP_FTP_PATH', '/backups'), '/');
        $port = (int) env('BACKUP_FTP_PORT', 21);
        $ssl = filter_var(env('BACKUP_FTP_SSL', false), FILTER_VALIDATE_BOOLEAN);

        if ($host === '' || $user === '') {
            return ['ok' => false, 'mode' => 'ftp', 'message' => 'FTP host/user required'];
        }

        $conn = $ssl ? @ftp_ssl_connect($host, $port, 30) : @ftp_connect($host, $port, 30);
        if (!$conn) {
            return ['ok' => false, 'mode' => 'ftp', 'message' => 'FTP connect failed'];
        }
        if (!@ftp_login($conn, $user, $pass)) {
            ftp_close($conn);
            return ['ok' => false, 'mode' => 'ftp', 'message' => 'FTP login failed'];
        }
        ftp_pasv($conn, true);
        if ($remoteDir !== '') {
            foreach (explode('/', $remoteDir) as $part) {
                if ($part === '') {
                    continue;
                }
                if (!@ftp_chdir($conn, $part)) {
                    @ftp_mkdir($conn, $part);
                    @ftp_chdir($conn, $part);
                }
            }
        }
        $remoteName = basename($localPath);
        $ok = @ftp_put($conn, $remoteName, $localPath, FTP_BINARY);
        ftp_close($conn);
        return [
            'ok' => (bool) $ok,
            'mode' => 'ftp',
            'message' => $ok ? 'Uploaded to FTP' : 'FTP upload failed',
            'remote' => ($remoteDir !== '' ? $remoteDir . '/' : '') . $remoteName,
        ];
    }

    private function syncS3(string $localPath): array
    {
        $endpoint = rtrim((string) env('BACKUP_S3_ENDPOINT', ''), '/');
        $bucket = trim((string) env('BACKUP_S3_BUCKET', ''));
        $keyId = (string) env('BACKUP_S3_KEY', '');
        $secret = (string) env('BACKUP_S3_SECRET', '');
        $region = (string) env('BACKUP_S3_REGION', 'auto');
        $prefix = trim((string) env('BACKUP_S3_PREFIX', 'invitees-backups'), '/');

        if ($endpoint === '' || $bucket === '' || $keyId === '' || $secret === '') {
            return ['ok' => false, 'mode' => 's3', 'message' => 'S3 endpoint/bucket/key/secret required'];
        }

        $objectKey = ($prefix !== '' ? $prefix . '/' : '') . basename($localPath);
        $url = $endpoint . '/' . rawurlencode($bucket) . '/' . str_replace('%2F', '/', rawurlencode($objectKey));
        // Some S3-compatible hosts prefer path-style without double encoding of slashes
        $url = $endpoint . '/' . $bucket . '/' . $objectKey;
        $body = file_get_contents($localPath);
        if ($body === false) {
            return ['ok' => false, 'mode' => 's3', 'message' => 'Could not read backup file'];
        }

        $amzDate = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');
        $payloadHash = hash('sha256', $body);
        $host = parse_url($endpoint, PHP_URL_HOST) ?: '';
        $canonicalHeaders = "host:{$host}\nx-amz-content-sha256:{$payloadHash}\nx-amz-date:{$amzDate}\n";
        $signedHeaders = 'host;x-amz-content-sha256;x-amz-date';
        $canonicalRequest = "PUT\n/{$bucket}/{$objectKey}\n\n{$canonicalHeaders}\n{$signedHeaders}\n{$payloadHash}";
        $credentialScope = "{$dateStamp}/{$region}/s3/aws4_request";
        $stringToSign = "AWS4-HMAC-SHA256\n{$amzDate}\n{$credentialScope}\n" . hash('sha256', $canonicalRequest);
        $signingKey = $this->awsSignKey($secret, $dateStamp, $region, 's3');
        $signature = hash_hmac('sha256', $stringToSign, $signingKey);
        $auth = "AWS4-HMAC-SHA256 Credential={$keyId}/{$credentialScope}, SignedHeaders={$signedHeaders}, Signature={$signature}";

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: ' . $auth,
                'x-amz-date: ' . $amzDate,
                'x-amz-content-sha256: ' . $payloadHash,
                'Content-Type: application/octet-stream',
                'Content-Length: ' . (string) strlen($body),
            ],
            CURLOPT_TIMEOUT => 120,
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $ok = $code >= 200 && $code < 300;
        return [
            'ok' => $ok,
            'mode' => 's3',
            'message' => $ok ? 'Uploaded to object storage' : ($err ?: ('S3 upload HTTP ' . $code)),
            'remote' => 's3://' . $bucket . '/' . $objectKey,
            'raw' => $resp,
        ];
    }

    private function awsSignKey(string $secret, string $date, string $region, string $service): string
    {
        $kDate = hash_hmac('sha256', $date, 'AWS4' . $secret, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', $service, $kRegion, true);
        return hash_hmac('sha256', 'aws4_request', $kService, true);
    }
}
