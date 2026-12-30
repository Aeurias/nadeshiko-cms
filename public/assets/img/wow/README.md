# Generated player icons

This directory holds only generated files. The repository does not bundle
World of Warcraft art.

- `class/<class_id>.webp` and `race/<race_id>-<gender>.webp`: generated from
  the operator's own game client by the client data setup.
- `art/` and `bg/`: optional operator-owned home page art, supplied with
  `HOME_HERO_IMAGE` and `HOME_INFO_IMAGE` or dropped in here.

The generated class and race folders are gitignored. Never commit
client-derived art to this repository.
