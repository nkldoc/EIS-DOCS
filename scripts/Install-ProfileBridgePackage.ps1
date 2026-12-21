#Requires -Version 5.1
#Requires -RunAsAdministrator
[CmdletBinding(SupportsShouldProcess=$true)]
param()
$ErrorActionPreference='Stop'
$manifest=Get-Content -LiteralPath (Join-Path $PSScriptRoot 'manifest.json') -Raw | ConvertFrom-Json
if($manifest.role -eq 'Docs'){$expectedHost='NMU-EIS-DOC';$siteName='doc-eis.nmu.ac.th';$appPath='/eis-docs'}
elseif($manifest.role -eq 'Supplies'){$expectedHost='NMU-EIS';$siteName='eis.nmu.ac.th';$appPath='/supplies'}
else{throw 'Invalid package role.'}
if($env:COMPUTERNAME -ine $expectedHost){throw "Run this package on $expectedHost only."}
Add-Type -Path "$env:windir\System32\inetsrv\Microsoft.Web.Administration.dll"
$manager=New-Object Microsoft.Web.Administration.ServerManager
try{
 $site=$manager.Sites[$siteName]
 if(-not $site){throw 'IIS site not found.'}
 $app=$site.Applications[$appPath]
 if(-not $app){throw 'IIS application not found.'}
 $physical=[Environment]::ExpandEnvironmentVariables($app.VirtualDirectories['/'].PhysicalPath)
 $targetRoot=if($manifest.role -eq 'Docs'){[IO.Path]::GetFullPath((Join-Path $physical '..\..'))}else{[IO.Path]::GetFullPath($physical)}
 $targetRoot=$targetRoot.TrimEnd('\')
 $required=if($manifest.role -eq 'Docs'){'app\src\bootstrap.php'}else{'conf\config.php'}
 if(-not(Test-Path -LiteralPath (Join-Path $targetRoot $required))){throw 'Physical path does not match this package layout.'}
 $poolName=$app.ApplicationPoolName
}finally{$manager.Dispose()}
$payloadRoot=[IO.Path]::GetFullPath((Join-Path $PSScriptRoot 'payload')).TrimEnd('\')+'\'
foreach($file in $manifest.files){
 $source=[IO.Path]::GetFullPath((Join-Path $payloadRoot $file.path));$destination=[IO.Path]::GetFullPath((Join-Path $targetRoot $file.path))
 if(-not $source.StartsWith($payloadRoot,[StringComparison]::OrdinalIgnoreCase) -or -not $destination.StartsWith($targetRoot+'\',[StringComparison]::OrdinalIgnoreCase)){throw 'Invalid manifest path.'}
 if((Get-FileHash -LiteralPath $source -Algorithm SHA256).Hash -ine $file.sha256){throw 'Package checksum mismatch.'}
}
Write-Host "Target: $siteName$appPath; pool: $poolName; root: $targetRoot"
Write-Host 'Install during a short maintenance window. No SQL, credentials, root web.config or IIS settings are changed.'
if(-not $PSCmdlet.ShouldProcess($targetRoot,'Back up and install the profile bridge files')){return}
$backup=Join-Path $env:ProgramData ('EIS-Profile-Bridge\backups\'+[guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $backup -Force | Out-Null
$journal=New-Object 'System.Collections.Generic.List[object]'
try{
 foreach($file in $manifest.files){
  $destination=Join-Path $targetRoot $file.path;$exists=Test-Path -LiteralPath $destination
  if($exists){$save=Join-Path $backup $file.path;New-Item -ItemType Directory -Path (Split-Path -Parent $save) -Force | Out-Null;Copy-Item -LiteralPath $destination -Destination $save}
  $journal.Add([pscustomobject]@{path=$file.path;existed=$exists})
 }
 $journal | ConvertTo-Json | Set-Content -LiteralPath (Join-Path $backup 'journal.json') -Encoding UTF8
 foreach($file in $manifest.files){
  $destination=Join-Path $targetRoot $file.path
  New-Item -ItemType Directory -Path (Split-Path -Parent $destination) -Force | Out-Null
  Copy-Item -LiteralPath (Join-Path $payloadRoot $file.path) -Destination $destination -Force
  if((Get-FileHash -LiteralPath $destination -Algorithm SHA256).Hash -ine $file.sha256){throw 'Installed checksum mismatch.'}
 }
}catch{
 foreach($entry in $journal){$destination=Join-Path $targetRoot $entry.path;if($entry.existed){Copy-Item -LiteralPath (Join-Path $backup $entry.path) -Destination $destination -Force}elseif(Test-Path -LiteralPath $destination -PathType Leaf){Remove-Item -LiteralPath $destination -Force}}
 throw
}
Write-Host "Installed. Backup: $backup"
Write-Host 'No restart performed. If OPcache timestamp checks are disabled, recycle the named pool through normal deployment procedures.'
Write-Host 'After installing BOTH server packages, reload Supplies and open Personal settings. Live browser/OTP checks are still required.'
