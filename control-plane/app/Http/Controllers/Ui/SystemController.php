<?php

namespace App\Http\Controllers\Ui;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class SystemController extends Controller
{
    public function index(): View
    {
        $outbox = DB::table('outbox_events')->orderByDesc('id')->limit(50)->get();
        $queue = DB::table('charger_work_queue')->orderByDesc('enqueued_at')->limit(50)->get();
        $scheduled = DB::table('scheduled_reconciles')->orderBy('fire_at')->limit(50)->get();
        $shards = DB::table('shard_leases')->orderBy('shard_id')->get();

        return view('system', compact('outbox', 'queue', 'scheduled', 'shards'));
    }
}
