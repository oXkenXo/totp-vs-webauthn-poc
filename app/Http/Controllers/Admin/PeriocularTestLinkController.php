<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\PeriocularTestSession;
use Illuminate\Http\RedirectResponse;

/** Gives an admin a link that turns a tester's browser into a test session. */
class PeriocularTestLinkController extends Controller
{
    public function store(PeriocularTestSession $testSession): RedirectResponse
    {
        return redirect()->route('admin.periocular.index')->withFragment('link-uji')->with('test_link', $testSession->link());
    }
}
