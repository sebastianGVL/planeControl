<?php

namespace App\Http\Controllers\Ui;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class DashboardController extends Controller
{
    public function show(): View
    {
        $stats = [
            'groups'              => DB::table('groups')->count(),
            'chargers'            => DB::table('chargers')->count(),
            'active_rules'        => DB::table('rules')->whereNull('superseded_at')->count(),
            'outbox_pending'      => DB::table('outbox_events')->whereNull('processed_at')->count(),
            'queue_depth'         => DB::table('charger_work_queue')->count(),
            'queue_claimed'       => DB::table('charger_work_queue')->whereNotNull('claimed_at')->count(),
            'queue_dirty'         => DB::table('charger_work_queue')->where('dirty', true)->count(),
            'scheduled_pending'   => DB::table('scheduled_reconciles')->whereNull('fired_at')->count(),
            'scheduled_next_at'   => DB::table('scheduled_reconciles')->whereNull('fired_at')->orderBy('fire_at')->value('fire_at'),
            'audit_recent'        => DB::table('audit_events')->orderByDesc('id')->limit(10)->get(),
        ];

        $groups = DB::table('groups')
            ->orderBy('name')
            ->limit(50)
            ->get();

        return view('dashboard', compact('stats', 'groups'));
    }
}
