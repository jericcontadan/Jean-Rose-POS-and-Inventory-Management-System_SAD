{{--
    "Refunded" with its breakdown, the same text everywhere (Dashboard, Sales Records cards, End-of-day summary):
    "items ₱1,030.00 · cancelled ₱192.00". Needs $refund from SaleService::refundsBetween().
    All money given back on these days (by the day of the VOID): voided items + cancelled (whole voided) sales.
--}}
<span class="jr-refund-breakdown">items ₱{{ number_format($refund['items'], 2) }} · cancelled ₱{{ number_format($refund['cancelled'], 2) }}</span>
