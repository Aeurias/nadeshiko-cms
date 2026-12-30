# Armory 3D viewer

The armory character page shows a 3D model of the character with its equipped gear. The model is rendered by [wotlk-viewer](https://github.com/r-o-b-o-t-o/wotlk-viewer) (MIT, three.js) reading assets from a 3.3.5a client - no third-party model CDN is involved.

## How the pieces fit

- **The page** (`templates/armory/armory-character.twig`) renders a `#model` container carrying `data-base` (the data server URL) and `data-appearance` (race, gender, skin, hair, equipped items as JSON).
- **The bundle** (`public/assets/js/wotlk-armory.js`) is built from `frontend/wotlk-armory/src/entry.ts` against `@roboto_/wotlk-viewer-core`.
- **The data server** (`@roboto_/wotlk-viewer-server`) serves the extracted client files over HTTP.
- **The CMS setting** `ARMORY_MODEL_BASE` (environment variable) tells the page where the data server lives. In `local` or `dev` it defaults to `http://127.0.0.1:8090`; in production it must be set, and without it the page renders without the model.
- **The content security policy** allows the data server origin: it derives it from `ARMORY_MODEL_BASE`, and in `local` or `dev` falls back to the loopback server.

## 1. Extract the client data (once per machine)

You need a 3.3.5a client and Node.js 22 or newer (the viewer server declares that engine). The fastest path for an operator is the one-command setup script, which extracts the client, generates the armory data and icons and renders the world maps:

```powershell
.\scripts\setup-client-data.ps1 -Client "C:\World of Warcraft"
```

The individual steps below remain available when you need to run one part by hand. To extract only the client tree:

```powershell
npx --yes --package @roboto_/wotlk-viewer-server wotlk-viewer-extract --client "C:\World of Warcraft" --out "$env:TEMP\wow-client" --clean
```

This reads every MPQ archive and writes the whole client tree - about 18 GB and 199,000 files, so it takes a while.

### Pruning

The viewer only reads a fraction of that. Measured on a full extraction:

- Keep `CHARACTER` (362 MB), `ITEM` (1019 MB), `Environments` (70 MB - the character-creation backdrops), `DBFilesClient` (inside `enUS`), `enUS/Interface/ICONS` (the armory item icons) and `enUS/Interface/GLUES/CHARACTERCREATE` (the class and race icon sheets, step 2a).
- Drop `World` (7.6 GB), `sound` (4.5 GB), the rest of `enUS`, `Creature`, `Dungeons`, `TILESET`, `XTextures`.
- Inside `Textures`, drop `BakedNpcTextures`, `Minimap` and `GuildEmblems`; player and item textures live in their own folders.

A pruned tree is roughly 1.5-2 GB. Prune conservatively - anything the viewer misses shows up as a missing texture, which is easy to spot and copy back.

## 2. Run the data server

```powershell
$env:WOW_CLIENT_DIR = "$env:TEMP\wow-client"
$env:PORT = "8090"
npx --yes --package @roboto_/wotlk-viewer-server wotlk-viewer-server
```

The server reads `WOW_CLIENT_DIR` and `PORT`, and resolves client paths case-insensitively, so the extracted tree's mixed-case folder names just work. Run `--help` on the extract command for its flags.

## 2a. Generate the armory data (once per machine)

The armory needs client-derived data that is never committed (all output folders are gitignored): the DBC table exports, the item, talent and achievement icons, and the player class and race icons. They are Blizzard data, the same as the model data above.

One command does everything for the armory - extraction reuse, DBC export, armory icon decode, class and race icon generation and WebP conversion. The full setup script also renders the maps and the CMS reports progress on `/admin/settings` under Client data:

```powershell
.\scripts\setup-client-data.ps1 -Client "C:\World of Warcraft"
```

Use `-SkipMaps` to generate only the armory data, or call the armory-only script directly:

```powershell
.\scripts\setup-armory-data.ps1 -Client "C:\World of Warcraft"
```

It needs Node.js 22 or newer and Python with Pillow, and takes `-ExtractedDir` (default `$env:TEMP\wow-client`) plus `-Force` to re-extract. The individual steps, if you want them separately:

```powershell
node frontend/wotlk-armory/scripts/export-dbc.mjs "$env:TEMP\wow-client"
node frontend/wotlk-armory/scripts/dump-icons.mjs "$env:TEMP\wow-client\enUS\Interface\ICONS" "$env:TEMP\icon-dump"
python scripts/convert-armory-icons.py "$env:TEMP\icon-dump"
node frontend/wotlk-armory/scripts/dump-player-icons.mjs "$env:TEMP\wow-client\enUS\Interface\GLUES\CHARACTERCREATE" "$env:TEMP\player-icon-dump"
python scripts/convert-player-icons.py "$env:TEMP\player-icon-dump"
```

The DBC export writes nine CSV tables to `api/resources/armory/dbc`. The icon conversion keeps only the icons those tables reference and writes about 5,780 WebP files (roughly 12 MB) to `public/assets/armory/icons`. The player icon conversion crops `UI-CHARACTERCREATE-CLASSES.BLP` and `UI-CharacterCreate-Races.blp` into 10 class and 20 race 18 x 18 WebP icons under `public/assets/img/wow/class` and `public/assets/img/wow/race`. Those two folders are generated at setup and are never committed; a fresh checkout without them shows no class or race icons until you run this step. A few dozen referenced texture names (test textures and unused entries) exist in no client build; those slots fall back to the question-mark icon at runtime. In production, run the same commands on the deployment server from its extracted client and mount or copy the results into the app image - do not commit the output.

The DBC exporter has unit tests: `npm test` inside `frontend/wotlk-armory`.

## 3. Point the CMS at it

In `api/.env`:

```dotenv
ARMORY_MODEL_BASE=http://127.0.0.1:8090
```

Reload `/armory/character/{guid}`. The character stands in the Night Elf creation scene, and a left-drag turns it.

## 4. Rebuild the viewer bundle

After changing `frontend/wotlk-armory/src/entry.ts`:

```powershell
cd frontend/wotlk-armory
npm install
npm run build
```

The bundle is written to `public/assets/js/wotlk-armory.js`.

## Production

The client data must live on the deployment server (a volume), and the data server runs as a Compose sidecar beside the CMS. The deployment repository does not wire this sidecar yet; the block below is what it needs:

```yaml
modelviewer:
    image: node:22-alpine
    command: npx --yes --package @roboto_/wotlk-viewer-server@1.1.2 wotlk-viewer-server
    environment:
        WOW_CLIENT_DIR: /data
        PORT: "8090"
    volumes:
        - wow-client-data:/data:ro
    restart: unless-stopped
```

Caddy then exposes it under the CMS hostname:

```caddyfile
handle_path /modelviewer/* {
    reverse_proxy modelviewer:8090
}
```

The provided `docker/caddy/Caddyfile.prod` compresses `application/octet-stream` as well as text, fonts and JSON, so the model data files are sent compressed. Add `header Content-Type application/octet-stream*` to the `encode` matcher in a custom Caddyfile.

Set `ARMORY_MODEL_BASE=https://<cms-host>/modelviewer`; the content security policy reads the same value, so no CSP edit is needed.

Protecting the data: the armory sign-in gate covers the HTML pages only. A plain `/modelviewer` proxy serves the extracted models to anyone who requests them, signed in or not. If the data must match the page gate, put it behind the same check - for example an app route that validates the session and streams from the sidecar, or an authentication proxy in front of that path - rather than proxying it directly.

The extracted data is Blizzard's copyrighted art. Never commit it to the repository, and keep it off accounts the realm or website depend on. Serving it from the CMS hostname is redistribution, so keep the armory pages behind sign-in (`armory.visibility`) unless you accept that exposure, and prefer a separate hostname for the data server so it never shares the CMS origin and cookies.

## Local development database

The armory reads `item_template` from the world database. The development MariaDB already grants `wow_cms_dev` access to `acore_world_test` (`docker/db/init/01-create-test-databases.sql`), so set `DB_ACORE_WORLD_NAME=acore_world_test` and import that table from a world dump - no world data ships with the repository:

```powershell
docker exec -i nadeshiko-cms-db-1 mariadb -uwow_cms_dev -pdev-only-change-me acore_world_test < item_template.sql
```

Without world data the armory still renders, but item icons and tooltips are empty.

## DBC exports

`api/resources/armory/dbc` holds only the DBC tables the armory reads, exported from the client as CSV by `frontend/wotlk-armory/scripts/export-dbc.mjs` (step 2a). The folder is gitignored: the data is Blizzard's and never ships with the repository.

`Spell_armory.csv` is the Spell table trimmed to the ten columns the armory uses (id, name, description, icon and the first three effect values and die sides), so a talent page never streams the full 234-column table. Column indices in the exporter were verified against the build 12340 binaries by matching every exported value row by row against a reference export.
