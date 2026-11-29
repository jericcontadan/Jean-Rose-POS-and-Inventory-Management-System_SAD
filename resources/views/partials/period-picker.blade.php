{{--
    Period buttons (docs/04-business-rules.md, "Periods"), used by Sales Records and Reports.
    Today / Yesterday / This week (Monday to today) / This month (1st to today) are links: tapping one reloads the page.
    Custom range opens From / To dates (tap, no hover) with a Show button. GET only: nothing is saved.
    Needs: $period (App\Support\Period), $route (route name of the page).
    Optional: $keep (other query values to keep when the period changes, for example the Sales Records filters).
--}}
@php
    $keep = $keep ?? [];
    $presets = ['today' => 'Today', 'yesterday' => 'Yesterday', 'week' => 'This week', 'month' => 'This month'];
    $customActive = $period->matches('custom');
    $customOpen = $customActive || $errors->hasAny(['from', 'to']);
@endphp
<div class="jr-period">
    <nav class="jr-period-pills" aria-label="Period">
        @foreach ($presets as $key => $text)
            @php($active = $period->matches($key))
            <a href="{{ route($route, ['period' => $key] + $keep) }}"
               class="jr-period-pill {{ $active ? 'active' : '' }}"
               @if ($active) aria-current="true" @endif>{{ $text }}</a>
        @endforeach
        <button type="button" class="jr-period-pill {{ $customActive ? 'active' : '' }}"
                data-bs-toggle="collapse" data-bs-target="#periodCustom"
                aria-controls="periodCustom" aria-expanded="{{ $customOpen ? 'true' : 'false' }}">Custom range</button>
    </nav>

    <div class="collapse {{ $customOpen ? 'show' : '' }}" id="periodCustom">
        <form method="GET" action="{{ route($route) }}" class="jr-period-custom">
            <input type="hidden" name="period" value="custom">
            @foreach ($keep as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endforeach
            <div class="jr-period-field">
                <label for="periodFrom" class="jr-period-label">From</label>
                {{-- max = today: the date picker does not offer future days (the server checks it too). --}}
                <input id="periodFrom" name="from" type="date" required max="{{ now()->format('Y-m-d') }}"
                       class="form-control @error('from') is-invalid @enderror"
                       value="{{ old('from', $period->from->format('Y-m-d')) }}">
            </div>
            <div class="jr-period-field">
                <label for="periodTo" class="jr-period-label">To</label>
                <input id="periodTo" name="to" type="date" required max="{{ now()->format('Y-m-d') }}"
                       class="form-control @error('to') is-invalid @enderror"
                       value="{{ old('to', $period->to->format('Y-m-d')) }}">
            </div>
            <button type="submit" class="btn btn-primary btn-pill">Show</button>
        </form>
    </div>
</div>
