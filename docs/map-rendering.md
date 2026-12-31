# World map rendering

The `/map` page draws generated WebP tile pyramids for Azeroth, Northrend and Outland. The renderer reads World of Warcraft 3.3.5a client data that an operator prepares from their own client; the generated tiles are Blizzard art and belong outside Git for your own deployment.

## What the renderer builds

| Map | Output folder | Native level | Canvas |
| --- | --- | --- | --- |
| Azeroth | `public/assets/img/maps/azeroth-hd_files` | 17 | 73,776 x 55,905 |
| Northrend | `public/assets/img/maps/northrend-hd_files` | 16 | 37,031 x 28,061 |
| Outland | `public/assets/img/maps/outland-hd_files` | 16 | 36,052 x 27,319 |

Each level stores 512 x 512 WebP tiles named `<column>_<row>.webp`. Lower levels are mipmaps built from the native level. The renderer draws:

- ADT terrain, textures and water palettes with the weathered blue-grey grade.
- WMO structures, interiors, roads, caves and underground geometry, with terrain depth culling disabled so terrain cannot hide them.
- The Northrend and Azeroth ocean backdrop: a navy gradient, ripple texture, breaking-wave foam and a soft coast edge.
- Outland on a plain black backdrop with a black map border and no padding detection.
- Green fel water in Shadowmoon Valley, with a ripple texture over the liquid surface.

The ocean and water settings live at the top of `scripts/map-render/gen_map.py` and in the palette tables in `scripts/map-render/adtmapper.py`.

## Requirements

- The extracted 3.3.5a client tree from [Armory 3D viewer](armory-3d.md) step 1, containing `World/Maps`.
- Python 3.11 or newer with Pillow, NumPy and SciPy (SciPy is only needed for the Azeroth and Northrend ocean halo step).
- .NET 8 SDK to build `scripts/map-render/cs/wmo_render.csproj`.
- Node.js 22 or newer only if you still need to extract the client tree.

## One-command setup

`scripts/setup-client-data.ps1` runs the armory export and the map renderer from one command and builds the fallback image for each rendered map:

```powershell
.\scripts\setup-client-data.ps1 -Client "C:\World of Warcraft"
```

Use `-Maps az,northrend` to render a subset of maps, `-SkipMaps` for armory data only and `-SkipArmory` for maps only. The manual steps below remain for individual control of each stage.

## Set up the renderer

Extract the client once, then build the C# rasteriser in Release mode:

```powershell
$env:WOW_CLIENT_DIR = "$env:TEMP\wow-client"
$env:WOW_MAP_WORK = "$env:TEMP\wow-map-work"
dotnet build scripts/map-render/cs/wmo_render.csproj -c Release
```

`WOW_CLIENT_DIR` points at the extracted client. `WOW_MAP_WORK` holds intermediate placements, decoded textures, halo masks and the WMO renderer working files; keep it outside the repository. Both default to the system temporary folder under `wow-client` and `wow-map-work`. The commands and the default `WMO_RENDER_EXE` path target PowerShell; on other systems set `WMO_RENDER_EXE` to the built `wmo_render` binary. The one-command setup wrapper `scripts/setup-client-data.ps1` requires Windows PowerShell.

Decode every WMO texture referenced by the placement tables once:

```powershell
python scripts/map-render/wmo_prep.py placements
python scripts/map-render/wmo_prep.py textures
```

The placements pass writes `placements.tsv` for Outland, Northrend and Azeroth. The textures pass writes `textures.tsv` plus raw RGBA files under `tex/`. A missing texture is skipped, so keep the `World`, `Textures` and `Item` client folders in the extracted tree.

## Render a map

Run the generator with the map id, output folder, worker count, band rows, band selection and target maximum level:

```powershell
python scripts/map-render/gen_map.py az "$env:TEMP\wow-map-work\pyramids\az" 12 8 " " 17
python scripts/map-render/gen_map.py northrend "$env:TEMP\wow-map-work\pyramids\northrend" 12 8 " " 16
python scripts/map-render/gen_map.py outland "$env:TEMP\wow-map-work\pyramids\outland" 12 8 " " 16
```

The fifth argument is the band selector. A single space means all bands. To resume an interrupted run, pass a comma-separated list of band numbers based on the band size, for example `"0,1,2"` renders the first three groups of eight tile rows. The generator skips a band whose level tiles already exist. Lower levels are built only after every native-level tile exists; an incomplete run prints the missing tile count, exits with a non-zero status without mipmaps, and requires you to rerun the missing bands.

Render one map at a time and expect tens of minutes on a full run. A test band checks a slice of the pipeline and exits with status 1 until the remaining bands are rendered:

```powershell
python scripts/map-render/gen_map.py az "$env:TEMP\map-script-test" 8 8 8 17
```

Then copy or mount the generated `az`, `northrend` and `outland` pyramids to `public/assets/img/maps/azeroth-hd_files`, `northrend-hd_files` and `outland-hd_files`.

## Rebuild the no-WebGL fallbacks

The templates fall back to a static 966 x 732 WebP image when WebGL2 is unavailable. Build all three from level 11 of the installed pyramids:

```powershell
python scripts/map-render/build-fallbacks.py
```

Pass map names to build only the installed pyramids, for example `azeroth` or `outland`:

```powershell
python scripts/map-render/build-fallbacks.py public/assets/img/maps azeroth
```

This writes `azeroth.webp`, `northrend.webp` and `outland.webp` beside the tile folders. Point the script at another map folder by passing it as the first argument.

## Deploy generated tiles

Keep generated tiles out of Git. On a production host, render on a machine with the client and .NET 8, then copy the three pyramid folders to the deployment's persistent map asset path, or mount them read-only over `public/assets/img/maps/*-hd_files`. The repository does not ship map art, so render the pyramids from your own client and do not redistribute another operator's client tiles.

## Environment variables

| Variable | Purpose |
| --- | --- |
| `WOW_CLIENT_DIR` | Extracted 3.3.5a client tree. |
| `WOW_MAP_WORK` | Working directory for placements, textures, halo cache and renderer output. |
| `WMO_RENDER_EXE` | Path to the compiled `wmo_render` binary; defaults to `scripts/map-render/cs/bin/Release/net8.0/wmo_render.exe`. |
| `NOWMO` | Set to any value to skip the C# structure pass for a terrain-only test render. |
