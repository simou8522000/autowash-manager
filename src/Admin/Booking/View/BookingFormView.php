<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Booking\View;

use AutoWashManager\Admin\Booking\BookingController;
use AutoWashManager\Admin\Booking\BookingFormInput;
use AutoWashManager\Admin\Booking\BookingScreen;
use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Booking\BookingStatus;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\ServiceCatalog\Service;
use AutoWashManager\Domain\Vehicle\Vehicle;

/**
 * The create screen and the detail screen.
 *
 * TWO ENTRY POINTS RATHER THAN ONE, unlike every other form in this plugin, and
 * the aggregate is the reason. Creating a booking asks for four things — who,
 * which car, when, and what work. Once created, almost none of that is editable:
 * customer, vehicle, branch and notes are immutable, and status moves only through
 * the transition table. So a booking has a create FORM and afterwards a DETAIL
 * screen with three narrow actions, not one form serving both.
 *
 * ALL TIMES ARE SHOWN AND ENTERED IN THE BRANCH'S TIMEZONE, with the zone named on
 * screen so an operator is never guessing. Conversion to UTC happens in
 * BookingFormInput.
 *
 * LIFECYCLE BUTTONS COME FROM THE AGGREGATE'S OWN TABLE. The view asks
 * BookingStatus::allowedTransitions() what is legal and renders one button per
 * answer; it holds no list of its own. A terminal booking therefore renders no
 * buttons without the view needing to know which statuses are terminal.
 *
 * WHAT IS DELIBERATELY ABSENT: no delete, no reorder, no way to change the
 * customer, the vehicle, the branch or the notes. Notes are immutable in v1 and the
 * aggregate says making them editable must emit an explicit event — so they are
 * displayed, never in an input.
 */
final class BookingFormView
{
    /**
     * The create screen.
     *
     * @param list<Customer> $customers
     * @param list<Vehicle>  $vehicles
     * @param list<Service>  $services
     */
    public function renderCreate(
        Branch $branch,
        array $customers,
        array $vehicles,
        array $services,
        ?Customer $preselected
    ): void {
        $branchId = $branch->requireId()->toInt();

        echo '<div class="wrap">';

        printf('<h1 class="wp-heading-inline">%s</h1>', esc_html__('New Booking', 'autowash-manager'));

        printf(
            ' <a href="%s" class="page-title-action">%s</a>',
            esc_url($this->listUrl($branchId)),
            esc_html__('Back to Bookings', 'autowash-manager')
        );

        echo '<hr class="wp-header-end">';

        if ([] === $customers || [] === $services) {
            printf(
                '<div class="notice notice-warning inline"><p>%s</p></div></div>',
                esc_html(
                    [] === $customers
                        ? __('Register a customer before taking a booking.', 'autowash-manager')
                        : __('Add at least one service to the catalogue before taking a booking.', 'autowash-manager')
                )
            );

            return;
        }

        if ([] === $vehicles) {
            printf(
                '<div class="notice notice-warning inline"><p>%s</p></div></div>',
                esc_html__('Register a vehicle before taking a booking.', 'autowash-manager')
            );

            return;
        }

        printf(
            '<p class="description">%s</p>',
            esc_html(
                sprintf(
                    /* translators: 1: branch name, 2: timezone identifier. */
                    __('Booking at %1$s. All times are %2$s.', 'autowash-manager'),
                    $branch->name(),
                    (string) $branch->timezone()
                )
            )
        );

        printf('<form method="post" action="%s">', esc_url(admin_url('admin-post.php')));

        wp_nonce_field(BookingController::ACTION_SAVE);

        printf(
            '<input type="hidden" name="action" value="%s">'
            . '<input type="hidden" name="branch_id" value="%s">',
            esc_attr(BookingController::ACTION_SAVE),
            esc_attr((string) $branchId)
        );

        echo '<table class="form-table" role="presentation"><tbody>';

        $this->customerRow($customers, $preselected);
        $this->vehicleRow($vehicles, null !== $preselected);
        $this->dateTimeRows('', '');
        $this->notesRow();

        echo '</tbody></table>';

        printf('<h2>%s</h2>', esc_html__('Services', 'autowash-manager'));

        printf(
            '<p class="description">%s</p>',
            esc_html__('Set a quantity to include a service. Leave it at 0 to omit it.', 'autowash-manager')
        );

        $this->servicesTable($services, []);

        submit_button(__('Create Booking', 'autowash-manager'));

        echo '</form></div>';
    }

