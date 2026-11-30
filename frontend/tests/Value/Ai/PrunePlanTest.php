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

    public function testBlocksWhenOneTypeWouldBeWipedEvenUnderTheGlobalLimit(): void
    {
        $existing = $this->existing(20);
        $types = [];
        foreach (array_keys($existing) as $i => $id) {
            $types[$id] = $i < 5 ? 'image' : 'webpage';
        }
        // All 5 images vanish (e.g. upload listing lost permission): 25 % of all, 100 % of images
        $seen = array_fill_keys(array_slice(array_values($existing), 5), true);

        $plan = PrunePlan::create($existing, $seen, types: $types);

        self::assertTrue($plan->blocked);
        self::assertStringContainsString('"image"', (string) $plan->blockReason);
    }

    public function testSmallPerTypeLossIsAllowed(): void
    {
        $existing = $this->existing(20);
        $types = array_fill_keys(array_keys($existing), 'webpage');
        $seen = array_fill_keys(array_slice(array_values($existing), 2), true);

        self::assertFalse(PrunePlan::create($existing, $seen, types: $types)->blocked);
    }

    public function testExpiredFaqAnswersDoNotTripThePerTypeGuard(): void
    {
        // 20 web pages + 6 FAQ answers; 4 FAQ expire on the same day (67 % of FAQ, 15 % of all)
        $existing = $this->existing(26);
        $types = [];
        foreach (array_keys($existing) as $i => $id) {
            $types[$id] = $i < 6 ? 'faq' : 'webpage';
        }
        $seen = array_fill_keys(array_slice(array_values($existing), 4), true);

        $plan = PrunePlan::create($existing, $seen, types: $types);

        self::assertFalse($plan->blocked);
        self::assertCount(4, $plan->toDelete);
    }

    public function testScopedPruneAlwaysAllowsAFewDeletions(): void
    {
        // The only FAQ answer was unpublished: 1 of 1 = 100 %, still fine
        $plan = PrunePlan::createScoped($this->existing(1), [], guarded: false);
        self::assertFalse($plan->blocked);
        self::assertCount(1, $plan->toDelete);

        // 5 expired notices out of 6 - within the free deletions even for a guarded type
        self::assertFalse(PrunePlan::createScoped($this->existing(6), $this->seen(6, 6))->blocked);
    }

    public function testScopedPruneBlocksMassDeletionOfAGuardedType(): void
    {
        // Strapi answered with an empty / truncated listing for a type with 100 documents
        self::assertTrue(PrunePlan::createScoped($this->existing(100), [])->blocked);
        self::assertTrue(PrunePlan::createScoped($this->existing(100), $this->seen(1, 60))->blocked);
        self::assertFalse(PrunePlan::createScoped($this->existing(100), $this->seen(1, 75))->blocked);

        // The FAQ is curated and exempt: unpublishing many answers at once goes through
        self::assertFalse(PrunePlan::createScoped($this->existing(10), [], guarded: false)->blocked);
    }
}
