<?php

namespace App\Http\Controllers\Ui;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class AuditController extends Controller
{
    public function index(): View
    {
        $events = DB::table('audit_events')
            ->orderByDesc('id')
            ->limit(200)
            ->get();
        return view('audit', compact('events'));
    }
}
