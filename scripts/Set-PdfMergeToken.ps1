#Requires -RunAsAdministrator
#Requires -Version 5.1
[CmdletBinding(SupportsShouldProcess=$true, ConfirmImpact='High')]
param(
    [string]$SiteName = 'doc-eis.nmu.ac.th',
    [string]$ApplicationPath = '/eis-docs',
    [string]$ExpectedAppPoolName = 'doc-eis.nmu.ac.th',
    [string]$TomcatServiceName = 'tomcat9',
    [switch]$Apply
)

$ErrorActionPreference = 'Stop'
$tokenName = 'EIS_DOCS_PDF_MERGE_TOKEN'

function ConvertTo-ProcrunEnvironmentItems {
    param([object]$Value)

    $text = if ($Value -is [array]) { [string]::Join('#', [string[]]$Value) } else { [string]$Value }
    $items = New-Object 'System.Collections.Generic.List[string]'
    $current = New-Object System.Text.StringBuilder
    $insideQuotes = $false

    foreach ($character in $text.ToCharArray()) {
        if ($character -eq "'") {
            $insideQuotes = -not $insideQuotes
            [void]$current.Append($character)
        } elseif (($character -eq '#' -or $character -eq ';') -and -not $insideQuotes) {
            if ($current.Length -gt 0) {
                [void]$items.Add($current.ToString())
                [void]$current.Clear()
            }
        } else {
            [void]$current.Append($character)
        }
    }

    if ($current.Length -gt 0) {
        [void]$items.Add($current.ToString())
    }
    return $items.ToArray()
}

if ($env:COMPUTERNAME -ine 'NMU-EIS-DOC') {
    throw 'This script is restricted to the NMU-EIS-DOC production server.'
}

if (-not $Apply) {
    Write-Host 'No changes made. Review targets, then rerun with -Apply -Confirm.'
    return
}

$tomcatService = Get-CimInstance -ClassName Win32_Service -Filter "Name='$TomcatServiceName'"
if ($null -eq $tomcatService) {
    throw "Windows service '$TomcatServiceName' was not found."
}
if ($tomcatService.PathName -match '^\s*"([^"]+\.exe)"') {
    $procrunPath = $Matches[1]
} elseif ($tomcatService.PathName -match '^\s*(.+?\.exe)(?:\s|$)') {
    $procrunPath = $Matches[1]
} else {
    throw "Cannot identify the executable for service '$TomcatServiceName'."
}
if (-not (Test-Path -LiteralPath $procrunPath -PathType Leaf)) {
    throw "Tomcat service executable was not found: $procrunPath"
}

Add-Type -Path "$env:windir\System32\inetsrv\Microsoft.Web.Administration.dll"
$registryPath = "SOFTWARE\Apache Software Foundation\Procrun 2.0\$TomcatServiceName\Parameters"
$registryBase = [Microsoft.Win32.RegistryKey]::OpenBaseKey(
    [Microsoft.Win32.RegistryHive]::LocalMachine,
    [Microsoft.Win32.RegistryView]::Registry32
)
$serviceConfigKey = $registryBase.OpenSubKey($registryPath, $true)
if ($null -eq $serviceConfigKey) {
    $registryBase.Dispose()
    throw "Procrun configuration for '$TomcatServiceName' was not found in the 32-bit registry view."
}

$manager = New-Object Microsoft.Web.Administration.ServerManager
$tokenBytes = New-Object byte[] 32
$token = $null

