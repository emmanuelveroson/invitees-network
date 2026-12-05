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

    /**
     * Run several HTTP JSON requests in parallel.
     *
     * @param list<array{method?:string,url:string,json?:?array,headers?:array<string,string>,timeout?:int}> $jobs
     * @return list<array{ok:bool,status:int,body:string,json:?array,error:?string}>
     */
    public static function requestMany(array $jobs): array
    {
        if ($jobs === []) {
            return [];
        }
        if (count($jobs) === 1) {
            $j = $jobs[0];
            return [self::request(
                (string) ($j['method'] ?? 'POST'),
                (string) $j['url'],
                $j['json'] ?? null,
                $j['headers'] ?? [],
                (int) ($j['timeout'] ?? 25)
            )];
        }

        $mh = curl_multi_init();
        $handles = [];
        $ca = ini_get('curl.cainfo') ?: ini_get('openssl.cafile');
        foreach ($jobs as $i => $j) {
            $ch = curl_init((string) $j['url']);
            $method = strtoupper((string) ($j['method'] ?? 'POST'));
            $headers = [];
            foreach (($j['headers'] ?? []) as $k => $v) {
                $headers[] = $k . ': ' . $v;
            }
            $json = $j['json'] ?? null;
            if ($json !== null) {
                $headers[] = 'Content-Type: application/json';
            }
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => (int) ($j['timeout'] ?? 18),
                CURLOPT_CONNECTTIMEOUT => 8,
            ];
            if (is_string($ca) && $ca !== '' && is_file($ca)) {
                $opts[CURLOPT_CAINFO] = $ca;
            } elseif ((bool) env('CURL_INSECURE', false)) {
                $opts[CURLOPT_SSL_VERIFYPEER] = false;
                $opts[CURLOPT_SSL_VERIFYHOST] = 0;
            }
            if ($json !== null) {
                $opts[CURLOPT_POSTFIELDS] = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            curl_setopt_array($ch, $opts);
            curl_multi_add_handle($mh, $ch);
            $handles[$i] = $ch;
        }

        $running = null;
        do {
            curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running);

        $out = [];
        foreach ($handles as $i => $ch) {
            $body = curl_multi_getcontent($ch);
            $err = curl_error($ch) ?: null;
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            $decoded = null;
            if (is_string($body) && $body !== '') {
                $tmp = json_decode($body, true);
                if (is_array($tmp)) {
                    $decoded = $tmp;
                }
            }
            $out[$i] = [
                'ok' => $err === null && $status >= 200 && $status < 300,
                'status' => $status,
                'body' => is_string($body) ? $body : '',
                'json' => $decoded,
                'error' => $err,
            ];
        }
        curl_multi_close($mh);
        ksort($out);
        return array_values($out);
    }
}
