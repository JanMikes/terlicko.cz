<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Value\Ai;

use PHPUnit\Framework\TestCase;
use Terlicko\Web\Value\Ai\PrunePlan;

final class PrunePlanTest extends TestCase
{
    public function testDeletesOnlyDocumentsNotSeen(): void
    {
        $plan = PrunePlan::create($this->existing(10), $this->seen(1, 9));

        self::assertFalse($plan->blocked);
        self::assertSame(['id10' => 'https://terlicko.cz/doc/10'], $plan->toDelete);
        self::assertSame(10, $plan->totalDocuments);
    }

    public function testBlocksWhenTooManyWouldBeDeleted(): void
    {
        // 4 of 10 = 40 % > 30 %
        $plan = PrunePlan::create($this->existing(10), $this->seen(1, 6));

        self::assertTrue($plan->blocked);
        self::assertCount(4, $plan->toDelete);
    }

    public function testAllowsExactlyTheLimit(): void
    {
        self::assertFalse(PrunePlan::create($this->existing(10), $this->seen(1, 7))->blocked);
    }

    public function testForceOverridesTheLimit(): void
    {
        self::assertFalse(PrunePlan::create($this->existing(10), $this->seen(1, 2), force: true)->blocked);
    }

    public function testEmptyRunNeverPrunes(): void
    {
        self::assertTrue(PrunePlan::create($this->existing(1), [])->blocked);
    }

    public function testNothingToDelete(): void
    {
        $plan = PrunePlan::create($this->existing(3), $this->seen(1, 3));

        self::assertSame([], $plan->toDelete);
        self::assertFalse($plan->blocked);
    }

    /**
     * @return array<string, string>
     */
    private function existing(int $count): array
    {
        $existing = [];
        for ($i = 1; $i <= $count; $i++) {
            $existing['id' . $i] = 'https://terlicko.cz/doc/' . $i;
        }

        return $existing;
    }

    /**
     * @return array<string, true>
     */
    private function seen(int $from, int $to): array
    {
        $seen = [];
        for ($i = $from; $i <= $to; $i++) {
            $seen['https://terlicko.cz/doc/' . $i] = true;
        }

        return $seen;
    }
}
