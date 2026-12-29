# The installer, and every program it installed, must be signed by us and timestamped: the
# certificate lasts days, and the timestamp is what keeps the signature good after that.
$ErrorActionPreference = 'Stop'
$app = Split-Path $env:LINELEDGER_EXE
$files = @(Get-ChildItem desktop/dist/*-setup.exe) + @(Get-ChildItem $app -Recurse -Filter *.exe)
$names = $files | ForEach-Object Name
foreach ($name in 'lineledger.exe', 'php.exe') { if ($names -notcontains $name) { throw "No $name in $app" } }
if (-not ($names -like 'Uninstall*')) { throw "No uninstaller in $app" }

$bad = 0
foreach ($file in $files) {
    $s = Get-AuthenticodeSignature $file.FullName
    $by = if ($s.SignerCertificate) { $s.SignerCertificate.GetNameInfo('SimpleName', $false) } else { 'nobody' }
    $ok = $s.Status -eq 'Valid' -and $by -eq 'Local Foundry, Inc.' -and $s.TimeStamperCertificate
    if (-not $ok) { $bad++ }
    Write-Host "$(if ($ok) { 'ok  ' } else { 'FAIL' }) $($file.Name): $($s.Status), signed by $by, timestamp: $([bool]$s.TimeStamperCertificate)"
}
if ($bad) { throw "$bad not signed as they should be" }
