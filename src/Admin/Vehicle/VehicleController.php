<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Vehicle;

use AutoWashManager\Admin\Support\FlashNotices;
use AutoWashManager\Application\Vehicle\Command\ActivateVehicle;
use AutoWashManager\Application\Vehicle\Exception\VehicleValidationException;
use AutoWashManager\Application\Vehicle\VehicleService;
use AutoWashManager\Core\Hook\SubscriberInterface;
use AutoWashManager\Core\Security\Capabilities;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\Exception\CustomerNotFoundException;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Vehicle\Exception\OwnershipTransferException;
use AutoWashManager\Domain\Vehicle\Exception\VehicleNotFoundException;
use AutoWashManager\Domain\Vehicle\VehicleId;

/**
 * Handles vehicle form submissions.
 *
 * The shape every controller in this plugin uses: capability, nonce, sanitise,
 * build command, call an Application service, flash, redirect. It makes no
 * decision about what is allowed — that no two active vehicles at a branch may
 * share a plate, that a car cannot move to an owner at another branch, and that
 * a plausible model year is what it is, are all VehicleService's and the
 * aggregate's rules, and this class reports their answers.
 *
 * ONE COLLABORATOR. The branch is never dereferenced here: a vehicle takes its
 * branch from its owner, so the branch id travels only as a redirect parameter.
 *
 * THREE ACTIONS, AND TRANSFER IS DELIBERATELY ONE OF THEM. Moving a car between
 * customers emits its own domain event and can be refused across branches; it
 * must never happen as a side effect of saving a typo fix, so it has its own
 * form, its own nonce and its own handler. An ordinary save cannot change an
 * owner at all — the command it builds has no field for one.
 *
 * AN EDIT ISSUES TWO COMMANDS. The plate goes first because it is the one field
 * that can be refused, and refusing it before the details are written keeps a
 * rejected edit from half-applying.
 */
final class VehicleController implements SubscriberInterface
{
    public const ACTION_SAVE     = 'awm_save_vehicle';
    public const ACTION_STATUS   = 'awm_vehicle_status';
    public const ACTION_TRANSFER = 'awm_transfer_vehicle';

