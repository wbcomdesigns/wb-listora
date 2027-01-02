# Import & Export

> **Availability:** Free + Pro. Pro adds the visual bulk importer (mapping UI) and Google Places import.

Bulk-import listings from CSV, JSON, or GeoJSON files, and bulk-export your directory in the same formats. Plus competitor migrators for the five most common WordPress directory plugins (GeoDirectory, Directorist, BDP, ListingPro, HivePress) - read their data straight from the database and convert to Listora listings, no manual export step required.

Since 1.2.0, demo-pack and large CSV imports run in the background on Action Scheduler rather than as a single slow request - you can close the browser tab and return later.

![Import/Export - settings tab with file picker, field-mapping preview, and run-as-WP-CLI option](../images/import-export-tab.webp)

## What it is

Three integrated flows live under one Settings tab:

### 1. Universal file importers (CSV / JSON / GeoJSON)

- **CSV importer** (`Csv_Importer`) - pick a file, map source columns to Listora fields in a visual mapper, optionally skip the header row, preview the first 10 rows, run the full import. Defaults to `skip_first_row = true` for CSV.
- **JSON importer** - accepts an array of listing objects with title/type/lat/lng/fields keys.
- **GeoJSON importer** - accepts a standard FeatureCollection; each feature becomes a listing with geometry → `lat`/`lng` + properties → fields.

Each importer:
- Streams the file (10MB+ files run without exhausting memory)
- Validates required fields before writing
- Reports per-row errors so partial imports don't fail silently
- Keeps a listing that misses a required field of its type as a draft, and says which fields to fill in before publishing (competitor migrators do the same)
- Writes one batch at a time (default 100 listings/batch)

### 2. Background imports (since 1.2.0)

Files larger than a small threshold (or any demo-pack import) run as a background job on Action Scheduler instead of blocking the request. This means:

- You can upload a 5,000-row CSV, start the import, and close the browser tab. Listora processes it in the background.
- A progress widget on the Import / Export page shows the current run status (queued, running, done, or failed), how many rows have been processed, and how many remain.
- If a batch fails, Listora retries it automatically. After three consecutive failures on the same chunk, the run is marked as failed. It does not go on by itself. The message names the row it stopped at.
- Every row is fingerprinted before writing, so an automatic retry never creates duplicate listings. A new upload of the same file is a new import: use **Continue import** instead, or remove the finished rows from the file first.
- The search index rebuilds automatically once the final batch completes.

**Checking import progress:**

Go to **Listora → Settings → Import / Export** and look for the import progress widget. It updates while a run is active. For CLI access: `wp listora import:status {run_id}`.

**What "failed" means:**

If the progress widget shows "failed", the import stopped after too many consecutive errors on the same batch. The rows processed before the failure remain in your directory.

Press **Continue import** above the progress widget. The import goes on in the same run: finished rows are not added again, and only the row it stopped at is left out. When the import is over, the message lists the rows that were left out, so you can add them by hand. To find out why a row fails, check your server's PHP error log.

The uploaded file can hold contact details, so it is kept for one day after a failure and then deleted. After that the import can no longer be continued: upload the file again without the finished rows. You can leave the settings page in the meantime: when you come back, it shows an import that still runs, and a failed one with its button.

### 3. Competitor migrators (database-direct)

Five WordPress directory plugins are supported with database-direct readers - no need to export from the source plugin first:

| Source plugin | Migrator class | What it reads |
|---|---|---|
| **GeoDirectory** | `Geodirectory_Migrator` | `gd_place_detail` + custom post types + taxonomies |
| **Directorist** | `Directorist_Migrator` | `at_biz_dir` posts + Directorist meta keys |
| **Business Directory Plugin (BDP)** | `BDP_Migrator` | BDP custom tables + WP posts |
| **ListingPro** | `Listingpro_Migrator` | `listing` post type + ListingPro meta |
| **HivePress** | `Hivepress_Migrator` | `hp_listing` CPT + vendor ownership resolution (since 1.2.0) |

All five extend a common base (`Migration_Base`) so the conversion logic (terms, addresses, custom fields) is shared. Each migrator's mapping decisions are documented at `audit/architecture/competitor-schemas/{slug}.md` in the plugin repo - every field's destination is verified, no guessing.

### 4. CSV exporter

- `Csv_Exporter` produces a CSV of the full directory or any filtered slice (by type, by category, by date range, by status). Includes core fields + custom fields + lat/lng.
- One-click export from the admin tab; WP-CLI equivalent for scripting: `wp listora export --type=restaurant --output=file.csv`.

