<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Entity;

use App\Entity\Entry;
use App\Enum\EntrySource;
use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class EntrySourceFieldsTest extends TestCase
{
    public function testDefaultsAreHumanNonEstimated(): void
    {
        $entry = new Entry();
        self::assertSame(EntrySource::HUMAN, $entry->getSource());
        self::assertFalse($entry->isEstimated());
        self::assertNull($entry->getResponsibleUser());
        self::assertSame('human', $entry->toArray()['source']);
    }

    public function testAgentAttribution(): void
    {
        $entry = new Entry()->setSource(EntrySource::AGENT)->setEstimated(true)
            ->setTouchpoints(['prompts' => 7, 'reviews' => 2]);
        self::assertSame('agent', $entry->toArray()['source']);
        self::assertTrue($entry->toArray()['estimated']);
        self::assertSame(['prompts' => 7, 'reviews' => 2], $entry->getTouchpoints());
    }

    public function testUnpairedEntryHasNoPartner(): void
    {
        $entry = new Entry();
        self::assertNull($entry->getPairedEntry());
        self::assertNull($entry->toArray()['pairedEntry']);
    }

    public function testPairWithLinksBothSides(): void
    {
        $agent = new Entry()->setSource(EntrySource::AGENT);
        $human = new Entry()->setEstimated(true);

        $agent->pairWith($human);

        self::assertSame($human, $agent->getPairedEntry());
        self::assertSame($agent, $human->getPairedEntry());
    }

    public function testRemovingOneHalfClearsThePartnersBackReference(): void
    {
        $agent = new Entry()->setSource(EntrySource::AGENT);
        $human = new Entry()->setEstimated(true);
        $agent->pairWith($human);

        // Doctrine calls this on EntityManager::remove() — the survivor must not keep
        // pointing at the removed half, or its next flush fails.
        $human->unlinkPartnerOnRemove();

        self::assertNull($agent->getPairedEntry());
    }

    public function testRemovalLeavesAPartnerThatPointsElsewhereAlone(): void
    {
        // A further agent entry of a human entry has a one-sided link (ADR-031): removing
        // $stale must not break the $partner <-> $other pair it points into.
        $partner = new Entry();
        $other = new Entry();
        $partner->pairWith($other);
        $stale = new Entry();
        new ReflectionProperty(Entry::class, 'pairedEntry')->setValue($stale, $partner);

        $stale->unlinkPartnerOnRemove();

        self::assertSame($other, $partner->getPairedEntry());
    }

    public function testPairingTheSamePairAgainChangesNothing(): void
    {
        $agent = new Entry();
        $human = new Entry();
        $agent->pairWith($human);

        $human->pairWith($agent);

        self::assertSame($human, $agent->getPairedEntry());
        self::assertSame($agent, $human->getPairedEntry());
    }

    public function testRefusesToPairAnEntryThatIsPairedElsewhere(): void
    {
        // An existing pair is never silently rewired — from either side.
        $paired = new Entry();
        $paired->pairWith(new Entry());

        $this->expectException(LogicException::class);

        $paired->pairWith(new Entry());
    }

    public function testRefusesToPairWithAnEntryThatIsPairedElsewhere(): void
    {
        $paired = new Entry();
        $paired->pairWith(new Entry());

        $this->expectException(LogicException::class);

        new Entry()->pairWith($paired);
    }

    public function testAFurtherAgentEntryJoinsTheHumanEntryWithoutTouchingThePair(): void
    {
        $first = new Entry()->setSource(EntrySource::AGENT);
        $second = new Entry()->setSource(EntrySource::AGENT);
        $human = new Entry()->setEstimated(true);

        $first->joinUnitOf($human);
        $second->joinUnitOf($human);

        self::assertSame($human, $first->getPairedEntry());
        self::assertSame($human, $second->getPairedEntry());
        self::assertSame($first, $human->getPairedEntry(), 'the human entry points to its first agent entry');
    }

    public function testRefusesToMoveAnAgentEntryToAnotherHumanEntry(): void
    {
        $agent = new Entry()->setSource(EntrySource::AGENT);
        $agent->joinUnitOf(new Entry());

        $this->expectException(LogicException::class);

        $agent->joinUnitOf(new Entry());
    }

    public function testAnAgentEntryThatLeavesHandsTheLinkOfTheHumanEntryOn(): void
    {
        $human = new Entry();
        [$first, $second, $third] = [new Entry(), new Entry(), new Entry()];
        foreach ([$first, $second, $third] as $agent) {
            $agent->setSource(EntrySource::AGENT)->joinUnitOf($human);
        }

        $second->leaveUnit($first);
        self::assertNull($second->getPairedEntry());
        self::assertSame($first, $human->getPairedEntry());

        $first->leaveUnit($third);
        self::assertSame($third, $human->getPairedEntry());

        $third->leaveUnit(null);
        self::assertNull($human->getPairedEntry());
    }

    public function testAUnitIsAHumanEntryOfTheRuleAndItsAgentEntries(): void
    {
        $human = new Entry();
        $agent = new Entry()->setSource(EntrySource::AGENT);
        $agent->joinUnitOf($human);
        self::assertNull($human->getUnitEntry(), 'an ordinary pair');
        self::assertNull($agent->getUnitEntry(), 'an ordinary pair');

        $human->setRuleVersion(1);
        $human->bumpVersion();
        self::assertSame($human, $human->getUnitEntry(), 'also after somebody changed it');
        self::assertSame($human, $agent->getUnitEntry());
        self::assertNull(new Entry()->setSource(EntrySource::AGENT)->getUnitEntry());
    }

    public function testTheRuleOwnsAnEntryOnlyAtTheVersionItWrote(): void
    {
        $entry = new Entry();
        self::assertFalse($entry->isOwnedByRule());
        self::assertNull($entry->toArray()['ruleOwned'], 'the rule never wrote it');

        $entry->setRuleVersion($entry->getVersion());
        self::assertTrue($entry->isOwnedByRule());
        self::assertTrue($entry->toArray()['ruleOwned']);

        $entry->bumpVersion();
        self::assertFalse($entry->isOwnedByRule());
        self::assertFalse($entry->toArray()['ruleOwned'], 'somebody changed it');
    }

    public function testRefusesToPairAnEntryWithItself(): void
    {
        $entry = new Entry();

        $this->expectException(LogicException::class);

        $entry->pairWith($entry);
    }
}
