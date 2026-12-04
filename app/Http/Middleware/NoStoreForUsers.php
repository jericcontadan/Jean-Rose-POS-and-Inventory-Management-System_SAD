<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

// Pages for a logged-in user must never be kept by the browser.
// Without this, after Log out the Back button can show an old owner page (Sales Records, Inventory) from the cache.
// "no-store" tells the browser not to save the page at all, so Back asks the server again,
// and the server sends a logged-out user to the login page.
class NoStoreForUsers
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Checked AFTER the page was made: the logout request itself ends logged out, but the pages
        // the user saw before were all sent with this header.
        if (Auth::check()) {
            $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private');
            $response->headers->set('Pragma', 'no-cache'); // very old browsers
            $response->headers->set('Expires', '0');
        }

        return $response;
    }
}
