# Generated armory data

Nothing here ships with the repository. The armory reads World of Warcraft client data that an operator generates from their own 3.3.5a client:

- `armory/dbc`: the DBC table exports, written by `frontend/wotlk-armory/scripts/export-dbc.mjs`.

Run `scripts/setup-armory-data.ps1 -Client "<client folder>"` once to generate everything (it also converts the armory icons into `public/assets/armory/icons` and the class and race icons into `public/assets/img/wow/class` and `race`). All four output folders are gitignored. See `docs/armory-3d.md` for the full guide, including the production sidecar and where to mount the data.
