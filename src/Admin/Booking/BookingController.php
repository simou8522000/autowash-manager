<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Booking;

use AutoWashManager\Admin\Support\FlashNotices;
use AutoWashManager\Application\Booking\BookingService;
use AutoWashManager\Application\Booking\Command\CancelBooking;
use AutoWashManager\Application\Booking\Command\CompleteBooking;
use AutoWashManager\Application\Booking\Command\MarkBookingNoShow;
use AutoWashManager\Application\Booking\Command\RegisterBooking;
use AutoWashManager\Application\Booking\Command\ReplaceBookingLines;
use AutoWashManager\Application\Booking\Command\StartBooking;
use AutoWashManager\Application\Booking\Exception\BookingValidationException;
use AutoWashManager\Application\Branch\BranchService;
use AutoWashManager\Application\ServiceCatalog\BookingLineAssembler;
use AutoWashManager\Application\ServiceCatalog\Exception\BookingLineAssemblyException;
use AutoWashManager\Core\Hook\SubscriberInterface;
use AutoWashManager\Core\Security\Capabilities;
use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Booking\Exception\BookingNotFoundException;
use AutoWashManager\Domain\Booking\Exception\BookingTransitionException;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Customer\Exception\CustomerNotFoundException;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Vehicle\Exception\VehicleNotFoundException;

/**
 * Handles booking form submissions.
 *
 * The shape every controller in this plugin uses: capability, nonce, sanitise,
 * build command, call an Application service, flash, redirect. It makes no
 * decision about what is allowed — the past-date rule, the vehicle-belongs-to-the-
 * customer rule, the branch-currency rule and the whole status transition table
 * are BookingService's and the aggregate's, and this class reports their answers.
 *
 * THREE COLLABORATORS, AND EACH IS AN APPLICATION SERVICE. BookingService for
 * every write; BranchService because a booking's date and time are entered in the
 * BRANCH'S timezone and the conversion needs it; BookingLineAssembler because
 * booking lines are catalogue snapshots and only it may build them. No repository,
 * no wpdb.
 *
 * WHY THE ASSEMBLER IS HERE RATHER THAN IN THE FORM INPUT. Assembling a line reads
 * live catalogue prices and freezes them, which needs a repository the form must
 * never touch. So BookingFormInput produces the request — chosen services and a
 * UTC instant — and this class hands that to the assembler, whose output becomes
 * the command. The form stays free of the catalogue and stays unit-testable with
 * WordPress unloaded.
 *
 * NOTES ARE NOT EDITABLE. The aggregate has no changeNotes() and states that
 * making them editable must emit an explicit event rather than a silent write.
 * There is therefore no action here that touches them, and the detail screen shows
 * them read-only.
 *
 * LIFECYCLE ACTIONS ARE VALIDATED AGAINST THE AGGREGATE'S OWN TABLE. An action
 * that is not a legal transition from the booking's current status — or that is
 * not a recognised action at all — is refused with a message and no command is
 * built. Nothing here restates which transitions exist.
 */
final class BookingController implements SubscriberInterface
{
    public const ACTION_SAVE          = 'awm_save_booking';
    public const ACTION_REPLACE_LINES = 'awm_replace_booking_lines';
    public const ACTION_RESCHEDULE    = 'awm_reschedule_booking';
    public const ACTION_STATUS        = 'awm_booking_status';

