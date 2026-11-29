<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

abstract class Controller
{
    // Live search (public/js/live-search.js): the script asks for the results with the header
    // "X-Requested-With: XMLHttpRequest" ($request->ajax()). Then we send only the parts that change
    // ($live view, no layout). A normal visit (or no JavaScript) gets the full page ($page view).
    // no-store: the browser never keeps the small part, so Back or Refresh always shows the full page.
    protected function pageOrLive(Request $request, string $page, string $live, array $data): Response
    {
        if ($request->ajax()) {
            return response()->view($live, $data)->header('Cache-Control', 'no-store, private');
        }

        return response()->view($page, $data);
    }
}
