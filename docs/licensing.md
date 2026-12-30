# Licensing

This is a plain summary for contributors. It is not legal advice. The binding terms are in [LICENSE](../LICENSE) and [NOTICE](../NOTICE).

## Project licence

Nadeshiko's CMS is licensed under the European Union Public Licence (EUPL) version 1.2. You may use, modify and redistribute it under that licence. Derivative works must stay under the EUPL or a compatible licence listed in the EUPL appendix.

Copyright notices use `Copyright (c) 2026 Nadeshiko` in source files and `Copyright (c) 2026 Nadeshiko (nadeshiko.cc)` in `NOTICE`.

## Contributions

Contributions are accepted under the same licence as the project (EUPL-1.2). By contributing code, templates, documentation or other material, you confirm that you have the right to licence it under these terms.

No separate Contributor Licence Agreement is required. Article 6 of the EUPL covers each contributor's warranty that they own or are licensed to grant the rights in their contribution. Commits do not need a `Signed-off-by:` trailer.

Do not contribute material you cannot licence under the EUPL. Record copied material and its licence in `NOTICE`.

## Fonts and assets

Bundled fonts are licensed under the SIL Open Font License 1.1. See [public/assets/fonts/LICENSES.md](../public/assets/fonts/LICENSES.md) for the font names, sources and terms.

Engine CSS and design tokens are original project work. Do not copy third-party styles into the repository unless their licence allows redistribution and you record them in `NOTICE`.

## World of Warcraft client art

World of Warcraft client data is copyrighted by Blizzard Entertainment and is not covered by the EUPL. The repository does not bundle or redistribute any Blizzard art, icons, maps or DBC exports; operators generate them locally from their own game client at setup time and keep the output out of Git.

Class and race icons, armory icons and DBC exports are generated from the operator's own 3.3.5a client into gitignored folders by `scripts/setup-armory-data.ps1`, or by the one-command Windows PowerShell wrapper `scripts/setup-client-data.ps1`. World map tile pyramids are generated with `scripts/map-render/`, also through that wrapper. Never commit extracted client files, generated icons, DBC exports or rendered client map tiles. Each deployment is responsible for generating its own output from the client it is licensed to use.

## Dependencies

Composer dependencies keep their own licences. Before adding a dependency, check that its licence is compatible with EUPL-1.2 and update `NOTICE` if needed.

`api/composer.lock` pins the PHP packages. Recheck licences after dependency updates.

Bundled JavaScript dependencies keep their own licences and are recorded in `NOTICE`, including the armory viewer bundle. The world map renderer has no runtime dependencies beyond browser APIs.

## Deployed licence page

The application serves a licence page at `/licence`. It links to the licence text and explains how to access and reproduce it, as required by EUPL Article 11 for public deployments. Set `SOURCE_REPO_URL` to the source repository address for your deployment.

## Trademarks

The EUPL grants copyright rights only. It does not grant permission to use the project name, logo or trademarks beyond reasonable attribution. Do not suggest endorsement or present another party's name as your own.
