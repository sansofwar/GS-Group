# Gera o instalador unico Windows (.exe) do GS Group com icone proprio e interface moderna
# Uso: powershell -ExecutionPolicy Bypass -File desktop\build_installer.ps1

$ErrorActionPreference = 'Stop'

$desktopDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$distDir    = Join-Path $desktopDir 'dist'
$appSrcDir  = Join-Path $distDir 'GS Group-win32-x64'
$zipDist    = Join-Path $distDir 'GS-Group-Windows-x64.zip'
$exeDist    = Join-Path $distDir 'GS-Group-Setup-x64.exe'
$icoSrc     = Join-Path $desktopDir 'icon.ico'
$pngSrc     = Join-Path $desktopDir 'icon.png'
$gerarIco   = Join-Path $desktopDir 'gerar_icone.ps1'

if (-not (Test-Path (Join-Path $appSrcDir 'GS Group.exe'))) {
    throw "Pasta empacotada nao encontrada em: $appSrcDir. Execute 'npm run build:win' primeiro."
}

# Garante icon.png e icon.ico atualizados
if (Test-Path $gerarIco) {
    & $gerarIco
}

# Injeta icon.ico como icone nativo de um executavel PE (.exe) preservando demais recursos (CAB, manifest)
Add-Type -TypeDefinition @'
using System;
using System.Collections.Generic;
using System.IO;
using System.Runtime.InteropServices;

public static class PeIconInjector
{
    private const uint LOAD_LIBRARY_AS_DATAFILE = 0x00000002;
    private static readonly IntPtr RT_ICON = (IntPtr)3;
    private static readonly IntPtr RT_GROUP_ICON = (IntPtr)14;

    private delegate bool EnumResNameProc(IntPtr hModule, IntPtr lpszType, IntPtr lpszName, IntPtr lParam);
    private delegate bool EnumResLangProc(IntPtr hModule, IntPtr lpszType, IntPtr lpszName, ushort wIDLanguage, IntPtr lParam);

