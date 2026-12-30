<?php

namespace App\Http\Controllers;

use App\Models\Membership;
use App\Models\Mess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MessController extends Controller
{
    public function create(Request $request)
    {
        if (! $request->user()->isSystemAdmin()) {
            abort(403, 'Only the Global System Administrator can create messes.');
        }

        return redirect()->route('admin.dashboard');
    }

    public function store(Request $request)
    {
        $user = $request->user();

        if (! $user->isSystemAdmin()) {
            abort(403, 'Only the Global System Administrator can create messes.');
        }

        return redirect()->route('admin.dashboard');
    }
}