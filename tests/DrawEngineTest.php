<?php

declare(strict_types=1);

namespace TennisDraw\Tests;

use TennisDraw\Draw\BracketTemplate;
use TennisDraw\Draw\CostVector;
use TennisDraw\Draw\DrawConfig;
use TennisDraw\Draw\DrawEngine;
use TennisDraw\Draw\DrawValidator;
use TennisDraw\Draw\Rng;
use TennisDraw\Draw\SolverState;
use TennisDraw\Draw\SwapImprover;

final class DrawEngineTest
{
    public static function run(): void
    {
        TestKit::test('seed template geometry for 128/32 matches official tier slots', [self::class, 'testTemplate128']);
        TestKit::test('seed template geometry for 64/16 and lca round math', [self::class, 'testTemplate64AndLca']);
        TestKit::test('full draw is legal and deterministic for a fixed seed', [self::class, 'testBasicDrawValidAndDeterministic']);
        TestKit::test('byes go exclusively to the top-ranked players', [self::class, 'testByeAllocation']);
        TestKit::test('non-seed bye recipients use bye anchors (B > seedCount)', [self::class, 'testExtraByeAnchors']);
        TestKit::test('qualifier and lucky-loser players stay in separate pools', [self::class, 'testSeparatePools']);
        TestKit::test('strict-r1 produces zero same-country first-round matches when feasible', [self::class, 'testStrictR1Feasible']);
        TestKit::test('infeasible strict-r1 backtracks and relaxes to an optimal soft draw', [self::class, 'testStrictR1InfeasibleRelax']);
        TestKit::test('swap improver removes an avoidable same-country first-round pair', [self::class, 'testSwapImprover']);
        TestKit::test('example JSON request file draws validly', [self::class, 'testExampleFile']);
        TestKit::test('randomised fields across sizes/policies always pass the validator', [self::class, 'testRandomizedProperty']);
        TestKit::test('input validation rejects overfull and oversized-seed requests', [self::class, 'testInputValidation']);
    }

    // ---------------------------------------------------------------------

    public static function testTemplate128(): void
    {
        $t = BracketTemplate::template(128, 32);
        TestKit::assertEquals([1], $t[1]);
        TestKit::assertEquals([128], $t[2]);
        foreach ([3, 4] as $r) {
            TestKit::assertEquals([64, 65], $t[$r], "seed #{$r} half slots");
        }
        $q = [32, 33, 96, 97];
        foreach ([5, 6, 7, 8] as $r) {
            TestKit::assertEquals($q, $t[$r], "seed #{$r} quarter slots");
        }
        $e = [16, 17, 48, 49, 80, 81, 112, 113];
        foreach (range(9, 16) as $r) {
            TestKit::assertEquals($e, $t[$r], "seed #{$r} eighth slots");
        }
        $sixteenth = [8, 9, 24, 25, 40, 41, 56, 57, 72, 73, 88, 89, 104, 105, 120, 121];
        foreach (range(17, 32) as $r) {
            TestKit::assertEquals($sixteenth, $t[$r], "seed #{$r} sixteenth slots");
        }
        // The union of all tier slot sets is exactly the 32 distinct seed slots.
        $union = [1, 128];
        for ($m = 2; $m <= 16; $m *= 2) {
            $union = array_merge($union, BracketTemplate::tierSlots(128, $m));
        }
        TestKit::assertCount(32, array_unique($union));
        foreach ($union as $slot) {
            TestKit::assertTrue($slot >= 1 && $slot <= 128);
        }
        // No two seed slots are first-round partners.
        $seedSlots = array_unique($union);
        foreach ($seedSlots as $s) {
            TestKit::assertTrue(!in_array(BracketTemplate::partner($s), $seedSlots, true), "seed slot {$s} partners another seed slot");
        }
    }

