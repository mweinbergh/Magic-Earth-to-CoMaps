#!/usr/bin/env python3
"""
Magic Earth DB to KML/KMZ Export
Generates CoMaps-compatible KML and KMZ from a Magic Earth SQLite database.
One KML and KMZ file per category (CTG) in a directory named after HEAD.name.

Usage: python magic-earth-to-kml.py <favorites.db> [<output path>]
Example: python magic-earth-to-kml.py favorites.db
         Creates: Favourites.kml/*.kml and Favourites.kmz/*.kmz
"""

import os
import re
import shutil
import sqlite3
import sys
import zipfile
from xml.sax.saxutils import escape as xml_escape_raw

SCALE = 3200000.0
MOD_2_32 = 4294967296
SIGN_THRESHOLD = 2147483648
CATEG_OFFSET = 10000


def coord_to_lat_lon(coord):
    coord = int(coord)
    # PHP semantics: high = (int)($coord / MOD_2_32), low = $coord % MOD_2_32
    # (truncated remainder, sign of dividend). Integer arithmetic avoids float error.
    if coord >= 0:
        high = coord // MOD_2_32
        low = coord % MOD_2_32
    else:
        high = -((-coord) // MOD_2_32)
        low = coord - high * MOD_2_32
    if low >= SIGN_THRESHOLD:
        low -= MOD_2_32
    return {'lat': high / SCALE, 'lon': low / SCALE}


def xml_escape(s):
    return xml_escape_raw(s, {'"': '&quot;', "'": '&apos;'})


def sanitize_filename(name, id):
    safe = re.sub(r'[^\w\s\-_]', '_', name)
    safe = re.sub(r'\s+', '_', safe.strip())
    safe = re.sub(r'_+', '_', safe)
    return safe if safe != '' else 'No List'


def sanitize_dir_name(name):
    safe = re.sub(r'[\/\\:\*\?"<>|]', '_', name)
    safe = re.sub(r'\s+', '_', safe.strip())
    safe = re.sub(r'_+', '_', safe)
    return safe if safe != '' else 'Favourites'


def usage():
    print('Usage: python ' + os.path.basename(__file__) + ' <favorites.db> [<output path>]')
    print('  favorites.db   Path to Magic Earth SQLite database')
    print('  output path   Optional (default: .)')
    print('                Creates <path>/<HEAD.name>.kml/*.kml and <path>/<HEAD.name>.kmz/*.kmz')


# Argument parsing
args = sys.argv[1:]
db_path = args[0] if len(args) >= 1 else None
output_base = args[1] if len(args) >= 2 else '.'

if db_path is None or db_path == '-h' or db_path == '--help':
    usage()
    sys.exit(1 if db_path is None else 0)

if not os.path.exists(db_path):
    print(f'Error: Database file not found: {db_path}', file=sys.stderr)
    sys.exit(1)

try:
    db = sqlite3.connect(db_path)
    db.row_factory = sqlite3.Row
except Exception as e:
    print(f'Error: Could not open SQLite database: {e}', file=sys.stderr)
    sys.exit(1)

# HEAD: document name
doc_name = 'Favourites'
row = db.execute('SELECT name FROM HEAD LIMIT 1').fetchone()
if row and row['name'] is not None:
    doc_name = row['name']

# CTG: categories
categories = {}
cur = db.execute('SELECT id, name FROM CTG ORDER BY id')
for row in cur:
    filename = sanitize_filename(row['name'] or '', int(row['id']))
    categories[int(row['id'])] = {
        'name': 'No List' if filename == 'No List' else (row['name'] or ''),
        'filename': filename,
    }

# LMK: group placemarks by category (categ = 10000 + CTG.id)
placemarks_by_categ = {}
try:
    cur = db.execute('SELECT id, name, desc, coord, categ FROM LMK ORDER BY name')
except sqlite3.Error:
    print('Error: Could not read LMK table', file=sys.stderr)
    sys.exit(1)

for row in cur:
    coord = row['coord'] if row['coord'] is not None else 0
    if coord == 0:
        continue
    ll = coord_to_lat_lon(coord)
    pm = {
        'name': row['name'] if row['name'] is not None else '',
        'desc': row['desc'] if row['desc'] is not None else '',
        'lon': ll['lon'],
        'lat': ll['lat'],
    }
    categ = int(row['categ']) - CATEG_OFFSET if row['categ'] is not None else 0
    placemarks_by_categ.setdefault(categ, []).append(pm)

db.close()

# Create directories
base_name = sanitize_dir_name(doc_name)
output_base = output_base.rstrip('/')
kml_dir = os.path.join(output_base, base_name + '.kml')
kmz_dir = os.path.join(output_base, base_name + '.kmz')

dirs_to_remove = [d for d in (kml_dir, kmz_dir) if os.path.isdir(d)]
if dirs_to_remove:
    print('Directory already exists: ' + ', '.join(dirs_to_remove), file=sys.stderr)
    print('Delete and overwrite? (y/n): ', end='', flush=True)
    line = input()
    answer = line.strip().lower()
    if answer == '' or (answer[0] != 'j' and answer[0] != 'y'):
        print('Cancelled.')
        sys.exit(0)
    for d in dirs_to_remove:
        shutil.rmtree(d)

try:
    os.makedirs(kml_dir, mode=0o755)
except OSError as e:
    print(f'Error: Could not create directory: {kml_dir} ({e})', file=sys.stderr)
    sys.exit(1)
try:
    os.makedirs(kmz_dir, mode=0o755)
except OSError as e:
    print(f'Error: Could not create directory: {kmz_dir} ({e})', file=sys.stderr)
    sys.exit(1)
print(f'Directories: {kml_dir}, {kmz_dir}')

# Merge LMK without matching CTG into "Uncategorized"
orphans = []
for categ_id in list(placemarks_by_categ):
    if categ_id not in categories:
        orphans = orphans + placemarks_by_categ[categ_id]
        del placemarks_by_categ[categ_id]
if orphans:
    placemarks_by_categ[-1] = orphans
    categories[-1] = {'name': 'Uncategorized', 'filename': 'Uncategorized'}

# Ignore _parked_car_
placemarks_by_categ = {
    categ_id: pms for categ_id, pms in placemarks_by_categ.items()
    if categories.get(categ_id, {}).get('filename', '') != '_parked_car_'
}

# Merge _home_ and _work_ into "Home & Work"
home_work_placemarks = []
home_work_categ_ids = []
for categ_id, pms in placemarks_by_categ.items():
    filename = categories.get(categ_id, {}).get('filename', '')
    if filename == '_home_' or filename == '_work_':
        home_work_placemarks = home_work_placemarks + pms
        home_work_categ_ids.append(categ_id)
for categ_id in home_work_categ_ids:
    del placemarks_by_categ[categ_id]
if home_work_placemarks:
    placemarks_by_categ[-2] = home_work_placemarks
    categories[-2] = {'name': 'Home & Work', 'filename': 'Home & Work'}

# Generate KML and KMZ per category
for categ_id, pms in placemarks_by_categ.items():
    if not pms:
        continue
    cat_name = categories.get(categ_id, {}).get('name', '')
    filename = categories.get(categ_id, {}).get('filename') or sanitize_filename(cat_name, categ_id)

    kml = '<?xml version="1.0" encoding="UTF-8"?>\n'
    kml += '<kml xmlns="http://www.opengis.net/kml/2.2">\n'
    kml += '<Document>\n'
    kml += '  <name>' + xml_escape(cat_name) + '</name>\n'

    for pm in pms:
        kml += '  <Placemark>\n'
        kml += '    <name>' + xml_escape(pm['name']) + '</name>\n'
        kml += '    <description>' + xml_escape(pm['desc']) + '</description>\n'
        kml += '    <Point><coordinates>' + str(pm['lon']) + ',' + str(pm['lat']) + ',0</coordinates></Point>\n'
        kml += '  </Placemark>\n'

    kml += '</Document>\n'
    kml += '</kml>'

    kml_path = os.path.join(kml_dir, filename + '.kml')
    try:
        with open(kml_path, 'w', encoding='utf-8') as f:
            f.write(kml)
    except OSError as e:
        print(f'Error: Could not write KML: {kml_path} ({e})', file=sys.stderr)
        continue

    kmz_path = os.path.join(kmz_dir, filename + '.kmz')
    try:
        with zipfile.ZipFile(kmz_path, 'w') as zf:
            zf.writestr('doc.kml', kml)
        print(f'  {filename}.kml, {filename}.kmz')
    except zipfile.BadZipFile as e:
        print(f'Error: Could not create KMZ: {kmz_path} ({e})', file=sys.stderr)
