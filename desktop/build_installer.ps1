# Gera o instalador unico Windows (.exe) do GS Group usando IExpress (nativo do Windows)
# Uso: powershell -ExecutionPolicy Bypass -File desktop\build_installer.ps1

$ErrorActionPreference = 'Stop'

$desktopDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$distDir    = Join-Path $desktopDir 'dist'
$appSrcDir  = Join-Path $distDir 'GS Group-win32-x64'
$zipDist    = Join-Path $distDir 'GS-Group-Windows-x64.zip'
$exeDist    = Join-Path $distDir 'GS-Group-Setup-x64.exe'

if (-not (Test-Path (Join-Path $appSrcDir 'GS Group.exe'))) {
    throw "Pasta empacotada nao encontrada em: $appSrcDir. Execute 'npm run build:win' primeiro."
}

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

    $appZipLocal = Join-Path $tmpBuild 'app.zip'
    Write-Host 'Compactando arquivos do GS Group...'
    [System.IO.Compression.ZipFile]::CreateFromDirectory($appSrcDir, $appZipLocal, [System.IO.Compression.CompressionLevel]::Optimal, $false)

    # Atualiza tambem o ZIP de auto-atualizacao (com a pasta raiz 'GS Group-win32-x64')
    $zipStage = Join-Path $tmpBuild 'zip-stage'
    New-Item -ItemType Directory -Path $zipStage -Force | Out-Null
    $zipSub = Join-Path $zipStage 'GS Group-win32-x64'
    Copy-Item -LiteralPath $appSrcDir -Destination $zipSub -Recurse -Force
    $zipLocalOut = Join-Path $tmpBuild 'GS-Group-Windows-x64.zip'
    [System.IO.Compression.ZipFile]::CreateFromDirectory($zipStage, $zipLocalOut, [System.IO.Compression.CompressionLevel]::Optimal, $false)
    Copy-Item -LiteralPath $zipLocalOut -Destination $zipDist -Force

    # Script PowerShell embutido dentro do instalador .exe
    $instalarPs1 = @'
param([switch]$Silent)
$ErrorActionPreference = 'Stop'

Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.IO.Compression.FileSystem

$nomeApp = 'GS Group'
$versao  = '__VERSAO__'
$destino = Join-Path $env:LOCALAPPDATA "Programs\$nomeApp"
$exeDest = Join-Path $destino 'GS Group.exe'
$zipArq  = Join-Path $PSScriptRoot 'app.zip'
$regPath = 'HKCU:\Software\Microsoft\Windows\CurrentVersion\Uninstall\GSGroup'

if (-not $Silent) {
    $jaExiste = Test-Path $exeDest
    $msg = if ($jaExiste) {
        "Atualizar o $nomeApp para a versao $versao?`n`nPasta de instalacao:`n$destino"
    } else {
        "Deseja instalar o $nomeApp v$versao neste computador?`n`nPasta de instalacao:`n$destino`n`nSerao criados atalhos na Area de Trabalho e no Menu Iniciar (sem precisar de administrador)."
    }
    $resp = [System.Windows.Forms.MessageBox]::Show(
        $msg,
        "Instalador $nomeApp v$versao",
        [System.Windows.Forms.MessageBoxButtons]::YesNo,
        [System.Windows.Forms.MessageBoxIcon]::Question
    )
    if ($resp -ne [System.Windows.Forms.DialogResult]::Yes) {
        exit 0
    }
}

