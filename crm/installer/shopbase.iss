; ===========================================================================
;  ShopBase — скрипт установщика (Inno Setup 6.3 или новее).
;
;  Собирается скриптом installer\build_installer.ps1 (он сам подготовит папку
;  stage и вызовет ISCC.exe) — руками этот файл запускать не нужно.
;  Подробности и порядок сборки: docs\INSTALLER.md.
;
;  Что делает готовый установщик (этап 6):
;    - один файл ShopBase-Setup-<версия>.exe: внутри программа, портативные PHP и MariaDB, Visual C++;
;    - ставит программу в C:\ShopBase (путь БЕЗ пробелов и кириллицы), без прав администратора
;      (их спросит только установка Visual C++, если её нет);
;    - ярлыки ShopBase.exe в меню «Пуск» и на рабочем столе, по желанию — автозапуск при входе в Windows;
;    - ДАННЫЕ (база, фото, логотип, копии, config.php) лежат отдельно — в C:\ProgramData\ShopBase; установщик
;      и удаление их не трогают, поэтому обновление и переустановка данные не теряют;
;    - при обновлении сначала останавливает работающую программу (с копией базы);
;    - этап 7.10b: ярлыки «ShopBase» лаунчер потом заменяет ярлыками с названием магазина (список —
;      <данные>\brand\shortcuts.txt); удаление программы убирает и их (RemoveBrandShortcuts);
;    - этап 7.14b: правило брандмауэра для доступа с телефона создаёт лаунчер, когда владелец включит доступ;
;      удаление убирает его (RemoveFirewallRule) и просит права администратора, только если правило есть.
;  Файл сохранён в UTF-8 с BOM — иначе кириллица в Inno Setup портится.
; ===========================================================================

#ifndef AppVersion
  #define AppVersion "1.0.0"
#endif
#ifndef StageDir
  #define StageDir "stage"
#endif
#define VcRedist AddBackslash(StageDir) + "vcredist\vc_redist.x64.exe"
#define AppExe "{app}\ShopBase.exe"
; То же имя — в launch.ps1 ($FwRuleName).
#define FwRule "ShopBase LAN"

