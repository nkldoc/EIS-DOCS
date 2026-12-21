#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding(SupportsShouldProcess=$true)]
param([string]$ProjectPath='D:\EIS-DOCS', [string]$PhpPath='C:\PHP\php.exe')
$ErrorActionPreference='Stop'
if ($env:COMPUTERNAME -ine 'NMU-EIS-DOC') { throw 'Run on NMU-EIS-DOC, the EIS-DOCS production server.' }
$targetRoot=[IO.Path]::GetFullPath($ProjectPath).TrimEnd('\')
foreach ($dependency in @('app\src\bootstrap.php','app\src\Auth.php','app\src\Database.php','app\config\runtime.php')) {
    if (-not (Test-Path -LiteralPath (Join-Path $targetRoot $dependency) -PathType Leaf)) { throw "Missing prerequisite: $dependency. Verify production project path/version." }
}
if (-not (Test-Path -LiteralPath $PhpPath -PathType Leaf)) { throw 'PHP executable not found.' }
$manifest=Get-Content -LiteralPath (Join-Path $PSScriptRoot 'manifest.json') -Raw | ConvertFrom-Json
$files=@($manifest.files)
if (-not $files.Count) { throw 'Package manifest is empty.' }
foreach ($file in $files) {
    $relative=[string]$file.path
    $source=[IO.Path]::GetFullPath((Join-Path (Join-Path $PSScriptRoot 'payload') $relative))
    $destination=[IO.Path]::GetFullPath((Join-Path $targetRoot $relative))
    $payloadRoot=[IO.Path]::GetFullPath((Join-Path $PSScriptRoot 'payload')).TrimEnd('\')+'\'
    if (-not $source.StartsWith($payloadRoot,[StringComparison]::OrdinalIgnoreCase) -or -not $destination.StartsWith($targetRoot+'\',[StringComparison]::OrdinalIgnoreCase)) { throw 'Invalid package path.' }
    if ((Get-FileHash -LiteralPath $source -Algorithm SHA256).Hash -ine $file.sha256) { throw "Package checksum mismatch: $relative" }
    if ($relative.EndsWith('.php')) {
        & $PhpPath -l $source
        if ($LASTEXITCODE -ne 0) { throw "PHP lint failed: $relative" }
    }
}
Write-Host "Install $($files.Count) files into $targetRoot. Existing files will be backed up."
Write-Host 'No web.config, database, credentials, existing session config, IIS settings or services are changed.'
if (-not $PSCmdlet.ShouldProcess($targetRoot,'Back up and install the document assistant package')) { return }
$backup=Join-Path $env:ProgramData ('EIS-Docs\assistant-backups\'+(Get-Date -Format 'yyyyMMdd-HHmmss')+'-'+[guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $backup -Force | Out-Null
$journal=New-Object 'System.Collections.Generic.List[object]'
try {
    # Finish every backup before replacing the first application file.
    foreach ($file in $files) {
        $relative=[string]$file.path
        $destination=Join-Path $targetRoot $relative
        $existed=Test-Path -LiteralPath $destination
        if ($existed) {
            $backupFile=Join-Path $backup $relative
            New-Item -ItemType Directory -Path (Split-Path -Parent $backupFile) -Force | Out-Null
            Copy-Item -LiteralPath $destination -Destination $backupFile
        }
        $journal.Add([pscustomobject]@{path=$relative;existed=$existed})
    }
    $journal | ConvertTo-Json | Set-Content -LiteralPath (Join-Path $backup 'journal.json') -Encoding UTF8
    foreach ($file in $files) {
        $relative=[string]$file.path
        $destination=Join-Path $targetRoot $relative
        New-Item -ItemType Directory -Path (Split-Path -Parent $destination) -Force | Out-Null
        Copy-Item -LiteralPath (Join-Path (Join-Path $PSScriptRoot 'payload') $relative) -Destination $destination -Force
        if ((Get-FileHash -LiteralPath $destination -Algorithm SHA256).Hash -ine $file.sha256) { throw "Installed checksum mismatch: $relative" }
    }
} catch {
    foreach ($entry in $journal) {
        $destination=Join-Path $targetRoot $entry.path
        if ($entry.existed) { Copy-Item -LiteralPath (Join-Path $backup $entry.path) -Destination $destination -Force }
        elseif (Test-Path -LiteralPath $destination -PathType Leaf) { Remove-Item -LiteralPath $destination -Force }
    }
    throw
}
Write-Host "Installed. Backup: $backup"
Write-Host 'Run Check-DocumentAssistant.php in a new PowerShell window. Missing AI credentials/model will still report FAIL until configured.'
Write-Host 'IIS worker access, inherited environment and live OTP/AI still need verification. No IIS restart was performed.'
