<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Loyalty;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Loyalty\Event\LoyaltyAccountOpened;
use AutoWashManager\Domain\Loyalty\Event\PointsEarned;
use AutoWashManager\Domain\Loyalty\Event\PointsRedeemed;
use AutoWashManager\Domain\Loyalty\LoyaltyAccount;
use AutoWashManager\Domain\Loyalty\LoyaltyAccountId;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use PHPUnit\Framework\TestCase;

/**
 * Opening, the balance invariant (earn/redeem, no overdraft), and events.
 *
 * @covers \AutoWashManager\Domain\Loyalty\LoyaltyAccount
 */
final class LoyaltyAccountTest extends TestCase
{
    public function testANewAccountOpensWithAZeroBalanceAndRecordsOpened(): void
    {
        $account = $this->open();

        $this->assertSame(0, $account->points());
        $this->assertFalse($account->isPersisted());
        $this->assertInstanceOf(LoyaltyAccountOpened::class, $account->releaseEvents()[0]);
    }

    public function testEarningPointsIncreasesTheBalanceAndRecordsAnEvent(): void
    {
        $account = $this->persistedAccount();
        $account->releaseEvents();

        $account->earn(120);
        $account->earn(300);

        $this->assertSame(420, $account->points());

        $events = $account->releaseEvents();
        $this->assertContainsOnlyInstancesOf(PointsEarned::class, $events);
        $this->assertSame(420, $events[1]->balance);
    }

    public function testRedeemingPointsDecreasesTheBalance(): void
    {
        $account = $this->persistedAccount();
        $account->earn(500);
        $account->releaseEvents();

        $account->redeem(200);

        $this->assertSame(300, $account->points());
        $events = $account->releaseEvents();
        $this->assertInstanceOf(PointsRedeemed::class, $events[0]);
        $this->assertSame(300, $events[0]->balance);
    }

    public function testRedeemingMoreThanTheBalanceIsRejected(): void
    {
        $account = $this->persistedAccount();
        $account->earn(100);

        $this->expectException(InvalidValueException::class);
        $account->redeem(101);
    }

    public function testANonPositiveEarnIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->persistedAccount()->earn(0);
    }

    public function testANonPositiveRedeemIsRejected(): void
    {
        $this->expectException(InvalidValueException::class);
        $this->persistedAccount()->redeem(-5);
    }

    // ---------------------------------------------------------------------

    private function open(): LoyaltyAccount
    {
        return LoyaltyAccount::open(BranchId::fromInt(1), CustomerId::fromInt(7));
    }

    private function persistedAccount(): LoyaltyAccount
    {
        $account = $this->open();
        $account->assignId(LoyaltyAccountId::fromInt(1));

        return $account;
    }
}
