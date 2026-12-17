{{--
    Compile-time shim, renders nothing.

    Same cause as sidebar.blade.php next to this file: the mekaya theme's
    layout keeps a Filament 3 fallback, `<x-filament-panels::topbar />`,
    that never runs on Filament 4 but still has to compile for
    `php artisan view:cache`.

    Delete this file once the theme is updated past 8219256.
--}}
