# Bundled World of Warcraft art

These are placeholder assets for the landing page and character list:

- `class/<class_id>.webp` and `race/<race_id>-<gender>.webp`: class and race icons.
- `art/*.webp`: character art for the home page.
- `bg/*.jpg`: banner backgrounds for the home page.
- `bg/panorama/*.webp`: the home hero and the quiet section backdrops, by Piotr Swigut.

> [!CAUTION]
> They come from the World of Warcraft game client and community Wiki art, so
> they are **not** covered by the EUPL licence that applies to the code in this
> repository. They are included as clearly watermarked placeholders: replace
> them with your own art (or leave them) before running a public realm.

Deployments override them without touching this repository. Set
`HOME_HERO_IMAGE` and `HOME_INFO_IMAGE` to your own image URLs, or override
`templates/home.twig` through `THEME_DIR`.

Icons are WebP because it keeps full transparency at a fraction of the PNG
size[^avif].

[^avif]: AVIF was tried and dropped: the available encoder flattens alpha channels, which ruins transparent art.
