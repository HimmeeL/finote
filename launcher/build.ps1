# Builds Finote.ico + Finote.exe and registers Finote in the Start menu (current user only).
$ErrorActionPreference = 'Stop'
$root = Split-Path $PSScriptRoot -Parent
Add-Type -AssemblyName System.Drawing

function New-IconPng([int]$n) {
    $bmp = New-Object Drawing.Bitmap $n, $n
    $g = [Drawing.Graphics]::FromImage($bmp)
    $g.SmoothingMode = 'AntiAlias'
    $s = $n / 64.0
    $g.ScaleTransform($s, $s)
    $p = New-Object Drawing.Drawing2D.GraphicsPath
    $p.AddArc(0, 0, 32, 32, 180, 90); $p.AddArc(31.5, 0, 32, 32, 270, 90)
    $p.AddArc(31.5, 31.5, 32, 32, 0, 90); $p.AddArc(0, 31.5, 32, 32, 90, 90); $p.CloseFigure()
    $rect = New-Object Drawing.RectangleF 0, 0, 64, 64
    $b = New-Object Drawing.Drawing2D.LinearGradientBrush $rect, ([Drawing.ColorTranslator]::FromHtml('#17684B')), ([Drawing.ColorTranslator]::FromHtml('#2B9470')), 45
    $g.FillPath($b, $p)
    $pen = New-Object Drawing.Pen ([Drawing.Color]::White), 4
    $pen.LineJoin = 'Round'; $pen.StartCap = 'Round'; $pen.EndCap = 'Round'
    $doc = New-Object Drawing.Drawing2D.GraphicsPath
    $doc.AddPolygon([Drawing.PointF[]]@((New-Object Drawing.PointF 18, 17), (New-Object Drawing.PointF 38, 17), (New-Object Drawing.PointF 46, 25), (New-Object Drawing.PointF 46, 48), (New-Object Drawing.PointF 18, 48)))
    $g.DrawPath($pen, $doc)
    $g.DrawLine($pen, 25, 31, 39, 31); $g.DrawLine($pen, 25, 39, 34, 39)
    $g.Dispose()
    $ms = New-Object IO.MemoryStream
    $bmp.Save($ms, [Drawing.Imaging.ImageFormat]::Png)
    return , $ms.ToArray()
}

# .ico container holding PNG images
$sizes = 16, 24, 32, 48, 64, 128, 256
$pngs = @($sizes | ForEach-Object { , (New-IconPng $_) })
$ico = New-Object IO.MemoryStream
$w = New-Object IO.BinaryWriter $ico
$w.Write([uint16]0); $w.Write([uint16]1); $w.Write([uint16]$sizes.Count)
$offset = 6 + 16 * $sizes.Count
for ($i = 0; $i -lt $sizes.Count; $i++) {
    $dim = [byte]($sizes[$i] % 256)
    $w.Write($dim); $w.Write($dim); $w.Write([byte]0); $w.Write([byte]0)
    $w.Write([uint16]1); $w.Write([uint16]32); $w.Write([uint32]$pngs[$i].Length); $w.Write([uint32]$offset)
    $offset += $pngs[$i].Length
}
foreach ($png in $pngs) { $w.Write([byte[]]$png) }
$icoPath = Join-Path $PSScriptRoot 'Finote.ico'
[IO.File]::WriteAllBytes($icoPath, $ico.ToArray())

$exe = Join-Path $root 'Finote.exe'
& "$env:WINDIR\Microsoft.NET\Framework64\v4.0.30319\csc.exe" /nologo /target:winexe "/out:$exe" "/win32icon:$icoPath" /r:System.Windows.Forms.dll /r:System.Drawing.dll /r:System.Core.dll (Join-Path $PSScriptRoot 'Finote.cs')
if ($LASTEXITCODE -ne 0) { throw 'Compile failed' }

$lnk = Join-Path ([Environment]::GetFolderPath('Programs')) 'Finote.lnk'
$sc = (New-Object -ComObject WScript.Shell).CreateShortcut($lnk)
$sc.TargetPath = $exe; $sc.WorkingDirectory = $root; $sc.IconLocation = "$exe,0"
$sc.Description = 'Finote - catatan keuangan pribadi'
$sc.Save()
"OK: $exe"
"OK: $lnk"
