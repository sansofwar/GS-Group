#!/usr/bin/env python3
"""
Empacota o GS Group Offline para Windows x64:
- Electron v35 (win32-x64)
- PHP portátil oficial para Windows (NTS x64 com SQLite/PDO)
- Código do sistema web (login/, sem banco.sqlite nem uploads/)
- Gera desktop/dist/GS-Group-Offline-Windows-x64.zip
"""
import glob
import json
import os
import shutil
import struct
import subprocess
import sys
import time
import urllib.request
import zipfile

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
OFFLINE_DIR = os.path.join(BASE_DIR, "offline")
LOGIN_DIR = os.path.abspath(os.path.join(BASE_DIR, "..", "login"))
CACHE_DIR = os.path.join(BASE_DIR, ".cache")
DIST_DIR = os.path.join(BASE_DIR, "dist")

PHP_ZIP_NAME = "php-8.3.37-nts-Win32-vs16-x64.zip"
PHP_ZIP_URL = f"https://windows.php.net/downloads/releases/{PHP_ZIP_NAME}"
PHP_ARCHIVE_URL = f"https://windows.php.net/downloads/releases/archives/{PHP_ZIP_NAME}"

EXT_NECESSARIAS = {
    "php_pdo_sqlite.dll",
    "php_sqlite3.dll",
    "php_mbstring.dll",
    "php_fileinfo.dll",
    "php_openssl.dll",
}

IGNORAR_WWW = {
    "banco.sqlite",
    "banco.sqlite-journal",
    "banco.sqlite-wal",
    "banco.sqlite-shm",
    "uploads",
}


def encontrar_electron_zip():
    with open(os.path.join(BASE_DIR, "node_modules", "electron", "package.json"), "r", encoding="utf-8") as f:
        ver = json.load(f)["version"]
    alvo = f"electron-v{ver}-win32-x64.zip"
    padroes = [
        os.path.expanduser(f"~/.cache/electron/*/{alvo}"),
        os.path.expanduser(f"~/.cache/electron/{alvo}"),
        os.path.join(CACHE_DIR, alvo),
    ]
    for p in padroes:
        encontrados = glob.glob(p)
        if encontrados:
            return encontrados[0], ver

    os.makedirs(CACHE_DIR, exist_ok=True)
    destino = os.path.join(CACHE_DIR, alvo)
    url = f"https://github.com/electron/electron/releases/download/v{ver}/{alvo}"
    print(f"Baixando Electron v{ver}...")
    baixar_arquivo(url, destino)
    return destino, ver


def baixar_arquivo(url, destino):
    os.makedirs(os.path.dirname(destino), exist_ok=True)
    tmp = destino + ".part"
    req = urllib.request.Request(url, headers={"User-Agent": "GSGroup-Builder/1.0"})
    with urllib.request.urlopen(req, timeout=120) as resp, open(tmp, "wb") as out:
        shutil.copyfileobj(resp, out, length=1024 * 256)
    os.replace(tmp, destino)


def garantir_php_zip():
    os.makedirs(CACHE_DIR, exist_ok=True)
    destino = os.path.join(CACHE_DIR, PHP_ZIP_NAME)
    if os.path.isfile(destino) and os.path.getsize(destino) > 5_000_000:
        print(f"Usando PHP em cache: {destino}")
        return destino

    for url in (PHP_ZIP_URL, PHP_ARCHIVE_URL):
        try:
            print(f"Baixando PHP portátil ({PHP_ZIP_NAME})...")
            baixar_arquivo(url, destino)
            return destino
        except Exception as exc:
            print(f"Aviso ao baixar de {url}: {exc}")

    raise RuntimeError("Não foi possível baixar o PHP portátil para Windows.")


def gerar_ico_de_png(png_path, ico_path):
    """Cria um .ico válido contendo a imagem PNG (suportado desde Windows Vista)."""
    with open(png_path, "rb") as f:
        png_bytes = f.read()
    # Lê largura e altura do header IHDR do PNG (bytes 16..24)
    w, h = struct.unpack(">II", png_bytes[16:24])
    bw = 0 if w >= 256 else w
    bh = 0 if h >= 256 else h
    header = struct.pack("<HHH", 0, 1, 1)
    entry = struct.pack("<BBBBHHII", bw, bh, 0, 0, 1, 32, len(png_bytes), 6 + 16)
    with open(ico_path, "wb") as out:
        out.write(header + entry + png_bytes)


