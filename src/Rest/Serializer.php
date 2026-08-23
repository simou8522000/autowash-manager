<?php

declare(strict_types=1);

namespace AutoWashManager\Rest;

use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Application\Payment\PaymentsSummary;
use AutoWashManager\Domain\Coupon\Coupon;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\Inventory\InventoryItem;
use AutoWashManager\Domain\Loyalty\LoyaltyAccount;
use AutoWashManager\Domain\Payment\Payment;
use AutoWashManager\Domain\Payment\PaymentMethod;
use AutoWashManager\Domain\Reporting\CustomerLifetimeStats;
use AutoWashManager\Domain\Review\Review;
use AutoWashManager\Domain\ServiceCatalog\Service;
use AutoWashManager\Domain\Staff\Staff;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Money;
use AutoWashManager\Domain\Vehicle\Vehicle;
use DateTimeZone;

/**
 * Maps domain aggregates to the plain arrays the SparkleWash web app consumes.
 *
 * The shapes here are the server side of the contract documented in
 * docs/webapp-integration.md and typed in webapp/src/types.ts. Money is emitted
 * as a major-unit float (e.g. 35.0) because the frontend formats currency
 * itself; identifiers are integers.
 */
final class Serializer
{
    /**
     * @return array{id:int,name:string,currency:string,timezone:string}
     */
    public function branch(Branch $branch): array
    {
        return [
            'id'       => $branch->requireId()->toInt(),
            'name'     => $branch->name(),
            'currency' => (string) $branch->currency(),
            'timezone' => $branch->timezone()->toDateTimeZone()->getName(),
        ];
    }

    /**
     * @return array{id:int,name:string,price:float,durationMinutes:int,features:list<string>,onlineBookable:bool}
     */
    public function service(Service $service): array
    {
        $description = $service->description();

        return [
            'id'              => $service->requireId()->toInt(),
            'name'            => $service->name(),
            'price'           => $this->money($service->price()),
            'durationMinutes' => $service->durationMinutes(),
            'features'        => null !== $description && '' !== $description ? [$description] : [],
            'onlineBookable'  => $service->isPublic(),
        ];
    }

    /**
     * @return array{id:int,label:string,brand:string,model:string,year:int,color:string,plate:string,ownerId:int}
     */
    public function vehicle(Vehicle $vehicle): array
    {
        $make  = $vehicle->make() ?? '';
        $model = $vehicle->model() ?? '';
        $label = trim($make . ' ' . $model);

        return [
            'id'      => $vehicle->requireId()->toInt(),
            'label'   => '' !== $label ? $label : $vehicle->plate()->display(),
            'brand'   => $make,
            'model'   => $model,
            'year'    => $vehicle->modelYear() ?? 0,
            'color'   => $vehicle->color() ?? '',
            'plate'   => $vehicle->plate()->display(),
            'ownerId' => $vehicle->customerId()->toInt(),
        ];
    }

    /**
     * Visits / spent / last-visit come from the reporting projection
     * (CustomerLifetimeStats); when a customer has no completed booking yet the
     * stats are absent and those fields read as zero / empty.
     *
     * @return array{id:int,name:string,phone:string,visits:int,spent:float,lastVisit:string,notes:string|null}
     */
    public function customer(Customer $customer, ?CustomerLifetimeStats $stats = null, ?DateTimeZone $tz = null): array
    {
        $lastVisit = '';
        if (null !== $stats && null !== $stats->lastVisitAt) {
            $instant   = null !== $tz ? $stats->lastVisitAt->setTimezone($tz) : $stats->lastVisitAt;
            $lastVisit = $instant->format('d M Y');
        }

        return [
            'id'        => $customer->requireId()->toInt(),
            'name'      => $customer->name()->displayName(),
            'phone'     => (string) $customer->phone(),
            'visits'    => $stats?->visits ?? 0,
            'spent'     => null !== $stats ? $this->money($stats->spent) : 0.0,
            'lastVisit' => $lastVisit,
            'notes'     => $customer->notes(),
        ];
    }

    /**
     * @return array{id:int,customer:string,vehicle:string,service:string,date:string,time:string,status:string,amount:float}
     */
    public function booking(Booking $booking, string $customerName, string $vehicleLabel, DateTimeZone $tz): array
    {
        $start = $booking->window()->start->setTimezone($tz);

        return [
            'id'       => $booking->requireId()->toInt(),
            'customer' => $customerName,
            'vehicle'  => $vehicleLabel,
            'service'  => $this->serviceLabel($booking),
            'date'     => $start->format('d M'),
            'time'     => $start->format('H:i'),
            'status'   => $booking->status()->value,
            'amount'   => $this->money($booking->total()),
        ];
    }

    /**
     * @return array{total:float,methods:list<array{method:string,icon:string,amount:float}>}
     */
    public function paymentsSummary(PaymentsSummary $summary): array
    {
        $methods = [];
        foreach ($summary->byMethod as $method => $amount) {
            $case      = PaymentMethod::tryFrom($method) ?? PaymentMethod::Cash;
            $methods[] = [
                'method' => $this->methodLabel($case),
                'icon'   => $this->methodIcon($case),
                'amount' => $this->money($amount),
            ];
        }

        return [
            'total'   => $this->money($summary->total),
            'methods' => $methods,
        ];
    }

    /**
     * @return array{id:string,customer:string,amount:float,method:string}
     */
    public function invoice(Payment $payment): array
    {
        $bookingId = $payment->bookingId();

        return [
            'id'       => '#' . $payment->requireId()->toInt(),
            'customer' => $payment->reference()
                ?? (null !== $bookingId ? 'Booking #' . $bookingId->toInt() : '—'),
            'amount'   => $this->money($payment->amount()),
            'method'   => sprintf(
                '%s %s',
                $this->methodIcon($payment->method()),
                $this->methodLabel($payment->method())
            ),
        ];
    }

