@php
    $isWaiting = $isTask && $isUnread;
    $isDone = $isTask && ! $isUnread;
    $color = $isDone ? 'gray' : $notice->color();
@endphp

{{-- One outlet request in the bell, told like the app does: status, outlet, then what is asked. --}}
<div
    x-data="notificationComponent({ notification: @js(['id' => $getId(), 'duration' => 'persistent']) })"
    x-transition:leave-start="fi-transition-leave-start"
    x-transition:leave-end="fi-transition-leave-end"
    x-on:close-notification.window="if ($event.detail.id == @js($getId())) close()"
    class="fi-no-notification fi-inline relative px-6 hover:bg-gray-50 dark:hover:bg-white/5"
>
    <span
        aria-hidden="true"
        @class([
            'flex size-8 shrink-0 items-center justify-center rounded-lg',
            match ($color) {
                'warning' => 'bg-warning-50 text-warning-700 dark:bg-warning-400/10 dark:text-warning-400',
                'danger' => 'bg-danger-50 text-danger-600 dark:bg-danger-400/10 dark:text-danger-400',
                'success' => 'bg-success-50 text-success-600 dark:bg-success-400/10 dark:text-success-400',
                default => 'bg-gray-100 text-gray-600 dark:bg-white/5 dark:text-gray-400',
            },
        ])
    >
        <x-filament::icon :icon="$notice->icon()" class="size-5" />
    </span>

    <div class="min-w-0 flex-1 text-sm">
        <div class="flex items-baseline justify-between gap-3 text-xs">
            <span
                @class([
                    'font-semibold',
                    match ($color) {
                        'warning' => 'text-warning-700 dark:text-warning-400',
                        'danger' => 'text-danger-600 dark:text-danger-400',
                        'success' => 'text-success-700 dark:text-success-400',
                        default => 'text-gray-500 dark:text-gray-400',
                    },
                ])
            >{{ $isDone ? 'Selesai' : $notice->label() }}</span>
            <time class="shrink-0 text-gray-500 dark:text-gray-400">{{ $getDate() }}</time>
        </div>

        <a
            href="{{ $url }}"
            @if (! $isTask && $isUnread) x-on:click="markAsRead()" @endif
            @class([
                'mt-0.5 block break-words outline-none after:absolute after:inset-0 focus-visible:after:ring-2 focus-visible:after:ring-primary-600 focus-visible:after:ring-inset',
                'font-semibold text-gray-950 dark:text-white' => $isUnread,
                'font-medium text-gray-700 dark:text-gray-300' => ! $isUnread,
            ])
        >{{ $getTitle() }}</a>

        <p class="mt-0.5 break-words text-gray-500 dark:text-gray-400">{{ $getBody() }}</p>
    </div>

    @if (! $isWaiting)
        <button
            type="button"
            x-on:click="close"
            aria-label="{{ __('filament-notifications::notification.actions.close.label') }}"
            title="{{ __('filament-notifications::notification.actions.close.label') }}"
            class="fi-icon-btn fi-no-notification-close-btn relative z-10"
        >
            <x-filament::icon icon="heroicon-m-x-mark" />
        </button>
    @endif
</div>