    public static function testTemplate64AndLca(): void
    {
        $t = BracketTemplate::template(64, 16);
        TestKit::assertEquals([1], $t[1]);
        TestKit::assertEquals([64], $t[2]);
        TestKit::assertEquals([32, 33], $t[3]);
        TestKit::assertEquals([16, 17, 48, 49], $t[5]);
        TestKit::assertEquals([8, 9, 24, 25, 40, 41, 56, 57], $t[9]);

        TestKit::assertEquals(1, BracketTemplate::lcaRound(1, 2));
        TestKit::assertEquals(2, BracketTemplate::lcaRound(1, 3));
        TestKit::assertEquals(2, BracketTemplate::lcaRound(2, 3));
        TestKit::assertEquals(3, BracketTemplate::lcaRound(1, 5));
        TestKit::assertEquals(6, BracketTemplate::lcaRound(1, 64));
        TestKit::assertEquals(2, BracketTemplate::partner(1)); // slot 1 pairs with slot 2
        TestKit::assertEquals(1, BracketTemplate::partner(2));
        TestKit::assertEquals(4, BracketTemplate::partner(3));
        TestKit::assertEquals(3, BracketTemplate::partner(4));
    }

    public static function testBasicDrawValidAndDeterministic(): void
    {
        $players = self::basicField();
        $cfg = new DrawConfig(
            bracketSize: 32, seedCount: 8,
            policy: DrawConfig::POLICY_STRICT_R1,
            maxAttempts: 4, nodeBudget: 4000, masterSeed: 123,
            targetEarlyRounds: null,
        );
        $engine = new DrawEngine();
        $r1 = $engine->draw($players, $cfg);
        TestKit::assertEmpty(DrawValidator::errors($r1), implode('; ', DrawValidator::errors($r1)));
        TestKit::assertCount(32, $r1->slotPlayer);

        $r2 = $engine->draw($players, new DrawConfig(
            bracketSize: 32, seedCount: 8,
            policy: DrawConfig::POLICY_STRICT_R1,
            maxAttempts: 4, nodeBudget: 4000, masterSeed: 123,
            targetEarlyRounds: null,
        ));
        TestKit::assertSame(
            json_encode($r1->slotPlayer),
            json_encode($r2->slotPlayer),
            'same master seed must reproduce the exact slot assignment',
        );
        TestKit::assertSame(json_encode($r1->cost), json_encode($r2->cost));

        // A different seed should (over the whole field) almost surely differ;
        // assert the engine still validates and records a different master seed.
        $r3 = $engine->draw($players, new DrawConfig(
            bracketSize: 32, seedCount: 8, maxAttempts: 2, masterSeed: 999, targetEarlyRounds: null,
        ));
        TestKit::assertEmpty(DrawValidator::errors($r3));
        TestKit::assertEquals(999, $r3->masterSeed);
    }

    public static function testByeAllocation(): void
    {
        $players = self::basicField(); // 28 entrants in 32 -> B=4, top4 = FRA ranks 1..4
        $r = (new DrawEngine())->draw($players, new DrawConfig(
            bracketSize: 32, seedCount: 8, maxAttempts: 3, nodeBudget: 4000, masterSeed: 7,
            targetEarlyRounds: null,
        ));
        TestKit::assertEmpty(DrawValidator::errors($r), implode('; ', DrawValidator::errors($r)));
        TestKit::assertCount(4, $r->byePlan['recipientIds']);
        TestKit::assertEquals(['P001', 'P002', 'P003', 'P004'], $r->byePlan['recipientIds']);

        // Seeds 1..4 sit at their template slots; each R1 partner is BYE.
        $slotOf = [];
        foreach ($r->seedPlacements as $s) {
            $slotOf[$s['rank']] = $s['slot'];
        }
        TestKit::assertEquals(1, $slotOf[1]);
        TestKit::assertEquals(32, $slotOf[2]);
        TestKit::assertContains($slotOf[3], [16, 17]);
        TestKit::assertContains($slotOf[4], [16, 17]);
        foreach ([$slotOf[1], $slotOf[2], $slotOf[3], $slotOf[4]] as $seedSlot) {
            $partner = BracketTemplate::partner($seedSlot);
            TestKit::assertEquals(SolverState::BYE, $r->slotPlayer[$partner], "partner of seed slot {$seedSlot} must be BYE");
        }
        $byeSlots = array_keys(array_filter($r->slotPlayer, static fn ($o) => $o === SolverState::BYE));
        TestKit::assertCount(4, $byeSlots);
    }

