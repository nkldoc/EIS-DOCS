#Requires -RunAsAdministrator
[CmdletBinding()]
param(
    [string]$TomcatHome = 'C:\Program Files\Apache Software Foundation\Tomcat 11.0',
    [string]$IisSite = 'Default Web Site',
    [string]$MavenPath,
    [switch]$SkipBuild
)

$ErrorActionPreference = 'Stop'
$projectRoot = Split-Path -Parent $PSScriptRoot
$publicPath = Join-Path $projectRoot 'app\public'
$warPath = Join-Path $projectRoot 'backend\target\eis-docs.war'
$appCmd = Join-Path $env:windir 'System32\inetsrv\appcmd.exe'

if (-not $SkipBuild) {
    if (-not $MavenPath) {
        $mavenCommand = Get-Command mvn.cmd -ErrorAction SilentlyContinue
        if ($mavenCommand) { $MavenPath = $mavenCommand.Source }
    }
    if (-not $MavenPath) {
        $candidates = @()
        foreach ($mavenHome in @($env:MAVEN_HOME, $env:M2_HOME)) {
            if ($mavenHome) { $candidates += Join-Path $mavenHome 'bin\mvn.cmd' }
        }
        $candidates += Join-Path $env:ProgramFiles 'Apache Software Foundation\maven\bin\mvn.cmd'
        $MavenPath = $candidates | Where-Object { Test-Path -LiteralPath $_ -PathType Leaf } | Select-Object -First 1
    }
    if (-not $MavenPath -or -not (Test-Path -LiteralPath $MavenPath -PathType Leaf)) {
        throw 'Maven not found. Specify -MavenPath "C:\path\to\maven\bin\mvn.cmd", or use -SkipBuild to deploy an existing backend\target\eis-docs.war.'
    }
    Push-Location (Join-Path $projectRoot 'backend')
    try {
        & $MavenPath -q clean package
        if ($LASTEXITCODE -ne 0) { throw 'Maven build failed.' }
    } finally {
        Pop-Location
    }
}
if (-not (Test-Path -LiteralPath $warPath -PathType Leaf)) {
    throw "WAR not found: $warPath. Build the project before using -SkipBuild."
}

$tomcatWebapps = Join-Path $TomcatHome 'webapps'
if (-not (Test-Path -LiteralPath $tomcatWebapps)) {
    throw "Tomcat webapps not found: $tomcatWebapps"
}
Copy-Item -LiteralPath $warPath -Destination (Join-Path $tomcatWebapps 'eis-docs.war') -Force

$iisAppName = "$IisSite/eis-docs"
& $appCmd list app /app.name:"$iisAppName" | Out-Null
if ($LASTEXITCODE -ne 0) {
    & $appCmd add app /site.name:"$IisSite" /path:/eis-docs /physicalPath:"$publicPath"
} else {
    & $appCmd set app "$iisAppName" /physicalPath:"$publicPath"
}
if ($LASTEXITCODE -ne 0) { throw 'IIS application configuration failed.' }

Restart-Service -Name W3SVC
$tomcatService = Get-CimInstance Win32_Service | Where-Object { $_.PathName.TrimStart('"') -like "$TomcatHome\bin\*" } | Select-Object -First 1
if ($null -eq $tomcatService) { throw "Tomcat service for $TomcatHome was not found." }
Restart-Service -Name $tomcatService.Name

Write-Host 'PHP:  http://localhost/eis-docs/'
Write-Host 'Java: http://localhost:8080/eis-docs/api/health'
