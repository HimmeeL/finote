# Builds Finote for Windows: desktop\Finote-Setup.exe and latest.json, which the website offers (download.php).
#
#     powershell -ExecutionPolicy Bypass -File desktop\build.ps1
#
# When: after a change in this folder, and every few months for a newer Electron (its engine is Chromium,
# which gets security fixes all the time): put its number and SHA-256 below, from
# https://github.com/electron/electron/releases (SHASUMS256.txt). Raise "version" in package.json each
# time, commit both files and push: installed apps then renew themselves (main.js, "A newer program").
# GitHub takes files up to 100 MB.
#
# With -Store at the end it makes build\Finote.msix instead: the same program for the Microsoft Store
# (README, "Microsoft Store"), signed and renewed by the Store. That one needs Microsoft's Windows SDK.
param([switch]$Store)
$ErrorActionPreference = 'Stop'
$here = $PSScriptRoot
$build = Join-Path $here 'build'   # git-ignored: the downloads and what is made from them
New-Item -ItemType Directory -Force $build | Out-Null

# ---- The parts: Electron (the engine) and NSIS (makes the installer), only exactly these files ----
[Net.ServicePointManager]::SecurityProtocol = 'Tls12'
Add-Type -AssemblyName System.IO.Compression.FileSystem
function Get-Part([string]$folder, [string]$url, [string]$sha256) {
    $dir = Join-Path $build $folder
    if (Test-Path $dir) { return $dir }
    $zip = "$dir.zip"
    if (-not (Test-Path $zip)) { (New-Object Net.WebClient).DownloadFile($url, $zip) }
    if ((Get-FileHash $zip -Algorithm SHA256).Hash -ne $sha256) { throw "$zip is not the file it should be. Delete it and try again." }
    [IO.Compression.ZipFile]::ExtractToDirectory($zip, $dir)
    return $dir
}
$electron = Get-Part 'electron-45.8.2' 'https://github.com/electron/electron/releases/download/v45.8.2/electron-v45.8.2-win32-x64.zip' '995589212d0daceb6e37e828dcc565765c343aba9bf2b7acbc4f912c8b1be3b3'
if (-not $Store) { $nsis = Get-Part 'nsis-3.13' 'https://downloads.sourceforge.net/project/nsis/NSIS%203/3.13/nsis-3.13.zip' 'ba63dffc4410ee89193e1cb5a41989991bd77c61068da17e3156d136b7b0b3d8' }

# ---- The key that installed apps trust: made once, stays in this Windows account, can't be copied out ----
# Lost (a new laptop)? Delete key.pub and build again; people then have to download the app once more.
if (-not $Store) {
$name = 'Finote program signing'
$pub = Join-Path $here 'key.pub'
Add-Type -AssemblyName System.Core
if (-not (Test-Path $pub) -and -not [Security.Cryptography.CngKey]::Exists($name)) {
    [Security.Cryptography.CngKey]::Create([Security.Cryptography.CngAlgorithm]::ECDsaP256, $name) | Out-Null
}
if (-not [Security.Cryptography.CngKey]::Exists($name)) { throw 'This Windows account does not have the key that belongs to key.pub.' }
$key = New-Object Security.Cryptography.ECDsaCng ([Security.Cryptography.CngKey]::Open($name))
$point = $key.Key.Export([Security.Cryptography.CngKeyBlobFormat]::EccPublicBlob)
$spki = [Convert]::ToBase64String([Convert]::FromBase64String('MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE') + $point[8..71])
if (-not (Test-Path $pub)) { [IO.File]::WriteAllText($pub, $spki) }
if ([IO.File]::ReadAllText($pub).Trim() -ne $spki) { throw 'The key in this Windows account is not the one of key.pub.' }
}

