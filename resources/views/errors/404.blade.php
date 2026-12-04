{{--
    Friendly 404 page (Laravel shows it for every "Not Found": a mistyped address, or a sale / product that no longer exists).
    Same pink look as the 403 page. The button goes to the user's home page (Dashboard for the owner, POS for the cashier),
    or to Log in when nobody is logged in.
--}}
@extends('layouts.guest')

@section('title', 'Page not found')

@php
    $user = auth()->user();
    $homeUrl = $user ? route($user->homeRoute()) : route('login');
    $homeText = $user ? ($user->homeRoute() === 'dashboard' ? 'Go to Dashboard' : 'Go to POS') : 'Go to Log in';
@endphp

@section('content')
<div class="jr-reset jr-error-page">
    <div class="jr-reset-brand" aria-label="Jean Rose Beauty Products Trading">
        <span class="jr-reset-brand-name">Jean Rose</span>
        <span class="jr-reset-brand-tag">BEAUTY PRODUCTS TRADING</span>
    </div>

    <main class="jr-login-card jr-error-card">
        <div class="jr-error-icon" aria-hidden="true">
            <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                 stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"></circle><path d="M21 21l-4.3-4.3"></path></svg>
        </div>
        <div>
            <h1 class="jr-login-title">Page not found</h1>
            <p class="jr-login-lead">This page does not exist or was removed. Please check the address, or go back to your home page.</p>
        </div>
        <a href="{{ $homeUrl }}" class="btn btn-primary jr-login-btn d-flex align-items-center justify-content-center">{{ $homeText }}</a>
        <p class="jr-reset-note">Error 404 · Page not found</p>
    </main>
</div>
@endsection
