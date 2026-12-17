<#
.SYNOPSIS
    Собирает установщик ShopBase «одной кнопкой» (ShopBase-Setup-<версия>.exe).

.DESCRIPTION
    Запускать на компьютере с Windows 10/11 и ИНТЕРНЕТОМ (двойной клик по make_installer.cmd).
    Нужно один раз — потом получившийся установщик можно переносить на любые ноутбуки.

    Что делает сам, ничего вручную скачивать не нужно:
      1. Скачивает PHP для Windows (официальный сайт windows.php.net, проверяет контрольную сумму).
      2. Скачивает MariaDB 10.11 LTS (официальный архив archive.mariadb.org).
      3. Скачивает список сертификатов (curl.se) — нужен для Telegram — и Visual C++ (microsoft.com).
      4. Если нет компилятора Inno Setup — скачивает и ставит его (jrsoftware.org, только для вас).
      5. Вызывает build_installer.ps1, который собирает установщик.

    Всё скачанное лежит в installer\downloads — при повторной сборке заново не качается.
    Параметры:  -Version 1.0.1   номер версии в имени установщика
                -Fresh           удалить скачанное и скачать заново (чтобы взять свежие версии)
                -CertThumbprint  отпечаток сертификата подписи кода (если он уже куплен и стоит
                                 в хранилище Windows) — тогда ShopBase.exe и установщик будут
                                 подписаны; подробнее — docs\CODE_SIGNING.md
                -SignDlib и -SignMetadata — второй способ подписи: облако Microsoft
                                 (Trusted Signing / Artifact Signing), ключа на машине нет

    Если что-то не скачалось (сайт недоступен, изменился адрес) — скрипт скажет, какой файл взять
    вручную; тогда запустите build_installer.ps1 с параметрами (см. docs\INSTALLER.md).
