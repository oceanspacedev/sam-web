{{--
    Compile-time shim, renders nothing.

    The mekaya theme's layout (kungfufafa/mekaya-theme @ 8219256) keeps a
    Filament 3 fallback, `<x-filament-panels::sidebar />`, behind
    `method_exists(filament(), 'getSidebarLivewireComponent')`. On Filament 4
    that branch never runs, but `php artisan view:cache` (part of
    `php artisan optimize`) still compiles it, and Filament 4 has no such
    component, so the deploy fails.

    Delete this file once the theme is updated past that commit: upstream main
    has dropped the fallback.
--}}