try {
    # Fecha instancia anterior se estiver aberta
    Get-Process -Name 'GS Group' -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
    Start-Sleep -Milliseconds 500

    if (Test-Path $destino) {
        Remove-Item -LiteralPath $destino -Recurse -Force -ErrorAction SilentlyContinue
        Start-Sleep -Milliseconds 300
    }
    New-Item -ItemType Directory -Path $destino -Force | Out-Null

    [System.IO.Compression.ZipFile]::ExtractToDirectory($zipArq, $destino)

    # Cria atalhos na Area de Trabalho e no Menu Iniciar
    $wsh = New-Object -ComObject WScript.Shell
    $iconeIco = Join-Path $destino 'resources\app\icon.ico'
    $icone = if (Test-Path $iconeIco) { $iconeIco } else { $exeDest }

    $atalhos = @(
        (Join-Path ([Environment]::GetFolderPath('Desktop')) "$nomeApp.lnk"),
        (Join-Path ([Environment]::GetFolderPath('Programs')) "$nomeApp.lnk")
    )
    foreach ($lnkPath in $atalhos) {
        $lnk = $wsh.CreateShortcut($lnkPath)
        $lnk.TargetPath = $exeDest
        $lnk.WorkingDirectory = $destino
        $lnk.Description = 'GS Group - Anotacoes, lembretes, salas e amigos'
        $lnk.IconLocation = "$icone,0"
        $lnk.Save()
    }

    # Registra em "Aplicativos instalados" do Windows (HKCU, sem exigir admin)
    New-Item -Path $regPath -Force | Out-Null
    Set-ItemProperty -Path $regPath -Name 'DisplayName'     -Value $nomeApp
    Set-ItemProperty -Path $regPath -Name 'DisplayVersion'  -Value $versao
    Set-ItemProperty -Path $regPath -Name 'Publisher'       -Value 'GS Group'
    Set-ItemProperty -Path $regPath -Name 'DisplayIcon'     -Value $icone
    Set-ItemProperty -Path $regPath -Name 'InstallLocation' -Value $destino
    Set-ItemProperty -Path $regPath -Name 'UninstallString' -Value "`"$exeDest`" --desinstalar"
    Set-ItemProperty -Path $regPath -Name 'NoModify'        -Value 1 -Type DWord
    Set-ItemProperty -Path $regPath -Name 'NoRepair'        -Value 1 -Type DWord

    if (-not $Silent) {
        [System.Windows.Forms.MessageBox]::Show(
            "$nomeApp v$versao instalado com sucesso!`n`nAtalhos criados na Area de Trabalho e no Menu Iniciar.`nO aplicativo sera aberto agora.",
            "Instalacao concluida - $nomeApp",
            [System.Windows.Forms.MessageBoxButtons]::OK,
            [System.Windows.Forms.MessageBoxIcon]::Information
        ) | Out-Null
    }

    Start-Process -FilePath $exeDest -WorkingDirectory $destino
} catch {
    [System.Windows.Forms.MessageBox]::Show(
        "Falha ao instalar o ${nomeApp}:`n$($_.Exception.Message)`n`nFeche o $nomeApp (icone proximo ao relogio) e tente novamente.",
        "Erro na instalacao - $nomeApp",
        [System.Windows.Forms.MessageBoxButtons]::OK,
        [System.Windows.Forms.MessageBoxIcon]::Error
    ) | Out-Null
    exit 1
}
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
HideExtractAnimation=0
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
[SourceFiles]
SourceFiles0=$tmpBuild
[SourceFiles0]
%FILE0%=
%FILE1%=
%FILE2%=
"@
    [System.IO.File]::WriteAllText($sedPath, $sed, [System.Text.Encoding]::ASCII)

    Write-Host 'Gerando instalador GS-Group-Setup-x64.exe via IExpress...'
    $proc = Start-Process -FilePath 'iexpress.exe' -ArgumentList '/N', '/Q', $sedPath -Wait -PassThru -NoNewWindow
    if ($proc.ExitCode -ne 0 -or -not (Test-Path $exeLocalOut)) {
        throw "IExpress falhou com codigo $($proc.ExitCode)."
    }

    Copy-Item -LiteralPath $exeLocalOut -Destination $exeDist -Force
    $tamMb = [math]::Round((Get-Item -LiteralPath $exeDist).Length / 1MB, 1)
    Write-Host "Instalador .exe gerado com sucesso: $exeDist ($tamMb MB)"
} finally {
    Remove-Item -LiteralPath $tmpBuild -Recurse -Force -ErrorAction SilentlyContinue
}
