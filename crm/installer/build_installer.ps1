<#
.SYNOPSIS
    Собирает установщик ShopBase (ShopBase-Setup-<версия>.exe).

.DESCRIPTION
    Запускать на компьютере с Windows, где установлен Inno Setup 6.3+ (https://jrsoftware.org/isinfo.php).
    Интернет скрипту НЕ нужен — два больших пакета (PHP и MariaDB) вы скачиваете заранее сами,
    с официальных сайтов, и указываете пути к ним. Так вы точно знаете, какие версии вошли в программу.

    Что скачать (подробности и ссылки — в docs\INSTALLER.md):
      -PhpZip      PHP для Windows, x64, Non Thread Safe (NTS), zip      с https://windows.php.net/download/
      -MariaDbZip  MariaDB для Windows x64, пакет ZIP (не MSI)           с https://mariadb.org/download/
      -VcRedist    (по желанию) vc_redist.x64.exe от Microsoft           — тогда установщик сам доставит
                   Visual C++, если её нет на компьютере (без неё PHP и MariaDB не запустятся)
      -CaBundle    (по желанию) cacert.pem с https://curl.se/docs/caextract.html — сертификаты для Telegram
      Цифровая подпись (по желанию, подробно — docs\CODE_SIGNING.md). Два способа, выбрать нужно один:
      -CertThumbprint  отпечаток обычного сертификата (Certum, SSL.com, DigiCert…) из хранилища Windows:
                   сертификат лежит на USB-токене или в облачном HSM с драйвером.
      -SignDlib    путь к Azure.CodeSigning.Dlib.dll для облачной подписи Microsoft (Trusted Signing /
                   Artifact Signing); вместе с ним обязателен -SignMetadata — путь к metadata.json
                   (Endpoint, CodeSigningAccountName, CertificateProfileName).
                   Без этих параметров всё как раньше: файлы не подписываются, покупатель видит
                   «Windows защитила ваш компьютер». Рядом: -SignTool (путь к signtool.exe, обычно
                   находится сам), -TimestampUrl (служба меток времени; без него берётся подходящая
                   для выбранного способа) и -SignDescription (подпись в окне UAC).

    Пример:
      .\build_installer.ps1 -PhpZip C:\dl\php-8.3.14-nts-Win32-vs16-x64.zip `
          -MariaDbZip C:\dl\mariadb-11.4.4-winx64.zip -VcRedist C:\dl\vc_redist.x64.exe `
          -CaBundle C:\dl\cacert.pem -Version 1.0.0

    Результат: installer\output\ShopBase-Setup-<версия>.exe
#>
param(
    [Parameter(Mandatory = $true)][string]$PhpZip,
    [Parameter(Mandatory = $true)][string]$MariaDbZip,
    [string]$VcRedist = '',
    [string]$CaBundle = '',
    [string]$Version = '1.0.0',
    [string]$Iscc = '',
    [string]$CertThumbprint = '',
    [string]$SignDlib = '',
    [string]$SignMetadata = '',
    [string]$SignTool = '',
    [string]$TimestampUrl = '',
    [string]$SignDescription = 'ShopBase'
)

$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.IO.Compression.FileSystem

$here    = $PSScriptRoot
$project = Split-Path -Parent $here
$stage   = Join-Path $here 'stage'

function Step([string]$Text) {
    Write-Host ''
    Write-Host ('== ' + $Text + ' ==') -ForegroundColor Cyan
}

function Fail([string]$Text) {
    Write-Host ('ОШИБКА: ' + $Text) -ForegroundColor Red
    exit 1
}

# Подпись кода. Вызывается для ShopBase.exe и для готового установщика; без параметров подписи
# не делает ничего — сборка без сертификата должна работать ровно как раньше.
# Два способа (выбирается в блоке проверок ниже, $script:SignMode):
#   thumbprint — обычный сертификат в хранилище Windows: signtool /sha1 <отпечаток>;
#   dlib       — облачная подпись Microsoft: ключа на машине нет, signtool вызывает библиотеку
#                Azure.CodeSigning.Dlib.dll (/dlib) с настройками из metadata.json (/dmdf).
# Метка времени (/tr) обязательна в обоих: без неё подпись «протухает» вместе с сертификатом,
# и уже собранный установщик у магазина снова станет «неизвестным издателем» (у Microsoft сертификат
# живёт всего три дня, там без метки времени подпись бессмысленна).
function Invoke-CodeSign([string]$Path) {
    if (-not $script:SignMode) { return }
    if ($script:SignMode -eq 'dlib') {
        & $script:SignToolPath sign /fd SHA256 /dlib $SignDlib /dmdf $SignMetadata `
            /tr $script:SignTimestampUrl /td SHA256 /d $SignDescription $Path
    } else {
        & $script:SignToolPath sign /fd SHA256 /sha1 $CertThumbprint `
            /tr $script:SignTimestampUrl /td SHA256 /d $SignDescription $Path
    }
    if ($LASTEXITCODE -ne 0) {
        Fail ('Не удалось подписать ' + $Path + ' (signtool вернул код ' + $LASTEXITCODE + ').')
    }
    & $script:SignToolPath verify /pa /q $Path
    if ($LASTEXITCODE -ne 0) {
        Fail ('Подпись легла, но Windows её не принимает: ' + $Path + ' (signtool verify, код ' + $LASTEXITCODE + ').')
    }
    Write-Host ('Подписано: ' + $Path) -ForegroundColor Green
}

# -------------------------- проверки аргументов --------------------------
Step 'Проверяю, что всё нужное есть'
foreach ($f in @($PhpZip, $MariaDbZip)) {
    if (-not (Test-Path -LiteralPath $f)) { Fail ('Не найден файл: ' + $f) }
}
foreach ($f in @($VcRedist, $CaBundle)) {
    if ($f -and -not (Test-Path -LiteralPath $f)) { Fail ('Не найден файл: ' + $f) }
}
# .NET (распаковка zip) не знает про Set-Location и считает относительные пути от своей папки,
# а не от текущей. Без этого сборка с .\downloads\... падала на распаковке PHP — уже после
# того, как проверки сказали «всё на месте».
$PhpZip = (Resolve-Path -LiteralPath $PhpZip).Path
$MariaDbZip = (Resolve-Path -LiteralPath $MariaDbZip).Path
if ($VcRedist) { $VcRedist = (Resolve-Path -LiteralPath $VcRedist).Path }
if ($CaBundle) { $CaBundle = (Resolve-Path -LiteralPath $CaBundle).Path }
if ($Version -notmatch '^\d{1,4}(\.\d{1,4}){0,3}$') {
    Fail ('Версия должна быть числами через точку, например 1.0.4 (получено: ' + $Version + ').')
}
if (-not (Test-Path -LiteralPath (Join-Path $project 'public\index.php'))) {
    Fail 'Не нахожу проект: скрипт должен лежать в папке installer внутри qarz-pro.'
}

# -------------------------- подпись кода (по желанию) --------------------------
$script:SignMode = ''
$script:SignToolPath = ''
$script:SignTimestampUrl = ''
if ($CertThumbprint -and $SignDlib) {
    Fail 'Выберите один способ подписи: либо -CertThumbprint (обычный сертификат), либо -SignDlib с -SignMetadata (облачная подпись Microsoft). Оба сразу — нельзя.'
}
if ($SignMetadata -and -not $SignDlib) {
    Fail '-SignMetadata без -SignDlib ничего не даст: metadata.json читает именно библиотека Azure.CodeSigning.Dlib.dll. Укажите оба параметра.'
}
if ($CertThumbprint) { $script:SignMode = 'thumbprint' } elseif ($SignDlib) { $script:SignMode = 'dlib' }
if ($script:SignMode) {
    if ($PSBoundParameters.ContainsKey('TimestampUrl') -and (-not $TimestampUrl)) {
        Fail 'Без метки времени подпись протухнет вместе с сертификатом. Укажите -TimestampUrl или не задавайте его вовсе (возьмётся значение по умолчанию).'
    }
    $script:SignTimestampUrl = $TimestampUrl
    if (-not $script:SignTimestampUrl) {
        if ($script:SignMode -eq 'dlib') {
            $script:SignTimestampUrl = 'http://timestamp.acs.microsoft.com'
        } else {
            $script:SignTimestampUrl = 'http://timestamp.digicert.com'
        }
    }
    if ($script:SignMode -eq 'thumbprint') {
        if ($CertThumbprint -notmatch '^[0-9A-Fa-f]{40}$') {
            Fail ('Отпечаток сертификата — это 40 шестнадцатеричных знаков без пробелов (получено: ' + $CertThumbprint + ').')
        }
    } else {
        if (-not (Test-Path -LiteralPath $SignDlib)) {
            Fail ('Не найдена библиотека облачной подписи: ' + $SignDlib + '. Поставьте её командой winget install -e --id Microsoft.Azure.ArtifactSigningClientTools (см. docs\CODE_SIGNING.md).')
        }
        if ((Split-Path -Leaf $SignDlib) -ne 'Azure.CodeSigning.Dlib.dll') {
            Fail ('-SignDlib должен указывать именно на Azure.CodeSigning.Dlib.dll из папки x64 (получено: ' + (Split-Path -Leaf $SignDlib) + ').')
        }
        if (-not $SignMetadata) {
            Fail 'Для облачной подписи нужен ещё -SignMetadata — путь к metadata.json с адресом и именами вашего аккаунта подписи.'
        }
        if (-not (Test-Path -LiteralPath $SignMetadata)) {
            Fail ('Не найден файл настроек подписи: ' + $SignMetadata)
        }
        $meta = $null
        try {
            $meta = Get-Content -LiteralPath $SignMetadata -Raw -Encoding UTF8 | ConvertFrom-Json
        } catch {
            Fail ('Файл ' + $SignMetadata + ' не похож на JSON. Образец — docs\CODE_SIGNING.md.')
        }
        foreach ($key in @('Endpoint', 'CodeSigningAccountName', 'CertificateProfileName')) {
            if (-not $meta.$key) {
                Fail ('В ' + $SignMetadata + ' нет обязательного поля ' + $key + '. Образец — docs\CODE_SIGNING.md.')
            }
        }
    }
    $script:SignToolPath = $SignTool
    if (-not $script:SignToolPath) {
        # signtool.exe приходит с Windows SDK: берём самую новую сборку x64.
        foreach ($kitBase in @(${env:ProgramFiles(x86)}, $env:ProgramFiles)) {
            if (-not $kitBase) { continue }
            $kitDir = Join-Path $kitBase 'Windows Kits\10\bin'
            if (-not (Test-Path -LiteralPath $kitDir)) { continue }
            $found = Get-ChildItem -LiteralPath $kitDir -Filter 'signtool.exe' -Recurse -ErrorAction SilentlyContinue |
                Where-Object { $_.FullName -like '*\x64\*' } | Sort-Object FullName -Descending | Select-Object -First 1
            if ($found -and (-not $script:SignToolPath)) { $script:SignToolPath = $found.FullName }
        }
    }
    if (-not $script:SignToolPath -or -not (Test-Path -LiteralPath $script:SignToolPath)) {
        Fail 'Не найден signtool.exe. Поставьте Windows SDK («Windows App Certification Kit» хватает) или укажите путь параметром -SignTool.'
    }
    if ($script:SignMode -eq 'dlib') {
        Write-Host ('Подпись кода (облако Microsoft): ' + $script:SignToolPath + ', библиотека ' + $SignDlib)
    } else {
        Write-Host ('Подпись кода: ' + $script:SignToolPath + ', отпечаток ' + $CertThumbprint)
    }
    Write-Host ('Метка времени: ' + $script:SignTimestampUrl)
} else {
    Write-Host 'Сертификат не указан (нет ни -CertThumbprint, ни -SignDlib): файлы не будут подписаны, при установке Windows покажет «Windows защитила ваш компьютер». Как это исправить - docs\CODE_SIGNING.md.' -ForegroundColor Yellow
}

if (-not $Iscc) {
    $bases = @(${env:ProgramFiles(x86)}, $env:ProgramFiles, (Join-Path $env:LOCALAPPDATA 'Programs')) | Where-Object { $_ }
    foreach ($folder in @('Inno Setup 7', 'Inno Setup 6')) {
        foreach ($b in $bases) {
            $candidate = Join-Path $b ($folder + '\ISCC.exe')
            if ((-not $Iscc) -and (Test-Path -LiteralPath $candidate)) { $Iscc = $candidate }
        }
    }
}
if (-not $Iscc -or -not (Test-Path -LiteralPath $Iscc)) {
    Fail 'Не найден компилятор Inno Setup (ISCC.exe). Установите Inno Setup 6.3 или новее либо укажите путь параметром -Iscc.'
}
Write-Host ('Inno Setup: ' + $Iscc)

# -------------------------- чистая папка сборки --------------------------
Step 'Готовлю папку сборки'
if (Test-Path -LiteralPath $stage) { Remove-Item -LiteralPath $stage -Recurse -Force }
New-Item -ItemType Directory -Force -Path $stage | Out-Null

# -------------------------- 1. программа --------------------------
Step '1/5  Копирую программу (без ваших данных, фото и демо-файлов)'
$projectDest = Join-Path $stage 'app'
# Не копируем: сам installer, служебное, config.php (создаётся при первом запуске), загруженные фото
# (public\uploads — в т.ч. демо-фото), журналы, .bat-файлы со старыми путями H:\..., zip-архивы.
# Этап 6: storage (там могут быть копии и журналы разработчика), tests, docs и служебные папки в программу не идут —
# данные программа держит в C:\ProgramData\ShopBase, а нужные папки создаёт сама.
$null = robocopy $project $projectDest /E /NFL /NDL /NJH /NJS /NP `
    /XD installer .git .claude .github uploads storage logs run tests docs __pycache__ dev-tools docker node_modules `
    /XF (Join-Path $project 'config\config.php') *.bat *.zip *.sql.gz docker-compose.yml smoke.sh .gitignore .gitattributes
if ($LASTEXITCODE -ge 8) { Fail ('robocopy не смог скопировать проект (код ' + $LASTEXITCODE + ').') }
# Раньше здесь стояло «/XF config.php» — robocopy не различает регистр и молча выкидывал app\Core\Config.php:
# установленная программа падала с «Class App\Core\Config not found». Проверяем, что код на месте.
foreach ($must in @('app\Core\Config.php', 'app\Core\Paths.php', 'public\index.php', 'scripts\setup.php', 'scripts\router.php', 'config\config.example.php')) {
    if (-not (Test-Path -LiteralPath (Join-Path $projectDest $must))) { Fail ('В сборку не попал файл ' + $must) }
}
if (Test-Path -LiteralPath (Join-Path $projectDest 'config\config.php')) { Fail 'В сборку попал config\config.php разработчика (с паролями) - так нельзя.' }

# Номер версии — в файл version.txt рядом с кодом: программа показывает его в «Настройки → О программе»
# и кладёт в отчёт для поддержки (app\Core\AppVersion.php). Тот же номер уходит в Inno Setup (AppVersion)
# и в имя установщика, поэтому разъехаться они не могут.
$versionFile = Join-Path $projectDest 'version.txt'
[System.IO.File]::WriteAllText($versionFile, $Version, (New-Object System.Text.UTF8Encoding($false)))
Write-Host ('Версия сборки: ' + $Version + ' (' + $versionFile + ')')

# -------------------------- 2. PHP --------------------------
Step '2/5  Распаковываю PHP'
$phpDest = Join-Path $stage 'runtime\php'
New-Item -ItemType Directory -Force -Path $phpDest | Out-Null
[System.IO.Compression.ZipFile]::ExtractToDirectory($PhpZip, $phpDest)
if (-not (Test-Path -LiteralPath (Join-Path $phpDest 'php.exe'))) {
    Fail 'В архиве PHP нет php.exe в корне. Нужен обычный zip-пакет PHP для Windows (не Debug Pack, не Devel Pack).'
}
foreach ($ext in @('curl', 'fileinfo', 'gd', 'mbstring', 'openssl', 'pdo_mysql')) {
    $dll = Join-Path $phpDest ('ext\php_' + $ext + '.dll')
    if (-not (Test-Path -LiteralPath $dll)) { Fail ('В этом PHP нет расширения ' + $ext + ' (' + $dll + '). Скачайте официальный zip-пакет PHP.') }
}
if ($CaBundle) { Copy-Item -LiteralPath $CaBundle -Destination (Join-Path $phpDest 'cacert.pem') }

# -------------------------- 3. MariaDB --------------------------
Step '3/5  Распаковываю MariaDB (это может занять минуту)'
$tmp = Join-Path $stage '_mariadb_tmp'
[System.IO.Compression.ZipFile]::ExtractToDirectory($MariaDbZip, $tmp)
$dbRoot = $tmp
if (-not (Test-Path -LiteralPath (Join-Path $tmp 'bin'))) {
    $top = Get-ChildItem -LiteralPath $tmp -Directory | Select-Object -First 1
    if ($top) { $dbRoot = $top.FullName }
}
$dbBin = Join-Path $dbRoot 'bin'
if (-not (Test-Path -LiteralPath $dbBin)) { Fail 'В архиве MariaDB нет папки bin. Нужен пакет «ZIP» для Windows x64 (не MSI).' }
foreach ($names in @(@('mariadbd.exe', 'mysqld.exe'), @('mariadb-install-db.exe', 'mysql_install_db.exe'),
                     @('mariadb.exe', 'mysql.exe'), @('mariadb-admin.exe', 'mysqladmin.exe'),
                     @('mariadb-dump.exe', 'mysqldump.exe'))) {
    $found = $false
    foreach ($n in $names) { if (Test-Path -LiteralPath (Join-Path $dbBin $n)) { $found = $true } }
    if (-not $found) { Fail ('В MariaDB нет ' + ($names -join ' / ') + ' - это не тот пакет.') }
}
$dbDest = Join-Path $stage 'runtime\mariadb'
Move-Item -LiteralPath $dbRoot -Destination $dbDest
if (Test-Path -LiteralPath $tmp) { Remove-Item -LiteralPath $tmp -Recurse -Force }
# Тесты, примеры и готовая «пустая» база из пакета программе не нужны (своя база создаётся при первом запуске).
foreach ($junk in @('mysql-test', 'sql-bench', 'data', 'debug', 'docs')) {
    $jp = Join-Path $dbDest $junk
    if (Test-Path -LiteralPath $jp) { Remove-Item -LiteralPath $jp -Recurse -Force }
}

# -------------------------- 4. лаунчер и значок --------------------------
Step '4/5  Копирую лаунчер, значок и (если указан) Visual C++'
$launcherDest = Join-Path $stage 'launcher'
Copy-Item -LiteralPath (Join-Path $here 'launcher') -Destination $launcherDest -Recurse
# ShopBase.exe — маленький запускающий файл без окна консоли (launcher\ShopBase.cs), компилятор C# есть в любой Windows.
$csc = Join-Path $env:WINDIR 'Microsoft.NET\Framework64\v4.0.30319\csc.exe'
if (-not (Test-Path -LiteralPath $csc)) { $csc = Join-Path $env:WINDIR 'Microsoft.NET\Framework\v4.0.30319\csc.exe' }
if (-not (Test-Path -LiteralPath $csc)) { Fail 'Не найден компилятор C# из .NET Framework 4 (csc.exe) - он есть в любой Windows 10/11.' }
$exeOut = Join-Path $stage 'ShopBase.exe'
& $csc -nologo -target:winexe -platform:anycpu -optimize+ -codepage:65001 `
    ('-win32icon:' + (Join-Path $launcherDest 'app_icon.ico')) ('-out:' + $exeOut) (Join-Path $launcherDest 'ShopBase.cs')
if ($LASTEXITCODE -ne 0 -or -not (Test-Path -LiteralPath $exeOut)) { Fail 'Не удалось собрать ShopBase.exe (csc.exe).' }
# Подписываем ДО сборки установщика: внутрь установщика должен попасть уже подписанный файл.
Invoke-CodeSign $exeOut
if ($VcRedist) {
    $vcDir = Join-Path $stage 'vcredist'
    New-Item -ItemType Directory -Force -Path $vcDir | Out-Null
    Copy-Item -LiteralPath $VcRedist -Destination (Join-Path $vcDir 'vc_redist.x64.exe')
} else {
    Write-Host 'Visual C++ не указан (-VcRedist): установщик не сможет доставить её сам. На чистой Windows PHP может не запуститься.' -ForegroundColor Yellow
}

# -------------------------- 5. установщик --------------------------
Step '5/5  Собираю установщик (Inno Setup)'
$iss = Join-Path $here 'shopbase.iss'
& $Iscc ('/DStageDir=' + $stage) ('/DAppVersion=' + $Version) $iss
if ($LASTEXITCODE -ne 0) { Fail ('Inno Setup завершился с ошибкой (код ' + $LASTEXITCODE + ').') }

$exe = Join-Path $here ('output\ShopBase-Setup-' + $Version + '.exe')
if (Test-Path -LiteralPath $exe) {
    Invoke-CodeSign $exe
    $mb = [math]::Round((Get-Item -LiteralPath $exe).Length / 1MB, 1)
    Write-Host ''
    Write-Host ('ГОТОВО: ' + $exe + ' (' + $mb + ' МБ)') -ForegroundColor Green
    Write-Host 'Папку installer\stage можно удалить - она нужна только для сборки.'
} else {
    Fail 'Inno Setup отработал, но файл установщика не найден в installer\output.'
}
