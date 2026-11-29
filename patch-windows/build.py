"""Build the cumulative Windows patch from committed Academy files."""

import argparse
import hashlib
import json
from pathlib import Path
import subprocess
import zipfile

BASES = {
    '1.2': '136196ebbd75f41a14963296eae285a854fdd7df',
    '1.3': '34781d5cb5b4d1dc80261b00ca0471b022f827f6',
}
FOLDER = 'SeavanAcademy_Patch_1.4'
FILES = tuple(subprocess.check_output([
    'git', 'diff', '--name-only', '--diff-filter=AM', BASES['1.2'], 'HEAD', '--',
    'moodle/course/view.php', 'moodle/local/seavan', 'moodle/local/seavanmedia',
    'moodle/theme/seavan', 'windows-native/academy.ps1', 'windows-native/moodle-config.php',
], text=True).splitlines())

parser = argparse.ArgumentParser()
parser.add_argument('zip', type=Path)
parser.add_argument('--stage-base', choices=BASES, nargs='?', const='1.2',
                    help='Restore an earlier package to test an in-place upgrade')
args = parser.parse_args()
release = subprocess.check_output(['git', 'rev-parse', 'HEAD'], text=True).strip()
manifest = {'bases': list(BASES.values()), 'release': release, 'files': []}


def old_bytes(commit, path):
    result = subprocess.run(['git', 'cat-file', 'blob', f'{commit}:{path}'], capture_output=True)
    if result.returncode == 0:
        return result.stdout
    if b'does not exist' in result.stderr or b'not a valid object name' in result.stderr:
        # Distinguish an added file from an unavailable base object.
        subprocess.run(['git', 'cat-file', '-e', f'{commit}^{{tree}}'], check=True)
        return None
    raise RuntimeError(result.stderr.decode(errors='replace'))


with zipfile.ZipFile(args.zip, 'w', compression=zipfile.ZIP_DEFLATED) as package:
    for path in FILES:
        old = {version: old_bytes(commit, path) for version, commit in BASES.items()}
        new = subprocess.check_output(['git', 'cat-file', 'blob', f'{release}:{path}'])
        before = [hashlib.sha256(data).hexdigest() if data is not None else '' for data in old.values()]
        manifest['files'].append({'path': path, 'before': before, 'after': hashlib.sha256(new).hexdigest()})
        package.writestr(f'{FOLDER}/payload/{path}', new)
        if args.stage_base:
            original = old[args.stage_base]
            if original is None:
                Path(path).unlink()
            else:
                Path(path).write_bytes(original)
    for name in ('APPLY-PATCH.cmd', 'apply-patch.ps1', 'README.fa.md'):
        data = Path('patch-windows', name).read_bytes()
        if name.endswith('.cmd'):
            data = data.replace(b'\r\n', b'\n').replace(b'\n', b'\r\n')
        package.writestr(f'{FOLDER}/{name}', data)
    package.writestr(f'{FOLDER}/manifest.json', json.dumps(manifest, indent=2))
with zipfile.ZipFile(args.zip) as package:
    assert package.testzip() is None
if args.stage_base:
    Path('RELEASE-COMMIT.txt').write_text(BASES[args.stage_base] + '\n', encoding='ascii')