    /**
     * The detail screen: what the booking is, plus the three things that can
     * still change.
     *
     * @param list<Service> $services
     */
    public function renderDetail(
        Branch $branch,
        Booking $booking,
        ?Customer $customer,
        ?Vehicle $vehicle,
        array $services
    ): void {
        $branchId = $branch->requireId()->toInt();
        $zone     = $branch->timezone()->toDateTimeZone();
        $start    = $booking->window()->start->setTimezone($zone);

        echo '<div class="wrap">';

        printf(
            '<h1 class="wp-heading-inline">%s</h1>',
            esc_html(
                sprintf(
                    /* translators: %s: booking reference. */
                    __('Booking %s', 'autowash-manager'),
                    $booking->reference()->value
                )
            )
        );

        printf(
            ' <a href="%s" class="page-title-action">%s</a>',
            esc_url($this->listUrl($branchId)),
            esc_html__('Back to Bookings', 'autowash-manager')
        );

        echo '<hr class="wp-header-end">';

        $this->summary($branch, $booking, $customer, $vehicle, $start->format('Y-m-d H:i'));
        $this->linesTable($booking);
        $this->lifecycleActions($booking, $branchId);

        // Both editing controls are gated on the aggregate's own rule: only a
        // Scheduled booking may be moved or have its lines replaced. Showing a
        // form that always throws would be worse than showing none.
        if (BookingStatus::Scheduled === $booking->status()) {
            $this->rescheduleForm($booking, $branch, $start->format('Y-m-d'), $start->format('H:i'));
            $this->replaceLinesForm($booking, $branchId, $services);
        }

        echo '</div>';
    }

    // -----------------------------------------------------------------------
    // Detail sections
    // -----------------------------------------------------------------------

    private function summary(
        Branch $branch,
        Booking $booking,
        ?Customer $customer,
        ?Vehicle $vehicle,
        string $localStart
    ): void {
        $rows = [
            __('Reference', 'autowash-manager') => $booking->reference()->value,
            __('Status', 'autowash-manager')    => $this->statusLabel($booking->status()),
            __('When', 'autowash-manager')      => sprintf(
                '%s (%s) — %d min',
                $localStart,
                (string) $branch->timezone(),
                $booking->durationInMinutes()
            ),
            __('Customer', 'autowash-manager')  => null === $customer
                ? sprintf(
                    /* translators: %d: customer identifier. */
                    __('Customer #%d (no longer on file)', 'autowash-manager'),
                    $booking->customerId()->toInt()
                )
                : $customer->name()->displayName(),
            __('Vehicle', 'autowash-manager')   => null === $vehicle
                ? sprintf(
                    /* translators: %d: vehicle identifier. */
                    __('Vehicle #%d (no longer on file)', 'autowash-manager'),
                    $booking->vehicleId()->toInt()
                )
                : $vehicle->plate()->display(),
            __('Total', 'autowash-manager')     => $booking->total()->currency->code
                . ' ' . $booking->total()->toDecimalString(),
        ];

        echo '<table class="form-table" role="presentation"><tbody>';

        foreach ($rows as $label => $value) {
            printf(
                '<tr><th scope="row">%s</th><td>%s</td></tr>',
                esc_html((string) $label),
                esc_html($value)
            );
        }

        // Notes are immutable in v1: displayed, never in an input.
        printf(
            '<tr><th scope="row">%s</th><td>%s</td></tr>',
            esc_html__('Notes', 'autowash-manager'),
            null === $booking->notes()
                ? '<span aria-hidden="true">&#8212;</span>'
                : nl2br(esc_html($booking->notes()))
        );

        echo '</tbody></table>';
    }

