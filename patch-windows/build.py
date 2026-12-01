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
    '1.4': '64bdda2922b97e5dc25a24d8cfb340749ed39ef6',
    '1.5': '89d865bc1cb15c813cef6e3cc2784a7c48af11e3',
    '1.6': 'e46a177d2edb01396ba5fc4e02587760b6c18657',
    '1.7': 'c1c6a396c8c1aa48d23ca4b6fed8261dab0b4664',
    '1.7.1': '1afbd15ffd119ca98a1898258d01b491376425cd',
    '1.7.2': 'e228dbc36935da71562d613417be48e64c548209',
    '1.7.3': '7bb2e3276f3248813fc1fa8b33011bb316613e5b',
    '1.7.4': '29ee0582a0b421987720925b5857ba6af53d5180',
    '1.7.5': '9ef4bd64ffa2a95d33107db355899796fc210c20',
    '1.7.6': '5ba33d6b8312d94765c573518010c4f95898f582',
    '1.7.7': 'f3b826f92cedc5014b39b00a41f05aaa07966bea',
}
FOLDER = 'SeavanAcademy_Patch_1.7.8'
FILES = tuple(subprocess.check_output([
    'git', 'diff', '--name-only', '--diff-filter=AM', BASES['1.2'], 'HEAD', '--',
    'moodle/course/view.php', 'moodle/user/editadvanced_form.php', 'moodle/calendar/classes/local/event/mappers/create_update_form_mapper.php',
    'moodle/calendar/type/jalali/README.md', 'moodle/calendar/type/jalali/version.php',
    'moodle/calendar/type/jalali/classes', 'moodle/calendar/type/jalali/lang', 'moodle/local/seavan', 'moodle/local/seavanmedia',
    'moodle/theme/seavan', 'windows-native/academy.ps1', 'windows-native/network-firewall.ps1', 'windows-native/moodle-config.php', 'windows-native/database.php', 'windows-native/refresh-media-links.php',
], text=True).splitlines())

parser = argparse.ArgumentParser()
parser.add_argument('zip', type=Path)
parser.add_argument('--stage-base', choices=BASES, nargs='?', const='1.2',
                    help='Restore an earlier package to test an in-place upgrade')
args = parser.parse_args()
release = subprocess.check_output(['git', 'rev-parse', 'HEAD'], text=True).strip()
manifest = {'bases': list(BASES.values()), 'release': release, 'files': []}


def old_bytes(commit, path):
    entry = subprocess.check_output(['git', 'ls-tree', '-z', commit, '--', path])
    return subprocess.check_output(['git', 'cat-file', 'blob', f'{commit}:{path}']) if entry else None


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