# ---- Finote.exe: Electron's program with Finote's name and icon ----
$version = (Get-Content (Join-Path $here 'package.json') -Raw | ConvertFrom-Json).version
Add-Type @'
using System; using System.IO; using System.Runtime.InteropServices; using System.Text;
public static class Exe {
    [DllImport("kernel32", CharSet = CharSet.Unicode)] static extern IntPtr BeginUpdateResource(string file, bool empty);
    [DllImport("kernel32")] static extern bool UpdateResource(IntPtr file, IntPtr type, IntPtr name, ushort language, byte[] data, int size);
    [DllImport("kernel32")] static extern bool EndUpdateResource(IntPtr file, bool discard);
    [DllImport("kernel32", CharSet = CharSet.Unicode)] static extern IntPtr LoadLibraryEx(string file, IntPtr none, int flags);
    [DllImport("kernel32")] static extern IntPtr FindResource(IntPtr file, IntPtr name, IntPtr type);
    [DllImport("kernel32")] static extern IntPtr LoadResource(IntPtr file, IntPtr resource);
    [DllImport("kernel32")] static extern int SizeofResource(IntPtr file, IntPtr resource);
    [DllImport("kernel32")] static extern bool FreeLibrary(IntPtr file);

    /* The icon from an .ico file, the name and version from a small program that has them. */
    public static void Dress(string exe, string ico, string from) {
        IntPtr small = LoadLibraryEx(from, IntPtr.Zero, 2), found = FindResource(small, (IntPtr)1, (IntPtr)16);
        byte[] version = new byte[SizeofResource(small, found)], icon = File.ReadAllBytes(ico);
        Marshal.Copy(LoadResource(small, found), version, 0, version.Length);
        FreeLibrary(small);
        IntPtr file = BeginUpdateResource(exe, false);
        bool good = file != IntPtr.Zero && UpdateResource(file, (IntPtr)16, (IntPtr)1, 1033, version, version.Length);
        MemoryStream group = new MemoryStream();
        group.Write(icon, 0, 6);
        for (int i = 0; i < icon[4]; i++) {
            byte[] image = new byte[BitConverter.ToInt32(icon, 14 + 16 * i)];
            Array.Copy(icon, BitConverter.ToInt32(icon, 18 + 16 * i), image, 0, image.Length);
            good &= UpdateResource(file, (IntPtr)3, (IntPtr)(i + 1), 1033, image, image.Length);
            group.Write(icon, 6 + 16 * i, 12);
            group.WriteByte((byte)(i + 1)); group.WriteByte(0);
        }
        good &= UpdateResource(file, (IntPtr)14, (IntPtr)1, 1033, group.ToArray(), (int)group.Length);
        if (!EndUpdateResource(file, false) || !good) throw new IOException("Could not write into " + exe);
    }

    /* Electron's own switches ("fuses", electronjs.org/docs/latest/tutorial/fuses): one letter each behind this mark. */
    public static void Fuses(string exe, string was, string now) {
        byte[] all = File.ReadAllBytes(exe), mark = Encoding.ASCII.GetBytes("dL7pKGdnNz796PbbjQWNKmHXBZaB9tsX\u0001" + (char)was.Length + was);
        int at = -1, n = 0;
        while (n < mark.Length) {
            if (++at + mark.Length > all.Length) throw new IOException("This Electron has other switches than the ones known here: see its page about fuses.");
            for (n = 0; n < mark.Length && all[at + n] == mark[n]; ) n++;
        }
        using (FileStream file = File.OpenWrite(exe)) { file.Position = at + mark.Length - was.Length; file.Write(Encoding.ASCII.GetBytes(now), 0, now.Length); }
    }
}
'@
$small = Join-Path $build "name-$version"
if (-not (Test-Path "$small\Finote.exe")) {
    New-Item -ItemType Directory -Force $small | Out-Null
    Add-Type -OutputAssembly "$small\Finote.exe" -OutputType ConsoleApplication -TypeDefinition @"
using System.Reflection;
[assembly: AssemblyTitle("Finote")] [assembly: AssemblyProduct("Finote")] [assembly: AssemblyCompany("Team Deadliners")]
[assembly: AssemblyCopyright("Team Deadliners")] [assembly: AssemblyVersion("$version.0")] [assembly: AssemblyInformationalVersion("$version")]
class Name { static void Main() {} }
"@
}
$exe = Join-Path $build 'Finote.exe'
Copy-Item "$electron\electron.exe" $exe -Force
# Off: running as plain Node (1), NODE_OPTIONS (3), --inspect (4), more rights for file:// pages (8). On: cookies on disk are encrypted (2).
[Exe]::Fuses($exe, '101100011', '010000001')
[Exe]::Dress($exe, (Join-Path $here 'icon.ico'), "$small\Finote.exe")

