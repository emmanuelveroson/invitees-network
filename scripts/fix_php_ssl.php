<?php
declare(strict_types=1);

/**
 * Download CA bundle and point PHP ini at it (Windows curl SSL fix).
 */
$phpIni = php_ini_loaded_file();
if (!$phpIni) {
    fwrite(STDERR, "No php.ini loaded\n");
    exit(1);
}

$dest = dirname($phpIni) . DIRECTORY_SEPARATOR . 'cacert.pem';
echo "Downloading cacert.pem -> {$dest}\n";
$data = file_get_contents('https://curl.se/ca/cacert.pem');
if ($data === false) {
    fwrite(STDERR, "Download failed\n");
    exit(1);
}
file_put_contents($dest, $data);

$ini = file_get_contents($phpIni);
$ini = preg_replace('/^\s*;?\s*curl\.cainfo\s*=.*$/mi', 'curl.cainfo="' . str_replace('\\', '/', $dest) . '"', $ini, 1, $count1);
$ini = preg_replace('/^\s*;?\s*openssl\.cafile\s*=.*$/mi', 'openssl.cafile="' . str_replace('\\', '/', $dest) . '"', $ini, 1, $count2);
if ($count1 === 0) {
    $ini .= "\ncurl.cainfo=\"" . str_replace('\\', '/', $dest) . "\"\n";
}
if ($count2 === 0) {
    $ini .= "openssl.cafile=\"" . str_replace('\\', '/', $dest) . "\"\n";
}
file_put_contents($phpIni, $ini);
echo "Updated {$phpIni}\n";
echo "Restart PHP processes, then retest outbound HTTPS.\n";