def extrair_php_minimo(php_zip, destino_php):
    os.makedirs(os.path.join(destino_php, "ext"), exist_ok=True)
    with zipfile.ZipFile(php_zip, "r") as z:
        for info in z.infolist():
            nome = info.filename.replace("\\", "/")
            if info.is_dir():
                continue
            # Mantém php.exe e todas as DLLs da raiz (evita faltar dependência de runtime)
            if "/" not in nome and (nome.lower() == "php.exe" or nome.lower().endswith(".dll")):
                with z.open(info) as src, open(os.path.join(destino_php, nome), "wb") as dst:
                    shutil.copyfileobj(src, dst)
            # Mantém apenas as extensões necessárias em ext/
            elif nome.lower().startswith("ext/"):
                base = os.path.basename(nome)
                if base.lower() in EXT_NECESSARIAS:
                    with z.open(info) as src, open(os.path.join(destino_php, "ext", base), "wb") as dst:
                        shutil.copyfileobj(src, dst)


def copiar_www(origem, destino, versao):
    os.makedirs(destino, exist_ok=True)
    for item in os.listdir(origem):
        if item in IGNORAR_WWW or item.startswith("."):
            continue
        o = os.path.join(origem, item)
        d = os.path.join(destino, item)
        if os.path.isdir(o):
            shutil.copytree(o, d, dirs_exist_ok=True)
        else:
            shutil.copy2(o, d)
    with open(os.path.join(destino, ".build"), "w", encoding="utf-8") as f:
        f.write(f"{versao}-{int(time.time())}")


def main():
    with open(os.path.join(OFFLINE_DIR, "package.json"), "r", encoding="utf-8") as f:
        pkg = json.load(f)
    versao = pkg.get("version", "1.0.0")

    electron_zip, electron_ver = encontrar_electron_zip()
    print(f"Usando Electron v{electron_ver}: {electron_zip}")
    php_zip = garantir_php_zip()

    out_dir = os.path.join(DIST_DIR, "GS Group Offline-win32-x64")
    if os.path.exists(out_dir):
        shutil.rmtree(out_dir)
    os.makedirs(out_dir, exist_ok=True)

    print("Extraindo Electron...")
    with zipfile.ZipFile(electron_zip, "r") as z:
        z.extractall(out_dir)

    exe_orig = os.path.join(out_dir, "electron.exe")
    exe_dest = os.path.join(out_dir, "GS Group Offline.exe")
    if os.path.exists(exe_orig):
        os.rename(exe_orig, exe_dest)

    default_asar = os.path.join(out_dir, "resources", "default_app.asar")
    if os.path.exists(default_asar):
        os.remove(default_asar)

    app_dir = os.path.join(out_dir, "resources", "app")
    os.makedirs(app_dir, exist_ok=True)
    for arq in ("package.json", "main.js", "preload.js", "carregando.html"):
        shutil.copy2(os.path.join(OFFLINE_DIR, arq), os.path.join(app_dir, arq))

    icon_png = os.path.join(BASE_DIR, "icon.png")
    shutil.copy2(icon_png, os.path.join(app_dir, "icon.png"))
    gerar_ico_de_png(icon_png, os.path.join(app_dir, "icon.ico"))

    print("Instalando PHP portátil + SQLite embutido...")
    extrair_php_minimo(php_zip, os.path.join(out_dir, "resources", "php"))

    print("Copiando aplicação web (sem banco pessoal)...")
    copiar_www(LOGIN_DIR, os.path.join(out_dir, "resources", "www"), versao)

    zip_out = os.path.join(DIST_DIR, "GS-Group-Offline-Windows-x64.zip")
    if os.path.exists(zip_out):
        os.remove(zip_out)

    print("Compactando pacote final para download...")
    with zipfile.ZipFile(zip_out, "w", zipfile.ZIP_DEFLATED, compresslevel=6) as z:
        for root, _, files in os.walk(out_dir):
            for fname in files:
                full = os.path.join(root, fname)
                rel = os.path.relpath(full, DIST_DIR)
                z.write(full, rel)

    mb = os.path.getsize(zip_out) / 1048576
    print(f"Build Offline concluído! v{versao}")
    print(f"Executável: {exe_dest}")
    print(f"Pacote ZIP: {zip_out} ({mb:.1f} MB)")


if __name__ == "__main__":
    main()