#>
param(
    [string]$Version = '1.0.0',
    [switch]$Fresh,
    [string]$CertThumbprint = '',
    [string]$SignDlib = '',
    [string]$SignMetadata = '',
    [string]$SignTool = ''
)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
try { [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12 } catch { }
Add-Type -AssemblyName System.IO.Compression.FileSystem

$here = $PSScriptRoot
$dl   = Join-Path $here 'downloads'

function Step([string]$Text) {
    Write-Host ''
    Write-Host ('== ' + $Text + ' ==') -ForegroundColor Cyan
}

function Fail([string]$Text) {
    Write-Host ''
    Write-Host ('ОШИБКА: ' + $Text) -ForegroundColor Red
    exit 1
}

function Get-File([string]$Url, [string]$Dest) {
    if (Test-Path -LiteralPath $Dest) {
        Write-Host ('Уже скачано: ' + (Split-Path -Leaf $Dest))
        return
    }
    Write-Host ('Скачиваю ' + $Url)
    $tmp = $Dest + '.part'
    $wc = New-Object System.Net.WebClient
    try {
        $wc.DownloadFile($Url, $tmp)
    } finally {
        $wc.Dispose()
    }
    Move-Item -LiteralPath $tmp -Destination $Dest -Force
}

function Test-Url([string]$Url) {
    try {
        $req = [System.Net.HttpWebRequest]::Create($Url)
        $req.Method = 'HEAD'
        $req.Timeout = 15000
        $resp = $req.GetResponse()
        $resp.Close()
        return $true
    } catch {
        return $false
    }
}

function Find-Iscc {
    $bases = @(${env:ProgramFiles(x86)}, $env:ProgramFiles, (Join-Path $env:LOCALAPPDATA 'Programs')) | Where-Object { $_ }
    foreach ($folder in @('Inno Setup 7', 'Inno Setup 6')) {
        foreach ($b in $bases) {
            $candidate = Join-Path $b ($folder + '\ISCC.exe')
            if (Test-Path -LiteralPath $candidate) { return $candidate }
        }
    }
    return $null
}

if ($Fresh -and (Test-Path -LiteralPath $dl)) { Remove-Item -LiteralPath $dl -Recurse -Force }
New-Item -ItemType Directory -Force -Path $dl | Out-Null

# ---------------------------------------------------------------- 1. PHP
Step '1/5  PHP'
$phpZip = $null
try {
    $wc = New-Object System.Net.WebClient
    $json = $wc.DownloadString('https://windows.php.net/downloads/releases/releases.json') | ConvertFrom-Json
    $wc.Dispose()
    foreach ($branch in @('8.3', '8.4')) {
        $b = $json.$branch
        if (-not $b) { continue }
        $keys = @($b.PSObject.Properties.Name | Where-Object { $_ -match '^nts-vs\d+-x64$' } | Sort-Object -Descending)
        if ($keys.Count -eq 0) { continue }
        $pkg  = $b.($keys[0])
        $path = $pkg.zip.path
        $sha  = $pkg.zip.sha256
        if (-not $path) { continue }
        $dest = Join-Path $dl $path
        Get-File ('https://windows.php.net/downloads/releases/' + $path) $dest
        if ($sha) {
            $actual = (Get-FileHash -LiteralPath $dest -Algorithm SHA256).Hash
            if ($actual -ne $sha) {
                Remove-Item -LiteralPath $dest -Force
                throw 'не совпала контрольная сумма PHP'
            }
            Write-Host 'Контрольная сумма PHP совпала.'
        }
        $phpZip = $dest
        break
    }
} catch {
    Write-Host ('Не удалось получить PHP автоматически: ' + $_.Exception.Message) -ForegroundColor Yellow
}
if (-not $phpZip) {
    Fail ('Не получилось скачать PHP. Скачайте вручную zip «Non Thread Safe, x64» с https://windows.php.net/download/ ' +
          'и запустите build_installer.ps1 с параметром -PhpZip (см. docs\INSTALLER.md).')
}

# ---------------------------------------------------------------- 2. MariaDB
Step '2/5  MariaDB'
$dbZip = $null
for ($p = 30; ($p -ge 6) -and (-not $dbZip); $p--) {
    $name = 'mariadb-10.11.' + $p + '-winx64.zip'
    $url  = 'https://archive.mariadb.org/mariadb-10.11.' + $p + '/winx64-packages/' + $name
    $dest = Join-Path $dl $name
    if ((Test-Path -LiteralPath $dest) -or (Test-Url $url)) {
        Get-File $url $dest
        $dbZip = $dest
    }
}
if (-not $dbZip) {
    Fail ('Не получилось скачать MariaDB. Скачайте вручную пакет ZIP для Windows x64 (серия 10.11 или 11.4) с https://mariadb.org/download/ ' +
          'и запустите build_installer.ps1 с параметром -MariaDbZip (см. docs\INSTALLER.md).')
}
# Проверка, что архив целый и в нём есть сервер базы (иначе сборка упала бы позже и непонятно почему).
$zip = [System.IO.Compression.ZipFile]::OpenRead($dbZip)
try {
    $hasServer = $false
    foreach ($e in $zip.Entries) {
        if ($e.FullName -match '(^|/)bin/(mariadbd|mysqld)\.exe$') { $hasServer = $true; break }
    }
} finally {
    $zip.Dispose()
}
if (-not $hasServer) {
    Remove-Item -LiteralPath $dbZip -Force
    Fail 'Скачанный архив MariaDB повреждён или не тот. Запустите скрипт ещё раз (он скачает заново).'
}

# ---------------------------------------------------------------- 3. сертификаты и Visual C++
Step '3/5  Сертификаты и Visual C++'
$ca = Join-Path $dl 'cacert.pem'
$vc = Join-Path $dl 'vc_redist.x64.exe'
try { Get-File 'https://curl.se/ca/cacert.pem' $ca } catch {
    Write-Host ('Сертификаты не скачались (' + $_.Exception.Message + ') - соберу без них, Telegram возьмёт сертификаты Windows.') -ForegroundColor Yellow
    $ca = ''
}
try { Get-File 'https://aka.ms/vs/17/release/vc_redist.x64.exe' $vc } catch {
    Write-Host ('Visual C++ не скачался (' + $_.Exception.Message + ') - соберу без него. На чистой Windows PHP может не запуститься.') -ForegroundColor Yellow
    $vc = ''
}

# ---------------------------------------------------------------- 4. Inno Setup
Step '4/5  Компилятор установщиков (Inno Setup)'
$iscc = Find-Iscc
if ($iscc) {
    Write-Host ('Уже установлен: ' + $iscc)
} else {
    # Сначала winget (есть в Windows 10/11, сам проверяет подпись пакета); старый адрес jrsoftware.org/download.php/is.exe
    # с ноября 2026 отдаёт 404 — поэтому запасной путь — релиз на GitHub автора Inno Setup.
    $winget = Get-Command winget.exe -ErrorAction SilentlyContinue
    if ($winget) {
        Write-Host 'Устанавливаю Inno Setup через winget (только для вашей учётной записи)...'
        & $winget.Source install --id JRSoftware.InnoSetup -e --scope user --silent --accept-package-agreements --accept-source-agreements | Out-Host
        $iscc = Find-Iscc
    }
    if (-not $iscc) {
        $isExe = Join-Path $dl 'innosetup.exe'
        Get-File 'https://github.com/jrsoftware/issrc/releases/download/is-6_7_3/innosetup-6.7.3.exe' $isExe
        Write-Host 'Устанавливаю Inno Setup (тихо, только для вашей учётной записи)...'
        Start-Process -FilePath $isExe -ArgumentList @('/VERYSILENT', '/SUPPRESSMSGBOXES', '/NORESTART', '/CURRENTUSER') -Wait | Out-Null
    }
    $iscc = Find-Iscc
    if (-not $iscc) {
        Fail 'Inno Setup не установился. Скачайте и установите его вручную с https://jrsoftware.org/isdl.php и запустите скрипт снова.'
    }
}

# ---------------------------------------------------------------- 5. сборка
Step '5/5  Сборка установщика'
$buildArgs = @{
    PhpZip     = $phpZip
    MariaDbZip = $dbZip
    Version    = $Version
    Iscc       = $iscc
}
if ($vc) { $buildArgs.VcRedist = $vc }
if ($ca) { $buildArgs.CaBundle = $ca }
if ($CertThumbprint) { $buildArgs.CertThumbprint = $CertThumbprint }
if ($SignDlib) { $buildArgs.SignDlib = $SignDlib }
if ($SignMetadata) { $buildArgs.SignMetadata = $SignMetadata }
if ($SignTool) { $buildArgs.SignTool = $SignTool }
& (Join-Path $here 'build_installer.ps1') @buildArgs
