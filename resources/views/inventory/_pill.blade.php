{{-- One status pill. Needs $status (inventory.stock_status as stored); optional $extra (more CSS classes).
     OKAY is shown as OK, like the mockup. An unknown status is shown like OKAY. --}}
@php
    $pills = [
        'EXPIRED' => ['class' => 'jr-badge-expired', 'label' => 'EXPIRED'],
        'OUT OF STOCK' => ['class' => 'jr-badge-out', 'label' => 'OUT OF STOCK'],
        'NEAR EXPIRY' => ['class' => 'jr-badge-near', 'label' => 'NEAR EXPIRY'],
        'LOW STOCK' => ['class' => 'jr-badge-low', 'label' => 'LOW STOCK'],
        'OKAY' => ['class' => 'jr-badge-ok', 'label' => 'OK'],
    ];
    $pill = $pills[$status] ?? $pills['OKAY'];
@endphp
<span class="{{ $pill['class'] }} {{ $extra ?? '' }}">{{ $pill['label'] }}</span>
