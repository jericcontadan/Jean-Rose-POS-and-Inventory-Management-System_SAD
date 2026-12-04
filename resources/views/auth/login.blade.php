{{-- Login screen (mockup: docs/design/01-login.png). Left: logo panel. Right: login card. --}}
@extends('layouts.guest')

@section('title', 'Log in')

@section('content')
<div class="jr-login">
    <section class="jr-login-brand">
        <img src="{{ asset('images/logo.png') }}" class="jr-login-logo"
             alt="Jean Rose Beauty Products Trading. Facebook: Jean Rose Alverio. Phone: 09454920107">
        <div class="jr-login-subtitle">POS and Inventory System</div>
    </section>

    <section class="jr-login-side">
        <form method="POST" action="{{ route('login.store') }}" class="jr-login-card" id="loginForm" novalidate>
            @csrf

            <div>
                <h1 class="jr-login-title">Welcome back</h1>
                <p class="jr-login-lead">Log in to start selling.</p>
            </div>

            {{-- Green message after a successful password reset. --}}
            @if (session('success'))
                <div class="alert alert-success mb-0" role="status">{{ session('success') }}</div>
            @endif

            {{-- Red message when the session expired or the form was old (419, see bootstrap/app.php). --}}
            @if (session('error'))
                <div class="alert alert-danger mb-0" role="alert">{{ session('error') }}</div>
            @endif

            {{-- One error box for all login errors (wrong login, inactive, too many tries, empty fields). --}}
            @if ($errors->any())
                <div class="alert alert-danger mb-0" role="alert">{{ $errors->first() }}</div>
            @endif

            <div>
                <label for="username" class="jr-login-label">Username</label>
                <input id="username" name="username" type="text" value="{{ old('username') }}"
                       class="form-control jr-login-input" placeholder="Enter your username"
                       autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus>
            </div>

            <div>
                <label for="password" class="jr-login-label">Password</label>
                <div class="jr-password">
                    <input id="password" name="password" type="password"
                           class="form-control jr-login-input" placeholder="Enter your password"
                           autocomplete="current-password" required>
                    {{-- Tap to show or hide the password. --}}
                    <button type="button" class="jr-password-toggle" id="togglePassword"
                            aria-label="Show password" aria-pressed="false">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                             stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"></path>
                            <circle cx="12" cy="12" r="3"></circle>
                        </svg>
                    </button>
                </div>
                {{-- Forgot and Reset Password (screen 2). --}}
                <a href="{{ route('password.request') }}" class="jr-login-forgot">Forgot password?</a>
            </div>

            <button type="submit" class="btn btn-primary jr-login-btn">Log in</button>

        </form>
    </section>
</div>
@endsection

@push('scripts')
<script>
    // Show / hide password when the eye button is tapped.
    document.getElementById('togglePassword').addEventListener('click', function () {
        const input = document.getElementById('password');
        const show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        this.setAttribute('aria-pressed', show ? 'true' : 'false');
        this.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    });

    // Keep the form's hidden token fresh. If this page stayed open while another tab logged in or out,
    // its token is old and the first "Log in" would fail. When the tab is opened again we ask the server
    // for the login page and copy its new token into this form. If someone is now logged in, the server
    // sends us to their home page instead, so we go there.
    (function () {
        const tokenInput = document.querySelector('#loginForm input[name="_token"]');
        let busy = false;

        function refreshToken() {
            if (busy || document.visibilityState !== 'visible') return;
            busy = true;

            fetch(@json(route('login')), { credentials: 'same-origin', cache: 'no-store' })
                .then(function (response) {
                    if (response.redirected) {
                        window.location.href = response.url; // logged in in another tab: open the home page
                        return null;
                    }
                    return response.ok ? response.text() : null;
                })
                .then(function (html) {
                    if (!html) return;
                    const page = new DOMParser().parseFromString(html, 'text/html');
                    const fresh = page.querySelector('#loginForm input[name="_token"]');
                    if (fresh) tokenInput.value = fresh.value;
                })
                .catch(function () { /* offline: keep the old token; the server shows a clear message if it fails */ })
                .finally(function () { busy = false; });
        }

        document.addEventListener('visibilitychange', refreshToken);
        window.addEventListener('focus', refreshToken);
    })();
</script>
@endpush
