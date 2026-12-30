# Assets provenance

This folder holds the engine stylesheets, fonts and images served under `/assets/`.

## Files

- `css/tokens.css`: neutral design tokens for colour, spacing, radius and type. Deployments can override values without renaming tokens.
- `css/ui.css`, `css/base.css`, `css/cms.css`, `css/auth.css`, `css/home.css`: component, base, page, authentication and home styles.
- `fonts/`: Inter, Cinzel, Cinzel Decorative and Crimson Pro[^fonts].
- `img/`: generated player icons and optional operator art. See `img/wow/README.md` for provenance.

All styles are original engine work under the project licence. Fonts and images keep their own licences; see `NOTICE` and the folder README files.

## Adding assets

> [!IMPORTANT]
> Keep new stylesheets using the design tokens rather than hard-coded values. Record any third-party asset and its licence in `NOTICE` before adding it.

[^fonts]: All bundled fonts are under the SIL Open Font License 1.1. See `fonts/LICENSES.md`.
