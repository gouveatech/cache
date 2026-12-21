$ErrorActionPreference = 'Stop'

$root = Join-Path ([IO.Path]::GetTempPath()) ('gt-cache-junction-' + [guid]::NewGuid().ToString('N'))
$target = Join-Path $root 'target'
$junction = Join-Path $root 'junction'
$previousJunctionPath = $env:GT_CACHE_TEST_JUNCTION

try {
    New-Item -ItemType Directory -Path $target | Out-Null
    New-Item -ItemType Junction -Path $junction -Target $target | Out-Null

    $resolvedRoot = [IO.Path]::GetFullPath((Resolve-Path -LiteralPath $root).Path).TrimEnd([IO.Path]::DirectorySeparatorChar)
    $resolvedTarget = [IO.Path]::GetFullPath((Resolve-Path -LiteralPath $target).Path).TrimEnd([IO.Path]::DirectorySeparatorChar)
    $resolvedJunction = [IO.Path]::GetFullPath((Resolve-Path -LiteralPath $junction).Path).TrimEnd([IO.Path]::DirectorySeparatorChar)
    $rootPrefix = $resolvedRoot + [IO.Path]::DirectorySeparatorChar
    if ((-not $resolvedTarget.StartsWith($rootPrefix, [StringComparison]::OrdinalIgnoreCase)) -or (-not $resolvedJunction.StartsWith($rootPrefix, [StringComparison]::OrdinalIgnoreCase))) {
        throw 'The junction test target escaped its temporary root.'
    }

    $env:GT_CACHE_TEST_JUNCTION = $junction
    & php -r 'require \"tests/bootstrap.php\"; try { new \GouveaTech\Cache\Store\FileStore((string) getenv(\"GT_CACHE_TEST_JUNCTION\")); } catch (\GouveaTech\Cache\Exception\CacheException) { exit(0); } exit(1);'
    if ($LASTEXITCODE -ne 0) {
        throw 'The file store accepted a junction as its storage root.'
    }
    Write-Output 'Windows junction root rejected.'
}
finally {
    if ($null -eq $previousJunctionPath) {
        Remove-Item Env:GT_CACHE_TEST_JUNCTION -ErrorAction SilentlyContinue
    }
    else {
        $env:GT_CACHE_TEST_JUNCTION = $previousJunctionPath
    }
    if (Test-Path -LiteralPath $junction) {
        Remove-Item -LiteralPath $junction -Force
    }
    if (Test-Path -LiteralPath $target) {
        Remove-Item -LiteralPath $target -Force
    }
    if (Test-Path -LiteralPath $root) {
        Remove-Item -LiteralPath $root -Force
    }
}