    public static function testExtraByeAnchors(): void
    {
        // N=16, 10 direct players ranked 1..10 -> B=6; only 4 seeds, so P005/P006
        // are non-seed bye recipients placed via explicit bye anchors.
        $countries = ['USA', 'ESP', 'ITA', 'GER'];
        $players = [];
        for ($i = 1; $i <= 10; $i++) {
            $players[] = [
                'id' => 'P' . $i,
                'name' => "Player {$i}",
                'country' => $countries[($i - 1) % 4],
                'ranking' => $i,
                'entryType' => 'direct',
            ];
        }

        $r = (new DrawEngine())->draw($players, new DrawConfig(
            bracketSize: 16, seedCount: 4, policy: DrawConfig::POLICY_OPTIMIZE,
            maxAttempts: 2, nodeBudget: 3000, masterSeed: 5, targetEarlyRounds: null,
        ));
        TestKit::assertEmpty(DrawValidator::errors($r), implode('; ', DrawValidator::errors($r)));
        TestKit::assertEquals(['P1', 'P2', 'P3', 'P4', 'P5', 'P6'], $r->byePlan['recipientIds']);
        TestKit::assertCount(2, $r->byePlan['anchors']);
        $byeMarkers = array_filter($r->slotPlayer, static fn ($o) => $o === SolverState::BYE);
        TestKit::assertCount(6, $byeMarkers);
        foreach ($r->byePlan['anchors'] as $a) {
            TestKit::assertEquals($a['playerId'], $r->slotPlayer[$a['slot']]);
            TestKit::assertEquals(SolverState::BYE, $r->slotPlayer[$a['byeSlot']]);
            TestKit::assertEquals(BracketTemplate::partner($a['slot']), $a['byeSlot']);
        }
    }

    public static function testSeparatePools(): void
    {
        // N=32: 22 direct + 6 qualifiers + 2 lucky losers = 30 -> B=2.
        $players = [];
        $rank = 1;
        $countries = ['FRA' => 6, 'ESP' => 5, 'USA' => 5, 'ITA' => 3, 'GER' => 3];
        $seq = 0;
        foreach ($countries as $country => $cnt) {
            for ($i = 0; $i < $cnt; $i++) {
                $seq++;
                $players[] = ['id' => 'D' . $seq, 'name' => "D{$seq}", 'country' => $country, 'ranking' => $rank++, 'entryType' => 'direct'];
            }
        }
        for ($i = 1; $i <= 6; $i++) {
            $players[] = ['id' => 'Q' . $i, 'name' => "Q{$i}", 'country' => ['FRA', 'ESP', 'USA', 'JPN', 'CHN', 'KOR'][$i - 1], 'ranking' => 200 + $i, 'entryType' => 'qualifier'];
        }
        for ($i = 1; $i <= 2; $i++) {
            $players[] = ['id' => 'L' . $i, 'name' => "L{$i}", 'country' => 'ARG', 'ranking' => 300 + $i, 'entryType' => 'lucky_loser'];
        }

        $r = (new DrawEngine())->draw($players, new DrawConfig(
            bracketSize: 32, seedCount: 8, maxAttempts: 3, nodeBudget: 4000, masterSeed: 21,
            targetEarlyRounds: null,
        ));
        TestKit::assertEmpty(DrawValidator::errors($r), implode('; ', DrawValidator::errors($r)));

        TestKit::assertCount(6, $r->qualifierDraw['poolSlots']);
        TestKit::assertCount(6, $r->qualifierDraw['assignments']);
        TestKit::assertCount(2, $r->luckyLoserDraw['poolSlots']);
        foreach ($r->qualifierDraw['assignments'] as $slot => $pid) {
            TestKit::assertEquals('qualifier', $r->playersById[$pid]->entryType);
            TestKit::assertEquals($r->slotPlayer[$slot], $pid);
        }
        foreach ($r->luckyLoserDraw['assignments'] as $slot => $pid) {
            TestKit::assertEquals('lucky_loser', $r->playersById[$pid]->entryType);
        }
        // Pools must not overlap seed slots or bye markers.
        $seedSlots = array_map(static fn ($s) => $s['slot'], $r->seedPlacements);
        foreach (array_merge($r->qualifierDraw['poolSlots'], $r->luckyLoserDraw['poolSlots']) as $slot) {
            TestKit::assertFalse(in_array($slot, $seedSlots, true), "pool slot {$slot} overlaps a seed slot");
            TestKit::assertTrue($r->slotPlayer[$slot] !== SolverState::BYE);
        }
    }

