<?php
declare(strict_types=1);

namespace DiMaria\Http;

final class HttpClient
{
    /**
     * @param array<string,string> $headers
     * @return array{ok:bool,status:int,body:string,json:?array,error:?string}
     */
    public static function request(
        string $method,
        string $url,
        ?array $json = null,
        array $headers = [],
        int $timeout = 25
    ): array {
        $ch = curl_init($url);
        $method = strtoupper($method);
        $hdrs = [];
        foreach ($headers as $k => $v) {
            $hdrs[] = $k . ': ' . $v;
        }
        if ($json !== null) {
            $hdrs[] = 'Content-Type: application/json';
        }

        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $hdrs,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
        ];
        $ca = ini_get('curl.cainfo') ?: ini_get('openssl.cafile');
        if (is_string($ca) && $ca !== '' && is_file($ca)) {
            $opts[CURLOPT_CAINFO] = $ca;
        } elseif ((bool) env('CURL_INSECURE', false)) {
            // Local Windows only — prefer fixing cacert via scripts/fix_php_ssl.php
            $opts[CURLOPT_SSL_VERIFYPEER] = false;
            $opts[CURLOPT_SSL_VERIFYHOST] = 0;
        }
        if ($json !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if ($method === 'POST' && $json === null) {
            $opts[CURLOPT_POST] = true;
        }

        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $err = curl_error($ch) ?: null;
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $decoded = null;
        if (is_string($body) && $body !== '') {
            $tmp = json_decode($body, true);
            if (is_array($tmp)) {
                $decoded = $tmp;
            }
        }

        return [
            'ok' => $err === null && $status >= 200 && $status < 300,
            'status' => $status,
            'body' => is_string($body) ? $body : '',
            'json' => $decoded,
            'error' => $err,
        ];
    }
}
