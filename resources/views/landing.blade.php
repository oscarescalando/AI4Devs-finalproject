<x-layouts.public :title="__('ui.public.landing_title')">
    <div class="mx-auto max-w-3xl px-4 py-16">
        <h1 class="text-3xl font-semibold tracking-tight">TDChronos <span class="text-muted">2.0</span></h1>
        <p class="mt-2 text-subtle">{{ __('ui.public.landing_intro') }}</p>

        <ul class="mt-8 space-y-3">
            @forelse ($events as $event)
                <li>
                    <a href="/e/{{ $event->slug }}"
                       class="flex items-center justify-between rounded-2xl border border-[var(--tc-border)] px-5 py-4 no-underline transition hover:border-success-500/60 hover:bg-[var(--tc-bg-muted)]">
                        <span>
                            <span class="font-medium">{{ $event->name }}</span>
                            <span class="ms-2 text-sm text-muted">{{ \App\Support\FormatDate::date($event->date) }}</span>
                        </span>
                        <span class="inline-flex items-center gap-1 text-sm font-medium text-success-400">
                            <span class="size-2 animate-pulse rounded-full bg-success-400"></span>
                            {{ $event->status === 'official' ? __('ui.public.status_results') : __('ui.public.status_live') }} →
                        </span>
                    </a>
                </li>
            @empty
                <li class="rounded-2xl border border-dashed border-[var(--tc-border)] px-5 py-8 text-center text-muted">
                    {{ __('ui.public.landing_empty_prefix') }} <code class="text-subtle">php artisan migrate:fresh --seed</code> {{ __('ui.public.landing_empty_suffix') }}
                </li>
            @endforelse
        </ul>
    </div>
</x-layouts.public>