    public function __construct(
        private readonly BookingService $bookings,
        private readonly BranchService $branches,
        private readonly BookingLineAssembler $lines,
        private readonly FlashNotices $notices,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'admin_post_' . self::ACTION_SAVE          => 'save',
            'admin_post_' . self::ACTION_REPLACE_LINES => 'replaceLines',
            'admin_post_' . self::ACTION_RESCHEDULE    => 'reschedule',
            'admin_post_' . self::ACTION_STATUS        => 'changeStatus',
        ];
    }

    /**
     * Books a wash.
     *
     * There is no update counterpart: a booking's customer, vehicle, branch and
     * notes are immutable, so the only things an edit can change are its lines and
     * its start time, and each has its own action.
     */
    public function save(): void
    {
        $this->authorise(self::ACTION_SAVE);

        $branchId = $this->postedBranchId();
        $branch   = $this->resolveBranch($branchId);

        if (null === $branch) {
            $this->notices->error(__('No branch was specified.', 'autowash-manager'));
            $this->redirectToList(null);
        }

        $form = BookingFormInput::forCreate(
            $branch->timezone(),
            $this->sanitisedPost(),
            $this->postedQuantities()
        );

        if (!$form->isValid()) {
            foreach ($form->errors() as $message) {
                $this->notices->error($message);
            }

            $this->redirectToForm(null, $branchId);
        }

        try {
            // The assembler reads live catalogue prices and freezes them into
            // snapshots; from here on the booking is immune to a repricing.
            $lines = $this->lines->assemble($branch->requireId(), $form->requestedServices());

            $created = $this->bookings->register(new RegisterBooking(
                customerId: $form->customerId(),
                vehicleId: $form->vehicleId(),
                start: $form->startUtc(),
                lines: $lines,
                notes: $form->notes(),
            ));

            $this->notices->success(__('Booking created.', 'autowash-manager'));
            $this->redirectToDetail($created, $branchId);
        } catch (BookingLineAssemblyException | BookingValidationException | InvalidValueException $e) {
            $this->notices->error($e->getMessage());
        } catch (CustomerNotFoundException | VehicleNotFoundException | BranchNotFoundException) {
            $this->notices->error(__('That record no longer exists.', 'autowash-manager'));
        }

        $this->redirectToForm(null, $branchId);
    }

    /**
     * Replaces a booking's line-up.
     *
     * All-or-nothing: the command carries the whole new list, matching
     * replaceLines()'s contract. Legal only while Scheduled, which the aggregate
     * enforces — the detail screen simply does not show the form otherwise.
     */
    public function replaceLines(): void
    {
        $this->authorise(self::ACTION_REPLACE_LINES);

        $bookingId = $this->postedBookingId();
        $branchId  = $this->postedBranchId();

        if (null === $bookingId) {
            $this->notices->error(__('No booking was specified.', 'autowash-manager'));
            $this->redirectToList($branchId);
        }

        $form = BookingFormInput::forLines($this->postedQuantities());

        if (!$form->isValid()) {
            foreach ($form->errors() as $message) {
                $this->notices->error($message);
            }

            $this->redirectToDetail($bookingId, $branchId);
        }

        try {
            $booking = $this->bookings->get($bookingId);

            $this->bookings->replaceLines(new ReplaceBookingLines(
                $bookingId,
                $this->lines->assemble($booking->branchId(), $form->requestedServices())
            ));

            $this->notices->success(__('Services updated.', 'autowash-manager'));
        } catch (BookingLineAssemblyException | InvalidValueException $e) {
            $this->notices->error($e->getMessage());
        } catch (BookingTransitionException $e) {
            $this->notices->error($e->getMessage());
        } catch (BookingNotFoundException) {
            $this->notices->error(__('That booking no longer exists.', 'autowash-manager'));
            $this->redirectToList($branchId);
        }

        $this->redirectToDetail($bookingId, $branchId);
    }

    /**
     * Moves a booking to a new start time.
     *
     * The new instant is entered in the branch's timezone and converted to UTC by
     * BookingFormInput. Whether it is in the past is BookingService's rule; whether
     * the booking may still be moved at all is the aggregate's.
     */
    public function reschedule(): void
    {
        $this->authorise(self::ACTION_RESCHEDULE);

        $bookingId = $this->postedBookingId();
        $branchId  = $this->postedBranchId();
        $branch    = $this->resolveBranch($branchId);

        if (null === $bookingId || null === $branch) {
            $this->notices->error(__('No booking was specified.', 'autowash-manager'));
            $this->redirectToList($branchId);
        }

        $form = BookingFormInput::forReschedule($branch->timezone(), $this->sanitisedPost());

        if (!$form->isValid()) {
            foreach ($form->errors() as $message) {
                $this->notices->error($message);
            }

            $this->redirectToDetail($bookingId, $branchId);
        }

        try {
            $this->bookings->reschedule($form->rescheduleCommand($bookingId));

            $this->notices->success(__('Booking rescheduled.', 'autowash-manager'));
        } catch (BookingValidationException | BookingTransitionException | InvalidValueException $e) {
            $this->notices->error($e->getMessage());
        } catch (BookingNotFoundException) {
            $this->notices->error(__('That booking no longer exists.', 'autowash-manager'));
            $this->redirectToList($branchId);
        }

        $this->redirectToDetail($bookingId, $branchId);
    }

    /**
     * Moves a booking through its lifecycle.
     *
     * The command is chosen by BookingFormInput from the booking's CURRENT status
     * and the requested action, consulting BookingStatus::allowedTransitions().
     * An illegal or unrecognised action produces no command and is refused — it
     * never falls through to a default that would cancel a booking somebody meant
     * to start.
     */
    public function changeStatus(): void
    {
        $this->authorise(self::ACTION_STATUS);

        $bookingId = $this->postedBookingId();
        $branchId  = $this->postedBranchId();

        if (null === $bookingId) {
            $this->notices->error(__('No booking was specified.', 'autowash-manager'));
            $this->redirectToList($branchId);
        }

        try {
            $booking = $this->bookings->get($bookingId);
            $command = BookingFormInput::statusCommand(
                $bookingId,
                $booking->status(),
                $this->sanitisedPost()['status_action']
            );

            if (null === $command) {
                $this->notices->error(
                    __('That is not something this booking can do right now.', 'autowash-manager')
                );
                $this->redirectToDetail($bookingId, $branchId);
            }

            $this->dispatch($command);
        } catch (BookingTransitionException | InvalidValueException $e) {
            $this->notices->error($e->getMessage());
        } catch (BookingNotFoundException) {
            $this->notices->error(__('That booking no longer exists.', 'autowash-manager'));
            $this->redirectToList($branchId);
        }

        $this->redirectToDetail($bookingId, $branchId);
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * Sends a lifecycle command to the service method that owns it.
     *
     * The command TYPE carries the decision, so the raw action string is read
     * exactly once — in statusCommand() — and there is no second reading that
     * could disagree with the first.
     */
    private function dispatch(
        StartBooking|CompleteBooking|CancelBooking|MarkBookingNoShow $command
    ): void {
        if ($command instanceof StartBooking) {
            $this->bookings->start($command);
            $this->notices->success(__('Booking started.', 'autowash-manager'));

            return;
        }

        if ($command instanceof CompleteBooking) {
            $this->bookings->complete($command);
            $this->notices->success(__('Booking completed.', 'autowash-manager'));

            return;
        }

        if ($command instanceof CancelBooking) {
            $this->bookings->cancel($command);
            $this->notices->success(__('Booking cancelled.', 'autowash-manager'));

            return;
        }

        $this->bookings->markNoShow($command);
        $this->notices->success(__('Booking marked as a no-show.', 'autowash-manager'));
    }

    private function resolveBranch(?BranchId $branchId): ?Branch
    {
        if (null === $branchId) {
            return null;
        }

        try {
            return $this->branches->get($branchId);
        } catch (BranchNotFoundException | InvalidValueException) {
            return null;
        }
    }

    private function authorise(string $action): void
    {
        if (!current_user_can(Capabilities::MANAGE_BOOKINGS)) {
            wp_die(
                esc_html__('You do not have permission to manage bookings.', 'autowash-manager'),
                esc_html__('Permission denied', 'autowash-manager'),
                ['response' => 403]
            );
        }

        check_admin_referer($action);
    }

    /**
     * @return array<string, string>
     */
    private function sanitisedPost(): array
    {
        $fields = ['customer_id', 'vehicle_id', 'date', 'time', 'notes', 'status_action'];

        $clean = [];

        foreach ($fields as $field) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
            if (!isset($_POST[$field]) || !is_string($_POST[$field])) {
                $clean[$field] = '';

                continue;
            }

            // Notes are the one multi-line field; sanitize_text_field() would
            // flatten line breaks an operator typed deliberately.
            $clean[$field] = 'notes' === $field
                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
                ? sanitize_textarea_field(wp_unslash($_POST[$field]))
                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
                : sanitize_text_field(wp_unslash($_POST[$field]));
        }

        return $clean;
    }

    /**
     * Service id => requested quantity, the one array-shaped field in this module.
     *
     * map_deep() is WordPress's own idiom for unslashing and sanitising a
     * submitted array in a single expression.
     *
     * @return array<int, string>
     */
    private function postedQuantities(): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
        $submitted = isset($_POST['quantity']) && is_array($_POST['quantity'])
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
            ? map_deep(wp_unslash($_POST['quantity']), 'sanitize_text_field')
            : [];

        $quantities = [];

        foreach ($submitted as $id => $quantity) {
            $quantities[(int) $id] = is_scalar($quantity) ? (string) $quantity : '0';
        }

        return $quantities;
    }

    private function postedBookingId(): ?BookingId
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
        $raw = isset($_POST['booking_id']) ? (int) $_POST['booking_id'] : 0;

        if ($raw < 1) {
            return null;
        }

        try {
            return BookingId::fromInt($raw);
        } catch (InvalidValueException) {
            return null;
        }
    }

    private function postedBranchId(): ?BranchId
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
        $raw = isset($_POST['branch_id']) ? (int) $_POST['branch_id'] : 0;

        if ($raw < 1) {
            return null;
        }

        try {
            return BranchId::fromInt($raw);
        } catch (InvalidValueException) {
            return null;
        }
    }

    private function redirectToList(?BranchId $branchId): never
    {
        $url = admin_url('admin.php?page=' . BookingScreen::SLUG);

        if (null !== $branchId) {
            $url .= '&branch=' . $branchId->toInt();
        }

        wp_safe_redirect($url);

        exit;
    }

    private function redirectToForm(?BookingId $bookingId, ?BranchId $branchId): never
    {
        $url = admin_url('admin.php?page=' . BookingScreen::SLUG . '&action=new');

        if (null !== $branchId) {
            $url .= '&branch=' . $branchId->toInt();
        }

        wp_safe_redirect($url);

        exit;
    }

    private function redirectToDetail(BookingId $bookingId, ?BranchId $branchId): never
    {
        $url = admin_url(
            'admin.php?page=' . BookingScreen::SLUG . '&action=edit&booking=' . $bookingId->toInt()
        );

        if (null !== $branchId) {
            $url .= '&branch=' . $branchId->toInt();
        }

        wp_safe_redirect($url);

        exit;
    }
}
