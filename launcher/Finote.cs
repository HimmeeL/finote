// Finote desktop launcher. Build with launcher\build.ps1.
// Starts MySQL (Laragon) and PHP when they are not running, opens Finote in its own
// window, and stops only what it started itself once that window is closed.
// Only one Finote window at a time: opening the app again brings the open window to the front.
using System;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Net;
using System.Net.Sockets;
using System.Runtime.InteropServices;
using System.Text;
using System.Threading;
using System.Windows.Forms;

static class Program
{
    const int Port = 8090;
    const string BaseUrl = "http://127.0.0.1:8090/";
    const string TitleSuffix = "\u00B7 Finote"; // every Finote page title ends with "· Finote"
    static readonly string Root = AppDomain.CurrentDomain.BaseDirectory.TrimEnd('\\');
    static readonly string DataDir = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "Finote");
    static readonly string PidFile = Path.Combine(DataDir, "window.pid");

    [STAThread]
    static int Main(string[] args)
    {
        bool check = args.Contains("--check"); // start, verify, stop again (no window)
        Mutex single = null;
        if (!check)
        {
            bool first;
            single = new Mutex(true, @"Local\Finote.App", out first);
            if (!first)
            {
                // Another Finote is already open (or still starting): show that one instead.
                single.Dispose();
                FocusExisting(20);
                return 0;
            }
        }
        Process php = null, mysql = null;
        string mysqlBin = null;
        try
        {
            string phpExe = Path.Combine(Newest(@"C:\laragon\bin\php", "php.exe"), "php.exe");
            // Supabase (pgsql) needs no local MySQL.
            bool useMysql = Run(phpExe, "-r \"$c = require 'config/config.php'; echo $c['db_driver'] ?? 'mysql';\"", Root).Trim() != "pgsql";
            if (useMysql && !PortOpen(3306))
            {
                string dir = Newest(@"C:\laragon\bin\mysql", @"bin\mysqld.exe");
                mysqlBin = Path.Combine(dir, "bin");
                mysql = Hidden(Path.Combine(mysqlBin, "mysqld.exe"), "--defaults-file=\"" + Path.Combine(dir, "my.ini") + "\"", dir);
                Wait(delegate { return PortOpen(3306); }, 40, "MySQL tidak mau menyala. Coba nyalakan lewat Laragon.");
            }
            if (PortOpen(Port))
            {
                if (!IsFinote()) throw new Exception("Port 8090 sedang dipakai program lain. Tutup program itu lalu coba lagi.");
            }
            else
            {
                // router.php keeps app/, config/, database/ ... private.
                php = Hidden(phpExe, "-d extension=pdo_pgsql -S 127.0.0.1:" + Port + " -t \"" + Root + "\" router.php", Root);
                Wait(IsFinote, 15, "Server PHP tidak mau menyala.");
            }
            if (check) return 0;

            // A Finote window left open by an older launcher: use it instead of opening another.
            if (php == null && mysql == null && FocusExisting(0)) return 0;

            string browser = FindBrowser();
            if (browser == null) throw new Exception("Microsoft Edge atau Google Chrome tidak ditemukan.");
            string profile = Path.Combine(DataDir, "browser");
            Directory.CreateDirectory(profile);
            Process win = Process.Start(new ProcessStartInfo(browser,
                "--app=" + BaseUrl + " --user-data-dir=\"" + profile + "\" --window-size=1360,860"
                + " --no-first-run --no-default-browser-check --disable-background-mode") { UseShellExecute = false });
            try { File.WriteAllText(PidFile, win.Id.ToString()); } catch { }
            win.WaitForExit();
            return 0;
        }
        catch (Exception ex)
        {
            if (check) return 1;
            MessageBox.Show(ex.Message, "Finote", MessageBoxButtons.OK, MessageBoxIcon.Warning);
            return 1;
        }
        finally
        {
            if (php != null) try { if (!php.HasExited) php.Kill(); } catch { }
            if (mysql != null) StopMysql(mysqlBin, mysql);
            if (single != null)
            {
                try { File.Delete(PidFile); } catch { }
                try { single.ReleaseMutex(); } catch { }
                single.Dispose();
            }
        }
    }

    // ---- Single window ------------------------------------------------------------
    delegate bool EnumWindowsProc(IntPtr hWnd, IntPtr lParam);
    [DllImport("user32.dll")] static extern bool EnumWindows(EnumWindowsProc callback, IntPtr lParam);
    [DllImport("user32.dll")] static extern bool IsWindowVisible(IntPtr hWnd);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern int GetClassName(IntPtr hWnd, StringBuilder name, int max);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern int GetWindowText(IntPtr hWnd, StringBuilder text, int max);
    [DllImport("user32.dll")] static extern int GetWindowTextLength(IntPtr hWnd);
    [DllImport("user32.dll")] static extern uint GetWindowThreadProcessId(IntPtr hWnd, out uint pid);
    [DllImport("user32.dll")] static extern bool IsIconic(IntPtr hWnd);
    [DllImport("user32.dll")] static extern bool ShowWindow(IntPtr hWnd, int cmd);
    [DllImport("user32.dll")] static extern bool SetForegroundWindow(IntPtr hWnd);
    const int SW_RESTORE = 9;

    /// Bring the open Finote window to the front. Waits up to `seconds` for it to appear.
    static bool FocusExisting(int seconds)
    {
        DateTime end = DateTime.Now.AddSeconds(seconds);
        do
        {
            IntPtr h = FindFinoteWindow();
            if (h != IntPtr.Zero)
            {
                if (IsIconic(h)) ShowWindow(h, SW_RESTORE);
                SetForegroundWindow(h);
                return true;
            }
            if (seconds > 0) Thread.Sleep(300);
        } while (DateTime.Now < end);
        return false;
    }

    /// The Finote app window: owned by the browser this launcher started, or any
    /// Edge/Chrome app window whose title is a Finote page ("... · Finote").
    static IntPtr FindFinoteWindow()
    {
        int pid = -1;
        try
        {
            pid = int.Parse(File.ReadAllText(PidFile).Trim());
            string name = Process.GetProcessById(pid).ProcessName.ToLowerInvariant();
            if (name != "msedge" && name != "chrome") pid = -1; // stale file, id reused by another program
        }
        catch { pid = -1; }

        IntPtr byPid = IntPtr.Zero, byTitle = IntPtr.Zero;
        EnumWindows(delegate (IntPtr h, IntPtr l)
        {
            if (!IsWindowVisible(h)) return true;
            var cls = new StringBuilder(64);
            GetClassName(h, cls, cls.Capacity);
            if (cls.ToString() != "Chrome_WidgetWin_1") return true;
            int len = GetWindowTextLength(h);
            if (len == 0) return true;
            var text = new StringBuilder(len + 1);
            GetWindowText(h, text, text.Capacity);
            string title = text.ToString();
            uint owner;
            GetWindowThreadProcessId(h, out owner);
            if (pid > 0 && (int) owner == pid && byPid == IntPtr.Zero) byPid = h;
            if (byTitle == IntPtr.Zero && (title.EndsWith(TitleSuffix) || title == "Finote"))
            {
                try
                {
                    string n = Process.GetProcessById((int) owner).ProcessName.ToLowerInvariant();
                    if (n == "msedge" || n == "chrome") byTitle = h;
                }
                catch { }
            }
            return true;
        }, IntPtr.Zero);
        return byPid != IntPtr.Zero ? byPid : byTitle;
    }

    // ---- Servers ------------------------------------------------------------------
    // Clean shutdown, and only when no other program is connected to the database.
    static void StopMysql(string bin, Process mysql)
    {
        try
        {
            if (mysql.HasExited) return;
            string n = Run(Path.Combine(bin, "mysql.exe"), "-h127.0.0.1 -uroot -N -e \"SELECT COUNT(*) FROM information_schema.processlist WHERE user <> 'event_scheduler' AND id <> CONNECTION_ID()\"");
            if (n.Trim() == "0") Run(Path.Combine(bin, "mysqladmin.exe"), "-h127.0.0.1 -uroot shutdown");
        }
        catch { }
    }

    static string Run(string exe, string args, string dir = null)
    {
        var p = Process.Start(new ProcessStartInfo(exe, args) { UseShellExecute = false, CreateNoWindow = true, RedirectStandardOutput = true, WorkingDirectory = dir ?? Environment.CurrentDirectory });
        string o = p.StandardOutput.ReadToEnd();
        p.WaitForExit(15000);
        return o;
    }

    static Process Hidden(string exe, string args, string dir)
    {
        return Process.Start(new ProcessStartInfo(exe, args) { UseShellExecute = false, CreateNoWindow = true, WorkingDirectory = dir });
    }

    static string Newest(string parent, string file)
    {
        string d = !Directory.Exists(parent) ? null : Directory.GetDirectories(parent)
            .Where(x => File.Exists(Path.Combine(x, file))).OrderByDescending(x => Directory.GetCreationTime(x)).FirstOrDefault();
        if (d == null) throw new Exception("Laragon tidak lengkap: " + file + " tidak ada di " + parent);
        return d;
    }

    static string FindBrowser()
    {
        string a = Environment.GetEnvironmentVariable("ProgramFiles(x86)"), b = Environment.GetEnvironmentVariable("ProgramFiles");
        return new[] { a + @"\Microsoft\Edge\Application\msedge.exe", b + @"\Microsoft\Edge\Application\msedge.exe",
                       b + @"\Google\Chrome\Application\chrome.exe", a + @"\Google\Chrome\Application\chrome.exe" }.FirstOrDefault(File.Exists);
    }

    static bool PortOpen(int port)
    {
        try { using (var c = new TcpClient()) return c.ConnectAsync("127.0.0.1", port).Wait(700) && c.Connected; }
        catch { return false; }
    }

    static bool IsFinote()
    {
        try
        {
            var r = (HttpWebRequest)WebRequest.Create(BaseUrl + "auth/login.php");
            r.Timeout = 4000; r.Proxy = null;
            using (var s = r.GetResponse()) using (var t = new StreamReader(s.GetResponseStream()))
                return t.ReadToEnd().Contains("Finote</title>");
        }
        catch { return false; }
    }

    static void Wait(Func<bool> ok, int seconds, string error)
    {
        DateTime end = DateTime.Now.AddSeconds(seconds);
        while (DateTime.Now < end) { if (ok()) return; Thread.Sleep(250); }
        throw new Exception(error);
    }
}