    /**
     * Maps a Staff member to the web app's Employee shape.
     *
     * Role and commission are now real (a role falls back to a generic label when
     * none was recorded). The performance figures — cars, revenue, average service
     * time and rating — are still reported as neutral defaults: they need
     * booking→staff assignment, which the roster does not model yet, the same
     * convention the dashboard's earlier placeholders followed.
     *
     * @return array{id:int,name:string,role:string,carsToday:int,status:string,carsTotal:int,revenueGenerated:float,avgServiceMinutes:int,commissionPct:int,rating:float}
     */
    public function staff(Staff $staff): array
    {
        return [
            'id'                => $staff->requireId()->toInt(),
            'name'              => $staff->fullName(),
            // Staff::normaliseRole() collapses a blank role to null, so a fallback
            // on null alone is enough — the role is never an empty string.
            'role'              => $staff->role() ?? 'Staff',
            'carsToday'         => 0,
            'status'            => $staff->isActive() ? 'working' : 'off',
            'carsTotal'         => 0,
            'revenueGenerated'  => 0.0,
            'avgServiceMinutes' => 0,
            'commissionPct'     => $staff->commissionPct(),
            'rating'            => 0.0,
        ];
    }

    /**
     * @return array{id:int,name:string,unit:string,stock:int,minimum:int}
     */
    public function inventoryItem(InventoryItem $item): array
    {
        return [
            'id'      => $item->requireId()->toInt(),
            'name'    => $item->name(),
            'unit'    => $item->unit(),
            'stock'   => $item->stock(),
            'minimum' => $item->minimum(),
        ];
    }

    /**
     * @return array{id:int,name:string,visits:int,points:int}
     */
    public function loyaltyMember(LoyaltyAccount $account, string $name, int $visits): array
    {
        return [
            'id'     => $account->requireId()->toInt(),
            'name'   => $name,
            'visits' => $visits,
            'points' => $account->points(),
        ];
    }

    /**
     * Coupon revenue is the money taken on payments that recorded this coupon,
     * summed by the Payments module and passed in as Money (zero when the code has
     * no attributed payment yet).
     *
     * @return array{code:string,discount:string,validity:string,uses:int,revenue:float}
     */
    public function coupon(Coupon $coupon, Currency $currency, DateTimeZone $tz, Money $revenue): array
    {
        $discount = $coupon->discount();

        if ($discount->isPercentage()) {
            $label = sprintf('%d%% OFF', $discount->value);
        } else {
            $amount = Money::fromMinorUnits($discount->value, $currency)->toDecimalString();
            $label  = sprintf('%s %s OFF', (string) $currency, $amount);
        }

        return [
            'code'     => $coupon->code(),
            'discount' => $label,
            'validity' => $this->couponValidity($coupon, $tz),
            'uses'     => $coupon->timesUsed(),
            'revenue'  => $this->money($revenue),
        ];
    }

    /**
     * @return array{id:int,customer:string,rating:int,comment:string,date:string}
     */
    public function review(Review $review, string $customerName, DateTimeZone $tz): array
    {
        return [
            'id'       => $review->requireId()->toInt(),
            'customer' => $customerName,
            'rating'   => $review->rating()->value,
            'comment'  => $review->comment() ?? '',
            'date'     => $review->createdAt()->setTimezone($tz)->format('d M Y'),
        ];
    }

    public function money(Money $money): float
    {
        return (float) $money->toDecimalString();
    }

    private function couponValidity(Coupon $coupon, DateTimeZone $tz): string
    {
        $starts = $coupon->startsAt();
        $ends   = $coupon->endsAt();

        // endsAt is stored as the exclusive upper bound (the midnight after the
        // last valid day), so the inclusive end shown to the operator is the day
        // before it.
        $startLabel = null !== $starts ? $starts->setTimezone($tz)->format('d M') : null;
        $endLabel   = null !== $ends ? $ends->setTimezone($tz)->modify('-1 day')->format('d M') : null;

        if (null !== $startLabel && null !== $endLabel) {
            return sprintf('%s → %s', $startLabel, $endLabel);
        }
        if (null !== $endLabel) {
            return sprintf('Until %s', $endLabel);
        }
        if (null !== $startLabel) {
            return sprintf('From %s', $startLabel);
        }

        return 'No expiry';
    }

    private function methodLabel(PaymentMethod $method): string
    {
        return match ($method) {
            PaymentMethod::Cash         => 'Cash',
            PaymentMethod::Card         => 'Card',
            PaymentMethod::BankTransfer => 'Bank Transfer',
            PaymentMethod::Online       => 'Online',
        };
    }

    private function methodIcon(PaymentMethod $method): string
    {
        return match ($method) {
            PaymentMethod::Cash         => '💵',
            PaymentMethod::Card         => '💳',
            PaymentMethod::BankTransfer => '🏦',
            PaymentMethod::Online       => '🌐',
        };
    }

    /**
     * A short label for a booking's work: the first line's name, plus a "+N"
     * when there are more.
     */
    private function serviceLabel(Booking $booking): string
    {
        $lines = $booking->lines();

        if ([] === $lines) {
            return $booking->reference()->value;
        }

        $first = $lines[0]->name();
        $extra = count($lines) - 1;

        return $extra > 0 ? sprintf('%s +%d', $first, $extra) : $first;
    }
}