    [DllImport("kernel32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
    private static extern IntPtr LoadLibraryExW(string lpFileName, IntPtr hFile, uint dwFlags);

    [DllImport("kernel32.dll", SetLastError = true)]
    private static extern bool FreeLibrary(IntPtr hModule);

    [DllImport("kernel32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
    private static extern bool EnumResourceNamesW(IntPtr hModule, IntPtr lpszType, EnumResNameProc lpEnumFunc, IntPtr lParam);

    [DllImport("kernel32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
    private static extern bool EnumResourceLanguagesW(IntPtr hModule, IntPtr lpszType, IntPtr lpszName, EnumResLangProc lpEnumFunc, IntPtr lParam);

    [DllImport("kernel32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
    private static extern IntPtr BeginUpdateResourceW(string pFileName, bool bDeleteExistingResources);

    [DllImport("kernel32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
    private static extern bool UpdateResourceW(IntPtr hUpdate, IntPtr lpType, IntPtr lpName, ushort wLanguage, byte[] lpData, uint cbData);

    [DllImport("kernel32.dll", SetLastError = true)]
    private static extern bool EndUpdateResourceW(IntPtr hUpdate, bool fDiscard);

    private static List<KeyValuePair<IntPtr, ushort>> ListResWithLang(string exePath, IntPtr resType)
    {
        var list = new List<KeyValuePair<IntPtr, ushort>>();
        IntPtr hMod = LoadLibraryExW(exePath, IntPtr.Zero, LOAD_LIBRARY_AS_DATAFILE);
        if (hMod == IntPtr.Zero) return list;
        try
        {
            var names = new List<IntPtr>();
            EnumResourceNamesW(hMod, resType, (m, t, name, p) => {
                if ((long)name > 0 && (long)name <= 0xFFFF) names.Add(name);
                return true;
            }, IntPtr.Zero);
            foreach (var name in names)
            {
                EnumResourceLanguagesW(hMod, resType, name, (m, t, n, lang, p) => {
                    list.Add(new KeyValuePair<IntPtr, ushort>(n, lang));
                    return true;
                }, IntPtr.Zero);
            }
        }
        finally
        {
            FreeLibrary(hMod);
        }
        return list;
    }

    public static void Inject(string exePath, string icoPath)
    {
        byte[] ico = File.ReadAllBytes(icoPath);
        if (ico.Length < 22) throw new InvalidDataException("Arquivo .ico invalido.");

        ushort count = BitConverter.ToUInt16(ico, 4);
        var existingGroups = ListResWithLang(exePath, RT_GROUP_ICON);
        var existingIcons  = ListResWithLang(exePath, RT_ICON);

        IntPtr hUpdate = BeginUpdateResourceW(exePath, false);
        if (hUpdate == IntPtr.Zero)
            throw new System.ComponentModel.Win32Exception(Marshal.GetLastWin32Error(), "BeginUpdateResourceW falhou.");

        bool ok = false;
        try
        {
            IntPtr groupId = existingGroups.Count > 0 ? existingGroups[0].Key : (IntPtr)1;
            ushort groupLang = existingGroups.Count > 0 ? existingGroups[0].Value : (ushort)1033;

            // Remove apenas recursos existentes com seu idioma exato
            foreach (var g in existingGroups)
            {
                if (g.Key != groupId || g.Value != groupLang)
                    UpdateResourceW(hUpdate, RT_GROUP_ICON, g.Key, g.Value, null, 0);
            }
            foreach (var ic in existingIcons)
            {
                long idVal = (long)ic.Key;
                if (idVal < 500 || idVal >= 500 + count)
                    UpdateResourceW(hUpdate, RT_ICON, ic.Key, ic.Value, null, 0);
            }

            // Monta GRPICONDIR (6 bytes header + 14 bytes por entrada) usando IDs 500..500+N
            using (var ms = new MemoryStream())
            using (var bw = new BinaryWriter(ms))
            {
                bw.Write((ushort)0);
                bw.Write((ushort)1);
                bw.Write(count);

                for (ushort i = 0; i < count; i++)
                {
                    int off = 6 + i * 16;
                    byte w = ico[off];
                    byte h = ico[off + 1];
                    byte colors = ico[off + 2];
                    byte res = ico[off + 3];
                    ushort planes = BitConverter.ToUInt16(ico, off + 4);
                    ushort bpp = BitConverter.ToUInt16(ico, off + 6);
                    uint size = BitConverter.ToUInt32(ico, off + 8);
                    uint imgOff = BitConverter.ToUInt32(ico, off + 12);

                    ushort iconId = (ushort)(500 + i);
                    byte[] imgData = new byte[size];
                    Buffer.BlockCopy(ico, (int)imgOff, imgData, 0, (int)size);

                    if (!UpdateResourceW(hUpdate, RT_ICON, (IntPtr)iconId, groupLang, imgData, size))
                        throw new System.ComponentModel.Win32Exception(Marshal.GetLastWin32Error(), "UpdateResourceW (RT_ICON) falhou.");

                    bw.Write(w);
                    bw.Write(h);
                    bw.Write(colors);
                    bw.Write(res);
                    bw.Write(planes);
                    bw.Write(bpp);
                    bw.Write(size);
                    bw.Write(iconId);
                }

                byte[] groupBytes = ms.ToArray();
                if (!UpdateResourceW(hUpdate, RT_GROUP_ICON, groupId, groupLang, groupBytes, (uint)groupBytes.Length))
                    throw new System.ComponentModel.Win32Exception(Marshal.GetLastWin32Error(), "UpdateResourceW (RT_GROUP_ICON) falhou.");
            }

            ok = EndUpdateResourceW(hUpdate, false);
            if (!ok)
                throw new System.ComponentModel.Win32Exception(Marshal.GetLastWin32Error(), "EndUpdateResourceW falhou.");
        }
        catch
        {
            if (!ok) EndUpdateResourceW(hUpdate, true);
            throw;
        }
    }
}
'@

$pkg = Get-Content (Join-Path $desktopDir 'package.json') -Raw -Encoding UTF8 | ConvertFrom-Json
$versao = if ($pkg.version) { $pkg.version } else { '1.0.0' }

Write-Host "Atualizando arquivos do app em resources\app (v$versao)..."
$resAppDir = Join-Path $appSrcDir 'resources\app'
New-Item -ItemType Directory -Path $resAppDir -Force | Out-Null

$arquivosApp = @('package.json', 'main.js', 'preload.js', 'carregando.html', 'servidor.html', 'icon.png', 'icon.ico')
foreach ($arq in $arquivosApp) {
    $origem = Join-Path $desktopDir $arq
    if (Test-Path $origem) {
        Copy-Item -LiteralPath $origem -Destination (Join-Path $resAppDir $arq) -Force
    }
}

# Prepara pasta temporaria local (IExpress nao aceita caminhos UNC como \\wsl.localhost)
$tmpBuild = Join-Path $env:TEMP ('gs-group-setup-build-' + [guid]::NewGuid().ToString('N').Substring(0, 8))
New-Item -ItemType Directory -Path $tmpBuild -Force | Out-Null

try {
    Add-Type -AssemblyName System.IO.Compression.FileSystem

    # Copia o app empacotado para pasta local e injeta o icone tambem no GS Group.exe
    $appLocalStage = Join-Path $tmpBuild 'GS Group-win32-x64'
    Write-Host 'Preparando arquivos do GS Group...'
    Copy-Item -LiteralPath $appSrcDir -Destination $appLocalStage -Recurse -Force

    $appExeLocal = Join-Path $appLocalStage 'GS Group.exe'
    if ((Test-Path $icoSrc) -and (Test-Path $appExeLocal)) {
        try {
            Write-Host 'Aplicando icone ao GS Group.exe...'
            [PeIconInjector]::Inject($appExeLocal, $icoSrc)
        } catch {
            Write-Warning "Aviso ao injetar icone no GS Group.exe: $($_.Exception.Message)"
        }
    }

    $appZipLocal = Join-Path $tmpBuild 'app.zip'
    Write-Host 'Compactando arquivos do GS Group...'
    [System.IO.Compression.ZipFile]::CreateFromDirectory($appLocalStage, $appZipLocal, [System.IO.Compression.CompressionLevel]::Optimal, $false)

    # Atualiza tambem o ZIP de auto-atualizacao (com a pasta raiz 'GS Group-win32-x64')
    $zipStage = Join-Path $tmpBuild 'zip-stage'
    New-Item -ItemType Directory -Path $zipStage -Force | Out-Null
    Copy-Item -LiteralPath $appLocalStage -Destination (Join-Path $zipStage 'GS Group-win32-x64') -Recurse -Force
    $zipLocalOut = Join-Path $tmpBuild 'GS-Group-Windows-x64.zip'
    [System.IO.Compression.ZipFile]::CreateFromDirectory($zipStage, $zipLocalOut, [System.IO.Compression.CompressionLevel]::Optimal, $false)
    Copy-Item -LiteralPath $zipLocalOut -Destination $zipDist -Force

    # Copia icon.ico e icon.png para serem embutidos na interface do instalador
    if (Test-Path $icoSrc) { Copy-Item -LiteralPath $icoSrc -Destination (Join-Path $tmpBuild 'icon.ico') -Force }
    if (Test-Path $pngSrc) { Copy-Item -LiteralPath $pngSrc -Destination (Join-Path $tmpBuild 'icon.png') -Force }

    # Script PowerShell com interface grafica moderna (Dark Mode WinForms) embutido no .exe
    $instalarPs1 = @'
param([switch]$Silent)
$ErrorActionPreference = 'Stop'

Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing
Add-Type -AssemblyName System.IO.Compression.FileSystem
[System.Windows.Forms.Application]::EnableVisualStyles()

$nomeApp = 'GS Group'
$versao  = '__VERSAO__'
$destinoPadrao = Join-Path $env:LOCALAPPDATA "Programs\$nomeApp"
$zipArq  = Join-Path $PSScriptRoot 'app.zip'
$icoArq  = Join-Path $PSScriptRoot 'icon.ico'
$pngArq  = Join-Path $PSScriptRoot 'icon.png'
$regPath = 'HKCU:\Software\Microsoft\Windows\CurrentVersion\Uninstall\GSGroup'

function Executar-Instalacao {
    param(
        [string]$Destino,
        [bool]$AtalhoDesktop,
        [bool]$AtalhoMenu,
        [scriptblock]$OnProgresso
    )
    $exeDest = Join-Path $Destino 'GS Group.exe'

    & $OnProgresso 5 'Fechando instancias abertas do GS Group...'
    Get-Process -Name 'GS Group' -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
    Start-Sleep -Milliseconds 500

    & $OnProgresso 12 'Preparando pasta de instalacao...'
    if (Test-Path $Destino) {
        Remove-Item -LiteralPath $Destino -Recurse -Force -ErrorAction SilentlyContinue
        Start-Sleep -Milliseconds 300
    }
    New-Item -ItemType Directory -Path $Destino -Force | Out-Null

    & $OnProgresso 18 'Extraindo arquivos do aplicativo...'
    $archive = [System.IO.Compression.ZipFile]::OpenRead($zipArq)
    try {
        $total = [math]::Max(1, $archive.Entries.Count)
        $i = 0
        $ultimoPct = 18
        foreach ($entry in $archive.Entries) {
            $i++
            $relPath = $entry.FullName -replace '/', '\'
            $fullPath = Join-Path $Destino $relPath
            if ($entry.FullName.EndsWith('/') -or $entry.FullName.EndsWith('\')) {
                New-Item -ItemType Directory -Path $fullPath -Force | Out-Null
            } else {
                $dir = Split-Path -Parent $fullPath
                if ($dir -and -not (Test-Path $dir)) {
                    New-Item -ItemType Directory -Path $dir -Force | Out-Null
                }
                [System.IO.Compression.ZipFileExtensions]::ExtractToFile($entry, $fullPath, $true)
            }
            $pct = 18 + [int]([math]::Floor(($i / $total) * 68))
            if ($pct -ne $ultimoPct) {
                $ultimoPct = $pct
                & $OnProgresso $pct "Extraindo arquivos ($i de $total)..."
            }
        }
    } finally {
        $archive.Dispose()
    }

    & $OnProgresso 90 'Criando atalhos no Windows...'
    $wsh = New-Object -ComObject WScript.Shell
    $iconeIco = Join-Path $Destino 'resources\app\icon.ico'
    $icone = if (Test-Path $iconeIco) { $iconeIco } else { $exeDest }

    $atalhos = @()
    if ($AtalhoDesktop) { $atalhos += (Join-Path ([Environment]::GetFolderPath('Desktop')) "$nomeApp.lnk") }
    if ($AtalhoMenu)    { $atalhos += (Join-Path ([Environment]::GetFolderPath('Programs')) "$nomeApp.lnk") }

    foreach ($lnkPath in $atalhos) {
        $lnk = $wsh.CreateShortcut($lnkPath)
        $lnk.TargetPath = $exeDest
        $lnk.WorkingDirectory = $Destino
        $lnk.Description = 'GS Group - Anotacoes, lembretes, salas e amigos'
        $lnk.IconLocation = "$icone,0"
        $lnk.Save()
    }

    & $OnProgresso 96 'Registrando em Aplicativos Instalados...'
    New-Item -Path $regPath -Force | Out-Null
    Set-ItemProperty -Path $regPath -Name 'DisplayName'     -Value $nomeApp
    Set-ItemProperty -Path $regPath -Name 'DisplayVersion'  -Value $versao
    Set-ItemProperty -Path $regPath -Name 'Publisher'       -Value 'GS Group'
    Set-ItemProperty -Path $regPath -Name 'DisplayIcon'     -Value $icone
    Set-ItemProperty -Path $regPath -Name 'InstallLocation' -Value $Destino
    Set-ItemProperty -Path $regPath -Name 'UninstallString' -Value "`"$exeDest`" --desinstalar"
    Set-ItemProperty -Path $regPath -Name 'NoModify'        -Value 1 -Type DWord
    Set-ItemProperty -Path $regPath -Name 'NoRepair'        -Value 1 -Type DWord

    & $OnProgresso 100 'Instalacao concluida com sucesso!'
    return $exeDest
}

if ($Silent) {
    $exeFinal = Executar-Instalacao -Destino $destinoPadrao -AtalhoDesktop $true -AtalhoMenu $true -OnProgresso { param($p,$t) }
    Start-Process -FilePath $exeFinal -WorkingDirectory $destinoPadrao
    exit 0
}

# ===== Interface Moderna do Instalador (Dark Mode) =====
$corFundo      = [System.Drawing.Color]::FromArgb(11, 17, 32)    # #0b1120
$corCard       = [System.Drawing.Color]::FromArgb(17, 24, 39)    # #111827
$corBorda      = [System.Drawing.Color]::FromArgb(30, 41, 59)    # #1e293b
$corTexto      = [System.Drawing.Color]::FromArgb(248, 250, 252) # #f8fafc
$corSuave      = [System.Drawing.Color]::FromArgb(148, 163, 184) # #94a3b8
$corPrimaria   = [System.Drawing.Color]::FromArgb(79, 70, 229)   # #4f46e5
$corPrimHover  = [System.Drawing.Color]::FromArgb(99, 102, 241)  # #6366f1
$corSucesso    = [System.Drawing.Color]::FromArgb(16, 185, 129)  # #10b981
$corCiano      = [System.Drawing.Color]::FromArgb(6, 182, 212)   # #06b6d4

$jaExiste = Test-Path (Join-Path $destinoPadrao 'GS Group.exe')

$form = New-Object System.Windows.Forms.Form
$form.Text = "Instalador $nomeApp v$versao"
$form.Size = [System.Drawing.Size]::new(560, 445)
$form.StartPosition = [System.Windows.Forms.FormStartPosition]::CenterScreen
$form.FormBorderStyle = [System.Windows.Forms.FormBorderStyle]::FixedDialog
$form.MaximizeBox = $false
$form.BackColor = $corFundo
$form.ForeColor = $corTexto
$form.Font = New-Object System.Drawing.Font('Segoe UI', 9.5)
if (Test-Path $icoArq) {
    $form.Icon = [System.Drawing.Icon]::new($icoArq)
}

# Banner superior com degrade indigo -> ciano
$header = New-Object System.Windows.Forms.Panel
$header.Dock = [System.Windows.Forms.DockStyle]::Top
$header.Height = 104
$header.Add_Paint({
    param($s, $e)
    $rect = New-Object System.Drawing.Rectangle(0, 0, $s.Width, $s.Height)
    $br = [System.Drawing.Drawing2D.LinearGradientBrush]::new(
        [System.Drawing.Point]::new(0, 0),
        [System.Drawing.Point]::new($s.Width, $s.Height),
        [System.Drawing.Color]::FromArgb(67, 56, 202),
        [System.Drawing.Color]::FromArgb(6, 182, 212)
    )
    $e.Graphics.FillRectangle($br, $rect)
    $br.Dispose()
})
$form.Controls.Add($header)

if (Test-Path $pngArq) {
    $pic = New-Object System.Windows.Forms.PictureBox
    $pic.Image = [System.Drawing.Image]::FromFile($pngArq)
    $pic.SizeMode = [System.Windows.Forms.PictureBoxSizeMode]::Zoom
    $pic.Location = [System.Drawing.Point]::new(24, 22)
    $pic.Size = [System.Drawing.Size]::new(60, 60)
    $pic.BackColor = [System.Drawing.Color]::Transparent
    $header.Controls.Add($pic)
}

$lblTitulo = New-Object System.Windows.Forms.Label
$lblTitulo.Text = "$nomeApp"
$lblTitulo.Font = New-Object System.Drawing.Font('Segoe UI', 18, [System.Drawing.FontStyle]::Bold)
$lblTitulo.ForeColor = [System.Drawing.Color]::White
$lblTitulo.BackColor = [System.Drawing.Color]::Transparent
$lblTitulo.AutoSize = $true
$lblTitulo.Location = [System.Drawing.Point]::new(96, 22)
$header.Controls.Add($lblTitulo)

$lblSub = New-Object System.Windows.Forms.Label
$lblSub.Text = if ($jaExiste) {
    "Atualizacao disponivel  |  Versao $versao (Windows 64-bit)"
} else {
    "Assistente de instalacao  |  Versao $versao (Windows 64-bit)"
}
$lblSub.Font = New-Object System.Drawing.Font('Segoe UI', 9.5)
$lblSub.ForeColor = [System.Drawing.Color]::FromArgb(230, 240, 255)
$lblSub.BackColor = [System.Drawing.Color]::Transparent
$lblSub.AutoSize = $true
$lblSub.Location = [System.Drawing.Point]::new(98, 56)
$header.Controls.Add($lblSub)

# Corpo principal
$body = New-Object System.Windows.Forms.Panel
$body.Location = [System.Drawing.Point]::new(24, 120)
$body.Size = [System.Drawing.Size]::new(496, 225)
$body.BackColor = $corCard
$body.Add_Paint({
    param($s, $e)
    $pen = New-Object System.Drawing.Pen($corBorda, 1)
    $e.Graphics.DrawRectangle($pen, 0, 0, $s.Width - 1, $s.Height - 1)
    $pen.Dispose()
})
$form.Controls.Add($body)

$lblDesc = New-Object System.Windows.Forms.Label
$lblDesc.Text = if ($jaExiste) {
    "Uma instalacao anterior foi encontrada. O aplicativo sera atualizado mantendo suas configuracoes salvas."
} else {
    "Instale o GS Group neste computador sem precisar de permissao de administrador."
}
$lblDesc.ForeColor = $corSuave
$lblDesc.Location = [System.Drawing.Point]::new(18, 16)
$lblDesc.Size = [System.Drawing.Size]::new(460, 38)
$body.Controls.Add($lblDesc)

$lblPasta = New-Object System.Windows.Forms.Label
$lblPasta.Text = 'Pasta de instalacao:'
$lblPasta.ForeColor = $corTexto
$lblPasta.Font = New-Object System.Drawing.Font('Segoe UI', 9, [System.Drawing.FontStyle]::Bold)
$lblPasta.AutoSize = $true
$lblPasta.Location = [System.Drawing.Point]::new(18, 60)
$body.Controls.Add($lblPasta)

$txtPasta = New-Object System.Windows.Forms.TextBox
$txtPasta.Text = $destinoPadrao
$txtPasta.Location = [System.Drawing.Point]::new(18, 82)
$txtPasta.Size = [System.Drawing.Size]::new(365, 26)
$txtPasta.BackColor = $corFundo
$txtPasta.ForeColor = $corTexto
$txtPasta.BorderStyle = [System.Windows.Forms.BorderStyle]::FixedSingle
$body.Controls.Add($txtPasta)

$btnPasta = New-Object System.Windows.Forms.Button
$btnPasta.Text = 'Alterar...'
$btnPasta.Location = [System.Drawing.Point]::new(391, 81)
$btnPasta.Size = [System.Drawing.Size]::new(87, 27)
$btnPasta.FlatStyle = [System.Windows.Forms.FlatStyle]::Flat
$btnPasta.FlatAppearance.BorderColor = $corBorda
$btnPasta.BackColor = $corFundo
$btnPasta.ForeColor = $corTexto
$btnPasta.Cursor = [System.Windows.Forms.Cursors]::Hand
$btnPasta.Add_Click({
    $fbd = New-Object System.Windows.Forms.FolderBrowserDialog
    $fbd.Description = 'Selecione a pasta para instalar o GS Group'
    $fbd.SelectedPath = $txtPasta.Text
    if ($fbd.ShowDialog() -eq [System.Windows.Forms.DialogResult]::OK) {
        $sel = $fbd.SelectedPath
        if (-not $sel.EndsWith($nomeApp)) { $sel = Join-Path $sel $nomeApp }
        $txtPasta.Text = $sel
    }
    $fbd.Dispose()
})
$body.Controls.Add($btnPasta)

$chkDesktop = New-Object System.Windows.Forms.CheckBox
$chkDesktop.Text = 'Criar atalho na Area de Trabalho'
$chkDesktop.Checked = $true
$chkDesktop.AutoSize = $true
$chkDesktop.ForeColor = $corTexto
$chkDesktop.Location = [System.Drawing.Point]::new(18, 122)
$body.Controls.Add($chkDesktop)

$chkMenu = New-Object System.Windows.Forms.CheckBox
$chkMenu.Text = 'Criar atalho no Menu Iniciar'
$chkMenu.Checked = $true
$chkMenu.AutoSize = $true
$chkMenu.ForeColor = $corTexto
$chkMenu.Location = [System.Drawing.Point]::new(18, 148)
$body.Controls.Add($chkMenu)

$chkAbrir = New-Object System.Windows.Forms.CheckBox
$chkAbrir.Text = 'Abrir o GS Group automaticamente ao concluir'
$chkAbrir.Checked = $true
$chkAbrir.AutoSize = $true
$chkAbrir.ForeColor = $corTexto
$chkAbrir.Location = [System.Drawing.Point]::new(18, 174)
$body.Controls.Add($chkAbrir)

# Barra de progresso moderna (oculta ate iniciar)
$script:pctAtual = 0
$lblStatus = New-Object System.Windows.Forms.Label
$lblStatus.Text = ''
$lblStatus.ForeColor = $corSuave
$lblStatus.Location = [System.Drawing.Point]::new(18, 118)
$lblStatus.Size = [System.Drawing.Size]::new(390, 22)
$lblStatus.Visible = $false
$body.Controls.Add($lblStatus)

$lblPct = New-Object System.Windows.Forms.Label
$lblPct.Text = '0%'
$lblPct.ForeColor = $corCiano
$lblPct.Font = New-Object System.Drawing.Font('Segoe UI', 9.5, [System.Drawing.FontStyle]::Bold)
$lblPct.TextAlign = [System.Drawing.ContentAlignment]::TopRight
$lblPct.Location = [System.Drawing.Point]::new(412, 118)
$lblPct.Size = [System.Drawing.Size]::new(66, 22)
$lblPct.Visible = $false
$body.Controls.Add($lblPct)

$progBg = New-Object System.Windows.Forms.Panel
$progBg.Location = [System.Drawing.Point]::new(18, 146)
$progBg.Size = [System.Drawing.Size]::new(460, 14)
$progBg.BackColor = $corFundo
$progBg.Visible = $false
$progBg.Add_Paint({
    param($s, $e)
    $wFill = [int]([math]::Round(($s.Width * $script:pctAtual) / 100.0))
    if ($wFill -gt 0) {
        $br = [System.Drawing.Drawing2D.LinearGradientBrush]::new(
            [System.Drawing.Point]::new(0, 0),
            [System.Drawing.Point]::new([math]::Max(2, $s.Width), 0),
            $corPrimaria,
            $corCiano
        )
        $e.Graphics.FillRectangle($br, 0, 0, $wFill, $s.Height)
        $br.Dispose()
    }
    $pen = New-Object System.Drawing.Pen($corBorda, 1)
    $e.Graphics.DrawRectangle($pen, 0, 0, $s.Width - 1, $s.Height - 1)
    $pen.Dispose()
})
$body.Controls.Add($progBg)

# Rodape de botoes
$btnCancelar = New-Object System.Windows.Forms.Button
$btnCancelar.Text = 'Cancelar'
$btnCancelar.Location = [System.Drawing.Point]::new(274, 360)
$btnCancelar.Size = [System.Drawing.Size]::new(108, 36)
$btnCancelar.FlatStyle = [System.Windows.Forms.FlatStyle]::Flat
$btnCancelar.FlatAppearance.BorderColor = $corBorda
$btnCancelar.BackColor = $corCard
$btnCancelar.ForeColor = $corSuave
$btnCancelar.Cursor = [System.Windows.Forms.Cursors]::Hand
$btnCancelar.Add_Click({ $form.Close() })
$form.Controls.Add($btnCancelar)

$btnInstalar = New-Object System.Windows.Forms.Button
$btnInstalar.Text = if ($jaExiste) { 'Atualizar agora' } else { 'Instalar agora' }
$btnInstalar.Location = [System.Drawing.Point]::new(392, 360)
$btnInstalar.Size = [System.Drawing.Size]::new(128, 36)
$btnInstalar.FlatStyle = [System.Windows.Forms.FlatStyle]::Flat
$btnInstalar.FlatAppearance.BorderSize = 0
$btnInstalar.BackColor = $corPrimaria
$btnInstalar.ForeColor = [System.Drawing.Color]::White
$btnInstalar.Font = New-Object System.Drawing.Font('Segoe UI', 9.5, [System.Drawing.FontStyle]::Bold)
$btnInstalar.Cursor = [System.Windows.Forms.Cursors]::Hand
$btnInstalar.Add_MouseEnter({ if ($btnInstalar.Enabled) { $btnInstalar.BackColor = $corPrimHover } })
$btnInstalar.Add_MouseLeave({ if ($btnInstalar.Enabled) { $btnInstalar.BackColor = $corPrimaria } })

$script:instalado = $false
$script:exeInstalado = ''
$script:pastaInstalada = ''

$btnInstalar.Add_Click({
    if ($script:instalado) {
        if ($chkAbrir.Checked -and $script:exeInstalado -and (Test-Path $script:exeInstalado)) {
            Start-Process -FilePath $script:exeInstalado -WorkingDirectory $script:pastaInstalada
        }
        $form.Close()
        return
    }

    $dest = $txtPasta.Text.Trim()
    if (-not $dest) { $dest = $destinoPadrao }

    $txtPasta.Enabled = $false
    $btnPasta.Enabled = $false
    $chkDesktop.Visible = $false
    $chkMenu.Visible = $false
    $chkAbrir.Visible = $false
    $btnCancelar.Enabled = $false
    $btnInstalar.Enabled = $false
    $btnInstalar.Text = 'Instalando...'

    $lblStatus.Visible = $true
    $lblPct.Visible = $true
    $progBg.Visible = $true
    [System.Windows.Forms.Application]::DoEvents()

    try {
        $script:pastaInstalada = $dest
        $script:exeInstalado = Executar-Instalacao -Destino $dest -AtalhoDesktop $chkDesktop.Checked -AtalhoMenu $chkMenu.Checked -OnProgresso {
            param($p, $t)
            $script:pctAtual = $p
            $lblPct.Text = "$p%"
            $lblStatus.Text = $t
            $progBg.Invalidate()
            [System.Windows.Forms.Application]::DoEvents()
        }

        $script:instalado = $true
        $lblDesc.Text = "$nomeApp v$versao instalado com sucesso! Clique em Concluir para finalizar."
        $lblDesc.ForeColor = $corSucesso
        $lblStatus.ForeColor = $corSucesso
        $btnCancelar.Visible = $false
        $btnInstalar.Enabled = $true
        $btnInstalar.BackColor = $corSucesso
        $btnInstalar.Text = if ($chkAbrir.Checked) { 'Concluir e abrir' } else { 'Concluir' }
    } catch {
        $lblStatus.ForeColor = [System.Drawing.Color]::FromArgb(248, 113, 113)
        $lblStatus.Text = "Erro: $($_.Exception.Message)"
        $btnCancelar.Enabled = $true
        $btnInstalar.Enabled = $true
        $btnInstalar.Text = 'Tentar novamente'
        [System.Windows.Forms.MessageBox]::Show(
            "Falha ao instalar o ${nomeApp}:`n$($_.Exception.Message)`n`nFeche o $nomeApp (icone proximo ao relogio) e tente novamente.",
            "Erro na instalacao - $nomeApp",
            [System.Windows.Forms.MessageBoxButtons]::OK,
            [System.Windows.Forms.MessageBoxIcon]::Error
        ) | Out-Null
    }
})
$form.Controls.Add($btnInstalar)

$form.AcceptButton = $btnInstalar
[void]$form.ShowDialog()
'@
    $instalarPs1 = $instalarPs1.Replace('__VERSAO__', $versao)
    $instalarPath = Join-Path $tmpBuild 'instalar.ps1'
    [System.IO.File]::WriteAllText($instalarPath, $instalarPs1, [System.Text.UTF8Encoding]::new($true))

    $runCmdPath = Join-Path $tmpBuild 'run.cmd'
    $runCmd = "@echo off`r`npowershell.exe -NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File `"%~dp0instalar.ps1`"`r`n"
    [System.IO.File]::WriteAllText($runCmdPath, $runCmd, [System.Text.Encoding]::ASCII)

    $exeLocalOut = Join-Path $tmpBuild 'GS-Group-Setup-x64.exe'
    $sedPath     = Join-Path $tmpBuild 'setup.sed'

    $sed = @"
[Version]
Class=IEXPRESS
SEDVersion=3
[Options]
PackagePurpose=InstallApp
ShowInstallProgramWindow=1
HideExtractAnimation=1
UseLongFileName=1
InsideCompressed=0
CAB_FixedSize=0
CAB_ResvCodeSigning=0
RebootMode=N
InstallPrompt=
DisplayLicense=
FinishMessage=
TargetName=$exeLocalOut
FriendlyName=GS Group v$versao Setup
AppLaunched=cmd.exe /c run.cmd
PostInstallCmd=<None>
AdminQuietInstCmd=
UserQuietInstCmd=
SourceFiles=SourceFiles
[Strings]
FILE0="app.zip"
FILE1="instalar.ps1"
FILE2="run.cmd"
FILE3="icon.ico"
FILE4="icon.png"
[SourceFiles]
SourceFiles0=$tmpBuild
[SourceFiles0]
%FILE0%=
%FILE1%=
%FILE2%=
%FILE3%=
%FILE4%=
"@
    [System.IO.File]::WriteAllText($sedPath, $sed, [System.Text.Encoding]::ASCII)

    Write-Host 'Gerando instalador GS-Group-Setup-x64.exe via IExpress...'
    $proc = Start-Process -FilePath 'iexpress.exe' -ArgumentList '/N', '/Q', $sedPath -Wait -PassThru -NoNewWindow
    if ($proc.ExitCode -ne 0 -or -not (Test-Path $exeLocalOut)) {
        throw "IExpress falhou com codigo $($proc.ExitCode)."
    }

    # Injeta o icone proprio do GS Group no GS-Group-Setup-x64.exe
    if (Test-Path $icoSrc) {
        Write-Host 'Aplicando icone proprio ao GS-Group-Setup-x64.exe...'
        [PeIconInjector]::Inject($exeLocalOut, $icoSrc)
    }

    Copy-Item -LiteralPath $exeLocalOut -Destination $exeDist -Force
    $tamMb = [math]::Round((Get-Item -LiteralPath $exeDist).Length / 1MB, 1)
    Write-Host "Instalador .exe gerado com sucesso: $exeDist ($tamMb MB)"
} finally {
    Remove-Item -LiteralPath $tmpBuild -Recurse -Force -ErrorAction SilentlyContinue
}
