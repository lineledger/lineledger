# Installs the last public version, then this build over it as a person would: cancel
# when it asks, then agree. The books' folder and the shortcuts are checked after.
$ErrorActionPreference = 'Stop'
$setup = (Get-ChildItem desktop/dist/*-setup.exe).FullName
$version = (Get-Content desktop/VERSION).Trim()
$shots = "$env:RUNNER_TEMP\check"
New-Item -ItemType Directory -Force $shots | Out-Null
Add-Type -AssemblyName System.Windows.Forms, System.Drawing
Add-Type @'
using System; using System.Text; using System.Runtime.InteropServices;
public class Dialogs {
  delegate bool Each(IntPtr w, IntPtr p);
  [DllImport("user32")] static extern bool EnumWindows(Each e, IntPtr p);
  [DllImport("user32", CharSet=CharSet.Unicode)] static extern int GetClassName(IntPtr w, StringBuilder s, int n);
  [DllImport("user32")] static extern uint GetWindowThreadProcessId(IntPtr w, out uint p);
  [DllImport("user32")] static extern bool IsWindowVisible(IntPtr w);
  [DllImport("user32")] static extern IntPtr GetDlgItem(IntPtr w, int id);
  [DllImport("user32", CharSet=CharSet.Unicode)] static extern int GetWindowText(IntPtr w, StringBuilder s, int n);
  [DllImport("user32")] static extern bool PostMessage(IntPtr w, uint m, IntPtr a, IntPtr b);
  public static IntPtr Of(int pid) { IntPtr found = IntPtr.Zero;
    EnumWindows((w, p) => { uint o; GetWindowThreadProcessId(w, out o); var c = new StringBuilder(50); GetClassName(w, c, 50);
      if (o == pid && IsWindowVisible(w) && c.ToString() == "#32770" && GetDlgItem(w, 65535) != IntPtr.Zero) found = w; return true; }, IntPtr.Zero); return found; }
  public static string Text(IntPtr w) { var s = new StringBuilder(500); GetWindowText(GetDlgItem(w, 65535), s, 500); return s.ToString(); }
  public static void Press(IntPtr w, int button) { PostMessage(w, 0x111, (IntPtr)button, IntPtr.Zero); }
}
'@
function Shot($name) {
    $b = [System.Windows.Forms.Screen]::PrimaryScreen.Bounds
    $i = New-Object System.Drawing.Bitmap $b.Width, $b.Height
    [System.Drawing.Graphics]::FromImage($i).CopyFromScreen(0, 0, 0, 0, $i.Size)
    $i.Save("$shots\$name.png")
}
function Installed { (Get-ItemProperty 'HKCU:\Software\Microsoft\Windows\CurrentVersion\Uninstall\*' | Where-Object DisplayName -like 'LineLedger*').DisplayVersion }
function Links { Get-ChildItem ([Environment]::GetFolderPath('Desktop')), ([Environment]::GetFolderPath('Programs')) -Recurse -Filter 'LineLedger*.lnk' | ForEach-Object Name }
function Answer($button, $shot) {
    $p = Start-Process $setup -PassThru
    for ($i = 0; $i -lt 60 -and ($w = [Dialogs]::Of($p.Id)) -eq [IntPtr]::Zero; $i++) { Start-Sleep 1 }
    if ($w -eq [IntPtr]::Zero) { Shot "$shot-missing"; throw 'The installer did not ask before replacing' }
    Shot $shot
    Write-Host "ok   asks: $([Dialogs]::Text($w) -replace '\s+', ' ')"
    [Dialogs]::Press($w, $button)
    $p
}

Invoke-WebRequest https://downloads.lineledger.ca/LineLedger-1.6.2-alpha.1-setup.exe -OutFile "$env:RUNNER_TEMP\last.exe"
Start-Process "$env:RUNNER_TEMP\last.exe" -ArgumentList '/S' -Wait
if ((Installed) -ne '1.6.2-alpha.1') { throw "Expected 1.6.2-alpha.1, found $(Installed)" }

(Answer 2 'install-cancel').WaitForExit(30000) | Out-Null
if ((Installed) -ne '1.6.2-alpha.1') { throw 'Cancel changed the installed version' }
Write-Host 'ok   cancel leaves the old version'

Answer 1 'install-replace' | Out-Null
for ($i = 0; $i -lt 300 -and -not (Get-Process lineledger -ErrorAction SilentlyContinue); $i++) { Start-Sleep 1 }
if ((Installed) -ne $version) { Shot 'install-failed'; throw "Expected $version, found $(Installed)" }
Write-Host 'ok   replaces it, and opens the new one'
Start-Sleep 3; Shot 'install-splash'
Start-Sleep 35; Shot 'install-open'

$links = @(Links)
if ($links.Count -ne 2 -or @($links | Where-Object { $_ -ne "LineLedger $version.lnk" }).Count) { throw "Wrong shortcuts: $links" }
Write-Host "ok   shortcuts: $links"
if (-not (Test-Path "$env:APPDATA\LineLedger\database\database.sqlite")) { throw 'The books are not in %APPDATA%\LineLedger' }
Write-Host 'ok   the books are in %APPDATA%\LineLedger'
Stop-Process -Name lineledger -Force
Start-Sleep 3
Stop-Process -Name php -Force -ErrorAction SilentlyContinue
"LINELEDGER_EXE=$env:LOCALAPPDATA\Programs\lineledger\lineledger.exe" | Out-File $env:GITHUB_ENV -Append