    public static function testStrictR1Feasible(): void
    {
        // N=16, 16 players, four countries x4; top4 seeds come from four
        // different countries -> strict no-same-country R1 is easy to satisfy.
        $players = [];
        $countries = ['A', 'B', 'C', 'D'];
        for ($i = 0; $i < 16; $i++) {
            $players[] = [
                'id' => 'P' . ($i + 1),
                'name' => 'Player ' . ($i + 1),
                'country' => $countries[$i % 4],
                'ranking' => $i + 1,
                'entryType' => 'direct',
            ];
        }
        $r = (new DrawEngine())->draw($players, new DrawConfig(
            bracketSize: 16, seedCount: 4, policy: DrawConfig::POLICY_STRICT_R1,
            maxAttempts: 8, nodeBudget: 8000, masterSeed: 33, targetEarlyRounds: 1,
        ));
        TestKit::assertEmpty(DrawValidator::errors($r), implode('; ', DrawValidator::errors($r)));
        TestKit::assertEquals(0, $r->cost[1] ?? 0, 'strict policy must yield zero same-country R1 pairs');
        foreach ($r->rounds[0]['matches'] as $m) {
            $a = $m['playerA'] ?? null;
            $b = $m['playerB'] ?? null;
            if (!empty($a['bye']) || !empty($b['bye']) || $a === null || $b === null) {
                continue;
            }
            TestKit::assertFalse(
                ($a['country'] ?? null) === ($b['country'] ?? null),
                "R1 match M{$m['index']} has same country {$a['country']}",
            );
        }
        $chosen = $r->audit['attempts'][$r->audit['chosenAttempt'] - 1];
        TestKit::assertEquals(1, $chosen['hardRoundsEnforced']);
        TestKit::assertFalse($chosen['relaxedToSoft']);
    }

    public static function testStrictR1InfeasibleRelax(): void
    {
        // N=4 with four players all from the same country: zero same-country
        // R1 is mathematically impossible. The strict backtracking search must
        // fail the hard level and the engine must relax and return a valid draw.
        $players = [];
        for ($i = 1; $i <= 4; $i++) {
            $players[] = ['id' => 'Z' . $i, 'name' => "Zed {$i}", 'country' => 'ZZZ', 'ranking' => $i, 'entryType' => 'direct'];
        }
        $r = (new DrawEngine())->draw($players, new DrawConfig(
            bracketSize: 4, seedCount: 2, policy: DrawConfig::POLICY_STRICT_R1,
            maxAttempts: 2, nodeBudget: 2000, masterSeed: 5, targetEarlyRounds: null,
        ));
        TestKit::assertEmpty(DrawValidator::errors($r), implode('; ', DrawValidator::errors($r)));
        TestKit::assertEquals(2, $r->cost[1], 'both R1 matches are same-country in an all-one-country field');
        $chosen = $r->audit['attempts'][$r->audit['chosenAttempt'] - 1];
        TestKit::assertTrue($chosen['relaxedToSoft'], 'audit must record the relaxation');
        TestKit::assertTrue($chosen['hardRoundsEnforced'] === 0);
        TestKit::assertTrue($r->warnings !== [], 'a relaxation warning must be emitted');

        // The strict level actually ran a backtracking search and found no
        // complete hard solution (recorded in searchLevels).
        $strictLevel = $chosen['searchLevels'][0] ?? null;
        TestKit::assertNotNull($strictLevel);
        TestKit::assertFalse($strictLevel['complete'], 'strict R1 must be reported infeasible for this field');
    }

