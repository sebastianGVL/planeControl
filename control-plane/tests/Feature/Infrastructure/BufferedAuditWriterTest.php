<?php

namespace Tests\Feature\Infrastructure;

use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\State\AuditEvent;
use App\Infrastructure\Audit\BufferedAuditWriter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class BufferedAuditWriterTest extends TestCase
{
    use RefreshDatabase;

    private function event(string $type = 'apply_attempted'): AuditEvent
    {
        return new AuditEvent(
            type: $type,
            chargerId: ChargerId::generate(),
            groupId: GroupId::generate(),
            ruleId: RuleId::generate(),
            payload: ['ok' => true],
            occurredAt: CarbonImmutable::now(),
        );
    }

    public function test_record_is_non_blocking_no_db_write(): void
    {
        $writer = new BufferedAuditWriter(maxBuffer: 100);
        $writer->record($this->event());
        $writer->record($this->event());

        $this->assertSame(0, DB::table('audit_events')->count());
    }

    public function test_flush_writes_all_buffered_events_and_drains_buffer(): void
    {
        $writer = new BufferedAuditWriter(maxBuffer: 100);
        $writer->record($this->event());
        $writer->record($this->event());
        $writer->record($this->event());

        $flushed = $writer->flush();

        $this->assertSame(3, $flushed);
        $this->assertSame(3, DB::table('audit_events')->count());

        $secondFlush = $writer->flush();
        $this->assertSame(0, $secondFlush, 'buffer should be empty after first flush');
    }

    public function test_drops_oldest_when_buffer_full(): void
    {
        $writer = new BufferedAuditWriter(maxBuffer: 3);
        for ($i = 0; $i < 5; $i++) {
            $writer->record($this->event("event-$i"));
        }

        $writer->flush();
        $types = DB::table('audit_events')->orderBy('id')->pluck('type')->all();
        $this->assertSame(['event-2', 'event-3', 'event-4'], $types);
    }
}
