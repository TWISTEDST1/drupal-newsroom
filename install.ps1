# Installs the newsroom on Windows using the PHP that comes with WAMP.
# Usage:  powershell -ExecutionPolicy Bypass -File install.ps1
param(
  [string]$Target = "$HOME\newsroom",
  [int]$Port = 8899,
  [switch]$NoStart
)
$ErrorActionPreference = 'Stop'
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
$ProgressPreference = 'SilentlyContinue'
$source = $PSScriptRoot

if (Test-Path "$Target\web\index.php") { throw "$Target already holds a Drupal site. Choose another folder with -Target." }
if ($Target.Length -gt 90) { throw "Choose a shorter folder. Windows limits how long Drupal's file paths can be." }

$php = Get-ChildItem 'C:\wamp64\bin\php\php8.4*\php.exe', 'C:\wamp64\bin\php\php8.3*\php.exe' -ErrorAction SilentlyContinue | Select-Object -First 1
if (-not $php) { throw 'PHP 8.3 or 8.4 was not found under C:\wamp64\bin\php.' }

function Write-Text([string]$Path, [string]$Text) {
  [IO.File]::WriteAllText($Path, $Text, (New-Object Text.UTF8Encoding($false)))
}
function New-Password {
  $bytes = New-Object byte[] 12
  [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
  [Convert]::ToBase64String($bytes).Replace('+', 'x').Replace('/', 'y')
}

New-Item -ItemType Directory -Force $Target, "$Target\tools", "$Target\data" | Out-Null
$Target = (Resolve-Path $Target).Path
$slash = $Target.Replace('\', '/')
$ini = @("extension_dir=`"$($php.DirectoryName.Replace('\','/'))/ext`"")
$ini += 'curl', 'fileinfo', 'gd', 'intl', 'mbstring', 'openssl', 'pdo_sqlite', 'sqlite3', 'sodium', 'zip' | ForEach-Object { "extension=$_" }
$ini += 'zend_extension=opcache', 'memory_limit=1G', 'max_execution_time=300', 'realpath_cache_size=4096k', 'date.timezone=UTC'
$ini += "curl.cainfo=`"$slash/tools/cacert.pem`"", "openssl.cafile=`"$slash/tools/cacert.pem`""
Write-Text "$Target\tools\php.ini" ($ini -join "`r`n")

Write-Host 'Downloading Composer...'
Invoke-WebRequest -UseBasicParsing 'https://curl.se/ca/cacert.pem' -OutFile "$Target\tools\cacert.pem"
Invoke-WebRequest -UseBasicParsing 'https://getcomposer.org/download/latest-stable/composer.phar' -OutFile "$Target\tools\composer.phar"
Invoke-WebRequest -UseBasicParsing 'https://getcomposer.org/download/latest-stable/composer.phar.sha256sum' -OutFile "$Target\tools\composer.sha256"
$expected = ((Get-Content "$Target\tools\composer.sha256" -Raw) -split '\s+')[0]
if ((Get-FileHash "$Target\tools\composer.phar" -Algorithm SHA256).Hash -ne $expected) { throw 'The Composer download does not match its checksum.' }

$env:PATH = "$($php.DirectoryName);$env:PATH"
$env:PHPRC = "$Target\tools"
$exe = $php.FullName
function Invoke-Drush {
  & $exe -c "$Target\tools\php.ini" "$Target\vendor\drush\drush\drush.php" "--root=$Target\web" "--uri=http://127.0.0.1:$Port" @args
  if ($LASTEXITCODE -ne 0) { throw "This step failed: drush $($args[0])" }
}

Copy-Item "$source\composer.json", "$source\composer.lock" $Target
Push-Location $Target
try {
  Write-Host 'Downloading Drupal. This can take a few minutes...'
  & $exe -c tools\php.ini tools\composer.phar install --no-interaction --no-progress --quiet
  if ($LASTEXITCODE -ne 0) { throw 'Composer could not install Drupal.' }

  New-Item -ItemType Directory -Force web\modules\custom, web\themes\custom | Out-Null
  Copy-Item "$source\modules\newsroom" web\modules\custom -Recurse
  Copy-Item "$source\themes\newsroom_theme" web\themes\custom -Recurse
  Copy-Item "$source\setup" setup -Recurse

  Copy-Item web\sites\default\default.settings.php web\sites\default\settings.php
  Write-Host 'Installing the site...'
  $owner = New-Password
  $env:NEWSROOM_PASSWORD = New-Password
  Invoke-Drush site:install minimal '--db-url=sqlite://localhost/../data/newsroom.sqlite' --account-name=site-owner "--account-pass=$owner" -y --quiet
  $settings = "$Target\web\sites\default\settings.php"
  attrib -R "$Target\web\sites\default"; attrib -R $settings
  [IO.File]::AppendAllText($settings, @'

$databases['default']['default']['database'] = $app_root . '/../data/newsroom.sqlite';
$settings['trusted_host_patterns'] = ['^localhost$', '^127\.0\.0\.1$'];
$settings['config_sync_directory'] = '../config/sync';
'@)
  $modules = 'views block_content menu_ui menu_link_content link taxonomy image datetime options path ckeditor5 editor language locale content_translation config_translation content_moderation search search_node toolbar node file field_ui big_pipe dynamic_page_cache page_cache dblog pathauto metatag schema_metatag schema_article simple_sitemap diff newsroom' -split ' '
  Invoke-Drush en -y --quiet @modules
  Invoke-Drush php:script "$slash/setup/1-structure.php"
  Invoke-Drush locale:check --quiet
  Invoke-Drush locale:update --quiet
  Invoke-Drush php:script "$slash/setup/2-content.php"
  Invoke-Drush simple-sitemap:rebuild-queue --quiet
  Invoke-Drush simple-sitemap:generate --quiet
  Invoke-Drush cr
}
finally { Pop-Location }

Write-Text "$Target\ACCOUNTS.txt" @"
Accounts for this computer only.
Sign in at http://127.0.0.1:$Port/user/login

These six share one password: $($env:NEWSROOM_PASSWORD)
  ops-contributor    writes for the Operations unit
  ops-approver       approves for the Operations unit
  reg-contributor    writes for the Regulation unit
  reg-approver       approves for the Regulation unit
  content-manager    reviews and publishes
  web-admin          manages menus, topics and users

site-owner (full control) password: $owner
"@
Write-Text "$Target\start.cmd" "@echo off`r`nstart `"`" http://127.0.0.1:$Port`r`n`"$exe`" -c `"$Target\tools\php.ini`" -S 127.0.0.1:$Port -t `"$Target\web`" `"$Target\setup\router.php`"`r`n"
Write-Host "Ready. Passwords are in $Target\ACCOUNTS.txt"
Write-Host "To open the site later, run $Target\start.cmd"
if (-not $NoStart) { Start-Process "$Target\start.cmd" }
