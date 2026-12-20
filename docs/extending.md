# Extending

The engine can be extended without forking. Two overlays are available, both controlled by environment variables and empty by default:

- `THEME_DIR` replaces templates.
- `MODULES_DIR` adds PHP behaviour through hooks.

Both are read at boot, so restart the app after changing them.

## Themes

`THEME_DIR` is a directory of Twig templates. Twig checks it before the bundled `templates/` directory, matching relative paths. A theme only needs the files it changes:

```text
themes/example/
  layout/base.twig
  home.twig
  legal/privacy.twig
```

Templates missing from the theme fall back to the bundled versions. Keep the variable contract documented at the top of each bundled template. Put theme CSS and images in the deployment's `public/assets/` directory and link them from the overridden templates.

## Modules

`MODULES_DIR` holds one directory per module, each with a `module.php` file returning an `App\Modules\ModuleInterface` implementation:

```text
modules/
  example/
    module.php
```

```php
<?php

declare(strict_types=1);

use App\Modules\ModuleInterface;
use App\Modules\ModuleRegistry;

return new class implements ModuleInterface {
    public function name(): string
    {
        return 'example';
    }

    public function register(ModuleRegistry $registry): void
    {
        $registry->on('response.ready', static function (mixed $response): mixed {
            return $response;
        });
    }
};
```

The loader reads `module.php` files in directory order and calls `register()` once per request. A module that throws or returns the wrong type is skipped and logged by class name only.

### Hooks

- `on($event, $listener)` registers a filter. The listener receives the current value and a payload array and returns the new value.
- `action($event, $listener)` registers an observer. The return value is ignored.

A throwing listener is isolated: the previous value is kept and other listeners still run.

### Core events

| Event | Kind | Value | Payload |
| --- | --- | --- | --- |
| `request.received` | filter | `ServerRequestInterface` | none |
| `request.routed_soon` | action | none | `request` |
| `response.ready` | filter | `ResponseInterface` | `request` |

`request.received` runs before routing. `response.ready` runs on every response, including error pages.

### Rules

- Keep `register()` cheap; it runs on every request.
- Never trust module input for security checks; core checks still run in handlers.
- Modules run in the same process with application privileges. Only install modules you trust with the database credentials in `api/.env`.
- Log through `error_log` without secrets.

## Testing

Run the local stack with `docker compose up -d`, set the variable in `api/.env`, restart the app and open `http://127.0.0.1:8910/`. Run `vendor/bin/phpunit` in the app container for the engine tests.