    private function linesTable(Booking $booking): void
    {
        printf('<h2>%s</h2>', esc_html__('Services on this booking', 'autowash-manager'));

        echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';

        foreach (
            [
                __('Service', 'autowash-manager'),
                __('Unit price', 'autowash-manager'),
                __('Quantity', 'autowash-manager'),
                __('Minutes', 'autowash-manager'),
                __('Line total', 'autowash-manager'),
            ] as $label
        ) {
            printf('<th scope="col">%s</th>', esc_html($label));
        }

        echo '</tr></thead><tbody>';

        foreach ($booking->lines() as $line) {
            printf(
                '<tr><td>%s</td><td>%s %s</td><td>%d</td><td>%d</td><td>%s %s</td></tr>',
                esc_html($line->name()),
                esc_html($line->unitPrice()->currency->code),
                esc_html($line->unitPrice()->toDecimalString()),
                (int) $line->quantity(),
                (int) $line->totalDurationMinutes(),
                esc_html($line->total()->currency->code),
                esc_html($line->total()->toDecimalString())
            );
        }

        echo '</tbody></table>';

        printf(
            '<p class="description">%s</p>',
            esc_html__(
                'Prices were fixed when the booking was taken; later catalogue changes do not affect it.',
                'autowash-manager'
            )
        );
    }

    /**
     * One button per legal transition, taken from the aggregate's own table.
     *
     * The view holds no list of which statuses can do what — it asks
     * allowedTransitions() and renders the answer, so a terminal booking gets no
     * buttons without this class knowing what "terminal" means.
     */
    private function lifecycleActions(Booking $booking, int $branchId): void
    {
        $transitions = $booking->status()->allowedTransitions();

        printf('<h2>%s</h2>', esc_html__('Actions', 'autowash-manager'));

        if ([] === $transitions) {
            printf(
                '<p class="description">%s</p>',
                esc_html(
                    sprintf(
                        /* translators: %s: the booking's status. */
                        __('This booking is %s and can no longer be changed.', 'autowash-manager'),
                        $this->statusLabel($booking->status())
                    )
                )
            );

            return;
        }

        echo '<p>';

        foreach ($transitions as $target) {
            $action = BookingFormInput::actionFor($target);

            if (null === $action) {
                continue;
            }

            printf(
                '<form method="post" action="%s" style="display:inline;margin-right:6px">',
                esc_url(admin_url('admin-post.php'))
            );

            wp_nonce_field(BookingController::ACTION_STATUS);

            printf(
                '<input type="hidden" name="action" value="%s">'
                . '<input type="hidden" name="booking_id" value="%s">'
                . '<input type="hidden" name="branch_id" value="%s">'
                . '<input type="hidden" name="status_action" value="%s">',
                esc_attr(BookingController::ACTION_STATUS),
                esc_attr((string) $booking->requireId()->toInt()),
                esc_attr((string) $branchId),
                esc_attr($action)
            );

            submit_button($this->actionLabel($target), 'secondary', 'submit', false);

            echo '</form>';
        }

        echo '</p>';
    }

    private function rescheduleForm(Booking $booking, Branch $branch, string $date, string $time): void
    {
        printf('<h2>%s</h2>', esc_html__('Reschedule', 'autowash-manager'));

        printf(
            '<p class="description">%s</p>',
            esc_html(
                sprintf(
                    /* translators: %s: timezone identifier. */
                    __('Times are %s. The duration stays the same.', 'autowash-manager'),
                    (string) $branch->timezone()
                )
            )
        );

        printf('<form method="post" action="%s">', esc_url(admin_url('admin-post.php')));

        wp_nonce_field(BookingController::ACTION_RESCHEDULE);

        printf(
            '<input type="hidden" name="action" value="%s">'
            . '<input type="hidden" name="booking_id" value="%s">'
            . '<input type="hidden" name="branch_id" value="%s">',
            esc_attr(BookingController::ACTION_RESCHEDULE),
            esc_attr((string) $booking->requireId()->toInt()),
            esc_attr((string) $branch->requireId()->toInt())
        );

        echo '<table class="form-table" role="presentation"><tbody>';
        $this->dateTimeRows($date, $time);
        echo '</tbody></table>';

        submit_button(__('Reschedule', 'autowash-manager'), 'secondary');

        echo '</form>';
    }

