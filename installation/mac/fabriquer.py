#!/usr/bin/env python3
"""Fabrique la version d'essai pour Mac (fonctionne sous Linux ou macOS).

    python3 installation/mac/fabriquer.py <dossier des PHP> <dossier de sortie, nouveau>

Le dossier des PHP contient arm64/php et x64/php, extraits de bin/mac/*/php-8.3.zip du dépôt
https://github.com/NativePHP/php-bin, et leurs licences dans license-files/.
"""
import datetime, json, os, shutil, subprocess, sys, zipfile
from pathlib import Path

RACINE = Path(__file__).resolve().parents[2]
ICI = Path(__file__).resolve().parent
EXCLUS = ("tests/", "docs/", "installation/", "candidate-TGS-API/", "passerelle/", "sql/", ".git", "phpunit.xml", "LISEZMOI", "Installer.bat", "Demarrer")

php, sortie = Path(sys.argv[1]).resolve(), Path(sys.argv[2]).resolve()
sortie.mkdir(parents=True)  # échoue si le dossier existe : rien n'est écrasé
app = sortie / "Candidatures IA Essai" / "Candidatures IA Essai.app"
res = app / "Contents" / "Resources"
code = res / "application"

# Seuls les fichiers suivis par git partent : jamais secrets.php, .env, data/ ni candidats/.
suivis = subprocess.run(["git", "ls-files", "-z"], cwd=RACINE, check=True, capture_output=True, text=True).stdout.split("\0")
for f in filter(None, suivis):
    if f.startswith(EXCLUS):
        continue
    (code / f).parent.mkdir(parents=True, exist_ok=True)
    shutil.copyfile(RACINE / f, code / f)
subprocess.run(["composer", "install", "--no-dev", "--no-interaction", "--quiet", "--optimize-autoloader", "--ignore-platform-reqs"], cwd=code, check=True)
(code / "app/lib/secrets.php").write_text("<?php\n// Version d'essai : tout reste dans ce dossier, aucun accès à la base en ligne.\ndefine('BASE_LOCALE', dirname(__DIR__, 2) . '/data/base-essai');\n", encoding="utf-8")

for puce in ("arm64", "x64"):
    shutil.copyfile(php / puce / "php", res / f"php-{puce}")
    os.chmod(res / f"php-{puce}", 0o755)
if (php / "license-files").is_dir():
    shutil.copytree(php / "license-files", res / "licences-php")

version = json.loads((RACINE / "app/version.json").read_text())["version"]
build = datetime.datetime.now().strftime("%Y%m%d.%H%M%S")
(res / "build.txt").write_text(build + "\n")
(app / "Contents/Info.plist").write_text((ICI / "Info.plist").read_text().replace("@VERSION@", version).replace("@BUILD@", build))
(app / "Contents/PkgInfo").write_text("APPL????")
(app / "Contents/MacOS").mkdir()
shutil.copyfile(ICI / "CandidaturesIA", app / "Contents/MacOS/CandidaturesIA")
os.chmod(app / "Contents/MacOS/CandidaturesIA", 0o755)
shutil.copyfile(ICI / "Lisez-moi.txt", app.parent / "Lisez-moi.txt")
try:
    from PIL import Image
    Image.open(RACINE / "public/icone.png").convert("RGBA").resize((512, 512)).save(res / "icone.icns")
except ImportError:
    print("Pillow absent : application sans icône.")

archive = sortie / "Candidatures-IA-Essai-Mac.zip"
with zipfile.ZipFile(archive, "w", zipfile.ZIP_DEFLATED, compresslevel=9) as z:
    for f in sorted(app.parent.rglob("*")):
        if f.is_file():
            z.write(f, f.relative_to(sortie))  # garde le droit d'exécution
print(archive, f"{archive.stat().st_size / 1e6:.0f} Mo")
