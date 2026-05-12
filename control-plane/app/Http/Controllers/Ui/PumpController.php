<?php

namespace App\Http\Controllers\Ui;

use App\Http\Controllers\Controller;
use App\Infrastructure\Audit\BufferedAuditWriter;
use App\Infrastructure\Outbox\OutboxPoller;
use App\Infrastructure\Reconciler\ReconcilerWorker;
use App\Infrastructure\Scheduler\SchedulerSweeper;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Artisan;

final class PumpController extends Controller
{
    public function pump(
        string $which,
        OutboxPoller $outbox,
        SchedulerSweeper $scheduler,
        ReconcilerWorker $reconciler,
        BufferedAuditWriter $audit,
    ): RedirectResponse {
        $msg = match ($which) {
            'outbox'        => 'outbox ticked: ' . $outbox->tick() . ' rows',
            'scheduler'     => 'scheduler ticked: ' . $scheduler->tick() . ' rows',
            'reconciler'    => 'reconciler ticked: ' . $reconciler->tick() . ' chargers',
            'audit'         => 'audit flushed: ' . $audit->flush() . ' rows',
            'all'           => $this->pumpAll($outbox, $scheduler, $reconciler, $audit),
            'boot-converge' => $this->bootConverge(),
        };

        return back()->with('success', $msg);
    }

    private function pumpAll(
        OutboxPoller $outbox,
        SchedulerSweeper $scheduler,
        ReconcilerWorker $reconciler,
        BufferedAuditWriter $audit,
    ): string {
        $s = $scheduler->tick();
        $o = $outbox->tick();
        $r = $reconciler->tick();
        $a = $audit->flush();
        return "pumped all: scheduler=$s outbox=$o reconciler=$r audit_flushed=$a";
    }

    private function bootConverge(): string
    {
        $exit = Artisan::call('boot:converge');
        return 'boot:converge exit ' . $exit . ' — ' . trim(Artisan::output());
    }
}