    /**
     * @param list<Service> $services
     */
    private function replaceLinesForm(Booking $booking, int $branchId, array $services): void
    {
        if ([] === $services) {
            return;
        }

        printf('<h2>%s</h2>', esc_html__('Change services', 'autowash-manager'));

        printf(
            '<p class="description">%s</p>',
            esc_html__(
                'Replaces the whole line-up, and re-reads current catalogue prices. Set 0 to remove a service.',
                'autowash-manager'
            )
        );

        printf('<form method="post" action="%s">', esc_url(admin_url('admin-post.php')));

        wp_nonce_field(BookingController::ACTION_REPLACE_LINES);

        printf(
            '<input type="hidden" name="action" value="%s">'
            . '<input type="hidden" name="booking_id" value="%s">'
            . '<input type="hidden" name="branch_id" value="%s">',
            esc_attr(BookingController::ACTION_REPLACE_LINES),
            esc_attr((string) $booking->requireId()->toInt()),
            esc_attr((string) $branchId)
        );

        $current = [];

        foreach ($booking->lines() as $line) {
            $current[$line->serviceId()] = $line->quantity();
        }

        $this->servicesTable($services, $current);

        submit_button(__('Save Services', 'autowash-manager'), 'secondary');

        echo '</form>';
    }

    // -----------------------------------------------------------------------
    // Shared controls
    // -----------------------------------------------------------------------

    /**
     * The catalogue as a quantity-per-row table.
     *
     * A number per row works without JavaScript — the same discipline the reorder
     * controls use elsewhere — and one control both adds and removes a service,
     * because zero means "not included".
     *
     * @param list<Service>      $services
     * @param array<int, int>    $current  Service id => quantity already booked.
     */
    private function servicesTable(array $services, array $current): void
    {
        echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';

        foreach (
            [
                __('Service', 'autowash-manager'),
                __('Price', 'autowash-manager'),
                __('Minutes', 'autowash-manager'),
                __('Quantity', 'autowash-manager'),
            ] as $label
        ) {
            printf('<th scope="col">%s</th>', esc_html($label));
        }

        echo '</tr></thead><tbody>';

        foreach ($services as $service) {
            $id = $service->requireId()->toInt();

            printf(
                '<tr><td>%1$s</td><td>%2$s %3$s</td><td>%4$s</td>'
                . '<td><label class="screen-reader-text" for="awm-qty-%5$s">%6$s</label>'
                . '<input type="number" id="awm-qty-%5$s" name="quantity[%5$s]" value="%7$s" '
                . 'class="small-text" min="0" step="1"></td></tr>',
                esc_html($service->name()),
                esc_html($service->price()->currency->code),
                esc_html($service->price()->toDecimalString()),
                esc_html((string) $service->durationMinutes()),
                esc_attr((string) $id),
                esc_html__('Quantity', 'autowash-manager'),
                esc_attr((string) ($current[$id] ?? 0))
            );
        }

        echo '</tbody></table>';
    }

    /**
     * @param list<Customer> $customers
     */
    private function customerRow(array $customers, ?Customer $preselected): void
    {
        if (null !== $preselected) {
            printf(
                '<tr><th scope="row">%s</th><td>%s'
                . '<input type="hidden" name="customer_id" value="%s">'
                . '<p class="description">%s</p></td></tr>',
                esc_html__('Customer', 'autowash-manager'),
                esc_html($preselected->name()->displayName()),
                esc_attr((string) $preselected->requireId()->toInt()),
                esc_html__('Chosen from the customer you came from.', 'autowash-manager')
            );

            return;
        }

        printf(
            '<tr><th scope="row"><label for="awm-customer-id">%s <span class="description">%s</span>'
            . '</label></th><td><select id="awm-customer-id" name="customer_id" required>',
            esc_html__('Customer', 'autowash-manager'),
            esc_html__('(required)', 'autowash-manager')
        );

        printf('<option value="">%s</option>', esc_html__('— Select a customer —', 'autowash-manager'));

        foreach ($customers as $customer) {
            printf(
                '<option value="%s">%s</option>',
                esc_attr((string) $customer->requireId()->toInt()),
                esc_html($customer->name()->displayName())
            );
        }

        echo '</select></td></tr>';
    }