# ---- For the Microsoft Store: build\Finote.msix, to be uploaded in Partner Center ----
if ($Store) {
    $kit = Get-ChildItem "${env:ProgramFiles(x86)}\Windows Kits\10\bin\10.*\x64\makeappx.exe" -ErrorAction SilentlyContinue |
        Sort-Object { [version]$_.Directory.Parent.Name } | Select-Object -Last 1 -ExpandProperty DirectoryName
    if (-not $kit) { throw 'makeappx.exe is missing: install the Windows SDK from Microsoft.' }
    $out = Join-Path $build 'store'
    if (Test-Path $out) { Remove-Item $out -Recurse -Force }
    New-Item -ItemType Directory $out | Out-Null
    Copy-Item (Join-Path $here 'store\assets') "$out\assets" -Recurse
    foreach ($icon in Get-ChildItem "$out\assets\*.targetsize-*.png") {   # the taskbar's icon without a plate behind it, on dark and on light
        foreach ($form in 'unplated', 'lightunplated') { Copy-Item $icon.FullName "$out\assets\$($icon.BaseName)_altform-$form.png" }
    }
    $mine = Get-Content (Join-Path $here 'store\identity.json') -Raw | ConvertFrom-Json
    $manifest = [IO.File]::ReadAllText((Join-Path $here 'store\AppxManifest.xml')).Replace('{version}', "$version.0")
    foreach ($word in 'name', 'identity', 'publisher', 'publisherName') { $manifest = $manifest.Replace("{$word}", [Security.SecurityElement]::Escape($mine.$word)) }
    [IO.File]::WriteAllText("$out\AppxManifest.xml", $manifest)
    & "$kit\makepri.exe" new /o /pr $out /cf (Join-Path $here 'store\priconfig.xml') /mn "$out\AppxManifest.xml" /of "$out\resources.pri" | Out-Null
    if ($LASTEXITCODE) { throw 'The list of pictures could not be made (makepri.exe).' }
    $files = @(Get-ChildItem $electron -File | Where-Object { 'electron.exe', 'dxcompiler.dll' -notcontains $_.Name }) + (Get-Item $exe) | ForEach-Object { "`"$($_.FullName)`" `"$($_.Name)`"" }
    $files += 'en-US.pak', 'id.pak' | ForEach-Object { "`"$electron\locales\$_`" `"locales\$_`"" }
    $files += 'main.js', 'page.html', 'package.json' | ForEach-Object { "`"$here\$_`" `"resources\app\$_`"" }
    $files += Get-ChildItem $out -Recurse -File | ForEach-Object { "`"$($_.FullName)`" `"$($_.FullName.Substring($out.Length + 1))`"" }
    [IO.File]::WriteAllLines("$build\store.txt", @('[Files]') + $files)
    $package = Join-Path $build 'Finote.msix'
    & "$kit\makeappx.exe" pack /o /h SHA256 /f "$build\store.txt" /p $package | Select-Object -Last 3
    if ($LASTEXITCODE) { throw 'The package could not be made (makeappx.exe).' }
    'build\Finote.msix {0}.0: {1:n1} MB' -f $version, ((Get-Item $package).Length / 1MB)
    if ($mine.publisher -match '^CN=[0-]+$') { 'NOT for the Store yet: store\identity.json still has the test values. Copy the three real ones from Partner Center (Product identity).' }
    return
}

# ---- The installer, and what installed apps are told about it ----
& "$nsis\nsis-3.13\makensis.exe" /V2 /INPUTCHARSET UTF8 "/DVERSION=$version" "/DELECTRON=$electron" (Join-Path $here 'installer.nsi')
if ($LASTEXITCODE) { throw 'The installer could not be made.' }
$setup = Join-Path $here 'Finote-Setup.exe'
$sha256 = (Get-FileHash $setup -Algorithm SHA256).Hash.ToLower()
$signature = [Convert]::ToBase64String($key.SignData([Text.Encoding]::ASCII.GetBytes("Finote $version $sha256")))
[IO.File]::WriteAllText((Join-Path $here 'latest.json'), "{`"version`": `"$version`", `"sha256`": `"$sha256`", `"signature`": `"$signature`"}`n")
'Finote-Setup.exe {0}: {1:n1} MB' -f $version, ((Get-Item $setup).Length / 1MB)
if ((Get-Item $setup).Length -ge 100MB) { throw 'Too big for GitHub (100 MB).' }
