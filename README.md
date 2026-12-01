# Magic Earth to CoMaps / Organic Maps

Converts favorites exported from the **Magic Earth** Android app into KML and KMZ files compatible with [CoMaps](https://comaps.app/) or [Organic Maps](https://organicmaps.app/).

**License:** [MIT](LICENSE)

## Requirements

- PHP 7.4+ with SQLite3 and Zip extensions

## Obtaining the Magic Earth Export

Magic Earth stores the favorites export as **`Favourites.xlm`**. Despite the `.xlm` extension, this file is a **SQLite 3 database** (not XML). You can use it directly with this script.

The file can be obtained via:

- ADB backup or file transfer from `Android/data/com.generalmagic.magicearth/`
- Or restore from a device backup
- Magic Earth's built-in export creates `Favourites.xlm`

## Usage

```bash
php magic-earth-to-kml.php <Favourites.xlm> [<output path>]
```

**Examples (using Favourites.xlm):**

```bash
# Export to current directory (creates Favourites.kml/ and Favourites.kmz/)
php magic-earth-to-kml.php Favourites.xlm

# Export to a specific directory
php magic-earth-to-kml.php Favourites.xlm ./export
```

## Output Structure

The script creates two directories named after the list name from the database (default: `Favourites`):

```
<Name>.kml/          # KML files per category
├── No List.kml
├── Gradovi.kml
├── Home & Work.kml
└── ...

<Name>.kmz/          # KMZ files per category (zipped KML)
├── No List.kmz
├── Gradovi.kmz
├── Home & Work.kmz
└── ...
```

## Category Handling

- **Home & Work:** Categories `_home_` and `_work_` are merged into a single "Home & Work" file
- **parked_car:** The `_parked_car_` category is ignored
- **No List:** Placemarks not assigned to any category in Magic Earth are exported as "No List" for CoMaps/Organic Maps

## Overwrite Confirmation

If the output directories already exist, the script will prompt before overwriting:

```
Directory already exists: ./Favourites.kml, ./Favourites.kmz
Delete and overwrite? (y/n):
```

## Import to CoMaps or Organic Maps

For import into CoMaps or Organic Maps, only the **.kmz** files are relevant. The **.kml** files are for informational purposes only and are human-readable (plain XML).

The generated KMZ files can be imported directly into [CoMaps](https://comaps.app/) or [Organic Maps](https://organicmaps.app/).

---

*Author: Cursor AI*
