// ShopBase — запускающий файл ShopBase.exe (этап 6).
//
// Зачем он нужен: ярлык вида «powershell.exe -WindowStyle Hidden -File launch.ps1» на долю секунды показывает чёрное
// окно консоли, у него значок PowerShell в «Пуске» и в диспетчере задач, а антивирусы относятся к таким ярлыкам
// настороженно. Этот маленький .exe со значком программы запускает launcher\launch.ps1 вообще без окна консоли.
// Вся логика (база, сервер, окно, трей, копии) — по-прежнему в launch.ps1: её проще читать и править.
//
// Собирается при сборке установщика (installer\build_installer.ps1) компилятором C#, который есть в любой Windows 10/11
// (.NET Framework 4.x, csc.exe) — ничего дополнительно ставить не нужно.
//
// Параметры (передаются в launch.ps1 как есть, другие игнорируются):
//   -Stop       остановить программу (ярлык «Остановить ShopBase»; при удалении — вместе с -Quiet)
//   -Check      проверка компьютера
//   -OpenData   открыть папку с данными
//   -Quiet      без окон-сообщений (для установщика)
using System;
using System.Diagnostics;
using System.IO;
using System.Reflection;
using System.Text;
using System.Windows.Forms;

[assembly: AssemblyTitle("ShopBase")]
[assembly: AssemblyProduct("ShopBase")]
[assembly: AssemblyDescription("ShopBase")]
[assembly: AssemblyCompany("ShopBase")]
[assembly: AssemblyVersion("1.0.0.0")]

internal static class ShopBaseLauncher
{
    private static readonly string[] Allowed = { "-Stop", "-Check", "-OpenData", "-Quiet" };

    [STAThread]
    private static int Main(string[] args)
    {
        string dir = AppDomain.CurrentDomain.BaseDirectory;
        string script = Path.Combine(dir, "launcher", "launch.ps1");
        string powershell = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.System),
            "WindowsPowerShell", "v1.0", "powershell.exe");

        if (!File.Exists(script) || !File.Exists(powershell))
        {
            MessageBox.Show("Не найдены файлы программы (" + script + "). Переустановите ShopBase.",
                "ShopBase", MessageBoxButtons.OK, MessageBoxIcon.Error);
            return 1;
        }

        StringBuilder cmd = new StringBuilder();
        cmd.Append("-NoProfile -NonInteractive -ExecutionPolicy Bypass -WindowStyle Hidden -File \"").Append(script).Append('"');
        bool wait = false;
        foreach (string a in args)
        {
            foreach (string ok in Allowed)
            {
                if (string.Equals(a, ok, StringComparison.OrdinalIgnoreCase))
                {
                    cmd.Append(' ').Append(ok);
                    if (ok == "-Stop") { wait = true; }
                }
            }
        }

        ProcessStartInfo si = new ProcessStartInfo(powershell, cmd.ToString());
        si.UseShellExecute = false;
        si.CreateNoWindow = true;
        si.WorkingDirectory = dir;
        try
        {
            using (Process p = Process.Start(si))
            {
                if (wait && p != null)
                {
                    // Остановку ждём (установщику важно, чтобы база была закрыта до замены файлов).
                    p.WaitForExit(120000);
                    return p.HasExited ? p.ExitCode : 1;
                }
            }
            return 0;
        }
        catch (Exception e)
        {
            MessageBox.Show("Не удалось запустить ShopBase: " + e.Message, "ShopBase", MessageBoxButtons.OK, MessageBoxIcon.Error);
            return 1;
        }
    }
}
