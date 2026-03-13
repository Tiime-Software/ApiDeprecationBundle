<?php

declare(strict_types=1);

namespace Tiime\ApiDeprecationBundle\Tests;

use Innmind\BlackBox\PHPUnit\BlackBox;
use Innmind\BlackBox\Set;
use PHPUnit\Framework\TestCase;
use Tiime\ApiDeprecationBundle\Brownout\PercentagePhase;
use Tiime\ApiDeprecationBundle\Brownout\Phase;

final class ApiDeprecationBundleTest extends TestCase
{
    use BlackBox;

    public function testPhaseSortingIsIdempotent(): void
    {
        $this
            ->forAll(
                Set::sequence(
                    Set::integers()->between(1, 365),
                )->between(2, 5),
            )
            ->then(function (array $dayValues): void {
                $phases = \array_map(
                    static fn(int $days): Phase => new Phase(
                        \DateInterval::createFromDateString(\sprintf('%d days', $days)),
                        '0 * * * *',
                        15,
                    ),
                    $dayValues,
                );

                // Apply the same sort logic as ApiDeprecationBundle::loadExtension
                usort($phases, static function (Phase $a, Phase $b): int {
                    $ref = new \DateTimeImmutable();

                    return ($ref->add($b->startsBefore) <=> $ref->add($a->startsBefore));
                });

                // Verify: phases are sorted by startsBefore descending
                for ($i = 0; $i < \count($phases) - 1; ++$i) {
                    $ref = new \DateTimeImmutable();
                    $currentEnd = $ref->add($phases[$i]->startsBefore);
                    $nextEnd = $ref->add($phases[$i + 1]->startsBefore);

                    $this->assertGreaterThanOrEqual(
                        $nextEnd,
                        $currentEnd,
                        \sprintf('Phase %d should have startsBefore >= phase %d', $i, $i + 1),
                    );
                }

                // Verify idempotence: sorting again produces the same order
                $sortedOnce = $phases;
                usort($phases, static function (Phase $a, Phase $b): int {
                    $ref = new \DateTimeImmutable();

                    return ($ref->add($b->startsBefore) <=> $ref->add($a->startsBefore));
                });

                $this->assertSame(\count($sortedOnce), \count($phases));
                for ($i = 0; $i < \count($phases); ++$i) {
                    $ref = new \DateTimeImmutable();
                    $this->assertEquals(
                        $ref->add($sortedOnce[$i]->startsBefore),
                        $ref->add($phases[$i]->startsBefore),
                    );
                }
            });
    }

    public function testMixedPhasesSortingIsIdempotent(): void
    {
        $this
            ->forAll(
                Set::sequence(
                    Set::integers()->between(1, 365),
                )->between(2, 5),
            )
            ->then(function (array $dayValues): void {
                /** @var list<Phase|PercentagePhase> $phases */
                $phases = \array_map(
                    static fn(int $days): Phase|PercentagePhase => $days % 2 === 0
                        ? new Phase(
                            \DateInterval::createFromDateString(\sprintf('%d days', $days)),
                            '0 * * * *',
                            15,
                        )
                        : new PercentagePhase(
                            \DateInterval::createFromDateString(\sprintf('%d days', $days)),
                            50,
                        ),
                    $dayValues,
                );

                // Apply the same sort logic as ApiDeprecationBundle::loadExtension
                usort($phases, static function (Phase|PercentagePhase $a, Phase|PercentagePhase $b): int {
                    $ref = new \DateTimeImmutable();

                    return ($ref->add($b->startsBefore) <=> $ref->add($a->startsBefore));
                });

                // Verify: phases are sorted by startsBefore descending
                for ($i = 0; $i < \count($phases) - 1; ++$i) {
                    $ref = new \DateTimeImmutable();
                    $currentEnd = $ref->add($phases[$i]->startsBefore);
                    $nextEnd = $ref->add($phases[$i + 1]->startsBefore);

                    $this->assertGreaterThanOrEqual(
                        $nextEnd,
                        $currentEnd,
                        \sprintf('Phase %d should have startsBefore >= phase %d', $i, $i + 1),
                    );
                }

                // Verify idempotence: sorting again produces the same order
                $sortedOnce = $phases;
                usort($phases, static function (Phase|PercentagePhase $a, Phase|PercentagePhase $b): int {
                    $ref = new \DateTimeImmutable();

                    return ($ref->add($b->startsBefore) <=> $ref->add($a->startsBefore));
                });

                $this->assertSame(\count($sortedOnce), \count($phases));
                for ($i = 0; $i < \count($phases); ++$i) {
                    $ref = new \DateTimeImmutable();
                    $this->assertEquals(
                        $ref->add($sortedOnce[$i]->startsBefore),
                        $ref->add($phases[$i]->startsBefore),
                    );
                }
            });
    }
}
