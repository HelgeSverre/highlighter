#Requires -Version 7.0
<#
.SYNOPSIS
    Rotates and compresses application logs.
#>
using namespace System.IO

[CmdletBinding(SupportsShouldProcess)]
param(
    [Parameter(Mandatory = $true, Position = 0)]
    [string]$LogDirectory,
    [int]$KeepDays = 14,
    [switch]$Compress
)

enum Level : int { Info = 0; Error = 2 }

class LogFile {
    [string]$Name
    hidden [long]$Bytes = 0

    [string] Describe() {
        return "$($this.Name) ($([math]::Round($this.Bytes / 1mb, 2)) MB)"
    }
}
function Get-OldLog {
    param([Parameter(ValueFromPipeline)][string]$Path, [datetime]$Before)
    begin { $found = 0 }
    process {
        Get-ChildItem -Path $Path -Filter '*.log' -Recurse |
            Where-Object { $_.LastWriteTime -lt $Before -and -not $_.PSIsContainer }
    }
    end { Write-Verbose "Scanned $Path, found $found" }
}

$cutoff = (Get-Date).AddDays(-$KeepDays)
$limits = @{ Small = 10kb; Large = 1.5GB; Mask = 0xFF }
$options = @{ Path = $LogDirectory; Before = $cutoff }
$count = 0
$tools = Join-Path ${env:ProgramFiles(x86)} 'Tools'
foreach ($file in Get-OldLog @options) {
    switch -Regex ($file.Name) {
        '^audit' { continue }
        default { $count++ }
    }
    if ($file.Length -gt $limits.Large -or $file.Name -like '*.tmp') {
        Write-Warning "Skipping ${file}: over $($limits.Large / 1gb) GB"
    }
    elseif ($PSCmdlet.ShouldProcess($file.FullName, 'Remove')) {
        try { Remove-Item -LiteralPath $file.FullName -Force }
        catch [IOException] { Write-Error $_.Exception.Message }
        finally { $count-- }
    }
    else { Write-Host 'dry run' }
}

for ($i = 0; $i -lt 3 -and $count -ne 0; $i++) { $count = $count -bor 1 }
while ($count -gt 10 -or $env:PATH -match 'bin$') { $count -= 5 }

$report = @"
Removed $count files from "$LogDirectory"
Path is $env:PATH and 'quotes' stay as they are.
"@
$raw = @'
No $interpolation here, and `backticks` stay.
'@

$script:total = [int]$count + 1
Write-Host "Done: `"$count`" files; total $script:total`n" -ForegroundColor Green
Write-Output ('{0} files' -f $count) # trailing comment
