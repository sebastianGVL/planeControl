<?php

namespace Tests\Feature\Application;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleStatus;
use App\Domain\Rule\RuleType;
use App\Infrastructure\Persistence\Eloquent\EloquentRuleRepository;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_partial_unique_index_enforces_source_uniqueness_under_race(): void
    {
        if (!extension_loaded('pcntl')) {
            $this->markTestSkipped('pcntl extension required for concurrency test');
        }

        $group = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $charger = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $group->id->uuid, 'c', 'sn-' . bin2hex(random_bytes(3)), 32, false,
        ));
        DB::table('outbox_events')->truncate();

        // Build two distinct rule objects for the same (group, source).
        $source = 'partner-x';
        $payload = ['target_charger_id' => $charger->id->uuid, 'amperes' => 10];

        $childOne = $this->makeRule($group->id, $source, 800, $payload, amperesValue: 7);
        $childTwo = $this->makeRule($group->id, $source, 800, $payload, amperesValue: 13);

        // Close the test process's DB connections so children open fresh ones.
        DB::disconnect();

        $rendezvous = sys_get_temp_dir() . '/concurrency-test-' . uniqid();
        touch($rendezvous);

        $pids = [];
        foreach ([$childOne, $childTwo] as $rule) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                $this->fail('pcntl_fork failed');
            }
            if ($pid === 0) {
                // CHILD: open fresh DB connection, wait for go-signal, then write.
                $this->waitForGo($rendezvous);
                $resultCode = $this->childAttempt($rule);
                fwrite(fopen($rendezvous . '-' . posix_getpid(), 'w'), (string) $resultCode);
                exit(0);
            }
            $pids[] = $pid;
        }

        // Parent: signal children to race, wait for both.
        usleep(50_000);    // 50ms: let both children block on go-signal
        file_put_contents($rendezvous, 'go');
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }

        // Reconnect and assert final state.
        DB::reconnect();
        $activeCount = DB::table('rules')
            ->where('group_id', $group->id->uuid)
            ->where('source', $source)
            ->whereNull('superseded_at')
            ->count();
        $this->assertSame(1, $activeCount,
            'EXACTLY one active row must survive after concurrent writers (§14 invariant 1)');

        // Also: total rows ≤ 2. Both children may have inserted, but only one is active.
        $totalCount = DB::table('rules')
            ->where('group_id', $group->id->uuid)
            ->where('source', $source)
            ->count();
        $this->assertLessThanOrEqual(2, $totalCount);

        // Cleanup rendezvous artifacts
        @unlink($rendezvous);
        foreach ($pids as $pid) {
            @unlink($rendezvous . '-' . $pid);
        }
    }

    private function makeRule(GroupId $gid, string $source, int $priority, array $payload, int $amperesValue): Rule
    {
        $now = CarbonImmutable::now();
        $payload['amperes'] = $amperesValue;
        return new Rule(
            id: RuleId::generate(),
            groupId: $gid,
            source: $source,
            type: RuleType::FixedCap,
            priority: $priority,
            status: RuleStatus::Active,
            params: $payload,
            effectiveFrom: null, effectiveUntil: null, supersededAt: null,
            supersedeReason: null,
            pausedBy: null, pauseReason: null, pausedUntil: null,
            createdAt: $now, updatedAt: $now,
        );
    }

    private function waitForGo(string $path): void
    {
        // Spin until file contains 'go' (parent flips it)
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            if (file_get_contents($path) === 'go') return;
            usleep(1000);
        }
    }

    /**
     * Runs in a forked child. Returns 0 on supersede success, 1 on
     * ConcurrentRuleWriteException (acceptable: store rejected our duplicate),
     * 2 on any other exception (test failure if observed).
     */
    private function childAttempt(Rule $rule): int
    {
        try {
            DB::reconnect();
            $repo = $this->app->make(EloquentRuleRepository::class);
            $repo->supersedeAndInsert($rule);
            return 0;
        } catch (\App\Domain\Rule\ConcurrentRuleWriteException) {
            return 1;
        } catch (\Throwable $e) {
            fwrite(STDERR, "child error: " . $e->getMessage() . "\n");
            return 2;
        }
    }
}
