// Finote's desktop app. Build with launcher\build.ps1.
// Opens the Finote website in a window of its own, so it always is the newest version, with the same
// ways to sign in (Google too). While the free server wakes up, or without internet, the website's
// own sw.js tells so in this window.
//   Finote.exe --local   runs the copy in this folder instead: starts MySQL (Laragon) and PHP when they
//                        are not running, and stops only what it started itself once the window is closed
//   Finote.exe --check   the same without a window: start, verify, stop again (exit code 0 or 1)
// Only one Finote window at a time: opening the app again brings the open window to the front.
using System;
using System.Diagnostics;
using System.Drawing;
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
    const string Website = "https://finote-uvwf.onrender.com/pages/dashboard.php"; // asks to sign in first when needed
    const int Port = 8090; // --local
    const string LocalUrl = "http://127.0.0.1:8090/";
    const string TitleSuffix = "\u00B7 Finote"; // every Finote page title ends with "· Finote"
    static readonly string Root = AppDomain.CurrentDomain.BaseDirectory.TrimEnd('\\');
    static readonly string DataDir = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "Finote");
    static readonly string PidFile = Path.Combine(DataDir, "window.pid");
    static readonly string SizeFile = Path.Combine(DataDir, "window.size");

    [STAThread]
    static int Main(string[] args)
    {
        if (args.Contains("--check"))
        {
            try { RunLocal(false); return 0; } catch { return 1; }
        }
        bool first;
        using (var single = new Mutex(true, @"Local\Finote.App", out first))
        {
            if (!first)
            {
                // Another Finote is already open (or still starting): show that one instead.
                FocusExisting(20);
                return 0;
            }
            try
            {
                if (args.Contains("--local")) RunLocal(true);
                else if (!FocusExisting(0)) OpenWindow(Website); // (a window whose launcher is gone: use it)
                return 0;
            }
            catch (Exception ex)
            {
                MessageBox.Show(ex.Message, "Finote", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                return 1;
            }
            finally
            {
                try { File.Delete(PidFile); } catch { }
                try { single.ReleaseMutex(); } catch { }
            }
        }
    }

    /// Open Finote in a window without browser bars, with a browser profile of its own (so it stays
    /// signed in), and wait until that window is closed.
    static void OpenWindow(string url)
    {
        string browser = FindBrowser();
        if (browser == null) throw new Exception("Microsoft Edge atau Google Chrome tidak ditemukan.");
        string profile = Path.Combine(DataDir, "browser");
        Directory.CreateDirectory(profile);
        Process win = Process.Start(new ProcessStartInfo(browser,
            "--app=" + url + " --user-data-dir=\"" + profile + "\"" + LastSize()
            + " --no-first-run --no-default-browser-check --disable-background-mode --disable-sync") { UseShellExecute = false }); // (disable-sync: no "sync your data?" dialog of Edge)
        try { File.WriteAllText(PidFile, win.Id.ToString()); } catch { }
        string known = "";
        while (!win.WaitForExit(1500)) RememberSize(ref known);
    }

    /// The copy of Finote in this folder, served by this computer.
    static void RunLocal(bool window)
    {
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
            // A Finote window left open by an older launcher: use it instead of opening another.
            if (window && !(php == null && mysql == null && FocusExisting(0))) OpenWindow(LocalUrl);
        }
        finally
        {
            if (php != null) try { if (!php.HasExited) php.Kill(); } catch { }
            if (mysql != null) StopMysql(mysqlBin, mysql);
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
    [DllImport("user32.dll")] static extern bool GetWindowPlacement(IntPtr hWnd, ref Placement p);
    [StructLayout(LayoutKind.Sequential)]
    struct Placement { public int Length, Flags, ShowCmd, MinX, MinY, MaxX, MaxY, Left, Top, Right, Bottom; }
    const int SW_SHOWMINIMIZED = 2, SW_SHOWMAXIMIZED = 3, SW_RESTORE = 9;

    // A browser window opened with --app always comes back in the browser's own small size. So this
    // launcher notes how large the window is and where it stands: "max" or "left,top,width,height".
    static void RememberSize(ref string known)
    {
        var p = new Placement { Length = Marshal.SizeOf(typeof(Placement)) };
        IntPtr h = FindFinoteWindow(true);
        if (h == IntPtr.Zero || !GetWindowPlacement(h, ref p) || p.ShowCmd == SW_SHOWMINIMIZED) return;
        string now = p.ShowCmd == SW_SHOWMAXIMIZED ? "max" : p.Left + "," + p.Top + "," + (p.Right - p.Left) + "," + (p.Bottom - p.Top);
        if (now == known) return;
        try { File.WriteAllText(SizeFile, now); known = now; } catch { }
    }

    /// The browser flags for the size and place of last time, when that still is on a screen.
    static string LastSize()
    {
        try
        {
            string s = File.ReadAllText(SizeFile).Trim();
            if (s == "max") return " --start-maximized"; // (alone: together with a size it is ignored)
            int[] n = s.Split(',').Select(int.Parse).ToArray();
            var spot = new Rectangle(n[0] + 40, n[1] + 10, n[2] - 80, 20); // the top edge, where it can be moved
            if (n[2] >= 360 && n[3] >= 400 && Screen.AllScreens.Any(x => x.WorkingArea.IntersectsWith(spot)))
                return " --window-size=" + n[2] + "," + n[3] + " --window-position=" + n[0] + "," + n[1];
        }
        catch { }
        return " --window-size=1360,860"; // the first time
    }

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
    static IntPtr FindFinoteWindow(bool onlyOurs = false)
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
        return byPid != IntPtr.Zero || onlyOurs ? byPid : byTitle;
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
            var r = (HttpWebRequest)WebRequest.Create(LocalUrl + "auth/login.php");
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
