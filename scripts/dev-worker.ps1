# scripts/dev-worker.ps1
# Starts queue:work with BelowNormal priority on Windows and outputs its process ID.

param (
    [string]$DbDatabase = "pdf_upload_scratch"
)

$env:DB_DATABASE = $DbDatabase

$startInfo = New-Object System.Diagnostics.ProcessStartInfo
$startInfo.FileName = "php"
$startInfo.Arguments = "artisan queue:work --queue=heavy,default,thumbnails --tries=2 --max-time=3600 --sleep=1"
$startInfo.UseShellExecute = $false
$startInfo.RedirectStandardOutput = $false
$startInfo.RedirectStandardError = $false
$startInfo.CreateNoWindow = $true

$process = New-Object System.Diagnostics.Process
$process.StartInfo = $startInfo
$process.Start() | Out-Null

Start-Sleep -Milliseconds 200

try {
    $process.PriorityClass = [System.Diagnostics.ProcessPriorityClass]::BelowNormal
} catch {
    Write-Warning "Could not set BelowNormal priority: $_"
}

Write-Host "Worker started with PID: $($process.Id)"
Write-Output $process.Id
