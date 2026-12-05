// Empacota o GS Group para Windows x64 usando o binário oficial do Electron
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
const { downloadArtifact } = require('@electron/get');

(async () => {
    const pkg = JSON.parse(fs.readFileSync(path.join(__dirname, 'package.json'), 'utf8'));
    const electronPkg = JSON.parse(
        fs.readFileSync(path.join(__dirname, 'node_modules/electron/package.json'), 'utf8')
    );
    const version = electronPkg.version;
    console.log('Usando Electron v' + version + ' (win32-x64)...');

    const zipPath = await downloadArtifact({
        version,
        artifactName: 'electron',
        platform: 'win32',
        arch: 'x64',
    });

    const outDir = path.join(__dirname, 'dist', 'GS Group-win32-x64');
    fs.rmSync(outDir, { recursive: true, force: true });
    fs.mkdirSync(outDir, { recursive: true });

    // Extrai o zip (usa unzip ou python3 zipfile)
    try {
        execFileSync('unzip', ['-q', zipPath, '-d', outDir], { stdio: 'inherit' });
    } catch {
        execFileSync('python3', ['-m', 'zipfile', '-e', zipPath, outDir], { stdio: 'inherit' });
    }

    // Renomeia electron.exe -> GS Group.exe
    const exeOrig = path.join(outDir, 'electron.exe');
    const exeDest = path.join(outDir, 'GS Group.exe');
    if (fs.existsSync(exeOrig)) fs.renameSync(exeOrig, exeDest);

    // Remove app padrão do Electron e instala o GS Group
    const defaultAsar = path.join(outDir, 'resources', 'default_app.asar');
    if (fs.existsSync(defaultAsar)) fs.rmSync(defaultAsar, { force: true });

    const appDir = path.join(outDir, 'resources', 'app');
    fs.mkdirSync(appDir, { recursive: true });

    for (const arq of ['package.json', 'main.js', 'preload.js', 'carregando.html', 'servidor.html', 'icon.png']) {
        fs.copyFileSync(path.join(__dirname, arq), path.join(appDir, arq));
    }

    // Gera o pacote ZIP pronto para download pelo site
    const zipOut = path.join(__dirname, 'dist', 'GS-Group-Windows-x64.zip');
    fs.rmSync(zipOut, { force: true });
    console.log('Compactando pacote para download...');
    execFileSync('python3', [
        '-c',
        `import os, zipfile, sys
src, dst = sys.argv[1], sys.argv[2]
with zipfile.ZipFile(dst, 'w', zipfile.ZIP_DEFLATED, compresslevel=6) as z:
    for root, _, files in os.walk(src):
        for f in files:
            full = os.path.join(root, f)
            rel = os.path.relpath(full, os.path.dirname(src))
            z.write(full, rel)`,
        outDir,
        zipOut,
    ], { stdio: 'inherit' });

    console.log('Build concluido em: ' + outDir);
    console.log('Executavel: ' + exeDest);
    console.log('Pacote ZIP: ' + zipOut);

    // No Windows, gera automaticamente o instalador .exe (GS-Group-Setup-x64.exe)
    if (process.platform === 'win32') {
        const psScript = path.join(__dirname, 'build_installer.ps1');
        if (fs.existsSync(psScript)) {
            console.log('Gerando instalador Windows (.exe)...');
            execFileSync('powershell.exe', ['-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', psScript], { stdio: 'inherit' });
        }
    }
})().catch((err) => {
    console.error(err);
    process.exit(1);
});
