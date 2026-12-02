$root = Split-Path -Parent $PSScriptRoot
$out = Join-Path $root 'invitees-network-deploy.zip'
if (Test-Path $out) { Remove-Item $out -Force }
$exclude = @('.git', 'node_modules', 'storage\*.sqlite', 'storage\*.sqlite-journal', 'checks', 'investigation.cany', 'inbox', 'feed.json', 'usage.json', 'craft.json')
$temp = Join-Path $env:TEMP ('invitees-pack-' + [guid]::NewGuid().ToString('n'))
New-Item -ItemType Directory -Path $temp | Out-Null
robocopy $root $temp /E /XD .git node_modules checks investigation.cany inbox app\node_modules /XF *.sqlite *.sqlite-journal feed.json usage.json craft.json invitees-network-deploy.zip | Out-Null
Compress-Archive -Path (Join-Path $temp '*') -DestinationPath $out -Force
Remove-Item $temp -Recurse -Force
Write-Output "Created $out"
