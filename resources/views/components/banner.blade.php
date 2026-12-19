@php
    $tone = match ($notice->intent) {
        'danger' => 'border-red-200 bg-red-50 text-red-800 dark:border-red-900/50 dark:bg-red-950/30 dark:text-red-200',
        'warning' => 'border-amber-200 bg-amber-50 text-amber-900 dark:border-amber-900/50 dark:bg-amber-950/30 dark:text-amber-200',
        default => 'border-blue-200 bg-blue-50 text-blue-800 dark:border-blue-900/50 dark:bg-blue-950/30 dark:text-blue-200',
    };
    $action = match ($notice->intent) {
        'danger' => 'bg-red-600 hover:bg-red-500',
        'warning' => 'bg-amber-700 hover:bg-amber-800',
        default => 'bg-blue-600 hover:bg-blue-500',
    };
@endphp

<div role="alert" class="flex items-center justify-between gap-4 rounded-xl border px-4 py-3 text-sm {{ $tone }}">
    @if ($notice->merchant !== null)
        <span>{{ __('billing::account.banner.with_merchant', ['merchant' => $notice->merchant, 'message' => __($notice->messageKey)]) }}</span>
    @else
        <span>{{ __($notice->messageKey) }}</span>
    @endif
    @if ($notice->ctaRoute !== null && $notice->ctaKey !== null && Route::has($notice->ctaRoute))
        <a href="{{ route($notice->ctaRoute) }}" class="inline-flex items-center shrink-0 rounded-lg px-3 py-1.5 pointer-coarse:min-h-11 font-medium text-white {{ $action }}">
            {{ __($notice->ctaKey) }}
        </a>
    @endif
</div>
