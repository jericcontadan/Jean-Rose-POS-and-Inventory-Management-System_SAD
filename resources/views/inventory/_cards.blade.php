{{-- Summary cards: count of batches with that status, and the first one as an example.
     Always the WHOLE inventory (not only the search result). Live search swaps this part too. --}}
<div class="jr-inv-cards jr-live-region" id="invCards" data-live-region>
    @foreach ($summary as $status => $card)
        <section class="jr-inv-card" aria-label="{{ $status }}">
            @include('inventory._pill', ['status' => $status, 'extra' => 'align-self-start'])
            <span class="jr-inv-card-count">{{ $card['count'] }}</span>
            <span class="jr-inv-card-first">{{ $card['first'] }}</span>
        </section>
    @endforeach
</div>
