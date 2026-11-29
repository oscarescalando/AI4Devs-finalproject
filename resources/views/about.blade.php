<x-layouts.public :title="__('ui.public.about_title')">
    <div class="mx-auto max-w-3xl px-4 py-16">
        <h1 class="text-3xl font-semibold tracking-tight">{{ __('ui.public.about_title') }}</h1>
        <p class="mt-3 text-lg text-muted">{{ __('ui.public.about_summary') }}</p>

        <p class="mt-8 leading-relaxed">{{ __('ui.public.about_body') }}</p>

        <ul class="mt-6 space-y-3">
            <li class="flex gap-3">
                <i data-lucide="timer" class="mt-0.5 size-5 flex-none" aria-hidden="true"></i>
                <span>{{ __('ui.public.about_point_timing') }}</span>
            </li>
            <li class="flex gap-3">
                <i data-lucide="wifi-off" class="mt-0.5 size-5 flex-none" aria-hidden="true"></i>
                <span>{{ __('ui.public.about_point_offline') }}</span>
            </li>
            <li class="flex gap-3">
                <i data-lucide="radio" class="mt-0.5 size-5 flex-none" aria-hidden="true"></i>
                <span>{{ __('ui.public.about_point_realtime') }}</span>
            </li>
            <li class="flex gap-3">
                <i data-lucide="shield-check" class="mt-0.5 size-5 flex-none" aria-hidden="true"></i>
                <span>{{ __('ui.public.about_point_privacy') }}</span>
            </li>
        </ul>

        <a href="{{ url('/') }}" class="btn btn-secondary mt-10 no-underline">
            <i data-lucide="arrow-left"></i>
            <span>{{ __('ui.public.about_back') }}</span>
        </a>
    </div>
</x-layouts.public>
