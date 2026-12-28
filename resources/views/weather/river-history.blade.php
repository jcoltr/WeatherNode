@extends('weather.layout')
@section('title', __('River history'))
@push('head_scripts')
    @vite('resources/js/pages/river-charts.js')
@endpush
@section('content')
<div class="max-w-7xl mx-auto space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-bold">{{ __('River history') }}</h1>
        <a href="{{ route('water.rivers', ['units' => $units]) }}" class="text-data-blue-400 underline">{{ __('Current river levels') }}</a>
    </div>
    <p class="text-ui-muted">{{ __('Stored observations, retained independently of the provider cache. Choose up to 366 days per request.') }}</p>
    @if($errors->any())
        <div role="alert" class="text-data-orange-400">{{ $errors->first() }}</div>
    @endif
    <form method="GET" class="bg-weather-card p-5 rounded-2xl flex flex-wrap items-end gap-4">
        <label class="text-sm">{{ __('Gauge') }}
            <select name="gauge" class="block bg-ui-deep text-ui-fg border-ui-line/20 rounded-lg">
                @foreach($stations as $id => $station)
                    <option value="{{ $id }}" @selected($id === $selectedGauge)>{{ $station['name'] }} ({{ $id }})</option>
                @endforeach
            </select>
        </label>
        <label class="text-sm">{{ __('From') }}<input type="date" name="from" value="{{ $fromDate }}" required class="block bg-ui-deep text-ui-fg border-ui-line/20 rounded-lg"></label>
        <label class="text-sm">{{ __('To') }}<input type="date" name="to" value="{{ $toDate }}" required class="block bg-ui-deep text-ui-fg border-ui-line/20 rounded-lg"></label>
        <label class="text-sm">{{ __('Units') }}
            <select name="units" class="block bg-ui-deep text-ui-fg border-ui-line/20 rounded-lg">
                <option value="metric" @selected($units === 'metric')>{{ __('Metric') }}</option>
                <option value="imperial" @selected($units === 'imperial')>{{ __('Imperial') }}</option>
            </select>
        </label>
        @if(count($references) > 1)
            <label class="text-sm">{{ __('Level reference') }}
                <select name="reference" class="block bg-ui-deep text-ui-fg border-ui-line/20 rounded-lg">
                    @foreach($references as $value => $label)
                        <option value="{{ $value }}" @selected($reference === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <button type="submit" class="px-4 py-2 rounded-lg bg-ui-accent-strong text-on-accent">{{ __('Show history') }}</button>
        @if($gauge)
            <a href="{{ route('water.rivers.export', ['gauge' => $selectedGauge, 'from' => $fromDate, 'to' => $toDate, 'units' => $units]) }}" class="px-4 py-2 rounded-lg border border-ui-line/20">{{ __('Download CSV') }}</a>
        @endif
    </form>
    <p class="text-xs text-ui-subtle">{{ __('Dates use the station timezone. Charts use the selected level reference; CSV includes every stored reference in the range. Forecasts are not stored as observations.') }}</p>
    @if($chart && $chart['series'])
        <section data-river-chart class="bg-weather-card p-5 rounded-2xl" aria-label="{{ __('River history') }}">
            <h2 class="font-semibold">{{ $gauge->name }}</h2>
            <p class="text-xs text-ui-muted">{{ __('Level reference') }}: {{ $chart['datum'] }} · {{ \App\Models\Setting::timezone() }}</p>
            <div data-river-chart-canvas style="min-height:280px"></div>
            <p data-river-chart-status role="status" class="text-sm text-ui-muted"></p>
            @if($chart['floodThresholds'])
                <p class="text-xs text-ui-muted">{{ __('Flood threshold lines use the latest stored NOAA metadata, not historical threshold changes.') }}</p>
            @endif
            <script type="application/json" class="river-chart-data">@json($chart)</script>
        </section>
    @else
        <p class="text-ui-muted">{{ __('No stored observations in this range. Polling imports the recent observations the provider makes available.') }}</p>
    @endif
</div>
@endsection