    public static function testSwapImprover(): void
    {
        // N=4 layout with two same-country R1 pairs: [A1,A2,B1,B2].
        $byId = [
            'A1' => new \TennisDraw\Draw\Player('A1', 'A1', 'AA', 1),
            'A2' => new \TennisDraw\Draw\Player('A2', 'A2', 'AA', 2),
            'B1' => new \TennisDraw\Draw\Player('B1', 'B1', 'BB', 3),
            'B2' => new \TennisDraw\Draw\Player('B2', 'B2', 'BB', 4),
        ];
        $sp = [1 => 'A1', 2 => 'A2', 3 => 'B1', 4 => 'B2'];
        $class = [1 => 'direct', 2 => 'direct', 3 => 'direct', 4 => 'direct'];
        $cost = CostVector::bucketsForAssignment($sp, $byId, 4);
        TestKit::assertEquals(2, $cost[1]);

        $out = SwapImprover::improve($sp, $byId, 4, $class, $cost, new Rng(1), maxSwaps: 50);
        TestKit::assertTrue($out['swaps'] > 0, 'improver should accept at least one swap');
        TestKit::assertEquals(0, $out['cost'][1], 'swaps must eliminate both same-country R1 pairs');
        $remaining = array_values(array_filter($out['assignment'], 'is_string'));
        sort($remaining);
        TestKit::assertEquals(['A1', 'A2', 'B1', 'B2'], $remaining);
    }

    public static function testExampleFile(): void
    {
        $path = __DIR__ . '/../examples/draw-request.json';
        TestKit::assertTrue(is_file($path), 'examples/draw-request.json exists');
        $payload = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        $cfg = DrawConfig::fromArray($payload['config']);
        $r = (new DrawEngine())->draw($payload['players'], $cfg);
        TestKit::assertEmpty(DrawValidator::errors($r), implode('; ', DrawValidator::errors($r)));
        TestKit::assertEquals(16, $r->bracketSize);
    }

    public static function testRandomizedProperty(): void
    {
        $engine = new DrawEngine();
        $countryPool = ['FRA', 'ESP', 'USA', 'ITA', 'GER', 'JPN', 'CHN', 'BRA', 'ARG', 'AUS'];
        for ($trial = 0; $trial < 30; $trial++) {
            $rng = new Rng(1000 + $trial);
            $n = [8, 16, 32][$rng->nextInt(3)];
            $seedChoices = array_filter([2, 4, 8, 16], static fn ($s) => $s <= $n);
            $sCount = $seedChoices[array_key_first($seedChoices)] ?? 2;
            // pick a random seed count among valid powers
            $sCount = [2, 4, 8, 16][$rng->nextInt(count([2, 4, 8, 16]))];
            while ($sCount > $n) {
                $sCount = intdiv($sCount, 2);
            }
            $minDirect = max($sCount, intdiv($n, 2));
            $d = $minDirect + $rng->nextInt(max(1, $n - $minDirect + 1));
            $d = min($d, $n);
            $remainder = $n - $d;
            $q = $rng->nextInt(min(3, $remainder) + 1);
            $l = $rng->nextInt(min(2, $remainder - $q) + 1);
            $players = [];
            for ($i = 1; $i <= $d; $i++) {
                $players[] = [
                    'id' => 'D' . $trial . '-' . $i,
                    'name' => "D{$trial}-{$i}",
                    'country' => $countryPool[$rng->nextInt(count($countryPool))],
                    'ranking' => $i,
                    'entryType' => 'direct',
                ];
            }
            for ($i = 1; $i <= $q; $i++) {
                $players[] = ['id' => "Q{$trial}-{$i}", 'name' => "Q{$i}", 'country' => $countryPool[$rng->nextInt(count($countryPool))], 'ranking' => null, 'entryType' => 'qualifier'];
            }
            for ($i = 1; $i <= $l; $i++) {
                $players[] = ['id' => "L{$trial}-{$i}", 'name' => "L{$i}", 'country' => $countryPool[$rng->nextInt(count($countryPool))], 'ranking' => 400 + $i, 'entryType' => 'lucky_loser'];
            }
            $policy = $trial % 2 === 0 ? DrawConfig::POLICY_STRICT_R1 : DrawConfig::POLICY_OPTIMIZE;
            $cfg = new DrawConfig(
                bracketSize: $n, seedCount: $sCount, policy: $policy,
                maxAttempts: 2, nodeBudget: 3000, masterSeed: 5000 + $trial, targetEarlyRounds: null,
            );
            try {
                $r = $engine->draw($players, $cfg);
            } catch (\Throwable $e) {
                TestKit::assertTrue(false, "trial {$trial} (N={$n},S={$sCount},D={$d},Q={$q},L={$l}) threw: " . $e->getMessage());
                continue;
            }
            $errors = DrawValidator::errors($r);
            TestKit::assertEmpty($errors, "trial {$trial} invalid: " . implode('; ', $errors));
            // Cost buckets must equal the reported conflict list.
            TestKit::assertEquals(array_sum($r->cost), count($r->conflicts), "trial {$trial} cost/conflict invariant");
            // Every player appears exactly once.
            $occupied = array_filter($r->slotPlayer, static fn ($o) => is_string($o) && $o !== SolverState::BYE);
            TestKit::assertCount(count($players), $occupied, "trial {$trial} player count in slots");
            TestKit::assertCount(count($players), array_unique($occupied), "trial {$trial} unique player placement");
        }
    }