    /**
     * The vehicle picker.
     *
     * When the form was reached from a customer's row the list is already narrowed
     * to that customer's cars. Reached cold it offers every vehicle at the branch
     * with its plate, and BookingService refuses a car that does not belong to the
     * chosen customer — a rule Presentation must not duplicate.
     *
     * @param list<Vehicle> $vehicles
     */
    private function vehicleRow(array $vehicles, bool $narrowed): void
    {
        printf(
            '<tr><th scope="row"><label for="awm-vehicle-id">%s <span class="description">%s</span>'
            . '</label></th><td><select id="awm-vehicle-id" name="vehicle_id" required>',
            esc_html__('Vehicle', 'autowash-manager'),
            esc_html__('(required)', 'autowash-manager')
        );

        printf('<option value="">%s</option>', esc_html__('— Select a vehicle —', 'autowash-manager'));

        foreach ($vehicles as $vehicle) {
            printf(
                '<option value="%s">%s</option>',
                esc_attr((string) $vehicle->requireId()->toInt()),
                esc_html($vehicle->plate()->display())
            );
        }

        printf(
            '</select><p class="description">%s</p></td></tr>',
            esc_html(
                $narrowed
                    ? __('This customer\'s vehicles.', 'autowash-manager')
                    : __('The vehicle must belong to the customer chosen above.', 'autowash-manager')
            )
        );
    }

    private function dateTimeRows(string $date, string $time): void
    {
        printf(
            '<tr><th scope="row"><label for="awm-date">%s <span class="description">%s</span></label></th>'
            . '<td><input type="date" id="awm-date" name="date" value="%s" required></td></tr>',
            esc_html__('Date', 'autowash-manager'),
            esc_html__('(required)', 'autowash-manager'),
            esc_attr($date)
        );

        printf(
            '<tr><th scope="row"><label for="awm-time">%s <span class="description">%s</span></label></th>'
            . '<td><input type="time" id="awm-time" name="time" value="%s" required></td></tr>',
            esc_html__('Time', 'autowash-manager'),
            esc_html__('(required)', 'autowash-manager'),
            esc_attr($time)
        );
    }

    /**
     * Notes are set once, at creation, and never edited (v1).
     */
    private function notesRow(): void
    {
        printf(
            '<tr><th scope="row"><label for="awm-notes">%s</label></th><td>'
            . '<textarea id="awm-notes" name="notes" rows="3" class="large-text"></textarea>'
            . '<p class="description">%s</p></td></tr>',
            esc_html__('Notes', 'autowash-manager'),
            esc_html__('Optional, and fixed once the booking is created.', 'autowash-manager')
        );
    }

    private function statusLabel(BookingStatus $status): string
    {
        return match ($status) {
            BookingStatus::Scheduled  => __('Scheduled', 'autowash-manager'),
            BookingStatus::InProgress => __('In progress', 'autowash-manager'),
            BookingStatus::Completed  => __('Completed', 'autowash-manager'),
            BookingStatus::Cancelled  => __('Cancelled', 'autowash-manager'),
            BookingStatus::NoShow     => __('No-show', 'autowash-manager'),
        };
    }

    /**
     * The button label for reaching a status.
     */
    private function actionLabel(BookingStatus $target): string
    {
        return match ($target) {
            BookingStatus::InProgress => __('Start', 'autowash-manager'),
            BookingStatus::Completed  => __('Complete', 'autowash-manager'),
            BookingStatus::Cancelled  => __('Cancel', 'autowash-manager'),
            BookingStatus::NoShow     => __('No-show', 'autowash-manager'),
            BookingStatus::Scheduled  => __('Reschedule', 'autowash-manager'),
        };
    }

    private function listUrl(int $branchId): string
    {
        return admin_url(sprintf('admin.php?page=%s&branch=%d', BookingScreen::SLUG, $branchId));
    }
}
