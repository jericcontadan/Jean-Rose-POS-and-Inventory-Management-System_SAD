{{--
    Friendly 500 page (something went wrong on the server; the real error is written to storage/logs for us).
    Same pink look as the 403 page. On purpose it does NOT ask who is logged in or read the database:
    if the database is the problem, this page must still show. The button opens "/", which sends a logged-in user
    to their home page and everyone else to Log in.
--}}
@extends('layouts.guest')

@section('title', 'Something went wrong')

@section('content')
<div class="jr-reset jr-error-page">
    <div class="jr-reset-brand" aria-label="Jean Rose Beauty Products Trading">
        <span class="jr-reset-brand-name">Jean Rose</span>
        <span class="jr-reset-brand-tag">BEAUTY PRODUCTS TRADING</span>
    </div>

    <main class="jr-login-card jr-error-card">
        <div class="jr-error-icon" aria-hidden="true">
            <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                 stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l10 18H2z"></path><path d="M12 10v4M12 18h.01"></path></svg>
        </div>
        <div>
            <h1 class="jr-login-title">Something went wrong</h1>
            <p class="jr-login-lead">Sorry, the system could not finish this. Please try again in a moment. If it keeps happening, tell the owner.</p>
        </div>
        <a href="{{ url('/') }}" class="btn btn-primary jr-login-btn d-flex align-items-center justify-content-center">Go to home page</a>
        <p class="jr-reset-note">Error 500 · Server error</p>
    </main>
</div>
@endsection