    public static function testInputValidation(): void
    {
        $engine = new DrawEngine();
        $threw = false;
        try {
            $engine->draw(
                [['id' => 'A1', 'name' => 'A', 'country' => 'FRA', 'ranking' => 1]],
                new DrawConfig(bracketSize: 8, seedCount: 4), // only 1 direct < 4 seeds
            );
        } catch (\TennisDraw\Draw\DrawException $e) {
            $threw = true;
        }
        TestKit::assertTrue($threw, 'insufficient direct players for seeds must be rejected');

        $threw = false;
        try {
            $players = [];
            for ($i = 1; $i <= 40; $i++) {
                $players[] = ['id' => 'P' . $i, 'name' => "P{$i}", 'country' => 'FRA', 'ranking' => $i];
            }
            $engine->draw($players, new DrawConfig(bracketSize: 32, seedCount: 8)); // 40 > 32
        } catch (\TennisDraw\Draw\DrawException $e) {
            $threw = true;
        }
        TestKit::assertTrue($threw, 'more players than bracket slots must be rejected');

        $threw = false;
        try {
            $engine->draw(
                [['id' => 'A1', 'name' => 'A', 'country' => 'FRA']],
                new DrawConfig(bracketSize: 60), // not power of two
            );
        } catch (\TennisDraw\Draw\DrawException $e) {
            $threw = true;
        }
        TestKit::assertTrue($threw, 'non-power-of-two bracket size must be rejected');
    }

    // ---------------------------------------------------------------------

    /**
     * The N=32 / 28-entrants field used by several tests:
     * 24 ranked direct players in country clusters + 4 qualifiers.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function basicField(): array
    {
        $players = [];
        $seq = 0;
        $plan = [
            'FRA' => [5, 0],  // ranks 1..5
            'ESP' => [4, 5],  // 6..9
            'USA' => [4, 9],  // 10..13
            'ITA' => [3, 13], // 14..16
            'GER' => [3, 16], // 17..19
            'AUS' => [2, 19], // 20..21
            'JPN' => [2, 21], // 22..23
            'GBR' => [1, 23], // 24
        ];
        foreach ($plan as $country => [$cnt, $rankStart]) {
            for ($i = 1; $i <= $cnt; $i++) {
                $seq++;
                $players[] = [
                    'id' => 'P' . str_pad((string) $seq, 3, '0', STR_PAD_LEFT),
                    'name' => "{$country}-{$i}",
                    'country' => $country,
                    'ranking' => $rankStart + $i,
                    'entryType' => 'direct',
                ];
            }
        }
        foreach (['FRA' => 201, 'ESP' => 202, 'USA' => 203, 'CHN' => 204] as $country => $rank) {
            $seq++;
            $players[] = [
                'id' => 'P' . str_pad((string) $seq, 3, '0', STR_PAD_LEFT),
                'name' => "Q-{$country}",
                'country' => $country,
                'ranking' => $rank,
                'entryType' => 'qualifier',
            ];
        }
        return $players;
    }
}
