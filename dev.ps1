#requires -Version 5.1
<#
.SYNOPSIS
    Development helper for Windows PowerShell (mirrors the Makefile). Everything runs inside Docker.
.EXAMPLE
    ./dev.ps1 install
    ./dev.ps1 test
    ./dev.ps1 test --filter CustomerTest
#>
param(
    [Parameter(Position = 0)][string]$Command = 'help',
    [Parameter(ValueFromRemainingArguments = $true)][string[]]$Rest
)

$ErrorActionPreference = 'Stop'

function Invoke-Php {
    docker compose --progress quiet run --rm php @args
    if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
}

switch ($Command) {
    'build'     { docker compose build }
    'install'   { docker compose build; Invoke-Php composer install }
    'up'        { docker compose up -d mysql app }
    'down'      { docker compose down }
    'reset'     { docker compose down -v }
    'shell'     { docker compose run --rm php bash }
    'test'      { Invoke-Php vendor/bin/phpunit @Rest }
    'unit'      { Invoke-Php vendor/bin/phpunit --testsuite Unit @Rest }
    'component' { Invoke-Php vendor/bin/phpunit --testsuite Component @Rest }
    'integration' { Invoke-Php vendor/bin/phpunit --testsuite Integration @Rest }
    'feature'   { Invoke-Php vendor/bin/phpunit --testsuite Feature @Rest }
    'security'  { Invoke-Php vendor/bin/phpunit --testsuite Security @Rest }
    'coverage'  { Invoke-Php composer test:coverage }
    'lint'      { Invoke-Php composer lint }
    'format'    { Invoke-Php composer format }
    'analyse'   { Invoke-Php composer analyse }
    'quality'   { Invoke-Php composer quality }
    'ci'        { Invoke-Php composer ci }
    'dev-install' { docker compose --progress quiet run --rm php composer dev:install }
    'dev-test'  { docker compose --progress quiet run --rm php composer dev:test }
    default {
        Write-Host @'
Commands: build install up down reset shell test unit component integration feature security
          coverage lint format analyse quality ci dev-install dev-test
'@
    }
}