    public function __construct(
        private readonly VehicleService $vehicles,
        private readonly FlashNotices $notices,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'admin_post_' . self::ACTION_SAVE     => 'save',
            'admin_post_' . self::ACTION_STATUS   => 'changeStatus',
            'admin_post_' . self::ACTION_TRANSFER => 'transfer',
        ];
    }

    public function save(): void
    {
        $this->authorise(self::ACTION_SAVE);

        $input     = $this->sanitisedPost();
        $vehicleId = $this->postedVehicleId();
        $branchId  = $this->postedBranchId();

        $form = null === $vehicleId
            ? VehicleFormInput::forCreate($input)
            : VehicleFormInput::forUpdate($vehicleId, $input);

        if (!$form->isValid()) {
            foreach ($form->errors() as $message) {
                $this->notices->error($message);
            }

            $this->redirectToForm($vehicleId, $branchId);
        }

        try {
            if (null === $vehicleId) {
                $created = $this->vehicles->register($form->registerCommand());

                $this->notices->success(__('Vehicle registered.', 'autowash-manager'));
                $this->redirectToForm($created, $branchId);
            }

            $this->vehicles->changePlate($form->plateCommand($vehicleId));
            $this->vehicles->updateDetails($form->updateCommand());

            $this->notices->success(__('Vehicle updated.', 'autowash-manager'));
        } catch (VehicleValidationException | InvalidValueException $e) {
            $this->notices->error($e->getMessage());
        } catch (VehicleNotFoundException | CustomerNotFoundException) {
            $this->notices->error(__('That record no longer exists.', 'autowash-manager'));
            $this->redirectToList($branchId);
        }

        $this->redirectToForm($vehicleId, $branchId);
    }

    /**
     * Takes a vehicle off the branch's active roster, or brings it back.
     *
     * There is no delete (ADR-018): a vehicle accrues bookings, and removing the
     * record would orphan them. Deactivation is the removal — and it also
     * releases the plate, which is what makes it possible to register the same
     * plate on a different car. Bringing a vehicle back can therefore be refused,
     * and that refusal comes from the Application service, not from here.
     */
    public function changeStatus(): void
    {
        $this->authorise(self::ACTION_STATUS);

        $vehicleId = $this->postedVehicleId();
        $branchId  = $this->postedBranchId();

        if (null === $vehicleId) {
            $this->notices->error(__('No vehicle was specified.', 'autowash-manager'));
            $this->redirectToList($branchId);
        }

        // Which command it is decides which call is made, so the type carries
        // the branch rather than the raw string being re-read.
        $command = VehicleFormInput::statusCommand($vehicleId, $this->sanitisedPost()['status_action']);

        try {
            if ($command instanceof ActivateVehicle) {
                $this->vehicles->activate($command);

                $this->notices->success(__('Vehicle returned to service.', 'autowash-manager'));
            } else {
                $this->vehicles->deactivate($command);

                $this->notices->success(__('Vehicle deactivated.', 'autowash-manager'));
            }
        } catch (VehicleValidationException | InvalidValueException $e) {
            $this->notices->error($e->getMessage());
        } catch (VehicleNotFoundException) {
            $this->notices->error(__('That vehicle no longer exists.', 'autowash-manager'));
        }

        $this->redirectToList($branchId);
    }

    /**
     * Moves a vehicle to a new owner.
     *
     * Its own action, because ownership is a business event rather than a field:
     * the aggregate records VehicleOwnershipTransferred, never coalesced into an
     * update. A cross-branch transfer is refused — a car's history belongs to the
     * location that made it.
     */
    public function transfer(): void
    {
        $this->authorise(self::ACTION_TRANSFER);

        $vehicleId = $this->postedVehicleId();
        $branchId  = $this->postedBranchId();

        if (null === $vehicleId) {
            $this->notices->error(__('No vehicle was specified.', 'autowash-manager'));
            $this->redirectToList($branchId);
        }

        $command = VehicleFormInput::transferCommand($vehicleId, $this->sanitisedPost());

        if (null === $command) {
            $this->notices->error(__('Choose the customer to transfer this vehicle to.', 'autowash-manager'));
            $this->redirectToForm($vehicleId, $branchId);
        }

        try {
            $this->vehicles->transferOwnership($command);

            $this->notices->success(__('Vehicle transferred.', 'autowash-manager'));
        } catch (OwnershipTransferException | InvalidValueException $e) {
            $this->notices->error($e->getMessage());
        } catch (CustomerNotFoundException) {
            $this->notices->error(__('That customer no longer exists.', 'autowash-manager'));
        } catch (VehicleNotFoundException) {
            $this->notices->error(__('That vehicle no longer exists.', 'autowash-manager'));
            $this->redirectToList($branchId);
        }

        $this->redirectToForm($vehicleId, $branchId);
    }

    // -----------------------------------------------------------------------
    // Request handling
    // -----------------------------------------------------------------------

    private function authorise(string $action): void
    {
        if (!current_user_can(Capabilities::MANAGE_VEHICLES)) {
            wp_die(
                esc_html__('You do not have permission to manage vehicles.', 'autowash-manager'),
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
        $fields = [
            'customer_id',
            'new_owner_id',
            'plate',
            'type',
            'vin',
            'make',
            'model',
            'model_year',
            'color',
            'notes',
            'status_action',
        ];

        $clean = [];

        foreach ($fields as $field) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
            if (!isset($_POST[$field]) || !is_string($_POST[$field])) {
                $clean[$field] = '';

                continue;
            }

            // Notes are the one multi-line field, and sanitize_text_field()
            // would flatten the line breaks an operator typed deliberately.
            $clean[$field] = 'notes' === $field
                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
                ? sanitize_textarea_field(wp_unslash($_POST[$field]))
                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
                : sanitize_text_field(wp_unslash($_POST[$field]));
        }

        return $clean;
    }

    private function postedVehicleId(): ?VehicleId
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
        $raw = isset($_POST['vehicle_id']) ? (int) $_POST['vehicle_id'] : 0;

        if ($raw < 1) {
            return null;
        }

        try {
            return VehicleId::fromInt($raw);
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
        $url = admin_url('admin.php?page=' . VehicleScreen::SLUG);

        if (null !== $branchId) {
            $url .= '&branch=' . $branchId->toInt();
        }

        wp_safe_redirect($url);

        exit;
    }

    private function redirectToForm(?VehicleId $vehicleId, ?BranchId $branchId): never
    {
        $url = admin_url('admin.php?page=' . VehicleScreen::SLUG);

        $url .= null === $vehicleId
            ? '&action=new'
            : '&action=edit&vehicle=' . $vehicleId->toInt();

        if (null !== $branchId) {
            $url .= '&branch=' . $branchId->toInt();
        }

        wp_safe_redirect($url);

        exit;
    }
}
