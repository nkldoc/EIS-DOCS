#Requires -RunAsAdministrator
#Requires -Version 5.1
[CmdletBinding(SupportsShouldProcess=$true)]
param([string]$SiteName='doc-eis.nmu.ac.th',[string]$ApplicationPath='/eis-docs',[switch]$Recycle,[switch]$IncludeAi)
$ErrorActionPreference='Stop'
if ($env:COMPUTERNAME -ine 'NMU-EIS-DOC') { throw 'Run on NMU-EIS-DOC.' }
$names=@('EIS_DOCS_SMTP_HOST','EIS_DOCS_SMTP_PORT','EIS_DOCS_SMTP_SECURITY','EIS_DOCS_SMTP_USER','EIS_DOCS_SMTP_PASSWORD','EIS_DOCS_MAIL_FROM')
if ($IncludeAi) { $names += @('GEMINI_API_KEY','EIS_DOCS_AI_MODEL') }
$values=@{}
foreach ($name in $names) {
    $values[$name]=[Environment]::GetEnvironmentVariable($name,'Machine')
    if ([string]::IsNullOrWhiteSpace($values[$name])) { throw "Missing Machine setting: $name" }
}
if ($IncludeAi -and $values['EIS_DOCS_AI_MODEL'] -notmatch '^[a-zA-Z0-9._-]+$') { throw 'Use a model ID only, without models/ or a URL.' }
Add-Type -Path "$env:windir\System32\inetsrv\Microsoft.Web.Administration.dll"
$manager=New-Object Microsoft.Web.Administration.ServerManager
try {
    $site=$manager.Sites[$SiteName]
    if (-not $site) { throw 'EIS-DOCS IIS site not found.' }
    $app=$site.Applications[$ApplicationPath]
    if (-not $app) { throw 'EIS-DOCS IIS application not found.' }
    $pool=$manager.ApplicationPools[$app.ApplicationPoolName]
    foreach ($otherSite in $manager.Sites) {
        foreach ($otherApp in $otherSite.Applications) {
            if ($otherApp.ApplicationPoolName -eq $pool.Name) {
                if ($otherSite.Name -ine $SiteName) { throw 'Pool is shared with another site. Isolate EIS-DOCS before copying SMTP credentials.' }
                Write-Host "Affected application: $($otherSite.Name)$($otherApp.Path)"
            }
        }
    }
    $environment=$pool.GetCollection('environmentVariables')
    Write-Host "Target pool: $($pool.Name); credentials will not be printed."
    if (-not $PSCmdlet.ShouldProcess($pool.Name,'Copy selected Machine assistant settings to pool environment; optionally recycle this pool')) { return }
    $backup='Before-Assistant-SMTP-'+[guid]::NewGuid().ToString('N')
    & "$env:windir\System32\inetsrv\appcmd.exe" add backup $backup
    if ($LASTEXITCODE -ne 0) { throw 'IIS backup failed. No settings committed.' }
    foreach ($name in $names) {
        $entry=$null
        foreach ($candidate in $environment) { if ([string]$candidate['name'] -ieq $name) { $entry=$candidate; break } }
        if ($null -eq $entry) { $entry=$environment.CreateElement('add'); $entry['name']=$name; $entry['value']=$values[$name]; [void]$environment.Add($entry) }
        else { $entry['value']=$values[$name] }
    }
    try { $manager.CommitChanges() } catch { throw 'Cannot commit pool environment. No credential values printed; inspect IIS configuration locally.' }
    Write-Host "SMTP pool settings saved. IIS backup: $backup"
    if ($IncludeAi) { Write-Host 'Gemini API key/model copied to pool environment; values not printed.' }
    if ($Recycle) {
        if ($pool.State.ToString() -eq 'Started') { $null=$pool.Recycle(); Write-Host 'Pool recycle requested. Reload the browser and test the configured features.' }
        else { Write-Host 'Pool is not Started; start it through normal operations before testing.' }
    } else { Write-Host 'Recycle the target pool before browser testing.' }
} finally { $manager.Dispose(); $values.Clear() }