[Setup]
AppId={{3B9E6C2A-5D71-4F0B-A8C4-7E2D19F6B053}
AppName=ShopBase
AppVerName=ShopBase {#AppVersion}
AppVersion={#AppVersion}
AppPublisher=ShopBase
VersionInfoVersion={#AppVersion}
VersionInfoProductName=ShopBase
DefaultDirName=C:\ShopBase
DefaultGroupName=ShopBase
DisableProgramGroupPage=yes
PrivilegesRequired=lowest
ArchitecturesAllowed=x64compatible
ArchitecturesInstallIn64BitMode=x64compatible
OutputDir=output
OutputBaseFilename=ShopBase-Setup-{#AppVersion}
SetupIconFile={#StageDir}\launcher\app_icon.ico
UninstallDisplayIcon={app}\ShopBase.exe
UninstallDisplayName=ShopBase
Compression=lzma2/max
SolidCompression=yes
WizardStyle=modern
CloseApplications=no
RestartApplications=no

[Languages]
Name: "russian"; MessagesFile: "compiler:Languages\Russian.isl"
Name: "english"; MessagesFile: "compiler:Default.isl"

[CustomMessages]
russian.PathWarn=Путь установки не должен содержать пробелов и русских букв (иначе PHP и база данных могут не запуститься).%n%nВыберите, например: C:\ShopBase
english.PathWarn=The install path must not contain spaces or non-English letters (PHP and the database may fail to start).%n%nFor example: C:\ShopBase
russian.DataKept=Программа удалена, но ваши данные СОХРАНЕНЫ (база, копии, фото, логотип, настройки) в папке:%n%n  %1%n%nЕсли они больше не нужны, удалите эту папку вручную.
english.DataKept=The program was removed, but your data was KEPT (database, backups, photos, logo, settings) in:%n%n  %1%n%nIf you no longer need it, delete that folder manually.
russian.FwKept=Правило брандмауэра Windows «%1» осталось: Windows не получила разрешение его удалить.%n%nПрограмма удалена, поэтому открыть по нему нечего. Убрать его можно в окне «Монитор брандмауэра Защитника Windows» → «Правила для входящих подключений».
english.FwKept=The Windows Firewall rule "%1" was kept: Windows did not get permission to remove it.%n%nThe program is removed, so the rule no longer opens anything. You can delete it in "Windows Defender Firewall with Advanced Security" > "Inbound Rules".
russian.VcRedistStatus=Установка компонентов Microsoft Visual C++...
english.VcRedistStatus=Installing Microsoft Visual C++ components...
russian.StopStatus=Останавливаю работающую программу ShopBase (с копией базы)...
english.StopStatus=Stopping the running ShopBase (with a database backup)...
russian.StopLink=Остановить ShopBase
english.StopLink=Stop ShopBase
russian.CheckLink=Проверка ShopBase
english.CheckLink=Check ShopBase
russian.DataLink=Папка с данными ShopBase
english.DataLink=ShopBase data folder
russian.StartupTask=Запускать ShopBase при входе в Windows
english.StartupTask=Start ShopBase when I sign in to Windows

[Tasks]
Name: "desktopicon"; Description: "{cm:CreateDesktopIcon}"; GroupDescription: "{cm:AdditionalIcons}"
Name: "startup"; Description: "{cm:StartupTask}"; GroupDescription: "{cm:AdditionalIcons}"; Flags: unchecked

[InstallDelete]
; Обновление: старый код программы убираем целиком, чтобы удалённые в новой версии файлы не остались
; (например, прежний статический manifest.json перекрывал бы новый). Данных здесь нет — они в ProgramData.
Type: filesandordirs; Name: "{app}\app\app"
Type: filesandordirs; Name: "{app}\app\lang"
Type: filesandordirs; Name: "{app}\app\database"
Type: filesandordirs; Name: "{app}\app\scripts"
Type: filesandordirs; Name: "{app}\app\public\assets"
Type: files; Name: "{app}\app\public\manifest.json"

[Files]
Source: "{#StageDir}\app\*"; DestDir: "{app}\app"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "{#StageDir}\runtime\*"; DestDir: "{app}\runtime"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "{#StageDir}\launcher\*"; DestDir: "{app}\launcher"; Flags: recursesubdirs createallsubdirs ignoreversion
Source: "{#StageDir}\ShopBase.exe"; DestDir: "{app}"; Flags: ignoreversion
#if FileExists(VcRedist)
Source: "{#VcRedist}"; DestDir: "{tmp}"; Flags: deleteafterinstall; Check: VcRedistNeeded
#endif

[Icons]
Name: "{group}\ShopBase"; Filename: "{#AppExe}"; WorkingDir: "{app}"
Name: "{autodesktop}\ShopBase"; Filename: "{#AppExe}"; WorkingDir: "{app}"; Tasks: desktopicon
Name: "{userstartup}\ShopBase"; Filename: "{#AppExe}"; WorkingDir: "{app}"; Tasks: startup
Name: "{group}\{cm:StopLink}"; Filename: "{#AppExe}"; Parameters: "-Stop"; WorkingDir: "{app}"
Name: "{group}\{cm:CheckLink}"; Filename: "{#AppExe}"; Parameters: "-Check"; WorkingDir: "{app}"
Name: "{group}\{cm:DataLink}"; Filename: "{#AppExe}"; Parameters: "-OpenData"; WorkingDir: "{app}"

[Run]
#if FileExists(VcRedist)
Filename: "{tmp}\vc_redist.x64.exe"; Parameters: "/install /quiet /norestart"; StatusMsg: "{cm:VcRedistStatus}"; Flags: shellexec waituntilterminated; Check: VcRedistNeeded
#endif
Filename: "{#AppExe}"; Description: "{cm:LaunchProgram,ShopBase}"; Flags: nowait postinstall skipifsilent

[UninstallRun]
; Перед удалением останавливаем сервер и базу (заодно делается последняя копия), без окон-сообщений.
Filename: "{#AppExe}"; Parameters: "-Stop -Quiet"; Flags: runhidden waituntilterminated; RunOnceId: "StopShopBase"

[UninstallDelete]
; Удаляем то, что программа создаёт сама рядом с собой (php.ini и т. п.). Папка данных (ProgramData\ShopBase)
; здесь НЕ перечислена — Inno Setup её не тронет.
Type: filesandordirs; Name: "{app}\runtime"
Type: filesandordirs; Name: "{app}\launcher"
Type: filesandordirs; Name: "{app}\app"

[Code]
// Нужна ли установка Microsoft Visual C++ 2015-2022 (x64): без неё не запускаются ни PHP, ни MariaDB.
function VcRedistNeeded: Boolean;
var
  Installed, Bld: Cardinal;
begin
  Result := True;
  if RegQueryDWordValue(HKLM, 'SOFTWARE\Microsoft\VisualStudio\14.0\VC\Runtimes\x64', 'Installed', Installed) then
  begin
    if Installed = 1 then
    begin
      Result := False;
      // Совсем старая сборка (до VS2019) PHP не подойдёт — тогда ставим свежую.
      if RegQueryDWordValue(HKLM, 'SOFTWARE\Microsoft\VisualStudio\14.0\VC\Runtimes\x64', 'Bld', Bld) then
        if Bld < 30000 then
          Result := True;
    end;
  end;
end;

// Где лежат данные (так же считает лаунчер: data-location.txt рядом с программой или C:\ProgramData\ShopBase).
function DataDir(Param: String): String;
var
  S: AnsiString;
begin
  Result := ExpandConstant('{commonappdata}\ShopBase');
  if LoadStringFromFile(ExpandConstant('{app}\data-location.txt'), S) then
    if Trim(String(S)) <> '' then
      Result := Trim(String(S));
end;

// Путь установки: только латиница, без пробелов.
function NextButtonClick(CurPageID: Integer): Boolean;
var
  Dir: String;
  I: Integer;
begin
  Result := True;
  if CurPageID = wpSelectDir then
  begin
    Dir := WizardDirValue;
    for I := 1 to Length(Dir) do
    begin
      if (Dir[I] = ' ') or (Ord(Dir[I]) > 127) then
      begin
        MsgBox(CustomMessage('PathWarn'), mbError, MB_OK);
        Result := False;
        Exit;
      end;
    end;
  end;
end;

// Обновление поверх работающей программы: сами останавливаем её (копия базы, закрытие окон, остановка сервера
// и базы) — иначе файлы runtime заняты и не заменятся. Работает и в тихом режиме (/VERYSILENT), в отличие от AppMutex.
procedure CurStepChanged(CurStep: TSetupStep);
var
  Code: Integer;
begin
  if (CurStep = ssInstall) and FileExists(ExpandConstant('{#AppExe}')) then
  begin
    WizardForm.StatusLabel.Caption := CustomMessage('StopStatus');
    Exec(ExpandConstant('{#AppExe}'), '-Stop -Quiet', ExpandConstant('{app}'), SW_HIDE, ewWaitUntilTerminated, Code);
  end;
end;

// Этап 7.10b: лаунчер переименовывает ярлыки по названию магазина («Made in Moda.lnk» вместо «ShopBase.lnk»), и
// Inno Setup о них не знает. Их список — в <данные>\brand\shortcuts.txt (первая строка — отпечаток, дальше пути
// .lnk); удаляем только файлы .lnk из него и опустевшие папки внутри «Пуска». Остальное в папке данных не трогаем.
procedure RemoveBrandShortcuts;
var
  Lines: TArrayOfString;
  I: Integer;
  ListFile, F, Dir, Progs: String;
begin
  ListFile := AddBackslash(DataDir('')) + 'brand\shortcuts.txt';
  if not LoadStringsFromFile(ListFile, Lines) then
    Exit;
  Progs := AddBackslash(ExpandConstant('{userprograms}'));
  for I := 0 to GetArrayLength(Lines) - 1 do
  begin
    F := Trim(Lines[I]);
    if (CompareText(ExtractFileExt(F), '.lnk') = 0) and FileExists(F) then
    begin
      DeleteFile(F);
      Dir := ExtractFileDir(F);
      if (Pos(Lowercase(Progs), Lowercase(AddBackslash(Dir))) = 1) and (CompareText(AddBackslash(Dir), Progs) <> 0) then
        RemoveDir(Dir);
    end;
  end;
  DeleteFile(ListFile);
end;

// Этап 7.14b: правило брандмауэра «ShopBase LAN» (его создаёт лаунчер). Есть ли оно, смотрим в реестре — прав для
// этого не нужно. Нет — ничего не спрашиваем. В команде с правами администратора только постоянное имя правила.
function FirewallRuleExists: Boolean;
var
  Names: TArrayOfString;
  I: Integer;
  Key, Value: String;
begin
  Result := False;
  Key := 'SYSTEM\CurrentControlSet\Services\SharedAccess\Parameters\FirewallPolicy\FirewallRules';
  if not RegGetValueNames(HKLM, Key, Names) then
    Exit;
  for I := 0 to GetArrayLength(Names) - 1 do
    if RegQueryStringValue(HKLM, Key, Names[I], Value) and (Pos('|Name={#FwRule}|', Value) > 0) then
    begin
      Result := True;
      Exit;
    end;
end;

procedure RemoveFirewallRule;
var
  Code: Integer;
begin
  // Поставят программу снова — лаунчер спросит про правило заново.
  DeleteFile(AddBackslash(DataDir('')) + 'net\firewall-asked.txt');
  if not FirewallRuleExists then
    Exit;
  ShellExec('runas', ExpandConstant('{sys}\netsh.exe'), 'advfirewall firewall delete rule name="{#FwRule}"', '',
    SW_HIDE, ewWaitUntilTerminated, Code);
  if FirewallRuleExists and (not UninstallSilent) then
    MsgBox(FmtMessage(CustomMessage('FwKept'), ['{#FwRule}']), mbInformation, MB_OK);
end;

procedure CurUninstallStepChanged(CurUninstallStep: TUninstallStep);
begin
  if CurUninstallStep = usUninstall then
    RemoveBrandShortcuts;
  // После остановки программы: иначе она заметила бы пропажу правила и спросила про него.
  if CurUninstallStep = usPostUninstall then
    RemoveFirewallRule;
  if (CurUninstallStep = usPostUninstall) and (not UninstallSilent) then
    MsgBox(FmtMessage(CustomMessage('DataKept'), [DataDir('')]), mbInformation, MB_OK);
end;