try {
    $hadTomcatEnvironment = $serviceConfigKey.GetValueNames() -contains 'Environment'
    $previousTomcatEnvironment = $null
    $previousTomcatEnvironmentKind = $null
    if ($hadTomcatEnvironment) {
        $previousTomcatEnvironment = $serviceConfigKey.GetValue(
            'Environment',
            $null,
            [Microsoft.Win32.RegistryValueOptions]::DoNotExpandEnvironmentNames
        )
        $previousTomcatEnvironmentKind = $serviceConfigKey.GetValueKind('Environment')
        if ($previousTomcatEnvironmentKind -ne [Microsoft.Win32.RegistryValueKind]::String -and
            $previousTomcatEnvironmentKind -ne [Microsoft.Win32.RegistryValueKind]::MultiString) {
            throw "Unsupported Procrun Environment registry value type for '$TomcatServiceName'."
        }
    }

    $site = $manager.Sites[$SiteName]
    if ($null -eq $site) {
        throw "IIS site '$SiteName' was not found."
    }

    $application = $site.Applications[$ApplicationPath]
    if ($null -eq $application) {
        throw "IIS application '$SiteName$ApplicationPath' was not found."
    }

    $poolName = $application.ApplicationPoolName
    if ($poolName -ine $ExpectedAppPoolName) {
        throw "The application uses pool '$poolName', not expected pool '$ExpectedAppPoolName'. Verify the target, then rerun with -ExpectedAppPoolName '$poolName' if correct."
    }

    $pool = $manager.ApplicationPools[$poolName]
    if ($null -eq $pool) {
        throw "IIS application pool '$poolName' was not found."
    }

    $poolApplications = @()
    foreach ($candidateSite in $manager.Sites) {
        foreach ($candidateApplication in $candidateSite.Applications) {
            if ($candidateApplication.ApplicationPoolName -ieq $poolName) {
                $poolApplications += "$($candidateSite.Name)$($candidateApplication.Path)"
            }
        }
    }
    $targetApplication = "$SiteName$ApplicationPath"
    if ($poolApplications.Count -ne 1 -or $poolApplications[0] -ine $targetApplication) {
        throw "Pool '$poolName' is shared by other IIS applications. Refusing to expose the merge token to them."
    }

    Write-Host "Verified target: $env:COMPUTERNAME; IIS $targetApplication; pool $poolName; Tomcat service $TomcatServiceName."
    if (-not $PSCmdlet.ShouldProcess(
        "$env:COMPUTERNAME / $targetApplication / $poolName / $TomcatServiceName",
        'Generate and configure a new PDF merge token in this IIS pool and Tomcat service, then restart/recycle only those targets'
    )) {
        return
    }

    $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    try {
        $rng.GetBytes($tokenBytes)
    } finally {
        $rng.Dispose()
    }
    $token = -join ($tokenBytes | ForEach-Object { $_.ToString('x2') })

    $environment = $pool.GetCollection('environmentVariables')
    $entry = $null
    foreach ($candidate in $environment) {
        if ([string]$candidate['name'] -ieq $tokenName) {
            $entry = $candidate
            break
        }
    }
    $hadPoolValue = $null -ne $entry
    $previousPoolValue = if ($hadPoolValue) { [string]$entry['value'] } else { $null }
    $poolCommitted = $false
    $tomcatUpdated = $false
    $backupName = 'Before-PdfMergeToken-' + [guid]::NewGuid().ToString('N')

    & "$env:windir\System32\inetsrv\appcmd.exe" add backup $backupName
    if ($LASTEXITCODE -ne 0) {
        throw 'IIS configuration backup failed. No token settings were changed.'
    }

    try {
        if ($null -eq $entry) {
            $entry = $environment.CreateElement('add')
            $entry['name'] = $tokenName
            $entry['value'] = $token
            [void]$environment.Add($entry)
        } else {
            $entry['value'] = $token
        }
        $manager.CommitChanges()
        $poolCommitted = $true

        $tomcatEnvironmentItems = @(
            ConvertTo-ProcrunEnvironmentItems -Value $previousTomcatEnvironment |
                Where-Object { $_ -notmatch '^\s*EIS_DOCS_PDF_MERGE_TOKEN\s*=' }
        )
        $tomcatEnvironmentItems += "$tokenName=$token"
        $previousPrEnvironment = [Environment]::GetEnvironmentVariable('PR_Environment', 'Process')
        try {
            [Environment]::SetEnvironmentVariable(
                'PR_Environment',
                [string]::Join('#', [string[]]$tomcatEnvironmentItems),
                'Process'
            )
            $tomcatUpdated = $true
            $null = & $procrunPath "//US//$TomcatServiceName" 2>&1
            if ($LASTEXITCODE -ne 0) {
                throw 'Procrun could not update the Tomcat service configuration.'
            }
        } finally {
            [Environment]::SetEnvironmentVariable('PR_Environment', $previousPrEnvironment, 'Process')
        }

        $savedEnvironment = $serviceConfigKey.GetValue(
            'Environment',
            $null,
            [Microsoft.Win32.RegistryValueOptions]::DoNotExpandEnvironmentNames
        )
        $savedItems = @(ConvertTo-ProcrunEnvironmentItems -Value $savedEnvironment)
        if ($savedItems -notcontains "$tokenName=$token") {
            throw 'Procrun did not save the requested service environment setting.'
        }
    } catch {
        $rollbackFailed = $false
        if ($tomcatUpdated) {
            try {
                if ($hadTomcatEnvironment) {
                    $serviceConfigKey.SetValue(
                        'Environment',
                        $previousTomcatEnvironment,
                        $previousTomcatEnvironmentKind
                    )
                } else {
                    $serviceConfigKey.DeleteValue('Environment', $false)
                }
            } catch {
                $rollbackFailed = $true
            }
        }
        if ($poolCommitted) {
            try {
                if ($hadPoolValue) {
                    $entry['value'] = $previousPoolValue
                } else {
                    [void]$environment.Remove($entry)
                }
                $manager.CommitChanges()
            } catch {
                $rollbackFailed = $true
            }
        }
        if ($rollbackFailed) {
            throw "Configuration failed and automatic rollback was incomplete. IIS backup: '$backupName'. Review IIS and Tomcat service configuration locally; no token value was printed."
        }
        throw 'Could not save both IIS and Tomcat service environment settings. Previous settings were restored; no token value was printed.'
    }

    try {
        Restart-Service -Name $TomcatServiceName -Force -ErrorAction Stop
        $serviceController = Get-Service -Name $TomcatServiceName -ErrorAction Stop
        $serviceController.WaitForStatus(
            [System.ServiceProcess.ServiceControllerStatus]::Running,
            [TimeSpan]::FromSeconds(90)
        )

        if ($pool.State.ToString() -eq 'Started') {
            $null = $pool.Recycle()
        } else {
            Write-Warning "IIS pool '$poolName' is not started; it was not recycled."
        }
    } catch {
        throw "Token settings were saved and IIS backup '$backupName' was created, but a service restart/recycle failed. Check Tomcat '$TomcatServiceName' and IIS pool '$poolName' before retrying. No token value was printed."
    }

    Write-Host "Token configured without displaying its value. IIS backup: $backupName"
    Write-Host "Tomcat '$TomcatServiceName' restarted and IIS pool '$poolName' recycled. Test PDF inspect/merge from the application."
} finally {
    [Array]::Clear($tokenBytes, 0, $tokenBytes.Length)
    $token = $null
    $manager.Dispose()
    $serviceConfigKey.Dispose()
    $registryBase.Dispose()
}