## How you use it

### Import a CSV

1. Open **Listora → Settings → Import / Export** and find the **Import** card. With Pro active, the [Visual Import](visual-import.md) replaces this card.
2. **Listing type** (required) - pick the type the rows become.
3. **CSV file** - choose a `.csv` whose first row holds the column headers. (For files over 10MB, use the WP-CLI command instead.)
4. **Field mapping** - each column gets a drop-down of the fields that type has, including its custom fields. Columns whose header matches a field are matched for you. A column nothing matches is skipped, not written to Title, and the list of fields changes if you change the type.
5. **Import CSV.** The whole file goes in one request and runs in the background, with a progress bar that shows imported and skipped rows.

### How choices, hours, prices and social links are read

These apply to CSV, JSON and GeoJSON files, and to Pro's Visual Import.

| Field | What you can write |
|---|---|
| Dropdown, radio and multi-select fields | The choice as visitors see it, such as `High chair`, or its stored value (`high-chair`). Capital letters do not matter. For a multi-select, put a comma, `;` or `|` between choices |
| Business Hours | English text such as `Daily 8am to 6pm`, `Mon-Fri 9:00-17:00, Sat 10am-2pm, Sun closed` or `24/7`, or the format the CSV export writes |
| Price | `20`, `$20`, `1,250.50 EUR`. Not `1.250`: it can mean two prices, so write `1250` or `1.25` |
| Social Links | One or more addresses with a comma or space between them, or the format the CSV export writes |

Nothing is guessed. A value that cannot be read, or that can mean two things (such as `9-5` without am or pm), is left out, and the result names the row and the field so you can fill it in by hand. The same happens with a choice the field does not have: the other choices in that cell are kept. An empty cell is not reported.

### Migrate from a competitor

1. Install the source plugin in the same WordPress (don't delete it yet).
2. **Listora → Settings → Migration** → pick the source plugin. With Listora Pro active, the same tool is at **Listora → Settings → Import / Export**, in the **Competitor Migration** section.
3. The migrator runs in batches; progress shows N of M source rows. A source listing that was already migrated is skipped, so a re-run does not duplicate it.
4. After migration completes, verify a sample of listings on the front-end.
5. Deactivate the source plugin once you're confident migration is complete.

### WP-CLI alternative

```bash
# Import
wp listora import file.csv --type=restaurant --batch-size=200

# Export
wp listora export --type=restaurant --output=restaurants.csv
wp listora export --status=publish --output=full-directory.csv

# Migrate
wp listora migrate --from=geodirectory --dry-run # preview only
wp listora migrate --from=geodirectory # run for real
wp listora migrate --from=hivepress    # HivePress (since 1.2.0)
```

WP-CLI is recommended for >10K rows since it bypasses the admin UI's PHP `max_execution_time` constraint.

## Settings & options

| Tool | Class | Notes |
|---|---|---|
| CSV import | `Csv_Importer` | Streaming, batched, header-skip default on |
| JSON import | `Json_Importer` | Array of listing objects |
| GeoJSON import | `Geojson_Importer` | FeatureCollection |
| CSV export | `Csv_Exporter` | Full or filtered |
| GeoDirectory migrator | `Geodirectory_Migrator` | DB-direct |
| Directorist migrator | `Directorist_Migrator` | DB-direct |
| BDP migrator | `BDP_Migrator` | DB-direct |
| ListingPro migrator | `Listingpro_Migrator` | DB-direct |
| HivePress migrator | `Hivepress_Migrator` | DB-direct (since 1.2.0) |

Developer hooks:

- `wb_listora_import_row` (filter) - transform a row before persisting; useful for data cleanup, custom field mapping, conditional rejection.
- `wb_listora_export_row` (filter) - transform a row before writing to CSV/JSON.
- `wb_listora_get_migrators` (filter) - register a custom competitor migrator. See [Migrate from another plugin](#related) for details.

## Related

- [From GeoDirectory](../migrate-from-geodirectory.md)
- [From Directorist](../migrate-from-directorist.md)
- [From Business Directory Plugin](../migrate-from-business-directory-plugin.md)
- [From ListingPro](../migrate-from-listingpro.md)
- [From HivePress](../migrate-from-hivepress.md)
- [WP-CLI Commands](../developer-guide/wp-cli-commands.md)
- [Developer Reference: Hooks](../developer-guide/hooks-reference.md)
